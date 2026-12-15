<?php

require_once dirname(__FILE__) . '/TinyTestCase.php';

use org\bovigo\vfs\vfsStream;

class Tiny_Plugin_Test extends Tiny_TestCase
{
	protected $subject;
	protected $compressor;

	public function set_up()
	{
		parent::set_up();
		$this->subject = new Tiny_Plugin();
		$this->subject->init();
		$this->compressor = $this->getMockBuilder('TestCompressor')
			->setMethods(array('compress_file'))
			->getMock();
		$this->subject->set_compressor($this->compressor);

		$this->wp->addOption('tinypng_api_key', 'test123');
		$this->wp->addOption('tinypng_sizes[0]', 'on');
		$this->wp->addOption('tinypng_sizes[large]', 'on');
		$this->wp->addOption('tinypng_sizes[post-thumbnail]', 'on');

		$this->wp->addImageSize('post-thumbnail', array('width' => 825, 'height' => 510));
		$this->wp->createImages();
	}

	public function success_compress($file)
	{
		if (preg_match('#[^-]+-([^.]+)[.](png|jpe?g)$#', basename($file), $match)) {
			$key = $match[1];
		} else {
			$key = null;
		}

		$input = filesize($file);
		switch ($key) {
			case 'thumbnail':
				$output = 81;
				$width = '150';
				$height = '150';
				break;
			case 'medium':
				$output = 768;
				$width = '300';
				$height = '300';
				break;
			case 'large':
				$output = 6789;
				$width = '1024';
				$height = '1024';
				break;
			case 'post-thumbnail':
				$output = 1000;
				$width = '800';
				$height = '500';
				break;
			default:
				$output = 10000;
				$width = '4000';
				$height = '3000';
		}
		$this->vfs->getChild(vfsStream::path($file))->truncate($output);
		return array('input' => array('size' => $input), 'output' => array('size' => $output, 'width' => $width, 'height' => $height));
	}

	public function test_init_should_add_filters()
	{
		$this->assertEquals(array(
			array('jpeg_quality', array('Tiny_Plugin', 'jpeg_quality')),
			array('wp_editor_set_quality', array('Tiny_Plugin', 'jpeg_quality')),
			array('wp_generate_attachment_metadata', array($this->subject, 'process_attachment'), 10, 2),
		), $this->wp->getCalls('add_filter'));
	}

	private function rest_upload_request($generate_sub_sizes)
	{
		$request = $this->getMockBuilder('stdClass')->setMethods(array('get_param'))->getMock();
		$request->method('get_param')->with('generate_sub_sizes')->willReturn($generate_sub_sizes);
		return $request;
	}

	public function test_upload_is_not_compressed_before_browser_uploads_the_sizes()
	{
		$this->wp->addOption('tinypng_compression_timing', 'auto');
		$this->wp->stub('get_post_mime_type', function ($i) {
			return "image/png";
		});
		$this->compressor->expects($this->never())->method('compress_file');

		$this->subject->skip_compression_until_browser_uploaded_sizes(new stdClass(), $this->rest_upload_request(false));

		$metadata = array('file' => '14/01/test.png', 'width' => 4000, 'height' => 3000, 'sizes' => array());
		$this->assertEquals($metadata, apply_filters('wp_generate_attachment_metadata', $metadata, 1));
	}

	public function test_upload_starts_no_background_compression_before_browser_uploads_the_sizes()
	{
		$this->wp->addOption('tinypng_compression_timing', 'background');
		$this->wp->addMethod('wp_create_nonce');
		$this->wp->addMethod('admin_url');
		$this->wp->addMethod('wp_remote_post');

		$this->subject->skip_compression_until_browser_uploaded_sizes(new stdClass(), $this->rest_upload_request(false));

		$metadata = array('file' => '14/01/test.png', 'width' => 4000, 'height' => 3000, 'sizes' => array());
		apply_filters('wp_generate_attachment_metadata', $metadata, 1);

		$this->assertEquals(array(), $this->wp->getCalls('wp_remote_post'));
	}

	public function test_upload_is_compressed_when_wordpress_creates_the_sizes()
	{
		$this->wp->addOption('tinypng_compression_timing', 'auto');
		$this->wp->stub('get_post_mime_type', function ($i) {
			return "image/png";
		});
		$this->compressor->expects($this->once())->method('compress_file')->with(
			$this->equalTo('vfs://root/wp-content/uploads/14/01/test.png')
		)->will($this->returnCallback(array($this, 'success_compress')));

		$this->subject->skip_compression_until_browser_uploaded_sizes(new stdClass(), $this->rest_upload_request(true));

		$metadata = array('file' => '14/01/test.png', 'width' => 4000, 'height' => 3000, 'sizes' => array());
		apply_filters('wp_generate_attachment_metadata', $metadata, 1);
	}

