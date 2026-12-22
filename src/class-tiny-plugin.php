<?php
/*
* Tiny Compress Images - WordPress plugin.
* Copyright (C) 2015-2023 Tinify B.V.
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
class Tiny_Plugin extends Tiny_WP_Base {
	const VERSION         = '3.9.1';
	const MEDIA_COLUMN    = self::NAME;
	const DATETIME_FORMAT = 'Y-m-d G:i:s';

	/** @var Tiny_Settings */
	private $settings;

	/**
	 * Background process
	 *
	 * @var Tiny_Background_Optimize
	 */
	private $background_optimizer;

	/** @var Tiny_Dashboard */
	private $dashboard;

	public static function jpeg_quality() {
		return 85;
	}

	public static function version() {
		/*
		Avoid using get_plugin_data() because it is not loaded early enough
			in xmlrpc.php. */
		return self::VERSION;
	}

	public function __construct() {
		parent::__construct();
		$this->settings = new Tiny_Settings();
		new Tiny_Conversion( $this->settings );
		$this->background_optimizer = new Tiny_Background_Optimize( $this->settings );
		$this->dashboard            = new Tiny_Dashboard(
			$this->settings,
			$this->background_optimizer
		);
	}

	public function set_compressor( $compressor ) {
		$this->settings->set_compressor( $compressor );
	}

	public function init() {
		add_filter(
			'jpeg_quality',
			$this->get_static_method( 'jpeg_quality' )
		);

		add_filter(
			'wp_editor_set_quality',
			$this->get_static_method( 'jpeg_quality' )
		);

		add_filter(
			'wp_generate_attachment_metadata',
			$this->get_method( 'process_attachment' ),
			10,
			2
		);

		add_action(
			'rest_after_insert_attachment',
			$this->get_method( 'skip_compression_until_browser_uploaded_sizes' ),
			10,
			2
		);

		add_action( 'delete_attachment', $this->get_method( 'clean_attachment' ), 10, 2 );

		add_action(
			'tiny_image_before_compression',
			$this->get_method( 'backup_original_image' ),
			10,
			2
		);

		load_plugin_textdomain(
			self::NAME,
			false,
			dirname( plugin_basename( __FILE__ ) ) . '/languages'
		);

		$this->tiny_compatibility();
		new Tiny_Onboarding( $this->settings );
	}

	public function cli_init() {
		Tiny_CLI::register_command( $this->settings );
	}

	public function ajax_init() {
		add_filter(
			'wp_ajax_tiny_async_optimize_upload_new_media',
			$this->get_method( 'compress_on_upload' )
		);

		add_action(
			'wp_ajax_tiny_compress_image_from_library',
			$this->get_method( 'compress_image_from_library' )
		);

		add_action(
			'wp_ajax_tiny_bulk_queue_start',
			$this->get_method( 'ajax_bulk_queue_start' )
		);

		add_action(
			'wp_ajax_tiny_bulk_queue_status',
			$this->get_method( 'ajax_bulk_queue_status' )
		);

		add_action(
			'wp_ajax_tiny_bulk_queue_cancel',
			$this->get_method( 'ajax_bulk_queue_cancel' )
		);

		add_action(
			'wp_ajax_tiny_bulk_queue_optimize_next',
			$this->get_method( 'ajax_bulk_queue_optimize_next' )
		);

		add_action(
			'wp_ajax_tiny_get_compression_status',
			$this->get_method( 'ajax_compression_status' )
		);

		add_action(
			'wp_ajax_tiny_mark_image_as_compressed',
			$this->get_method( 'mark_image_as_compressed' )
		);

		add_action(
			'wp_ajax_tiny_restore_backup',
			$this->get_method( 'restore_backup_image' )
		);

		/*
		When touching any functionality linked to image compressions when
			uploading images make sure it also works with XML-RPC. See README. */
		add_filter(
			'wp_ajax_nopriv_tiny_rpc',
			$this->get_method( 'process_rpc_request' )
		);

		if ( $this->settings->compress_wr2x_images() ) {
			add_action(
				'wr2x_upload_retina',
				$this->get_method( 'compress_original_retina_image' ),
				10,
				2
			);

			add_action(
				'wr2x_retina_file_added',
				$this->get_method( 'compress_retina_image' ),
				10,
				3
			);

			add_action(
				'wr2x_retina_file_removed',
				$this->get_method( 'remove_retina_image' ),
				10,
				2
			);
		}
	}

	public function admin_init() {
		add_action(
			'admin_enqueue_scripts',
			$this->get_method( 'enqueue_scripts' )
		);

		add_action(
			'admin_action_tiny_bulk_action',
			$this->get_method( 'media_library_bulk_action' )
		);

		add_action(
			'admin_action_-1',
			$this->get_method( 'media_library_bulk_action' )
		);

		add_action(
			'admin_action_tiny_bulk_mark_compressed',
			$this->get_method( 'media_library_bulk_action' )
		);

		add_filter(
			'manage_media_columns',
			$this->get_method( 'add_media_columns' )
		);

		add_action(
			'manage_media_custom_column',
			$this->get_method( 'render_media_column' ),
			10,
			2
		);

		add_action(
			'attachment_submitbox_misc_actions',
			$this->get_method( 'show_media_info' )
		);

		$plugin = plugin_basename(
			dirname( __DIR__ ) . '/tiny-compress-images.php'
		);

		add_filter(
			"plugin_action_links_$plugin",
			$this->get_method( 'add_plugin_links' )
		);

		$this->tiny_compatibility();

		Tiny_Logger::init();
	}

	public function admin_menu() {
		add_media_page(
			__( 'Bulk Optimization', 'tiny-compress-images' ),
			esc_html__( 'Bulk TinyPNG', 'tiny-compress-images' ),
			'upload_files',
			'tiny-bulk-optimization',
			$this->get_method( 'render_bulk_optimization_page' )
		);
	}

	public function add_plugin_links( $current_links ) {
		$additional = array(
			'settings' => sprintf(
				'<a href="options-general.php?page=tinify">%s</a>',
				esc_html__( 'Settings', 'tiny-compress-images' )
			),
			'bulk'     => sprintf(
				'<a href="upload.php?page=tiny-bulk-optimization">%s</a>',
				esc_html__( 'Bulk TinyPNG', 'tiny-compress-images' )
			),
		);
		return array_merge( $additional, $current_links );
	}

	public function tiny_compatibility() {
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			new Tiny_WPML();
		}

		if ( Tiny_AS3CF::is_active() ) {
			new Tiny_AS3CF( $this->settings );
		}

		new Tiny_WooCommerce();
	}

	public function compress_original_retina_image( $attachment_id, $path ) {
		$tiny_image = new Tiny_Image( $this->settings, $attachment_id );
		$tiny_image->compress_retina( 'original_wr2x', $path );
	}

	public function compress_retina_image( $attachment_id, $path, $size_name ) {
		$tiny_image = new Tiny_Image( $this->settings, $attachment_id );
		$tiny_image->compress_retina( $size_name . '_wr2x', $path );
	}

	public function remove_retina_image( $attachment_id, $path ) {
		$tiny_image = new Tiny_Image( $this->settings, $attachment_id );
		$tiny_image->remove_retina_metadata();
	}

	public function enqueue_scripts( $hook ) {
		wp_enqueue_style(
			self::NAME . '_admin',
			plugins_url( '/css/admin.css', __FILE__ ),
			array(),
			self::version()
		);

		wp_register_script(
			self::NAME . '_admin',
			plugins_url( '/js/admin.js', __FILE__ ),
			array(),
			self::version(),
			true
		);

		/* The user's admin language, which number_format_i18n() uses too. Before WordPress 4.7 only the site has one. */
		$locale = function_exists( 'get_user_locale' ) ? get_user_locale() : get_locale();

		// WordPress < 3.3 does not handle multidimensional arrays
		wp_localize_script(
			self::NAME . '_admin',
			'tinyCompress',
			array(
				'nonce'                  => wp_create_nonce( 'tiny-compress' ),
				'wpVersion'              => self::wp_version(),
				'pluginVersion'          => self::version(),
				'L10nNoActionTaken'      => __(
					'No action taken',
					'tiny-compress-images'
				),
				'L10nBulkAction'         => __( 'Compress Images', 'tiny-compress-images' ),
				'L10nBulkMarkCompressed' => __(
					'Mark as Compressed',
					'tiny-compress-images'
				),
				'L10nCompressing'        => __( 'Compressing', 'tiny-compress-images' ),
				'L10nPause'              => __( 'Pause', 'tiny-compress-images' ),
				'L10nPausing'            => __( 'Pausing...', 'tiny-compress-images' ),
				/* translators: %1$s: compressed size, e.g. 1.4 MB, %2$s: percentage saved, e.g. 56% */
				'L10nSmaller'            => __( '%1$s, %2$s smaller', 'tiny-compress-images' ),
				/* translators: %s: number of images still to compress */
				'L10nToGo'               => __( '%s to go', 'tiny-compress-images' ),
				/* translators: %s: number of images still to compress */
				'L10nToCompress'         => __( '%s to compress', 'tiny-compress-images' ),
				'L10nLessThanMinute'     => __(
					'Less than a minute left.',
					'tiny-compress-images'
				),
				/* translators: %s: number of minutes, with the unit abbreviated so it needs no plural */
				'L10nMinutesLeft'        => __( 'About %s min left.', 'tiny-compress-images' ),
				/* translators: %s: number of hours, with the unit abbreviated so it needs no plural */
				'L10nHoursLeft'          => __( 'About %s h left.', 'tiny-compress-images' ),
				/* translators: %1$s: bytes saved, e.g. 14.9 MB, %2$s: number of credits used */
				'L10nRunStatus'          => __(
					'%1$s saved so far. Credits used: %2$s.',
					'tiny-compress-images'
				),
				/*
				 * For Intl.NumberFormat, which only takes the language and region:
				 * WordPress variants like pt_PT_ao90 make it throw.
				 */
				'locale'                 => implode(
					'-',
					array_slice( explode( '_', $locale ), 0, 2 )
				),
				'L10nUnits'              => array(
					_x( 'B', 'unit symbol' ),
					_x( 'KB', 'unit symbol' ),
					_x( 'MB', 'unit symbol' ),
					_x( 'GB', 'unit symbol' ),
					_x( 'TB', 'unit symbol' ),
				),
				'L10nInternalError'      => __( 'Internal error', 'tiny-compress-images' ),
				'L10nBackgroundNotice'   => __(
					// phpcs:ignore Generic.Files.LineLength
					'Optimization continues in the background. You can close this page and come back later.',
					'tiny-compress-images'
				),
				'L10nInPageNotice'       => __(
					// phpcs:ignore Generic.Files.LineLength
					'For the plugin to do the work, you need to keep this page open. But no worries: when stopped, you can continue where you left off!',
					'tiny-compress-images'
				),
			)
		);

		wp_enqueue_script( self::NAME . '_admin' );

		if ( 'media_page_tiny-bulk-optimization' == $hook ) {
			wp_enqueue_style(
				self::NAME . '_tiny_bulk_optimization',
				plugins_url( '/css/bulk-optimization.css', __FILE__ ),
				array(),
				self::version()
			);

			wp_register_script(
				self::NAME . '_tiny_bulk_optimization',
				plugins_url( '/js/bulk-optimization.js', __FILE__ ),
				array(),
				self::version(),
				true
			);

			wp_enqueue_script( self::NAME . '_tiny_bulk_optimization' );
		}
	}

	/**
	 * Since WordPress 7.1 the browser can create the image sizes. It uploads
	 * the image with `generate_sub_sizes` set to false and the sizes after that.
	 * WordPress applies `wp_generate_attachment_metadata` to the upload without
	 * sizes and again once all sizes are there. Only the second one is compressed.
	 *
	 * @param WP_Post         $attachment The uploaded attachment
	 * @param WP_REST_Request $request    The upload request
	 */
	public function skip_compression_until_browser_uploaded_sizes( $attachment, $request ) {
		if ( false === $request->get_param( 'generate_sub_sizes' ) ) {
			remove_filter(
				'wp_generate_attachment_metadata',
				$this->get_method( 'process_attachment' ),
				10
			);
		}
	}

	public function process_attachment( $metadata, $attachment_id ) {
		if ( $this->settings->auto_compress_enabled() ) {
			if (
				$this->settings->background_compress_enabled()
			) {
				$this->async_compress_on_upload( $metadata, $attachment_id );
			} else {
				return $this->blocking_compress_on_upload( $metadata, $attachment_id );
			}
		}

		return $metadata;
	}

	public function blocking_compress_on_upload( $metadata, $attachment_id ) {
		if ( is_array( $metadata ) ) {
			$tiny_image = new Tiny_Image( $this->settings, $attachment_id, $metadata );

			Tiny_Logger::debug(
				'blocking compress on upload',
				array(
					'image_id' => $attachment_id,
				)
			);

			$result = $tiny_image->compress();
			return $tiny_image->get_wp_metadata();
		} else {
			return $metadata;
		}
	}

	public function async_compress_on_upload( $metadata, $attachment_id ) {
		$context     = 'wp';
		$action      = 'tiny_async_optimize_upload_new_media';
		$_ajax_nonce = wp_create_nonce( 'new_media-' . $attachment_id );
		$body        = compact( 'action', '_ajax_nonce', 'metadata', 'attachment_id', 'context' );

		$args = array(
			'timeout'   => 0.01,
			'blocking'  => false,
			'body'      => $body,
			'cookies'   => isset( $_COOKIE ) && is_array( $_COOKIE ) ? $_COOKIE : array(),
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
		);

		if ( defined( 'XMLRPC_REQUEST' ) && get_current_user_id() ) {
			/* We generate a hash to be used for the transient we use to store the current user. */
			$rpc_hash = md5( maybe_serialize( $body ) );

			$args['body']['tiny_rpc_action'] = $args['body']['action'];
			/* We set a different action to make sure that all RPC requests are first validated. */
			$args['body']['action']         = 'tiny_rpc';
			$args['body']['tiny_rpc_hash']  = $rpc_hash;
			$args['body']['tiny_rpc_nonce'] = wp_create_nonce( 'tiny_rpc_' . $rpc_hash );

			/*
				We can't use cookies here, so we save the user id in a transient
				so that we can retrieve it again when processing the RPC request.
				We should be able to use a relatively short timeout, as the request
				should be processed directly afterwards.
			*/
			set_transient( 'tiny_rpc_' . $rpc_hash, get_current_user_id(), 10 );
		}

		Tiny_Logger::debug(
			'remote post',
			array(
				'image_id' => $attachment_id,
			)
		);

		if ( getenv( 'WORDPRESS_HOST' ) !== false ) {
			wp_remote_post( getenv( 'WORDPRESS_HOST' ) . '/wp-admin/admin-ajax.php', $args );
		} else {
			wp_remote_post( admin_url( 'admin-ajax.php' ), $args );
		}
	}

	public function process_rpc_request() {
		if (
			empty( $_POST['tiny_rpc_action'] ) ||
			empty( $_POST['tiny_rpc_hash'] )
		) {
			exit();
		}

		$rpc_hash = sanitize_key( wp_unslash( $_POST['tiny_rpc_hash'] ) );
		if ( 32 !== strlen( $rpc_hash ) ) {
			exit();
		}

		$user_id = absint( get_transient( 'tiny_rpc_' . $rpc_hash ) );
		$user    = $user_id ? get_userdata( $user_id ) : false;

		/* We no longer need the transient. */
		delete_transient( 'tiny_rpc_' . $rpc_hash );

		if ( ! $user || ! $user->exists() ) {
			exit();
		}
		wp_set_current_user( $user_id );

		if ( ! check_ajax_referer( 'tiny_rpc_' . $rpc_hash, 'tiny_rpc_nonce', false ) ) {
			exit();
		}

		/* Now that everything is checked, perform the actual action. */
		$action = sanitize_key( wp_unslash( $_POST['tiny_rpc_action'] ) );
		unset(
			$_POST['action'],
			$_POST['tiny_rpc_action'],
			$_POST['tiny_rpc_id'],
			$_POST['tiny_rpc_nonce']
		);
		do_action( 'wp_ajax_' . $action );
	}

	public function compress_on_upload() {
		$nonce         = isset( $_POST['_ajax_nonce'] ) ?
			sanitize_key( wp_unslash( $_POST['_ajax_nonce'] ) ) : '';
		$attachment_id = isset( $_POST['attachment_id'] ) ?
			intval( wp_unslash( $_POST['attachment_id'] ) ) : 0;

		if ( ! wp_verify_nonce( $nonce, 'new_media-' . $attachment_id ) ) {
			exit;
		}
		if ( current_user_can( 'upload_files' ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$metadata = isset( $_POST['metadata'] ) ? wp_unslash( $_POST['metadata'] ) : array();
			if ( is_array( $metadata ) ) {
				$tiny_image = new Tiny_Image( $this->settings, $attachment_id, $metadata );

				Tiny_Logger::debug(
					'compress on upload',
					array(
						'image_id' => $attachment_id,
					)
				);

				$result = $tiny_image->compress();
				// The wp_update_attachment_metadata call is thrown because the
				// dimensions of the original image can change. This will then
				// trigger other plugins and can result in unexpected behaviour and
				// further changes to the image. This may require another approach.
				// Note that as of WP 5.3 it is advised to not hook into this filter
				// anymore, so other plugins are less likely to be triggered.
				wp_update_attachment_metadata( $attachment_id, $tiny_image->get_wp_metadata() );
			}
		}
		exit();
	}

	/**
	 * Validates AJAX request for attachment operations.
	 *
	 * @since 3.0.0
	 *
	 * @return array Either error array ['error' => 'message']
	 *               or success array ['data' => [$id, $metadata]]
	 */
	private function validate_ajax_attachment_request() {
		check_ajax_referer( 'tiny-compress', '_nonce' );

		if ( ! current_user_can( 'upload_files' ) ) {
			return array(
				'error' => esc_html__(
					"You don't have permission to upload files.",
					'tiny-compress-images'
				),
			);
		}
		if ( empty( $_POST['id'] ) ) {
			return array(
				'error' => esc_html__(
					'Not a valid media file.',
					'tiny-compress-images'
				),
			);
		}
		$id       = intval( $_POST['id'] );
		$metadata = wp_get_attachment_metadata( $id );
		if ( ! is_array( $metadata ) && 'image/jxl' === get_post_mime_type( $id ) ) {
			// Before WordPress 6.0, a JPEG XL has no attachment metadata.
			$metadata = array();
		}
		if ( ! is_array( $metadata ) ) {
			return array(
				'error' => esc_html__(
					'Could not find metadata of media file.',
					'tiny-compress-images'
				),
			);
		}

		return array(
			'data' => array( $id, $metadata ),
		);
	}

	public function compress_image_from_library() {
		$response = $this->validate_ajax_attachment_request();
		if ( isset( $response['error'] ) ) {
			echo esc_html( $response['error'] );
			exit();
		}
		list($id, $metadata) = $response['data'];

		Tiny_Logger::debug(
			'compress from library',
			array(
				'image_id' => $id,
			)
		);

		$tiny_image = new Tiny_Image( $this->settings, $id, $metadata );
		try {
			$tiny_image->compress();
		} catch ( Throwable $e ) {
			// Never matches before PHP 7, the error is then only in the PHP log.
			Tiny_Logger::error(
				'compress from library crashed',
				array(
					'image_id' => $id,
					'error'    => $e->getMessage(),
					'file'     => $e->getFile(),
					'line'     => $e->getLine(),
				)
			);
			throw $e;
		}

		// The wp_update_attachment_metadata call is thrown because the
		// dimensions of the original image can change. This will then
		// trigger other plugins and can result in unexpected behaviour and
		// further changes to the image. This may require another approach.
		// Note that as of WP 5.3 it is advised to not hook into this filter
		// anymore, so other plugins are less likely to be triggered.
		wp_update_attachment_metadata( $id, $tiny_image->get_wp_metadata() );

		$this->render_compress_details( $tiny_image );

		exit();
	}

	/**
	 * What the bulk optimization page shows about an image once it is done.
	 *
	 * @param Tiny_Image $tiny_image The image as it is after compressing.
	 * @param array      $result     What compressing it came to: at least
	 *                               'success', 'failed', 'message' and
	 *                               'size_change'.
	 * @return array
	 */
	private function bulk_image_result( $tiny_image, array $result ) {
		$image_statistics = $tiny_image->get_statistics(
			$this->settings->get_sizes(),
			$this->settings->get_active_tinify_sizes()
		);

		$result['optimized_total_size'] = size_format(
			$image_statistics['compressed_total_size'],
			1
		);

		$result['savings'] = $tiny_image->get_savings( $image_statistics );

		return $result;
	}

	/**
	 * Retrieves images available for optimization and
	 * queues them for optimization
	 */
	public function ajax_bulk_queue_start() {
		if ( ! check_ajax_referer( 'tiny-compress', '_nonce', false ) ||
			! current_user_can( 'upload_files' ) ) {
			status_header( 403 );
			wp_die( -1, 403 );
		}

		/* A run that is still going is followed, not restarted. */
		if ( $this->background_optimizer->is_running() ) {
			wp_send_json_success( array( 'background' => true ) );
		}

		$stats        = Tiny_Bulk_Optimization::get_optimization_statistics( $this->settings );
		$ids          = wp_list_pluck( $stats['available-for-optimization'], 'ID' );
		$has_loopback = $this->background_optimizer->loopback();

		Tiny_Logger::debug(
			'bulk optimize starting',
			array(
				'in_background' => $has_loopback,
				'image_count'   => count( $ids ),
			)
		);

		if ( $has_loopback ) {
			// if loopback is supported, will optimize in background
			$this->background_optimizer->start( $ids );
		} else {
			// if not, waits for request from front-end
			$this->background_optimizer->queue( $ids );
		}

		wp_send_json_success( array( 'background' => $has_loopback ) );
	}

	/**
	 * Optimize the next queued image
	 *
	 * Used by front-end queue handler
	 * hooked in wp_ajax_tiny_bulk_queue_optimize_next
	 *
	 * @see src/js/bulk-optimization.js - optimizeInPage()
	 */
	public function ajax_bulk_queue_optimize_next() {
		if ( ! check_ajax_referer( 'tiny-compress', '_nonce', false ) ||
			! current_user_can( 'upload_files' ) ) {
			status_header( 403 );
			wp_die( -1, 403 );
		}

		$next_image = $this->background_optimizer->optimize_next();
		Tiny_Logger::debug(
			'bulk optimize_next',
			array(
				'optimized next image' => $next_image,
			)
		);

		wp_send_json_success(
			array( 'optimized' => $next_image )
		);
	}

	/**
	 * Show a running background optimize status if any is running
	 */
	public function ajax_bulk_queue_status() {
		if ( ! check_ajax_referer( 'tiny-compress', '_nonce', false ) ||
			! current_user_can( 'upload_files' ) ) {
			status_header( 403 );
			wp_die( -1, 403 );
		}

		$ids = isset( $_POST['ids'] ) ?
			explode( ',', sanitize_text_field( wp_unslash( $_POST['ids'] ) ) )
			: array();

		$running = $this->background_optimizer->is_running();

		$items = array();
		foreach ( $this->background_optimizer->get_results( $ids ) as $id => $item ) {
			if ( is_array( $item['result'] ) ) {
				$item['result'] = $this->bulk_image_result(
					new Tiny_Image( $this->settings, $id ),
					array_merge(
						array(
							'success'     => 0,
							'failed'      => 0,
							'message'     => null,
							'size_change' => 0,
						),
						$item['result']
					)
				);
			}

			$items[ $id ] = $item;
		}

		wp_send_json_success(
			array(
				'running'           => $running,
				'items'             => $items,
				'compression_count' => intval( $this->settings->get_compression_count() ),
			)
		);
	}

	public function ajax_bulk_queue_cancel() {
		if ( ! check_ajax_referer( 'tiny-compress', '_nonce', false ) ||
			! current_user_can( 'upload_files' ) ) {
			status_header( 403 );
			wp_die( -1, 403 );
		}

		$this->background_optimizer->cancel();

		wp_send_json_success();
	}

	public function ajax_compression_status() {
		$response = $this->validate_ajax_attachment_request();

		if ( isset( $response['error'] ) ) {
			echo esc_html( $response['error'] );
			exit();
		}
		list($id, $metadata) = $response['data'];

		$tiny_image = new Tiny_Image( $this->settings, $id, $metadata );

		$this->render_compress_details( $tiny_image );

		exit();
	}

	public function media_library_bulk_action() {
		$valid_actions = array( 'tiny_bulk_action', 'tiny_bulk_mark_compressed' );
		$action        = isset( $_REQUEST['action'] ) ?
			sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		$action2       = isset( $_REQUEST['action2'] ) ?
			sanitize_key( wp_unslash( $_REQUEST['action2'] ) ) : '';

		if (
			! in_array( $action, $valid_actions, true ) &&
			! in_array( $action2, $valid_actions, true )
		) {
			return;
		}
		$media = isset( $_REQUEST['media'] ) ?
			array_map( 'intval', wp_unslash( (array) $_REQUEST['media'] ) )
			: array();
		if ( empty( $media ) ) {
			$_REQUEST['action'] = '';
			return;
		}
		check_admin_referer( 'bulk-media' );
		$ids      = implode( '-', $media );
		$location = 'upload.php?mode=list&ids=' . $ids;

		$location = add_query_arg( 'action', $action, $location );
		$location = add_query_arg( '_tiny_nonce', wp_create_nonce( 'tiny-bulk-ids' ), $location );

		if ( ! empty( $_REQUEST['paged'] ) ) {
			$location = add_query_arg( 'paged', absint( $_REQUEST['paged'] ), $location );
		}
		if ( ! empty( $_REQUEST['s'] ) ) {
			$location = add_query_arg(
				's',
				sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ),
				$location
			);
		}
		if ( ! empty( $_REQUEST['m'] ) ) {
			$location = add_query_arg(
				'm',
				sanitize_text_field( wp_unslash( $_REQUEST['m'] ) ),
				$location
			);
		}

		wp_safe_redirect( admin_url( $location ) );
		exit();
	}

	public function add_media_columns( $columns ) {
		$columns[ self::MEDIA_COLUMN ] = esc_html__( 'Compression', 'tiny-compress-images' );
		return $columns;
	}

	public function render_media_column( $column, $id ) {
		if ( self::MEDIA_COLUMN === $column ) {
			$tiny_image = new Tiny_Image( $this->settings, $id );
			if ( $tiny_image->file_type_allowed() ) {
				echo '<div class="tiny-ajax-container" data-tiny-media-id="' . absint( $id ) . '">';
				$this->render_compress_details( $tiny_image );
				echo '</div>';
			}
		}
	}

	public function show_media_info() {
		global $post;
		$tiny_image = new Tiny_Image( $this->settings, $post->ID );
		if ( $tiny_image->file_type_allowed() ) {
			echo '<div class="misc-pub-section tiny-compress-images">';
			echo '<h4>';
			esc_html_e( 'Image optimization', 'tiny-compress-images' );
			echo '</h4>';
			echo '<div class="tiny-ajax-container" data-tiny-media-id="';
			echo absint( $post->ID ) . '">';
			$this->render_compress_details( $tiny_image );
			echo '</div>';
			echo '</div>';
		}
	}

	private function render_compress_details( $tiny_image ) {
		$images_to_compress = array();

		if ( ! empty( $_GET['ids'] ) ) {
			$nonce = isset( $_GET['_tiny_nonce'] ) ?
				sanitize_key( wp_unslash( $_GET['_tiny_nonce'] ) ) : '';

			if ( $nonce && wp_verify_nonce( $nonce, 'tiny-bulk-ids' ) ) {
				$request_ids        = sanitize_text_field( wp_unslash( $_GET['ids'] ) );
				$images_to_compress = array_map( 'intval', explode( '-', $request_ids ) );
			}
		}

		$in_progress = $tiny_image->filter_image_sizes( 'in_progress' );
		if ( count( $in_progress ) > 0 ) {
			include __DIR__ . '/views/compress-details-processing.php';
		} else {
			include __DIR__ . '/views/compress-details.php';
		}
	}

	public function render_bulk_optimization_page() {
		$stats = Tiny_Bulk_Optimization::get_optimization_statistics( $this->settings );
		/* Refreshes the credits left before the page reads them. */
		$this->settings->get_compressor()->get_status();

		$widget            = $this->dashboard->get_widget_data( $stats );
		$state             = $widget['state'];
		$compression_count = intval( $this->settings->get_compression_count() );

		/* Without image sizes to compress, nothing is left and the widget data says done. */
		if ( 'done' === $state && 0 === count( $this->settings->get_active_tinify_sizes() ) ) {
			$state = 'no_sizes';
		}

		/* The dashboard widget links here with a nonce to start right away. */
		$start_on_load = isset( $_GET['start'], $_GET['_wpnonce'] ) && wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ),
			'tiny-bulk-start'
		);

		include __DIR__ . '/views/bulk-optimization.php';
	}

	/**
	 * Deletes the converted files and the backup when an attachment is deleted,
	 * unless another attachment uses the same file.
	 *
	 * Hooked to the `delete_attachment` action.
	 *
	 * @see https://developer.wordpress.org/reference/hooks/delete_attachment/
	 *
	 * @param int $post_id
	 *
	 * @return void
	 */
	public function clean_attachment( $post_id ) {
		$tiny_image = new Tiny_Image( $this->settings, $post_id );
		$tiny_image->cleanup_image();
	}

	/**
	 * Creates a backup of an image size before compression.
	 *
	 * Hooked to the `tiny_image_before_compression` action. Only creates
	 * a backup for the original image size when the backup setting is enabled.
	 * The backup is stored under {upload_dir}/tinify_backup/, preserving the
	 * original path structure relative to the uploads base directory.
	 *
	 * When an unscaled original exists, that is backed up instead of the
	 * scaled version.
	 *
	 * @since 3.7.0
	 *
	 * @param int       $attachment_id The ID of the attachment
	 * @return bool             return true on backup created
	 */
	public function backup_original_image( $attachment_id, $wp_metadata = null ) {
		if ( ! $this->settings->get_backup_enabled() ) {
			return false;
		}

		Tiny_Logger::debug( 'create backup', array( 'image_id' => $attachment_id ) );

		$tiny_image = new Tiny_Image( $this->settings, $attachment_id, $wp_metadata );
		$created    = $tiny_image->create_backup();

		Tiny_Logger::debug(
			'create backup finished',
			array(
				'image_id' => $attachment_id,
				'created'  => $created,
			)
		);

		return $created;
	}

	/**
	 * Runs on uninstall
	 *
	 * @return void
	 */
	public static function uninstall() {
		Tiny_Apache_Rewrite::uninstall_rules();
		Tiny_Background_Optimize::clear();
	}

	/**
	 * Restores the original image from its backup via AJAX.
	 *
	 * Validates the request, calls restore_backup() on the image, then
	 * re-renders the compression details partial in the response.
	 *
	 * @since 3.7.0
	 *
	 * @return void
	 */
	public function restore_backup_image() {
		$response = $this->validate_ajax_attachment_request();
		if ( isset( $response['error'] ) ) {
			status_header( 400 );
			echo esc_html( $response['error'] );
			exit();
		}

		list($id, $metadata) = $response['data'];
		$tiny_image          = new Tiny_Image( $this->settings, $id, $metadata );

		if ( ! $tiny_image->restore_backup() ) {
			status_header( 500 );
			echo esc_html__(
				'Could not restore backup. The backup file may not exist or could not be written.',
				'tiny-compress-images'
			);
			exit();
		}

		$this->render_compress_details( $tiny_image );

		exit();
	}

	public function mark_image_as_compressed() {
		$response = $this->validate_ajax_attachment_request();
		if ( isset( $response['error'] ) ) {
			echo esc_html( $response['error'] );
			exit();
		}

		list($id, $metadata) = $response['data'];
		$tiny_image          = new Tiny_Image( $this->settings, $id, $metadata );
		$tiny_image->mark_as_compressed();

		$this->render_compress_details( $tiny_image );

		exit();
	}
}
