<?php
/**
 * HTTP client for the BetweenArguments plugin API (contract v1).
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin wrapper around the WordPress HTTP API. Every call returns an array with
 * 'status' (HTTP status, 0 when the service could not be reached) and 'body' (decoded JSON).
 */
class BetweenArguments_Client {

	const DEFAULT_BASE_URL = 'https://betweenarguments.com';
	const CLIENT_NAME      = 'wordpress';

	/**
	 * Token sent as a bearer credential, or '' for the guest tier.
	 *
	 * @var string
	 */
	private $token;

	/**
	 * Base URL without a trailing slash.
	 *
	 * @var string
	 */
	private $base_url;

	/**
	 * Constructor.
	 *
	 * @param string      $token    Plugin token (bap_) or API token (ba_), or '' for guest.
	 * @param string|null $base_url Base URL, or null for the configured one.
	 */
	public function __construct( $token = '', $base_url = null ) {
		$this->token    = (string) $token;
		$this->base_url = null === $base_url ? self::base_url() : untrailingslashit( $base_url );
	}

	/**
	 * The configured base URL: the BETWEENARGUMENTS_BASE_URL constant from wp-config.php, then the
	 * betweenarguments_base_url filter, defaulting to production.
	 *
	 * @return string
	 */
	public static function base_url() {
		$url = defined( 'BETWEENARGUMENTS_BASE_URL' ) ? (string) constant( 'BETWEENARGUMENTS_BASE_URL' ) : self::DEFAULT_BASE_URL;
		/**
		 * Filters the BetweenArguments base URL the site's server calls.
		 *
		 * @param string $url Base URL such as https://betweenarguments.com.
		 */
		$url = (string) apply_filters( 'betweenarguments_base_url', $url );
		$url = untrailingslashit( esc_url_raw( $url, array( 'http', 'https' ) ) );
		return '' === $url ? self::DEFAULT_BASE_URL : $url;
	}

	/**
	 * The base URL a visitor's browser calls for the public "Check my reasoning" button. Usually the
	 * same as base_url(); a test site in Docker may need a different host name for the browser.
	 *
	 * @return string
	 */
	public static function browser_base_url() {
		$url = defined( 'BETWEENARGUMENTS_BROWSER_BASE_URL' ) ? (string) constant( 'BETWEENARGUMENTS_BROWSER_BASE_URL' ) : self::base_url();
		/**
		 * Filters the BetweenArguments base URL that visitors' browsers call.
		 *
		 * @param string $url Base URL.
		 */
		$url = (string) apply_filters( 'betweenarguments_browser_base_url', $url );
		$url = untrailingslashit( esc_url_raw( $url, array( 'http', 'https' ) ) );
		return '' === $url ? self::base_url() : $url;
	}

	/**
	 * Value of the X-BA-Client header.
	 *
	 * @return string
	 */
	public static function client_header() {
		return self::CLIENT_NAME . '/' . BETWEENARGUMENTS_VERSION;
	}

	/**
	 * GET /me.
	 *
	 * @return array
	 */
	public function me() {
		return $this->request( 'GET', '/me' );
	}

	/**
	 * POST /check.
	 *
	 * With $poll, a Premium account's deep review (and a tone check of a text with several arguments)
	 * may answer 202 with { pending }: the review is written in the background and collected with review().
	 * Only callers with someone waiting who can collect it ask for that; the rest get a synchronous answer.
	 *
	 * @param string $text Text.
	 * @param string $mode quick, tone or deep.
	 * @param bool   $poll Whether the caller can collect a review written in the background.
	 * @return array
	 */
	public function check( $text, $mode, $poll = false ) {
		// Deep reviews can take two minutes; the contract asks for at least 180 seconds.
		$timeout = 'deep' === $mode ? 190 : 60;
		$body    = array(
			'text' => $text,
			'mode' => $mode,
		);
		if ( $poll ) {
			$body['poll'] = true;
		}
		return $this->request( 'POST', '/check', $body, $timeout );
	}

	/**
	 * GET /reviews/{id}: a review written in the background. 202 with { pending } while it is written,
	 * then 200 with { data } (shaped as for a check) or { data: null, on_site }.
	 *
	 * @param int|string $id Review ID from the pending answer.
	 * @return array
	 */
	public function review( $id ) {
		return $this->request( 'GET', '/reviews/' . rawurlencode( (string) $id ) );
	}

