<?php
/**
 * The queue of comments waiting for a check, shared by the row action, the bulk action and the
 * optional automatic check of new comments. It respects the wait between checks that Free and Plus
 * accounts have, runs from WP-Cron in the background, and is also advanced by the Comments screen
 * while a moderator has it open.
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Comment meta holds the state, so the queue needs no table of its own:
 *
 * - _betweenarguments_state: queued, checked or failed.
 * - _betweenarguments_queued_at: order in the queue.
 * - _betweenarguments_result: the stored result (array).
 * - _betweenarguments_attention: 0, 1 or 2, for sorting and filtering.
 * - _betweenarguments_rude: 1 when the tone was rude.
 * - _betweenarguments_error: the last error (array).
 * - _betweenarguments_attempts: failed attempts for temporary errors.
 * - _betweenarguments_source: manual or auto.
 * - _betweenarguments_held: time the automatic check held the comment for moderation.
 */
class BetweenArguments_Comment_Queue {

	const CRON_HOOK = 'betweenarguments_process_queue';
	const LOCK      = 'betweenarguments_queue_lock';
	const PAUSE     = 'betweenarguments_queue_pause';

	const META_STATE     = '_betweenarguments_state';
	const META_QUEUED_AT = '_betweenarguments_queued_at';
	const META_RESULT    = '_betweenarguments_result';
	const META_ATTENTION = '_betweenarguments_attention';
	const META_RUDE      = '_betweenarguments_rude';
	const META_ERROR     = '_betweenarguments_error';
	const META_ATTEMPTS  = '_betweenarguments_attempts';
	const META_SOURCE    = '_betweenarguments_source';
	const META_HELD      = '_betweenarguments_held';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'cron' ) );
		add_action( 'comment_post', array( __CLASS__, 'on_new_comment' ), 20, 2 );
	}

	/**
	 * A new comment arrived. With the automatic check on, queue it and let WP-Cron run the check in a
	 * separate request, so the commenter never waits for BetweenArguments.
	 *
	 * @param int        $comment_id Comment.
	 * @param int|string $approved   1, 0 or 'spam'.
	 */
	public static function on_new_comment( $comment_id, $approved ) {
		if ( ! BetweenArguments_Settings::get( 'auto_check_comments' ) || 'spam' === $approved || 'trash' === $approved ) {
			return;
		}
		if ( 'guest' === BetweenArguments_Credentials::for_comments()['scope'] ) {
			return; // Comment checks need a connected account; see BetweenArguments_Service::status().
		}
		$comment = get_comment( $comment_id );
		if ( ! $comment || ! in_array( $comment->comment_type, array( '', 'comment' ), true ) ) {
			return;
		}
		/**
		 * Filters whether a new comment is checked automatically.
		 *
		 * @param bool       $check   Whether to queue it.
		 * @param WP_Comment $comment The comment.
		 */
		if ( ! apply_filters( 'betweenarguments_auto_check_comment', true, $comment ) ) {
			return;
		}
		self::enqueue( array( (int) $comment_id ), 'auto' );
	}

	/**
	 * Adds comments to the end of the queue and schedules processing.
	 *
	 * @param int[]  $ids    Comment IDs.
	 * @param string $source manual or auto.
	 * @return int Number queued.
	 */
	public static function enqueue( $ids, $source = 'manual' ) {
		$count = 0;
		$base  = (int) round( microtime( true ) * 1000 );
		foreach ( array_values( array_unique( array_map( 'intval', $ids ) ) ) as $i => $id ) {
			if ( $id <= 0 || ! get_comment( $id ) ) {
				continue;
			}
			update_comment_meta( $id, self::META_STATE, 'queued' );
			update_comment_meta( $id, self::META_QUEUED_AT, $base + $i );
			update_comment_meta( $id, self::META_SOURCE, 'auto' === $source ? 'auto' : 'manual' );
			delete_comment_meta( $id, self::META_ATTEMPTS );
			++$count;
		}
		if ( $count ) {
			if ( 'manual' === $source ) {
				// A moderator asking again lifts a pause caused by a temporary condition.
				delete_option( self::PAUSE );
			}
			self::schedule( BetweenArguments_Credentials::wait_remaining( BetweenArguments_Credentials::for_comments() ) );
		}
		return $count;
	}

	/**
	 * Removes every comment from the queue.
	 *
	 * @return int Number removed.
	 */
	public static function cancel() {
		$ids = self::queued_ids( 0 );
		foreach ( $ids as $id ) {
			$had_result = get_comment_meta( $id, self::META_RESULT, true );
			if ( $had_result ) {
				update_comment_meta( $id, self::META_STATE, 'checked' );
			} else {
				delete_comment_meta( $id, self::META_STATE );
			}
			delete_comment_meta( $id, self::META_QUEUED_AT );
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
		delete_option( self::PAUSE );
		return count( $ids );
	}

	/**
	 * Queued comment IDs in queue order.
	 *
	 * @param int $limit Maximum, 0 for all.
	 * @return int[]
	 */
	public static function queued_ids( $limit = 100 ) {
		$query = new WP_Comment_Query();
		$ids   = $query->query(
			array(
				'fields'     => 'ids',
				'status'     => 'all',
				'number'     => $limit ? $limit : '',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Small, indexed by meta key; only runs for the queue.
					'state' => array(
						'key'   => self::META_STATE,
						'value' => 'queued',
					),
					'order' => array(
						'key'     => self::META_QUEUED_AT,
						'type'    => 'NUMERIC',
						'compare' => 'EXISTS',
					),
				),
				'orderby'    => 'order',
				'order'      => 'ASC',
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Number of queued comments.
	 *
	 * @return int
	 */
	public static function count() {
		$query = new WP_Comment_Query();
		return (int) $query->query(
			array(
				'count'      => true,
				'status'     => 'all',
				'meta_key'   => self::META_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => 'queued', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
	}

	/**
	 * Schedules the next run.
	 *
	 * @param int $delay Seconds from now.
	 */
	public static function schedule( $delay = 0 ) {
		$when = time() + max( 0, (int) $delay );
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( $next && abs( $next - $when ) <= 2 ) {
			return;
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_schedule_single_event( $when, self::CRON_HOOK );
	}

	/**
	 * WP-Cron entry point.
	 */
	public static function cron() {
		self::process( 50, 25 );
	}

	/**
	 * The current pause, or null. Pauses come from limits that only time or the site owner can lift.
	 *
	 * @return array|null { code, message, until }
	 */
	public static function pause() {
		$pause = get_option( self::PAUSE, null );
		if ( ! is_array( $pause ) ) {
			return null;
		}
		if ( ! empty( $pause['until'] ) && (int) $pause['until'] <= time() ) {
			delete_option( self::PAUSE );
			return null;
		}
		return $pause;
	}

	/**
	 * Checks queued comments until the queue is empty, a wait starts, or the time budget is spent.
	 *
	 * @param int $budget Seconds to spend at most (roughly; one check can run over).
	 * @param int $max    Most checks in this run.
	 * @return array { checked: int[], state: array }
	 */
	public static function process( $budget = 20, $max = 10 ) {
		$checked = array();
		if ( ! self::lock() ) {
			return array(
				'checked' => $checked,
				'state'   => self::state(),
			);
		}
		$started = time();
		$done    = 0;
		try {
			while ( $done < $max && ( time() - $started ) < $budget ) {
				if ( self::pause() ) {
					break;
				}
				$cred = BetweenArguments_Credentials::for_comments();
				if ( 'guest' === $cred['scope'] ) {
					// Comment checks run from this server, so they need the site's own account or token:
					// guest checks from a server would share one allowance with every site on the host.
					break;
				}
				$wait = BetweenArguments_Credentials::wait_remaining( $cred );
				if ( $wait > 0 ) {
					break;
				}
				$ids = self::queued_ids( 1 );
				if ( ! $ids ) {
					break;
				}
				$outcome = self::check_one( $ids[0], $cred );
				if ( 'stop' === $outcome ) {
					break;
				}
				++$done;
				if ( 'done' === $outcome ) {
					$checked[] = $ids[0];
				}
			}
		} finally {
			self::unlock();
		}

		if ( self::count() > 0 && 'guest' !== BetweenArguments_Credentials::for_comments()['scope'] ) {
			$pause = self::pause();
			if ( $pause && ! empty( $pause['until'] ) ) {
				self::schedule( (int) $pause['until'] - time() );
			} elseif ( ! $pause ) {
				self::schedule( max( 1, BetweenArguments_Credentials::wait_remaining( BetweenArguments_Credentials::for_comments() ) ) );
			}
		}

		return array(
			'checked' => $checked,
			'state'   => self::state(),
		);
	}

	/**
	 * Takes the processing lock. add_option() fails when the row exists, which makes it atomic.
	 *
	 * @return bool
	 */
	private static function lock() {
		if ( add_option( self::LOCK, time(), '', false ) ) {
			return true;
		}
		$since = (int) get_option( self::LOCK, 0 );
		if ( $since && $since < time() - 300 ) {
			delete_option( self::LOCK );
			return add_option( self::LOCK, time(), '', false );
		}
		return false;
	}

	/**
	 * Releases the lock.
	 */
	private static function unlock() {
		delete_option( self::LOCK );
	}

	/**
	 * Mode for comment checks: tone when the account has it, because tone matters most for moderation.
	 *
	 * @param array $cred Credential.
	 * @return string
	 */
	public static function mode_for( $cred ) {
		$status = BetweenArguments_Service::status( $cred );
		$modes  = isset( $status['account']['modes'] ) ? (array) $status['account']['modes'] : array( 'quick' );
		return in_array( 'tone', $modes, true ) ? 'tone' : 'quick';
	}

	/**
	 * Checks one comment.
	 *
	 * @param int   $id   Comment ID.
	 * @param array $cred Credential.
	 * @return string done, skip (removed or failed, go on), retry (still queued, try again now) or stop (wait or pause).
	 */
	public static function check_one( $id, $cred ) {
		$comment = get_comment( $id );
		if ( ! $comment || in_array( $comment->comment_approved, array( 'spam', 'trash' ), true ) ) {
			if ( $comment ) {
				delete_comment_meta( $id, self::META_STATE );
			}
			return 'skip';
		}
		$text = BetweenArguments_Text::from_html( $comment->comment_content );
		if ( '' === $text ) {
			self::fail( $id, 'text_required', __( 'The comment has no text to check.', 'betweenarguments' ) );
			return 'skip';
		}

		$status = BetweenArguments_Service::status( $cred );
		if ( ! empty( $status['reconnect'] ) ) {
			return 'stop';
		}
		$mode   = self::mode_for( $cred );
		$limit  = isset( $status['account']['max_length'] ) ? (int) $status['account']['max_length'] : 0;
		$length = BetweenArguments_Text::length( $text );
		$sent   = ( $limit > 0 && $length > $limit ) ? BetweenArguments_Text::first_part( $text, $limit ) : $text;

		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$response = BetweenArguments_Service::check( $cred, $sent, $mode );
			$body     = $response['body'];
			$code     = isset( $body['code'] ) ? (string) $body['code'] : '';

			if ( 200 === $response['status'] && isset( $body['data'] ) && is_array( $body['data'] ) ) {
				self::store( $id, $comment, $body, $mode, $length, BetweenArguments_Text::length( $sent ) );
				return 'done';
			}
			if ( 'text_too_long' === $code && ! empty( $body['limit'] ) && BetweenArguments_Text::length( $sent ) > (int) $body['limit'] ) {
				$sent = BetweenArguments_Text::first_part( $text, (int) $body['limit'] );
				continue;
			}
			if ( 'plan_required' === $code && 'quick' !== $mode ) {
				$mode = 'quick';
				continue;
			}
			if ( 'invalid_token' === $code ) {
				// The site's token was revoked: stop until someone reconnects.
				return 'stop';
			}
			break;
		}

		switch ( $code ) {
			case 'cooldown':
			case 'analysis_in_progress':
				if ( ! BetweenArguments_Credentials::wait_remaining( $cred ) ) {
					BetweenArguments_Credentials::set_wait( $cred, $response['retry_after'] ? $response['retry_after'] : 10 );
				}
				return 'stop';
			case 'rate_limited':
				BetweenArguments_Credentials::set_wait( $cred, $response['retry_after'] ? $response['retry_after'] : 600 );
				return 'stop';
			case 'monthly_limit_reached':
			case 'deep_limit_reached':
				self::set_pause( $code, isset( $body['message'] ) ? $body['message'] : '', isset( $body['resets_at'] ) ? strtotime( $body['resets_at'] ) : time() + DAY_IN_SECONDS );
				return 'stop';
			case 'subscription_required':
			case 'analysis_access_paused':
				self::set_pause( $code, isset( $body['message'] ) ? $body['message'] : '', 0 );
				return 'stop';
			case 'text_required':
			case 'invalid_request':
			case 'invalid_mode':
			case 'not_found':
			case 'request_too_large':
			case 'plan_required':
			case 'text_too_long':
				self::fail( $id, $code, isset( $body['message'] ) ? $body['message'] : '' );
				return 'skip';
			default:
				// analysis_unavailable, server_error, network trouble and any code the plugin does not know:
				// a temporary failure. Try again later, three times at most.
				$attempts = (int) get_comment_meta( $id, self::META_ATTEMPTS, true ) + 1;
				if ( $attempts >= 3 ) {
					self::fail( $id, $code, isset( $body['message'] ) ? $body['message'] : '' );
					return 'skip';
				}
				update_comment_meta( $id, self::META_ATTEMPTS, $attempts );
				update_comment_meta( $id, self::META_QUEUED_AT, (int) round( microtime( true ) * 1000 ) );
				BetweenArguments_Credentials::set_wait( $cred, 30 * $attempts );
				return 'stop';
		}
	}

	/**
	 * Stores a result, and holds the comment when that opt-in setting applies.
	 *
	 * @param int        $id       Comment ID.
	 * @param WP_Comment $comment  Comment.
	 * @param array      $body     Check response body.
	 * @param string     $mode     Mode used.
	 * @param int        $length   Full length of the comment's text.
	 * @param int        $sent_len Length that was checked.
	 */
	private static function store( $id, $comment, $body, $mode, $length, $sent_len ) {
		$data       = $body['data'];
		$assessment = BetweenArguments_Result::assess( $data );
		$result     = array(
			'checked_at'     => time(),
			'mode'           => $mode,
			'tier'           => isset( $body['account']['tier'] ) ? sanitize_key( $body['account']['tier'] ) : '',
			'length'         => $length,
			'checked_length' => $sent_len,
			'data'           => $data,
			'assessment'     => $assessment,
		);
		update_comment_meta( $id, self::META_RESULT, wp_slash( $result ) );
		update_comment_meta( $id, self::META_ATTENTION, (int) $assessment['level'] );
		update_comment_meta( $id, self::META_RUDE, $assessment['rude'] ? 1 : 0 );
		update_comment_meta( $id, self::META_STATE, 'checked' );
		delete_comment_meta( $id, self::META_QUEUED_AT );
		delete_comment_meta( $id, self::META_ERROR );
		delete_comment_meta( $id, self::META_ATTEMPTS );

		$auto = 'auto' === get_comment_meta( $id, self::META_SOURCE, true );
		if ( $auto && $assessment['rude'] && BetweenArguments_Settings::get( 'hold_rude_comments' ) && '1' === (string) $comment->comment_approved ) {
			wp_set_comment_status( $id, 'hold' );
			update_comment_meta( $id, self::META_HELD, time() );
		}
	}

	/**
	 * Marks a comment as failed.
	 *
	 * @param int    $id      Comment ID.
	 * @param string $code    Error code.
	 * @param string $message Message from the service.
	 */
	private static function fail( $id, $code, $message ) {
		update_comment_meta(
			$id,
			self::META_ERROR,
			wp_slash(
				array(
					'code'    => sanitize_key( $code ),
					'message' => sanitize_text_field( $message ),
					'at'      => time(),
				)
			)
		);
		update_comment_meta( $id, self::META_STATE, 'failed' );
		delete_comment_meta( $id, self::META_QUEUED_AT );
		delete_comment_meta( $id, self::META_ATTEMPTS );
	}

	/**
	 * Pauses the queue.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message from the service.
	 * @param int    $until   Timestamp, 0 until a moderator resumes.
	 */
	private static function set_pause( $code, $message, $until ) {
		update_option(
			self::PAUSE,
			array(
				'code'    => sanitize_key( $code ),
				'message' => sanitize_text_field( $message ),
				'until'   => (int) $until,
			),
			false
		);
	}

	/**
	 * What the Comments screen shows about the queue.
	 *
	 * @return array
	 */
	public static function state() {
		$cred   = BetweenArguments_Credentials::for_comments();
		$status = BetweenArguments_Service::status( $cred );
		$count  = self::count();
		$guest  = 'guest' === $cred['scope'];
		$wait   = BetweenArguments_Credentials::wait_remaining( $cred );
		$pause  = self::pause();
		$tier   = isset( $status['account']['tier'] ) ? $status['account']['tier'] : 'guest';
		$cool   = isset( $status['account']['cooldown'] ) ? (int) $status['account']['cooldown'] : 0;
		$next   = wp_next_scheduled( self::CRON_HOOK );

		return array(
			'queued'     => $count,
			'ids'        => self::queued_ids( 200 ),
			'wait'       => $wait,
			'cooldown'   => $cool,
			'tier'       => $tier,
			'tierLabel'  => BetweenArguments_Result::tier_label( $tier, $status['plans'] ),
			'mode'       => $guest ? 'quick' : self::mode_for( $cred ),
			'connected'  => ! $guest,
			'paused'     => $pause,
			'nextRun'    => $next ? max( 0, $next - time() ) : null,
			'upgrade'    => $status['upgrade'],
			'apiUrl'     => isset( $status['urls']['api'] ) ? $status['urls']['api'] : '',
			'reconnect'  => BetweenArguments_Credentials::needs_reconnect( 'site' ),
			'connection' => $status['connection'],
		);
	}
}
