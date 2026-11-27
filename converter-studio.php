<?php
/**
 * Plugin Name:       Converter Studio – AVIF, WebP & HEIC Converter
 * Plugin URI:        https://converter.studio/wordpress
 * Description:       Turns iPhone HEIC photos into JPEGs, makes AVIF or WebP copies and compressed versions of your images, and PDFs of Office files with the free desktop app: in your browser, on your server or on your computer. No account, no quota, no external requests; your original files are never changed.
 * Version:           1.0.3
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Converter Studio
 * Author URI:        https://converter.studio
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       converter-studio
 *
 * @package ConverterStudio
 */

namespace ConverterStudio;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CONVERTER_STUDIO_VERSION', '1.0.3' );
define( 'CONVERTER_STUDIO_FILE', __FILE__ );
define( 'CONVERTER_STUDIO_DIR', __DIR__ );

require_once CONVERTER_STUDIO_DIR . '/includes/class-settings.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-media.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-queue.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-copies.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-compress.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-delivery.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-jobs.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-video.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-office.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-server.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-desktop.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-scan.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-rest.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-uploads.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-admin.php';
require_once CONVERTER_STUDIO_DIR . '/includes/class-welcome.php';

Settings::init();
Copies::init();
Compress::init();
Delivery::init();
Uploads::init();
Server::init();
Desktop::init();
Rest::init();
Admin::init();
Welcome::init();
