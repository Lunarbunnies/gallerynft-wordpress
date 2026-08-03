<?php
/**
 * Cleanup GalleryNFT WordPress options on uninstall.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('gallerynft_wp_settings');
delete_option('gallerynft_wp_references');
delete_transient('gallerynft_validation_result');
