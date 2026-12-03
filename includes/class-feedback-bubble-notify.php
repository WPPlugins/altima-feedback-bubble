<?php
/**
 * Email notifications.
 *
 * Emails are sent as simple HTML (with a plain-text part) so the team gets everything needed to
 * understand a report, or an AI agent's proposed fix, without opening wp-admin first.
 *
 * @package AltimaFeedbackBubble
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notifications.
 */
class Feedback_Bubble_Notify {

	/**
	 * Plain-text version of the email being sent.
	 *
	 * @var string
	 */
	private static $alt_body = '';

	/**
	 * Images embedded in the email being sent: content ID => file path.
	 *
	 * @var array
	 */
	private static $inline = array();

	/**
	 * Hooks.
	 */
	public static function init() {
		// After the AI auto-queue (priority 30), so the email shows the final status.
		add_action( 'feedback_bubble_report_created', array( __CLASS__, 'on_report_created' ), 40 );
		add_action( 'feedback_bubble_message_added', array( __CLASS__, 'on_message_added' ), 20, 4 );
		add_action( 'feedback_bubble_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 3 );
		add_action( 'feedback_bubble_crash_regressed', array( __CLASS__, 'on_crash_regressed' ), 20 );
		add_action( 'feedback_bubble_agent_update', array( __CLASS__, 'on_agent_update' ), 20, 5 );
	}

	/**
	 * Admin recipients.
	 *
	 * @return array
	 */
	public static function admin_recipients() {
		$list = array_filter( array_map( 'trim', explode( ',', (string) Feedback_Bubble_Settings::get( 'notify_emails' ) ) ), 'is_email' );
		if ( empty( $list ) ) {
			$list = array( get_option( 'admin_email' ) );
		}
		return apply_filters( 'feedback_bubble_admin_recipients', $list );
	}

	/**
	 * Whether the reporter's email address is known to be theirs.
	 *
	 * @param object $report Report.
	 * @return bool
	 */
	public static function verified_reporter( $report ) {
		// 1.1.1 (security): a visitor's typed-in email address is not verified. Emails to it carry only the team's
		// own words, never the report's title, text or link, so the site cannot be used to send someone else's
		// message to any address. Signed-in users (their account address) and app reports (sent with an app key) count as verified.
		return ! empty( $report->user_id ) || 'app' === (string) $report->source;
	}

	/**
	 * Email address of the reporter, if known.
	 *
	 * @param object $report Report.
	 * @return string
	 */
	public static function reporter_email( $report ) {
		if ( $report->reporter_email && is_email( $report->reporter_email ) ) {
			return $report->reporter_email;
		}
		if ( $report->user_id ) {
			$u = get_userdata( (int) $report->user_id );
			if ( $u ) {
				return $u->user_email;
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------
	 * Events
	 * ------------------------------------------------------------------ */

	/**
	 * New report → team.
	 *
	 * @param int $id Report ID.
	 */
	public static function on_report_created( $id ) {
		if ( ! Feedback_Bubble_Settings::get( 'notify_new' ) ) {
			return;
		}
		$r = Feedback_Bubble_DB::get_report( $id );
		if ( ! $r || 'spam' === $r->status ) {
			return;
		}
		/* translators: 1: report type, 2: title. */
		$subject = sprintf( __( 'New %1$s: %2$s', 'altima-feedback-bubble' ), Feedback_Bubble_Settings::type_label( $r->type ), $r->title );
		/* translators: %s: name or email of the reporter. */
		$lead = sprintf( __( '%s sent a new report.', 'altima-feedback-bubble' ), self::reporter_label( $r ) );
		self::send_report_email( $r, $subject, $lead, '' );
	}

	/**
	 * A crash that was fixed came back → team.
	 *
	 * @param int $id Report ID.
	 */
	public static function on_crash_regressed( $id ) {
		if ( ! Feedback_Bubble_Settings::get( 'notify_new' ) ) {
			return;
		}
		$r = Feedback_Bubble_DB::get_report( $id );
		if ( ! $r ) {
			return;
		}
		/* translators: %s: report title. */
		$subject = sprintf( __( 'Crash is back: %s', 'altima-feedback-bubble' ), $r->title );
		$lead    = __( 'This crash was marked fixed, but the app reported it again, so the report was reopened.', 'altima-feedback-bubble' );
		self::send_report_email( $r, $subject, $lead, '' );
	}

	/**
	 * New message → the other side.
	 *
	 * @param int    $message_id  Message ID.
	 * @param int    $report_id   Report ID.
	 * @param string $author_type Author type.
	 * @param array  $row         Message row.
	 */
	public static function on_message_added( $message_id, $report_id, $author_type, $row ) {
		$r = Feedback_Bubble_DB::get_report( $report_id );
		if ( ! $r || 'spam' === $r->status ) {
			return;
		}
		if ( 'admin' === $author_type && empty( $row['is_internal'] ) && Feedback_Bubble_Settings::get( 'notify_reporter' ) ) {
			$to = self::reporter_email( $r );
			if ( ! $to ) {
				return;
			}
			$verified = self::verified_reporter( $r );
			$subject  = $verified
				/* translators: %s: report title. */
				? sprintf( __( 'Reply to your feedback: %s', 'altima-feedback-bubble' ), $r->title )
				/* translators: %d: report number. */
				: sprintf( __( 'Reply to your feedback #%d', 'altima-feedback-bubble' ), (int) $r->id );
			$html     = self::p( __( 'You have a reply to the feedback you sent.', 'altima-feedback-bubble' ) );
			$html    .= self::quote( self::format_text( $row['body'] ), $row['author_name'] );
			if ( $verified ) {
				$html .= self::reporter_summary( $r );
				$html .= self::buttons( '' !== (string) $r->page_url ? array( __( 'Open the page', 'altima-feedback-bubble' ) => $r->page_url ) : array() );
			}
			$html   .= self::muted( __( 'You can answer by replying in the feedback bubble on the site.', 'altima-feedback-bubble' ) );
			self::send( $to, $subject, self::layout( $subject, $html ) );
		} elseif ( 'reporter' === $author_type && Feedback_Bubble_Settings::get( 'notify_new' ) ) {
			/* translators: %s: report title. */
			$subject = sprintf( __( 'Reporter replied: %s', 'altima-feedback-bubble' ), $r->title );
			/* translators: %s: name or email of the reporter. */
			$lead = sprintf( __( '%s answered on this report.', 'altima-feedback-bubble' ), self::reporter_label( $r ) );
			self::send_report_email( $r, $subject, $lead, self::quote( self::format_text( $row['body'] ), self::reporter_label( $r ) ) );
		}
		// AI agent messages are sent by on_agent_update(), once per agent call, with the new status.
	}

	/**
	 * The AI agent posted progress or a result → team.
	 *
	 * @param int    $report_id  Report ID.
	 * @param string $message    Agent message (may be empty).
	 * @param string $old_status Status before.
	 * @param string $new_status Status after.
	 * @param string $agent      Agent name.
	 */
	public static function on_agent_update( $report_id, $message, $old_status, $new_status, $agent ) {
		if ( ! Feedback_Bubble_Settings::get( 'notify_new' ) ) {
			return;
		}
		$r = Feedback_Bubble_DB::get_report( $report_id );
		if ( ! $r ) {
			return;
		}
		$agent = '' !== (string) $agent ? $agent : __( 'AI agent', 'altima-feedback-bubble' );
		if ( 'ready_to_ship' === $new_status ) {
			/* translators: %s: report title. */
			$subject = sprintf( __( 'Merged, ready to ship: %s', 'altima-feedback-bubble' ), $r->title );
			/* translators: %s: agent name. */
			$lead = sprintf( __( '%s merged the approved fix. Ship it as described below, then mark the report resolved.', 'altima-feedback-bubble' ), $agent );
		} elseif ( 'needs_review' === $new_status ) {
			/* translators: %s: report title. */
			$subject = sprintf( __( 'Fix ready for review: %s', 'altima-feedback-bubble' ), $r->title );
			/* translators: %s: agent name. */
			$lead = sprintf( __( '%s says the work is done. Check the proposed solution below, test it, and mark the report resolved when you are happy with it.', 'altima-feedback-bubble' ), $agent );
		} elseif ( 'ai_working' === $new_status && $old_status !== $new_status ) {
			/* translators: %s: report title. */
			$subject = sprintf( __( 'AI agent started: %s', 'altima-feedback-bubble' ), $r->title );
			/* translators: %s: agent name. */
			$lead = sprintf( __( '%s is working on this report.', 'altima-feedback-bubble' ), $agent );
		} else {
			/* translators: %s: report title. */
			$subject = sprintf( __( 'AI agent update: %s', 'altima-feedback-bubble' ), $r->title );
			/* translators: %s: agent name. */
			$lead = sprintf( __( '%s posted an update.', 'altima-feedback-bubble' ), $agent );
		}

		$block = '';
		if ( '' !== trim( (string) $message ) ) {
			$title  = 'needs_review' === $new_status ? __( 'Proposed solution', 'altima-feedback-bubble' ) : __( 'Message from the agent', 'altima-feedback-bubble' );
			$block .= self::h( $title ) . self::quote( self::format_text( $message ), $agent, '#7c3aed' );
		}
		if ( $old_status !== $new_status && '' !== (string) $new_status ) {
			/* translators: 1: old status, 2: new status. */
			$block .= self::p( sprintf( __( 'Status: %1$s → %2$s', 'altima-feedback-bubble' ), Feedback_Bubble_Settings::status_label( $old_status ), Feedback_Bubble_Settings::status_label( $new_status ) ) );
		}
		if ( $r->ai_sent_at ) {
			/* translators: %s: how long ago, e.g. "2 hours". */
			$block .= self::muted( sprintf( __( 'Sent to the AI agent %s ago.', 'altima-feedback-bubble' ), human_time_diff( strtotime( $r->ai_sent_at . ' UTC' ), time() ) ) );
		}
		$block .= self::h( __( 'Original report', 'altima-feedback-bubble' ) );
		self::send_report_email( $r, $subject, $lead, $block );
	}

	/**
	 * Resolved → reporter.
	 *
	 * @param int    $report_id Report ID.
	 * @param string $old       Old status.
	 * @param string $new       New status.
	 */
	public static function on_status_changed( $report_id, $old, $new ) {
		if ( 'resolved' !== $new || ! Feedback_Bubble_Settings::get( 'notify_reporter' ) ) {
			return;
		}
		$r = Feedback_Bubble_DB::get_report( $report_id );
		if ( ! $r ) {
			return;
		}
		$to = self::reporter_email( $r );
		if ( ! $to ) {
			return;
		}
		$verified = self::verified_reporter( $r );
		$subject  = $verified
			/* translators: %s: report title. */
			? sprintf( __( 'Resolved: %s', 'altima-feedback-bubble' ), $r->title )
			/* translators: %d: report number. */
			: sprintf( __( 'Resolved: your feedback #%d', 'altima-feedback-bubble' ), (int) $r->id );
		$html     = self::p( __( 'Thanks for your feedback. The issue you reported has been marked as resolved.', 'altima-feedback-bubble' ) );

		// The team's latest public reply usually says what was changed.
		$last = null;
		foreach ( Feedback_Bubble_DB::get_messages( $report_id, false ) as $m ) {
			if ( 'admin' === $m->author_type ) {
				$last = $m;
			}
		}
		if ( $last ) {
			$html .= self::h( __( 'Note from the team', 'altima-feedback-bubble' ) ) . self::quote( self::format_text( $last->body ), $last->author_name );
		}
		if ( $verified ) {
			$html .= self::reporter_summary( $r );
			$html .= self::buttons( '' !== (string) $r->page_url ? array( __( 'Check the page', 'altima-feedback-bubble' ) => $r->page_url ) : array() );
		}
		$html .= self::muted( __( 'If it still does not work for you, send a new report from the feedback bubble.', 'altima-feedback-bubble' ) );
		self::send( $to, $subject, self::layout( $subject, $html ) );
	}

	/* ------------------------------------------------------------------
	 * The full report email (team)
	 * ------------------------------------------------------------------ */

	/**
	 * Send the team an email with everything about a report.
	 *
	 * @param object $r       Report.
	 * @param string $subject Subject.
	 * @param string $lead    First sentence.
	 * @param string $before  HTML shown before the report details.
	 */
	private static function send_report_email( $r, $subject, $lead, $before ) {
		$env  = is_array( $r->env ) ? $r->env : array();
		$html = self::p( $lead ) . $before;

		// Badges + title + description.
		$html .= '<p style="margin:0 0 8px">'
			. self::badge( Feedback_Bubble_Settings::type_label( $r->type ), 'crash' === $r->type || 'bug' === $r->type ? '#dc2626' : '#2563eb' )
			. self::badge( self::priority_label( $r->priority ), in_array( $r->priority, array( 'high', 'critical' ), true ) ? '#ea580c' : '#64748b' )
			. self::badge( Feedback_Bubble_Settings::status_label( $r->status ), '#0f766e' )
			. ( (int) $r->occurrences > 1 ? self::badge(
				/* translators: %d: number of times. */
				sprintf( _n( '%d time', '%d times', (int) $r->occurrences, 'altima-feedback-bubble' ), (int) $r->occurrences ),
				'#7c2d12'
			) : '' )
			. '</p>';
		$html .= '<h2 style="margin:0 0 10px;font-size:19px;line-height:1.35;color:#0f172a">#' . (int) $r->id . ' ' . esc_html( $r->title ) . '</h2>';
		if ( '' !== trim( (string) $r->description ) ) {
			$html .= self::quote( self::format_text( $r->description ), '' );
		}

		// The screenshot, shown in the email itself (embedded, so it works without logging in).
		$inline = array();
		$shot   = Feedback_Bubble_Media::path( $r->screenshot );
		if ( $shot && Feedback_Bubble_Settings::get( 'notify_attach' ) && filesize( $shot ) <= 8 * MB_IN_BYTES ) {
			$cid            = 'fbubble-shot-' . (int) $r->id;
			$inline[ $cid ] = $shot;
			$html          .= '<p style="margin:0 0 14px"><a href="' . esc_url( Feedback_Bubble_Media::admin_url( $r->id, 'screenshot' ) ) . '">'
				. '<img src="cid:' . esc_attr( $cid ) . '" alt="' . esc_attr__( 'Screenshot from the reporter', 'altima-feedback-bubble' ) . '" width="592" style="display:block;width:100%;max-width:592px;height:auto;border:1px solid #e2e8f0;border-radius:8px" /></a></p>';
		}

		// Details.
		$rows = array();
		$rows[ __( 'Reported by', 'altima-feedback-bubble' ) ] = esc_html( self::reporter_label( $r ) )
			. ( self::reporter_email( $r ) ? ' &lt;<a href="mailto:' . esc_attr( self::reporter_email( $r ) ) . '">' . esc_html( self::reporter_email( $r ) ) . '</a>&gt;' : '' )
			. ( $r->user_id ? ' ' . esc_html__( '(logged-in user)', 'altima-feedback-bubble' ) : '' );
		$rows[ __( 'When', 'altima-feedback-bubble' ) ] = esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $r->created_at . ' UTC' ) ) );
		$rows[ __( 'Report', 'altima-feedback-bubble' ) ] = '<a href="' . esc_url( Feedback_Bubble_Admin_Links::report( $r->id ) ) . '">#' . (int) $r->id . '</a> · ' . esc_html( Feedback_Bubble_Settings::type_label( $r->type ) ) . ' · ' . esc_html( self::priority_label( $r->priority ) ) . ' · ' . esc_html( Feedback_Bubble_Settings::status_label( $r->status ) );
		if ( ! empty( $r->assigned_to ) ) {
			$assignee = get_userdata( (int) $r->assigned_to );
			if ( $assignee ) {
				$rows[ __( 'Assigned to', 'altima-feedback-bubble' ) ] = esc_html( $assignee->display_name );
			}
		}
		if ( '' !== (string) $r->page_url ) {
			$rows[ __( 'Page', 'altima-feedback-bubble' ) ] = '<a href="' . esc_url( $r->page_url ) . '">' . esc_html( $r->page_title ? $r->page_title : $r->page_url ) . '</a>'
				. ( $r->page_title ? '<br><span style="color:#64748b;font-size:12px">' . esc_html( $r->page_url ) . '</span>' : '' );
		}
		if ( ! empty( $env['element']['selector'] ) ) {
			$rows[ __( 'Element', 'altima-feedback-bubble' ) ] = '<code style="' . self::code_css() . '">' . esc_html( $env['element']['selector'] ) . '</code>'
				. ( ! empty( $env['element']['text'] ) ? ' “' . esc_html( $env['element']['text'] ) . '”' : '' );
		}
		if ( ! empty( $env['app']['name'] ) ) {
			$dev = isset( $env['device'] ) && is_array( $env['device'] ) ? $env['device'] : array();
			$rows[ __( 'App', 'altima-feedback-bubble' ) ] = esc_html(
				$env['app']['name']
				. ( ! empty( $dev['appVersion'] ) ? ' ' . $dev['appVersion'] : '' )
				. ( ! empty( $dev['build'] ) ? ' (' . $dev['build'] . ')' : '' )
			);
			$device = trim( ( isset( $dev['device'] ) ? $dev['device'] : '' ) . ' · ' . trim( ( isset( $dev['os'] ) ? $dev['os'] : '' ) . ' ' . ( isset( $dev['osVersion'] ) ? $dev['osVersion'] : '' ) ), ' ·' );
			if ( '' !== $device ) {
				$rows[ __( 'Device', 'altima-feedback-bubble' ) ] = esc_html( $device );
			}
		}
		if ( ! empty( $env['userAgent'] ) ) {
			$rows[ __( 'Browser', 'altima-feedback-bubble' ) ] = esc_html( self::short_ua( $env['userAgent'] ) )
				. '<br><span style="color:#64748b;font-size:12px">' . esc_html( $env['userAgent'] ) . '</span>';
		}
		$screen = array();
		if ( ! empty( $env['viewport'] ) ) {
			/* translators: %s: width×height. */
			$screen[] = sprintf( __( 'window %s', 'altima-feedback-bubble' ), $env['viewport'] );
		}
		if ( ! empty( $env['screen'] ) ) {
			/* translators: %s: width×height. */
			$screen[] = sprintf( __( 'screen %s', 'altima-feedback-bubble' ), $env['screen'] );
		}
		if ( ! empty( $env['dpr'] ) ) {
			$screen[] = '@' . $env['dpr'] . 'x';
		}
		if ( $screen ) {
			$rows[ __( 'Screen', 'altima-feedback-bubble' ) ] = esc_html( implode( ' · ', $screen ) );
		}
		$lang = array_filter( array( isset( $env['language'] ) ? $env['language'] : '', isset( $env['timezone'] ) ? $env['timezone'] : '' ) );
		if ( $lang ) {
			$rows[ __( 'Language', 'altima-feedback-bubble' ) ] = esc_html( implode( ' · ', $lang ) );
		}
		if ( ! empty( $env['platform'] ) ) {
			$rows[ __( 'Platform', 'altima-feedback-bubble' ) ] = esc_html( $env['platform'] );
		}
		if ( ! empty( $env['scroll'] ) ) {
			$rows[ __( 'Scroll', 'altima-feedback-bubble' ) ] = esc_html( $env['scroll'] );
		}
		if ( ! empty( $env['referrer'] ) ) {
			$rows[ __( 'Came from', 'altima-feedback-bubble' ) ] = esc_html( $env['referrer'] );
		}
		if ( ! empty( $env['origin']['url'] ) ) {
			$rows[ __( 'Original report', 'altima-feedback-bubble' ) ] = '<a href="' . esc_url( $env['origin']['url'] ) . '">' . esc_html( ! empty( $env['origin']['id'] ) ? $env['origin']['id'] : $env['origin']['url'] ) . '</a>';
		}
		$html .= self::h( __( 'Details', 'altima-feedback-bubble' ) ) . self::table( $rows );

		// Crash.
		if ( ! empty( $env['crash'] ) && is_array( $env['crash'] ) ) {
			$c     = $env['crash'];
			$html .= self::h( __( 'Crash', 'altima-feedback-bubble' ) );
			$html .= self::p( '<code style="' . self::code_css() . '">' . esc_html( isset( $c['type'] ) ? $c['type'] : '' ) . '</code> ' . esc_html( isset( $c['message'] ) ? $c['message'] : '' ), false );
			if ( ! empty( $c['versions'] ) ) {
				/* translators: %s: list of app versions. */
				$html .= self::muted( sprintf( __( 'App versions: %s', 'altima-feedback-bubble' ), implode( ', ', (array) $c['versions'] ) ) );
			}
			if ( ! empty( $c['stacktrace'] ) ) {
				$lines = preg_split( '/\r\n|\r|\n/', (string) $c['stacktrace'] );
				$more  = count( $lines ) > 200;
				$html .= self::h( __( 'Stack trace', 'altima-feedback-bubble' ) );
				$html .= self::pre( implode( "\n", array_slice( $lines, 0, 200 ) ) . ( $more ? "\n…" : '' ) );
			}
			if ( ! empty( $c['breadcrumbs'] ) ) {
				$html .= self::p( '<strong>' . esc_html__( 'What happened just before', 'altima-feedback-bubble' ) . '</strong>', false );
				$html .= '<ol style="margin:0 0 14px;padding-left:20px;color:#334155;font-size:13px">';
				foreach ( (array) $c['breadcrumbs'] as $crumb ) {
					$html .= '<li>' . esc_html( $crumb ) . '</li>';
				}
				$html .= '</ol>';
			}
		}

		// Console errors.
		if ( ! empty( $env['console'] ) && is_array( $env['console'] ) ) {
			$count = count( $env['console'] );
			/* translators: %d: number of errors. */
			$html .= self::h( sprintf( _n( '%d console error', '%d console errors', $count, 'altima-feedback-bubble' ), $count ) );
			$html .= self::pre( implode( "\n", $env['console'] ) );
		}

		// Attachments.
		$media = array();
		if ( $shot ) {
			$media[ __( 'Screenshot', 'altima-feedback-bubble' ) ] = Feedback_Bubble_Media::admin_url( $r->id, 'screenshot' );
		}
		if ( Feedback_Bubble_Media::path( $r->video ) ) {
			$media[ __( 'Screen recording', 'altima-feedback-bubble' ) ] = Feedback_Bubble_Media::admin_url( $r->id, 'video' );
		}
		if ( $media ) {
			$links = array();
			foreach ( $media as $label => $url ) {
				$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
			}
			$html .= self::h( __( 'Attachments', 'altima-feedback-bubble' ) );
			$html .= self::p( implode( ' · ', $links ), false );
			$html .= self::muted( __( 'The links work for people who can manage feedback, while logged in.', 'altima-feedback-bubble' ) );
		}

		// The conversation (internal notes included: this goes to the team).
		$thread = array();
		foreach ( Feedback_Bubble_DB::get_messages( $r->id, true ) as $m ) {
			if ( 'system' !== $m->author_type ) {
				$thread[] = $m;
			}
		}
		if ( $thread ) {
			$html .= self::h( __( 'Conversation', 'altima-feedback-bubble' ) );
			foreach ( array_slice( $thread, -30 ) as $m ) {
				$who   = $m->author_name ? $m->author_name : ucfirst( $m->author_type );
				$when  = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $m->created_at . ' UTC' ) );
				$html .= '<div style="margin:0 0 12px;font-size:13px;color:#334155"><p style="margin:0 0 4px"><strong>' . esc_html( $who ) . '</strong> <span style="color:#94a3b8">' . esc_html( $when ) . ( $m->is_internal ? ' · ' . esc_html__( 'internal', 'altima-feedback-bubble' ) : '' ) . '</span></p>' . self::format_text( (string) $m->body ) . '</div>';
			}
		}

