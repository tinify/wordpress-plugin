<?php
require_once dirname(__FILE__) . '/TinyTestCase.php';

class Tiny_Apache_Rewrite_Test extends Tiny_TestCase
{
    /**
     * assert that on plugin initialization the hook on 'update_option_tinypng_convert_format'
     * has been added when conversion is enabled and delivyer method is 'htaccess'. 
     * This ensures that whenever the option is updated, the htaccess rules are inserted or removed.
     */
    function test_plugin_init_will_add_hook()
    {
        $GLOBALS['is_apache'] = false;
        
        $mock_settings = $this->createMock(Tiny_Settings::class);
        $mock_settings->method('get_conversion_enabled')->willReturn(true);
        $mock_settings->method('get_conversion_delivery_method')->willReturn('htaccess');

        new Tiny_Conversion($mock_settings);

        $this->wp->init();

        WordPressStubs::assertHook('update_option_tinypng_convert_format', 'Tiny_Apache_Rewrite::toggle_rules');
    }

    /**
     * The request that turns conversion on still has it off during init,
     * so the hook must be there to install the rules.
     */
    function test_plugin_init_will_add_hook_when_conversion_is_off()
    {
        $GLOBALS['is_apache'] = false;

        $mock_settings = $this->createMock(Tiny_Settings::class);
        $mock_settings->method('get_conversion_enabled')->willReturn(false);

        new Tiny_Conversion($mock_settings);

        $this->wp->init();

        WordPressStubs::assertHook('update_option_tinypng_convert_format', 'Tiny_Apache_Rewrite::toggle_rules');
    }

    /**
     * The first save of convert_format adds the option instead of updating it.
     */
    function test_plugin_init_will_add_hook_for_new_option()
    {
        $GLOBALS['is_apache'] = false;

        $mock_settings = $this->createMock(Tiny_Settings::class);
        $mock_settings->method('get_conversion_enabled')->willReturn(false);

        new Tiny_Conversion($mock_settings);

        $this->wp->init();

        WordPressStubs::assertHook('add_option_tinypng_convert_format', 'Tiny_Apache_Rewrite::toggle_rules_for_new_option');
    }

    /**
     * Saving convert_format for the first time with htaccess delivery
     * inserts the rules in the upload directory.
     */
    function test_toggle_rules_for_new_option_installs_upload_dir_htaccess()
    {
        $upload_dir = $this->vfs->url() . '/wp-content/uploads';
        $htaccess_file = $upload_dir . '/.htaccess';

        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }

        Tiny_Apache_Rewrite::toggle_rules_for_new_option(
            'tinypng_convert_format',
            array('convert' => 'on', 'delivery_method' => 'htaccess')
        );

