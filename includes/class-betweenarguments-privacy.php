<?php
/**
 * Privacy tools: suggested privacy policy text, and the personal data exporter and eraser for
 * the check results stored with comments.
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Privacy integration.
 */
class BetweenArguments_Privacy {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * Suggested text for Settings → Privacy → Policy Guide.
	 */
	public static function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content  = '<p class="privacy-policy-tutorial">' . esc_html__( 'This text describes the BetweenArguments plugin. Keep the paragraphs for the features you have turned on.', 'betweenarguments' ) . '</p>';
		$content .= '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'betweenarguments' ) . ' </strong>';
		$content .= esc_html__( 'We use BetweenArguments (betweenarguments.com) to check the reasoning of posts before we publish them. When an editor runs a check, the text of the post is sent to BetweenArguments, from our server or, when the site is not connected to an account, from the editor’s browser.', 'betweenarguments' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Our moderators may also use BetweenArguments to check the reasoning and tone of comments. When a comment is checked, its text, without your name, e-mail address or IP address, is sent from our server to BetweenArguments, which uses an analysis service of its own to rate it. The result is stored with the comment and seen only by our staff; it is never shown publicly. You can ask us to export or erase it with your other comment data.', 'betweenarguments' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Our comment form may offer a “Check my reasoning” button. If you press it, your browser sends the text you wrote directly to BetweenArguments, which also receives your IP address as with any website. We do not see or store the result.', 'betweenarguments' ) . '</p>';
		$content .= '<p>' . sprintf(
			/* translators: %s: link to the BetweenArguments privacy policy. */
			esc_html__( 'See the BetweenArguments privacy policy: %s', 'betweenarguments' ),
			'<a href="https://betweenarguments.com/privacy">https://betweenarguments.com/privacy</a>'
		) . '</p>';
		wp_add_privacy_policy_content( __( 'BetweenArguments', 'betweenarguments' ), wp_kses_post( $content ) );
	}

	/**
	 * Registers the exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['betweenarguments'] = array(
			'exporter_friendly_name' => __( 'BetweenArguments comment checks', 'betweenarguments' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Registers the eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['betweenarguments'] = array(
			'eraser_friendly_name' => __( 'BetweenArguments comment checks', 'betweenarguments' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Comments by an e-mail address that carry a check, one page at a time.
	 *
	 * @param string $email E-mail address.
	 * @param int    $page  Page, from 1.
	 * @return WP_Comment[]
	 */
	private static function comments( $email, $page ) {
		return get_comments(
			array(
				'author_email' => $email,
				'number'       => 100,
				'paged'        => $page,
				'status'       => 'all',
				'meta_key'     => BetweenArguments_Comment_Queue::META_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'orderby'      => 'comment_ID',
				'order'        => 'ASC',
			)
		);
	}

	/**
	 * Exports the stored checks of a person's comments.
	 *
	 * @param string $email E-mail address.
	 * @param int    $page  Page.
	 * @return array
	 */
	public static function export( $email, $page = 1 ) {
		$items    = array();
		$comments = self::comments( $email, (int) $page );
		foreach ( $comments as $comment ) {
			$result = get_comment_meta( $comment->comment_ID, BetweenArguments_Comment_Queue::META_RESULT, true );
			if ( ! is_array( $result ) || empty( $result['data'] ) ) {
				continue;
			}
			$data      = $result['data'];
			$fallacies = array();
			foreach ( isset( $data['fallacies'] ) ? (array) $data['fallacies'] : array() as $fallacy ) {
				$fallacies[] = isset( $fallacy['title'] ) ? $fallacy['title'] : '';
			}
			$tone = array();
			foreach ( isset( $data['tone']['highlights'] ) ? (array) $data['tone']['highlights'] : array() as $item ) {
				$tone[] = ( isset( $item['title'] ) ? $item['title'] : '' ) . ': ' . ( isset( $item['label'] ) ? $item['label'] : '' );
			}
			$items[] = array(
				'group_id'    => 'betweenarguments-comment-checks',
				'group_label' => __( 'BetweenArguments comment checks', 'betweenarguments' ),
				'item_id'     => 'betweenarguments-comment-' . $comment->comment_ID,
				'data'        => array(
					array(
						'name'  => __( 'Comment', 'betweenarguments' ),
						'value' => get_comment_link( $comment ),
					),
					array(
						'name'  => __( 'Checked', 'betweenarguments' ),
						'value' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $result['checked_at'] ),
					),
					array(
						'name'  => __( 'Strength', 'betweenarguments' ),
						'value' => isset( $data['reasoning']['heading'] ) && $data['reasoning']['heading'] ? $data['reasoning']['heading'] : ( isset( $data['strength']['label'] ) ? $data['strength']['label'] : '' ),
					),
					array(
						'name'  => __( 'Likely fallacies', 'betweenarguments' ),
						'value' => implode( ', ', $fallacies ),
					),
					array(
						'name'  => __( 'Tone', 'betweenarguments' ),
						'value' => implode( ', ', $tone ),
					),
				),
			);
		}
		return array(
			'data' => $items,
			'done' => count( $comments ) < 100,
		);
	}

	/**
	 * Erases the stored checks of a person's comments.
	 *
	 * @param string $email E-mail address.
	 * @param int    $page  Page.
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		unset( $page ); // Each pass removes what it finds, so the first page is always the next one.
		$comments = self::comments( $email, 1 );
		$removed  = 0;
		foreach ( $comments as $comment ) {
			foreach ( array( 'STATE', 'QUEUED_AT', 'RESULT', 'ATTENTION', 'RUDE', 'ERROR', 'ATTEMPTS', 'SOURCE', 'HELD' ) as $key ) {
				delete_comment_meta( $comment->comment_ID, constant( 'BetweenArguments_Comment_Queue::META_' . $key ) );
			}
			++$removed;
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $comments ) < 100,
		);
	}
}
