<?php

require_once dirname( __FILE__ ) . '/TinyTestCase.php';

class Tiny_Abilities_Test extends Tiny_TestCase {
	private $settings;
	private $compressor;
	private $subject;

	public function set_up() {
		parent::set_up();
		$this->wp->addMethod( 'wp_register_ability' );
		$this->wp->addOption( 'tinypng_sizes', array( Tiny_Image::ORIGINAL => 'on' ) );

		$this->compressor = $this->createMock( Tiny_Compress::class );
		$this->settings   = new Tiny_Settings();
		$this->settings->set_compressor( $this->compressor );
		$this->subject = new Tiny_Abilities( $this->settings );
	}

	/**
	 * A PNG attachment with only the original size, which exists on disk.
	 */
	private function create_png_attachment() {
		$this->wp->stub( 'get_post_mime_type', function () {
			return 'image/png';
		} );
		$this->wp->stub( 'wp_get_attachment_metadata', function () {
			return array(
				'width'  => 1256,
				'height' => 1256,
				'file'   => '2025/07/test.png',
				'sizes'  => array(),
			);
		} );
		$this->wp->createImage( 137856, '2025/07', 'test.png' );
	}

	/**
	 * Makes the media library hold the given number of unoptimized images.
	 */
	private function create_unoptimized_library( $image_count ) {
		if ( ! defined( 'ARRAY_A' ) ) {
			define( 'ARRAY_A', 'ARRAY_A' );
		}

		$rows = array();
		for ( $id = $image_count; $id >= 1; $id-- ) {
			$file = 'image-' . $id . '.png';
			$this->wp->createImage( 1000, '2025/07', $file );
			$rows[] = array(
				'ID'                     => (string) $id,
				'post_title'             => 'image-' . $id,
				'meta_value'             => serialize(
					array(
						'width'  => 100,
						'height' => 100,
						'file'   => '2025/07/' . $file,
						'sizes'  => array(),
					)
				),
				'unique_attachment_name' => '2025/07/' . $file,
				'tiny_meta_value'        => null,
			);
		}

		global $wpdb;
		$wpdb = $this->getMockBuilder( stdClass::class )
			->addMethods( array( 'get_results' ) )
			->getMock();
		$wpdb->posts    = 'wp_posts';
		$wpdb->postmeta = 'wp_postmeta';
		$wpdb->method( 'get_results' )->willReturn( $rows );
	}

	public function test_registers_when_the_abilities_api_starts() {
		$this->assertContains(
			array( 'wp_abilities_api_init', array( $this->subject, 'register' ) ),
			$this->wp->getCalls( 'add_action' )
		);
	}

	public function test_registers_both_abilities() {
		$this->subject->register();

		$calls = $this->wp->getCalls( 'wp_register_ability' );
		$this->assertSame( 'tinify/list-unoptimized-media', $calls[0][0] );
		$this->assertSame( 'tinify/optimize-media', $calls[1][0] );
	}

	public function test_offers_both_abilities_to_mcp_clients() {
		$this->subject->register();

		$calls = $this->wp->getCalls( 'wp_register_ability' );
		$this->assertTrue( $calls[0][1]['meta']['mcp']['public'] );
		$this->assertTrue( $calls[1][1]['meta']['mcp']['public'] );
	}

	public function test_optimizing_requires_permission_to_upload_files() {
		$this->wp->stub( 'current_user_can', function ( $capability ) {
			return 'edit_post' === $capability;
		} );

		$this->assertFalse( $this->subject->can_optimize_media( array( 'media_id' => 5 ) ) );
	}

	public function test_optimizing_requires_permission_to_edit_the_attachment() {
		$this->wp->stub( 'current_user_can', function ( $capability, $id = null ) {
			return 'upload_files' === $capability || 5 === $id;
		} );

		$this->assertTrue( $this->subject->can_optimize_media( array( 'media_id' => 5 ) ) );
		$this->assertFalse( $this->subject->can_optimize_media( array( 'media_id' => 6 ) ) );
	}

	public function test_listing_requires_permission_to_upload_files() {
		$this->wp->stub( 'current_user_can', function () {
			return false;
		} );

		$this->assertFalse( $this->subject->can_upload_files() );
	}

	public function test_optimize_media_compresses_the_attachment() {
		$this->create_png_attachment();
		$this->compressor->expects( $this->once() )
			->method( 'compress_file' )
			->with( 'vfs://root/wp-content/uploads/2025/07/test.png' )
			->willReturnCallback( function ( $file ) {
				file_put_contents( $file, str_repeat( 'a', 100000 ) );
				return array(
					'input'  => array( 'size' => 137856 ),
					'output' => array( 'size' => 100000 ),
				);
			} );

		$result = $this->subject->optimize_media( array( 'media_id' => 4030 ) );

		$this->assertSame(
			array(
				'media_id'        => 4030,
				'sizes_optimized' => 1,
				'sizes_failed'    => 0,
				'initial_bytes'   => 137856,
				'optimized_bytes' => 100000,
				'error'           => null,
			),
			$result
		);
	}

	public function test_optimize_media_saves_the_attachment_metadata() {
		$this->create_png_attachment();

		$this->subject->optimize_media( array( 'media_id' => 4030 ) );

		$calls = $this->wp->getCalls( 'wp_update_attachment_metadata' );
		$this->assertSame( 4030, $calls[0][0] );
	}

	public function test_optimize_media_reports_a_failed_size() {
		$this->create_png_attachment();
		$this->compressor->method( 'compress_file' )
			->willThrowException( new Tiny_Exception( 'Quota reached', 'TooManyRequests' ) );

		$result = $this->subject->optimize_media( array( 'media_id' => 4030 ) );

		$this->assertSame( 0, $result['sizes_optimized'] );
		$this->assertSame( 1, $result['sizes_failed'] );
		$this->assertSame( 'Quota reached', $result['error'] );
	}

	public function test_optimize_media_refuses_an_unsupported_file() {
		$this->wp->stub( 'get_post_mime_type', function () {
			return 'image/gif';
		} );
		$this->compressor->expects( $this->never() )->method( 'compress_file' );

		$result = $this->subject->optimize_media( array( 'media_id' => 4030 ) );

		$this->assertSame( 'tinify_invalid_media', $result->get_error_code() );
	}

	public function test_optimize_media_needs_a_compressor() {
		$this->create_png_attachment();
		$this->settings->set_compressor( null );

		$result = $this->subject->optimize_media( array( 'media_id' => 4030 ) );

		$this->assertSame( 'tinify_no_api_key', $result->get_error_code() );
	}

	public function test_lists_unoptimized_media_with_the_credits_they_take() {
		$this->create_unoptimized_library( 3 );

		$this->assertSame(
			array(
				'total'             => 3,
				'estimated_credits' => 3,
				'media_ids'         => array( 3, 2, 1 ),
			),
			$this->subject->list_unoptimized_media()
		);
	}

	public function test_lists_at_most_a_hundred_media_ids() {
		$this->create_unoptimized_library( 101 );

		$result = $this->subject->list_unoptimized_media();

		$this->assertSame( 101, $result['total'] );
		$this->assertCount( 100, $result['media_ids'] );
	}
}