        $this->assertStringContainsString('tiny-compress-images', file_get_contents($htaccess_file));
    }

    /**
     * The settings form still submits the delivery method when conversion is
     * turned off, so only the convert value changes.
     */
    function test_toggle_rules_removes_rules_when_conversion_is_turned_off()
    {
        $htaccess_file = $this->create_upload_dir() . '/.htaccess';
        file_put_contents($htaccess_file, "# BEGIN tiny-compress-images\nRewriteEngine On\n# END tiny-compress-images");

        Tiny_Apache_Rewrite::toggle_rules(
            array('convert' => 'on', 'delivery_method' => 'htaccess'),
            array('delivery_method' => 'htaccess'),
            'tinypng_convert_format'
        );

        $this->assertStringNotContainsString('RewriteEngine', file_get_contents($htaccess_file));
    }

    function test_toggle_rules_installs_rules_when_conversion_is_turned_back_on()
    {
        $htaccess_file = $this->create_upload_dir() . '/.htaccess';

        Tiny_Apache_Rewrite::toggle_rules(
            array('delivery_method' => 'htaccess'),
            array('convert' => 'on', 'delivery_method' => 'htaccess'),
            'tinypng_convert_format'
        );

        $this->assertFileExists($htaccess_file);
        $this->assertStringContainsString('RewriteEngine', file_get_contents($htaccess_file));
    }

    function test_toggle_rules_for_new_option_skips_rules_when_conversion_is_off()
    {
        $htaccess_file = $this->create_upload_dir() . '/.htaccess';

        Tiny_Apache_Rewrite::toggle_rules_for_new_option(
            'tinypng_convert_format',
            array('delivery_method' => 'htaccess')
        );

        $this->assertFileDoesNotExist($htaccess_file);
    }

    /**
     * Rules can be left behind from before they were removed along with conversion.
     */
    function test_toggle_rules_removes_leftover_rules_when_conversion_is_already_off()
    {
        $htaccess_file = $this->create_upload_dir() . '/.htaccess';
        file_put_contents($htaccess_file, "# BEGIN tiny-compress-images\nRewriteEngine On\n# END tiny-compress-images");

        Tiny_Apache_Rewrite::toggle_rules(
            array('delivery_method' => 'htaccess'),
            array('delivery_method' => 'picture'),
            'tinypng_convert_format'
        );

        $this->assertStringNotContainsString('RewriteEngine', file_get_contents($htaccess_file));
    }

    /**
     * A JXL request is served its converted AVIF or WebP copy, like JPEG and PNG.
     */
    function test_rules_serve_converted_copies_of_jxl()
    {
        $upload_dir = $this->vfs->url() . '/wp-content/uploads';
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }

        Tiny_Apache_Rewrite::toggle_rules_for_new_option(
            'tinypng_convert_format',
            array('convert' => 'on', 'delivery_method' => 'htaccess')
        );
        $rules = file_get_contents($upload_dir . '/.htaccess');

        preg_match_all('/^RewriteCond %\{REQUEST_URI\} (\S+)$/m', $rules, $conditions);
        preg_match_all('/^RewriteRule (\S+) /m', $rules, $rewrites);
        preg_match_all('/<FilesMatch "([^"]+)">/', $rules, $vary);
        $this->assertCount(2, $conditions[1]);
        $this->assertCount(2, $rewrites[1]);
        $this->assertCount(1, $vary[1]);
        foreach (array_merge($conditions[1], $rewrites[1], $vary[1]) as $pattern) {
            $this->assertMatchesRegularExpression('#' . $pattern . '#', '/wp-content/uploads/2026/11/photo.jxl');
        }
    }

    /**
     * uninstall_rules removes htaccess rules from upload directory.
     * - creates a htaccess file in uploads directory
     * - run uninstall_rules
     * - validate if rules are removed
     */
    function test_uninstall_rules_removes_upload_dir_htaccess()
    {
        $upload_dir = $this->vfs->url() . '/wp-content/uploads';
        $htaccess_file = $upload_dir . '/.htaccess';

        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }

        $htaccess_content = "# BEGIN tiny-compress-images\nRewriteEngine On\n# END tiny-compress-images";
        file_put_contents($htaccess_file, $htaccess_content);

        $this->assertTrue(file_exists($htaccess_file), 'htaccess should exist before uninstall');

        $uninstalled = Tiny_Apache_Rewrite::uninstall_rules();

        $contents = file_get_contents($htaccess_file);
        $this->assertStringNotContainsString('tiny-compress-images', $contents, 'htaccess should not contain tinify anymore');
        $this->assertTrue($uninstalled, 'htaccess rules have been removed');
    }

    /**
     * Tests when htaccess file does not exist, it will return false
     */
    function test_uninstall_rules_handles_missing_upload_htaccess()
    {
        $upload_dir = $this->vfs->url() . '/wp-content/uploads';
        $htaccess_file = $upload_dir . '/.htaccess';

        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }

        // Ensure file doesn't exist
        if (file_exists($htaccess_file)) {
            unlink($htaccess_file);
        }

        $this->assertFalse(file_exists($htaccess_file), 'htaccess should not exist');

        // Should not throw error
        $result = Tiny_Apache_Rewrite::uninstall_rules();
        
        $this->assertFalse($result, 'uninstall_rules should return false when file does not exist');
    }

    private function create_upload_dir()
    {
        $upload_dir = $this->vfs->url() . '/wp-content/uploads';
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }
        return $upload_dir;
    }
}
