<?php
/**
 * The Comments screen: a private "Reasoning check" column, a row action, a bulk action, a filter,
 * sorting by attention, and the visible queue with its countdown.
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Comments screen integration. Everything here is visible to staff only.
 */
class BetweenArguments_Comments_Screen {

	const COLUMN = 'betweenarguments';
	const ACTION = 'betweenarguments_check';
	const FILTER = 'betweenarguments_filter';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'current_screen', array( __CLASS__, 'screen' ) );
		add_action( 'admin_post_betweenarguments_check_comment', array( __CLASS__, 'handle_row_action' ) );
	}

	/**
	 * Adds the hooks for the Comments screen once WordPress knows which screen it is.
	 *
	 * @param WP_Screen $screen Screen.
	 */
	public static function screen( $screen ) {
		if ( 'edit-comments' !== $screen->id || ! current_user_can( BetweenArguments_Settings::CAP_COMMENTS ) ) {
			return;
		}
		add_filter( 'manage_edit-comments_columns', array( __CLASS__, 'columns' ) );
		add_filter( 'manage_edit-comments_sortable_columns', array( __CLASS__, 'sortable' ) );
		add_action( 'manage_comments_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'comment_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'bulk_actions-edit-comments', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-comments', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_action( 'restrict_manage_comments', array( __CLASS__, 'filter_dropdown' ) );
		add_filter( 'comments_list_table_query_args', array( __CLASS__, 'query_args' ) );
		add_action( 'admin_notices', array( __CLASS__, 'queue_box' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Scripts and styles.
	 */
	public static function enqueue() {
		wp_enqueue_style( 'betweenarguments-admin', BETWEENARGUMENTS_URL . 'assets/css/admin.css', array(), BETWEENARGUMENTS_VERSION );
		wp_enqueue_script( 'betweenarguments-comments', BETWEENARGUMENTS_URL . 'assets/js/comments.js', array( 'wp-api-fetch', 'wp-i18n' ), BETWEENARGUMENTS_VERSION, true );
		wp_set_script_translations( 'betweenarguments-comments', 'betweenarguments', BETWEENARGUMENTS_DIR . 'languages' );
		wp_add_inline_script(
			'betweenarguments-comments',
			'window.betweenargumentsComments = ' . wp_json_encode(
				array(
					'settingsUrl' => current_user_can( 'manage_options' ) ? admin_url( 'options-general.php?page=' . BetweenArguments_Admin::PAGE ) : '',
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Adds the column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function columns( $columns ) {
		$columns[ self::COLUMN ] = __( 'Reasoning check', 'betweenarguments' );
		return $columns;
	}

	/**
	 * Makes it sortable by attention.
	 *
	 * @param array $columns Sortable columns.
	 * @return array
	 */
	public static function sortable( $columns ) {
		$columns[ self::COLUMN ] = array( self::COLUMN, true );
		return $columns;
	}

	/**
	 * Prints a cell.
	 *
	 * @param string $column     Column.
	 * @param int    $comment_id Comment.
	 */
	public static function column( $column, $comment_id ) {
		if ( self::COLUMN === $column ) {
			echo self::cell_html( (int) $comment_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts in cell_html().
		}
	}

	/**
	 * Badge, details and state for one comment. Every value is escaped.
	 *
	 * @param int $comment_id Comment.
	 * @return string
	 */
	public static function cell_html( $comment_id ) {
		$state  = get_comment_meta( $comment_id, BetweenArguments_Comment_Queue::META_STATE, true );
		$result = get_comment_meta( $comment_id, BetweenArguments_Comment_Queue::META_RESULT, true );
		$error  = get_comment_meta( $comment_id, BetweenArguments_Comment_Queue::META_ERROR, true );
		$held   = (int) get_comment_meta( $comment_id, BetweenArguments_Comment_Queue::META_HELD, true );
		$out    = '';

		if ( 'queued' === $state ) {
			$out .= '<span class="betweenarguments-badge is-queued">' . esc_html__( 'Queued', 'betweenarguments' ) . '</span>';
		} elseif ( 'failed' === $state && is_array( $error ) ) {
			$out .= '<span class="betweenarguments-badge is-failed">' . esc_html__( 'Check failed', 'betweenarguments' ) . '</span>';
			if ( ! empty( $error['message'] ) ) {
				$out .= '<span class="betweenarguments-cell__note">' . esc_html( $error['message'] ) . '</span>';
			}
		}

		if ( is_array( $result ) && isset( $result['data'] ) ) {
			$assessment = BetweenArguments_Result::assess( $result['data'] );
			if ( 'queued' !== $state ) {
				$out .= self::badge( $assessment, $result['data'] );
			}
			$out .= '<details class="betweenarguments-details"><summary>' . esc_html__( 'Details', 'betweenarguments' ) . '<span class="screen-reader-text"> ' . esc_html__( 'of the reasoning check', 'betweenarguments' ) . '</span></summary>';
			if ( $held ) {
				$out .= '<p class="betweenarguments-held">' . esc_html__( 'Held for moderation by the automatic check because the tone was rude.', 'betweenarguments' ) . '</p>';
			}
			if ( $assessment['signals'] ) {
				$out .= '<p>' . esc_html__( 'Tone signals:', 'betweenarguments' ) . ' ' . esc_html( implode( ', ', $assessment['signals'] ) ) . '</p>';
			}
			$out .= BetweenArguments_Result::details_html( $result['data'] );
			if ( empty( $result['data']['tone'] ) ) {
				$out .= '<p class="betweenarguments-cell__note">' . esc_html__( 'This check had no tone ratings, which matter most for moderation. They need an account with tone ratings.', 'betweenarguments' ) . '</p>';
			}
			if ( ! empty( $result['checked_length'] ) && ! empty( $result['length'] ) && (int) $result['checked_length'] < (int) $result['length'] ) {
				/* translators: 1: characters checked, 2: characters in the comment. */
				$out .= '<p class="betweenarguments-cell__note">' . esc_html( sprintf( __( 'The comment was too long for the account, so the first %1$s of %2$s characters were checked.', 'betweenarguments' ), number_format_i18n( (int) $result['checked_length'] ), number_format_i18n( (int) $result['length'] ) ) ) . '</p>';
			}
			$out .= '<p class="betweenarguments-cell__note">' . esc_html(
				sprintf(
					/* translators: 1: time ago, 2: kind of check, 3: plan. */
					__( 'Checked %1$s ago · %2$s · %3$s', 'betweenarguments' ),
					human_time_diff( (int) $result['checked_at'] ),
					BetweenArguments_Result::mode_label( $result['mode'] ),
					BetweenArguments_Result::tier_label( $result['tier'] )
				)
			) . '</p>';
			$out .= '</details>';
		} elseif ( ! $state ) {
			$out .= '<span class="betweenarguments-badge is-none">' . esc_html__( 'Not checked', 'betweenarguments' ) . '</span>';
		}

		return '<div class="betweenarguments-cell" data-comment-id="' . esc_attr( $comment_id ) . '" data-state="' . esc_attr( $state ? $state : 'none' ) . '">' . $out . '</div>';
	}

	/**
	 * The compact badge for a checked comment.
	 *
	 * @param array $assessment From BetweenArguments_Result::assess().
	 * @param array $data       Result data.
	 * @return string
	 */
	private static function badge( $assessment, $data ) {
		if ( $assessment['rude'] ) {
			return '<span class="betweenarguments-badge is-high">' . esc_html__( 'Rude tone', 'betweenarguments' ) . '</span>';
		}
		if ( $assessment['personal_attack'] ) {
			return '<span class="betweenarguments-badge is-high">' . esc_html__( 'Personal attack', 'betweenarguments' ) . '</span>';
		}
		if ( BetweenArguments_Result::SOME === (int) $assessment['level'] ) {
			return '<span class="betweenarguments-badge is-some">' . esc_html__( 'Tone stands out', 'betweenarguments' ) . '</span>';
		}
		$label     = isset( $data['reasoning']['heading'] ) && $data['reasoning']['heading'] ? $data['reasoning']['heading'] : ( isset( $data['strength']['label'] ) ? $data['strength']['label'] : __( 'Checked', 'betweenarguments' ) );
		$fallacies = isset( $data['fallacies'] ) && is_array( $data['fallacies'] ) ? count( $data['fallacies'] ) : 0;
		$text      = $fallacies
			/* translators: 1: strength label, 2: number of fallacies. */
			? sprintf( _n( '%1$s · %2$s fallacy', '%1$s · %2$s fallacies', $fallacies, 'betweenarguments' ), $label, number_format_i18n( $fallacies ) )
			: $label;
		return '<span class="betweenarguments-badge is-ok">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Row action.
	 *
	 * @param array      $actions Actions.
	 * @param WP_Comment $comment Comment.
	 * @return array
	 */
	public static function row_actions( $actions, $comment ) {
		if ( ! current_user_can( 'edit_comment', $comment->comment_ID ) || ! in_array( $comment->comment_type, array( '', 'comment' ), true ) ) {
			return $actions;
		}
		$url   = wp_nonce_url( admin_url( 'admin-post.php?action=betweenarguments_check_comment&c=' . (int) $comment->comment_ID ), 'betweenarguments_check_comment_' . (int) $comment->comment_ID );
		$label = get_comment_meta( $comment->comment_ID, BetweenArguments_Comment_Queue::META_RESULT, true ) ? __( 'Check again', 'betweenarguments' ) : __( 'Check reasoning', 'betweenarguments' );

		$actions['betweenarguments'] = sprintf(
			'<a href="%1$s" class="betweenarguments-row-check" data-comment-id="%2$d" aria-label="%3$s">%4$s</a>',
			esc_url( $url ),
			(int) $comment->comment_ID,
			/* translators: %s: comment author. */
			esc_attr( sprintf( __( 'Check the reasoning of the comment by %s', 'betweenarguments' ), get_comment_author( $comment ) ) ),
			esc_html( $label )
		);
		return $actions;
	}

	/**
	 * Row action without JavaScript: queue the comment, run what is due, and return.
	 */
	public static function handle_row_action() {
		$id = isset( $_GET['c'] ) ? absint( $_GET['c'] ) : 0;
		check_admin_referer( 'betweenarguments_check_comment_' . $id );
		if ( ! current_user_can( BetweenArguments_Settings::CAP_COMMENTS ) || ! current_user_can( 'edit_comment', $id ) ) {
			wp_die( esc_html__( 'You may not check this comment.', 'betweenarguments' ), 403 );
		}
		BetweenArguments_Comment_Queue::enqueue( array( $id ), 'manual' );
		BetweenArguments_Comment_Queue::process( 15, 1 );
		wp_safe_redirect( add_query_arg( 'betweenarguments_queued', 1, wp_get_referer() ? wp_get_referer() : admin_url( 'edit-comments.php' ) ) . '#comment-' . $id );
		exit;
	}

	/**
	 * Bulk action.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		$actions[ self::ACTION ] = __( 'Check reasoning', 'betweenarguments' );
		return $actions;
	}

	/**
	 * Handles the bulk action: queues the comments; the queue box then shows progress.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Action.
	 * @param int[]  $ids      Comment IDs.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( self::ACTION !== $action ) {
			return $redirect;
		}
		$allowed = array();
		foreach ( (array) $ids as $id ) {
			if ( current_user_can( 'edit_comment', (int) $id ) ) {
				$allowed[] = (int) $id;
			}
		}
		$count = BetweenArguments_Comment_Queue::enqueue( $allowed, 'manual' );
		return add_query_arg( 'betweenarguments_queued', $count, $redirect );
	}

	/**
	 * Filter dropdown above the list.
	 */
	public static function filter_dropdown() {
		$current = isset( $_GET[ self::FILTER ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A list filter, read only.
		$options = array(
			''          => __( 'All reasoning checks', 'betweenarguments' ),
			'attention' => __( 'Needs attention', 'betweenarguments' ),
			'rude'      => __( 'Rude tone', 'betweenarguments' ),
			'checked'   => __( 'Checked', 'betweenarguments' ),
			'unchecked' => __( 'Not checked', 'betweenarguments' ),
			'queued'    => __( 'Queued', 'betweenarguments' ),
			'failed'    => __( 'Check failed', 'betweenarguments' ),
		);
		echo '<label class="screen-reader-text" for="betweenarguments-filter">' . esc_html__( 'Filter by reasoning check', 'betweenarguments' ) . '</label>';
		echo '<select name="' . esc_attr( self::FILTER ) . '" id="betweenarguments-filter">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Applies the filter and the sorting to the list query.
	 *
	 * @param array $args WP_Comment_Query arguments.
	 * @return array
	 */
	public static function query_args( $args ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- List filters and sorting, read only.
		$filter  = isset( $_GET[ self::FILTER ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER ] ) ) : '';
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '';
		// phpcs:enable
		$meta = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : array();

		$state = BetweenArguments_Comment_Queue::META_STATE;
		switch ( $filter ) {
			case 'attention':
				$meta[] = array(
					'key'     => BetweenArguments_Comment_Queue::META_ATTENTION,
					'value'   => 1,
					'compare' => '>=',
					'type'    => 'NUMERIC',
				);
				break;
			case 'rude':
				$meta[] = array(
					'key'   => BetweenArguments_Comment_Queue::META_RUDE,
					'value' => '1',
				);
				break;
			case 'checked':
				$meta[] = array(
					'key'     => BetweenArguments_Comment_Queue::META_RESULT,
					'compare' => 'EXISTS',
				);
				break;
			case 'unchecked':
				$meta[] = array(
					'key'     => $state,
					'compare' => 'NOT EXISTS',
				);
				break;
			case 'queued':
			case 'failed':
				$meta[] = array(
					'key'   => $state,
					'value' => $filter,
				);
				break;
		}

		if ( self::COLUMN === $orderby ) {
			$meta['betweenarguments_order'] = array(
				'relation'                   => 'OR',
				'betweenarguments_attention' => array(
					'key'     => BetweenArguments_Comment_Queue::META_ATTENTION,
					'type'    => 'NUMERIC',
					'compare' => 'EXISTS',
				),
				array(
					'key'     => BetweenArguments_Comment_Queue::META_ATTENTION,
					'compare' => 'NOT EXISTS',
				),
			);
			$args['orderby']                = array(
				'betweenarguments_attention' => isset( $args['order'] ) && 'ASC' === strtoupper( $args['order'] ) ? 'ASC' : 'DESC',
				'comment_date_gmt'           => 'DESC',
			);
		}

		if ( $meta ) {
			$args['meta_query'] = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only when a moderator filters or sorts by the check.
		}
		return $args;
	}

	/**
	 * The queue box above the list. The script keeps it current and advances the queue while the page is open.
	 */
	public static function queue_box() {
		$state = BetweenArguments_Comment_Queue::state();
		?>
		<div id="betweenarguments-queue" class="notice notice-info betweenarguments-queue" <?php echo $state['queued'] > 0 || $state['paused'] ? '' : 'hidden'; ?> data-state="<?php echo esc_attr( wp_json_encode( $state ) ); ?>">
			<p class="betweenarguments-queue__line" role="status" aria-live="polite">
				<?php
				/* translators: %s: number of comments. */
				echo esc_html( sprintf( _n( '%s comment is waiting for a reasoning check.', '%s comments are waiting for a reasoning check.', $state['queued'], 'betweenarguments' ), number_format_i18n( $state['queued'] ) ) );
				?>
			</p>
			<p class="betweenarguments-queue__timer"></p>
			<p class="betweenarguments-queue__hint"></p>
			<p class="betweenarguments-queue__actions"></p>
		</div>
		<?php
	}
}
