<?php
/**
 * The feedback bubble on the site.
 *
 * @package AltimaFeedbackBubble
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front end.
 */
class Feedback_Bubble_Frontend {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin' ) );
	}

	/**
	 * Is the current visitor allowed to see the bubble and report?
	 *
	 * @return bool
	 */
	public static function visitor_can_report() {
		$s = Feedback_Bubble_Settings::all();
		if ( empty( $s['enabled'] ) ) {
			$allowed = false;
		} elseif ( 'everyone' === $s['audience'] ) {
			$allowed = true;
		} elseif ( ! is_user_logged_in() ) {
			$allowed = false;
		} elseif ( 'logged_in' === $s['audience'] ) {
			$allowed = true;
		} else {
			$user    = wp_get_current_user();
			$allowed = (bool) array_intersect( (array) $user->roles, (array) $s['roles'] ) || current_user_can( FEEDBACK_BUBBLE_CAP );
		}
		return (bool) apply_filters( 'feedback_bubble_visitor_can_report', $allowed );
	}

	/**
	 * Front-end assets.
	 */
	public static function enqueue() {
		if ( ! self::visitor_can_report() || is_customize_preview() ) {
			return;
		}
		self::load();
	}

	/**
	 * Optional: bubble inside wp-admin too.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue_admin( $hook ) {
		if ( ! Feedback_Bubble_Settings::get( 'show_in_admin' ) || ! self::visitor_can_report() ) {
			return;
		}
		if ( false !== strpos( (string) $hook, 'altima-feedback-bubble' ) ) {
			return; // Not on our own screens.
		}
		self::load();
	}

	/**
	 * Enqueue the widget and its config.
	 */
	private static function load() {
		$s = Feedback_Bubble_Settings::all();

		wp_enqueue_script( 'altima-feedback-bubble-widget', FEEDBACK_BUBBLE_URL . 'assets/js/widget.js', array(), feedback_bubble_asset_ver( 'assets/js/widget.js' ), true );

		// Visitors only: Cloudflare Turnstile security check, when the site owner added Turnstile keys.
		$captcha = ! is_user_logged_in() && Feedback_Bubble_Spam::captcha_enabled();
		if ( $captcha ) {
			// Turnstile is a third-party security-check service (like reCAPTCHA): its script can only be loaded from Cloudflare.
			// It is off by default, used only after the site owner adds their own Turnstile keys, and disclosed in readme.txt.
			wp_enqueue_script( 'altima-feedback-bubble-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit', array(), null, true ); // phpcs:ignore PluginCheck.CodeAnalysis.EnqueuedResourceOffloading.OffloadedContent, PluginCheck.CodeAnalysis.Offloading.OffloadedContent, WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Service script, see above; a version query would break it.
		}
		$guest_media = is_user_logged_in() || ! empty( $s['guest_uploads'] );

		$types = array();
		foreach ( Feedback_Bubble_Settings::types() as $slug => $label ) {
			$types[] = array(
				'value' => $slug,
				'label' => $label,
			);
		}
		$priorities = array();
		foreach ( Feedback_Bubble_Settings::priorities() as $slug => $label ) {
			$priorities[] = array(
				'value' => $slug,
				'label' => $label,
			);
		}

		$logged_in = is_user_logged_in();
		$config    = array(
			'restUrl'       => esc_url_raw( rest_url( Feedback_Bubble_REST::NS ) ),
			'nonce'         => $logged_in ? wp_create_nonce( 'wp_rest' ) : '',
			'cssUrl'        => FEEDBACK_BUBBLE_URL . 'assets/css/widget.css?ver=' . feedback_bubble_asset_ver( 'assets/css/widget.css' ),
			'loggedIn'      => $logged_in,
			'color'         => $s['bubble_color'],
			'position'      => $s['position'],
			'label'         => Feedback_Bubble_Settings::bubble_label(),
			'types'         => $types,
			'priorities'    => $s['show_priority'] ? $priorities : array(),
			'screenshot'    => $guest_media && $s['allow_screenshot'],
			'video'         => $guest_media && $s['allow_video'],
			'audio'         => (bool) $s['allow_audio'],
			'upload'        => $guest_media && $s['allow_upload'],
			'turnstile'     => $captcha ? (string) $s['turnstile_site_key'] : '',
			'shotLib'       => $guest_media && $s['allow_screenshot'] ? FEEDBACK_BUBBLE_URL . 'assets/vendor/modern-screenshot/modern-screenshot.min.js?ver=4.7.0' : '',
			'autoShot'      => $guest_media && $s['allow_screenshot'] && ! empty( $s['auto_screenshot'] ),
			'pick'          => (bool) $s['allow_element_pick'],
			'console'       => (bool) $s['capture_console'],
			'maxSeconds'    => (int) $s['max_video_seconds'],
			'maxMb'         => (int) $s['max_upload_mb'],
			'guestEmail'    => $logged_in ? 'hidden' : $s['guest_email'],
			'i18n'          => self::strings(),
		);

		wp_add_inline_script( 'altima-feedback-bubble-widget', 'window.FeedbackBubbleConfig = ' . wp_json_encode( apply_filters( 'feedback_bubble_widget_config', $config ) ) . ';', 'before' );
	}

	/**
	 * Translatable widget strings.
	 *
	 * @return array
	 */
	private static function strings() {
		return array(
			'open'          => __( 'Send feedback', 'altima-feedback-bubble' ),
			'close'         => __( 'Close', 'altima-feedback-bubble' ),
			'newReport'     => __( 'New report', 'altima-feedback-bubble' ),
			'myReports'     => __( 'My reports', 'altima-feedback-bubble' ),
			'whatKind'      => __( 'What would you like to report?', 'altima-feedback-bubble' ),
			'title'         => __( 'Short summary', 'altima-feedback-bubble' ),
			'titlePh'       => __( 'e.g. Checkout button does nothing', 'altima-feedback-bubble' ),
			'description'   => __( 'Details', 'altima-feedback-bubble' ),
			'descPh'        => __( 'What did you do, what did you expect, and what happened instead?', 'altima-feedback-bubble' ),
			'priority'      => __( 'Priority', 'altima-feedback-bubble' ),
			'name'          => __( 'Your name', 'altima-feedback-bubble' ),
			'email'         => __( 'Your email', 'altima-feedback-bubble' ),
			'optional'      => __( '(optional)', 'altima-feedback-bubble' ),
			'attach'        => __( 'Show us', 'altima-feedback-bubble' ),
			'screenshot'    => __( 'Screenshot', 'altima-feedback-bubble' ),
			'record'        => __( 'Record video', 'altima-feedback-bubble' ),
			'upload'        => __( 'Upload image', 'altima-feedback-bubble' ),
			'pick'          => __( 'Point at element', 'altima-feedback-bubble' ),
			'pickHint'      => __( 'Click the part of the page you mean. Press Esc to cancel.', 'altima-feedback-bubble' ),
			'picked'        => __( 'Element:', 'altima-feedback-bubble' ),
			'stop'          => __( 'Stop recording', 'altima-feedback-bubble' ),
			'recording'     => __( 'Recording', 'altima-feedback-bubble' ),
			'withMic'       => __( 'Include my microphone', 'altima-feedback-bubble' ),
			'remove'        => __( 'Remove', 'altima-feedback-bubble' ),
			'annotate'      => __( 'Draw on the screenshot to highlight the problem.', 'altima-feedback-bubble' ),
			'pen'           => __( 'Pen', 'altima-feedback-bubble' ),
			'box'           => __( 'Box', 'altima-feedback-bubble' ),
			'undo'          => __( 'Undo', 'altima-feedback-bubble' ),
			'send'          => __( 'Send feedback', 'altima-feedback-bubble' ),
			'sending'       => __( 'Sending…', 'altima-feedback-bubble' ),
			'thanks'        => __( 'Thank you! Your feedback was sent.', 'altima-feedback-bubble' ),
			'another'       => __( 'Send another', 'altima-feedback-bubble' ),
			'needText'      => __( 'Please add a short summary or some details.', 'altima-feedback-bubble' ),
			'needEmail'     => __( 'Please enter your email address.', 'altima-feedback-bubble' ),
			'captureFail'   => __( 'Screen capture was cancelled or is not supported in this browser. You can upload an image instead.', 'altima-feedback-bubble' ),
			'captureHint'   => __( 'Your browser will ask what to share — choose this tab.', 'altima-feedback-bubble' ),
			'tooBig'        => __( 'The file is too large.', 'altima-feedback-bubble' ),
			'noReports'     => __( 'You have not sent any reports yet.', 'altima-feedback-bubble' ),
			'loading'       => __( 'Loading…', 'altima-feedback-bubble' ),
			'reply'         => __( 'Reply', 'altima-feedback-bubble' ),
			'replyPh'       => __( 'Add more information…', 'altima-feedback-bubble' ),
			'you'           => __( 'You', 'altima-feedback-bubble' ),
			'team'          => __( 'Team', 'altima-feedback-bubble' ),
			'error'         => __( 'Something went wrong. Please try again.', 'altima-feedback-bubble' ),
			'dragHint'      => __( 'Drag to move', 'altima-feedback-bubble' ),
			'hide'          => __( 'Hide for this visit', 'altima-feedback-bubble' ),
			'capturing'     => __( 'Taking a screenshot…', 'altima-feedback-bubble' ),
			'captchaWait'   => __( 'Please wait for the security check to finish.', 'altima-feedback-bubble' ),
			'autoInfo'      => __( 'The page address, your browser details and any page errors are attached automatically.', 'altima-feedback-bubble' ),
		);
	}
}
