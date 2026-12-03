<?php
/**
 * Reports list table.
 *
 * @package AltimaFeedbackBubble
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Inbox table.
 */
class Feedback_Bubble_List_Table extends WP_List_Table {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'report',
				'plural'   => 'reports',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Read a filter from the query string.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private function q( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filters.
		return isset( $_REQUEST[ $key ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) ) : '';
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'cb'       => '<input type="checkbox" />',
			'title'    => __( 'Report', 'altima-feedback-bubble' ),
			'type'     => __( 'Type', 'altima-feedback-bubble' ),
			'priority' => __( 'Priority', 'altima-feedback-bubble' ),
			'status'   => __( 'Status', 'altima-feedback-bubble' ),
			'reporter' => __( 'Reporter', 'altima-feedback-bubble' ),
			'media'    => '<span class="dashicons dashicons-paperclip" title="' . esc_attr__( 'Attachments', 'altima-feedback-bubble' ) . '"></span>',
			'date'     => __( 'Received', 'altima-feedback-bubble' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'title'    => array( 'title', false ),
			'type'     => array( 'type', false ),
			'priority' => array( 'priority', true ),
			'status'   => array( 'status', false ),
			'date'     => array( 'created_at', true ),
		);
	}

	/**
	 * Status views.
	 *
	 * @return array
	 */
	protected function get_views() {
		$counts  = Feedback_Bubble_DB::status_counts();
		$current = $this->q( 'status' );
		$base    = admin_url( 'admin.php?page=altima-feedback-bubble' );
		$open    = 0;
		$total   = 0;
		foreach ( $counts as $st => $c ) {
			$total += $c;
			if ( ! in_array( $st, Feedback_Bubble_Settings::closed_statuses(), true ) ) {
				$open += $c;
			}
		}
		$views = array(
			'open' => sprintf( '<a href="%s" class="%s">%s <span class="count">(%d)</span></a>', esc_url( $base ), '' === $current ? 'current' : '', esc_html__( 'Open', 'altima-feedback-bubble' ), $open ),
			'all'  => sprintf( '<a href="%s" class="%s">%s <span class="count">(%d)</span></a>', esc_url( add_query_arg( 'status', 'all', $base ) ), 'all' === $current ? 'current' : '', esc_html__( 'All', 'altima-feedback-bubble' ), $total ),
		);
		foreach ( Feedback_Bubble_Settings::statuses() as $st => $label ) {
			if ( empty( $counts[ $st ] ) ) {
				continue;
			}
			$views[ $st ] = sprintf( '<a href="%s" class="%s">%s <span class="count">(%d)</span></a>', esc_url( add_query_arg( 'status', $st, $base ) ), $current === $st ? 'current' : '', esc_html( $label ), (int) $counts[ $st ] );
		}
		return $views;
	}

	/**
	 * Bulk actions.
	 *
	 * @return array
	 */
	protected function get_bulk_actions() {
		$actions = array( 'send_ai' => __( 'Send to AI agent', 'altima-feedback-bubble' ) );
		foreach ( Feedback_Bubble_Settings::statuses() as $st => $label ) {
			/* translators: %s: status label. */
			$actions[ 'status_' . $st ] = sprintf( __( 'Mark as: %s', 'altima-feedback-bubble' ), $label );
		}
		$actions['delete'] = __( 'Delete permanently', 'altima-feedback-bubble' );
		return $actions;
	}

