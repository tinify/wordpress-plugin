<?php
/**
 * WordPress abilities and MCP tools for the Media Library.
 */
class Tiny_Abilities {
	const MEDIA   = 'tinify/optimize-media';
	const LIBRARY = 'tinify/optimize-library';

	private $settings;
	private $queue;

	public function __construct( $settings, $queue ) {
		$this->settings = $settings;
		$this->queue    = $queue;
	}

	public static function add_tools( $config ) {
		foreach ( array( self::MEDIA, self::LIBRARY ) as $ability ) {
			if ( ! in_array( $ability, $config['tools'], true ) ) {
				$config['tools'][] = $ability;
			}
		}
		return $config;
	}

	public function register() {
		$common = array(
			'category' => 'site',
			'meta'     => array(
				'mcp'         => array( 'public' => true ),
				'annotations' => array(
					'readonly'    => false,
					'destructive' => true,
					'open_world'  => true,
				),
			),
		);
		wp_register_ability(
			self::MEDIA,
			$common + array(
				'label'               => __( 'Optimize media image', 'tiny-compress-images' ),
				'description'         => __(
					'Optimize one attachment with the site’s Tinify settings. Uses Tinify credits.',
					'tiny-compress-images'
				),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'media_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'required'             => array( 'media_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'media_id'        => array( 'type' => 'integer' ),
						'status'          => array( 'type' => 'string' ),
						'sizes_optimized' => array( 'type' => 'integer' ),
						'sizes_failed'    => array( 'type' => 'integer' ),
						'bytes_saved'     => array( 'type' => 'integer' ),
						'message'         => array( 'type' => array( 'string', 'null' ) ),
					),
				),
				'permission_callback' => array( $this, 'can_optimize_media' ),
				'execute_callback'    => array( $this, 'optimize_media' ),
			)
		);
		wp_register_ability(
			self::LIBRARY,
			$common + array(
				'label'               => __( 'Optimize media library', 'tiny-compress-images' ),
				'description'         => __(
					'Preview credits, start, or check status. Call continue while needs_continue.',
					'tiny-compress-images'
				),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'mode' => array(
							'type' => 'string',
							'enum' => array( 'preview', 'start', 'status', 'continue' ),
						),
					),
					'required'             => array( 'mode' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'required'   => array( 'status' ),
					'properties' => array(
						'status'            => array( 'type' => 'string' ),
						'eligible_images'   => array( 'type' => 'integer' ),
						'estimated_credits' => array( 'type' => 'integer' ),
						'media_id'          => array( 'type' => array( 'integer', 'null' ) ),
						'counts'            => array( 'type' => 'object' ),
					),
				),
				'permission_callback' => array( $this, 'can_optimize_library' ),
				'execute_callback'    => array( $this, 'optimize_library' ),
			)
		);
	}

	public function can_optimize_library() {
		return current_user_can( 'upload_files' );
	}

	public function can_optimize_media( $input ) {
		return isset( $input['media_id'] ) && $this->can_optimize_library()
			&& current_user_can( 'edit_post', $input['media_id'] );
	}

	private function compressor_error() {
		if ( ! $this->settings->has_api_key() ) {
			return new WP_Error(
				'tinify_missing_key',
				__( 'Configure a Tinify API key first.', 'tiny-compress-images' )
			);
		}
		if ( ! $this->settings->get_compressor() ) {
			// Abilities may also run outside the usual REST, admin or CLI hooks.
			try {
				$this->settings->init_compressor();
			} catch ( Tiny_Exception $e ) {
				return new WP_Error( 'tinify_compressor_unavailable', $e->getMessage() );
			}
		}
		return null;
	}

	public function optimize_media( $input ) {
		$id   = (int) $input['media_id'];
		$mime = get_post_mime_type( $id );
		if ( 'attachment' !== get_post_type( $id )
			|| ! in_array( $mime, Tiny_Image::compressible_mime_types(), true ) ) {
			return new WP_Error(
				'tinify_invalid_media',
				__( 'Expected a supported image attachment.', 'tiny-compress-images' )
			);
		}
		$metadata = wp_get_attachment_metadata( $id );
		if ( empty( $metadata['file'] )
			&& ( 'image/jxl' !== $mime || ! get_post_meta( $id, '_wp_attached_file', true ) ) ) {
			return new WP_Error(
				'tinify_missing_metadata',
				__( 'Attachment file metadata is missing.', 'tiny-compress-images' )
			);
		}
		$error = $this->compressor_error();
		if ( $error ) {
			return $error;
		}

		$result = $this->queue->compress( $id );
		if ( null === $result ) {
			return new WP_Error(
				'tinify_media_busy',
				__( 'This image is being optimized.', 'tiny-compress-images' )
			);
		}

		if ( $result['failed'] ) {
			$status = $result['success'] ? 'partial' : 'failed';
		} elseif ( $result['success'] ) {
			$status = 'optimized';
		} else {
			$status = $result['optimized_sizes'] ? 'already_optimized' : 'no_eligible_sizes';
		}
		return array(
			'media_id'        => $id,
			'status'          => $status,
			'sizes_optimized' => $result['success'],
			'sizes_failed'    => $result['failed'],
			'bytes_saved'     => -$result['size_change'],
			'message'         => $result['failed'] ? $result['message'] : null,
		);
	}

	public function optimize_library( $input ) {
		switch ( $input['mode'] ) {
			case 'preview':
				$stats = Tiny_Bulk_Optimization::get_optimization_statistics( $this->settings );
				return array(
					'status'            => 'preview',
					'eligible_images'   => count( $stats['available-for-optimization'] ),
					'estimated_credits' => $stats['estimated_credit_use'],
				);
			case 'status':
				return array(
					'status' => $this->queue->queue_state(),
					'counts' => $this->queue->get_queue_counts(),
				);
			case 'start':
			case 'continue':
				$error = $this->compressor_error();
				if ( $error ) {
					return $error;
				}
				if ( 'start' === $input['mode'] ) {
					return array( 'status' => $this->queue->start_library() );
				}
				$state = $this->queue->queue_state();
				if ( 'needs_continue' !== $state ) {
					return array( 'status' => $state );
				}
				$id = $this->queue->optimize_next();
				return array(
					'status'   => $this->queue->queue_state(),
					'media_id' => $id,
				);
			default:
				return new WP_Error(
					'tinify_invalid_mode',
					__( 'Unknown bulk optimization mode.', 'tiny-compress-images' )
				);
		}
	}
}
