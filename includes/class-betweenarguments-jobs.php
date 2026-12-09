<?php
/**
 * Background jobs for deep reviews, which can take two minutes: longer than many hosts let a
 * browser request live. The browser starts a job and polls it; the work runs in a separate request.
 *
 * A Premium review is written in the background by the service itself (contract: "Background
 * reviews"). The job then sends the check with "poll": true, gets 202 with a pending review within
 * seconds, and moves to the state "review". From there each poll of the browser asks the service
 * once, at most every retry_after seconds, so no PHP request runs long. After ten minutes the job
 * gives up and leaves the link to the review on the site.
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Starts, runs and reports background checks.
 */
class BetweenArguments_Jobs {

	const AJAX_ACTION = 'betweenarguments_run_job';
	const CRON_HOOK   = 'betweenarguments_run_job';
	const TTL         = HOUR_IN_SECONDS;

	/**
	 * How long a review written in the background is collected before the job gives up (contract: ten minutes).
	 */
	const REVIEW_MAX_AGE = 600;

	/**
	 * Hooks.
	 */
	public static function init() {
		// The loopback request carries no cookies, so the job's own secret authorizes it.
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'handle_loopback' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( __CLASS__, 'handle_loopback' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run' ) );
	}

	/**
	 * Creates a job and starts it in the background.
	 *
	 * @param array $job { user, scope, text, mode, post_id, check_scope, poll }.
	 * @return string Job ID.
	 */
	public static function start( $job ) {
		$id  = self::new_id();
		$job = array_merge(
			$job,
			array(
				'secret'  => wp_generate_password( 32, false, false ),
				'state'   => 'queued',
				'created' => time(),
				'started' => 0,
			)
		);
		self::save( $id, $job );
		self::remember_pending( $job, $id );

		// A cron event as a second route in case the loopback below is blocked by the host.
		wp_schedule_single_event( time(), self::CRON_HOOK, array( $id ) );
		self::spawn( $id, $job['secret'] );
		return $id;
	}

	/**
	 * Creates a job for a review the service already writes in the background: a check answered 202
	 * at once (a Premium tone check of a text with several arguments, for example).
	 *
	 * @param array $job     { user, scope, text, mode, post_id, check_scope }.
	 * @param array $pending The `pending` object of the answer.
	 * @return string Job ID.
	 */
	public static function adopt( $job, $pending ) {
		$id  = self::new_id();
		$job = array_merge(
			$job,
			array(
				'secret'  => wp_generate_password( 32, false, false ),
				'state'   => 'review',
				'created' => time(),
				'started' => time(),
				'review'  => self::pending( $pending, null ),
			)
		);
		self::save( $id, $job );
		self::remember_pending( $job, $id );
		return $id;
	}

	/**
	 * A random job ID.
	 *
	 * @return string
	 */
	private static function new_id() {
		return strtolower( wp_generate_password( 20, false, false ) );
	}

	/**
	 * Stores a job.
	 *
	 * @param string $id  Job ID.
	 * @param array  $job Job.
	 */
	private static function save( $id, $job ) {
		set_transient( 'betweenarguments_job_' . $id, $job, self::TTL );
	}

	/**
	 * Transient key of the job a user has running for a post, so a reopened editor picks it up again.
	 *
	 * @param int $user_id User.
	 * @param int $post_id Post.
	 * @return string
	 */
	private static function pending_key( $user_id, $post_id ) {
		return 'betweenarguments_pending_' . substr( md5( (int) $user_id . '|' . (int) $post_id ), 0, 16 );
	}

	/**
	 * Remembers the job a user runs for a post.
	 *
	 * @param array  $job Job.
	 * @param string $id  Job ID.
	 */
	private static function remember_pending( $job, $id ) {
		if ( ! empty( $job['post_id'] ) && ! empty( $job['user'] ) ) {
			set_transient( self::pending_key( $job['user'], $job['post_id'] ), $id, self::TTL );
		}
	}

	/**
	 * The job a user still has for a post: running, or finished but not yet shown. Null when none.
	 *
	 * @param int $user_id User.
	 * @param int $post_id Post.
	 * @return array|null { job: ID, state, mode, scope, length, elapsed, review }.
	 */
	public static function pending_for( $user_id, $post_id ) {
		if ( ! $user_id || ! $post_id ) {
			return null;
		}
		$id  = get_transient( self::pending_key( $user_id, $post_id ) );
		$job = is_string( $id ) ? self::get( $id ) : null;
		if ( ! $job || (int) $job['user'] !== (int) $user_id ) {
			return null;
		}
		return array_merge( array( 'job' => $id ), self::progress( $job ) );
	}

	/**
	 * Forgets the job a user had for a post, once its outcome reached the browser.
	 *
	 * @param string $id  Job ID.
	 * @param array  $job Job.
	 */
	public static function shown( $id, $job ) {
		if ( empty( $job['post_id'] ) || empty( $job['user'] ) ) {
			return;
		}
		$key = self::pending_key( $job['user'], $job['post_id'] );
		if ( get_transient( $key ) === $id ) {
			delete_transient( $key );
		}
	}

	/**
	 * What the browser may know about a job that is not done: no text, no secret, no service IDs it does not need.
	 *
	 * @param array $job Job.
	 * @return array { state, mode, scope, length, elapsed, review }.
	 */
	public static function progress( $job ) {
		$review = null;
		if ( ! empty( $job['review'] ) ) {
			$review = array(
				'status'      => $job['review']['status'],
				'message'     => $job['review']['message'],
				'report_url'  => $job['review']['report_url'],
				'retry_after' => $job['review']['retry_after'],
				'elapsed'     => max( 0, time() - (int) $job['review']['since'] ),
			);
		}
		return array(
			'state'   => $job['state'],
			'mode'    => isset( $job['mode'] ) ? $job['mode'] : 'deep',
			'scope'   => isset( $job['check_scope'] ) ? $job['check_scope'] : 'post',
			'length'  => isset( $job['length'] ) ? (int) $job['length'] : 0,
			'elapsed' => time() - (int) $job['created'],
			'review'  => $review,
		);
	}

	/**
	 * A pending review from the service, cleaned up. The first one sets the time collecting began.
	 *
	 * @param array      $pending  The `pending` object.
	 * @param array|null $previous What the job knew before.
	 * @return array { id, status, message, report_url, retry_after, since, next }.
	 */
	public static function pending( $pending, $previous ) {
		$pending = is_array( $pending ) ? $pending : array();
		$retry   = isset( $pending['retry_after'] ) && is_numeric( $pending['retry_after'] ) ? (int) $pending['retry_after'] : 5;
		$retry   = min( 30, max( 2, $retry ) );
		$url     = isset( $pending['report_url'] ) && is_string( $pending['report_url'] ) && preg_match( '#^https?://#i', $pending['report_url'] ) ? esc_url_raw( $pending['report_url'] ) : '';
		if ( '' === $url && $previous ) {
			$url = $previous['report_url'];
		}
		$id = isset( $pending['id'] ) && ( is_int( $pending['id'] ) || is_string( $pending['id'] ) ) ? (string) $pending['id'] : '';
		return array(
			'id'          => '' !== $id ? $id : ( $previous ? $previous['id'] : '' ),
			'status'      => isset( $pending['status'] ) ? sanitize_key( (string) $pending['status'] ) : 'queued',
			'message'     => isset( $pending['message'] ) ? sanitize_text_field( (string) $pending['message'] ) : '',
			'report_url'  => $url,
			'retry_after' => $retry,
			'since'       => $previous ? (int) $previous['since'] : time(),
			'next'        => time() + $retry,
		);
	}

	/**
	 * Fires a non-blocking request to this site that runs the job.
	 *
	 * @param string $id     Job ID.
	 * @param string $secret Job secret.
	 */
	private static function spawn( $id, $secret ) {
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter, as used by WP-Cron.
				'body'      => array(
					'action' => self::AJAX_ACTION,
					'job'    => $id,
					'key'    => $secret,
				),
			)
		);
	}

	/**
	 * The loopback request.
	 */
	public static function handle_loopback() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Authorized by the job's random secret; the request has no user session.
		$id  = isset( $_POST['job'] ) ? sanitize_key( wp_unslash( $_POST['job'] ) ) : '';
		$key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		// phpcs:enable
		$job = self::get( $id );
		if ( ! $job || '' === $key || ! hash_equals( $job['secret'], $key ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		ignore_user_abort( true );
		self::run( $id );
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * A job, or null.
	 *
	 * @param string $id Job ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		if ( ! is_string( $id ) || ! preg_match( '/^[a-z0-9]{20}$/', $id ) ) {
			return null;
		}
		$job = get_transient( 'betweenarguments_job_' . $id );
		return is_array( $job ) ? $job : null;
	}

	/**
	 * Runs a job once. Safe to call from several requests: only the first one runs it.
	 *
	 * @param string $id Job ID.
	 */
	public static function run( $id ) {
		$job = self::get( $id );
		if ( ! $job || 'queued' !== $job['state'] ) {
			return;
		}
		$lock = 'betweenarguments_joblock_' . $id;
		if ( ! add_option( $lock, time(), '', false ) ) {
			return;
		}
		$job['state']   = 'running';
		$job['started'] = time();
		self::save( $id, $job );

		if ( function_exists( 'set_time_limit' ) ) {
			// Only this background request needs the longer limit: a deep review takes up to two minutes.
			set_time_limit( 240 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Scoped to one background request.
		}

		$cred     = BetweenArguments_Credentials::from_scope( $job['scope'] );
		$response = BetweenArguments_Service::check( $cred, $job['text'], $job['mode'], ! empty( $job['poll'] ) );

		if ( 202 === $response['status'] && isset( $response['body']['pending'] ) && is_array( $response['body']['pending'] ) ) {
			// A Premium review written in the background: collected by the browser's polls, see collect().
			$job['state']  = 'review';
			$job['review'] = self::pending( $response['body']['pending'], null );
			self::save( $id, $job );
			delete_option( $lock );
			return;
		}

		self::finish( $id, $job, $cred, $response );
		delete_option( $lock );
	}

	/**
	 * Asks the service once for a review written in the background, when its retry_after has passed.
	 * Called from the browser's polls; safe to call from several requests at once.
	 *
	 * @param string $id Job ID.
	 */
	public static function collect( $id ) {
		$job = self::get( $id );
		if ( ! $job || 'review' !== $job['state'] || empty( $job['review'] ) || time() < (int) $job['review']['next'] ) {
			return;
		}
		$lock = 'betweenarguments_joblock_' . $id;
		if ( ! add_option( $lock, time(), '', false ) ) {
			// A request that died while holding the lock must not block collecting for good.
			if ( time() - (int) get_option( $lock ) < 60 ) {
				return;
			}
			update_option( $lock, time(), false );
		}

		$cred     = BetweenArguments_Credentials::from_scope( $job['scope'] );
		$response = BetweenArguments_Service::review( $cred, $job['review']['id'] );
		$status   = (int) $response['status'];
		$body     = $response['body'];
		$code     = isset( $body['code'] ) ? (string) $body['code'] : '';

		if ( 202 === $status && isset( $body['pending'] ) && is_array( $body['pending'] ) ) {
			$job['review'] = self::pending( $body['pending'], $job['review'] );
		} elseif ( 0 === $status || 429 === $status || ( $status >= 500 && 'analysis_unavailable' !== $code ) ) {
			// The service could not be reached or was busy: ask again a little later.
			$job['review']['next'] = time() + max( 10, (int) $response['retry_after'], (int) $job['review']['retry_after'] );
		} else {
			// Done, on the site only, revoked token, not found or failed for good.
			if ( 404 === $status ) {
				$response['body'] = array(
					'code'    => 'review_not_found',
					'message' => __( 'BetweenArguments no longer knows this review for this account. Start the check again.', 'betweenarguments' ),
				);
			}
			self::finish( $id, $job, $cred, $response );
			delete_option( $lock );
			return;
		}

		if ( time() - (int) $job['review']['since'] > self::REVIEW_MAX_AGE ) {
			$job['state']   = 'done';
			$job['text']    = '';
			$job['outcome'] = array(
				'ok'    => false,
				'error' => array(
					'code'       => 'review_slow',
					'message'    => __( 'The review is taking longer than usual. It will appear on BetweenArguments as soon as it is written.', 'betweenarguments' ),
					'report_url' => $job['review']['report_url'],
				),
			);
		}
		self::save( $id, $job );
		delete_option( $lock );
	}

	/**
	 * Stores the outcome of a job and remembers a whole-post result with the post.
	 *
	 * @param string $id       Job ID.
	 * @param array  $job      Job.
	 * @param array  $cred     Credential used.
	 * @param array  $response Response of the check or of the review.
	 */
	private static function finish( $id, $job, $cred, $response ) {
		$outcome = BetweenArguments_Rest::outcome( $cred, $response );
		if ( $outcome['ok'] && ! empty( $outcome['result'] ) && $job['post_id'] ) {
			$outcome['saved'] = BetweenArguments_Editor::save_result( $job['post_id'], $job['text'], $job['mode'], $job['check_scope'], $response['body'] );
		}
		$job['state']   = 'done';
		$job['outcome'] = $outcome;
		$job['text']    = '';
		self::save( $id, $job );
	}
}
