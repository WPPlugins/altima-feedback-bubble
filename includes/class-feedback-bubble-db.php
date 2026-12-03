<?php
/**
 * Database tables and data access.
 *
 * @package AltimaFeedbackBubble
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data layer for reports and their conversation.
 */
class Feedback_Bubble_DB {

	/**
	 * Reports table name.
	 *
	 * @return string
	 */
	public static function reports_table() {
		global $wpdb;
		return $wpdb->prefix . 'feedback_bubble_reports';
	}

	/**
	 * Messages table name.
	 *
	 * @return string
	 */
	public static function messages_table() {
		global $wpdb;
		return $wpdb->prefix . 'feedback_bubble_messages';
	}

	/**
	 * Create or update the tables.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset  = $wpdb->get_charset_collate();
		$reports  = self::reports_table();
		$messages = self::messages_table();

		dbDelta(
			"CREATE TABLE {$reports} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				token char(32) NOT NULL DEFAULT '',
				type varchar(40) NOT NULL DEFAULT 'bug',
				title varchar(200) NOT NULL DEFAULT '',
				description longtext NULL,
				priority varchar(20) NOT NULL DEFAULT 'normal',
				status varchar(30) NOT NULL DEFAULT 'new',
				page_url text NULL,
				page_title varchar(255) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				reporter_name varchar(120) NOT NULL DEFAULT '',
				reporter_email varchar(190) NOT NULL DEFAULT '',
				assigned_to bigint(20) unsigned NOT NULL DEFAULT 0,
				env longtext NULL,
				screenshot varchar(255) NOT NULL DEFAULT '',
				video varchar(255) NOT NULL DEFAULT '',
				ai_sent_at datetime NULL DEFAULT NULL,
				created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				resolved_at datetime NULL DEFAULT NULL,
				source varchar(20) NOT NULL DEFAULT 'web',
				fingerprint varchar(40) NOT NULL DEFAULT '',
				occurrences int(10) unsigned NOT NULL DEFAULT 1,
				PRIMARY KEY  (id),
				KEY status (status),
				KEY type (type),
				KEY user_id (user_id),
				KEY token (token),
				KEY fingerprint (fingerprint)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$messages} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				report_id bigint(20) unsigned NOT NULL DEFAULT 0,
				author_type varchar(20) NOT NULL DEFAULT 'admin',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				author_name varchar(120) NOT NULL DEFAULT '',
				body longtext NULL,
				is_internal tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				PRIMARY KEY  (id),
				KEY report_id (report_id)
			) {$charset};"
		);

		// Administrators manage feedback (grant other roles with any role editor).
		$role = get_role( 'administrator' );
		if ( $role && ! $role->has_cap( FEEDBACK_BUBBLE_CAP ) ) {
			$role->add_cap( FEEDBACK_BUBBLE_CAP );
		}

		update_option( 'feedback_bubble_db_version', FEEDBACK_BUBBLE_DB_VERSION );
	}

	/**
	 * Run install when the schema version changed (e.g. after an update).
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'feedback_bubble_db_version' ) !== FEEDBACK_BUBBLE_DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Insert a report.
	 *
	 * @param array $data Columns.
	 * @return int Report ID or 0.
	 */
	public static function insert_report( array $data ) {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$data = wp_parse_args(
			$data,
			array(
				'token'      => wp_generate_password( 32, false ),
				'status'     => 'new',
				'priority'   => 'normal',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		if ( isset( $data['env'] ) && is_array( $data['env'] ) ) {
			$data['env'] = wp_json_encode( $data['env'] );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->insert( self::reports_table(), $data );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update a report.
	 *
	 * @param int   $id   Report ID.
	 * @param array $data Columns.
	 * @return bool
	 */
	public static function update_report( $id, array $data ) {
		global $wpdb;
		$data['updated_at'] = current_time( 'mysql', true );
		if ( isset( $data['env'] ) && is_array( $data['env'] ) ) {
			$data['env'] = wp_json_encode( $data['env'] );
		}
		if ( isset( $data['status'] ) ) {
			if ( in_array( $data['status'], Feedback_Bubble_Settings::closed_statuses(), true ) ) {
				$data['resolved_at'] = current_time( 'mysql', true );
			} else {
				$data['resolved_at'] = null;
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return false !== $wpdb->update( self::reports_table(), $data, array( 'id' => (int) $id ) );
	}

	/**
	 * Fetch a report.
	 *
	 * @param int $id Report ID.
	 * @return object|null
	 */
	public static function get_report( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::reports_table(), (int) $id ) );
		if ( $row ) {
			$row->env = $row->env ? json_decode( $row->env, true ) : array();
			if ( ! is_array( $row->env ) ) {
				$row->env = array();
			}
		}
		return $row;
	}

	/**
	 * Latest report with a crash fingerprint (spam excluded).
	 *
	 * @param string $fingerprint Fingerprint.
	 * @return object|null
	 */
	public static function find_by_fingerprint( $fingerprint ) {
		global $wpdb;
		if ( '' === (string) $fingerprint ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE fingerprint = %s AND status <> %s ORDER BY id DESC LIMIT 1', self::reports_table(), $fingerprint, 'spam' ) );
		return $id ? self::get_report( $id ) : null;
	}

	/**
	 * Delete a report, its messages and its files.
	 *
	 * @param int $id Report ID.
	 */
	public static function delete_report( $id ) {
		global $wpdb;
		$report = self::get_report( $id );
		if ( ! $report ) {
			return;
		}
		Feedback_Bubble_Media::delete_file( $report->screenshot );
		Feedback_Bubble_Media::delete_file( $report->video );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( self::messages_table(), array( 'report_id' => (int) $id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( self::reports_table(), array( 'id' => (int) $id ) );
		do_action( 'feedback_bubble_report_deleted', (int) $id );
	}

	/**
	 * Query reports.
	 *
	 * @param array $args status, type, priority, search, user_id, orderby, order, per_page, page, exclude_closed.
	 * @return array { items: object[], total: int }
	 */
	public static function query_reports( array $args = array() ) {
		global $wpdb;
		$args  = wp_parse_args(
			$args,
			array(
				'status'         => '',
				'type'           => '',
				'priority'       => '',
				'search'         => '',
				'user_id'        => 0,
				'assigned_to'    => 0,
				'orderby'        => 'created_at',
				'order'          => 'DESC',
				'per_page'       => 20,
				'page'           => 1,
				'exclude_closed' => false,
			)
		);
		// Status filter as ten fixed slots (unused slots are '', which no report has).
		$want     = array_slice( array_values( array_filter( array_map( 'sanitize_key', (array) $args['status'] ) ) ), 0, 10 );
		$filter   = $want ? 1 : 0;
		$st       = array_pad( $want, 10, '' );
		$closed   = array_pad( array_slice( Feedback_Bubble_Settings::closed_statuses(), 0, 4 ), 4, '' );
		$like     = '' !== $args['search'] ? '%' . $wpdb->esc_like( $args['search'] ) . '%' : '';
		$allowed  = array( 'created_at', 'updated_at', 'priority', 'status', 'type', 'title', 'id' );
		$orderby  = in_array( $args['orderby'], $allowed, true ) ? $args['orderby'] : 'created_at';
		$order    = 'ASC' === strtoupper( (string) $args['order'] ) ? 'ASC' : 'DESC';
		$per_page = max( 1, (int) $args['per_page'] );
		$offset   = ( max( 1, (int) $args['page'] ) - 1 ) * $per_page;

		$table    = self::reports_table();
		$exclude  = $args['exclude_closed'] ? 1 : 0;
		$type     = (string) $args['type'];
		$priority = (string) $args['priority'];
		$user_id  = (int) $args['user_id'];
		$assignee = (int) $args['assigned_to'];

		// One fixed statement in plain SQL (works on MySQL, MariaDB and SQLite): every filter is optional
		// (an empty value switches it off), nothing is assembled from variables, and every value is a placeholder.
		// Sorting uses a numeric key (id, priority rank) and a text key (dates and text columns).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				WHERE ( %d = 0 OR status IN ( %s, %s, %s, %s, %s, %s, %s, %s, %s, %s ) )
				AND ( %d = 0 OR status NOT IN ( %s, %s, %s, %s ) )
				AND ( %s = '' OR type = %s )
				AND ( %s = '' OR priority = %s )
				AND ( %d = 0 OR user_id = %d )
				AND ( %d = 0 OR assigned_to = %d )
				AND ( %s = '' OR title LIKE %s OR description LIKE %s OR page_url LIKE %s OR reporter_email LIKE %s OR reporter_name LIKE %s )",
				$table,
				$filter, $st[0], $st[1], $st[2], $st[3], $st[4], $st[5], $st[6], $st[7], $st[8], $st[9],
				$exclude, $closed[0], $closed[1], $closed[2], $closed[3],
				$type, $type, $priority, $priority, $user_id, $user_id, $assignee, $assignee, $like, $like, $like, $like, $like, $like
			)
		);
		$items = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE ( %d = 0 OR status IN ( %s, %s, %s, %s, %s, %s, %s, %s, %s, %s ) )
				AND ( %d = 0 OR status NOT IN ( %s, %s, %s, %s ) )
				AND ( %s = '' OR type = %s )
				AND ( %s = '' OR priority = %s )
				AND ( %d = 0 OR user_id = %d )
				AND ( %d = 0 OR assigned_to = %d )
				AND ( %s = '' OR title LIKE %s OR description LIKE %s OR page_url LIKE %s OR reporter_email LIKE %s OR reporter_name LIKE %s )
				ORDER BY
					CASE WHEN %s = 'ASC' THEN ( CASE %s WHEN 'id' THEN id WHEN 'priority' THEN ( CASE priority WHEN 'low' THEN 1 WHEN 'normal' THEN 2 WHEN 'high' THEN 3 WHEN 'critical' THEN 4 ELSE 0 END ) ELSE 0 END ) END ASC,
					CASE WHEN %s = 'DESC' THEN ( CASE %s WHEN 'id' THEN id WHEN 'priority' THEN ( CASE priority WHEN 'low' THEN 1 WHEN 'normal' THEN 2 WHEN 'high' THEN 3 WHEN 'critical' THEN 4 ELSE 0 END ) ELSE 0 END ) END DESC,
					CASE WHEN %s = 'ASC' THEN ( CASE %s WHEN 'updated_at' THEN updated_at WHEN 'status' THEN status WHEN 'type' THEN type WHEN 'title' THEN title ELSE created_at END ) END ASC,
					CASE WHEN %s = 'DESC' THEN ( CASE %s WHEN 'updated_at' THEN updated_at WHEN 'status' THEN status WHEN 'type' THEN type WHEN 'title' THEN title ELSE created_at END ) END DESC,
					id DESC
				LIMIT %d OFFSET %d",
				$table,
				$filter, $st[0], $st[1], $st[2], $st[3], $st[4], $st[5], $st[6], $st[7], $st[8], $st[9],
				$exclude, $closed[0], $closed[1], $closed[2], $closed[3],
				$type, $type, $priority, $priority, $user_id, $user_id, $assignee, $assignee, $like, $like, $like, $like, $like, $like,
				$order, $orderby, $order, $orderby, $order, $orderby, $order, $orderby,
				$per_page,
				$offset
			)
		);
		// phpcs:enable

		foreach ( $items as $item ) {
			$item->env = $item->env ? json_decode( $item->env, true ) : array();
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Count reports grouped by status.
	 *
	 * @return array status => count
	 */
	public static function status_counts() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS c FROM %i GROUP BY status', self::reports_table() ) );
		$out  = array_fill_keys( array_keys( Feedback_Bubble_Settings::statuses() ), 0 );
		foreach ( (array) $rows as $row ) {
			$out[ $row->status ] = (int) $row->c;
		}
		return $out;
	}

	/**
	 * Count reports grouped by type (open only).
	 *
	 * @return array type => count
	 */
	public static function open_type_counts() {
		global $wpdb;
		$closed = array_pad( array_slice( Feedback_Bubble_Settings::closed_statuses(), 0, 4 ), 4, '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT type, COUNT(*) AS c FROM %i WHERE status NOT IN ( %s, %s, %s, %s ) GROUP BY type', self::reports_table(), $closed[0], $closed[1], $closed[2], $closed[3] ) );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row->type ] = (int) $row->c;
		}
		return $out;
	}

	/**
	 * Add a message to a report's thread.
	 *
	 * @param int    $report_id   Report ID.
	 * @param string $author_type reporter|admin|ai|system.
	 * @param string $body        Text.
	 * @param array  $extra       user_id, author_name, is_internal.
	 * @return int Message ID.
	 */
	public static function add_message( $report_id, $author_type, $body, array $extra = array() ) {
		global $wpdb;
		$row = array(
			'report_id'   => (int) $report_id,
			'author_type' => $author_type,
			'user_id'     => isset( $extra['user_id'] ) ? (int) $extra['user_id'] : 0,
			'author_name' => isset( $extra['author_name'] ) ? (string) $extra['author_name'] : '',
			'body'        => (string) $body,
			'is_internal' => empty( $extra['is_internal'] ) ? 0 : 1,
			'created_at'  => current_time( 'mysql', true ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert( self::messages_table(), $row );
		$id = (int) $wpdb->insert_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( self::reports_table(), array( 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $report_id ) );
		if ( $id ) {
			do_action( 'feedback_bubble_message_added', $id, (int) $report_id, $author_type, $row );
		}
		return $id;
	}

	/**
	 * Messages of a report.
	 *
	 * @param int  $report_id        Report ID.
	 * @param bool $include_internal Include internal notes.
	 * @return object[]
	 */
	public static function get_messages( $report_id, $include_internal = true ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE report_id = %d AND ( %d = 1 OR is_internal = 0 ) ORDER BY created_at ASC, id ASC', self::messages_table(), (int) $report_id, $include_internal ? 1 : 0 ) );
	}

	/**
	 * Drop the tables (uninstall).
	 */
	public static function drop() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::messages_table() ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::reports_table() ) );
		// phpcs:enable
	}
}
