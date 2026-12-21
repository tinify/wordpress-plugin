<?php
/*
* Tiny Compress Images - WordPress plugin.
* Copyright (C) 2015-2018 Tinify B.V.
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

class Tiny_WPML {

	public function __construct() {
		$this->add_hooks();
	}

	private function add_hooks() {
		// When WPML duplicates an attachment in other languages.
		add_action(
			'wpml_after_duplicate_attachment',
			array( $this, 'copy_tiny_postmeta' ),
			10,
			2
		);

		// When you add a missing translation text or restore an image
		// on the WPML media tranlation popup.
		add_action(
			'wpml_after_copy_attached_file_postmeta',
			array( $this, 'after_copy_attached_file' ),
			10,
			2
		);

		// When adding an alternative image on the WPML media translation popup.
		add_action( 'wpml_updated_attached_file', array( $this, 'updated_attached_file' ) );

		add_action(
			'updated_tiny_postmeta',
			array( $this, 'copy_tiny_postmeta_to_translations' ),
			10,
			3
		);
	}

	public function copy_tiny_postmeta( $post_id, $duplicate_post_id ) {
		$original_tiny_postmeta = get_post_meta( $post_id, Tiny_Config::META_KEY, true );
		update_post_meta( $duplicate_post_id, Tiny_Config::META_KEY, $original_tiny_postmeta );
	}

	public function after_copy_attached_file( $original_post_id, $post_id ) {
		$original_tiny_postmeta = get_post_meta( $original_post_id, Tiny_Config::META_KEY, true );
		update_post_meta( $post_id, Tiny_Config::META_KEY, $original_tiny_postmeta );
	}

	public function updated_attached_file( $post_id ) {
		delete_post_meta( $post_id, Tiny_Config::META_KEY );
	}

	/**
	 * Copies the compression results to all translations that use the same file.
	 * A translation with its own image keeps its own results.
	 *
	 * @param int    $post_id       The attachment ID
	 * @param string $meta_key      The key the results are stored under
	 * @param array  $tiny_metadata The compression results
	 */
	public function copy_tiny_postmeta_to_translations( $post_id, $meta_key, $tiny_metadata ) {
		$compressed_file_path = get_post_meta( $post_id, '_wp_attached_file', true );
		if ( empty( $compressed_file_path ) ) {
			return;
		}

		// retrieve translation group for image
		// https://wpml.org/wpml-hook/wpml_element_trid/
		$trid = apply_filters( 'wpml_element_trid', null, $post_id, 'post_attachment' );
		if ( empty( $trid ) ) {
			return;
		}

		$translations = apply_filters(
			'wpml_get_element_translations',
			null,
			$trid,
			'post_attachment'
		);

		foreach ( (array) $translations as $translation ) {
			$translation_id        = $translation->element_id;
			$translation_file_path = get_post_meta( $translation_id, '_wp_attached_file', true );
			if ( $translation_file_path === $compressed_file_path ) {
				update_post_meta( $translation_id, $meta_key, $tiny_metadata );
			}
		}
	}
}
