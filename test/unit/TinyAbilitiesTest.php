<?php

require_once dirname( __FILE__ ) . '/TinyTestCase.php';

class Tiny_Abilities_Test extends Tiny_TestCase {
	private $queue;
	private $settings;
	private $abilities;

	public function set_up() {
		parent::set_up();
		$this->queue     = $this->createMock( 'Tiny_Background_Optimize' );
		$this->settings  = $this->createMock( 'Tiny_Settings' );
		$this->abilities = new Tiny_Abilities( $this->settings, $this->queue );
	}

	public function test_registers_both_tools_and_preserves_existing_server_configuration() {
		$this->wp->addMethod( 'wp_register_ability' );
		$this->abilities->register();
		$calls = $this->wp->getCalls( 'wp_register_ability' );
		$this->assertSame( array( Tiny_Abilities::MEDIA, Tiny_Abilities::LIBRARY ), array_column( $calls, 0 ) );
		foreach ( $calls as $call ) {
			$this->assertTrue( $call[1]['meta']['mcp']['public'] );
			$this->assertTrue( is_callable( $call[1]['permission_callback'] ) );
			$this->assertTrue( is_callable( $call[1]['execute_callback'] ) );
		}
		$config = array( 'tools' => array( 'other/tool', Tiny_Abilities::MEDIA ), 'server_id' => 'default' );
		$this->assertSame(
			array( 'tools' => array( 'other/tool', Tiny_Abilities::MEDIA, Tiny_Abilities::LIBRARY ), 'server_id' => 'default' ),
			Tiny_Abilities::add_tools( $config )
		);
	}

	public function test_media_requires_upload_permission_and_access_to_the_requested_attachment() {
		$this->wp->stub( 'current_user_can', function ( $cap, $id = null ) {
			return 'upload_files' === $cap || ( 'edit_post' === $cap && 5 === $id );
		} );
		$this->assertTrue( $this->abilities->can_optimize_media( array( 'media_id' => 5 ) ) );
		$this->assertFalse( $this->abilities->can_optimize_media( array( 'media_id' => 6 ) ) );
		$this->wp->stub( 'current_user_can', function () { return false; } );
		$this->assertFalse( $this->abilities->can_optimize_media( array( 'media_id' => 5 ) ) );
		$this->assertFalse( $this->abilities->can_optimize_library() );
	}

	public function test_preview_does_not_start_workers_or_require_a_compressor() {
		if ( ! defined( 'ARRAY_A' ) ) {
			define( 'ARRAY_A', 'ARRAY_A' );
		}
		$this->wp->stub( 'get_results', function () { return array(); } );
		$this->queue->expects( $this->never() )->method( 'start_library' );
		$this->settings->expects( $this->never() )->method( 'get_compressor' );
		$this->assertSame(
			array( 'status' => 'preview', 'eligible_images' => 0, 'estimated_credits' => 0 ),
			$this->abilities->optimize_library( array( 'mode' => 'preview' ) )
		);
	}

	public function test_foreground_continuation_processes_one_image() {
		$this->settings->method( 'has_api_key' )->willReturn( true );
		$this->settings->method( 'get_compressor' )->willReturn( new stdClass() );
		$this->queue->expects( $this->never() )->method( 'start_library' );
		$this->queue->method( 'queue_state' )->willReturnOnConsecutiveCalls( 'needs_continue', 'idle' );
		$this->queue->expects( $this->once() )->method( 'optimize_next' )->willReturn( 8 );
		$this->assertSame(
			array( 'status' => 'idle', 'media_id' => 8 ),
			$this->abilities->optimize_library( array( 'mode' => 'continue' ) )
		);
	}

	public function test_media_reports_partial_success_and_bytes_saved() {
		$this->wp->addMethod( 'get_post_type' );
		$this->wp->stub( 'get_post_type', function () { return 'attachment'; } );
		$this->wp->stub( 'get_post_mime_type', function () { return 'image/png'; } );
		$this->wp->stub( 'wp_get_attachment_metadata', function () { return array( 'file' => 'image.png' ); } );
		$this->settings->method( 'has_api_key' )->willReturn( true );
		$this->settings->method( 'get_compressor' )->willReturn( new stdClass() );
		$this->queue->expects( $this->once() )->method( 'compress' )->with( 8 )->willReturn(
			array(
				'success'         => 2,
				'failed'          => 1,
				'message'         => 'Quota reached',
				'size_change'     => -41,
				'optimized_sizes' => 2,
			)
		);
		$this->assertSame(
			array(
				'media_id'        => 8,
				'status'          => 'partial',
				'sizes_optimized' => 2,
				'sizes_failed'    => 1,
				'bytes_saved'     => 41,
				'message'         => 'Quota reached',
			),
			$this->abilities->optimize_media( array( 'media_id' => 8 ) )
		);
	}
}
