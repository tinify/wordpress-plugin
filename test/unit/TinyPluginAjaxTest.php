<?php

require_once dirname( __FILE__ ) . '/TinyTestCase.php';

class Tiny_Plugin_Ajax_Test extends Tiny_TestCase {
	protected $subject;
	
	public function set_up() {
		parent::set_up();
		$this->subject = new Tiny_Plugin();
		$this->subject->ajax_init();
	}

	public function test_init_should_add_filters() {
		$this->assertEquals(array(
			array( 'wp_ajax_tiny_async_optimize_upload_new_media', array( $this->subject, 'compress_on_upload' ) ),
			array( 'wp_ajax_nopriv_tiny_rpc', array( $this->subject, 'process_rpc_request' ) ),
		), $this->wp->getCalls( 'add_filter' ));
	}

	public function test_bulk_queue_handlers_refuse_an_invalid_nonce_with_a_403() {
		$this->wp->stub( 'check_ajax_referer', function () {
			return false;
		} );
		$this->wp->stub( 'current_user_can', function () {
			return true;
		} );

		$this->assert_bulk_queue_handlers_refuse_with_a_403();
	}

	public function test_bulk_queue_handlers_refuse_a_user_without_permission_with_a_403() {
		$this->wp->stub( 'current_user_can', function () {
			return false;
		} );

		$this->assert_bulk_queue_handlers_refuse_with_a_403();
	}

	public function test_bulk_queue_status_includes_the_compression_count() {
		$this->wp->addOption( 'tinypng_status', 42 );
		$this->wp->addMethod( 'update_meta_cache' );
		$this->wp->stub( 'check_ajax_referer', function () {
			return true;
		} );
		$this->wp->stub( 'current_user_can', function () {
			return true;
		} );
		$response = null;
		$this->wp->addMethod( 'wp_send_json_success' );
		$this->wp->stub( 'wp_send_json_success', function ( $data ) use ( &$response ) {
			$response = $data;
		} );

		$this->subject->ajax_bulk_queue_status();

		$this->assertEquals( 42, $response['compression_count'] );
	}

	public function test_compress_from_library_logs_an_unexpected_error() {
		$this->wp->addOption( 'tinypng_logging_enabled', 'on' );
		$this->wp->createImages();
		$metadata = $this->wp->getTestMetadata();
		$this->wp->stub( 'check_ajax_referer', function () {
			return true;
		} );
		$this->wp->stub( 'current_user_can', function () {
			return true;
		} );
		$this->wp->stub( 'wp_get_attachment_metadata', function () use ( $metadata ) {
			return $metadata;
		} );
		$this->wp->stub( 'get_post_mime_type', function () {
			return 'image/png';
		} );
		$compressor = $this->createMock( Tiny_Compress::class );
		$compressor->method( 'compress_file' )->willThrowException( new Exception( 'unexpected' ) );
		$this->subject->set_compressor( $compressor );
		Tiny_Logger::reset();
		$_POST['id'] = 1;

		$message = null;
		try {
			$this->subject->compress_image_from_library();
		} catch ( Exception $e ) {
			$message = $e->getMessage();
		}
		$log = file_get_contents( Tiny_Logger::get_instance()->get_log_file_path() );
		unset( $_POST['id'] );
		Tiny_Logger::reset();

		$this->assertEquals( 'unexpected', $message, 'the request should still fail' );
		$this->assertStringContainsString( '[ERROR] compress from library crashed {"image_id":1,"error":"unexpected"', $log );
	}

	private function assert_bulk_queue_handlers_refuse_with_a_403() {
		$this->wp->addMethod( 'status_header' );
		$this->wp->addMethod( 'wp_die' );
		$this->wp->stub( 'wp_die', function () {
			throw new Exception( 'wp_die' );
		} );

		$handlers = array(
			'ajax_bulk_queue_start',
			'ajax_bulk_queue_optimize_next',
			'ajax_bulk_queue_status',
			'ajax_bulk_queue_cancel',
		);
		foreach ( $handlers as $handler ) {
			try {
				$this->subject->$handler();
			} catch ( Exception $e ) {
				// wp_die() ends the request.
			}
		}

		// Before WP 5.1 wp_die() leaves an Ajax response at 200, so the status is set first.
		$this->assertEquals(
			array_fill( 0, count( $handlers ), array( 403 ) ),
			$this->wp->getCalls( 'status_header' )
		);
		$this->assertEquals(
			array_fill( 0, count( $handlers ), array( -1, 403 ) ),
			$this->wp->getCalls( 'wp_die' )
		);
	}
}