	/**
	 * Filters above the table.
	 *
	 * @param string $which top|bottom.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		$type     = $this->q( 'type' );
		$priority = $this->q( 'priority' );
		echo '<div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="fbubble-filter-type">' . esc_html__( 'Filter by type', 'altima-feedback-bubble' ) . '</label>';
		echo '<select name="type" id="fbubble-filter-type"><option value="">' . esc_html__( 'All types', 'altima-feedback-bubble' ) . '</option>';
		foreach ( Feedback_Bubble_Settings::types() as $slug => $label ) {
			echo '<option value="' . esc_attr( $slug ) . '"' . selected( $type, $slug, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<label class="screen-reader-text" for="fbubble-filter-priority">' . esc_html__( 'Filter by priority', 'altima-feedback-bubble' ) . '</label>';
		echo '<select name="priority" id="fbubble-filter-priority"><option value="">' . esc_html__( 'All priorities', 'altima-feedback-bubble' ) . '</option>';
		foreach ( Feedback_Bubble_Settings::priorities() as $slug => $label ) {
			echo '<option value="' . esc_attr( $slug ) . '"' . selected( $priority, $slug, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		submit_button( __( 'Filter', 'altima-feedback-bubble' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * Load the items.
	 */
	public function prepare_items() {
		$per_page = $this->get_items_per_page( 'feedback_bubble_per_page', 20 );
		$status   = $this->q( 'status' );
		$args     = array(
			'type'     => sanitize_key( $this->q( 'type' ) ),
			'priority' => sanitize_key( $this->q( 'priority' ) ),
			'search'   => $this->q( 's' ),
			'orderby'  => $this->q( 'orderby' ) ? sanitize_key( $this->q( 'orderby' ) ) : 'created_at',
			'order'    => $this->q( 'order' ) ? $this->q( 'order' ) : 'DESC',
			'per_page' => $per_page,
			'page'     => $this->get_pagenum(),
		);
		if ( '' === $status ) {
			$args['exclude_closed'] = true;
		} elseif ( 'all' !== $status ) {
			$args['status'] = sanitize_key( $status );
		}
		$res         = Feedback_Bubble_DB::query_reports( $args );
		$this->items = $res['items'];
		$this->set_pagination_args(
			array(
				'total_items' => $res['total'],
				'per_page'    => $per_page,
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'title' );
	}

	/**
	 * Checkbox.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_cb( $item ) {
		return '<input type="checkbox" name="ids[]" value="' . (int) $item->id . '" />';
	}

	/**
	 * Title column.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_title( $item ) {
		$url     = Feedback_Bubble_Admin_Links::report( $item->id );
		$out     = '<strong><a class="row-title" href="' . esc_url( $url ) . '">#' . (int) $item->id . ' ' . esc_html( $item->title ) . '</a></strong>';
		$out    .= '<div class="fbubble-sub">' . esc_html( wp_parse_url( (string) $item->page_url, PHP_URL_PATH ) ? wp_parse_url( (string) $item->page_url, PHP_URL_PATH ) : (string) $item->page_url ) . '</div>';
		$del     = wp_nonce_url( admin_url( 'admin-post.php?action=feedback_bubble_delete&id=' . (int) $item->id ), 'feedback_bubble_delete_' . $item->id );
		$actions = array(
			'view'   => '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Open', 'altima-feedback-bubble' ) . '</a>',
			'page'   => '<a href="' . esc_url( $item->page_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Visit page', 'altima-feedback-bubble' ) . '</a>',
			'delete' => '<a href="' . esc_url( $del ) . '" class="fbubble-confirm" data-confirm="' . esc_attr__( 'Delete this report and its attachments permanently?', 'altima-feedback-bubble' ) . '">' . esc_html__( 'Delete', 'altima-feedback-bubble' ) . '</a>',
		);
		return $out . $this->row_actions( $actions );
	}

	/**
	 * Default columns.
	 *
	 * @param object $item        Row.
	 * @param string $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'type':
				return Feedback_Bubble_Admin::type_badge( $item->type );
			case 'priority':
				return Feedback_Bubble_Admin::priority_badge( $item->priority );
			case 'status':
				return Feedback_Bubble_Admin::status_badge( $item->status );
			case 'reporter':
				$name = $item->reporter_name ? $item->reporter_name : __( 'Guest', 'altima-feedback-bubble' );
				return esc_html( $name ) . ( $item->reporter_email ? '<div class="fbubble-sub">' . esc_html( $item->reporter_email ) . '</div>' : '' );
			case 'media':
				$m = '';
				if ( $item->screenshot ) {
					$m .= '<span class="dashicons dashicons-format-image" title="' . esc_attr__( 'Screenshot', 'altima-feedback-bubble' ) . '"></span>';
				}
				if ( $item->video ) {
					$m .= '<span class="dashicons dashicons-video-alt3" title="' . esc_attr__( 'Recording', 'altima-feedback-bubble' ) . '"></span>';
				}
				if ( ! empty( $item->env['console'] ) ) {
					$m .= '<span class="dashicons dashicons-warning" title="' . esc_attr__( 'Console errors captured', 'altima-feedback-bubble' ) . '"></span>';
				}
				return $m;
			case 'date':
				return esc_html( Feedback_Bubble_Admin::ago( $item->created_at ) );
		}
		return '';
	}

	/**
	 * Empty state.
	 */
	public function no_items() {
		esc_html_e( 'No reports here. When someone uses the feedback bubble, their report shows up in this inbox.', 'altima-feedback-bubble' );
	}
}
