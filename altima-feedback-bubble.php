<?php
/**
 * Plugin Name:       Altima Feedback Bubble
 * Description:       A draggable feedback bubble for your site. Visitors and testers report bugs, feature requests and more with an annotated screenshot or a screen recording; you triage, reply and hand the work to your developer or AI coding agent from one admin inbox.
 * Version:           1.1.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Altima Web
 * Author URI:        https://altimaweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       altima-feedback-bubble
 * Domain Path:       /languages
 *
 * @package AltimaFeedbackBubble
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FEEDBACK_BUBBLE_VERSION', '1.1.2' );
define( 'FEEDBACK_BUBBLE_DB_VERSION', '2' );
define( 'FEEDBACK_BUBBLE_FILE', __FILE__ );
define( 'FEEDBACK_BUBBLE_DIR', plugin_dir_path( __FILE__ ) );
define( 'FEEDBACK_BUBBLE_URL', plugin_dir_url( __FILE__ ) );
define( 'FEEDBACK_BUBBLE_CAP', 'manage_feedback_bubble' );

require_once FEEDBACK_BUBBLE_DIR . 'includes/class-feedback-bubble-i18n.php';
require_once FEEDBACK_BUBBLE_DIR . 'includes/class-feedback-bubble-settings.php';
require_once FEEDBACK_BUBBLE_DIR . 'includes/class-feedback-bubble-db.php';
require_once FEEDBACK_BUBBLE_DIR . 'includes/class-feedback-bubble-media.php';
require_once FEEDBACK_BUBBLE_DIR . 'includes/class-feedback-bubble-spam.php';
require_once FEEDBACK_BUBBLE_DIR . 'includes/class-feedback-bubble-apps.php';
require_once FEEDBACK_BUBBLE_DIR . 'includes/class-feedback-bubble-notify.php';
require_once FEEDBACK_BUBBLE_DIR . 'includes/class-feedback-bubble-ai.php';
require_once FEEDBACK_BUBBLE_DIR . 'includes/class-feedback-bubble-rest.php';
require_once FEEDBACK_BUBBLE_DIR . 'includes/class-feedback-bubble-frontend.php';

if ( is_admin() ) {
	require_once FEEDBACK_BUBBLE_DIR . 'includes/class-feedback-bubble-admin.php';
}

// Language: bundled translations and the optional fixed plugin language.
Feedback_Bubble_I18n::init();

/**
 * Cache-busting version for a bundled file: plugin version plus the file's modification time,
 * so a rebuilt file is never served stale by browser, server or CDN caches.
 *
 * @param string $rel Path inside the plugin folder.
 * @return string
 */
function feedback_bubble_asset_ver( $rel ) {
	$path = FEEDBACK_BUBBLE_DIR . ltrim( $rel, '/' );
	return FEEDBACK_BUBBLE_VERSION . ( file_exists( $path ) ? '.' . filemtime( $path ) : '' );
}

/**
 * Add a report to the Feedback inbox from another plugin on this site, e.g. app feedback received elsewhere.
 * See Feedback_Bubble_Apps::add_external() for the fields. Safe to call from any plugin: check
 * function_exists( 'feedback_bubble_add_report' ) first.
 *
 * @param array $data Report fields.
 * @return int|WP_Error Report ID.
 */
function feedback_bubble_add_report( array $data ) {
	return Feedback_Bubble_Apps::add_external( $data );
}

/**
 * Activation: create tables, grant the capability, prepare private storage.
 */
function feedback_bubble_activate() {
	Feedback_Bubble_DB::install();
	Feedback_Bubble_Media::prepare_storage();

	if ( false === get_option( Feedback_Bubble_Settings::OPTION ) ) {
		add_option( Feedback_Bubble_Settings::OPTION, Feedback_Bubble_Settings::defaults() );
	}
}
register_activation_hook( __FILE__, 'feedback_bubble_activate' );

/**
 * Boot every component.
 */
function feedback_bubble_init() {
	Feedback_Bubble_DB::maybe_upgrade();
	Feedback_Bubble_Media::init();
	Feedback_Bubble_Notify::init();
	Feedback_Bubble_AI::init();
	Feedback_Bubble_REST::init();
	Feedback_Bubble_Frontend::init();
	Feedback_Bubble_Apps::init();

	if ( is_admin() ) {
		Feedback_Bubble_Admin::init();
	}
}
add_action( 'plugins_loaded', 'feedback_bubble_init' );

/**
 * Settings link on the Plugins screen.
 *
 * @param array $links Existing links.
 * @return array
 */
function feedback_bubble_action_links( $links ) {
	$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=altima-feedback-bubble-settings' ) ) . '">' . esc_html__( 'Settings', 'altima-feedback-bubble' ) . '</a>';
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'feedback_bubble_action_links' );
