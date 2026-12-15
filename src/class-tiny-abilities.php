<?php
/**
 * Abilities for the WordPress Abilities API (WordPress 6.9 and later), which
 * the MCP Adapter offers to MCP clients.
 *
 * They work like `wp tiny optimize`: one lists the images that still need
 * optimizing, the other optimizes one image, and the client goes through the
 * list itself.
 */
class Tiny_Abilities {
	const LIST_LIMIT = 100;

	/**
	 * Tinify Settings
	 *
	 * @var Tiny_Settings
	 */
	private $settings;

	public function __construct( $settings ) {
		$this->settings = $settings;
		add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
	}

	public function register() {
		wp_register_ability(
			'tinify/list-unoptimized-media',
			array(
				'label'               => __( 'List unoptimized images', 'tiny-compress-images' ),
				'description'         => __(
					'Lists the images that are not optimized yet and the credits needed for all.',
					'tiny-compress-images'
				),
				'category'            => 'site',
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'total'             => array( 'type' => 'integer' ),
						'estimated_credits' => array( 'type' => 'integer' ),
						'media_ids'         => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'integer' ),
							'description' => 'At most ' . self::LIST_LIMIT . ' of the total.',
						),
					),
				),
				'permission_callback' => array( $this, 'can_upload_files' ),
				'execute_callback'    => array( $this, 'list_unoptimized_media' ),
				'meta'                => array(
					'mcp'         => array( 'public' => true ),
					'annotations' => array( 'readonly' => true ),
				),
			)
		);

		wp_register_ability(
			'tinify/optimize-media',
			array(
				'label'               => __( 'Optimize image', 'tiny-compress-images' ),
				'description'         => __(
					'Optimizes one image with the settings of this site. Uses one credit per size.',
					'tiny-compress-images'
				),
				'category'            => 'site',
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
						'sizes_optimized' => array( 'type' => 'integer' ),
						'sizes_failed'    => array( 'type' => 'integer' ),
						'initial_bytes'   => array( 'type' => 'integer' ),
						'optimized_bytes' => array( 'type' => 'integer' ),
						'error'           => array( 'type' => array( 'string', 'null' ) ),
					),
				),
				'permission_callback' => array( $this, 'can_optimize_media' ),
				'execute_callback'    => array( $this, 'optimize_media' ),
				'meta'                => array(
					'mcp'         => array( 'public' => true ),
					'annotations' => array(
						'readonly'   => false,
						'idempotent' => true,
					),
				),
			)
		);
	}

	public function can_upload_files() {
		return current_user_can( 'upload_files' );
	}

	public function can_optimize_media( $input ) {
		return isset( $input['media_id'] )
			&& current_user_can( 'upload_files' )
			&& current_user_can( 'edit_post', intval( $input['media_id'] ) );
	}

	public function list_unoptimized_media() {
		$stats = Tiny_Bulk_Optimization::get_optimization_statistics( $this->settings );

		$ids = array();
		foreach ( $stats['available-for-optimization'] as $image ) {
			$ids[] = intval( $image['ID'] );
		}

		return array(
			'total'             => count( $ids ),
			'estimated_credits' => intval( $stats['estimated_credit_use'] ),
			'media_ids'         => array_slice( $ids, 0, self::LIST_LIMIT ),
		);
	}

	public function optimize_media( $input ) {
		$id = intval( $input['media_id'] );

		$mime_type = get_post_mime_type( $id );
		if ( ! in_array( $mime_type, Tiny_Image::compressible_mime_types(), true ) ) {
			return new WP_Error(
				'tinify_invalid_media',
				__( 'Not a valid media file.', 'tiny-compress-images' )
			);
		}

		if ( null === $this->settings->get_compressor() ) {
			return new WP_Error(
				'tinify_no_api_key',
				__(
					'Please register or provide an API key to start compressing images.',
					'tiny-compress-images'
				)
			);
		}

		$tiny_image = new Tiny_Image( $this->settings, $id );
		$result     = $tiny_image->compress();
		wp_update_attachment_metadata( $id, $tiny_image->get_wp_metadata() );

		$statistics = $tiny_image->get_statistics(
			$this->settings->get_sizes(),
			$this->settings->get_active_tinify_sizes()
		);

		return array(
			'media_id'        => $id,
			'sizes_optimized' => $result['success'],
			'sizes_failed'    => $result['failed'],
			'initial_bytes'   => $statistics['initial_total_size'],
			'optimized_bytes' => $statistics['compressed_total_size'],
			'error'           => $result['failed'] > 0 ? $tiny_image->get_latest_error() : null,
		);
	}
}