	public function test_compress_should_call_do_action()
	{
		$this->wp->stub('get_post_mime_type', function ($i) {
			return "image/png";
		});
		$this->compressor->expects($this->exactly(3))->method('compress_file')->withConsecutive(
			array($this->equalTo('vfs://root/wp-content/uploads/14/01/test.png')),
			array($this->equalTo('vfs://root/wp-content/uploads/14/01/test-large.png')),
			array($this->equalTo('vfs://root/wp-content/uploads/14/01/test-post-thumbnail.png'))
		)->will($this->returnCallback(array($this, 'success_compress')));
		$this->subject->blocking_compress_on_upload($this->wp->getTestMetadata(), 1);

		$do_action_calls = array();
		foreach ($this->wp->getCalls('do_action') as $action) {
			array_push($do_action_calls, $action[0]);
		}

		$this->assertEquals('tiny_image_after_compression', $do_action_calls[sizeof($do_action_calls) - 1]);
	}

	public function test_compress_should_respect_settings()
	{
		$this->wp->stub('get_post_mime_type', function ($i) {
			return "image/png";
		});
		$this->compressor->expects($this->exactly(3))->method('compress_file')->withConsecutive(
			array($this->equalTo('vfs://root/wp-content/uploads/14/01/test.png')),
			array($this->equalTo('vfs://root/wp-content/uploads/14/01/test-large.png')),
			array($this->equalTo('vfs://root/wp-content/uploads/14/01/test-post-thumbnail.png'))
		)->will($this->returnCallback(array($this, 'success_compress')));
		$this->subject->blocking_compress_on_upload($this->wp->getTestMetadata(), 1);
	}

	public function test_compress_should_not_compress_twice()
	{
		$this->wp->stub('get_post_mime_type', function ($i) {
			return "image/png";
		});

		$testmeta = $this->wp->getTestMetadata();
		$tiny_image = new Tiny_Image(new Tiny_Settings(), 1, $testmeta);
		$tiny_image->get_image_size()->add_tiny_meta_start();
		$tiny_image->get_image_size()->add_tiny_meta(self::success_compress('vfs://root/wp-content/uploads/14/01/test.png'));
		$tiny_image->get_image_size('large')->add_tiny_meta_start();
		$tiny_image->get_image_size('large')->add_tiny_meta(self::success_compress('vfs://root/wp-content/uploads/14/01/test-large.png'));
		$tiny_image->update_tiny_post_meta();

		$this->compressor->expects($this->once())->method('compress_file')->withConsecutive(
			array($this->equalTo('vfs://root/wp-content/uploads/14/01/test-post-thumbnail.png'))
		)->will($this->returnCallback(array($this, 'success_compress')));
		$this->subject->blocking_compress_on_upload($testmeta, 1);
	}

	public function test_compress_when_file_changed()
	{
		$this->wp->stub('get_post_mime_type', function ($i) {
			return "image/png";
		});

		$testmeta = $this->wp->getTestMetadata();
		$tiny_image = new Tiny_Image(new Tiny_Settings(), 1, $testmeta);
		$tiny_image->get_image_size()->add_tiny_meta_start();
		$tiny_image->get_image_size()->add_tiny_meta(self::success_compress('vfs://root/wp-content/uploads/14/01/test.png'));
		$tiny_image->get_image_size('large')->add_tiny_meta_start();
		$tiny_image->get_image_size('large')->add_tiny_meta(self::success_compress('vfs://root/wp-content/uploads/14/01/test-large.png'));
		$tiny_image->get_image_size('post-thumbnail')->add_tiny_meta_start();
		$tiny_image->get_image_size('post-thumbnail')->add_tiny_meta(self::success_compress('vfs://root/wp-content/uploads/14/01/test-post-thumbnail.png'));
		$tiny_image->update_tiny_post_meta();

		$this->vfs->getChild('wp-content/uploads/14/01/test-large.png')->truncate(100000);

		$this->compressor->expects($this->once())->method('compress_file')->withConsecutive(
			array($this->equalTo('vfs://root/wp-content/uploads/14/01/test-large.png'))
		)->will($this->returnCallback(array($this, 'success_compress')));
		$this->subject->blocking_compress_on_upload($testmeta, 1);
	}

