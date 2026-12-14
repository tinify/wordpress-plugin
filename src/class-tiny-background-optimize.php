<?php
/*
* Tiny Compress Images - WordPress plugin.
* Copyright (C) 2015-2026 Tinify B.V.
*
* This program is free software; you can redistribute it and/or modify it
* under the terms of the GNU General Public License as published by the Free
* Software Foundation; either version 2 of the License, or (at your option)
* any later version.
*
* This program is distributed in the hope that it will be useful, but WITHOUT
* ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
* FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
* more details.
*
* You should have received a copy of the GNU General Public License along
* with this program; if not, write to the Free Software Foundation, Inc., 51
* Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
*/

/**
 * Optimizes attachments in the background.
 *
 */
class Tiny_Background_Optimize extends Tiny_WP_Base {

	/* Meta key for the queue status of an attachment. */
	const META_KEY_STATUS = '_tinywp_queue_status';

	/* Meta key for what optimizing an attachment came to. */
	const META_KEY_RESULT = '_tinywp_queue_result';

	/* Queue status: waiting to be optimized. */
	const STATUS_QUEUED = 'queued';

	/* Queue status: being optimized right now. */
	const STATUS_PROCESSING = 'processing';

	/* Queue status: optimized, or looked at and nothing needed doing. */
	const STATUS_DONE = 'done';

	/* Queue status: optimizing failed. */
	const STATUS_FAILED = 'failed';

	/* Number of images being optimized at the same time */
	const WORKERS = 5;

	/* AJAX action of a worker. */
	const WORKER_ACTION = 'tiny_bulk_queue_work';

	/* AJAX action that only answers, to test whether workers can reach this site. */
	const PING_ACTION = 'tiny_bulk_queue_ping';

	/* Transient per worker, set each time it starts on an attachment. */
	const WORKER_TRANSIENT = 'tiny_bulk_queue_worker_';

	/* Seconds without starting on an attachment before a worker counts as dead. */
	const STALLED_AFTER = 300;

	/**
	 * Tinify settings.
	 *
	 * @var Tiny_Settings
	 */
	private $settings;

	/**
	 * @param Tiny_Settings $settings Tinify settings.
	 */
	public function __construct( $settings ) {
		parent::__construct();
		$this->settings = $settings;
	}

	public function ajax_init() {
		add_action( 'wp_ajax_' . self::WORKER_ACTION, $this->get_method( 'work' ) );
		add_action( 'wp_ajax_' . self::PING_ACTION, $this->get_method( 'ping' ) );
	}

	/**
	 * Start or follow the same bulk queue used by the Media Library.
	 */
	public function start_library() {
		$state = $this->run_locked( 'tinify_bulk_start', 'start_library_if_idle' );
		return null === $state ? 'starting' : $state;
	}

	/**
	 * Serialize queue creation and per-attachment compression across requests.
	 * A null result means another request owns this operation.
	 */
	private function run_locked( $lock, $method, $args = array() ) {
		if ( ! class_exists( 'WP_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		// WordPress introduced the site-scoped option lock in 4.5.
		if ( ! method_exists( 'WP_Upgrader', 'create_lock' ) ) {
			return call_user_func_array( array( $this, $method ), $args );
		}
		if ( ! WP_Upgrader::create_lock( $lock ) ) {
			return null;
		}

		try {
			$result = call_user_func_array( array( $this, $method ), $args );
		} catch ( Exception $e ) {
			WP_Upgrader::release_lock( $lock );
			throw $e;
		}
		WP_Upgrader::release_lock( $lock );
		return $result;
	}

	private function start_library_if_idle() {
		$state = $this->work_state();
		if ( 'idle' !== $state ) {
			return $state;
		}

		$stats = Tiny_Bulk_Optimization::get_optimization_statistics( $this->settings );
		$ids   = wp_list_pluck( $stats['available-for-optimization'], 'ID' );
		if ( empty( $ids ) ) {
			return 'idle';
		}
		$background = $this->loopback();
		Tiny_Logger::debug(
			'bulk optimize starting',
			array(
				'in_background' => $background,
				'image_count'   => count( $ids ),
			)
		);
		if ( $background ) {
			$this->start( $ids );
			return 'background';
		}
		$this->queue( $ids );
		return 'needs_continue';
	}

	/**
	 * A queue without background workers is advanced by the browser or MCP client.
	 */
	public function queue_state() {
		if ( $this->is_locked( 'tinify_bulk_start' ) ) {
			return 'starting';
		}
		return $this->work_state();
	}

	private function is_locked( $name ) {
		return (int) get_option( $name . '.lock' ) > time() - HOUR_IN_SECONDS;
	}

	private function work_state() {
		if ( $this->is_running() ) {
			return 'background';
		}
		if ( $this->next_queued() ) {
			return 'needs_continue';
		}
		// The last attachment may still be in a foreground request without a worker.
		foreach ( $this->get_processing() as $id ) {
			if ( $this->is_locked( 'tinify_optimize_media_' . $id ) ) {
				return 'processing';
			}
		}
		return 'idle';
	}

	/** Counts of attachments in each state, including failures from the last run. */
	public function get_queue_counts() {
		global $wpdb;
		$counts = array(
			self::STATUS_QUEUED     => 0,
			self::STATUS_PROCESSING => 0,
			self::STATUS_DONE       => 0,
			self::STATUS_FAILED     => 0,
		);
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_value, COUNT(*) AS total FROM $wpdb->postmeta
				WHERE meta_key = %s GROUP BY meta_value",
				self::META_KEY_STATUS
			)
		);
		foreach ( $rows as $row ) {
			if ( isset( $counts[ $row->meta_value ] ) ) {
				$counts[ $row->meta_value ] = (int) $row->total;
			}
		}
		return $counts;
	}

