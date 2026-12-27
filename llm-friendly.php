<?php
/**
 *  Plugin Name:    LLM Friendly
 *  Plugin URI:     https://github.com/sherer-pro/llm-friendly
 *  Description:    Publish llms.txt, Markdown exports and optional structured catalogs for selected public WordPress content.
 *  Version:        0.5.0
 *  Requires at least: 6.0
 *  Requires PHP:   7.4
 *  Author:         Pavel Sherer
 *  Author URI:     https://sherer.pro
 *  License:        GPL-3.0-or-later
 *  License URI:    https://www.gnu.org/licenses/gpl-3.0.html
 *  Text Domain:    llm-friendly
 *  Domain Path:    /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Current plugin version, used for caches and asset URLs.
 * Update this value and the plugin header together so WordPress detects updates correctly.
 */
define( 'LLMF_VERSION', '0.5.0' );
define( 'LLMF_FILE', __FILE__ );
define( 'LLMF_DIR', plugin_dir_path( __FILE__ ) );
define( 'LLMF_URL', plugin_dir_url( __FILE__ ) );

/**
 * Check minimum requirements.
 *
 * @return bool
 */
function llmf_requirements_met() {
	$php_ok = version_compare( PHP_VERSION, '7.4', '>=' );

	$wp_version = get_bloginfo( 'version' );
	$wp_ok      = is_string( $wp_version ) ? version_compare( $wp_version, '6.0', '>=' ) : false;

	return $php_ok && $wp_ok;
}

/**
 * Show admin notice if requirements are not met.
 *
 * @return void
 */
function llmf_requirements_notice() {
	// A background request or a visit by an author must not consume this explanation.
	if ( ! current_user_can( 'activate_plugins' ) || wp_doing_ajax() ) {
		return;
	}
	$plugin = plugin_basename( __FILE__ );
	$network = is_multisite() && is_plugin_active_for_network( $plugin );
	if ( $network && ! current_user_can( 'manage_network_plugins' ) ) {
		return;
	}

	$php_ok     = version_compare( PHP_VERSION, '7.4', '>=' );
	$wp_version = get_bloginfo( 'version' );
	$wp_ok      = is_string( $wp_version ) ? version_compare( $wp_version, '6.0', '>=' ) : false;

	$errors = array();

	if ( ! $php_ok ) {
		$errors[] = sprintf(
		/* translators: 1: Current PHP version, 2: Required PHP version */
			esc_html__( 'PHP version %1$s detected. Required: %2$s+', 'llm-friendly' ),
			esc_html( PHP_VERSION ),
			'7.4'
		);
	}

	if ( ! $wp_ok ) {
		$errors[] = sprintf(
		/* translators: 1: Current WP version, 2: Required WP version */
			esc_html__( 'WordPress version %1$s detected. Required: %2$s+', 'llm-friendly' ),
			esc_html( is_string( $wp_version ) ? $wp_version : '' ),
			'6.0'
		);
	}

	if ( empty( $errors ) ) {
		return;
	}

	// All plugin services have already stopped. Remove the active flag on the first
	// administrator screen that actually renders notices, including the dashboard.
	deactivate_plugins( $plugin, false, $network );

	$heading = esc_html__( 'LLM Friendly is disabled due to unmet requirements:', 'llm-friendly' );

	echo '<div class="notice notice-error"><p><strong>' . esc_html($heading) . '</strong></p><ul>';

	foreach ( $errors as $msg ) {
		echo '<li>' . esc_html( $msg ) . '</li>';
	}

	echo '</ul></div>';
}

/**
 * Prevent activation when requirements are not met.
 *
 * @return void
 */
function llmf_activate() {
	if ( ! llmf_requirements_met() ) {
		if ( is_admin() ) {
			add_action( 'admin_notices', 'llmf_requirements_notice' );
		}
		wp_die( esc_html__( 'LLM Friendly cannot be activated because the environment does not meet the minimum requirements.', 'llm-friendly' ) );
	}
	\LLMFriendly\Plugin::activate();
}

function llmf_deactivate() {
	if ( class_exists( '\LLMFriendly\Plugin', false ) ) {
		\LLMFriendly\Plugin::deactivate();
	} else {
		wp_clear_scheduled_hook( 'llmf_catalog_scan' );
		wp_clear_scheduled_hook( 'llmf_regenerate_llms_cache' );
		flush_rewrite_rules();
	}
}

/**
 * Load plugin translations after WordPress initializes the locale.
 *
 * @return void
 */
function llmf_load_textdomain() {
	$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
	$mofile = LLMF_DIR . 'languages/llm-friendly-' . $locale . '.mo';

	if ( is_readable( $mofile ) ) {
		load_textdomain( 'llm-friendly', $mofile );
	}

	load_plugin_textdomain(
		'llm-friendly',
		false,
		dirname( plugin_basename( __FILE__ ) ) . '/languages'
	);
}

add_action( 'init', 'llmf_load_textdomain', 0 );

register_activation_hook( __FILE__, 'llmf_activate' );
register_deactivation_hook( __FILE__, 'llmf_deactivate' );

// Do not parse the PHP 7.4 implementation on an incompatible runtime.
if ( ! llmf_requirements_met() ) {
	add_action( 'admin_notices', 'llmf_requirements_notice' );
	add_action( 'network_admin_notices', 'llmf_requirements_notice' );
	return;
}

require_once LLMF_DIR . 'inc/Options.php';
require_once LLMF_DIR . 'inc/Markdown.php';
require_once LLMF_DIR . 'inc/Response.php';
require_once LLMF_DIR . 'inc/Content.php';
require_once LLMF_DIR . 'inc/Lease.php';
require_once LLMF_DIR . 'inc/Catalog.php';
require_once LLMF_DIR . 'inc/Exporter.php';
require_once LLMF_DIR . 'inc/Llms.php';
require_once LLMF_DIR . 'inc/Rewrites.php';
require_once LLMF_DIR . 'inc/Diagnostics.php';
require_once LLMF_DIR . 'inc/Settings.php';
require_once LLMF_DIR . 'inc/Admin.php';
require_once LLMF_DIR . 'inc/UnavailableMarkdown.php';
require_once LLMF_DIR . 'inc/Plugin.php';

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'llmf_add_settings_link' );

function llmf_add_settings_link( $links ) {
	$url = admin_url( 'options-general.php?page=llm-friendly' );

	$settings_link = '<a href="' . esc_url( $url ) . '">'
	                 . esc_html__( 'Settings', 'llm-friendly' )
	                 . '</a>';

	array_unshift( $links, $settings_link );

	return $links;
}

/**
 * Important: do NOT call Plugin->init() directly here.
 * Boot plugin after all plugins are loaded.
 */
add_action( 'plugins_loaded', array( '\LLMFriendly\Plugin', 'instance' ) );
