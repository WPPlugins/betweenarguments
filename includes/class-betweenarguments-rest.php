<?php
/**
 * The plugin's own REST routes. The browser only ever talks to these; they check capabilities, and
 * WordPress checks the REST nonce of the logged-in user. Tokens never leave the server.
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Routes under /wp-json/betweenarguments/v1.
 */
class BetweenArguments_Rest {

	const NS = 'betweenarguments/v1';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Registers the routes.
	 */
	public static function register() {
		$mode  = array(
			'type'    => 'string',
			'enum'    => array( 'quick', 'tone', 'deep' ),
			'default' => 'quick',
		);
		$text  = array(
			'type'              => 'string',
			'required'          => true,
			'sanitize_callback' => array( 'BetweenArguments_Text', 'normalize' ),
		);
		$scope = array(
			'type'     => 'string',
			'enum'     => array( 'site', 'user' ),
			'required' => true,
		);

		register_rest_route(
			self::NS,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'status' ),
				'permission_callback' => array( __CLASS__, 'can_check_posts' ),
				'args'                => array(
					'post_id' => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'refresh' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/check',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'check' ),
				'permission_callback' => array( __CLASS__, 'can_check_posts' ),
				'args'                => array(
					'text'    => $text,
					'mode'    => $mode,
					'post_id' => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'scope'   => array(
						'type'    => 'string',
						'enum'    => array( 'post', 'selection', 'first_part' ),
						'default' => 'post',
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/jobs/(?P<id>[a-z0-9]{20})',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'job' ),
				'permission_callback' => array( __CLASS__, 'can_check_posts' ),
				'args'                => array(
					'run' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/saved',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'save_browser_result' ),
				'permission_callback' => array( __CLASS__, 'can_check_posts' ),
				'args'                => array(
					'text'    => $text,
					'mode'    => $mode,
					'post_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
					'scope'   => array(
						'type'    => 'string',
						'enum'    => array( 'post', 'first_part' ),
						'default' => 'post',
					),
					'result'  => array(
						'type'     => 'object',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/connect',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'connect_start' ),
				'permission_callback' => array( __CLASS__, 'can_connect' ),
				'args'                => array( 'scope' => $scope ),
			)
		);
		register_rest_route(
			self::NS,
			'/connect/poll',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'connect_poll' ),
				'permission_callback' => array( __CLASS__, 'can_connect' ),
				'args'                => array( 'scope' => $scope ),
			)
		);
		register_rest_route(
			self::NS,
			'/token',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'token_save' ),
					'permission_callback' => array( __CLASS__, 'can_connect' ),
					'args'                => array(
						'scope' => $scope,
						'token' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'token_delete' ),
					'permission_callback' => array( __CLASS__, 'can_connect' ),
					'args'                => array( 'scope' => $scope ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/account',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'account' ),
				'permission_callback' => array( __CLASS__, 'can_connect' ),
				'args'                => array( 'scope' => $scope ),
			)
		);
		register_rest_route(
			self::NS,
			'/reconnect/dismiss',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'dismiss_reconnect' ),
				'permission_callback' => array( __CLASS__, 'can_connect' ),
				'args'                => array( 'scope' => $scope ),
			)
		);