	/**
	 * Queue attachments and start workers on them.
	 *
	 * @param int[] $ids Attachments to optimize.
	 */
	public function start( array $ids ) {
		$this->queue( $ids );
		$this->start_workers();
	}

	/**
	 * Queue attachments
	 *   clears previous results first
	 *   sets status `STATUS_QUEUED` on all given attachments
	 *   clears cache
	 *
	 * @param int[] $ids Attachments to optimize.
	 */
	public function queue( array $ids ) {
		global $wpdb;
		self::clear();

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		Tiny_Logger::debug(
			'queue images start',
			array(
				'image_count' => count( $ids ),
			)
		);

		// in batches of 1000 to prevent max_allowed_packets
		foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO $wpdb->postmeta (post_id, meta_key, meta_value)
					SELECT ID, %s, %s FROM $wpdb->posts
					WHERE ID IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
					array_merge( array( self::META_KEY_STATUS, self::STATUS_QUEUED ), $chunk )
				)
			);

			foreach ( $chunk as $id ) {
				wp_cache_delete( $id, 'post_meta' );
			}
		}

		Tiny_Logger::debug(
			'queue images done',
			array(
				'image_count' => count( $ids ),
			)
		);
	}

	/**
	 * Delete everything a run keeps: the queue status and result of every
	 * attachment, and which workers are active.
	 */
	public static function clear() {
		delete_post_meta_by_key( self::META_KEY_STATUS );
		delete_post_meta_by_key( self::META_KEY_RESULT );

		for ( $worker = 1; $worker <= self::WORKERS; $worker++ ) {
			delete_transient( self::WORKER_TRANSIENT . $worker );
		}
	}

	/**
	 * Will check if loopback is supported.
	 *
	 * To perform background compression, a site needs to be able
	 * to do a remote request to itself.
	 *
	 * @return bool
	 */
	public function loopback() {
		$response = $this->post_to_admin_ajax(
			array(
				'action' => self::PING_ACTION,
				'nonce'  => wp_create_nonce( self::PING_ACTION ),
			),
			array(
				'timeout'     => 10,
				'redirection' => 0,
			)
		);

		if ( is_wp_error( $response ) ) {
			Tiny_Logger::error(
				'loopback request failed',
				array(
					'error' => $response->get_error_message(),
				)
			);
			return false;
		}

		$code = intval( wp_remote_retrieve_response_code( $response ) );
		$body = wp_remote_retrieve_body( $response );
		$json = json_decode( $body, true );
		if ( 200 !== $code || ! isset( $json['success'] ) || true !== $json['success'] ) {
			Tiny_Logger::error(
				'loopback request failed',
				array(
					'status' => $code,
					'body'   => substr( $body, 0, 200 ),
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * Answer the request that tests whether workers can reach this site.
	 */
	public function ping() {
		check_ajax_referer( self::PING_ACTION, 'nonce' );
		wp_send_json_success();
	}

	/**
	 * Optimize the next queued attachment, for when the bulk optimization
	 * page works through the queue itself.
	 *
	 * @return int|null ID of next image or null if there was none
	 */
	public function optimize_next() {
		$id = $this->next_queued();
		if ( ! $id ) {
			return null;
		}

		$this->optimize_attachment( $id );
		return $id;
	}

	/**
	 * Take every queued attachment off the queue. Attachments that are being
	 * optimized right now still finish.
	 */
	public function cancel() {
		delete_metadata( 'post', 0, self::META_KEY_STATUS, self::STATUS_QUEUED, true );
	}

	/**
	 * Whether something is still being processed
	 * - any worker is active
	 * - any image is queued or processing
	 *
	 * @return bool
	 */
	public function is_running() {
		return $this->has_active_workers() && ( $this->next_queued() || $this->get_processing() );
	}

	/**
	 * Where the given attachments stand in the current run.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array<int,array{status: string|null, result: array|null}> Keyed by
	 *         attachment ID. The status is null when the attachment is not part
	 *         of the run; the result is only there once it is done or failed.
	 */
	public function get_results( array $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		update_meta_cache( 'post', $ids );

		$results = array();
		foreach ( $ids as $id ) {
			$status   = get_post_meta( $id, self::META_KEY_STATUS, true );
			$finished = self::STATUS_DONE === $status || self::STATUS_FAILED === $status;

			$result = $finished ? get_post_meta( $id, self::META_KEY_RESULT, true ) : null;

			$results[ $id ] = array(
				'status' => '' === $status ? null : $status,
				'result' => $finished ? (array) $result : null,
			);
		}

		return $results;
	}

	/**
	 * Optimize one queued attachment, then send this worker's next request and
	 * start any worker that died.
	 *
	 * Sending the next request only once this one is done keeps the number of
	 * workers at WORKERS.
	 */
	public function work() {
		check_ajax_referer( self::WORKER_ACTION, 'nonce' );

		ignore_user_abort( true );

		/*
		 * returns the response to the client
		 * and allows this process to continue in an async way
		 *
		 * @see wp-cron.php
		 */
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}

		$worker = isset( $_POST['worker'] ) ? intval( $_POST['worker'] ) : 0;

		$id = $this->next_queued();
		if ( $id ) {
			Tiny_Logger::debug(
				'worker start',
				array(
					'attachment_id' => $id,
					'worker_number' => $worker,
				)
			);
			$this->optimize_attachment( $id );
			$this->start_worker( $worker );
			$this->start_workers();
			Tiny_Logger::debug(
				'worker done',
				array(
					'attachment_id' => $id,
					'worker_number' => $worker,
				)
			);
		} else {
			Tiny_Logger::debug(
				'worker task finished',
				array(
					'worker_number' => $worker,
				)
			);
			delete_transient( self::WORKER_TRANSIENT . $worker );
		}

		wp_die();
	}

	/**
	 * Start every worker that is not active.
	 */
	private function start_workers() {
		$inactive = array();
		for ( $worker = 1; $worker <= self::WORKERS; $worker++ ) {
			$is_active = get_transient( self::WORKER_TRANSIENT . $worker );
			if ( ! $is_active ) {
				set_transient( self::WORKER_TRANSIENT . $worker, time(), self::STALLED_AFTER );
				$inactive[] = $worker;
			}
		}

		foreach ( $inactive as $worker ) {
			$this->start_worker( $worker );
		}
	}

	private function has_active_workers() {
		for ( $worker = 1; $worker <= self::WORKERS; $worker++ ) {
			$is_active = get_transient( self::WORKER_TRANSIENT . $worker );
			if ( $is_active ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Send the next request for a worker, and mark it active until then.
	 *
	 * The worker runs as the user whose request starts it.
	 *   is non-blocking and will return as soon as possible (1s)
	 *
	 * @param int $worker Worker number, from 1 to WORKERS.
	 */
	private function start_worker( $worker ) {
		Tiny_Logger::debug(
			'starting worker',
			array(
				'worker_number' => $worker,
			)
		);
		set_transient( self::WORKER_TRANSIENT . $worker, time(), self::STALLED_AFTER );

		$remote_request_result = $this->post_to_admin_ajax(
			array(
				'action' => self::WORKER_ACTION,
				'nonce'  => wp_create_nonce( self::WORKER_ACTION ),
				'worker' => $worker,
			),
			array(
				'timeout'  => 1,
				'blocking' => false,
			)
		);

		if ( is_wp_error( $remote_request_result ) ) {
			Tiny_Logger::error(
				'unable to send remote request',
				array(
					'worker_number' => $worker,
					'error'         => $remote_request_result->get_error_message(),
				)
			);
		}
	}

	/**
	 * Send a request to this site's admin-ajax.php as the current user.
	 *
	 * WordPress sents it's own loopback requests with all the cookies.
	 * SSL is only verified when https_local_ssl_verify says so.
	 *
	 * @param array $body Request body.
	 * @param array $args Arguments for wp_remote_post() besides the body,
	 *                    cookies and SSL verification.
	 * @return array|WP_Error
	 */
	private function post_to_admin_ajax( array $body, array $args ) {
		$url = admin_url( 'admin-ajax.php' );

		$args['body']      = $body;
		$args['cookies']   = wp_unslash( $_COOKIE );
		$args['sslverify'] = apply_filters( 'https_local_ssl_verify', false, $url );

		return wp_remote_post( $url, $args );
	}

	/**
	 * @return int|null The next queued attachment, if any.
	 */
	private function next_queued() {
		global $wpdb;

		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM $wpdb->postmeta
				WHERE meta_key = %s AND meta_value = %s
				ORDER BY post_id DESC
				LIMIT 1",
				self::META_KEY_STATUS,
				self::STATUS_QUEUED
			)
		);

		return is_null( $id ) ? null : intval( $id );
	}

	/**
	 * @return int[] Attachments being optimized.
	 */
	private function get_processing() {
		global $wpdb;

		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM $wpdb->postmeta WHERE meta_key = %s AND meta_value = %s",
					self::META_KEY_STATUS,
					self::STATUS_PROCESSING
				)
			)
		);
	}

	/**
	 * Optimize a queued attachment.
	 *
	 * The attachment always leaves the queue, whatever happens: one that stayed
	 * queued would be handed out again and again.
	 *
	 * @param int $id Attachment ID.
	 */
	private function optimize_attachment( $id ) {
		$claimed = update_post_meta(
			$id,
			self::META_KEY_STATUS,
			self::STATUS_PROCESSING,
			self::STATUS_QUEUED
		);

		if ( ! $claimed ) {
			return;
		}

		try {
			$result = $this->compress( $id );
			if ( null === $result ) {
				// A direct media call owns this image. Recheck its remaining sizes later.
				update_post_meta(
					$id,
					self::META_KEY_STATUS,
					self::STATUS_QUEUED,
					self::STATUS_PROCESSING
				);
				return;
			}
			$status = $result['failed'] > 0 ? self::STATUS_FAILED : self::STATUS_DONE;
		} catch ( Exception $e ) {
			$result = array(
				'success'     => 0,
				'failed'      => 1,
				'message'     => $e->getMessage(),
				'size_change' => 0,
			);
			$status = self::STATUS_FAILED;
		}

		update_post_meta( $id, self::META_KEY_RESULT, $result );
		update_post_meta( $id, self::META_KEY_STATUS, $status );

		$compressor = $this->settings->get_compressor();
		if ( $compressor && $compressor->limit_reached() ) {
			$this->cancel();
		}
	}

	/**
	 * Compress an attachment and say what that came to.
	 *
	 * @param int $id Attachment ID.
	 * @return array|null Compression counts, size change and error details, or null if busy.
	 */
	public function compress( $id ) {
		return $this->run_locked( 'tinify_optimize_media_' . $id, 'compress_image', array( $id ) );
	}

	private function compress_image( $id ) {
		$active_sizes        = $this->settings->get_sizes();
		$active_tinify_sizes = $this->settings->get_active_tinify_sizes();

		$before = new Tiny_Image( $this->settings, $id );
		$before = $before->get_statistics( $active_sizes, $active_tinify_sizes );

		$tiny_image = new Tiny_Image( $this->settings, $id );

		$result = $tiny_image->compress();
		wp_update_attachment_metadata( $id, $tiny_image->get_wp_metadata() );

		$after = $tiny_image->get_statistics( $active_sizes, $active_tinify_sizes );

		return array(
			'success'         => isset( $result['success'] ) ? intval( $result['success'] ) : 0,
			'failed'          => isset( $result['failed'] ) ? intval( $result['failed'] ) : 0,
			'message'         => $tiny_image->get_latest_error(),
			'size_change'     => $after['compressed_total_size'] - $before['compressed_total_size'],
			'optimized_sizes' => $after['image_sizes_optimized'],
		);
	}
}