	public function test_compress_should_update_metadata()
	{
		$this->wp->stub('get_post_mime_type', function ($i) {
			return "image/png";
		});
		$this->compressor->expects($this->exactly(3))->method('compress_file')->will(
			$this->returnCallback(array($this, 'success_compress'))
		);

		$this->subject->blocking_compress_on_upload($this->wp->getTestMetadata(), 1);

		$tiny_metadata = $this->wp->getMetadata(1, Tiny_Config::META_KEY, true);
		foreach ($tiny_metadata as $key => $values) {
			if (! empty($values)) {
				$this->assertBetween(-1, +1, $values['end'] - time());
				unset($tiny_metadata[$key]['end']);
				unset($tiny_metadata[$key]['start']);
			}
		}
		$this->assertEquals(array(
			0 => array('input' => array('size' => 12345), 'output' => array('size' => 10000, 'width' => 4000, 'height' => 3000)),
			'thumbnail' => array(),
			'medium' => array(),
			'large' => array('input' => array('size' => 10000), 'output' => array('size' => 6789, 'width' => 1024, 'height' => 1024)),
			'post-thumbnail' => array('input' => array('size' => 1234), 'output' => array('size' => 1000, 'width' => 800, 'height' => 500)),
		), $tiny_metadata);
	}

	public function test_should_handle_compress_exceptions()
	{
		$this->wp->stub('get_post_mime_type', function ($i) {
			return "image/jpeg";
		});

		$this->compressor->expects($this->exactly(3))->method('compress_file')->will(
			$this->throwException(new Tiny_Exception('Does not appear to be a PNG or JPEG file', 'BadSignature'))
		);

		$this->subject->blocking_compress_on_upload($this->wp->getTestMetadata(), 1);

		$tiny_metadata = $this->wp->getMetadata(1, Tiny_Config::META_KEY, true);
		foreach ($tiny_metadata as $key => $values) {
			if (! empty($values)) {
				$this->assertEquals(time(), $values['timestamp'], 2);
				unset($tiny_metadata[$key]['timestamp']);
			}
		}
		$this->assertEquals(array(
			0 => array('error' => 'BadSignature', 'message' => 'Does not appear to be a PNG or JPEG file'),
			'thumbnail' => array(),
			'medium' => array(),
			'large' => array('error' => 'BadSignature', 'message' => 'Does not appear to be a PNG or JPEG file'),
			'post-thumbnail' => array('error' => 'BadSignature', 'message' => 'Does not appear to be a PNG or JPEG file'),
		), $tiny_metadata);
	}

	public function test_should_return_if_no_compressor()
	{
		$this->subject->set_compressor(null);
		$this->wp->stub('get_post_mime_type', function ($i) {
			return "image/png";
		});
		$this->compressor->expects($this->never())->method('compress_file');

		$this->subject->blocking_compress_on_upload($this->wp->getTestMetadata(), 1);
	}

	public function test_should_return_if_no_image()
	{
		$this->wp->stub('get_post_mime_type', function ($i) {
			return "video/webm";
		});
		$this->compressor->expects($this->never())->method('compress_file');

		$this->subject->blocking_compress_on_upload($this->wp->getTestMetadata(), 1);
	}

	public static function jxl_upload_metadata()
	{
		return array(
			'WordPress 6.0 and later store the file size' => array(array('filesize' => 5000)),
			'earlier versions store nothing' => array(array()),
		);
	}

	/**
	 * @dataProvider jxl_upload_metadata
	 */
	public function test_compress_on_upload_compresses_jxl($metadata)
	{
		$this->wp->stub('get_post_mime_type', function ($i) {
			return 'image/jxl';
		});
		$this->wp->createImage(5000, '14/01', 'photo.jxl');
		$this->wp->updateMetadata(1, '_wp_attached_file', '14/01/photo.jxl');
		$this->compressor->expects($this->once())
			->method('compress_file')
			->with($this->equalTo('vfs://root/wp-content/uploads/14/01/photo.jxl'))
			->will($this->returnCallback(array($this, 'success_compress')));

		$this->subject->blocking_compress_on_upload($metadata, 1);
	}

	public function test_wrong_metadata_should_not_show_warnings()
	{
		$this->wp->stub('get_post_mime_type', function ($i) {
			return "image/png";
		});
		$this->compressor->expects($this->exactly(1))->method('compress_file')->will(
			$this->returnCallback(array($this, 'success_compress'))
		);

		$testmeta = $this->wp->getTestMetadata();
		$testmeta['sizes'] = 0;

		$this->subject->blocking_compress_on_upload($testmeta, 1);
	}

	public function test_wrong_metadata_should_save_tiny_metadata()
	{
		$this->wp->stub('get_post_mime_type', function ($i) {
			return "image/png";
		});
		$this->compressor->expects($this->exactly(1))->method('compress_file')->will(
			$this->returnCallback(array($this, 'success_compress'))
		);

		$testmeta = $this->wp->getTestMetadata();
		$testmeta['sizes'] = 0;

		$this->subject->blocking_compress_on_upload($testmeta, 1);
		$this->assertEquals(2, count($this->wp->getCalls('update_post_meta')));
	}

