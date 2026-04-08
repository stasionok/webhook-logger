<?php
/**
 * Plugin Name: Webhook Logger
 * Description: Logs incoming webhooks (URL, headers, body, IP). Supports multiple URLs, filtering, and search in the admin area.
 * Version: 1.0.0
 * Author: stasionok
 * Author URI: https://t.me/stasionok
 * Text Domain: webhook-logger
 * Domain Path: /languages
 * License: GPLv3
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Requires at least: 5.0
 * Requires PHP: 7.3
 *
 * @package Webhook-Logger
 */

defined( 'ABSPATH' ) || exit;

const WL_REQUIRED_PHP_VERSION = '7.3';
const WL_REQUIRED_WP_VERSION  = '5.0';

/**
 * Checks if the system requirements are met.
 *
 * @return array Array of errors or empty if all is ok.
 */
function wl_requirements_met(): array {
	global $wp_version;

	$errors = array();

	if ( version_compare( PHP_VERSION, WL_REQUIRED_PHP_VERSION, '<' ) ) {
		$errors[] = sprintf(
			/* translators: 1: current php version, 2: required php version */
			esc_html__( 'Your server is running PHP version %1$s but this plugin requires at least PHP %2$s. Please run an upgrade.', 'webhook-logger' ),
			PHP_VERSION,
			WL_REQUIRED_PHP_VERSION
		);
	}

	if ( version_compare( $wp_version, WL_REQUIRED_WP_VERSION, '<' ) ) {
		$errors[] = sprintf(
			/* translators: 1: current WP version, 2: required WP version */
			esc_html__( 'Your WordPress running version is %1$s but this plugin requires at least version %2$s. Please run an upgrade.', 'webhook-logger' ),
			$wp_version,
			WL_REQUIRED_WP_VERSION
		);
	}

	return $errors;
}

/**
 * Begins execution of the plugin.
 */
function wl_run(): void {
	require_once __DIR__ . '/controller/class-webhook-logger-controller.php';
	$plugin = new Webhook_Logger_Controller();
}

$wl_errors = wl_requirements_met();

if ( empty( $wl_errors ) ) {
	// We need to require the controller for the activation hook even if not running yet.
	require_once __DIR__ . '/controller/class-webhook-logger-controller.php';
	register_activation_hook( __FILE__, array( 'Webhook_Logger_Controller', 'activate' ) );

	wl_run();
} else {
	add_action( 'admin_notices', function () use ( $wl_errors ) {
		$errors = $wl_errors;
		require_once __DIR__ . '/views/requirements-error.php';
	} );
}