		$buttons = array( __( 'Open the report', 'altima-feedback-bubble' ) => Feedback_Bubble_Admin_Links::report( $r->id ) );
		if ( '' !== (string) $r->page_url ) {
			$buttons[ __( 'Open the page', 'altima-feedback-bubble' ) ] = $r->page_url;
		}
		$html .= self::buttons( $buttons );
		if ( ! in_array( $r->status, array( 'ai_queued', 'ai_working', 'needs_review' ), true ) && ( Feedback_Bubble_Settings::get( 'ai_webhook_url' ) || Feedback_Bubble_AI::key_info() ) ) {
			$html .= self::muted( __( 'To let your AI agent fix it, open the report and choose “Send to AI agent”.', 'altima-feedback-bubble' ) );
		}

		self::send( self::admin_recipients(), $subject, self::layout( $subject, $html ), array(), $inline );
	}

	/**
	 * Short summary of the report for the reporter (no internal data).
	 *
	 * @param object $r Report.
	 * @return string
	 */
	private static function reporter_summary( $r ) {
		$rows = array(
			__( 'Your report', 'altima-feedback-bubble' ) => esc_html( $r->title ),
			__( 'Type', 'altima-feedback-bubble' )        => esc_html( Feedback_Bubble_Settings::type_label( $r->type ) ),
			__( 'Sent', 'altima-feedback-bubble' )        => esc_html( wp_date( get_option( 'date_format' ), strtotime( $r->created_at . ' UTC' ) ) ),
		);
		if ( '' !== (string) $r->page_url ) {
			$rows[ __( 'Page', 'altima-feedback-bubble' ) ] = '<a href="' . esc_url( $r->page_url ) . '">' . esc_html( $r->page_title ? $r->page_title : $r->page_url ) . '</a>';
		}
		if ( '' !== trim( (string) $r->description ) ) {
			$rows[ __( 'You wrote', 'altima-feedback-bubble' ) ] = nl2br( esc_html( wp_trim_words( (string) $r->description, 60, '…' ) ) );
		}
		return self::table( $rows );
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Send an HTML email with a plain-text alternative.
	 *
	 * @param string|array $to          Recipient(s).
	 * @param string       $subject     Subject.
	 * @param string       $html        HTML body.
	 * @param array        $attachments File paths.
	 * @param array        $inline      Images shown in the body: content ID => file path.
	 */
	private static function send( $to, $subject, $html, $attachments = array(), $inline = array() ) {
		if ( empty( $to ) ) {
			return;
		}
		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = '[' . $site . '] ' . wp_specialchars_decode( $subject, ENT_QUOTES );

		/**
		 * Filter the email before it is sent.
		 *
		 * @param array $mail to, subject, html, attachments.
		 */
		$mail = apply_filters( 'feedback_bubble_email', compact( 'to', 'subject', 'html', 'attachments' ) );

		self::$alt_body = self::to_text( $mail['html'] );
		self::$inline   = $inline;
		add_action( 'phpmailer_init', array( __CLASS__, 'set_alt_body' ) );
		wp_mail( $mail['to'], $mail['subject'], $mail['html'], array( 'Content-Type: text/html; charset=UTF-8' ), $mail['attachments'] );
		remove_action( 'phpmailer_init', array( __CLASS__, 'set_alt_body' ) );
		self::$alt_body = '';
		self::$inline   = array();
	}

	/**
	 * Add the plain-text part.
	 *
	 * @param object $phpmailer PHPMailer.
	 */
	public static function set_alt_body( $phpmailer ) {
		if ( '' !== self::$alt_body ) {
			$phpmailer->AltBody = self::$alt_body; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
		foreach ( self::$inline as $cid => $path ) {
			if ( is_readable( $path ) && method_exists( $phpmailer, 'addEmbeddedImage' ) ) {
				try {
					$phpmailer->addEmbeddedImage( $path, $cid, 'screenshot.' . pathinfo( $path, PATHINFO_EXTENSION ), 'base64', Feedback_Bubble_Media::detect_mime( $path ) );
				} catch ( \Exception $e ) { // A missing image must never stop the email.
					continue;
				}
			}
		}
	}

	/**
	 * Plain text from the HTML body.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function to_text( $html ) {
		$text = preg_replace( '#<head>.*?</head>#is', '', $html );
		$text = preg_replace( '#<a [^>]*href="mailto:[^"]+"[^>]*>(.*?)</a>#is', '$1', $text );
		$text = preg_replace( '#<a [^>]*href="([^"]+)"[^>]*>(.*?)</a>#is', "\$2: \$1\n", $text );
		$text = str_ireplace( '</span>', '   ', $text );
		$text = preg_replace( '#<(br|/p|/h[1-6]|/tr|/li|/pre|/div|/table)[^>]*>#i', "\n", $text );
		$text = preg_replace( '#<th[^>]*>(.*?)</th>#is', '$1: ', $text );
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( "/[ \t]+\n/", "\n", $text );
		$text = preg_replace( "/\n[ \t]+/", "\n", $text );
		return trim( preg_replace( "/\n{3,}/", "\n\n", $text ) );
	}

	/**
	 * Wrap the body in a simple, email-client-safe layout.
	 *
	 * @param string $title Title.
	 * @param string $body  Body HTML.
	 * @return string
	 */
	private static function layout( $title, $body ) {
		$site = get_bloginfo( 'name' );
		return '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width"><title>' . esc_html( $title ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#f1f5f9;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:#0f172a">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9"><tr><td align="center" style="padding:24px 12px">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0">'
			. '<tr><td style="background:#2563eb;padding:14px 24px;color:#ffffff;font-size:14px;font-weight:600">' . esc_html( $site ) . ' · ' . esc_html__( 'Feedback', 'altima-feedback-bubble' ) . '</td></tr>'
			. '<tr><td style="padding:22px 24px;font-size:14px;line-height:1.55">' . $body . '</td></tr>'
			. '<tr><td style="padding:12px 24px;background:#f8fafc;color:#94a3b8;font-size:12px">' . esc_html__( 'Sent by Altima Feedback Bubble.', 'altima-feedback-bubble' ) . '</td></tr>'
			. '</table></td></tr></table></body></html>';
	}

	/**
	 * Paragraph.
	 *
	 * @param string $text   Text (or HTML when $escape is false).
	 * @param bool   $escape Escape it.
	 * @return string
	 */
	private static function p( $text, $escape = true ) {
		return '<p style="margin:0 0 14px">' . ( $escape ? esc_html( $text ) : $text ) . '</p>';
	}

	/**
	 * Small grey paragraph.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function muted( $text ) {
		return '<p style="margin:0 0 12px;color:#64748b;font-size:12px">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Section heading.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function h( $text ) {
		return '<h3 style="margin:22px 0 8px;font-size:12px;letter-spacing:.06em;text-transform:uppercase;color:#64748b">' . esc_html( $text ) . '</h3>';
	}

	/**
	 * Quoted block.
	 *
	 * @param string $html   Formatted HTML.
	 * @param string $author Author name (optional).
	 * @param string $color  Border colour.
	 * @return string
	 */
	private static function quote( $html, $author, $color = '#2563eb' ) {
		return '<div style="margin:0 0 14px;padding:12px 14px;background:#f8fafc;border-left:4px solid ' . esc_attr( $color ) . ';border-radius:6px">'
			. $html
			. ( '' !== (string) $author ? '<p style="margin:8px 0 0;color:#64748b;font-size:12px">— ' . esc_html( $author ) . '</p>' : '' )
			. '</div>';
	}

	/**
	 * Code block.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function pre( $text ) {
		return '<pre style="margin:0 0 14px;padding:10px 12px;background:#0f172a;color:#e2e8f0;border-radius:6px;font-size:12px;line-height:1.45;white-space:pre-wrap;word-break:break-word;font-family:Consolas,Menlo,monospace">' . esc_html( $text ) . '</pre>';
	}

	/**
	 * Inline code style.
	 *
	 * @return string
	 */
	private static function code_css() {
		return 'background:#f1f5f9;padding:1px 5px;border-radius:4px;font-family:Consolas,Menlo,monospace;font-size:12px';
	}

	/**
	 * Coloured label.
	 *
	 * @param string $text  Text.
	 * @param string $color Colour.
	 * @return string
	 */
	private static function badge( $text, $color ) {
		return '<span style="display:inline-block;margin:0 6px 4px 0;padding:2px 9px;border-radius:999px;background:' . esc_attr( $color ) . ';color:#ffffff;font-size:12px;font-weight:600">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Label/value table. Values are HTML (escape before passing).
	 *
	 * @param array $rows Label => HTML.
	 * @return string
	 */
	private static function table( array $rows ) {
		$out = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 14px;border-collapse:collapse;font-size:13px">';
		foreach ( $rows as $label => $value ) {
			$out .= '<tr><th align="left" valign="top" style="padding:6px 12px 6px 0;width:120px;color:#64748b;font-weight:600;border-bottom:1px solid #f1f5f9">' . esc_html( $label ) . '</th>'
				. '<td valign="top" style="padding:6px 0;border-bottom:1px solid #f1f5f9;word-break:break-word">' . $value . '</td></tr>';
		}
		return $out . '</table>';
	}

	/**
	 * Buttons.
	 *
	 * @param array $links Label => URL.
	 * @return string
	 */
	private static function buttons( array $links ) {
		if ( ! $links ) {
			return '';
		}
		$out   = '<p style="margin:22px 0 14px">';
		$first = true;
		foreach ( $links as $label => $url ) {
			$style = $first
				? 'background:#2563eb;color:#ffffff;border:1px solid #2563eb'
				: 'background:#ffffff;color:#2563eb;border:1px solid #bfdbfe';
			$out  .= '<a href="' . esc_url( $url ) . '" style="display:inline-block;margin:0 8px 8px 0;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600;font-size:14px;' . $style . '">' . esc_html( $label ) . '</a>';
			$first = false;
		}
		return $out . '</p>';
	}

	/**
	 * Turn plain text or simple Markdown (what AI agents usually write) into safe HTML:
	 * code blocks, inline code, bold, headings, lists and links.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function format_text( $text ) {
		$text   = str_replace( array( "\r\n", "\r" ), "\n", (string) $text );
		$parts  = preg_split( '/^```[^\n]*\n(.*?)^```\s*$/ms', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out    = '';
		$is_code = false;
		foreach ( $parts as $part ) {
			if ( $is_code ) {
				$out .= self::pre( rtrim( $part, "\n" ) );
			} else {
				$out .= self::format_lines( $part );
			}
			$is_code = ! $is_code;
		}
		return $out;
	}

	/**
	 * Format non-code text.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function format_lines( $text ) {
		$out  = '';
		$list = '';
		$para = array();
		$flush_para = function () use ( &$out, &$para ) {
			if ( $para ) {
				$out .= '<p style="margin:0 0 10px">' . implode( '<br>', $para ) . '</p>';
				$para = array();
			}
		};
		$flush_list = function () use ( &$out, &$list ) {
			if ( '' !== $list ) {
				$out .= '<ul style="margin:0 0 10px;padding-left:20px">' . $list . '</ul>';
				$list = '';
			}
		};
		foreach ( explode( "\n", $text ) as $line ) {
			$trim = trim( $line );
			if ( '' === $trim ) {
				$flush_para();
				$flush_list();
				continue;
			}
			if ( preg_match( '/^#{1,6}\s+(.*)$/', $trim, $m ) ) {
				$flush_para();
				$flush_list();
				$out .= '<p style="margin:12px 0 6px;font-weight:700">' . self::inline( $m[1] ) . '</p>';
			} elseif ( preg_match( '/^(?:[-*•]|\d+[.)])\s+(.*)$/', $trim, $m ) ) {
				$flush_para();
				$list .= '<li style="margin:0 0 4px">' . self::inline( $m[1] ) . '</li>';
			} else {
				$flush_list();
				$para[] = self::inline( $trim );
			}
		}
		$flush_para();
		$flush_list();
		return $out;
	}

	/**
	 * Inline formatting on one escaped line.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function inline( $text ) {
		$codes = array();
		// Pull out `code` first so nothing inside it is changed.
		$text = preg_replace_callback(
			'/`([^`]+)`/',
			function ( $m ) use ( &$codes ) {
				$codes[] = '<code style="' . self::code_css() . '">' . esc_html( $m[1] ) . '</code>';
				return "\x00" . ( count( $codes ) - 1 ) . "\x00";
			},
			$text
		);
		$text = esc_html( $text );
		$text = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $text );
		$text = preg_replace_callback(
			'#\[([^\]]+)\]\((https?://[^\s)]+)\)|(https?://[^\s<]+[^\s<.,;:!?)\]])#',
			function ( $m ) {
				$url   = ! empty( $m[2] ) ? $m[2] : $m[3];
				$label = ! empty( $m[2] ) ? $m[1] : $m[3];
				return '<a href="' . esc_url( html_entity_decode( $url, ENT_QUOTES, 'UTF-8' ) ) . '" style="color:#2563eb">' . $label . '</a>';
			},
			$text
		);
		return preg_replace_callback(
			"/\x00(\d+)\x00/",
			function ( $m ) use ( $codes ) {
				return isset( $codes[ (int) $m[1] ] ) ? $codes[ (int) $m[1] ] : '';
			},
			$text
		);
	}

	/**
	 * Name or email of the reporter.
	 *
	 * @param object $r Report.
	 * @return string
	 */
	private static function reporter_label( $r ) {
		if ( $r->reporter_name ) {
			return $r->reporter_name;
		}
		if ( 'app' === $r->source || 'crash' === $r->type ) {
			return isset( $r->env['app']['name'] ) ? $r->env['app']['name'] : __( 'An app', 'altima-feedback-bubble' );
		}
		$email = self::reporter_email( $r );
		return $email ? $email : __( 'An anonymous visitor', 'altima-feedback-bubble' );
	}

	/**
	 * Priority label.
	 *
	 * @param string $p Priority.
	 * @return string
	 */
	private static function priority_label( $p ) {
		$all = Feedback_Bubble_Settings::priorities();
		/* translators: %s: priority name. */
		return sprintf( __( '%s priority', 'altima-feedback-bubble' ), isset( $all[ $p ] ) ? $all[ $p ] : $p );
	}

	/**
	 * "Chrome 131 on Android" from a user agent.
	 *
	 * @param string $ua User agent.
	 * @return string
	 */
	public static function short_ua( $ua ) {
		$browser = '';
		$checks  = array(
			'Edge'             => '#Edg(?:e|A|iOS)?/(\d+)#',
			'Opera'            => '#OPR/(\d+)#',
			'Samsung Internet' => '#SamsungBrowser/(\d+)#',
			'Firefox'          => '#(?:Firefox|FxiOS)/(\d+)#',
			'Chrome'           => '#(?:Chrome|CriOS)/(\d+)#',
			'Safari'           => '#Version/(\d+)[\d.]* (?:Mobile/\S+ )?Safari#',
		);
		foreach ( $checks as $name => $re ) {
			if ( preg_match( $re, $ua, $m ) ) {
				$browser = $name . ' ' . $m[1];
				break;
			}
		}
		$os = '';
		if ( preg_match( '#Android ([\d.]+)#', $ua, $m ) ) {
			$os = 'Android ' . $m[1];
		} elseif ( preg_match( '#(?:iPhone|iPad|iPod).*? OS (\d+)[_\d]*#', $ua, $m ) ) {
			$os = 'iOS ' . $m[1];
		} elseif ( false !== strpos( $ua, 'Windows' ) ) {
			$os = 'Windows';
		} elseif ( false !== strpos( $ua, 'Mac OS X' ) ) {
			$os = 'macOS';
		} elseif ( false !== strpos( $ua, 'CrOS' ) ) {
			$os = 'ChromeOS';
		} elseif ( false !== strpos( $ua, 'Linux' ) ) {
			$os = 'Linux';
		}
		if ( '' === $browser && '' === $os ) {
			return $ua;
		}
		/* translators: 1: browser, 2: operating system. */
		return '' !== $browser && '' !== $os ? sprintf( __( '%1$s on %2$s', 'altima-feedback-bubble' ), $browser, $os ) : trim( $browser . $os );
	}
}

/**
 * Admin URLs usable from anywhere (front end, REST, cron).
 */
class Feedback_Bubble_Admin_Links {

	/**
	 * Report detail URL.
	 *
	 * @param int $id Report ID.
	 * @return string
	 */
	public static function report( $id ) {
		return admin_url( 'admin.php?page=altima-feedback-bubble&report=' . (int) $id );
	}
}
