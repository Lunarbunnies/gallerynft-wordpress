<?php
/**
 * Plugin Name: GalleryNFT WordPress
 * Plugin URI: https://github.com/Lunarbunnies/gallerynft-wordpress
 * Description: Manage and embed GalleryNFT on-chain curated galleries.
 * Version: 0.1.11
 * Author: Lunarbunnies
 * Author URI: https://github.com/Lunarbunnies
 * License: MIT
 * License URI: https://opensource.org/license/mit
 * Requires PHP: 8.1
 * Text Domain: gallerynft-wordpress
 */

if (!defined('ABSPATH')) {
    exit;
}

define('GALLERYNFT_WP_VERSION', '0.1.11');
define('GALLERYNFT_WP_FILE', __FILE__);
define('GALLERYNFT_WP_DIR', plugin_dir_path(__FILE__));
define('GALLERYNFT_WP_URL', plugin_dir_url(__FILE__));

require_once GALLERYNFT_WP_DIR . 'includes/class-gallerynft-rpc.php';
require_once GALLERYNFT_WP_DIR . 'includes/class-gallerynft-plugin.php';

add_action('plugins_loaded', static function () {
    GalleryNFT_Plugin::instance();
});
