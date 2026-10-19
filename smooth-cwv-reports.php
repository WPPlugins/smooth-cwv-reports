<?php
/*
 * Plugin Name:         Smooth CWV Reports
 * Description:         Run PageSpeed Insights audits with your API key. Store JSON locally or in Smooth Bundle with cloud PDFs.
 * Requires at least:   6.2
 * Requires PHP:        8.1
 * Author:              Smooth Bundle
 * Author URI:          https://smoothbundle.com
 * License:             GPL v2 or later
 * Text Domain:         smooth-cwv-reports
 * Version:             1.4.1
 */
namespace SmoothBundle\CWVReports;
defined( 'ABSPATH' ) || exit;
define( 'SMOOTH_CWV_VERSION', '1.4.1' );
define( 'SMOOTH_CWV_FILE', __FILE__ );
require __DIR__ . '/includes/autoload.php';
register_activation_hook( __FILE__, [ Data::class, 'install' ] );
register_deactivation_hook( __FILE__, [ Runner::class, 'deactivate' ] );
add_action( 'init', [ Data::class, 'maybe_install' ], 0 );
add_action( 'plugins_loaded', static function () {
    new Runner();
    new Admin();
    new Toolbar();
} );
