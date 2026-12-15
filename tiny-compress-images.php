<?php
/**
 * Plugin Name: TinyPNG Image Optimization – Image Compression JPEG & PNG | Convert to WebP & AVIF
 * Description: Compress & convert images to WebP & AVIF automatically. Faster pages, improved SEO. Optimize 500 images/month free, no ads.
 * Version: 3.9.1
 * Author: TinyPNG
 * Author URI: https://tinypng.com
 * Text Domain: tiny-compress-images
 * License: GPLv2 or later
 */

require dirname( __FILE__ ) . '/src/config/class-tiny-config.php';
require dirname( __FILE__ ) . '/src/class-tiny-migrate.php';
require dirname( __FILE__ ) . '/src/class-tiny-helpers.php';
require dirname( __FILE__ ) . '/src/class-tiny-php.php';
require dirname( __FILE__ ) . '/src/class-tiny-wp-base.php';
require dirname( __FILE__ ) . '/src/class-tiny-exception.php';
require dirname( __FILE__ ) . '/src/class-tiny-logger.php';
require dirname( __FILE__ ) . '/src/class-tiny-diagnostics.php';
require dirname( __FILE__ ) . '/src/class-tiny-compress.php';
require dirname( __FILE__ ) . '/src/class-tiny-bulk-optimization.php';
require dirname( __FILE__ ) . '/src/class-tiny-background-optimize.php';
require dirname( __FILE__ ) . '/src/class-tiny-image-size.php';
require dirname( __FILE__ ) . '/src/class-tiny-image.php';
require dirname( __FILE__ ) . '/src/class-tiny-settings.php';
require dirname( __FILE__ ) . '/src/class-tiny-plugin.php';
require dirname( __FILE__ ) . '/src/class-tiny-notices.php';
require dirname( __FILE__ ) . '/src/class-tiny-cli.php';
require dirname( __FILE__ ) . '/src/class-tiny-conversion.php';
require dirname( __FILE__ ) . '/src/class-tiny-picture.php';
require dirname( __FILE__ ) . '/src/class-tiny-dashboard.php';
require dirname( __FILE__ ) . '/src/class-tiny-apache-rewrite.php';
require dirname( __FILE__ ) . '/src/class-tiny-onboarding.php';
require dirname( __FILE__ ) . '/src/compatibility/wpml/class-tiny-wpml.php';
require dirname( __FILE__ ) . '/src/compatibility/as3cf/class-tiny-as3cf.php';
require dirname( __FILE__ ) . '/src/compatibility/woocommerce/class-tiny-woocommerce.php';

if ( Tiny_PHP::client_supported() ) {
	require dirname( __FILE__ ) . '/src/class-tiny-compress-client.php';
} else {
	require dirname( __FILE__ ) . '/src/class-tiny-compress-fopen.php';
}

add_action( 'admin_init', array( 'Tiny_Migrate', 'run' ) );

$tiny_plugin = new Tiny_Plugin();

if ( function_exists( 'wp_register_ability' ) ) {
	require_once dirname( __FILE__ ) . '/src/class-tiny-abilities.php';
	add_action( 'wp_abilities_api_init', array( $tiny_plugin, 'register_abilities' ) );
	add_filter( 'mcp_adapter_default_server_config', array( 'Tiny_Abilities', 'add_tools' ) );
}

register_uninstall_hook(
	__FILE__,
	array( 'Tiny_Plugin', 'uninstall' )
);

register_activation_hook(__FILE__, array('Tiny_Onboarding', 'on_activate') );