		$ids = array(
			'type'    => 'array',
			'items'   => array( 'type' => 'integer' ),
			'default' => array(),
		);
		register_rest_route(
			self::NS,
			'/comments/queue',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'queue_state' ),
					'permission_callback' => array( __CLASS__, 'can_check_comments' ),
					'args'                => array( 'ids' => $ids ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'queue_add' ),
					'permission_callback' => array( __CLASS__, 'can_check_comments' ),
					'args'                => array(
						'ids'     => array_merge( $ids, array( 'required' => true ) ),
						'visible' => $ids,
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'queue_cancel' ),
					'permission_callback' => array( __CLASS__, 'can_check_comments' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/comments/queue/run',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'queue_run' ),
				'permission_callback' => array( __CLASS__, 'can_check_comments' ),
				'args'                => array( 'visible' => $ids ),
			)
		);
	}

	/**
	 * Permission: may run post checks, and may edit the post when one is named.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function can_check_posts( $request ) {
		if ( ! current_user_can( BetweenArguments_Settings::CAP_POSTS ) ) {
			return false;
		}
		$post_id = (int) $request->get_param( 'post_id' );
		return ! $post_id || current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Permission: may run comment checks.
	 *
	 * @return bool
	 */
	public static function can_check_comments() {
		return current_user_can( BetweenArguments_Settings::CAP_COMMENTS );
	}

	/**
	 * Permission: the site connection needs manage_options; a personal one needs the setting and post checks.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function can_connect( $request ) {
		if ( 'site' === $request->get_param( 'scope' ) ) {
			return current_user_can( 'manage_options' );
		}
		return BetweenArguments_Settings::get( 'personal_connections' ) && current_user_can( BetweenArguments_Settings::CAP_POSTS );
	}

	/**
	 * Credential scope string for a request's scope parameter.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return string
	 */
	private static function scope( $request ) {
		return 'site' === $request->get_param( 'scope' ) ? 'site' : 'user:' . get_current_user_id();
	}

	/**
	 * GET /status: limits, locks, nudge, connection and the saved result of a post.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function status( $request ) {
		$user_id = get_current_user_id();
		$status  = BetweenArguments_Service::status( BetweenArguments_Credentials::for_posts( $user_id ), (bool) $request->get_param( 'refresh' ) );
		$post_id = (int) $request->get_param( 'post_id' );

		$status['saved']    = $post_id ? BetweenArguments_Editor::saved_result( $post_id ) : null;
		$status['pending']  = BetweenArguments_Jobs::pending_for( $user_id, $post_id );
		$status['personal'] = array(
			'allowed'   => (bool) BetweenArguments_Settings::get( 'personal_connections' ),
			'connected' => '' !== BetweenArguments_Credentials::token( 'user:' . $user_id ),
			'reconnect' => BetweenArguments_Credentials::needs_reconnect( 'user:' . $user_id ),
			'url'       => admin_url( 'profile.php#betweenarguments' ),
		);
		$status['site']     = array(
			'connected' => '' !== BetweenArguments_Credentials::token( 'site' ),
			'reconnect' => BetweenArguments_Credentials::needs_reconnect( 'site' ),
			'canManage' => current_user_can( 'manage_options' ),
			'url'       => admin_url( 'options-general.php?page=betweenarguments' ),
		);
		return rest_ensure_response( $status );
	}

	/**
	 * Turns a service response into what the browser gets. Upstream errors are answered with HTTP 200
	 * and ok: false, so the browser can tell them from errors of WordPress itself.
	 *
	 * @param array $cred     Credential used.
	 * @param array $response Response from BetweenArguments_Service::check().
	 * @return array
	 */
	public static function outcome( $cred, $response ) {
		$body = $response['body'];
		if ( 200 === $response['status'] && empty( $body['data'] ) && isset( $body['on_site'] ) && is_array( $body['on_site'] ) ) {
			// A Premium text with several arguments: the site reviews each one, which only the site can show.
			// An unknown reason is treated the same way.
			$on_site = $body['on_site'];
			return array(
				'ok'      => true,
				'result'  => null,
				'onSite'  => array(
					'reason'     => isset( $on_site['reason'] ) ? sanitize_key( (string) $on_site['reason'] ) : '',
					'message'    => isset( $on_site['message'] ) && '' !== (string) $on_site['message'] ? (string) $on_site['message'] : __( 'BetweenArguments shows this review on the site.', 'betweenarguments' ),
					'report_url' => isset( $on_site['report_url'] ) && is_string( $on_site['report_url'] ) && preg_match( '#^https?://#i', $on_site['report_url'] ) ? esc_url_raw( $on_site['report_url'] ) : '',
				),
				'cached'  => false,
				'account' => isset( $body['account'] ) ? $body['account'] : null,
				'upgrade' => isset( $body['upgrade'] ) ? $body['upgrade'] : null,
			);
		}
		if ( 200 === $response['status'] && isset( $body['data'] ) ) {
			$account = isset( $body['account'] ) ? $body['account'] : null;
			return array(
				'ok'      => true,
				'result'  => $body['data'],
				'cached'  => ! empty( $body['cached'] ),
				'account' => $account,
				'upgrade' => isset( $body['upgrade'] ) ? $body['upgrade'] : null,
			);
		}
		if ( ! isset( $body['code'] ) ) {
			$body = array(
				'code'    => 'http_' . $response['status'],
				'message' => __( 'BetweenArguments could not handle the request. Try again in a moment.', 'betweenarguments' ),
			);
		}
		if ( $response['retry_after'] && ! isset( $body['retry_after'] ) ) {
			$body['retry_after'] = $response['retry_after'];
		}
		return array(
			'ok'        => false,
			'error'     => $body,
			'reconnect' => ! empty( $response['reconnect'] ),
			'account'   => isset( $body['account'] ) ? $body['account'] : null,
			'upgrade'   => array_key_exists( 'upgrade', $body ) ? $body['upgrade'] : null,
		);
	}

	/**
	 * POST /check. Deep reviews start a background job; the rest answer at once.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function check( $request ) {
		$text = (string) $request->get_param( 'text' );
		if ( '' === $text ) {
			return rest_ensure_response(
				array(
					'ok'    => false,
					'error' => array(
						'code'    => 'text_required',
						'message' => __( 'There is no text to check yet.', 'betweenarguments' ),
					),
				)
			);
		}
		$mode    = (string) $request->get_param( 'mode' );
		$post_id = (int) $request->get_param( 'post_id' );
		$scope   = (string) $request->get_param( 'scope' );
		$cred    = BetweenArguments_Credentials::for_posts( get_current_user_id() );
		if ( 'guest' === $cred['scope'] ) {
			// Without a connection the editor checks from the author's browser; see BetweenArguments_Service::status().
			return rest_ensure_response(
				array(
					'ok'    => false,
					'error' => array(
						'code'    => 'not_connected',
						'message' => __( 'Checks from the server need a connected BetweenArguments account.', 'betweenarguments' ),
					),
				)
			);
		}

		// The author waits in the editor, whose panel polls the job: so tone and deep checks ask for a
		// Premium review written in the background ("poll"), which the job collects without a long request.
		$poll = in_array( $mode, array( 'tone', 'deep' ), true );
		$job  = array(
			'user'        => get_current_user_id(),
			'scope'       => $cred['scope'],
			'text'        => $text,
			'mode'        => $mode,
			'post_id'     => $post_id,
			'check_scope' => $scope,
			'length'      => BetweenArguments_Text::length( $text ),
			'poll'        => $poll,
		);

		// Deep reviews run in the background, unless the account cannot run them (then the answer is immediate).
		$known  = BetweenArguments_Credentials::cached( $cred );
		$locked = isset( $known['account']['modes'] ) && ! in_array( 'deep', (array) $known['account']['modes'], true );
		if ( 'deep' === $mode && ! $locked ) {
			$id = BetweenArguments_Jobs::start( $job );
			return rest_ensure_response(
				array(
					'ok'  => true,
					'job' => $id,
				)
			);
		}

		$response = BetweenArguments_Service::check( $cred, $text, $mode, $poll );
		if ( 202 === $response['status'] && isset( $response['body']['pending'] ) && is_array( $response['body']['pending'] ) ) {
			// Written in the background after all (a Premium text with several arguments): collect it like a deep review.
			$id = BetweenArguments_Jobs::adopt( $job, $response['body']['pending'] );
			return rest_ensure_response(
				array_merge(
					array(
						'ok'  => true,
						'job' => $id,
					),
					BetweenArguments_Jobs::progress( BetweenArguments_Jobs::get( $id ) )
				)
			);
		}
		$outcome = self::outcome( $cred, $response );
		if ( $outcome['ok'] && $post_id ) {
			$outcome['saved'] = BetweenArguments_Editor::save_result( $post_id, $text, $mode, $scope, $response['body'] );
		}
		return rest_ensure_response( $outcome );
	}

	/**
	 * GET /jobs/<id>: progress of a deep review. With run=true and a job that never started (the
	 * host blocks loopback requests), the job runs in this request instead.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function job( $request ) {
		$id  = (string) $request['id'];
		$job = BetweenArguments_Jobs::get( $id );
		if ( ! $job || get_current_user_id() !== (int) $job['user'] ) {
			return new WP_Error( 'betweenarguments_no_job', __( 'This check is no longer available. Start it again.', 'betweenarguments' ), array( 'status' => 404 ) );
		}
		if ( 'queued' === $job['state'] && $request->get_param( 'run' ) && time() - (int) $job['created'] >= 8 ) {
			ignore_user_abort( true );
			BetweenArguments_Jobs::run( $id );
			$job = BetweenArguments_Jobs::get( $id );
		}
		if ( 'review' === $job['state'] ) {
			// One short request to the service, at most every retry_after seconds.
			BetweenArguments_Jobs::collect( $id );
			$job = BetweenArguments_Jobs::get( $id );
			if ( ! $job ) {
				return new WP_Error( 'betweenarguments_no_job', __( 'This check is no longer available. Start it again.', 'betweenarguments' ), array( 'status' => 404 ) );
			}
		}
		if ( 'done' === $job['state'] ) {
			BetweenArguments_Jobs::shown( $id, $job );
			return rest_ensure_response( array_merge( array( 'state' => 'done' ), $job['outcome'] ) );
		}
		if ( 'review' === $job['state'] ) {
			return rest_ensure_response( BetweenArguments_Jobs::progress( $job ) );
		}
		$began = $job['started'] ? (int) $job['started'] : (int) $job['created'];
		if ( time() - $began > 300 ) {
			BetweenArguments_Jobs::shown( $id, $job );
			return rest_ensure_response(
				array(
					'state' => 'done',
					'ok'    => false,
					'error' => array(
						'code'    => 'job_timeout',
						'message' => __( 'The deep review did not finish in time. Try again, or continue on BetweenArguments.com.', 'betweenarguments' ),
					),
				)
			);
		}
		return rest_ensure_response( BetweenArguments_Jobs::progress( $job ) );
	}

	/**
	 * POST /saved: remembers a result the author's browser got as a guest, so it shows again when the
	 * post is reopened. It is stored like a server result and only ever shown to people who can edit the post.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function save_browser_result( $request ) {
		$result = $request->get_param( 'result' );
		if ( ! is_array( $result ) || strlen( (string) wp_json_encode( $result ) ) > 65536 ) {
			return rest_ensure_response( array( 'ok' => false ) );
		}
		$saved = BetweenArguments_Editor::save_result(
			(int) $request->get_param( 'post_id' ),
			(string) $request->get_param( 'text' ),
			(string) $request->get_param( 'mode' ),
			(string) $request->get_param( 'scope' ),
			array(
				'data'    => $result,
				'account' => array( 'tier' => 'guest' ),
			)
		);
		return rest_ensure_response(
			array(
				'ok'    => (bool) $saved,
				'saved' => $saved,
			)
		);
	}

	/**
	 * Device name shown on the approval page and in the account's list of connected apps.
	 *
	 * @param string $scope site or user.
	 * @return string
	 */
	private static function device_name( $scope ) {
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$site = '' === trim( $site ) ? wp_parse_url( home_url(), PHP_URL_HOST ) : $site;
		/* translators: %s: site title. */
		$name = 'site' === $scope ? sprintf( __( 'WordPress: %s', 'betweenarguments' ), $site ) : sprintf( __( 'WordPress: %s (personal)', 'betweenarguments' ), $site );
		/**
		 * Filters the device name sent when connecting. At most 60 characters are used.
		 *
		 * @param string $name  Name.
		 * @param string $scope site or user.
		 */
		return (string) apply_filters( 'betweenarguments_device_name', $name, $scope );
	}

	/**
	 * Transient key for a pending connect request of the current user.
	 *
	 * @param string $scope Credential scope.
	 * @return string
	 */
	private static function device_key( $scope ) {
		return 'betweenarguments_device_' . substr( md5( $scope . '|' . get_current_user_id() ), 0, 16 );
	}

	/**
	 * POST /connect: starts the device flow. The device code stays on the server.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function connect_start( $request ) {
		$scope    = self::scope( $request );
		$client   = new BetweenArguments_Client( '' );
		$response = $client->connect( self::device_name( $request->get_param( 'scope' ) ) );
		$body     = $response['body'];
		if ( 200 !== $response['status'] || empty( $body['device_code'] ) || ! BetweenArguments_Result::safe_url( isset( $body['verification_url'] ) ? $body['verification_url'] : '' ) ) {
			return rest_ensure_response( self::outcome( array( 'scope' => 'guest' ), $response ) );
		}
		$expires = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 600;
		set_transient(
			self::device_key( $scope ),
			array(
				'device_code' => (string) $body['device_code'],
				'interval'    => isset( $body['interval'] ) ? max( 1, (int) $body['interval'] ) : 3,
				'last_poll'   => 0,
			),
			$expires
		);
		return rest_ensure_response(
			array(
				'ok'               => true,
				'user_code'        => isset( $body['user_code'] ) ? (string) $body['user_code'] : '',
				'verification_url' => (string) $body['verification_url'],
				'expires_in'       => $expires,
				'interval'         => isset( $body['interval'] ) ? max( 1, (int) $body['interval'] ) : 3,
			)
		);
	}

	/**
	 * POST /connect/poll: asks the service once whether the request was approved.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function connect_poll( $request ) {
		$scope   = self::scope( $request );
		$key     = self::device_key( $scope );
		$pending = get_transient( $key );
		if ( ! is_array( $pending ) ) {
			return rest_ensure_response(
				array(
					'ok'      => false,
					'status'  => 'expired',
					'message' => __( 'The connection request expired. Start again.', 'betweenarguments' ),
				)
			);
		}
		if ( time() - (int) $pending['last_poll'] < (int) $pending['interval'] ) {
			return rest_ensure_response(
				array(
					'ok'       => true,
					'status'   => 'pending',
					'interval' => (int) $pending['interval'],
				)
			);
		}
		$pending['last_poll'] = time();
		set_transient( $key, $pending, 600 );

		$client   = new BetweenArguments_Client( '' );
		$response = $client->poll( $pending['device_code'] );
		$body     = $response['body'];

		if ( 200 === $response['status'] && isset( $body['token'] ) && '' !== BetweenArguments_Credentials::kind( (string) $body['token'] ) ) {
			delete_transient( $key );
			BetweenArguments_Credentials::save( $scope, (string) $body['token'], isset( $body['user'] ) ? (array) $body['user'] : array(), isset( $body['account'] ) ? (array) $body['account'] : array() );
			BetweenArguments_Service::status( BetweenArguments_Credentials::from_scope( $scope ), true );
			return rest_ensure_response(
				array(
					'ok'     => true,
					'status' => 'approved',
				)
			);
		}
		if ( 202 === $response['status'] ) {
			return rest_ensure_response(
				array(
					'ok'       => true,
					'status'   => 'pending',
					'interval' => (int) $pending['interval'],
				)
			);
		}
		if ( 429 === $response['status'] ) {
			// slow_down (or a network rate limit): wait retry_after seconds, then keep polling.
			$pending['interval']  = max( (int) $pending['interval'], (int) $response['retry_after'], 1 );
			$pending['last_poll'] = time() + max( 0, (int) $response['retry_after'] - (int) $pending['interval'] );
			set_transient( $key, $pending, 600 );
			return rest_ensure_response(
				array(
					'ok'       => true,
					'status'   => 'pending',
					'interval' => (int) $pending['interval'],
				)
			);
		}
		if ( 0 === $response['status'] ) {
			// The service could not be reached this time; keep the request and try again.
			return rest_ensure_response(
				array(
					'ok'       => true,
					'status'   => 'pending',
					'interval' => (int) $pending['interval'],
					'message'  => isset( $body['message'] ) ? $body['message'] : '',
				)
			);
		}
		delete_transient( $key );
		$code = isset( $body['code'] ) ? $body['code'] : '';
		return rest_ensure_response(
			array(
				'ok'      => false,
				'status'  => 'access_denied' === $code ? 'denied' : 'expired',
				'message' => isset( $body['message'] ) ? (string) $body['message'] : __( 'The connection request expired. Start again.', 'betweenarguments' ),
			)
		);
	}

	/**
	 * POST /token: stores a pasted plugin or API token after checking it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function token_save( $request ) {
		return rest_ensure_response( BetweenArguments_Service::save_pasted_token( self::scope( $request ), (string) $request->get_param( 'token' ) ) );
	}

	/**
	 * DELETE /token: disconnects.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function token_delete( $request ) {
		return rest_ensure_response( BetweenArguments_Service::disconnect( self::scope( $request ) ) );
	}

	/**
	 * GET /account: the connection and limits of one scope, for the settings and profile screens.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function account( $request ) {
		$scope  = self::scope( $request );
		$status = BetweenArguments_Service::status( BetweenArguments_Credentials::from_scope( $scope ), true );
		if ( 'guest' === $status['scope'] && BetweenArguments_Credentials::needs_reconnect( $scope ) ) {
			$status['reconnect'] = true;
		}
		return rest_ensure_response( $status );
	}

	/**
	 * POST /reconnect/dismiss.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function dismiss_reconnect( $request ) {
		BetweenArguments_Credentials::dismiss_reconnect( self::scope( $request ) );
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * Column cells for the comments currently on screen, so the list updates without a reload.
	 *
	 * @param int[] $ids Comment IDs.
	 * @return array ID => HTML.
	 */
	private static function cells( $ids ) {
		$cells = array();
		foreach ( array_slice( array_map( 'intval', (array) $ids ), 0, 200 ) as $id ) {
			if ( $id > 0 && current_user_can( 'edit_comment', $id ) ) {
				$cells[ $id ] = BetweenArguments_Comments_Screen::cell_html( $id );
			}
		}
		return $cells;
	}

	/**
	 * GET /comments/queue.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function queue_state( $request ) {
		$state          = BetweenArguments_Comment_Queue::state();
		$state['cells'] = self::cells( $request->get_param( 'ids' ) );
		return rest_ensure_response( $state );
	}

	/**
	 * POST /comments/queue: adds comments the user may edit.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function queue_add( $request ) {
		$ids = array();
		foreach ( (array) $request->get_param( 'ids' ) as $id ) {
			if ( current_user_can( 'edit_comment', (int) $id ) ) {
				$ids[] = (int) $id;
			}
		}
		$added          = BetweenArguments_Comment_Queue::enqueue( $ids, 'manual' );
		$state          = BetweenArguments_Comment_Queue::state();
		$state['added'] = $added;
		$state['cells'] = self::cells( array_merge( $ids, (array) $request->get_param( 'visible' ) ) );
		return rest_ensure_response( $state );
	}

	/**
	 * POST /comments/queue/run: checks what is due now, within a short time budget.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function queue_run( $request ) {
		$run              = BetweenArguments_Comment_Queue::process( 15, 5 );
		$state            = $run['state'];
		$state['checked'] = $run['checked'];
		$state['cells']   = self::cells( array_merge( $run['checked'], (array) $request->get_param( 'visible' ) ) );
		return rest_ensure_response( $state );
	}

	/**
	 * DELETE /comments/queue.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function queue_cancel( $request ) {
		$removed          = BetweenArguments_Comment_Queue::cancel();
		$state            = BetweenArguments_Comment_Queue::state();
		$state['removed'] = $removed;
		$state['cells']   = self::cells( $request->get_param( 'visible' ) );
		return rest_ensure_response( $state );
	}
}
