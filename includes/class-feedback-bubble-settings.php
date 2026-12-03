<?php
/**
 * Settings storage, defaults and helpers.
 *
 * @package AltimaFeedbackBubble
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings helper.
 */
class Feedback_Bubble_Settings {

	const OPTION = 'feedback_bubble_settings';

	/**
	 * Cached settings.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'              => 0,
			'language'             => '',
			'audience'             => 'roles',
			'roles'                => array( 'administrator', 'editor' ),
			'show_in_admin'        => 0,
			'bubble_color'         => '#2563eb',
			'position'             => 'bottom-right',
			'bubble_label'         => 'Feedback',
			'types'                => "bug|Bug\nfeature|Feature request\nimprovement|Improvement\ndesign|Design / layout\ncontent|Content / typo\nquestion|Question",
			'show_priority'        => 1,
			'allow_screenshot'     => 1,
			'auto_screenshot'      => 1,
			'allow_video'          => 1,
			'allow_audio'          => 1,
			'allow_upload'         => 1,
			'allow_element_pick'   => 1,
			'capture_console'      => 1,
			'max_video_seconds'    => 120,
			'max_upload_mb'        => 50,
			'guest_email'          => 'required',
			'notify_emails'        => '',
			'notify_new'           => 1,
			'notify_reporter'      => 1,
			'notify_attach'        => 1,
			'ai_webhook_url'       => '',
			'ai_webhook_secret'    => '',
			'ai_auto_queue'        => '',
			'ai_instructions'      => '',
			'ai_trigger_url'       => '',
			'ai_trigger_token'     => '',
			'ai_trigger_format'    => 'json',
			'ai_trigger_auto'      => 0,
			'delete_on_uninstall'  => 0,
			'spam_time_trap'       => 1,
			'spam_min_seconds'     => 3,
			'spam_daily_limit'     => 20,
			'spam_max_links'       => 3,
			'spam_disallowed'      => 1,
			'spam_akismet'         => 0,
			'guest_uploads'        => 1,
			'captcha'              => '',
			'turnstile_site_key'   => '',
			'turnstile_secret'     => '',
			'blocked_emails'       => '',
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$saved       = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		}
		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Forget the cache (after saving).
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Report types as slug => label.
	 *
	 * @return array
	 */
	public static function types() {
		$out   = array();
		$lines = preg_split( '/\r\n|\r|\n/', (string) self::get( 'types' ) );
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$parts = array_map( 'trim', explode( '|', $line, 2 ) );
			$slug  = sanitize_key( $parts[0] );
			$label = isset( $parts[1] ) && '' !== $parts[1] ? $parts[1] : $parts[0];
			if ( '' !== $slug ) {
				$out[ $slug ] = self::translate_default_label( $slug, $label );
			}
		}
		if ( empty( $out ) ) {
			$out['bug'] = __( 'Bug', 'altima-feedback-bubble' );
		}
		$out = apply_filters( 'feedback_bubble_types', $out );
		return $out;
	}

	/**
	 * The built-in types are saved in English; show them in the plugin's language.
	 * A label the site owner typed themselves is shown as typed.
	 *
	 * @param string $slug  Type slug.
	 * @param string $label Saved label.
	 * @return string
	 */
	private static function translate_default_label( $slug, $label ) {
		$english = array(
			'bug'         => 'Bug',
			'feature'     => 'Feature request',
			'improvement' => 'Improvement',
			'design'      => 'Design / layout',
			'content'     => 'Content / typo',
			'question'    => 'Question',
		);
		if ( ! isset( $english[ $slug ] ) || $english[ $slug ] !== $label ) {
			return $label;
		}
		$translated = array(
			'bug'         => __( 'Bug', 'altima-feedback-bubble' ),
			'feature'     => __( 'Feature request', 'altima-feedback-bubble' ),
			'improvement' => __( 'Improvement', 'altima-feedback-bubble' ),
			'design'      => __( 'Design / layout', 'altima-feedback-bubble' ),
			'content'     => __( 'Content / typo', 'altima-feedback-bubble' ),
			'question'    => __( 'Question', 'altima-feedback-bubble' ),
		);
		return $translated[ $slug ];
	}

	/**
	 * Text on the bubble: the default "Feedback" follows the plugin language.
	 *
	 * @return string
	 */
	public static function bubble_label() {
		$label = (string) self::get( 'bubble_label' );
		return 'Feedback' === $label ? __( 'Feedback', 'altima-feedback-bubble' ) : $label;
	}

	/**
	 * Translatable label for a type slug.
	 *
	 * @param string $slug Type slug.
	 * @return string
	 */
	public static function type_label( $slug ) {
		if ( 'crash' === $slug ) {
			return __( 'App crash', 'altima-feedback-bubble' );
		}
		$types = self::types();
		return isset( $types[ $slug ] ) ? $types[ $slug ] : ucfirst( (string) $slug );
	}

	/**
	 * Priorities.
	 *
	 * @return array
	 */
	public static function priorities() {
		return array(
			'low'      => __( 'Low', 'altima-feedback-bubble' ),
			'normal'   => __( 'Normal', 'altima-feedback-bubble' ),
			'high'     => __( 'High', 'altima-feedback-bubble' ),
			'critical' => __( 'Critical', 'altima-feedback-bubble' ),
		);
	}

	/**
	 * Workflow statuses.
	 *
	 * @return array
	 */
	public static function statuses() {
		return array(
			'new'          => __( 'New', 'altima-feedback-bubble' ),
			'acknowledged' => __( 'Acknowledged', 'altima-feedback-bubble' ),
			'in_progress'  => __( 'In progress', 'altima-feedback-bubble' ),
			'ai_queued'    => __( 'Queued for AI', 'altima-feedback-bubble' ),
			'ai_working'   => __( 'AI working', 'altima-feedback-bubble' ),
			'needs_review' => __( 'Needs review', 'altima-feedback-bubble' ),
			'ready_to_ship' => __( 'Ready to ship', 'altima-feedback-bubble' ),
			'resolved'     => __( 'Resolved', 'altima-feedback-bubble' ),
			'closed'       => __( 'Closed', 'altima-feedback-bubble' ),
			'wont_fix'     => __( 'Won\'t fix', 'altima-feedback-bubble' ),
			'spam'         => __( 'Spam', 'altima-feedback-bubble' ),
		);
	}

	/**
	 * Statuses that count as finished.
	 *
	 * @return array
	 */
	public static function closed_statuses() {
		return array( 'resolved', 'closed', 'wont_fix', 'spam' );
	}

	/**
	 * Label for a status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status_label( $status ) {
		$all = self::statuses();
		return isset( $all[ $status ] ) ? $all[ $status ] : (string) $status;
	}

	/**
	 * Sanitize the whole settings array (used by register_setting).
	 *
	 * @param array $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$d     = self::defaults();
		$old   = self::all();
		$out   = array();

		$bools = array( 'enabled', 'show_in_admin', 'show_priority', 'allow_screenshot', 'allow_video', 'allow_audio', 'allow_upload', 'allow_element_pick', 'capture_console', 'notify_new', 'notify_reporter', 'delete_on_uninstall', 'spam_time_trap', 'spam_disallowed', 'spam_akismet', 'guest_uploads', 'auto_screenshot', 'notify_attach', 'ai_trigger_auto' );
		foreach ( $bools as $key ) {
			$out[ $key ] = empty( $input[ $key ] ) ? 0 : 1;
		}

		$language        = isset( $input['language'] ) ? sanitize_text_field( $input['language'] ) : '';
		$out['language'] = isset( Feedback_Bubble_I18n::languages()[ $language ] ) ? $language : '';

		$out['audience'] = isset( $input['audience'] ) && in_array( $input['audience'], array( 'everyone', 'logged_in', 'roles' ), true ) ? $input['audience'] : $d['audience'];

		$roles        = isset( $input['roles'] ) && is_array( $input['roles'] ) ? array_map( 'sanitize_key', $input['roles'] ) : array();
		$valid_roles  = array_keys( wp_roles()->get_names() );
		$out['roles'] = array_values( array_intersect( $roles, $valid_roles ) );

		$color               = isset( $input['bubble_color'] ) ? sanitize_hex_color( $input['bubble_color'] ) : '';
		$out['bubble_color'] = $color ? $color : $d['bubble_color'];

		$out['position']     = isset( $input['position'] ) && in_array( $input['position'], array( 'bottom-right', 'bottom-left', 'middle-right', 'middle-left' ), true ) ? $input['position'] : $d['position'];
		$out['bubble_label'] = isset( $input['bubble_label'] ) ? sanitize_text_field( $input['bubble_label'] ) : $d['bubble_label'];

		$types = isset( $input['types'] ) ? sanitize_textarea_field( $input['types'] ) : '';
		$out['types'] = '' !== trim( $types ) ? $types : $d['types'];

		$out['max_video_seconds'] = isset( $input['max_video_seconds'] ) ? max( 5, min( 900, absint( $input['max_video_seconds'] ) ) ) : $d['max_video_seconds'];
		$out['max_upload_mb']     = isset( $input['max_upload_mb'] ) ? max( 1, min( 1024, absint( $input['max_upload_mb'] ) ) ) : $d['max_upload_mb'];

		$out['guest_email'] = isset( $input['guest_email'] ) && in_array( $input['guest_email'], array( 'required', 'optional', 'hidden' ), true ) ? $input['guest_email'] : $d['guest_email'];

		$emails = isset( $input['notify_emails'] ) ? explode( ',', (string) $input['notify_emails'] ) : array();
		$emails = array_filter( array_map( 'sanitize_email', array_map( 'trim', $emails ) ), 'is_email' );
		$out['notify_emails'] = implode( ', ', $emails );

		$url                   = isset( $input['ai_webhook_url'] ) ? esc_url_raw( trim( $input['ai_webhook_url'] ), array( 'https', 'http' ) ) : '';
		$out['ai_webhook_url'] = $url;

		$secret = isset( $input['ai_webhook_secret'] ) ? sanitize_text_field( $input['ai_webhook_secret'] ) : '';
		if ( '' === $secret ) {
			$secret = ! empty( $old['ai_webhook_secret'] ) ? $old['ai_webhook_secret'] : wp_generate_password( 40, false );
		}
		$out['ai_webhook_secret'] = $secret;

		$out['ai_trigger_url'] = isset( $input['ai_trigger_url'] ) ? esc_url_raw( trim( $input['ai_trigger_url'] ), array( 'https', 'http' ) ) : '';

		$token = isset( $input['ai_trigger_token'] ) ? sanitize_text_field( $input['ai_trigger_token'] ) : '';
		if ( ! empty( $input['ai_trigger_token_clear'] ) ) {
			$token = '';
		} elseif ( '' === $token ) {
			$token = ! empty( $old['ai_trigger_token'] ) ? $old['ai_trigger_token'] : '';
		}
		$out['ai_trigger_token'] = $token;

		$format                   = isset( $input['ai_trigger_format'] ) ? sanitize_key( $input['ai_trigger_format'] ) : 'json';
		$out['ai_trigger_format'] = in_array( $format, array( 'json', 'text' ), true ) ? $format : 'json';

		$auto = isset( $input['ai_auto_queue'] ) ? sanitize_text_field( $input['ai_auto_queue'] ) : '';
		$out['ai_auto_queue'] = in_array( $auto, array( '', 'bug', 'all' ), true ) ? $auto : '';

		$out['spam_min_seconds']   = isset( $input['spam_min_seconds'] ) ? max( 1, min( 60, absint( $input['spam_min_seconds'] ) ) ) : $d['spam_min_seconds'];
		$out['spam_daily_limit']   = isset( $input['spam_daily_limit'] ) ? min( 1000, absint( $input['spam_daily_limit'] ) ) : $d['spam_daily_limit'];
		$out['spam_max_links']     = isset( $input['spam_max_links'] ) ? min( 100, absint( $input['spam_max_links'] ) ) : $d['spam_max_links'];
		$out['captcha']            = isset( $input['captcha'] ) && 'turnstile' === $input['captcha'] ? 'turnstile' : '';
		$out['turnstile_site_key'] = isset( $input['turnstile_site_key'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $input['turnstile_site_key'] ) : '';
		$secret_in                 = isset( $input['turnstile_secret'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $input['turnstile_secret'] ) : '';
		$out['turnstile_secret']   = '' !== $secret_in ? $secret_in : ( isset( $old['turnstile_secret'] ) ? $old['turnstile_secret'] : '' );
		$blocked                   = isset( $input['blocked_emails'] ) ? preg_split( '/[\s,]+/', strtolower( (string) $input['blocked_emails'] ) ) : array();
		$blocked                   = array_filter(
			array_map( 'trim', (array) $blocked ),
			static function ( $e ) {
				return is_email( $e ) || (bool) preg_match( '/^@[a-z0-9.-]+\.[a-z]{2,}$/', $e );
			}
		);
		$out['blocked_emails']     = implode( "\n", array_unique( $blocked ) );
		if ( ! empty( $input['unblock_all_ips'] ) ) {
			delete_option( Feedback_Bubble_Spam::BLOCKED_IPS );
		}

		$out['ai_instructions'] = isset( $input['ai_instructions'] ) ? sanitize_textarea_field( $input['ai_instructions'] ) : '';

		self::flush();
		return $out;
	}
}
