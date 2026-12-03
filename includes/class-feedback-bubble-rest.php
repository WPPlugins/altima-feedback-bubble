<?php
/**
 * REST API: the widget endpoints and the AI agent endpoints.
 *
 * @package AltimaFeedbackBubble
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes.
 */
class Feedback_Bubble_REST {

	const NS = 'altima-feedback-bubble/v1';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Register routes.
	 */
	public static function routes() {
		// 1.1.1 (security): a signed server time for the spam time trap, fetched when the form opens.
		register_rest_route(
			self::NS,
			'/form-stamp',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => static function () {
					nocache_headers();
					return new WP_REST_Response( array( 'stamp' => Feedback_Bubble_Spam::stamp() ) );
				},
				'permission_callback' => array( __CLASS__, 'can_report' ),
			)
		);
		register_rest_route(
			self::NS,
			'/reports',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'create_report' ),
				'permission_callback' => array( __CLASS__, 'can_report' ),
			)
		);
		register_rest_route(
			self::NS,
			'/my-reports',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'my_reports' ),
				'permission_callback' => array( __CLASS__, 'can_report_logged_in' ),
			)
		);
		register_rest_route(
			self::NS,
			'/my-reports/(?P<id>\d+)/reply',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'my_reply' ),
				'permission_callback' => array( __CLASS__, 'can_report_logged_in' ),
			)
		);

		// Agent API.
		register_rest_route(
			self::NS,
			'/agent/tasks',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'agent_list' ),
				'permission_callback' => array( __CLASS__, 'agent_auth' ),
			)
		);
		register_rest_route(
			self::NS,
			'/agent/tasks/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'agent_get' ),
				'permission_callback' => array( __CLASS__, 'agent_auth' ),
			)
		);
		register_rest_route(
			self::NS,
			'/agent/tasks/(?P<id>\d+)/claim',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'agent_claim' ),
				'permission_callback' => array( __CLASS__, 'agent_auth' ),
			)
		);
		register_rest_route(
			self::NS,
			'/agent/tasks/(?P<id>\d+)/notes',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'agent_note' ),
				'permission_callback' => array( __CLASS__, 'agent_auth' ),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Widget
	 * ---------------------------------------------------------------- */

	/**
	 * Can the current visitor submit?
	 *
	 * @return bool|WP_Error
	 */
	public static function can_report() {
		if ( ! Feedback_Bubble_Frontend::visitor_can_report() ) {
			return new WP_Error( 'feedback_bubble_forbidden', __( 'Feedback is not available to you.', 'altima-feedback-bubble' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return true;
	}

	/**
	 * Logged-in reporter.
	 *
	 * @return bool|WP_Error
	 */
	public static function can_report_logged_in() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'feedback_bubble_login', __( 'Please log in.', 'altima-feedback-bubble' ), array( 'status' => 401 ) );
		}
		return self::can_report();
	}

	/**
	 * Hashed client IP for rate limiting.
	 *
	 * @return string
	 */
	private static function client_hash() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return substr( hash_hmac( 'sha256', $ip . '|' . get_current_user_id(), wp_salt( 'nonce' ) ), 0, 20 );
	}

	/**
	 * Rate limit: true when allowed.
	 *
	 * @return bool
	 */
	private static function rate_ok() {
		$key   = 'feedback_bubble_rl_' . self::client_hash();
		$count = (int) get_transient( $key );
		$limit = (int) apply_filters( 'feedback_bubble_rate_limit', is_user_logged_in() ? 40 : 8 );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, 15 * MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Create a report from the widget.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_report( WP_REST_Request $req ) {
		if ( ! self::rate_ok() ) {
			return new WP_Error( 'feedback_bubble_rate', __( 'Too many reports in a short time. Please try again in a few minutes.', 'altima-feedback-bubble' ), array( 'status' => 429 ) );
		}

		$types = Feedback_Bubble_Settings::types();
		$type  = sanitize_key( (string) $req->get_param( 'type' ) );
		if ( ! isset( $types[ $type ] ) ) {
			$type = (string) key( $types );
		}
		$priority = sanitize_key( (string) $req->get_param( 'priority' ) );
		if ( ! isset( Feedback_Bubble_Settings::priorities()[ $priority ] ) ) {
			$priority = 'normal';
		}

		$title       = sanitize_text_field( (string) $req->get_param( 'title' ) );
		$description = sanitize_textarea_field( (string) $req->get_param( 'description' ) );
		if ( '' === $title && '' === $description ) {
			return new WP_Error( 'feedback_bubble_empty', __( 'Please describe what you want to report.', 'altima-feedback-bubble' ), array( 'status' => 400 ) );
		}
		if ( '' === $title ) {
			$title = wp_trim_words( $description, 10, '…' );
		}
		$title = mb_substr( $title, 0, 200 );

		$user = wp_get_current_user();
		if ( $user->exists() ) {
			$name  = $user->display_name;
			$email = $user->user_email;
		} else {
			$name  = mb_substr( sanitize_text_field( (string) $req->get_param( 'name' ) ), 0, 120 );
			$email = sanitize_email( (string) $req->get_param( 'email' ) );
			$mode  = Feedback_Bubble_Settings::get( 'guest_email' );
			if ( 'required' === $mode && ! is_email( $email ) ) {
				return new WP_Error( 'feedback_bubble_email', __( 'Please enter a valid email address so we can follow up.', 'altima-feedback-bubble' ), array( 'status' => 400 ) );
			}
			if ( 'hidden' === $mode || ! is_email( $email ) ) {
				$email = '';
			}
		}

		$page_url = esc_url_raw( (string) $req->get_param( 'page_url' ) );
		// 1.1.1 (security): the bubble only runs on this site, so the page must be on this site; otherwise a
		// visitor could plant a link to any domain in the team's inbox and in the emails to the reporter.
		$page_host = strtolower( (string) wp_parse_url( $page_url, PHP_URL_HOST ) );
		if ( '' !== $page_url && ! in_array( $page_host, array( strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ), strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ) ), true ) ) {
			$page_url = '';
		}
		$env      = self::clean_env( (string) $req->get_param( 'env' ) );

		$verdict = Feedback_Bubble_Spam::check(
			$req,
			array(
				'title'          => $title,
				'description'    => $description,
				'reporter_name'  => $name,
				'reporter_email' => $email,
				'page_url'       => $page_url,
			)
		);
		$thanks  = new WP_REST_Response(
			array(
				'ok'      => true,
				'message' => __( 'Thank you! Your feedback was sent.', 'altima-feedback-bubble' ),
			),
			201
		);
		if ( 'drop' === $verdict['action'] ) {
			return $thanks; // A bot learns nothing.
		}
		if ( 'error' === $verdict['action'] ) {
			return $verdict['error'];
		}
		$is_spam        = 'spam' === $verdict['action'];
		$env['ip_hash'] = Feedback_Bubble_Spam::ip_hash();
		if ( $is_spam ) {
			$env['spam_reason'] = $verdict['reason'];
		}

		// Attachments: never for spam; for visitors only when allowed.
		$files = $is_spam || ( ! $user->exists() && ! Feedback_Bubble_Settings::get( 'guest_uploads' ) ) ? array() : $req->get_file_params();
		$shot  = '';
		$video = '';
		if ( ! empty( $files['screenshot'] ) && ( Feedback_Bubble_Settings::get( 'allow_screenshot' ) || Feedback_Bubble_Settings::get( 'allow_upload' ) ) ) {
			$shot = Feedback_Bubble_Media::store_upload( $files['screenshot'], 'screenshot' );
			if ( is_wp_error( $shot ) ) {
				$shot->add_data( array( 'status' => 400 ) );
				return $shot;
			}
		}
		if ( ! empty( $files['video'] ) && Feedback_Bubble_Settings::get( 'allow_video' ) ) {
			$video = Feedback_Bubble_Media::store_upload( $files['video'], 'video' );
			if ( is_wp_error( $video ) ) {
				Feedback_Bubble_Media::delete_file( $shot );
				$video->add_data( array( 'status' => 400 ) );
				return $video;
			}
		}

		$data = apply_filters(
			'feedback_bubble_new_report_data',
			array(
				'type'           => $type,
				'title'          => $title,
				'description'    => $description,
				'priority'       => Feedback_Bubble_Settings::get( 'show_priority' ) ? $priority : 'normal',
				'page_url'       => $page_url,
				'page_title'     => mb_substr( sanitize_text_field( (string) $req->get_param( 'page_title' ) ), 0, 255 ),
				'user_id'        => (int) $user->ID,
				'reporter_name'  => $name,
				'reporter_email' => $email,
				'env'            => $env,
				'screenshot'     => $shot,
				'video'          => $video,
			),
			$req
		);
		if ( $is_spam ) {
			$data['status'] = 'spam';
		}

		$id = Feedback_Bubble_DB::insert_report( $data );
		if ( ! $id ) {
			Feedback_Bubble_Media::delete_file( $shot );
			Feedback_Bubble_Media::delete_file( $video );
			return new WP_Error( 'feedback_bubble_db', __( 'Could not save your report. Please try again.', 'altima-feedback-bubble' ), array( 'status' => 500 ) );
		}
		if ( $is_spam ) {
			do_action( 'feedback_bubble_report_spam', $id, $verdict['reason'] ); // No emails, never queued for AI.
			return $thanks;
		}
		do_action( 'feedback_bubble_report_created', $id );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'id'      => $id,
				'message' => __( 'Thank you! Your feedback was sent.', 'altima-feedback-bubble' ),
			),
			201
		);
	}

	/**
	 * Keep only known, size-limited environment fields.
	 *
	 * @param string $json Raw JSON from the browser.
	 * @return array
	 */
	private static function clean_env( $json ) {
		$raw = json_decode( wp_unslash( $json ), true );
		if ( ! is_array( $raw ) ) {
			$raw = json_decode( $json, true );
		}
		$raw = is_array( $raw ) ? $raw : array();
		$out = array();

		$scalars = array( 'userAgent' => 400, 'viewport' => 30, 'screen' => 30, 'dpr' => 10, 'language' => 40, 'timezone' => 60, 'referrer' => 500, 'scroll' => 40, 'platform' => 60 );
		foreach ( $scalars as $k => $max ) {
			if ( isset( $raw[ $k ] ) && is_scalar( $raw[ $k ] ) ) {
				$out[ $k ] = mb_substr( sanitize_text_field( (string) $raw[ $k ] ), 0, $max );
			}
		}
		if ( ! empty( $raw['console'] ) && is_array( $raw['console'] ) && Feedback_Bubble_Settings::get( 'capture_console' ) ) {
			$out['console'] = array();
			foreach ( array_slice( $raw['console'], -25 ) as $line ) {
				if ( is_scalar( $line ) ) {
					$out['console'][] = mb_substr( sanitize_textarea_field( (string) $line ), 0, 1000 );
				}
			}
		}
		if ( ! empty( $raw['element'] ) && is_array( $raw['element'] ) ) {
			$out['element'] = array(
				'selector' => isset( $raw['element']['selector'] ) ? mb_substr( sanitize_text_field( (string) $raw['element']['selector'] ), 0, 500 ) : '',
				'text'     => isset( $raw['element']['text'] ) ? mb_substr( sanitize_text_field( (string) $raw['element']['text'] ), 0, 200 ) : '',
			);
		}
		return $out;
	}

	/**
	 * The current user's reports, with public replies.
	 *
	 * @return WP_REST_Response
	 */
	public static function my_reports() {
		$res = Feedback_Bubble_DB::query_reports(
			array(
				'user_id'  => get_current_user_id(),
				'per_page' => 30,
				'orderby'  => 'updated_at',
			)
		);
		$out = array();
		foreach ( $res['items'] as $r ) {
			$msgs = array();
			foreach ( Feedback_Bubble_DB::get_messages( $r->id, false ) as $m ) {
				if ( 'system' === $m->author_type ) {
					continue;
				}
				$msgs[] = array(
					'from' => 'reporter' === $m->author_type ? 'you' : 'team',
					'name' => 'reporter' === $m->author_type ? '' : $m->author_name,
					'body' => $m->body,
					'at'   => mysql2date( 'c', $m->created_at, false ),
				);
			}
			$out[] = array(
				'id'          => (int) $r->id,
				'title'       => $r->title,
				'type'        => Feedback_Bubble_Settings::type_label( $r->type ),
				'status'      => $r->status,
				'statusLabel' => self::public_status_label( $r->status ),
				'pageUrl'     => $r->page_url,
				'createdAt'   => mysql2date( 'c', $r->created_at, false ),
				'messages'    => $msgs,
			);
		}
		return new WP_REST_Response( $out );
	}

	/**
	 * Status as the reporter sees it (AI internals stay internal).
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function public_status_label( $status ) {
		if ( in_array( $status, array( 'ai_queued', 'ai_working', 'needs_review', 'ready_to_ship' ), true ) ) {
			$status = 'in_progress';
		}
		return Feedback_Bubble_Settings::status_label( $status );
	}

	/**
	 * Reporter replies to their own report.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function my_reply( WP_REST_Request $req ) {
		$r = Feedback_Bubble_DB::get_report( (int) $req['id'] );
		if ( ! $r || (int) $r->user_id !== get_current_user_id() ) {
			return new WP_Error( 'feedback_bubble_not_found', __( 'Report not found.', 'altima-feedback-bubble' ), array( 'status' => 404 ) );
		}
		$body = sanitize_textarea_field( (string) $req->get_param( 'message' ) );
		if ( '' === trim( $body ) ) {
			return new WP_Error( 'feedback_bubble_empty', __( 'Please write a message.', 'altima-feedback-bubble' ), array( 'status' => 400 ) );
		}
		if ( ! self::rate_ok() ) {
			return new WP_Error( 'feedback_bubble_rate', __( 'Too many messages. Please wait a few minutes.', 'altima-feedback-bubble' ), array( 'status' => 429 ) );
		}
		$user = wp_get_current_user();
		Feedback_Bubble_DB::add_message(
			$r->id,
			'reporter',
			$body,
			array(
				'user_id'     => $user->ID,
				'author_name' => $user->display_name,
			)
		);
		if ( in_array( $r->status, Feedback_Bubble_Settings::closed_statuses(), true ) ) {
			Feedback_Bubble_DB::update_report( $r->id, array( 'status' => 'acknowledged' ) );
			do_action( 'feedback_bubble_status_changed', (int) $r->id, $r->status, 'acknowledged' );
		}
		return new WP_REST_Response( array( 'ok' => true ) );
	}

	/* ------------------------------------------------------------------
	 * Agent API
	 * ---------------------------------------------------------------- */

	/**
	 * Authenticate the AI agent with its key.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return bool|WP_Error
	 */
	public static function agent_auth( WP_REST_Request $req ) {
		$key  = '';
		$auth = (string) $req->get_header( 'authorization' );
		if ( preg_match( '/^Bearer\s+(\S+)$/i', $auth, $m ) ) {
			$key = $m[1];
		}
		if ( '' === $key ) {
			$key = (string) $req->get_header( 'x_feedback_bubble_key' );
		}
		if ( '' !== $key && Feedback_Bubble_AI::check_key( $key ) ) {
			return true;
		}
		if ( current_user_can( FEEDBACK_BUBBLE_CAP ) ) {
			return true; // Logged-in managers may use the same API from the browser.
		}
		return new WP_Error( 'feedback_bubble_agent_auth', __( 'Invalid or missing agent key.', 'altima-feedback-bubble' ), array( 'status' => 401 ) );
	}

	/** 1.1.1 (security): statuses of the AI part of the workflow; the agent key works only inside them. */
	const AGENT_STATUSES = array( 'ai_queued', 'ai_working', 'needs_review', 'ready_to_ship' );

	/**
	 * The report, if the agent key may see it: only reports a person (or the auto-queue rule) handed to the AI.
	 * Reports never sent to the AI (new, spam, closed ones) do not exist for the agent.
	 *
	 * @param int $id Report ID.
	 * @return object|WP_Error
	 */
	private static function agent_report( $id ) {
		$r = Feedback_Bubble_DB::get_report( (int) $id );
		if ( ! $r || ( empty( $r->ai_sent_at ) && ! in_array( $r->status, self::AGENT_STATUSES, true ) ) ) {
			return new WP_Error( 'feedback_bubble_not_found', __( 'Task not found.', 'altima-feedback-bubble' ), array( 'status' => 404 ) );
		}
		return $r;
	}

	/**
	 * List tasks (AI workflow statuses only).
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response
	 */
	public static function agent_list( WP_REST_Request $req ) {
		$status = sanitize_text_field( (string) $req->get_param( 'status' ) );
		$valid  = self::AGENT_STATUSES;
		$list   = '' === $status ? array( 'ai_queued', 'ai_working' ) : array_values( array_intersect( array_map( 'trim', explode( ',', $status ) ), $valid ) );
		if ( empty( $list ) ) {
			$list = array( 'ai_queued' );
		}
		$res = Feedback_Bubble_DB::query_reports(
			array(
				'status'   => $list,
				'per_page' => min( 100, max( 1, (int) $req->get_param( 'per_page' ) ? (int) $req->get_param( 'per_page' ) : 20 ) ),
				'orderby'  => 'priority',
				'order'    => 'DESC',
			)
		);
		$out = array();
		foreach ( $res['items'] as $r ) {
			$out[] = Feedback_Bubble_AI::to_array( $r, false, false );
		}
		return new WP_REST_Response(
			array(
				'total' => $res['total'],
				'tasks' => $out,
			)
		);
	}

	/**
	 * One task, with its brief.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function agent_get( WP_REST_Request $req ) {
		$r = self::agent_report( $req['id'] );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$data          = Feedback_Bubble_AI::to_array( $r, true, true );
		$data['brief'] = Feedback_Bubble_AI::brief( $r );
		$data['site']  = Feedback_Bubble_AI::site_context();
		return new WP_REST_Response( $data );
	}

	/**
	 * Claim a task (status → ai_working).
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function agent_claim( WP_REST_Request $req ) {
		$r = self::agent_report( $req['id'] );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( ! in_array( $r->status, array( 'ai_queued', 'ai_working', 'needs_review' ), true ) ) {
			/* translators: %s: current status. */
			return new WP_Error( 'feedback_bubble_closed', sprintf( __( 'This task is %s; a person has to send it to the AI again first.', 'altima-feedback-bubble' ), Feedback_Bubble_Settings::status_label( $r->status ) ), array( 'status' => 409 ) );
		}
		$agent = mb_substr( sanitize_text_field( (string) $req->get_param( 'agent' ) ), 0, 80 );
		Feedback_Bubble_DB::update_report( $r->id, array( 'status' => 'ai_working' ) );
		if ( 'ai_working' !== $r->status ) {
			do_action( 'feedback_bubble_status_changed', (int) $r->id, $r->status, 'ai_working' );
		}
		Feedback_Bubble_DB::add_message(
			$r->id,
			'system',
			/* translators: %s: agent name. */
			sprintf( __( 'Claimed by AI agent %s.', 'altima-feedback-bubble' ), $agent ? $agent : __( '(unnamed)', 'altima-feedback-bubble' ) ),
			array( 'is_internal' => 1 )
		);
		return new WP_REST_Response(
			array(
				'ok'     => true,
				'status' => 'ai_working',
			)
		);
	}

	/**
	 * Agent posts progress / a result.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function agent_note( WP_REST_Request $req ) {
		$r = self::agent_report( $req['id'] );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$message = sanitize_textarea_field( (string) $req->get_param( 'message' ) );
		$status  = sanitize_key( (string) $req->get_param( 'status' ) );
		$agent   = mb_substr( sanitize_text_field( (string) $req->get_param( 'agent' ) ), 0, 80 );

		// The agent can move a task through the AI part of the workflow only. A human resolves it.
		$allowed = apply_filters( 'feedback_bubble_agent_statuses', array( 'ai_queued', 'ai_working', 'needs_review', 'ready_to_ship' ) );
		if ( '' !== $status && ! in_array( $status, $allowed, true ) ) {
			return new WP_Error(
				'feedback_bubble_status',
				/* translators: %s: allowed statuses. */
				sprintf( __( 'The agent may only set these statuses: %s', 'altima-feedback-bubble' ), implode( ', ', $allowed ) ),
				array( 'status' => 400 )
			);
		}
		// 1.1.1 (security): a task a person already resolved, closed or rejected cannot be reopened by the agent.
		if ( '' !== $status && $status !== $r->status && ! in_array( $r->status, self::AGENT_STATUSES, true ) ) {
			/* translators: %s: current status. */
			return new WP_Error( 'feedback_bubble_closed', sprintf( __( 'This task is %s; the agent cannot change its status.', 'altima-feedback-bubble' ), Feedback_Bubble_Settings::status_label( $r->status ) ), array( 'status' => 409 ) );
		}
		if ( '' === trim( $message ) && '' === $status ) {
			return new WP_Error( 'feedback_bubble_empty', __( 'Send a message, a status, or both.', 'altima-feedback-bubble' ), array( 'status' => 400 ) );
		}

		if ( '' !== trim( $message ) ) {
			Feedback_Bubble_DB::add_message(
				$r->id,
				'ai',
				$message,
				array(
					'author_name' => $agent ? $agent : __( 'AI agent', 'altima-feedback-bubble' ),
					'is_internal' => 1,
				)
			);
		}
		if ( '' !== $status && $status !== $r->status ) {
			Feedback_Bubble_DB::update_report( $r->id, array( 'status' => $status ) );
			do_action( 'feedback_bubble_status_changed', (int) $r->id, $r->status, $status );
		}

		/**
		 * The AI agent posted a message and/or changed the status (one call = one event).
		 *
		 * @param int    $report_id  Report ID.
		 * @param string $message    Message (may be empty).
		 * @param string $old_status Status before.
		 * @param string $new_status Status after.
		 * @param string $agent      Agent name.
		 */
		do_action( 'feedback_bubble_agent_update', (int) $r->id, $message, $r->status, '' !== $status ? $status : $r->status, $agent );
		return new WP_REST_Response(
			array(
				'ok'     => true,
				'status' => '' !== $status ? $status : $r->status,
			)
		);
	}
}
