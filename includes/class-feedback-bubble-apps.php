<?php
/**
 * Apps: mobile / desktop applications that send crash reports and in-app feedback.
 *
 * Each app is registered under Feedback → Apps and gets its own secret key. The app sends
 * JSON to POST /wp-json/altima-feedback-bubble/v1/app/report with the header
 * "X-Feedback-Bubble-App-Key: <key>" (or "Authorization: Bearer <key>").
 *
 * Crashes are grouped: the same exception at the same place in the code (its "fingerprint")
 * adds to the existing report's occurrence count instead of creating a new report. A crash that
 * comes back after it was marked resolved re-opens the report as a regression.
 *
 * @package AltimaFeedbackBubble
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Apps.
 */
class Feedback_Bubble_Apps {

	const OPTION = 'feedback_bubble_apps';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Platforms an app can be.
	 *
	 * @return array
	 */
	public static function platforms() {
		return array(
			'android' => 'Android',
			'ios'     => 'iOS',
			'desktop' => __( 'Desktop', 'altima-feedback-bubble' ),
			'web'     => __( 'Web app', 'altima-feedback-bubble' ),
			'other'   => __( 'Other', 'altima-feedback-bubble' ),
		);
	}

	/**
	 * Registered apps (id => data). Keys are stored only as hashes.
	 *
	 * @return array
	 */
	public static function all() {
		$apps = get_option( self::OPTION, array() );
		return is_array( $apps ) ? $apps : array();
	}

	/**
	 * Register an app.
	 *
	 * @param string $name     Name.
	 * @param string $platform Platform.
	 * @return array { id, key } The plain key is returned only here.
	 */
	public static function create( $name, $platform ) {
		$apps = self::all();
		$id   = 'app_' . strtolower( wp_generate_password( 10, false ) );
		$key  = 'fbapp_' . wp_generate_password( 40, false );
		$apps[ $id ] = array(
			'name'      => mb_substr( sanitize_text_field( $name ), 0, 80 ),
			'platform'  => isset( self::platforms()[ $platform ] ) ? $platform : 'other',
			'hash'      => hash( 'sha256', $key ),
			'hint'      => substr( $key, 0, 10 ) . '…' . substr( $key, -4 ),
			'created'   => time(),
			'last_seen' => 0,
		);
		update_option( self::OPTION, $apps, false );
		return array(
			'id'  => $id,
			'key' => $key,
		);
	}

	/**
	 * Remove an app (its key stops working; its reports stay).
	 *
	 * @param string $id App ID.
	 */
	public static function revoke( $id ) {
		$apps = self::all();
		unset( $apps[ $id ] );
		update_option( self::OPTION, $apps, false );
	}

	/**
	 * Find the app a key belongs to.
	 *
	 * @param string $key Key.
	 * @return string App ID or ''.
	 */
	public static function find_by_key( $key ) {
		if ( ! is_string( $key ) || '' === $key ) {
			return '';
		}
		$hash = hash( 'sha256', $key );
		foreach ( self::all() as $id => $app ) {
			if ( isset( $app['hash'] ) && hash_equals( $app['hash'], $hash ) ) {
				return (string) $id;
			}
		}
		return '';
	}