	public function test_when_image_is_uncompressed_and_conversion_enabled_cost_two_credits()
	{

		$this->wp->addOption('tinypng_convert_format', array(
			'convert' => 'on'
		));

		$virtual_compressed_image = array(
			'path' => '2015/09',
			'images' => array(
				array(
					"file" => "uncompressed.png",
					"size" => 237856,
				),
			)
		);
		$this->wp->createImagesFromJSON($virtual_compressed_image);

		$wpdb_results = array(
			array(
				'ID' => 1,
				'post_title' => 'Uncompressed Image',
				'meta_value' => serialize(array(
					'width' => 1256,
					'height' => 1256,
					'file' => '2015/09/uncompressed.png',
					'sizes' => array()
				)),
			),
		);

		$stats = Tiny_Bulk_Optimization::get_optimization_statistics(new Tiny_Settings(), $wpdb_results);
		$this->assertEquals($stats['estimated_credit_use'], 2, 'one uncompressed image that will be converted is 2 credits');
	}

	/**
	 * The conversion feature is new and typically costs 2 credits: 
	 * 1 credit for compression and 1 for conversion. 
	 * 
	 * To compensate existing customers, we are temporarily reducing 
	 * the conversion cost to 0 credits when using the Tinify API. 
	 * 
	 * As a result:
	 * - If an image is already compressed, conversion will cost 0 credits (total: 0).
	 * - If an image is compressed and then converted in the same request, 
	 *   the total cost will be 1 credit (compression only).
	 * - If an image has not been compressed yet and is converted separately,
	 *   the total cost remains 2 credits.
	 *
	 * This pricing adjustment is temporary.
	 *
	 * @return void
	 */
	public function test_when_files_is_compressed_will_only_cost_1_credit()
	{

		$this->wp->addOption('tinypng_convert_format', array(
			'convert' => 'on'
		));

		$virtual_compressed_image = array(
			'path' => '2015/09',
			'images' => array(
				array(
					"file" => "compressed.png",
					"size" => 137856,
				),
			)
		);
		$this->wp->createImagesFromJSON($virtual_compressed_image);

		$wpdb_results = array(
			array(
				'ID' => 1,
				'post_title' => 'Compressed Image',
				'meta_value' => serialize(array(
					'width' => 1256,
					'height' => 1256,
					'file' => '2015/09/compressed.png',
					'sizes' => array()
				)),
				'tiny_meta_value' => serialize(array(
					'0' => array(
						'input' => array('size' => 237856),
						'output' => array('size' => 137856),
						'end' => time(),
					)
				))
			),
		);

		$stats = Tiny_Bulk_Optimization::get_optimization_statistics(new Tiny_Settings(), $wpdb_results);
		$this->assertEquals($stats['estimated_credit_use'], 1, 'a compressed image that will be converted costs 1 credit');
	}

	public function test_conversion_enabled_but_filtered_off_not_load_picture()
	{
		// Mock settings with compression count
		$mock_settings = $this->createMock(Tiny_Settings::class);
		$mock_settings->method('get_conversion_enabled')->willReturn(true);

		// set filter to disable picture, this can be done by devs in themes/plugins
		add_filter('tiny_replace_with_picture', function () {
			return false;
		}, 5);

		// test is only valid when it is public
		$this->wp->stub('is_admin', function () {
			return false;
		});

		$tiny_plugin = new Tiny_Plugin();

		// set settings via reflection as settings is private
		$ref = new \ReflectionClass($tiny_plugin);
		$settings_prop = $ref->getProperty('settings');
		$settings_prop->setAccessible(true);
		$settings_prop->setValue($tiny_plugin, $mock_settings);

		// Init plugin
		$tiny_plugin->init();

		// verify tiny_replace_with_picture filter
		$filter_registered = false;
		foreach ($this->wp->getCalls('add_filter') as $call) {
			$priority = isset($call[2]) ? $call[2] : 10;
			if ($call[0] === 'tiny_replace_with_picture' && $priority === 5) {
				$filter_registered = true;
				break;
			}
		}
		$this->assertTrue(
			$filter_registered,
			'Expected tiny_replace_with_picture filter to be registered with priority 5.'
		);
	}

	public function test_conversion_enabled_and_not_filtered()
	{	
		// Mock settings with compression count
		$mock_settings = $this->createMock(Tiny_Settings::class);
		$mock_settings->method('get_conversion_enabled')->willReturn(true);

		// hook is only done on public, so should not be admin
		$this->wp->stub('is_admin', function () {
			return false;
		});

		$tiny_plugin = new Tiny_Plugin();

		// set settings via reflection as settings is private
		$ref = new \ReflectionClass($tiny_plugin);
		$settings_prop = $ref->getProperty('settings');
		$settings_prop->setAccessible(true);
		$settings_prop->setValue($tiny_plugin, $mock_settings);

		$tiny_plugin->init();

		$tiny_picture = new Tiny_Picture( $mock_settings );

		// hook is registered on init
		$this->wp->init();

		WordPressStubs::assertHook('template_redirect', array($tiny_picture, 'on_template_redirect'));
	}
}
