<?php

require_once dirname( __FILE__ ) . '/../TinyTestCase.php';

class Tiny_WPML_Test extends Tiny_TestCase {
	private $wpml;
	private $uncompressed = array( 0 => array( 'start' => 1 ) );
	private $compressed   = array( 0 => array( 'output' => array( 'size' => 10000 ), 'end' => 2 ) );

	public function set_up() {
		parent::set_up();
		$this->wpml = new Tiny_WPML();
	}

	/* Attachments 1 and 2 are translations of each other. */
	private function add_translations() {
		add_filter( 'wpml_element_trid', function () {
			return 55;
		} );
		add_filter( 'wpml_get_element_translations', function () {
			return array(
				'en' => (object) array( 'element_id' => '1' ),
				'es' => (object) array( 'element_id' => '2' ),
			);
		} );
	}

	private function get_tiny_metadata( $attachment_id ) {
		return $this->wp->getMetadata( $attachment_id, Tiny_Config::META_KEY, true );
	}

	public function test_copies_results_when_tiny_postmeta_is_updated() {
		$this->assertContains(
			array( 'updated_tiny_postmeta', array( $this->wpml, 'copy_tiny_postmeta_to_translations' ), 10, 3 ),
			$this->wp->getCalls( 'add_action' )
		);
	}

	public function test_copies_results_to_a_translation_with_the_same_file() {
		$this->add_translations();
		$this->wp->updateMetadata( 1, '_wp_attached_file', '14/01/test.png' );
		$this->wp->updateMetadata( 2, '_wp_attached_file', '14/01/test.png' );
		$this->wp->updateMetadata( 2, Tiny_Config::META_KEY, $this->uncompressed );

		$this->wpml->copy_tiny_postmeta_to_translations( 1, Tiny_Config::META_KEY, $this->compressed );

		$this->assertEquals( $this->compressed, $this->get_tiny_metadata( 2 ) );
	}

	public function test_copies_results_from_a_translation_to_the_original() {
		$this->add_translations();
		$this->wp->updateMetadata( 1, '_wp_attached_file', '14/01/test.png' );
		$this->wp->updateMetadata( 1, Tiny_Config::META_KEY, $this->uncompressed );
		$this->wp->updateMetadata( 2, '_wp_attached_file', '14/01/test.png' );

		$this->wpml->copy_tiny_postmeta_to_translations( 2, Tiny_Config::META_KEY, $this->compressed );

		$this->assertEquals( $this->compressed, $this->get_tiny_metadata( 1 ) );
	}

	public function test_does_not_copy_results_to_a_translation_with_its_own_file() {
		$this->add_translations();
		$this->wp->updateMetadata( 1, '_wp_attached_file', '14/01/test.png' );
		$this->wp->updateMetadata( 2, '_wp_attached_file', '14/01/spanish.png' );
		$this->wp->updateMetadata( 2, Tiny_Config::META_KEY, $this->uncompressed );

		$this->wpml->copy_tiny_postmeta_to_translations( 1, Tiny_Config::META_KEY, $this->compressed );

		$this->assertEquals( $this->uncompressed, $this->get_tiny_metadata( 2 ) );
	}

	public function test_does_not_copy_results_when_the_image_has_no_translations() {
		$this->wp->updateMetadata( 1, '_wp_attached_file', '14/01/test.png' );

		$this->wpml->copy_tiny_postmeta_to_translations( 1, Tiny_Config::META_KEY, $this->compressed );

		$this->assertEmpty( $this->wp->getCalls( 'update_post_meta' ) );
	}
}