	/**
	 * REST route.
	 */
	public static function routes() {
		register_rest_route(
			Feedback_Bubble_REST::NS,
			'/app/report',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'receive' ),
				'permission_callback' => array( __CLASS__, 'auth' ),
			)
		);
	}

	/**
	 * Authenticate the app by its key.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return bool|WP_Error
	 */
	public static function auth( WP_REST_Request $req ) {
		$key  = (string) $req->get_header( 'x_feedback_bubble_app_key' );
		$auth = (string) $req->get_header( 'authorization' );
		if ( '' === $key && preg_match( '/^Bearer\s+(\S+)$/i', $auth, $m ) ) {
			$key = $m[1];
		}
		$id = self::find_by_key( $key );
		if ( '' === $id ) {
			return new WP_Error( 'feedback_bubble_app_key', __( 'Invalid or missing app key.', 'altima-feedback-bubble' ), array( 'status' => 401 ) );
		}
		$req->set_param( '_fb_app_id', $id );
		return true;
	}

	/**
	 * Per-app rate limit.
	 *
	 * @param string $app_id App ID.
	 * @return bool
	 */
	private static function rate_ok( $app_id ) {
		$key   = 'feedback_bubble_app_rl_' . substr( md5( $app_id ), 0, 16 );
		$count = (int) get_transient( $key );
		$limit = (int) apply_filters( 'feedback_bubble_app_rate_limit', 300, $app_id );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * Short text field from the request.
	 *
	 * @param WP_REST_Request $req Request.
	 * @param string          $key Field.
	 * @param int             $max Max length.
	 * @return string
	 */
	private static function field( WP_REST_Request $req, $key, $max = 200 ) {
		$v = $req->get_param( $key );
		return is_scalar( $v ) ? mb_substr( sanitize_text_field( (string) $v ), 0, $max ) : '';
	}

	/**
	 * Receive a crash report or in-app feedback.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function receive( WP_REST_Request $req ) {
		$app_id = (string) $req->get_param( '_fb_app_id' );
		$apps   = self::all();
		$app    = isset( $apps[ $app_id ] ) ? $apps[ $app_id ] : null;
		if ( ! $app ) {
			return new WP_Error( 'feedback_bubble_app_key', __( 'Invalid or missing app key.', 'altima-feedback-bubble' ), array( 'status' => 401 ) );
		}
		if ( ! self::rate_ok( $app_id ) ) {
			return new WP_Error( 'feedback_bubble_rate', __( 'Too many reports in a short time. Please try again in a few minutes.', 'altima-feedback-bubble' ), array( 'status' => 429 ) );
		}
		$apps[ $app_id ]['last_seen'] = time();
		update_option( self::OPTION, $apps, false );

		$device = array(
			'appVersion' => self::field( $req, 'app_version', 40 ),
			'build'      => self::field( $req, 'build', 40 ),
			'os'         => self::field( $req, 'os', 40 ),
			'osVersion'  => self::field( $req, 'os_version', 40 ),
			'device'     => self::field( $req, 'device', 80 ),
			'locale'     => self::field( $req, 'locale', 20 ),
		);
		$env    = array(
			'app'      => array(
				'id'       => $app_id,
				'name'     => $app['name'],
				'platform' => $app['platform'],
			),
			'device'   => $device,
			'ip_hash'  => Feedback_Bubble_Spam::ip_hash(),
		);
		$email  = sanitize_email( (string) $req->get_param( 'user_email' ) );
		$email  = is_email( $email ) ? $email : '';
		$name   = self::field( $req, 'user_name', 120 );
		$screen = self::field( $req, 'screen', 200 ); // Screen / activity where it happened.

		if ( 'feedback' === $req->get_param( 'kind' ) ) {
			return self::receive_feedback( $req, $app, $env, $email, $name, $screen );
		}
		return self::receive_crash( $req, $app, $env, $email, $name, $screen );
	}

	/**
	 * Fingerprint of a crash: app + exception type + the first frames of the stack trace
	 * (line numbers removed, so the same bug groups across builds).
	 *
	 * @param string $app_id App ID.
	 * @param string $type   Exception type.
	 * @param string $trace  Stack trace.
	 * @param string $message Message (used when there is no trace).
	 * @return string
	 */
	public static function fingerprint( $app_id, $type, $trace, $message ) {
		$frames = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $trace ) as $line ) {
			$line = trim( $line );
			if ( preg_match( '/^(at\s|\d+\s+\S|#\d+)/', $line ) ) {
				$frames[] = preg_replace( '/:\d+(:\d+)?/', '', $line ); // Drop line/column numbers.
			}
			if ( count( $frames ) >= 5 ) {
				break;
			}
		}
		$basis = $frames ? implode( '|', $frames ) : preg_replace( '/\d+/', '#', (string) $message );
		return sha1( $app_id . '|' . $type . '|' . $basis );
	}

	/**
	 * Store a crash, grouped with earlier occurrences.
	 *
	 * @param WP_REST_Request $req    Request.
	 * @param array           $app    App.
	 * @param array           $env    Environment.
	 * @param string          $email  Reporter email.
	 * @param string          $name   Reporter name.
	 * @param string          $screen Screen.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function receive_crash( WP_REST_Request $req, $app, $env, $email, $name, $screen ) {
		$type    = self::field( $req, 'exception_type', 150 );
		$message = mb_substr( sanitize_textarea_field( (string) $req->get_param( 'message' ) ), 0, 2000 );
		$trace   = mb_substr( sanitize_textarea_field( (string) $req->get_param( 'stacktrace' ) ), 0, 20000 );
		if ( '' === $type && '' === $message && '' === $trace ) {
			return new WP_Error( 'feedback_bubble_empty', __( 'A crash report needs an exception type, a message or a stack trace.', 'altima-feedback-bubble' ), array( 'status' => 400 ) );
		}
		$crumbs = array();
		$raw    = $req->get_param( 'breadcrumbs' );
		if ( is_array( $raw ) ) {
			foreach ( array_slice( $raw, -50 ) as $c ) {
				if ( is_scalar( $c ) ) {
					$crumbs[] = mb_substr( sanitize_text_field( (string) $c ), 0, 300 );
				}
			}
		}
		$version = $env['device']['appVersion'];
		$fp      = self::fingerprint( $env['app']['id'], $type, $trace, $message );
		$now     = gmdate( 'c' );

		$existing = Feedback_Bubble_DB::find_by_fingerprint( $fp );
		if ( $existing ) {
			$e                   = is_array( $existing->env ) ? $existing->env : array();
			$crash               = isset( $e['crash'] ) && is_array( $e['crash'] ) ? $e['crash'] : array();
			$crash['lastSeen']   = $now;
			$crash['versions']   = array_values( array_unique( array_merge( isset( $crash['versions'] ) ? (array) $crash['versions'] : array(), '' !== $version ? array( $version ) : array() ) ) );
			$crash['breadcrumbs'] = $crumbs ? $crumbs : ( isset( $crash['breadcrumbs'] ) ? $crash['breadcrumbs'] : array() );
			$e['crash']          = $crash;
			$e['device']         = $env['device']; // Latest device.
			$update              = array(
				'occurrences' => (int) $existing->occurrences + 1,
				'env'         => $e,
			);
			$regressed           = in_array( $existing->status, array( 'resolved', 'closed' ), true );
			if ( $regressed ) {
				$update['status'] = 'new';
			}
			Feedback_Bubble_DB::update_report( $existing->id, $update );
			if ( $regressed ) {
				do_action( 'feedback_bubble_status_changed', (int) $existing->id, $existing->status, 'new' );
				Feedback_Bubble_DB::add_message(
					$existing->id,
					'system',
					/* translators: %s: app version. */
					sprintf( __( 'Regression: this crash happened again after it was marked resolved (app version %s).', 'altima-feedback-bubble' ), '' !== $version ? $version : '?' ),
					array( 'is_internal' => 1 )
				);
				do_action( 'feedback_bubble_crash_regressed', (int) $existing->id );
			}
			return new WP_REST_Response(
				array(
					'ok'          => true,
					'id'          => (int) $existing->id,
					'grouped'     => true,
					'occurrences' => (int) $existing->occurrences + 1,
					'regression'  => $regressed,
				),
				200
			);
		}

		$env['crash'] = array(
			'type'        => $type,
			'message'     => $message,
			'stacktrace'  => $trace,
			'breadcrumbs' => $crumbs,
			'screen'      => $screen,
			'firstSeen'   => $now,
			'lastSeen'    => $now,
			'versions'    => '' !== $version ? array( $version ) : array(),
		);
		$short        = '' !== $type ? preg_replace( '/^.*[.\\\\]/', '', $type ) : __( 'Crash', 'altima-feedback-bubble' );
		$title        = mb_substr( $app['name'] . ': ' . $short . ( '' !== $message ? ' — ' . $message : '' ), 0, 200 );

		$id = Feedback_Bubble_DB::insert_report(
			array(
				'type'           => 'crash',
				'title'          => $title,
				'description'    => $message,
				'priority'       => 'high',
				'source'         => 'app',
				'fingerprint'    => $fp,
				'occurrences'    => 1,
				'page_title'     => $screen,
				'reporter_name'  => $name,
				'reporter_email' => $email,
				'env'            => $env,
			)
		);
		if ( ! $id ) {
			return new WP_Error( 'feedback_bubble_db', __( 'Could not save your report. Please try again.', 'altima-feedback-bubble' ), array( 'status' => 500 ) );
		}
		do_action( 'feedback_bubble_report_created', $id );
		return new WP_REST_Response(
			array(
				'ok'          => true,
				'id'          => $id,
				'grouped'     => false,
				'occurrences' => 1,
			),
			201
		);
	}

	/**
	 * Add a report from another plugin on this site (for example app feedback that arrives through
	 * Altima Releases). Used through feedback_bubble_add_report().
	 *
	 * @param array $d {
	 *     @type string $app         App or product name (shown as the source).
	 *     @type string $type        Report type slug (unknown types fall back to the first type).
	 *     @type string $title       Title (optional; made from the description).
	 *     @type string $description What the person wrote.
	 *     @type string $priority    low|normal|high|critical.
	 *     @type string $screen      Screen or page in the app.
	 *     @type string $version     App version.  @type string $build Build.
	 *     @type string $device      Device model. @type string $os    Operating system.
	 *     @type string $name        Reporter name. @type string $email Reporter email.
	 *     @type string $screenshot  Absolute path of an image file to copy in (optional).
	 *     @type string $origin      Unique id of the item in the other system, e.g. "altima-releases:42".
	 *     @type string $origin_url  Admin link to the item in the other system.
	 * }
	 * @return int|WP_Error Report ID (the existing one if this origin was added before).
	 */
	public static function add_external( array $d ) {
		$d = wp_parse_args(
			$d,
			array(
				'app'         => '',
				'type'        => '',
				'title'       => '',
				'description' => '',
				'priority'    => 'normal',
				'screen'      => '',
				'version'     => '',
				'build'       => '',
				'device'      => '',
				'os'          => '',
				'name'        => '',
				'email'       => '',
				'screenshot'  => '',
				'origin'      => '',
				'origin_url'  => '',
			)
		);
		$app         = mb_substr( sanitize_text_field( (string) $d['app'] ), 0, 80 );
		$description = mb_substr( sanitize_textarea_field( (string) $d['description'] ), 0, 10000 );
		$title       = mb_substr( sanitize_text_field( (string) $d['title'] ), 0, 200 );
		if ( '' === $title && '' === $description ) {
			return new WP_Error( 'feedback_bubble_empty', __( 'Please describe what you want to report.', 'altima-feedback-bubble' ) );
		}
		if ( '' === $title ) {
			$title = wp_trim_words( $description, 10, '…' );
		}

		// The same item is only added once.
		$fingerprint = '' !== (string) $d['origin'] ? sha1( 'external|' . $d['origin'] ) : '';
		if ( $fingerprint ) {
			$existing = Feedback_Bubble_DB::find_by_fingerprint( $fingerprint );
			if ( $existing ) {
				return (int) $existing->id;
			}
		}

		$types = Feedback_Bubble_Settings::types();
		$type  = sanitize_key( (string) $d['type'] );
		if ( ! isset( $types[ $type ] ) ) {
			$type = (string) key( $types );
		}
		$priority = sanitize_key( (string) $d['priority'] );
		$email    = sanitize_email( (string) $d['email'] );

		$shot = '';
		$src  = (string) $d['screenshot'];
		if ( '' !== $src && is_file( $src ) && is_readable( $src ) ) {
			// Copy (never move) the file: the other plugin keeps its own copy.
			$tmp = wp_tempnam( basename( $src ) );
			if ( $tmp && copy( $src, $tmp ) ) {
				$stored = Feedback_Bubble_Media::store_upload(
					array(
						'name'     => basename( $src ),
						'tmp_name' => $tmp,
						'size'     => (int) filesize( $tmp ),
						'error'    => 0,
					),
					'screenshot'
				);
				if ( is_wp_error( $stored ) ) {
					wp_delete_file( $tmp );
				} else {
					$shot = $stored;
				}
			}
		}

		$env = array(
			'app'    => array( 'name' => $app ),
			'device' => array_filter(
				array(
					'appVersion' => mb_substr( sanitize_text_field( (string) $d['version'] ), 0, 40 ),
					'build'      => mb_substr( sanitize_text_field( (string) $d['build'] ), 0, 60 ),
					'device'     => mb_substr( sanitize_text_field( (string) $d['device'] ), 0, 120 ),
					'os'         => mb_substr( sanitize_text_field( (string) $d['os'] ), 0, 60 ),
				)
			),
		);
		if ( '' !== (string) $d['origin'] ) {
			$env['origin'] = array(
				'id'  => mb_substr( sanitize_text_field( (string) $d['origin'] ), 0, 120 ),
				'url' => esc_url_raw( (string) $d['origin_url'] ),
			);
		}

		$id = Feedback_Bubble_DB::insert_report(
			array(
				'type'           => $type,
				'title'          => mb_substr( ( '' !== $app ? $app . ': ' : '' ) . $title, 0, 200 ),
				'description'    => $description,
				'priority'       => isset( Feedback_Bubble_Settings::priorities()[ $priority ] ) ? $priority : 'normal',
				'source'         => 'app',
				'page_title'     => mb_substr( sanitize_text_field( (string) $d['screen'] ), 0, 255 ),
				'reporter_name'  => mb_substr( sanitize_text_field( (string) $d['name'] ), 0, 120 ),
				'reporter_email' => is_email( $email ) ? $email : '',
				'env'            => $env,
				'screenshot'     => $shot,
				'fingerprint'    => $fingerprint,
			)
		);
		if ( ! $id ) {
			Feedback_Bubble_Media::delete_file( $shot );
			return new WP_Error( 'feedback_bubble_db', __( 'Could not save your report. Please try again.', 'altima-feedback-bubble' ) );
		}
		do_action( 'feedback_bubble_report_created', $id );
		return (int) $id;
	}

	/**
	 * Store in-app feedback (same fields as the bubble).
	 *
	 * @param WP_REST_Request $req    Request.
	 * @param array           $app    App.
	 * @param array           $env    Environment.
	 * @param string          $email  Reporter email.
	 * @param string          $name   Reporter name.
	 * @param string          $screen Screen.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function receive_feedback( WP_REST_Request $req, $app, $env, $email, $name, $screen ) {
		$types = Feedback_Bubble_Settings::types();
		$type  = sanitize_key( (string) $req->get_param( 'type' ) );
		if ( ! isset( $types[ $type ] ) ) {
			$type = (string) key( $types );
		}
		$title       = self::field( $req, 'title', 200 );
		$description = mb_substr( sanitize_textarea_field( (string) $req->get_param( 'description' ) ), 0, 10000 );
		if ( '' === $title && '' === $description ) {
			return new WP_Error( 'feedback_bubble_empty', __( 'Please describe what you want to report.', 'altima-feedback-bubble' ), array( 'status' => 400 ) );
		}
		if ( '' === $title ) {
			$title = wp_trim_words( $description, 10, '…' );
		}
		$shot  = '';
		$files = $req->get_file_params();
		if ( ! empty( $files['screenshot'] ) ) {
			$shot = Feedback_Bubble_Media::store_upload( $files['screenshot'], 'screenshot' );
			if ( is_wp_error( $shot ) ) {
				$shot->add_data( array( 'status' => 400 ) );
				return $shot;
			}
		}
		$priority = sanitize_key( (string) $req->get_param( 'priority' ) );
		$id       = Feedback_Bubble_DB::insert_report(
			array(
				'type'           => $type,
				'title'          => mb_substr( $app['name'] . ': ' . $title, 0, 200 ),
				'description'    => $description,
				'priority'       => isset( Feedback_Bubble_Settings::priorities()[ $priority ] ) ? $priority : 'normal',
				'source'         => 'app',
				'page_title'     => $screen,
				'reporter_name'  => $name,
				'reporter_email' => $email,
				'env'            => $env,
				'screenshot'     => $shot,
			)
		);
		if ( ! $id ) {
			Feedback_Bubble_Media::delete_file( $shot );
			return new WP_Error( 'feedback_bubble_db', __( 'Could not save your report. Please try again.', 'altima-feedback-bubble' ), array( 'status' => 500 ) );
		}
		do_action( 'feedback_bubble_report_created', $id );
		return new WP_REST_Response(
			array(
				'ok' => true,
				'id' => $id,
			),
			201
		);
	}
}