	/**
	 * POST /connect.
	 *
	 * @param string $device_name Name shown on the approval page.
	 * @return array
	 */
	public function connect( $device_name ) {
		return $this->request(
			'POST',
			'/connect',
			array(
				'client'      => self::CLIENT_NAME,
				'device_name' => BetweenArguments_Text::substr( $device_name, 0, 60 ),
			)
		);
	}

	/**
	 * POST /connect/token.
	 *
	 * @param string $device_code Secret device code.
	 * @return array
	 */
	public function poll( $device_code ) {
		return $this->request( 'POST', '/connect/token', array( 'device_code' => $device_code ) );
	}

	/**
	 * DELETE /token: revokes the plugin token this client holds.
	 *
	 * @param bool $blocking Wait for the answer.
	 * @return array
	 */
	public function revoke( $blocking = true ) {
		return $this->request( 'DELETE', '/token', null, $blocking ? 20 : 3, $blocking );
	}

	/**
	 * POST /handoff.
	 *
	 * @param string $text Text.
	 * @param string $mode Mode to preselect on the site.
	 * @return array
	 */
	public function handoff( $text, $mode ) {
		return $this->request(
			'POST',
			'/handoff',
			array(
				'text' => $text,
				'mode' => $mode,
			)
		);
	}

	/**
	 * Sends one request.
	 *
	 * Only the text, the mode and the token are sent. The default WordPress user agent names the
	 * site's address, so it is replaced with a generic one.
	 *
	 * @param string     $method   HTTP method.
	 * @param string     $path     Path below /api/plugin/v1.
	 * @param array|null $body     JSON body.
	 * @param int        $timeout  Seconds.
	 * @param bool       $blocking Wait for the answer.
	 * @return array { status: int, body: array, retry_after: int|null }
	 */
	public function request( $method, $path, $body = null, $timeout = 20, $blocking = true ) {
		$headers = array(
			'Accept'      => 'application/json',
			'X-BA-Client' => self::client_header(),
		);
		if ( '' !== $this->token ) {
			$headers['Authorization'] = 'Bearer ' . $this->token;
		}
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'blocking'    => $blocking,
			'headers'     => $headers,
			'user-agent'  => 'BetweenArguments-WordPress/' . BETWEENARGUMENTS_VERSION,
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $this->base_url . '/api/plugin/v1' . $path, $args );

		if ( is_wp_error( $response ) ) {
			return array(
				'status'      => 0,
				'body'        => array(
					'code'    => 'network_error',
					/* translators: %s: technical error message from the HTTP library. */
					'message' => sprintf( __( 'Could not reach BetweenArguments. Try again in a moment. (%s)', 'betweenarguments' ), $response->get_error_message() ),
				),
				'retry_after' => null,
			);
		}
		if ( ! $blocking ) {
			return array(
				'status'      => 0,
				'body'        => array(),
				'retry_after' => null,
			);
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$raw     = wp_remote_retrieve_body( $response );
		$decoded = '' === $raw ? array() : json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			$decoded = array(
				'code'    => 'bad_response',
				/* translators: %d: HTTP status code. */
				'message' => sprintf( __( 'BetweenArguments sent an answer the plugin could not read (HTTP %d). Try again in a moment.', 'betweenarguments' ), $status ),
			);
		}
		if ( $status >= 400 && empty( $decoded['code'] ) ) {
			$decoded['code']    = 'http_' . $status;
			$decoded['message'] = isset( $decoded['message'] ) ? (string) $decoded['message'] : __( 'BetweenArguments could not handle the request. Try again in a moment.', 'betweenarguments' );
		}

		$header      = wp_remote_retrieve_header( $response, 'retry-after' );
		$retry_after = is_numeric( $header ) ? (int) $header : null;
		if ( isset( $decoded['retry_after'] ) && is_numeric( $decoded['retry_after'] ) ) {
			$retry_after = (int) $decoded['retry_after'];
		}

		return array(
			'status'      => $status,
			'body'        => $decoded,
			'retry_after' => $retry_after,
		);
	}
}
