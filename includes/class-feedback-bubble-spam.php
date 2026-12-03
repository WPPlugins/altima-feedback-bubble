<?php
/**
 * Spam protection for reports from the bubble.
 *
 * Checks run in this order and end in one decision:
 * - drop  : obvious bots (honeypot, sent too fast, blocked sender). Nothing is stored; the
 *           sender still sees "thank you" so a bot learns nothing.
 * - error : the visitor must do something (failed CAPTCHA, daily limit reached).
 * - spam  : stored with status "spam" for the admin to review: no emails, never sent to AI.
 * - allow : a normal report.
 *
 * Visitor IP addresses are never stored. A keyed hash of the IP is kept with each report
 * so a sender can be blocked, and it cannot be turned back into the address.
 *
 * @package AltimaFeedbackBubble
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Spam protection.
 */
class Feedback_Bubble_Spam {

	const BLOCKED_IPS = 'feedback_bubble_blocked_ips';

	/**
	 * Raw client IP (only used in memory, for hashing, Akismet and Turnstile).
	 *
	 * @return string
	 */
	public static function ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return (string) apply_filters( 'feedback_bubble_client_ip', $ip );
	}

	/**
	 * Keyed, one-way hash of the client IP.
	 *
	 * @param string $ip IP (defaults to the current client).
	 * @return string
	 */
	public static function ip_hash( $ip = null ) {
		$ip = null === $ip ? self::ip() : $ip;
		return '' === $ip ? '' : substr( hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) . 'feedback_bubble_ip' ), 0, 32 );
	}

	/**
	 * Blocked emails from the settings.
	 *
	 * @return array
	 */
	public static function blocked_emails() {
		$lines = preg_split( '/[\s,]+/', strtolower( (string) Feedback_Bubble_Settings::get( 'blocked_emails' ) ) );
		return array_values( array_filter( array_map( 'trim', $lines ) ) );
	}

	/**
	 * Blocked IP hashes.
	 *
	 * @return array
	 */
	public static function blocked_ips() {
		$list = get_option( self::BLOCKED_IPS, array() );
		return is_array( $list ) ? $list : array();
	}

	/**
	 * Is this sender blocked?
	 *
	 * @param string $ip_hash IP hash.
	 * @param string $email   Email.
	 * @return bool
	 */
	public static function is_blocked( $ip_hash, $email ) {
		if ( '' !== $ip_hash && in_array( $ip_hash, self::blocked_ips(), true ) ) {
			return true;
		}
		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email ) {
			return false;
		}
		foreach ( self::blocked_emails() as $rule ) {
			// "@domain.com" blocks a whole domain.
			if ( $rule === $email || ( 0 === strpos( $rule, '@' ) && substr( $email, -strlen( $rule ) ) === $rule ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Block the sender of a report (IP hash and, when known, email).
	 *
	 * @param object $report Report.
	 */
	public static function block_sender( $report ) {
		$env = is_array( $report->env ) ? $report->env : array();
		if ( ! empty( $env['ip_hash'] ) ) {
			$ips = self::blocked_ips();
			if ( ! in_array( $env['ip_hash'], $ips, true ) ) {
				$ips[] = $env['ip_hash'];
				update_option( self::BLOCKED_IPS, array_slice( $ips, -5000 ), false );
			}
		}
		$email = strtolower( trim( (string) $report->reporter_email ) );
		if ( '' !== $email && ! $report->user_id && ! in_array( $email, self::blocked_emails(), true ) ) {
			$settings                   = get_option( Feedback_Bubble_Settings::OPTION, array() );
			$settings                   = is_array( $settings ) ? $settings : array();
			$current                    = isset( $settings['blocked_emails'] ) ? trim( (string) $settings['blocked_emails'] ) : '';
			$settings['blocked_emails'] = trim( $current . "\n" . $email );
			update_option( Feedback_Bubble_Settings::OPTION, $settings );
			Feedback_Bubble_Settings::flush();
		}
	}

	/**
	 * Visitor's reports today (and count this one).
	 *
	 * @param string $ip_hash IP hash.
	 * @return bool True while under the daily limit.
	 */
	private static function daily_ok( $ip_hash ) {
		$limit = (int) Feedback_Bubble_Settings::get( 'spam_daily_limit' );
		if ( $limit <= 0 || '' === $ip_hash ) {
			return true;
		}
		$key   = 'feedback_bubble_day_' . substr( $ip_hash, 0, 20 ) . '_' . gmdate( 'Ymd' );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, DAY_IN_SECONDS );
		return true;
	}

	/**
	 * Number of links in a text.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	public static function count_links( $text ) {
		return (int) preg_match_all( '#(https?://|www\.)[^\s]+#i', (string) $text );
	}

	/**
	 * Is Turnstile set up?
	 *
	 * @return bool
	 */
	public static function captcha_enabled() {
		return 'turnstile' === Feedback_Bubble_Settings::get( 'captcha' )
			&& '' !== (string) Feedback_Bubble_Settings::get( 'turnstile_site_key' )
			&& '' !== (string) Feedback_Bubble_Settings::get( 'turnstile_secret' );
	}

	/**
	 * A signed "the form opened at" time for the time trap (1.1.1).
	 *
	 * @return string
	 */
	public static function stamp() {
		$t = (string) time();
		return $t . '.' . substr( hash_hmac( 'sha256', $t, wp_salt( 'nonce' ) . '|fbubble-stamp' ), 0, 32 );
	}

	/**
	 * Seconds since a stamp was issued, or false when it was not made by this site.
	 *
	 * @param string $stamp Stamp from stamp().
	 * @return float|false
	 */
	public static function stamp_age( $stamp ) {
		if ( ! preg_match( '/^(\d{9,12})\.([a-f0-9]{32})$/', $stamp, $m ) ) {
			return false;
		}
		if ( ! hash_equals( substr( hash_hmac( 'sha256', $m[1], wp_salt( 'nonce' ) . '|fbubble-stamp' ), 0, 32 ), $m[2] ) ) {
			return false;
		}
		return (float) ( time() - (int) $m[1] );
	}

	/**
	 * Verify a Cloudflare Turnstile token.
	 *
	 * @param string $token Token from the widget.
	 * @return bool
	 */
	public static function verify_turnstile( $token ) {
		if ( '' === (string) $token ) {
			return false;
		}
		$res = wp_remote_post(
			'https://challenges.cloudflare.com/turnstile/v0/siteverify', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Server-side verification call of the optional, disclosed Turnstile service; nothing is loaded from it.
			array(
				'timeout' => 10,
				'body'    => array(
					'secret'   => (string) Feedback_Bubble_Settings::get( 'turnstile_secret' ),
					'response' => (string) $token,
					'remoteip' => self::ip(),
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return false;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		return is_array( $data ) && ! empty( $data['success'] );
	}

	/**
	 * Is Akismet installed and connected?
	 *
	 * @return bool
	 */
	public static function akismet_available() {
		return class_exists( 'Akismet' ) && is_callable( array( 'Akismet', 'get_api_key' ) ) && is_callable( array( 'Akismet', 'http_post' ) ) && '' !== (string) Akismet::get_api_key();
	}

	/**
	 * Ask Akismet whether a report is spam.
	 *
	 * @param array $data Report fields (reporter_name, reporter_email, title, description, page_url).
	 * @return bool
	 */
	private static function akismet_says_spam( array $data ) {
		$query = array(
			'blog'                 => home_url(),
			'blog_lang'            => get_locale(),
			'blog_charset'         => get_option( 'blog_charset' ),
			'user_ip'              => self::ip(),
			'user_agent'           => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
			'referrer'             => isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '',
			'permalink'            => (string) $data['page_url'],
			'comment_type'         => 'contact-form',
			'comment_author'       => (string) $data['reporter_name'],
			'comment_author_email' => (string) $data['reporter_email'],
			'comment_content'      => trim( $data['title'] . "\n\n" . $data['description'] ),
		);
		$response = Akismet::http_post( http_build_query( $query ), 'comment-check' );
		return is_array( $response ) && isset( $response[1] ) && 'true' === trim( (string) $response[1] );
	}

	/**
	 * Decide what to do with a new report.
	 *
	 * @param WP_REST_Request $req  Request.
	 * @param array           $data Cleaned report fields.
	 * @return array { action: allow|drop|spam|error, reason: string, error?: WP_Error }
	 */
	public static function check( WP_REST_Request $req, array $data ) {
		$s       = Feedback_Bubble_Settings::all();
		$guest   = ! is_user_logged_in();
		$ip_hash = self::ip_hash();

		// Honeypot: a hidden field only bots fill in.
		if ( '' !== (string) $req->get_param( 'website' ) ) {
			return self::result( 'drop', 'honeypot' );
		}
		if ( self::is_blocked( $ip_hash, $data['reporter_email'] ) ) {
			return self::result( 'drop', 'blocked' );
		}
		if ( ! $guest ) {
			return self::result( 'allow', '' ); // Logged-in users are trusted; the remaining checks are for visitors.
		}

		// Time trap: people need more than a few seconds to fill in the form.
		if ( ! empty( $s['spam_time_trap'] ) ) {
			// 1.1.1 (security): measure the time on the server with the signed stamp the form fetched when it opened.
			// A forged stamp is dropped. Pages still cached with the older script send no stamp; for those the
			// browser's own count is used, as before.
			$stamp   = (string) $req->get_param( 'form_stamp' );
			$elapsed = '' !== $stamp ? self::stamp_age( $stamp ) : (float) $req->get_param( 'elapsed' );
			if ( false === $elapsed ) {
				return self::result( 'drop', 'bad_stamp' );
			}
			if ( $elapsed < max( 1, (int) $s['spam_min_seconds'] ) ) {
				return self::result( 'drop', 'too_fast' );
			}
		}

		if ( self::captcha_enabled() && ! self::verify_turnstile( (string) $req->get_param( 'captcha_token' ) ) ) {
			return self::result(
				'error',
				'captcha',
				new WP_Error( 'feedback_bubble_captcha', __( 'Please complete the security check and try again.', 'altima-feedback-bubble' ), array( 'status' => 400 ) )
			);
		}

		if ( ! self::daily_ok( $ip_hash ) ) {
			return self::result(
				'error',
				'daily_limit',
				new WP_Error( 'feedback_bubble_daily', __( 'You have sent the most reports allowed for today. Please try again tomorrow.', 'altima-feedback-bubble' ), array( 'status' => 429 ) )
			);
		}

		$text      = $data['title'] . "\n" . $data['description'];
		$max_links = (int) $s['spam_max_links'];
		if ( $max_links > 0 && self::count_links( $text ) > $max_links ) {
			return self::result( 'spam', 'links' );
		}

		if ( ! empty( $s['spam_disallowed'] ) && function_exists( 'wp_check_comment_disallowed_list' ) ) {
			$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
			if ( wp_check_comment_disallowed_list( $data['reporter_name'], $data['reporter_email'], '', $text, self::ip(), $ua ) ) {
				return self::result( 'spam', 'disallowed' );
			}
		}

		if ( ! empty( $s['spam_akismet'] ) && self::akismet_available() && self::akismet_says_spam( $data ) ) {
			return self::result( 'spam', 'akismet' );
		}

		return self::result( 'allow', '' );
	}

	/**
	 * Build a decision.
	 *
	 * @param string        $action Action.
	 * @param string        $reason Reason code.
	 * @param WP_Error|null $error  Error for "error".
	 * @return array
	 */
	private static function result( $action, $reason, $error = null ) {
		$out = array(
			'action' => $action,
			'reason' => $reason,
		);
		if ( $error ) {
			$out['error'] = $error;
		}
		return apply_filters( 'feedback_bubble_spam_decision', $out );
	}

	/**
	 * Human label for a spam reason.
	 *
	 * @param string $reason Reason code.
	 * @return string
	 */
	public static function reason_label( $reason ) {
		$labels = array(
			'links'      => __( 'too many links', 'altima-feedback-bubble' ),
			'disallowed' => __( 'matches your Disallowed Comment Keys', 'altima-feedback-bubble' ),
			'akismet'    => __( 'flagged by Akismet', 'altima-feedback-bubble' ),
			'manual'     => __( 'marked by an administrator', 'altima-feedback-bubble' ),
		);
		return isset( $labels[ $reason ] ) ? $labels[ $reason ] : (string) $reason;
	}
}
