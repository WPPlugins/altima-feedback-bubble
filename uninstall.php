<?php
/**
 * Uninstall: removes data only when the site owner asked for it in Settings → Advanced.
 *
 * @package AltimaFeedbackBubble
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$feedback_bubble_settings = get_option( 'feedback_bubble_settings', array() );
if ( empty( $feedback_bubble_settings['delete_on_uninstall'] ) ) {
	return;
}

require_once __DIR__ . '/includes/class-feedback-bubble-settings.php';
require_once __DIR__ . '/includes/class-feedback-bubble-db.php';
require_once __DIR__ . '/includes/class-feedback-bubble-media.php';

Feedback_Bubble_DB::drop();
Feedback_Bubble_Media::delete_all();

delete_option( 'feedback_bubble_settings' );
delete_option( 'feedback_bubble_db_version' );
delete_option( 'feedback_bubble_agent_key' );
delete_option( 'feedback_bubble_blocked_ips' );
delete_option( 'feedback_bubble_apps' );
delete_metadata( 'user', 0, 'feedback_bubble_per_page', '', true );

foreach ( wp_roles()->role_objects as $feedback_bubble_role ) {
	$feedback_bubble_role->remove_cap( 'manage_feedback_bubble' );
}
