<?php
/**
 * Admin: inbox, report view, board, settings and the AI agent screen.
 *
 * @package AltimaFeedbackBubble
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once FEEDBACK_BUBBLE_DIR . 'includes/class-feedback-bubble-list-table.php';
require_once FEEDBACK_BUBBLE_DIR . 'includes/class-feedback-bubble-apps-admin.php';

/**
 * Admin UI.
 */
class Feedback_Bubble_Admin {

	/**
	 * Inbox page hook.
	 *
	 * @var string
	 */
	private static $inbox_hook = '';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 90 );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'set-screen-option', array( __CLASS__, 'set_screen_option' ), 10, 3 );

		$posts = array( 'update', 'reply', 'send_ai', 'decide', 'delete', 'key', 'test_webhook', 'brief', 'spam' );
		add_action( 'admin_post_feedback_bubble_app', array( 'Feedback_Bubble_Apps_Admin', 'handle' ) );
		foreach ( $posts as $p ) {
			add_action( 'admin_post_feedback_bubble_' . $p, array( __CLASS__, 'handle_' . $p ) );
		}
		add_action( 'wp_ajax_feedback_bubble_set_status', array( __CLASS__, 'ajax_set_status' ) );
	}

	/* ------------------------------------------------------------------
	 * Menu & assets
	 * ---------------------------------------------------------------- */

	/**
	 * Admin menu.
	 */
	public static function menu() {
		$counts = Feedback_Bubble_DB::status_counts();
		$new    = (int) $counts['new'];
		$bubble = $new ? ' <span class="awaiting-mod count-' . $new . '"><span class="pending-count">' . number_format_i18n( $new ) . '</span></span>' : '';

		self::$inbox_hook = add_menu_page(
			__( 'Feedback', 'altima-feedback-bubble' ),
			__( 'Feedback', 'altima-feedback-bubble' ) . $bubble,
			FEEDBACK_BUBBLE_CAP,
			'altima-feedback-bubble',
			array( __CLASS__, 'page_inbox' ),
			'dashicons-format-chat'
		);
		add_submenu_page( 'altima-feedback-bubble', __( 'Feedback inbox', 'altima-feedback-bubble' ), __( 'Inbox', 'altima-feedback-bubble' ), FEEDBACK_BUBBLE_CAP, 'altima-feedback-bubble', array( __CLASS__, 'page_inbox' ) );
		add_submenu_page( 'altima-feedback-bubble', __( 'Feedback board', 'altima-feedback-bubble' ), __( 'Board', 'altima-feedback-bubble' ), FEEDBACK_BUBBLE_CAP, 'altima-feedback-bubble-board', array( __CLASS__, 'page_board' ) );
		add_submenu_page( 'altima-feedback-bubble', __( 'Apps', 'altima-feedback-bubble' ), __( 'Apps', 'altima-feedback-bubble' ), FEEDBACK_BUBBLE_CAP, 'altima-feedback-bubble-apps', array( 'Feedback_Bubble_Apps_Admin', 'page' ) );
		add_submenu_page( 'altima-feedback-bubble', __( 'AI agent', 'altima-feedback-bubble' ), __( 'AI agent', 'altima-feedback-bubble' ), FEEDBACK_BUBBLE_CAP, 'altima-feedback-bubble-ai', array( __CLASS__, 'page_ai' ) );
		add_submenu_page( 'altima-feedback-bubble', __( 'Feedback settings', 'altima-feedback-bubble' ), __( 'Settings', 'altima-feedback-bubble' ), FEEDBACK_BUBBLE_CAP, 'altima-feedback-bubble-settings', array( __CLASS__, 'page_settings' ) );

		add_action( 'load-' . self::$inbox_hook, array( __CLASS__, 'load_inbox' ) );
	}

	/**
	 * Assets on our screens.
	 *
	 * @param string $hook Hook.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'altima-feedback-bubble' ) ) {
			return;
		}
		$deps = array();
		if ( false !== strpos( (string) $hook, 'altima-feedback-bubble-settings' ) ) {
			wp_enqueue_style( 'wp-color-picker' );
			$deps[] = 'wp-color-picker';
		}
		wp_enqueue_style( 'altima-feedback-bubble-admin', FEEDBACK_BUBBLE_URL . 'assets/css/admin.css', array(), feedback_bubble_asset_ver( 'assets/css/admin.css' ) );
		wp_enqueue_script( 'altima-feedback-bubble-admin', FEEDBACK_BUBBLE_URL . 'assets/js/admin.js', $deps, feedback_bubble_asset_ver( 'assets/js/admin.js' ), true );
		wp_localize_script(
			'altima-feedback-bubble-admin',
			'FeedbackBubbleAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'feedback_bubble_board' ),
				'copied'  => __( 'Copied to clipboard', 'altima-feedback-bubble' ),
				'confirm' => __( 'Are you sure?', 'altima-feedback-bubble' ),
				'bulkDel' => __( 'Delete the selected reports and their attachments permanently?', 'altima-feedback-bubble' ),
				'failed'  => __( 'Could not update. Reload and try again.', 'altima-feedback-bubble' ),
			)
		);
	}

	/**
	 * Admin bar shortcut with the open count.
	 *
	 * @param WP_Admin_Bar $bar Bar.
	 */
	public static function admin_bar( $bar ) {
		if ( ! current_user_can( FEEDBACK_BUBBLE_CAP ) ) {
			return;
		}
		$counts = Feedback_Bubble_DB::status_counts();
		$new    = (int) $counts['new'];
		$review = (int) $counts['needs_review'];
		$label  = __( 'Feedback', 'altima-feedback-bubble' );
		if ( $new || $review ) {
			$label .= ' <span class="ab-label fbubble-ab-count">' . (int) ( $new + $review ) . '</span>';
		}
		$bar->add_node(
			array(
				'id'    => 'altima-feedback-bubble',
				'title' => '<span class="ab-icon dashicons dashicons-format-chat"></span>' . $label,
				'href'  => admin_url( 'admin.php?page=altima-feedback-bubble' ),
			)
		);
	}

	/**
	 * Notices after redirects.
	 */
	public static function notices() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( empty( $_GET['feedback_bubble_msg'] ) || empty( $_GET['page'] ) || 0 !== strpos( sanitize_key( $_GET['page'] ), 'altima-feedback-bubble' ) ) {
			return;
		}
		$msg  = sanitize_text_field( wp_unslash( $_GET['feedback_bubble_msg'] ) );
		$type = ! empty( $_GET['feedback_bubble_err'] ) ? 'error' : 'success';
		// phpcs:enable
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
	}

	/**
	 * Redirect with a notice.
	 *
	 * @param string $url   URL.
	 * @param string $msg   Message.
	 * @param bool   $error Error?
	 */
	private static function back( $url, $msg = '', $error = false ) {
		if ( $msg ) {
			$url = add_query_arg( array( 'feedback_bubble_msg' => rawurlencode( $msg ) ), $url );
			if ( $error ) {
				$url = add_query_arg( 'feedback_bubble_err', 1, $url );
			}
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Guard for handlers.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( FEEDBACK_BUBBLE_CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'altima-feedback-bubble' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Screen option save.
	 *
	 * @param mixed  $status Status.
	 * @param string $option Option.
	 * @param mixed  $value  Value.
	 * @return mixed
	 */
	public static function set_screen_option( $status, $option, $value ) {
		return 'feedback_bubble_per_page' === $option ? max( 5, min( 200, (int) $value ) ) : $status;
	}

	/* ------------------------------------------------------------------
	 * Small render helpers
	 * ---------------------------------------------------------------- */

	/**
	 * Type badge.
	 *
	 * @param string $type Type.
	 * @return string
	 */
	public static function type_badge( $type ) {
		return '<span class="fbubble-badge fbubble-type fbubble-type-' . esc_attr( $type ) . '">' . esc_html( Feedback_Bubble_Settings::type_label( $type ) ) . '</span>';
	}

	/**
	 * Priority badge.
	 *
	 * @param string $p Priority.
	 * @return string
	 */
	public static function priority_badge( $p ) {
		$all = Feedback_Bubble_Settings::priorities();
		return '<span class="fbubble-badge fbubble-pr-' . esc_attr( $p ) . '">' . esc_html( isset( $all[ $p ] ) ? $all[ $p ] : $p ) . '</span>';
	}

	/**
	 * Status badge.
	 *
	 * @param string $s Status.
	 * @return string
	 */
	public static function status_badge( $s ) {
		return '<span class="fbubble-badge fbubble-st fbubble-st-' . esc_attr( $s ) . '">' . esc_html( Feedback_Bubble_Settings::status_label( $s ) ) . '</span>';
	}

	/**
	 * "5 minutes ago".
	 *
	 * @param string $gmt GMT MySQL date.
	 * @return string
	 */
	public static function ago( $gmt ) {
		$ts = strtotime( $gmt . ' UTC' );
		if ( ! $ts ) {
			return '';
		}
		if ( time() - $ts < 7 * DAY_IN_SECONDS ) {
			/* translators: %s: human time difference. */
			return sprintf( __( '%s ago', 'altima-feedback-bubble' ), human_time_diff( $ts ) );
		}
		return wp_date( get_option( 'date_format' ), $ts );
	}

	/**
	 * Full local date.
	 *
	 * @param string $gmt GMT MySQL date.
	 * @return string
	 */
	public static function date( $gmt ) {
		$ts = strtotime( $gmt . ' UTC' );
		return $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '';
	}

	/* ------------------------------------------------------------------
	 * Inbox & report view
	 * ---------------------------------------------------------------- */

	/**
	 * Before output on the inbox: screen options + bulk actions.
	 */
	public static function load_inbox() {
		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Reports per page', 'altima-feedback-bubble' ),
				'default' => 20,
				'option'  => 'feedback_bubble_per_page',
			)
		);

		// Bulk actions only: the list table's own nonce field is present then.
		if ( ! isset( $_REQUEST['_wpnonce'], $_REQUEST['ids'] ) ) {
			return;
		}
		if ( ! current_user_can( FEEDBACK_BUBBLE_CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'altima-feedback-bubble' ), 403 );
		}
		check_admin_referer( 'bulk-reports' );
		$action = isset( $_REQUEST['action'] ) && '-1' !== $_REQUEST['action'] ? sanitize_key( $_REQUEST['action'] ) : '';
		if ( ! $action && isset( $_REQUEST['action2'] ) && '-1' !== $_REQUEST['action2'] ) {
			$action = sanitize_key( $_REQUEST['action2'] );
		}
		$ids = array_map( 'absint', (array) $_REQUEST['ids'] );
		if ( ! $action || ! $ids ) {
			return;
		}

		$done = 0;
		foreach ( $ids as $id ) {
			if ( 'delete' === $action ) {
				Feedback_Bubble_DB::delete_report( $id );
				++$done;
			} elseif ( 'send_ai' === $action ) {
				Feedback_Bubble_AI::send( $id, '', get_current_user_id() );
				++$done;
			} elseif ( 0 === strpos( $action, 'status_' ) ) {
				$st = substr( $action, 7 );
				$r  = Feedback_Bubble_DB::get_report( $id );
				if ( $r && isset( Feedback_Bubble_Settings::statuses()[ $st ] ) && $r->status !== $st ) {
					Feedback_Bubble_DB::update_report( $id, array( 'status' => $st ) );
					do_action( 'feedback_bubble_status_changed', $id, $r->status, $st );
					++$done;
				}
			}
		}
		/* translators: %d: number of reports. */
		self::back( remove_query_arg( array( 'action', 'action2', 'ids', '_wpnonce', '_wp_http_referer', 'feedback_bubble_msg', 'feedback_bubble_err' ), wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=altima-feedback-bubble' ) ), sprintf( _n( '%d report updated.', '%d reports updated.', $done, 'altima-feedback-bubble' ), $done ) );
	}

	/**
	 * Inbox page (or a single report).
	 */
	public static function page_inbox() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view switch.
		$report_id = isset( $_GET['report'] ) ? absint( $_GET['report'] ) : 0;
		if ( $report_id ) {
			self::page_report( $report_id );
			return;
		}

		$table = new Feedback_Bubble_List_Table();
		$table->prepare_items();

		$s = Feedback_Bubble_Settings::all();
		echo '<div class="wrap fbubble-wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Feedback inbox', 'altima-feedback-bubble' ) . '</h1> ';
		echo '<a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=altima-feedback-bubble-board' ) ) . '">' . esc_html__( 'Board view', 'altima-feedback-bubble' ) . '</a>';
		echo '<hr class="wp-header-end">';

		if ( empty( $s['enabled'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The feedback bubble is switched off, so nobody can send reports yet.', 'altima-feedback-bubble' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=altima-feedback-bubble-settings' ) ) . '">' . esc_html__( 'Turn it on in Settings', 'altima-feedback-bubble' ) . '</a></p></div>';
		}

		self::stats_strip();

		$table->views();
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="altima-feedback-bubble" />';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
		if ( $status ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( $status ) . '" />';
		}
		$table->search_box( __( 'Search reports', 'altima-feedback-bubble' ), 'fbubble-search' );
		$table->display();
		echo '</form></div>';
	}

	/**
	 * Count tiles above the inbox.
	 */
	private static function stats_strip() {
		$c     = Feedback_Bubble_DB::status_counts();
		$types = Feedback_Bubble_DB::open_type_counts();
		$tiles = array(
			array( __( 'New', 'altima-feedback-bubble' ), $c['new'], 'new' ),
			array( __( 'In progress', 'altima-feedback-bubble' ), $c['acknowledged'] + $c['in_progress'], 'in_progress' ),
			array( __( 'With AI', 'altima-feedback-bubble' ), $c['ai_queued'] + $c['ai_working'], 'ai_queued' ),
			array( __( 'Needs review', 'altima-feedback-bubble' ), $c['needs_review'], 'needs_review' ),
			array( __( 'Resolved', 'altima-feedback-bubble' ), $c['resolved'], 'resolved' ),
		);
		echo '<div class="fbubble-stats">';
		foreach ( $tiles as $tile ) {
			echo '<a class="fbubble-stat fbubble-st-' . esc_attr( $tile[2] ) . '" href="' . esc_url( admin_url( 'admin.php?page=altima-feedback-bubble&status=' . $tile[2] ) ) . '"><strong>' . (int) $tile[1] . '</strong><span>' . esc_html( $tile[0] ) . '</span></a>';
		}
		if ( $types ) {
			echo '<div class="fbubble-stat fbubble-stat-types"><span>' . esc_html__( 'Open by type', 'altima-feedback-bubble' ) . '</span><div>';
			foreach ( $types as $type => $n ) {
				echo '<a href="' . esc_url( admin_url( 'admin.php?page=altima-feedback-bubble&type=' . $type ) ) . '">' . wp_kses_post( self::type_badge( $type ) ) . ' ' . (int) $n . '</a> ';
			}
			echo '</div></div>';
		}
		echo '</div>';
	}

	/**
	 * Single report.
	 *
	 * @param int $id Report ID.
	 */
	private static function page_report( $id ) {
		$r = Feedback_Bubble_DB::get_report( $id );
		echo '<div class="wrap fbubble-wrap">';
		if ( ! $r ) {
			echo '<h1>' . esc_html__( 'Report not found', 'altima-feedback-bubble' ) . '</h1><p><a href="' . esc_url( admin_url( 'admin.php?page=altima-feedback-bubble' ) ) . '">&larr; ' . esc_html__( 'Back to the inbox', 'altima-feedback-bubble' ) . '</a></p></div>';
			return;
		}

		$env      = is_array( $r->env ) ? $r->env : array();
		$messages = Feedback_Bubble_DB::get_messages( $r->id, true );
		$post     = admin_url( 'admin-post.php' );

		echo '<p class="fbubble-back"><a href="' . esc_url( admin_url( 'admin.php?page=altima-feedback-bubble' ) ) . '">&larr; ' . esc_html__( 'Inbox', 'altima-feedback-bubble' ) . '</a></p>';
		echo '<h1 class="fbubble-title">' . wp_kses_post( self::type_badge( $r->type ) ) . ' <span>#' . (int) $r->id . ' ' . esc_html( $r->title ) . '</span></h1>';
		echo '<p class="fbubble-meta">' . wp_kses_post( self::status_badge( $r->status ) . ' ' . self::priority_badge( $r->priority ) ) . ' ';
		/* translators: 1: reporter, 2: date. */
		echo esc_html( sprintf( __( 'Sent by %1$s on %2$s', 'altima-feedback-bubble' ), $r->reporter_name ? $r->reporter_name : __( 'a guest', 'altima-feedback-bubble' ), self::date( $r->created_at ) ) );
		echo '</p>';

		if ( 'spam' === $r->status ) {
			$why = ! empty( $env['spam_reason'] ) ? Feedback_Bubble_Spam::reason_label( $env['spam_reason'] ) : Feedback_Bubble_Spam::reason_label( 'manual' );
			echo '<div class="notice notice-error inline fbubble-spam-note"><p><strong>' . esc_html__( 'This report is marked as spam', 'altima-feedback-bubble' ) . '</strong> — ' . esc_html( $why ) . '. ' . esc_html__( 'Nobody was emailed and it will not be sent to AI.', 'altima-feedback-bubble' ) . '</p>';
			echo '<form method="post" action="' . esc_url( $post ) . '">';
			wp_nonce_field( 'feedback_bubble_spam_' . $r->id );
			echo '<input type="hidden" name="action" value="feedback_bubble_spam" /><input type="hidden" name="id" value="' . (int) $r->id . '" /><input type="hidden" name="do" value="not_spam" />';
			submit_button( __( 'Not spam', 'altima-feedback-bubble' ), 'secondary', 'submit', false );
			echo '</form></div>';
		}

		echo '<div class="fbubble-grid"><div class="fbubble-main">';

		// Description.
		echo '<div class="fbubble-box"><h2>' . esc_html__( 'Description', 'altima-feedback-bubble' ) . '</h2>';
		echo '<div class="fbubble-desc">' . ( '' !== trim( (string) $r->description ) ? nl2br( esc_html( $r->description ) ) : '<em>' . esc_html__( 'No details given.', 'altima-feedback-bubble' ) . '</em>' ) . '</div>';
		if ( '' !== (string) $r->page_url ) {
			echo '<p class="fbubble-page"><span class="dashicons dashicons-admin-links"></span> <a href="' . esc_url( $r->page_url ) . '" target="_blank" rel="noopener">' . esc_html( $r->page_title ? $r->page_title : $r->page_url ) . '</a> <code>' . esc_html( $r->page_url ) . '</code></p>';
		} elseif ( ! empty( $env['app']['name'] ) ) {
			echo '<p class="fbubble-page"><span class="dashicons dashicons-smartphone"></span> ' . esc_html( $env['app']['name'] ) . ( $r->page_title ? ' — ' . esc_html( $r->page_title ) : '' ) . '</p>';
		}
		if ( ! empty( $env['origin']['url'] ) ) {
			echo '<p class="fbubble-page"><span class="dashicons dashicons-admin-links"></span> <a href="' . esc_url( $env['origin']['url'] ) . '">' . esc_html__( 'Open the original report', 'altima-feedback-bubble' ) . '</a></p>';
		}
		if ( ! empty( $env['element']['selector'] ) ) {
			echo '<p class="fbubble-page"><span class="dashicons dashicons-location"></span> ' . esc_html__( 'Element:', 'altima-feedback-bubble' ) . ' <code>' . esc_html( $env['element']['selector'] ) . '</code>' . ( ! empty( $env['element']['text'] ) ? ' “' . esc_html( $env['element']['text'] ) . '”' : '' ) . '</p>';
		}
		echo '</div>';

		// Crash details.
		if ( ! empty( $env['crash'] ) && is_array( $env['crash'] ) ) {
			$c = $env['crash'];
			echo '<div class="fbubble-box fbubble-crash"><h2><span class="dashicons dashicons-warning"></span> ' . esc_html__( 'Crash', 'altima-feedback-bubble' ) . '</h2>';
			echo '<p><code>' . esc_html( isset( $c['type'] ) ? $c['type'] : '' ) . '</code> ' . esc_html( isset( $c['message'] ) ? $c['message'] : '' ) . '</p>';
			/* translators: 1: number of times, 2: first date, 3: last date. */
			echo '<p class="fbubble-crash-stats">' . esc_html( sprintf( _n( 'Happened %1$d time · first %2$s · last %3$s', 'Happened %1$d times · first %2$s · last %3$s', (int) $r->occurrences, 'altima-feedback-bubble' ), (int) $r->occurrences, isset( $c['firstSeen'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $c['firstSeen'] ) ) : '', isset( $c['lastSeen'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $c['lastSeen'] ) ) : '' ) ) . '</p>';
			if ( ! empty( $c['versions'] ) ) {
				/* translators: %s: list of app versions. */
				echo '<p>' . esc_html( sprintf( __( 'App versions: %s', 'altima-feedback-bubble' ), implode( ', ', (array) $c['versions'] ) ) ) . '</p>';
			}
			if ( ! empty( $c['stacktrace'] ) ) {
				echo '<h3>' . esc_html__( 'Stack trace', 'altima-feedback-bubble' ) . '</h3><pre class="fbubble-console fbubble-trace">' . esc_html( $c['stacktrace'] ) . '</pre>';
			}
			if ( ! empty( $c['breadcrumbs'] ) ) {
				echo '<h3>' . esc_html__( 'What happened just before', 'altima-feedback-bubble' ) . '</h3><ol class="fbubble-crumbs">';
				foreach ( (array) $c['breadcrumbs'] as $crumb ) {
					echo '<li>' . esc_html( $crumb ) . '</li>';
				}
				echo '</ol>';
			}
			echo '</div>';
		}

		// Attachments.
		if ( Feedback_Bubble_Media::path( $r->screenshot ) || Feedback_Bubble_Media::path( $r->video ) ) {
			echo '<div class="fbubble-box"><h2>' . esc_html__( 'Attachments', 'altima-feedback-bubble' ) . '</h2>';
			if ( Feedback_Bubble_Media::path( $r->screenshot ) ) {
				$src = Feedback_Bubble_Media::admin_url( $r->id, 'screenshot' );
				echo '<a href="' . esc_url( $src ) . '" target="_blank" rel="noopener" class="fbubble-shot"><img src="' . esc_url( $src ) . '" alt="' . esc_attr__( 'Screenshot from the reporter', 'altima-feedback-bubble' ) . '" loading="lazy" /></a>';
			}
			if ( Feedback_Bubble_Media::path( $r->video ) ) {
				echo '<video class="fbubble-video" controls preload="metadata" src="' . esc_url( Feedback_Bubble_Media::admin_url( $r->id, 'video' ) ) . '"></video>';
				echo '<p><a href="' . esc_url( Feedback_Bubble_Media::admin_url( $r->id, 'video' ) ) . '" download>' . esc_html__( 'Download recording', 'altima-feedback-bubble' ) . '</a></p>';
			}
			echo '</div>';
		}

		// Conversation.
		echo '<div class="fbubble-box"><h2>' . esc_html__( 'Conversation & activity', 'altima-feedback-bubble' ) . '</h2>';
		if ( ! $messages ) {
			echo '<p class="description">' . esc_html__( 'No replies yet.', 'altima-feedback-bubble' ) . '</p>';
		}
		echo '<ol class="fbubble-thread">';
		foreach ( $messages as $m ) {
			$cls = 'fbubble-m fbubble-m-' . $m->author_type . ( $m->is_internal ? ' fbubble-m-internal' : '' );
			$who = $m->author_name;
			if ( ! $who ) {
				$who = array(
					'reporter' => __( 'Reporter', 'altima-feedback-bubble' ),
					'admin'    => __( 'Team', 'altima-feedback-bubble' ),
					'ai'       => __( 'AI agent', 'altima-feedback-bubble' ),
					'system'   => __( 'System', 'altima-feedback-bubble' ),
				)[ $m->author_type ] ?? $m->author_type;
			}
			echo '<li class="' . esc_attr( $cls ) . '"><div class="fbubble-m-head"><strong>' . esc_html( $who ) . '</strong> ';
			if ( 'ai' === $m->author_type ) {
				echo '<span class="fbubble-badge fbubble-st-ai_working">' . esc_html__( 'AI', 'altima-feedback-bubble' ) . '</span> ';
			}
			if ( $m->is_internal && 'system' !== $m->author_type ) {
				echo '<span class="fbubble-badge fbubble-internal">' . esc_html__( 'internal', 'altima-feedback-bubble' ) . '</span> ';
			}
			echo '<span class="fbubble-when">' . esc_html( self::date( $m->created_at ) ) . '</span></div>';
			echo '<div class="fbubble-m-body">' . nl2br( esc_html( $m->body ) ) . '</div></li>';
		}
		echo '</ol>';

		$can_email = Feedback_Bubble_Notify::reporter_email( $r );
		echo '<form method="post" action="' . esc_url( $post ) . '" class="fbubble-replyform">';
		wp_nonce_field( 'feedback_bubble_reply_' . $r->id );
		echo '<input type="hidden" name="action" value="feedback_bubble_reply" /><input type="hidden" name="id" value="' . (int) $r->id . '" />';
		echo '<label for="fbubble-reply" class="screen-reader-text">' . esc_html__( 'Your reply', 'altima-feedback-bubble' ) . '</label>';
		echo '<textarea id="fbubble-reply" name="message" rows="4" class="large-text" placeholder="' . esc_attr__( 'Write a reply to the reporter, or an internal note for your team and the AI agent…', 'altima-feedback-bubble' ) . '"></textarea>';
		echo '<div class="fbubble-reply-actions"><label><input type="checkbox" name="internal" value="1" ' . checked( ! $can_email && ! $r->user_id, true, false ) . ' /> ' . esc_html__( 'Internal note (not shown or emailed to the reporter)', 'altima-feedback-bubble' ) . '</label>';
		echo '<select name="then_status"><option value="">' . esc_html__( '— keep status —', 'altima-feedback-bubble' ) . '</option>';
		foreach ( Feedback_Bubble_Settings::statuses() as $st => $label ) {
			/* translators: %s: status. */
			echo '<option value="' . esc_attr( $st ) . '">' . esc_html( sprintf( __( 'and mark: %s', 'altima-feedback-bubble' ), $label ) ) . '</option>';
		}
		echo '</select>';
		submit_button( __( 'Add', 'altima-feedback-bubble' ), 'primary', 'submit', false );
		echo '</div>';
		if ( ! $can_email ) {
			echo '<p class="description">' . esc_html__( 'This reporter left no email address, so replies are saved here but cannot be emailed.', 'altima-feedback-bubble' ) . '</p>';
		}
		echo '</form></div>';

		echo '</div><div class="fbubble-side">';

		// Manage.
		echo '<div class="fbubble-box"><h2>' . esc_html__( 'Manage', 'altima-feedback-bubble' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( $post ) . '">';
		wp_nonce_field( 'feedback_bubble_update_' . $r->id );
		echo '<input type="hidden" name="action" value="feedback_bubble_update" /><input type="hidden" name="id" value="' . (int) $r->id . '" />';
		self::select_row( 'status', __( 'Status', 'altima-feedback-bubble' ), Feedback_Bubble_Settings::statuses(), $r->status );
		self::select_row( 'priority', __( 'Priority', 'altima-feedback-bubble' ), Feedback_Bubble_Settings::priorities(), $r->priority );
		self::select_row( 'type', __( 'Type', 'altima-feedback-bubble' ), Feedback_Bubble_Settings::types(), $r->type );
		$users = array( 0 => __( '— Unassigned —', 'altima-feedback-bubble' ) );
		foreach ( get_users( array( 'capability' => FEEDBACK_BUBBLE_CAP, 'fields' => array( 'ID', 'display_name' ), 'number' => 100 ) ) as $u ) {
			$users[ $u->ID ] = $u->display_name;
		}
		self::select_row( 'assigned_to', __( 'Assigned to', 'altima-feedback-bubble' ), $users, (int) $r->assigned_to );
		submit_button( __( 'Save changes', 'altima-feedback-bubble' ), 'secondary', 'submit', false );
		echo '</form></div>';

		// The agent's work: review it, ask, approve or reject.
		$agent_note = $r->ai_sent_at ? Feedback_Bubble_AI::latest_agent_note( $r->id ) : null;
		if ( $agent_note ) {
			echo '<div class="fbubble-box fbubble-ai-review"><h2><span class="dashicons dashicons-yes-alt"></span> ' . esc_html__( 'Review the agent’s work', 'altima-feedback-bubble' ) . '</h2>';
			echo '<p class="description">' . esc_html( sprintf(
				/* translators: 1: agent name, 2: how long ago. */
				__( '%1$s · %2$s', 'altima-feedback-bubble' ),
				$agent_note->author_name ? $agent_note->author_name : __( 'AI agent', 'altima-feedback-bubble' ),
				self::ago( $agent_note->created_at )
			) ) . ' · ' . esc_html( Feedback_Bubble_Settings::status_label( $r->status ) ) . '</p>';
			echo '<div class="fbubble-agent-answer">' . Feedback_Bubble_Notify::format_text( $agent_note->body ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- format_text() escapes the text and only adds its own markup.
			echo '<form method="post" action="' . esc_url( $post ) . '">';
			wp_nonce_field( 'feedback_bubble_decide_' . $r->id );
			echo '<input type="hidden" name="action" value="feedback_bubble_decide" /><input type="hidden" name="id" value="' . (int) $r->id . '" />';
			echo '<label for="fbubble-decide-text">' . esc_html__( 'Your question, the changes you want, or a note with your approval', 'altima-feedback-bubble' ) . '</label>';
			echo '<textarea id="fbubble-decide-text" name="text" rows="3" class="widefat"></textarea>';
			echo '<p class="fbubble-btnrow">';
			if ( in_array( $r->status, array( 'needs_review', 'ai_queued', 'ai_working' ), true ) ) {
				echo '<button type="submit" name="decision" value="approve" class="button button-primary">✓ ' . esc_html__( 'Approve and merge', 'altima-feedback-bubble' ) . '</button> ';
			}
			echo '<button type="submit" name="decision" value="ask" class="button">' . esc_html__( 'Ask the agent', 'altima-feedback-bubble' ) . '</button> ';
			echo '<button type="submit" name="decision" value="reject" class="button fbubble-danger" onclick="return confirm(this.dataset.q)" data-q="' . esc_attr__( 'Reject the agent’s work and close this report as “Won’t fix”?', 'altima-feedback-bubble' ) . '">✗ ' . esc_html__( 'Reject', 'altima-feedback-bubble' ) . '</button></p>';
			echo '<p class="description">' . esc_html__( 'Approve: the agent merges its pull request and marks the report “Ready to ship” (you still release or upload it). Ask: it answers, or changes the same branch. Reject: closes the report; the agent is not started.', 'altima-feedback-bubble' ) . '</p>';
			echo '</form></div>';
		}

		// AI hand-off.
		$key = Feedback_Bubble_AI::key_info();
		echo '<div class="fbubble-box fbubble-ai"><h2><span class="dashicons dashicons-superhero-alt"></span> ' . esc_html__( 'Hand off to AI', 'altima-feedback-bubble' ) . '</h2>';
		if ( $r->ai_sent_at ) {
			/* translators: %s: date. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Last sent %s.', 'altima-feedback-bubble' ), self::ago( $r->ai_sent_at ) ) ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( $post ) . '">';
		wp_nonce_field( 'feedback_bubble_send_ai_' . $r->id );
		echo '<input type="hidden" name="action" value="feedback_bubble_send_ai" /><input type="hidden" name="id" value="' . (int) $r->id . '" />';
		echo '<label for="fbubble-ai-note">' . esc_html__( 'Instructions for the agent (optional)', 'altima-feedback-bubble' ) . '</label>';
		echo '<textarea id="fbubble-ai-note" name="note" rows="3" class="widefat" placeholder="' . esc_attr__( 'e.g. Fix only the CSS in the child theme. Do not touch checkout logic.', 'altima-feedback-bubble' ) . '"></textarea>';
		$auto_start = Feedback_Bubble_AI::can_start_now() && Feedback_Bubble_Settings::get( 'ai_trigger_auto' );
		if ( Feedback_Bubble_AI::can_start_now() && ! $auto_start ) {
			echo '<p class="fbubble-btnrow">';
			echo '<button type="submit" name="start_now" value="1" class="button button-primary fbubble-ai-btn"><span class="dashicons dashicons-controls-play"></span> ' . esc_html__( 'Send and start the agent now', 'altima-feedback-bubble' ) . '</button> ';
			echo '<button type="submit" class="button">' . esc_html__( 'Queue for the next run', 'altima-feedback-bubble' ) . '</button></p>';
			echo '<p class="description">' . esc_html__( '“Start now” calls your agent at once instead of waiting for its schedule.', 'altima-feedback-bubble' ) . '</p>';
		} else {
			submit_button( in_array( $r->status, array( 'ai_queued', 'ai_working' ), true ) ? __( 'Send to AI again', 'altima-feedback-bubble' ) : __( 'Send to AI agent', 'altima-feedback-bubble' ), 'primary fbubble-ai-btn', 'submit', false );
			if ( $auto_start ) {
				echo '<p class="description">' . esc_html__( 'The agent starts right away (set under Settings → AI hand-off).', 'altima-feedback-bubble' ) . '</p>';
			} else {
				echo '<p class="description">' . esc_html__( 'The agent picks it up on its next run. To start it right away, add a “start now” URL under Settings → AI hand-off.', 'altima-feedback-bubble' ) . '</p>';
			}
		}
		echo '</form>';
		if ( ! $key && ! Feedback_Bubble_Settings::get( 'ai_webhook_url' ) ) {
			echo '<p class="description fbubble-warn">' . esc_html__( 'No agent is connected yet. Create an agent key or a webhook on the AI agent screen — or copy the brief below into any AI assistant.', 'altima-feedback-bubble' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=altima-feedback-bubble-ai' ) ) . '">' . esc_html__( 'Set up', 'altima-feedback-bubble' ) . '</a></p>';
		}
		$brief = Feedback_Bubble_AI::brief( $r );
		echo '<details class="fbubble-brief"><summary>' . esc_html__( 'Task brief (Markdown)', 'altima-feedback-bubble' ) . '</summary><textarea readonly rows="14" class="widefat code" id="fbubble-brief">' . esc_textarea( $brief ) . '</textarea></details>';
		echo '<p class="fbubble-btnrow"><button type="button" class="button fbubble-copy" data-target="fbubble-brief">' . esc_html__( 'Copy brief', 'altima-feedback-bubble' ) . '</button> ';
		echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=feedback_bubble_brief&id=' . (int) $r->id ), 'feedback_bubble_brief_' . $r->id ) ) . '">' . esc_html__( 'Download .md', 'altima-feedback-bubble' ) . '</a></p>';
		echo '</div>';

		// Environment.
		echo '<div class="fbubble-box"><h2>' . esc_html__( 'Environment', 'altima-feedback-bubble' ) . '</h2><table class="fbubble-kv">';
		$rows = array(
			'userAgent' => __( 'Browser', 'altima-feedback-bubble' ),
			'platform'  => __( 'Platform', 'altima-feedback-bubble' ),
			'viewport'  => __( 'Viewport', 'altima-feedback-bubble' ),
			'screen'    => __( 'Screen', 'altima-feedback-bubble' ),
			'dpr'       => __( 'Pixel ratio', 'altima-feedback-bubble' ),
			'language'  => __( 'Language', 'altima-feedback-bubble' ),
			'timezone'  => __( 'Time zone', 'altima-feedback-bubble' ),
			'scroll'    => __( 'Scroll', 'altima-feedback-bubble' ),
			'referrer'  => __( 'Referrer', 'altima-feedback-bubble' ),
		);
		foreach ( $rows as $k => $label ) {
			if ( isset( $env[ $k ] ) && '' !== (string) $env[ $k ] ) {
				echo '<tr><th>' . esc_html( $label ) . '</th><td>' . esc_html( $env[ $k ] ) . '</td></tr>';
			}
		}
		if ( $r->reporter_email ) {
			echo '<tr><th>' . esc_html__( 'Email', 'altima-feedback-bubble' ) . '</th><td><a href="mailto:' . esc_attr( $r->reporter_email ) . '">' . esc_html( $r->reporter_email ) . '</a></td></tr>';
		}
		if ( $r->user_id ) {
			echo '<tr><th>' . esc_html__( 'User', 'altima-feedback-bubble' ) . '</th><td><a href="' . esc_url( get_edit_user_link( (int) $r->user_id ) ) . '">#' . (int) $r->user_id . '</a></td></tr>';
		}
		if ( ! empty( $env['app']['name'] ) ) {
			$dev  = isset( $env['device'] ) && is_array( $env['device'] ) ? $env['device'] : array();
			$rows = array(
				__( 'App', 'altima-feedback-bubble' )         => $env['app']['name'],
				__( 'App version', 'altima-feedback-bubble' ) => trim( ( isset( $dev['appVersion'] ) ? $dev['appVersion'] : '' ) . ( ! empty( $dev['build'] ) ? ' (' . $dev['build'] . ')' : '' ) ),
				__( 'System', 'altima-feedback-bubble' )      => trim( ( isset( $dev['os'] ) ? $dev['os'] : '' ) . ' ' . ( isset( $dev['osVersion'] ) ? $dev['osVersion'] : '' ) ),
				__( 'Device', 'altima-feedback-bubble' )      => isset( $dev['device'] ) ? $dev['device'] : '',
				__( 'Language', 'altima-feedback-bubble' )    => isset( $dev['locale'] ) ? $dev['locale'] : '',
			);
			foreach ( $rows as $label => $value ) {
				if ( '' !== (string) $value ) {
					echo '<tr><th>' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
				}
			}
		}
		echo '</table>';
		if ( ! empty( $env['console'] ) ) {
			echo '<h3>' . esc_html__( 'Console errors', 'altima-feedback-bubble' ) . ' <span class="fbubble-badge fbubble-pr-high">' . count( $env['console'] ) . '</span></h3><pre class="fbubble-console">' . esc_html( implode( "\n", $env['console'] ) ) . '</pre>';
		}
		echo '</div>';

		// Spam / block.
		if ( empty( $r->user_id ) ) {
			echo '<form method="post" action="' . esc_url( $post ) . '" class="fbubble-block">';
			wp_nonce_field( 'feedback_bubble_spam_' . $r->id );
			echo '<input type="hidden" name="action" value="feedback_bubble_spam" /><input type="hidden" name="id" value="' . (int) $r->id . '" /><input type="hidden" name="do" value="block" />';
			echo '<button type="submit" class="button-link fbubble-delete fbubble-confirm" data-confirm="' . esc_attr__( 'Mark this report as spam and block its sender from sending more reports?', 'altima-feedback-bubble' ) . '">' . esc_html__( 'Spam: block this sender', 'altima-feedback-bubble' ) . '</button>';
			echo '</form>';
		}

		// Delete.
		$del = wp_nonce_url( admin_url( 'admin-post.php?action=feedback_bubble_delete&id=' . (int) $r->id ), 'feedback_bubble_delete_' . $r->id );
		echo '<p><a class="fbubble-delete fbubble-confirm" data-confirm="' . esc_attr__( 'Delete this report and its attachments permanently?', 'altima-feedback-bubble' ) . '" href="' . esc_url( $del ) . '">' . esc_html__( 'Delete report', 'altima-feedback-bubble' ) . '</a></p>';

		echo '</div></div></div>';
	}

	/**
	 * A labelled select.
	 *
	 * @param string $name    Field name.
	 * @param string $label   Label.
	 * @param array  $options Options.
	 * @param mixed  $current Current value.
	 */
	private static function select_row( $name, $label, $options, $current ) {
		echo '<p class="fbubble-field"><label for="fbubble-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label><select class="widefat" name="' . esc_attr( $name ) . '" id="fbubble-' . esc_attr( $name ) . '">';
		foreach ( $options as $v => $l ) {
			echo '<option value="' . esc_attr( $v ) . '"' . selected( (string) $current, (string) $v, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></p>';
	}

	/* ------------------------------------------------------------------
	 * Handlers
	 * ---------------------------------------------------------------- */

	/**
	 * Report ID from the request.
	 *
	 * @return int
	 */
	private static function req_id() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Verified by guard().
		return isset( $_REQUEST['id'] ) ? absint( $_REQUEST['id'] ) : 0;
	}

	/**
	 * Save status / priority / type / assignee.
	 */
	public static function handle_update() {
		$id = self::req_id();
		self::guard( 'feedback_bubble_update_' . $id );
		$r = Feedback_Bubble_DB::get_report( $id );
		if ( ! $r ) {
			self::back( admin_url( 'admin.php?page=altima-feedback-bubble' ), __( 'Report not found.', 'altima-feedback-bubble' ), true );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$data   = array();
		$status = isset( $_POST['status'] ) ? sanitize_key( $_POST['status'] ) : '';
		if ( isset( Feedback_Bubble_Settings::statuses()[ $status ] ) ) {
			$data['status'] = $status;
		}
		$priority = isset( $_POST['priority'] ) ? sanitize_key( $_POST['priority'] ) : '';
		if ( isset( Feedback_Bubble_Settings::priorities()[ $priority ] ) ) {
			$data['priority'] = $priority;
		}
		$type = isset( $_POST['type'] ) ? sanitize_key( $_POST['type'] ) : '';
		if ( isset( Feedback_Bubble_Settings::types()[ $type ] ) ) {
			$data['type'] = $type;
		}
		$data['assigned_to'] = isset( $_POST['assigned_to'] ) ? absint( $_POST['assigned_to'] ) : 0;
		// phpcs:enable

		if ( isset( $data['status'] ) && $data['status'] === $r->status ) {
			unset( $data['status'] );
		}
		Feedback_Bubble_DB::update_report( $id, $data );

		$user    = wp_get_current_user();
		$changes = array();
		if ( isset( $data['status'] ) ) {
			do_action( 'feedback_bubble_status_changed', $id, $r->status, $data['status'] );
			/* translators: 1: old status, 2: new status. */
			$changes[] = sprintf( __( 'status %1$s → %2$s', 'altima-feedback-bubble' ), Feedback_Bubble_Settings::status_label( $r->status ), Feedback_Bubble_Settings::status_label( $data['status'] ) );
		}
		if ( isset( $data['priority'] ) && $data['priority'] !== $r->priority ) {
			/* translators: %s: priority. */
			$changes[] = sprintf( __( 'priority → %s', 'altima-feedback-bubble' ), $data['priority'] );
		}
		if ( isset( $data['type'] ) && $data['type'] !== $r->type ) {
			/* translators: %s: type. */
			$changes[] = sprintf( __( 'type → %s', 'altima-feedback-bubble' ), Feedback_Bubble_Settings::type_label( $data['type'] ) );
		}
		if ( (int) $data['assigned_to'] !== (int) $r->assigned_to ) {
			$a = $data['assigned_to'] ? get_userdata( $data['assigned_to'] ) : null;
			/* translators: %s: user. */
			$changes[] = sprintf( __( 'assigned → %s', 'altima-feedback-bubble' ), $a ? $a->display_name : __( 'nobody', 'altima-feedback-bubble' ) );
		}
		if ( $changes ) {
			Feedback_Bubble_DB::add_message( $id, 'system', $user->display_name . ': ' . implode( ', ', $changes ), array( 'is_internal' => 1 ) );
		}
		self::back( Feedback_Bubble_Admin_Links::report( $id ), __( 'Saved.', 'altima-feedback-bubble' ) );
	}

	/**
	 * Reply or internal note.
	 */
	public static function handle_reply() {
		$id = self::req_id();
		self::guard( 'feedback_bubble_reply_' . $id );
		$r = Feedback_Bubble_DB::get_report( $id );
		if ( ! $r ) {
			self::back( admin_url( 'admin.php?page=altima-feedback-bubble' ), __( 'Report not found.', 'altima-feedback-bubble' ), true );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$body     = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
		$internal = ! empty( $_POST['internal'] );
		$then     = isset( $_POST['then_status'] ) ? sanitize_key( $_POST['then_status'] ) : '';
		// phpcs:enable
		$user = wp_get_current_user();
		if ( '' !== trim( $body ) ) {
			Feedback_Bubble_DB::add_message(
				$id,
				'admin',
				$body,
				array(
					'user_id'     => $user->ID,
					'author_name' => $user->display_name,
					'is_internal' => $internal,
				)
			);
		}
		if ( $then && isset( Feedback_Bubble_Settings::statuses()[ $then ] ) && $then !== $r->status ) {
			Feedback_Bubble_DB::update_report( $id, array( 'status' => $then ) );
			do_action( 'feedback_bubble_status_changed', $id, $r->status, $then );
		}
		self::back( Feedback_Bubble_Admin_Links::report( $id ), $internal ? __( 'Note added.', 'altima-feedback-bubble' ) : __( 'Reply sent.', 'altima-feedback-bubble' ) );
	}

	/**
	 * Send to AI.
	 */
	public static function handle_send_ai() {
		$id = self::req_id();
		self::guard( 'feedback_bubble_send_ai_' . $id );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$now = ! empty( $_POST['start_now'] );
		$res = $now ? Feedback_Bubble_AI::send_and_start( $id, $note, get_current_user_id() ) : Feedback_Bubble_AI::send( $id, $note, get_current_user_id() );
		self::back( Feedback_Bubble_Admin_Links::report( $id ), $res['message'], ! $res['ok'] );
	}

	/**
	 * Approve, ask or reject the agent's work.
	 */
	public static function handle_decide() {
		$id = self::req_id();
		self::guard( 'feedback_bubble_decide_' . $id );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$decision = isset( $_POST['decision'] ) ? sanitize_key( $_POST['decision'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$text = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';
		if ( ! in_array( $decision, array( 'approve', 'ask', 'reject' ), true ) ) {
			self::back( Feedback_Bubble_Admin_Links::report( $id ), __( 'Choose Approve, Ask or Reject.', 'altima-feedback-bubble' ), true );
		}
		$res = Feedback_Bubble_AI::owner_decision( $id, $decision, $text, get_current_user_id() );
		self::back( Feedback_Bubble_Admin_Links::report( $id ), $res['message'], ! $res['ok'] );
	}

	/**
	 * Spam actions: "not spam" or "block sender".
	 */
	public static function handle_spam() {
		$id = self::req_id();
		self::guard( 'feedback_bubble_spam_' . $id );
		$r = Feedback_Bubble_DB::get_report( $id );
		if ( ! $r ) {
			self::back( admin_url( 'admin.php?page=altima-feedback-bubble' ), __( 'Report not found.', 'altima-feedback-bubble' ), true );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$do   = isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : '';
		$user = wp_get_current_user();
		if ( 'not_spam' === $do ) {
			$env = is_array( $r->env ) ? $r->env : array();
			unset( $env['spam_reason'] );
			Feedback_Bubble_DB::update_report(
				$id,
				array(
					'status' => 'new',
					'env'    => $env,
				)
			);
			do_action( 'feedback_bubble_status_changed', $id, 'spam', 'new' );
			Feedback_Bubble_DB::add_message( $id, 'system', $user->display_name . ': ' . __( 'not spam', 'altima-feedback-bubble' ), array( 'is_internal' => 1 ) );
			self::back( Feedback_Bubble_Admin_Links::report( $id ), __( 'Moved back to the inbox.', 'altima-feedback-bubble' ) );
		}
		if ( 'block' === $do ) {
			Feedback_Bubble_Spam::block_sender( $r );
			$env                = is_array( $r->env ) ? $r->env : array();
			$env['spam_reason'] = 'manual';
			Feedback_Bubble_DB::update_report(
				$id,
				array(
					'status' => 'spam',
					'env'    => $env,
				)
			);
			if ( 'spam' !== $r->status ) {
				do_action( 'feedback_bubble_status_changed', $id, $r->status, 'spam' );
			}
			Feedback_Bubble_DB::add_message( $id, 'system', $user->display_name . ': ' . __( 'sender blocked', 'altima-feedback-bubble' ), array( 'is_internal' => 1 ) );
			self::back( admin_url( 'admin.php?page=altima-feedback-bubble' ), __( 'Marked as spam. This sender can no longer send reports.', 'altima-feedback-bubble' ) );
		}
		self::back( Feedback_Bubble_Admin_Links::report( $id ) );
	}

	/**
	 * Delete.
	 */
	public static function handle_delete() {
		$id = self::req_id();
		self::guard( 'feedback_bubble_delete_' . $id );
		Feedback_Bubble_DB::delete_report( $id );
		self::back( admin_url( 'admin.php?page=altima-feedback-bubble' ), __( 'Report deleted.', 'altima-feedback-bubble' ) );
	}

	/**
	 * Download the brief as Markdown.
	 */
	public static function handle_brief() {
		$id = self::req_id();
		self::guard( 'feedback_bubble_brief_' . $id );
		$r = Feedback_Bubble_DB::get_report( $id );
		if ( ! $r ) {
			wp_die( esc_html__( 'Report not found.', 'altima-feedback-bubble' ), 404 );
		}
		nocache_headers();
		header( 'Content-Type: text/markdown; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="altima-feedback-bubble-task-' . (int) $id . '.md"' );
		echo Feedback_Bubble_AI::brief( $r ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text download.
		exit;
	}

	/**
	 * Agent key: generate / revoke.
	 */
	public static function handle_key() {
		self::guard( 'feedback_bubble_key' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by guard().
		$do  = isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : '';
		$url = admin_url( 'admin.php?page=altima-feedback-bubble-ai' );
		if ( 'revoke' === $do ) {
			Feedback_Bubble_AI::revoke_key();
			self::back( $url, __( 'Agent key revoked. Agents using it can no longer connect.', 'altima-feedback-bubble' ) );
		}
		$key = Feedback_Bubble_AI::generate_key();
		set_transient( 'feedback_bubble_new_key_' . get_current_user_id(), $key, 10 * MINUTE_IN_SECONDS );
		self::back( $url, __( 'New agent key created. Copy it now — it will not be shown again.', 'altima-feedback-bubble' ) );
	}

	/**
	 * Webhook test.
	 */
	public static function handle_test_webhook() {
		self::guard( 'feedback_bubble_test_webhook' );
		$url  = admin_url( 'admin.php?page=altima-feedback-bubble-ai' );
		$hook = Feedback_Bubble_Settings::get( 'ai_webhook_url' );
		if ( ! $hook ) {
			self::back( $url, __( 'Add a webhook URL in Settings → AI first.', 'altima-feedback-bubble' ), true );
		}
		$body = wp_json_encode(
			array(
				'event'  => 'test',
				'site'   => home_url( '/' ),
				'api'    => Feedback_Bubble_AI::api_info(),
				'sentAt' => gmdate( 'c' ),
			)
		);
		$res  = wp_safe_remote_post(
			$hook,
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type'           => 'application/json',
					'X-Feedback-Bubble-Event'     => 'test',
					'X-Feedback-Bubble-Signature' => 'sha256=' . hash_hmac( 'sha256', $body, (string) Feedback_Bubble_Settings::get( 'ai_webhook_secret' ) ),
				),
				'body'    => $body,
			)
		);
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error. */
			self::back( $url, sprintf( __( 'Webhook failed: %s', 'altima-feedback-bubble' ), $res->get_error_message() ), true );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		/* translators: %d: HTTP code. */
		self::back( $url, sprintf( __( 'Webhook answered HTTP %d.', 'altima-feedback-bubble' ), $code ), $code < 200 || $code >= 300 );
	}

	/**
	 * Board drag & drop.
	 */
	public static function ajax_set_status() {
		check_ajax_referer( 'feedback_bubble_board', 'nonce' );
		if ( ! current_user_can( FEEDBACK_BUBBLE_CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		$id     = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$status = isset( $_POST['status'] ) ? sanitize_key( $_POST['status'] ) : '';
		$r      = Feedback_Bubble_DB::get_report( $id );
		if ( ! $r || ! isset( Feedback_Bubble_Settings::statuses()[ $status ] ) ) {
			wp_send_json_error( null, 400 );
		}
		if ( $status !== $r->status ) {
			if ( 'ai_queued' === $status ) {
				Feedback_Bubble_AI::send( $id, '', get_current_user_id() );
			} else {
				Feedback_Bubble_DB::update_report( $id, array( 'status' => $status ) );
				do_action( 'feedback_bubble_status_changed', $id, $r->status, $status );
				Feedback_Bubble_DB::add_message(
					$id,
					'system',
					/* translators: 1: user, 2: old status, 3: new status. */
					sprintf( __( '%1$s moved it on the board: %2$s → %3$s', 'altima-feedback-bubble' ), wp_get_current_user()->display_name, Feedback_Bubble_Settings::status_label( $r->status ), Feedback_Bubble_Settings::status_label( $status ) ),
					array( 'is_internal' => 1 )
				);
			}
		}
		wp_send_json_success( array( 'status' => $status ) );
	}

	/* ------------------------------------------------------------------
	 * Board
	 * ---------------------------------------------------------------- */

	/**
	 * Kanban board.
	 */
	public static function page_board() {
		$columns = array(
			'new'          => array( 'new' ),
			'in_progress'  => array( 'acknowledged', 'in_progress' ),
			'ai_queued'    => array( 'ai_queued', 'ai_working' ),
			'needs_review' => array( 'needs_review', 'ready_to_ship' ),
			'resolved'     => array( 'resolved' ),
		);
		$titles  = array(
			'new'          => __( 'New', 'altima-feedback-bubble' ),
			'in_progress'  => __( 'In progress', 'altima-feedback-bubble' ),
			'ai_queued'    => __( 'With AI', 'altima-feedback-bubble' ),
			'needs_review' => __( 'Needs review', 'altima-feedback-bubble' ),
			'resolved'     => __( 'Resolved', 'altima-feedback-bubble' ),
		);
		echo '<div class="wrap fbubble-wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Feedback board', 'altima-feedback-bubble' ) . '</h1> ';
		echo '<a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=altima-feedback-bubble' ) ) . '">' . esc_html__( 'List view', 'altima-feedback-bubble' ) . '</a><hr class="wp-header-end">';
		echo '<p class="description">' . esc_html__( 'Drag a card to another column to change its status. Dropping a card on “With AI” sends it to your AI agent.', 'altima-feedback-bubble' ) . '</p>';
		echo '<div class="fbubble-board">';
		foreach ( $columns as $col => $statuses ) {
			$res = Feedback_Bubble_DB::query_reports(
				array(
					'status'   => $statuses,
					'per_page' => 'resolved' === $col ? 15 : 100,
					'orderby'  => 'resolved' === $col ? 'updated_at' : 'priority',
					'order'    => 'DESC',
				)
			);
			echo '<section class="fbubble-col" data-status="' . esc_attr( $col ) . '"><h2>' . esc_html( $titles[ $col ] ) . ' <span class="count">' . (int) $res['total'] . '</span></h2><div class="fbubble-col-body">';
			foreach ( $res['items'] as $r ) {
				echo '<article class="fbubble-cardx fbubble-prc-' . esc_attr( $r->priority ) . '" draggable="true" data-id="' . (int) $r->id . '">';
				echo '<div class="fbubble-cardx-top">' . wp_kses_post( self::type_badge( $r->type ) ) . ' <span class="fbubble-when">#' . (int) $r->id . '</span></div>';
				echo '<a href="' . esc_url( Feedback_Bubble_Admin_Links::report( $r->id ) ) . '">' . esc_html( $r->title ) . '</a>';
				echo '<div class="fbubble-cardx-meta">' . wp_kses_post( self::priority_badge( $r->priority ) );
				if ( 'ai_working' === $r->status ) {
					echo ' ' . wp_kses_post( self::status_badge( 'ai_working' ) );
				}
				if ( $r->screenshot ) {
					echo ' <span class="dashicons dashicons-format-image"></span>';
				}
				if ( $r->video ) {
					echo ' <span class="dashicons dashicons-video-alt3"></span>';
				}
				echo ' <span class="fbubble-when">' . esc_html( self::ago( $r->updated_at ) ) . '</span></div>';
				echo '</article>';
			}
			echo '</div></section>';
		}
		echo '</div></div>';
	}

	/* ------------------------------------------------------------------
	 * AI agent screen
	 * ---------------------------------------------------------------- */

	/**
	 * AI agent setup and docs.
	 */
	public static function page_ai() {
		$key_info = Feedback_Bubble_AI::key_info();
		$new_key  = get_transient( 'feedback_bubble_new_key_' . get_current_user_id() );
		if ( $new_key ) {
			delete_transient( 'feedback_bubble_new_key_' . get_current_user_id() );
		}
		$api  = Feedback_Bubble_AI::api_info();
		$base = $api['base'];
		$c    = Feedback_Bubble_DB::status_counts();

		echo '<div class="wrap fbubble-wrap"><h1>' . esc_html__( 'AI agent', 'altima-feedback-bubble' ) . '</h1>';
		echo '<p class="fbubble-lead">' . esc_html__( 'Send reports to an AI coding agent (Claude Code, Cursor, Copilot agents, n8n/Zapier flows, or your own script). The agent reads the task, fixes the code, and posts its result back here for you to review. A human always has the final say: the agent can only move a task to “Needs review”.', 'altima-feedback-bubble' ) . '</p>';

		echo '<div class="fbubble-stats">';
		echo '<a class="fbubble-stat fbubble-st-ai_queued" href="' . esc_url( admin_url( 'admin.php?page=altima-feedback-bubble&status=ai_queued' ) ) . '"><strong>' . (int) $c['ai_queued'] . '</strong><span>' . esc_html__( 'Queued', 'altima-feedback-bubble' ) . '</span></a>';
		echo '<a class="fbubble-stat fbubble-st-ai_working" href="' . esc_url( admin_url( 'admin.php?page=altima-feedback-bubble&status=ai_working' ) ) . '"><strong>' . (int) $c['ai_working'] . '</strong><span>' . esc_html__( 'Agent working', 'altima-feedback-bubble' ) . '</span></a>';
		echo '<a class="fbubble-stat fbubble-st-needs_review" href="' . esc_url( admin_url( 'admin.php?page=altima-feedback-bubble&status=needs_review' ) ) . '"><strong>' . (int) $c['needs_review'] . '</strong><span>' . esc_html__( 'Waiting for your review', 'altima-feedback-bubble' ) . '</span></a>';
		echo '</div>';

		echo '<div class="fbubble-grid"><div class="fbubble-main">';

		// Step 1: key.
		echo '<div class="fbubble-box"><h2>1. ' . esc_html__( 'Agent key', 'altima-feedback-bubble' ) . '</h2>';
		if ( $new_key ) {
			echo '<div class="fbubble-newkey"><p><strong>' . esc_html__( 'Your new agent key — copy it now, it will not be shown again:', 'altima-feedback-bubble' ) . '</strong></p>';
			echo '<input type="text" readonly class="large-text code fbubble-select-all" id="fbubble-newkey" value="' . esc_attr( $new_key ) . '" /> <button type="button" class="button fbubble-copy" data-target="fbubble-newkey">' . esc_html__( 'Copy', 'altima-feedback-bubble' ) . '</button></div>';
		}
		if ( $key_info ) {
			/* translators: 1: key hint, 2: date. */
			echo '<p>' . esc_html( sprintf( __( 'Active key %1$s, created %2$s.', 'altima-feedback-bubble' ), $key_info['hint'], wp_date( get_option( 'date_format' ), (int) $key_info['created'] ) ) ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'No key yet. The agent needs one to read tasks and post results.', 'altima-feedback-bubble' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="fbubble-inline-form">';
		wp_nonce_field( 'feedback_bubble_key' );
		echo '<input type="hidden" name="action" value="feedback_bubble_key" />';
		echo '<button class="button button-primary" name="do" value="generate">' . esc_html( $key_info ? __( 'Replace key', 'altima-feedback-bubble' ) : __( 'Create agent key', 'altima-feedback-bubble' ) ) . '</button> ';
		if ( $key_info ) {
			echo '<button class="button fbubble-confirm" data-confirm="' . esc_attr__( 'Revoke the key? Connected agents will stop working.', 'altima-feedback-bubble' ) . '" name="do" value="revoke">' . esc_html__( 'Revoke', 'altima-feedback-bubble' ) . '</button>';
		}
		echo '</form></div>';

		// Step 2: connect.
		echo '<div class="fbubble-box"><h2>2. ' . esc_html__( 'Connect your agent', 'altima-feedback-bubble' ) . '</h2>';
		echo '<h3>' . esc_html__( 'Option A — Pull (recommended for coding agents)', 'altima-feedback-bubble' ) . '</h3>';
		echo '<p>' . esc_html__( 'Give your coding agent the key and these instructions, e.g. paste them into CLAUDE.md, AGENTS.md or your agent’s system prompt:', 'altima-feedback-bubble' ) . '</p>';
		$howto  = "## Fixing website feedback (Altima Feedback Bubble)\n";
		$howto .= "Base URL: {$base}\n";
		$howto .= "Auth header: Authorization: Bearer \$FEEDBACK_BUBBLE_AGENT_KEY\n\n";
		$howto .= "1. List open tasks:   curl -s -H \"Authorization: Bearer \$FEEDBACK_BUBBLE_AGENT_KEY\" \"{$base}/tasks?status=ai_queued\"\n";
		$howto .= "2. Read one task:     curl -s -H \"Authorization: Bearer \$FEEDBACK_BUBBLE_AGENT_KEY\" \"{$base}/tasks/ID\"   (the \"brief\" field is a full Markdown task; screenshotUrl/videoUrl are signed links)\n";
		$howto .= "3. Claim it:          curl -s -X POST -H \"Authorization: Bearer \$FEEDBACK_BUBBLE_AGENT_KEY\" -d agent=claude-code \"{$base}/tasks/ID/claim\"\n";
		$howto .= "4. Fix the code with the smallest safe change. Do not change unrelated behaviour.\n";
		$howto .= "5. Report back:       curl -s -X POST -H \"Authorization: Bearer \$FEEDBACK_BUBBLE_AGENT_KEY\" -H \"Content-Type: application/json\" \\\n";
		$howto .= "                        -d '{\"status\":\"needs_review\",\"agent\":\"claude-code\",\"message\":\"Cause: ...\\nFix: ...\\nFiles changed: ...\"}' \"{$base}/tasks/ID/notes\"\n";
		$howto .= "Allowed statuses for the agent: ai_queued, ai_working, needs_review. Only a human marks a task resolved.\n";
		echo '<textarea readonly rows="13" class="large-text code" id="fbubble-howto">' . esc_textarea( $howto ) . '</textarea>';
		echo '<p><button type="button" class="button fbubble-copy" data-target="fbubble-howto">' . esc_html__( 'Copy instructions', 'altima-feedback-bubble' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'If your host strips the Authorization header, send the key as X-Feedback-Bubble-Key instead.', 'altima-feedback-bubble' ) . '</p>';

		echo '<h3>' . esc_html__( 'Option B — Push (webhook)', 'altima-feedback-bubble' ) . '</h3>';
		echo '<p>' . esc_html__( 'Every time you send a task to AI, Altima Feedback Bubble POSTs it as JSON to your webhook (n8n, Zapier, Make, a CI job, or your own server). The body is signed: verify the X-Feedback-Bubble-Signature header (sha256 HMAC of the raw body with your webhook secret).', 'altima-feedback-bubble' ) . '</p>';
		$hook = Feedback_Bubble_Settings::get( 'ai_webhook_url' );
		if ( $hook ) {
			/* translators: %s: URL. */
			echo '<p>' . esc_html( sprintf( __( 'Webhook: %s', 'altima-feedback-bubble' ), $hook ) ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'feedback_bubble_test_webhook' );
			echo '<input type="hidden" name="action" value="feedback_bubble_test_webhook" />';
			submit_button( __( 'Send test event', 'altima-feedback-bubble' ), 'secondary', 'submit', false );
			echo '</form>';
		} else {
			echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=altima-feedback-bubble-settings#ai' ) ) . '">' . esc_html__( 'Add a webhook URL', 'altima-feedback-bubble' ) . '</a></p>';
		}

		echo '<h3>' . esc_html__( 'Option C — By hand', 'altima-feedback-bubble' ) . '</h3>';
		echo '<p>' . esc_html__( 'Every report has “Copy brief” and “Download .md” buttons. Paste the brief into any AI chat or give the file to a developer.', 'altima-feedback-bubble' ) . '</p>';
		echo '</div>';

		echo '</div><div class="fbubble-side">';
		echo '<div class="fbubble-box"><h2>' . esc_html__( 'How the workflow runs', 'altima-feedback-bubble' ) . '</h2><ol class="fbubble-steps">';
		echo '<li>' . esc_html__( 'A tester sends a report from the bubble.', 'altima-feedback-bubble' ) . '</li>';
		echo '<li>' . esc_html__( 'You triage it, add notes, and click “Send to AI agent” (or drag it to “With AI” on the board).', 'altima-feedback-bubble' ) . '</li>';
		echo '<li>' . esc_html__( 'The agent claims the task (status: AI working) and fixes the code.', 'altima-feedback-bubble' ) . '</li>';
		echo '<li>' . esc_html__( 'It posts what it changed and sets “Needs review”. You get an email.', 'altima-feedback-bubble' ) . '</li>';
		echo '<li>' . esc_html__( 'You check the fix, reply to the reporter, and mark it Resolved — they are notified.', 'altima-feedback-bubble' ) . '</li>';
		echo '</ol></div>';
		echo '<div class="fbubble-box"><h2>' . esc_html__( 'Privacy', 'altima-feedback-bubble' ) . '</h2><p>' . esc_html__( 'Reports are only sent to an AI agent or webhook if you connect one, and only to Akismet or Cloudflare Turnstile if you turn those spam checks on. Tasks sent to an agent include the report, page URL, browser details, console errors, the reporter’s name and role (never their email), your notes, and signed links to the screenshot and recording that expire after 7 days.', 'altima-feedback-bubble' ) . '</p></div>';
		echo '</div></div></div>';
	}

	/* ------------------------------------------------------------------
	 * Settings
	 * ---------------------------------------------------------------- */

	/**
	 * Register the option.
	 */
	public static function register_settings() {
		register_setting(
			'altima-feedback-bubble',
			Feedback_Bubble_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'Feedback_Bubble_Settings', 'sanitize' ),
			)
		);
	}

	/**
	 * Settings field helpers.
	 *
	 * @param string $key   Key.
	 * @param string $label Label.
	 * @param string $help  Help text.
	 */
	private static function f_check( $key, $label, $help = '' ) {
		$name = Feedback_Bubble_Settings::OPTION . '[' . $key . ']';
		echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" ' . checked( 1, (int) Feedback_Bubble_Settings::get( $key ), false ) . ' /> ' . esc_html( $label ) . '</label>';
		if ( $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '<br />';
	}

	/**
	 * Text input.
	 *
	 * @param string $key   Key.
	 * @param string $type  Input type.
	 * @param string $class CSS class.
	 * @param string $help  Help.
	 * @param array  $attrs Extra attributes.
	 */
	private static function f_input( $key, $type = 'text', $class = 'regular-text', $help = '', $attrs = array() ) {
		$name  = Feedback_Bubble_Settings::OPTION . '[' . $key . ']';
		$extra = '';
		foreach ( $attrs as $k => $v ) {
			$extra .= ' ' . esc_attr( $k ) . '="' . esc_attr( $v ) . '"';
		}
		echo '<input type="' . esc_attr( $type ) . '" class="' . esc_attr( $class ) . '" id="fbubble-' . esc_attr( $key ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) Feedback_Bubble_Settings::get( $key ) ) . '"' . $extra . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $extra escaped above.
		if ( $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
	}

	/**
	 * Select.
	 *
	 * @param string $key     Key.
	 * @param array  $options Options.
	 */
	private static function f_select( $key, $options ) {
		$name = Feedback_Bubble_Settings::OPTION . '[' . $key . ']';
		echo '<select id="fbubble-' . esc_attr( $key ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( $options as $v => $l ) {
			echo '<option value="' . esc_attr( $v ) . '"' . selected( (string) Feedback_Bubble_Settings::get( $key ), (string) $v, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Settings page (all tabs in one form so saving never drops other tabs).
	 */
	public static function page_settings() {
		$s       = Feedback_Bubble_Settings::all();
		$opt     = Feedback_Bubble_Settings::OPTION;
		$limit   = size_format( wp_max_upload_size() );
		$tabs    = array(
			'general'  => __( 'General', 'altima-feedback-bubble' ),
			'widget'   => __( 'Bubble', 'altima-feedback-bubble' ),
			'capture'  => __( 'Screenshots & video', 'altima-feedback-bubble' ),
			'notify'   => __( 'Notifications', 'altima-feedback-bubble' ),
			'ai'       => __( 'AI hand-off', 'altima-feedback-bubble' ),
			'spam'     => __( 'Spam protection', 'altima-feedback-bubble' ),
			'advanced' => __( 'Advanced', 'altima-feedback-bubble' ),
		);

		echo '<div class="wrap fbubble-wrap"><h1>' . esc_html__( 'Feedback settings', 'altima-feedback-bubble' ) . '</h1>';
		settings_errors();
		echo '<nav class="nav-tab-wrapper fbubble-tabs">';
		foreach ( $tabs as $k => $label ) {
			echo '<a href="#' . esc_attr( $k ) . '" class="nav-tab" data-tab="' . esc_attr( $k ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav><form method="post" action="options.php">';
		settings_fields( 'altima-feedback-bubble' );

		// General.
		echo '<div class="fbubble-tab-panel" data-panel="general"><table class="form-table" role="presentation">';
		echo '<tr><th>' . esc_html__( 'Feedback bubble', 'altima-feedback-bubble' ) . '</th><td>';
		self::f_check( 'enabled', __( 'Show the feedback bubble', 'altima-feedback-bubble' ), __( 'Turn this on while the site is being built or tested, and off when you no longer want feedback.', 'altima-feedback-bubble' ) );
		echo '</td></tr>';
		echo '<tr><th><label for="fbubble-language">' . esc_html__( 'Language', 'altima-feedback-bubble' ) . '</label></th><td>';
		self::f_select(
			'language',
			array_merge(
				array( '' => __( 'Same as WordPress (site language, or your profile language in wp-admin)', 'altima-feedback-bubble' ) ),
				Feedback_Bubble_I18n::languages()
			)
		);
		echo '<p class="description">' . esc_html__( 'Language of the bubble, these admin screens and the emails. Pick a language to use it even if WordPress itself is set to another one.', 'altima-feedback-bubble' ) . '</p>';
		echo '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Who can send feedback', 'altima-feedback-bubble' ) . '</th><td>';
		self::f_select(
			'audience',
			array(
				'roles'     => __( 'Only users with the roles below', 'altima-feedback-bubble' ),
				'logged_in' => __( 'Any logged-in user', 'altima-feedback-bubble' ),
				'everyone'  => __( 'Everyone, including visitors', 'altima-feedback-bubble' ),
			)
		);
		echo '<fieldset class="fbubble-roles"><legend class="screen-reader-text">' . esc_html__( 'Roles', 'altima-feedback-bubble' ) . '</legend>';
		foreach ( wp_roles()->get_names() as $role => $name ) {
			echo '<label><input type="checkbox" name="' . esc_attr( $opt ) . '[roles][]" value="' . esc_attr( $role ) . '" ' . checked( in_array( $role, (array) $s['roles'], true ), true, false ) . ' /> ' . esc_html( translate_user_role( $name ) ) . '</label> ';
		}
		echo '<p class="description">' . esc_html__( 'Tip: create a “Tester” user for your client and tick their role here.', 'altima-feedback-bubble' ) . '</p></fieldset>';
		echo '</td></tr>';
		echo '<tr><th><label for="fbubble-types">' . esc_html__( 'Report types', 'altima-feedback-bubble' ) . '</label></th><td>';
		echo '<textarea id="fbubble-types" name="' . esc_attr( $opt ) . '[types]" rows="7" class="large-text code">' . esc_textarea( $s['types'] ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'One per line as key|Label, e.g. "bug|Bug" or "seo|SEO issue". The first one is selected by default. Reports of type "bug" can be auto-queued for AI.', 'altima-feedback-bubble' ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Priority', 'altima-feedback-bubble' ) . '</th><td>';
		self::f_check( 'show_priority', __( 'Let reporters choose a priority', 'altima-feedback-bubble' ) );
		echo '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Visitor email', 'altima-feedback-bubble' ) . '</th><td>';
		self::f_select(
			'guest_email',
			array(
				'required' => __( 'Ask for name and email (email required)', 'altima-feedback-bubble' ),
				'optional' => __( 'Ask for name and email (optional)', 'altima-feedback-bubble' ),
				'hidden'   => __( 'Do not ask', 'altima-feedback-bubble' ),
			)
		);
		echo '<p class="description">' . esc_html__( 'Applies to visitors who are not logged in. Logged-in users are identified automatically.', 'altima-feedback-bubble' ) . '</p></td></tr>';
		echo '</table></div>';

		// Widget.
		echo '<div class="fbubble-tab-panel" data-panel="widget"><table class="form-table" role="presentation">';
		echo '<tr><th><label for="fbubble-bubble_color">' . esc_html__( 'Colour', 'altima-feedback-bubble' ) . '</label></th><td>';
		self::f_input( 'bubble_color', 'text', 'fbubble-color', '', array( 'data-default-color' => '#2563eb' ) );
		echo '</td></tr>';
		echo '<tr><th><label for="fbubble-bubble_label">' . esc_html__( 'Label', 'altima-feedback-bubble' ) . '</label></th><td>';
		self::f_input( 'bubble_label', 'text', 'regular-text', __( 'Shown next to the icon. Leave empty for an icon-only bubble.', 'altima-feedback-bubble' ) );
		echo '</td></tr>';
		echo '<tr><th><label for="fbubble-position">' . esc_html__( 'Starting position', 'altima-feedback-bubble' ) . '</label></th><td>';
		self::f_select(
			'position',
			array(
				'bottom-right' => __( 'Bottom right', 'altima-feedback-bubble' ),
				'bottom-left'  => __( 'Bottom left', 'altima-feedback-bubble' ),
				'middle-right' => __( 'Middle right', 'altima-feedback-bubble' ),
				'middle-left'  => __( 'Middle left', 'altima-feedback-bubble' ),
			)
		);
		echo '<p class="description">' . esc_html__( 'Each person can drag the bubble anywhere; their position is remembered in their browser.', 'altima-feedback-bubble' ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Admin area', 'altima-feedback-bubble' ) . '</th><td>';
		self::f_check( 'show_in_admin', __( 'Also show the bubble inside wp-admin', 'altima-feedback-bubble' ), __( 'Useful when testing plugin settings screens.', 'altima-feedback-bubble' ) );
		echo '</td></tr></table></div>';

		// Capture.
		echo '<div class="fbubble-tab-panel" data-panel="capture"><table class="form-table" role="presentation">';
		echo '<tr><th>' . esc_html__( 'Attachments', 'altima-feedback-bubble' ) . '</th><td>';
		self::f_check( 'allow_screenshot', __( 'Screenshot of the page, with drawing tools', 'altima-feedback-bubble' ) );
		self::f_check( 'auto_screenshot', __( 'Take the screenshot automatically when the bubble is opened', 'altima-feedback-bubble' ), __( 'The visible part of the page is captured in the browser, without a permission prompt, also on phones. Password fields are left blank. Nothing is sent unless the reporter sends the report, and they can remove the screenshot.', 'altima-feedback-bubble' ) );
		self::f_check( 'allow_video', __( 'Screen recording (video)', 'altima-feedback-bubble' ) );
		self::f_check( 'allow_audio', __( 'Offer to include the microphone in recordings', 'altima-feedback-bubble' ) );
		self::f_check( 'allow_upload', __( 'Upload an image file (fallback for phones and older browsers)', 'altima-feedback-bubble' ) );
		self::f_check( 'allow_element_pick', __( '“Point at element” — reporter clicks the broken part of the page', 'altima-feedback-bubble' ) );
		self::f_check( 'capture_console', __( 'Attach JavaScript console errors from the page', 'altima-feedback-bubble' ) );
		echo '<p class="description">' . esc_html__( 'Screenshots and recordings use the browser’s built-in screen capture (Chrome, Edge, Firefox, Safari on desktop). The browser asks the reporter for permission each time.', 'altima-feedback-bubble' ) . '</p>';
		echo '</td></tr>';
		echo '<tr><th><label for="fbubble-max_video_seconds">' . esc_html__( 'Longest recording', 'altima-feedback-bubble' ) . '</label></th><td>';
		self::f_input( 'max_video_seconds', 'number', 'small-text', '', array( 'min' => 5, 'max' => 900 ) );
		echo ' ' . esc_html__( 'seconds', 'altima-feedback-bubble' ) . '</td></tr>';
		echo '<tr><th><label for="fbubble-max_upload_mb">' . esc_html__( 'Largest attachment', 'altima-feedback-bubble' ) . '</label></th><td>';
		self::f_input( 'max_upload_mb', 'number', 'small-text', '', array( 'min' => 1, 'max' => 1024 ) );
		/* translators: %s: server upload limit. */
		echo ' MB<p class="description">' . esc_html( sprintf( __( 'Your server accepts uploads up to %s; larger files will fail no matter what you set here.', 'altima-feedback-bubble' ), $limit ) ) . '</p></td></tr>';
		echo '</table></div>';

		// Notifications.
		echo '<div class="fbubble-tab-panel" data-panel="notify"><table class="form-table" role="presentation">';
		echo '<tr><th><label for="fbubble-notify_emails">' . esc_html__( 'Send notifications to', 'altima-feedback-bubble' ) . '</label></th><td>';
		/* translators: %s: admin email. */
		self::f_input( 'notify_emails', 'text', 'large-text', sprintf( __( 'Comma-separated. Empty = the site admin email (%s).', 'altima-feedback-bubble' ), get_option( 'admin_email' ) ) );
		echo '</td></tr><tr><th>' . esc_html__( 'Emails', 'altima-feedback-bubble' ) . '</th><td>';
		self::f_check( 'notify_new', __( 'Email the team about new reports, reporter replies and AI agent updates', 'altima-feedback-bubble' ) );
		self::f_check( 'notify_attach', __( 'Show the screenshot inside the emails to your team', 'altima-feedback-bubble' ), __( 'Team emails show the screenshot itself and every detail of the report: description, page, browser and device, the element picked, all console errors, the full crash details, the whole conversation and what the AI agent proposes. The screen-recording link opens only for logged-in team members.', 'altima-feedback-bubble' ) );
		self::f_check( 'notify_reporter', __( 'Email reporters when you reply or mark their report resolved', 'altima-feedback-bubble' ) );
		echo '</td></tr></table></div>';

		// AI.
		echo '<div class="fbubble-tab-panel" data-panel="ai"><table class="form-table" role="presentation">';
		echo '<tr><th><label for="fbubble-ai_webhook_url">' . esc_html__( 'Webhook URL', 'altima-feedback-bubble' ) . '</label></th><td>';
		self::f_input( 'ai_webhook_url', 'url', 'large-text', __( 'Optional. Tasks you send to AI are POSTed here as JSON (n8n, Zapier, Make, GitHub Actions dispatch relay, your own agent server).', 'altima-feedback-bubble' ), array( 'placeholder' => 'https://' ) );
		echo '</td></tr>';
		echo '<tr><th><label for="fbubble-ai_webhook_secret">' . esc_html__( 'Webhook secret', 'altima-feedback-bubble' ) . '</label></th><td>';
		// 1.1.1 (security): masked like a password (it was shown in clear text); "Show" reveals it to copy it into the receiver.
		echo '<input type="password" id="fbubble-ai_webhook_secret" name="' . esc_attr( $opt ) . '[ai_webhook_secret]" value="' . esc_attr( $s['ai_webhook_secret'] ) . '" class="regular-text code" autocomplete="new-password" /> ';
		echo '<button type="button" class="button" onclick="var f=document.getElementById(\'fbubble-ai_webhook_secret\');var show=f.type===\'password\';f.type=show?\'text\':\'password\';this.textContent=show?' . esc_attr( wp_json_encode( __( 'Hide', 'altima-feedback-bubble' ) ) ) . ':' . esc_attr( wp_json_encode( __( 'Show', 'altima-feedback-bubble' ) ) ) . ';">' . esc_html__( 'Show', 'altima-feedback-bubble' ) . '</button>';
		echo '<p class="description">' . esc_html__( 'Used to sign each request (X-Feedback-Bubble-Signature: sha256=HMAC). Clear the field and save to keep the current one; type a new value to change it.', 'altima-feedback-bubble' ) . '</p>';
		echo '</td></tr>';
		echo '<tr><th><label for="fbubble-ai_trigger_url">' . esc_html__( '“Start now” URL', 'altima-feedback-bubble' ) . '</label></th><td>';
		self::f_input( 'ai_trigger_url', 'url', 'large-text', __( 'Optional. If your agent runs on a schedule, give the URL that starts a run, e.g. a Claude Code routine’s API trigger, a GitHub Actions or n8n/Zapier webhook, or your own agent server. Reports then get a “Send and start the agent now” button.', 'altima-feedback-bubble' ), array( 'placeholder' => 'https://' ) );
		echo '<p class="description">' . esc_html__( 'Claude Code routine: in claude.ai/code/routines, edit the routine, add an API trigger, and paste its URL here and its token below. The plugin sends the task as text with the headers Claude needs.', 'altima-feedback-bubble' ) . '</p>';
		echo '</td></tr>';
		echo '<tr><th><label for="fbubble-ai_trigger_token">' . esc_html__( 'Access token', 'altima-feedback-bubble' ) . '</label></th><td>';
		echo '<input type="password" id="fbubble-ai_trigger_token" name="' . esc_attr( $opt ) . '[ai_trigger_token]" value="" class="regular-text code" autocomplete="new-password" placeholder="' . esc_attr( $s['ai_trigger_token'] ? __( 'Saved — type a new one to change it', 'altima-feedback-bubble' ) : '' ) . '" />';
		if ( $s['ai_trigger_token'] ) {
			echo ' <label><input type="checkbox" name="' . esc_attr( $opt ) . '[ai_trigger_token_clear]" value="1" /> ' . esc_html__( 'Remove', 'altima-feedback-bubble' ) . '</label>';
		}
		echo '<p class="description">' . esc_html__( 'Optional. Sent as “Authorization: Bearer …”. It is stored in the database and never shown again.', 'altima-feedback-bubble' ) . '</p></td></tr>';
		echo '<tr><th><label for="fbubble-ai_trigger_format">' . esc_html__( 'What to send', 'altima-feedback-bubble' ) . '</label></th><td>';
		self::f_select(
			'ai_trigger_format',
			array(
				'json' => __( 'The task as JSON (webhooks, n8n, Zapier, your own server)', 'altima-feedback-bubble' ),
				'text' => __( 'A text prompt {"text": …} (Claude Code routines and other AI run triggers)', 'altima-feedback-bubble' ),
			)
		);
		echo '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Start right away', 'altima-feedback-bubble' ) . '</th><td>';
		self::f_check( 'ai_trigger_auto', __( 'Always start the agent at once when a task is sent to AI, also for automatic hand-off', 'altima-feedback-bubble' ) );
		echo '</td></tr>';
		echo '<tr><th><label for="fbubble-ai_auto_queue">' . esc_html__( 'Automatic hand-off', 'altima-feedback-bubble' ) . '</label></th><td>';
		self::f_select(
			'ai_auto_queue',
			array(
				''    => __( 'Off — I decide what goes to AI', 'altima-feedback-bubble' ),
				'bug' => __( 'Queue every new “bug” report for AI', 'altima-feedback-bubble' ),
				'all' => __( 'Queue every new report for AI', 'altima-feedback-bubble' ),
			)
		);
		echo '</td></tr>';
		echo '<tr><th><label for="fbubble-ai_instructions">' . esc_html__( 'Standing instructions', 'altima-feedback-bubble' ) . '</label></th><td>';
		echo '<textarea id="fbubble-ai_instructions" name="' . esc_attr( $opt ) . '[ai_instructions]" rows="6" class="large-text">' . esc_textarea( $s['ai_instructions'] ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'Added to every task brief. Tell the agent where the code lives and your rules, e.g. "Theme code is in wp-content/themes/my-child. Never edit plugins from wordpress.org. Commit to a branch named fix/feedback-ID."', 'altima-feedback-bubble' ) . '</p>';
		echo '</td></tr></table>';
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=altima-feedback-bubble-ai' ) ) . '">' . esc_html__( 'Agent keys and setup instructions →', 'altima-feedback-bubble' ) . '</a></p></div>';

		// Spam protection.
		$opt_name = Feedback_Bubble_Settings::OPTION;
		echo '<div class="fbubble-tab-panel" data-panel="spam">';
		echo '<p class="description">' . esc_html__( 'These checks apply to visitors who are not logged in. Logged-in users are trusted. Reports caught as spam are kept under the Spam view in the inbox: nobody is emailed and they are never sent to AI.', 'altima-feedback-bubble' ) . '</p>';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th>' . esc_html__( 'Bots', 'altima-feedback-bubble' ) . '</th><td>';
		self::f_check( 'spam_time_trap', __( 'Ignore reports sent faster than a person could fill in the form', 'altima-feedback-bubble' ) );
		echo '<label for="fbubble-spam_min_seconds">' . esc_html__( 'Minimum seconds', 'altima-feedback-bubble' ) . '</label> ';
		self::f_input( 'spam_min_seconds', 'number', 'small-text', '', array( 'min' => 1, 'max' => 60 ) );
		echo '<p class="description">' . esc_html__( 'A hidden trap field also catches bots that fill in every field.', 'altima-feedback-bubble' ) . '</p></td></tr>';
		echo '<tr><th><label for="fbubble-spam_daily_limit">' . esc_html__( 'Reports per visitor per day', 'altima-feedback-bubble' ) . '</label></th><td>';
		self::f_input( 'spam_daily_limit', 'number', 'small-text', __( '0 = no daily limit. There is always a short-term limit of 8 reports per 15 minutes.', 'altima-feedback-bubble' ), array( 'min' => 0, 'max' => 1000 ) );
		echo '</td></tr>';
		echo '<tr><th><label for="fbubble-spam_max_links">' . esc_html__( 'Most links allowed', 'altima-feedback-bubble' ) . '</label></th><td>';
		self::f_input( 'spam_max_links', 'number', 'small-text', __( 'Reports with more links than this go to Spam. 0 = no limit.', 'altima-feedback-bubble' ), array( 'min' => 0, 'max' => 100 ) );
		echo '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Spam filters', 'altima-feedback-bubble' ) . '</th><td>';
		self::f_check( 'spam_disallowed', __( 'Use the words in Settings → Discussion → Disallowed Comment Keys', 'altima-feedback-bubble' ) );
		self::f_check( 'spam_akismet', __( 'Check visitor reports with Akismet', 'altima-feedback-bubble' ), __( 'Off by default. When on, the text, name, email, IP address and browser of each visitor report are sent to Akismet (Automattic) to check for spam.', 'altima-feedback-bubble' ) );
		echo '<p class="description">' . ( Feedback_Bubble_Spam::akismet_available() ? esc_html__( 'Akismet is active and connected.', 'altima-feedback-bubble' ) : esc_html__( 'Akismet is not active or not connected, so this check is skipped.', 'altima-feedback-bubble' ) ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Visitor attachments', 'altima-feedback-bubble' ) . '</th><td>';
		self::f_check( 'guest_uploads', __( 'Visitors may attach screenshots, recordings and images', 'altima-feedback-bubble' ), __( 'Turn off to keep attachments for logged-in testers only.', 'altima-feedback-bubble' ) );
		echo '</td></tr>';
		echo '<tr><th><label for="fbubble-captcha">' . esc_html__( 'Security check', 'altima-feedback-bubble' ) . '</label></th><td>';
		self::f_select(
			'captcha',
			array(
				''          => __( 'Off', 'altima-feedback-bubble' ),
				'turnstile' => __( 'Cloudflare Turnstile', 'altima-feedback-bubble' ),
			)
		);
		echo '<p class="description">' . esc_html__( 'Free and privacy-friendly; most visitors never see a puzzle. Create a widget in your Cloudflare account under Turnstile and paste its keys here. Only shown to visitors who are not logged in.', 'altima-feedback-bubble' ) . '</p>';
		echo '<p><label for="fbubble-turnstile_site_key">' . esc_html__( 'Site key', 'altima-feedback-bubble' ) . '</label><br />';
		self::f_input( 'turnstile_site_key', 'text', 'regular-text code' );
		echo '</p><p><label for="fbubble-turnstile_secret">' . esc_html__( 'Secret key', 'altima-feedback-bubble' ) . '</label><br />';
		echo '<input type="password" class="regular-text code" id="fbubble-turnstile_secret" name="' . esc_attr( $opt_name ) . '[turnstile_secret]" value="" autocomplete="off" placeholder="' . esc_attr( Feedback_Bubble_Settings::get( 'turnstile_secret' ) ? __( 'Saved — leave empty to keep it', 'altima-feedback-bubble' ) : '' ) . '" /></p>';
		echo '</td></tr>';
		echo '<tr><th><label for="fbubble-blocked_emails">' . esc_html__( 'Blocked senders', 'altima-feedback-bubble' ) . '</label></th><td>';
		echo '<textarea id="fbubble-blocked_emails" name="' . esc_attr( $opt_name ) . '[blocked_emails]" rows="4" class="large-text code">' . esc_textarea( (string) Feedback_Bubble_Settings::get( 'blocked_emails' ) ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'One email address per line, or @domain.com to block a whole domain. Reports from these senders are silently ignored.', 'altima-feedback-bubble' ) . '</p>';
		$ip_count = count( Feedback_Bubble_Spam::blocked_ips() );
		/* translators: %d: number of blocked visitors. */
		echo '<p>' . esc_html( sprintf( _n( '%d visitor is blocked by their (hashed) IP address.', '%d visitors are blocked by their (hashed) IP address.', $ip_count, 'altima-feedback-bubble' ), $ip_count ) ) . '</p>';
		if ( $ip_count ) {
			echo '<label><input type="checkbox" name="' . esc_attr( $opt_name ) . '[unblock_all_ips]" value="1" /> ' . esc_html__( 'Unblock all of them when I save', 'altima-feedback-bubble' ) . '</label>';
		}
		echo '</td></tr></table></div>';

		// Advanced.
		echo '<div class="fbubble-tab-panel" data-panel="advanced"><table class="form-table" role="presentation">';
		echo '<tr><th>' . esc_html__( 'Uninstall', 'altima-feedback-bubble' ) . '</th><td>';
		self::f_check( 'delete_on_uninstall', __( 'Delete all reports, attachments and settings when the plugin is deleted', 'altima-feedback-bubble' ) );
		echo '</td></tr></table></div>';

		submit_button();
		echo '</form></div>';
	}
}
