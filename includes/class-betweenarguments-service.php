<?php
/**
 * Calls to the service with the bookkeeping every caller needs: cached limits, waits and revoked tokens.
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * High-level operations on top of BetweenArguments_Client.
 */
class BetweenArguments_Service {

	/**
	 * Limits, locks and the nudge for a credential, from the cache or a fresh /me.
	 *
	 * A rejected token is forgotten here and the answer is the guest state with reconnect set.
	 *
	 * @param array $cred    Credential.
	 * @param bool  $refresh Ask the service even when the cache is fresh.
	 * @return array
	 */
	public static function status( $cred, $refresh = false ) {
		if ( 'guest' === $cred['scope'] ) {
			// Guest calls from this server would count against the server's address, shared with every
			// other site on the same host. Without a connection the server makes no checks at all; the
			// editor runs guest checks from the author's own browser instead.
			return array(
				'scope'          => 'guest',
				'connection'     => null,
				'account'        => null,
				'upgrade'        => null,
				'plans'          => array(),
				'urls'           => array(),
				'error'          => null,
				'reconnect'      => false,
				'reconnectScope' => null,
			);
		}
		$cached = BetweenArguments_Credentials::cached( $cred );
		$stale  = ! $cached || empty( $cached['account'] ) || empty( $cached['plans'] ) || ( time() - (int) $cached['fetched'] ) > BetweenArguments_Credentials::ACCOUNT_TTL;
		$error  = null;
		$retry  = false;

		if ( $refresh || $stale ) {
			$client   = new BetweenArguments_Client( $cred['token'] );
			$response = $client->me();
			if ( 200 === $response['status'] ) {
				BetweenArguments_Credentials::remember( $cred, $response['body'] );
				$cached = BetweenArguments_Credentials::cached( $cred );
			} elseif ( 401 === $response['status'] && 'guest' !== $cred['scope'] ) {
				BetweenArguments_Credentials::forget( $cred['scope'], true );
				$retry = true;
			} else {
				$error = $response['body'];
			}
		}

		if ( $retry ) {
			$guest                   = self::status( BetweenArguments_Credentials::from_scope( 'guest' ) );
			$guest['reconnect']      = true;
			$guest['reconnectScope'] = $cred['scope'];
			return $guest;
		}

		$account = isset( $cached['account'] ) && is_array( $cached['account'] ) ? $cached['account'] : null;
		if ( $account ) {
			$account['retry_after'] = BetweenArguments_Credentials::wait_remaining( $cred );
		}

		return array(
			'scope'          => 'guest' === $cred['scope'] ? 'guest' : ( 'site' === $cred['scope'] ? 'site' : 'user' ),
			'connection'     => self::public_info( $cred['scope'] ),
			'account'        => $account,
			'upgrade'        => isset( $cached['upgrade'] ) ? $cached['upgrade'] : null,
			'plans'          => isset( $cached['plans'] ) ? $cached['plans'] : array(),
			'urls'           => isset( $cached['urls'] ) ? $cached['urls'] : array(),
			'error'          => $error,
			'reconnect'      => false,
			'reconnectScope' => null,
		);
	}

	/**
	 * Connection details that are fine to show to whoever runs checks with them.
	 *
	 * @param string $scope Scope.
	 * @return array|null
	 */
	public static function public_info( $scope ) {
		$info = BetweenArguments_Credentials::info( $scope );
		if ( ! $info ) {
			return null;
		}
		return array(
			'kind'       => $info['kind'],
			'name'       => $info['name'],
			'token_name' => $info['token_name'],
			'tier'       => $info['tier'],
		);
	}

	/**
	 * Runs a check and records what the answer says about limits.
	 *
	 * @param array  $cred Credential.
	 * @param string $text Normalized text.
	 * @param string $mode quick, tone or deep.
	 * @param bool   $poll Ask for a background review when the account writes one (Premium); see
	 *                     BetweenArguments_Client::check(). Only for checks someone waits for in the editor.
	 * @return array { status, body, retry_after, reconnect }
	 */
	public static function check( $cred, $text, $mode, $poll = false ) {
		$client = new BetweenArguments_Client( $cred['token'] );
		return self::record( $cred, $client->check( $text, $mode, $poll ) );
	}

	/**
	 * Asks once for a review written in the background, with the same bookkeeping as a check.
	 *
	 * @param array      $cred Credential.
	 * @param int|string $id   Review ID.
	 * @return array { status, body, retry_after, reconnect }
	 */
	public static function review( $cred, $id ) {
		$client = new BetweenArguments_Client( $cred['token'] );
		return self::record( $cred, $client->review( $id ) );
	}

	/**
	 * Records what an answer says about limits, waits and the token.
	 *
	 * @param array $cred     Credential.
	 * @param array $response Response from the client.
	 * @return array The response, with reconnect set.
	 */
	private static function record( $cred, $response ) {
		$body = $response['body'];
		$code = isset( $body['code'] ) ? $body['code'] : '';

		$response['reconnect'] = false;

		if ( isset( $body['account'] ) && is_array( $body['account'] ) ) {
			$fresh = array( 'account' => $body['account'] );
			if ( array_key_exists( 'upgrade', $body ) ) {
				$fresh['upgrade'] = $body['upgrade'];
			}
			BetweenArguments_Credentials::remember( $cred, $fresh );
		}
		if ( 429 === $response['status'] && in_array( $code, array( 'cooldown', 'rate_limited' ), true ) && $response['retry_after'] ) {
			BetweenArguments_Credentials::set_wait( $cred, $response['retry_after'] );
		}
		if ( 401 === $response['status'] && 'guest' !== $cred['scope'] ) {
			BetweenArguments_Credentials::forget( $cred['scope'], true );
			$response['reconnect'] = true;
		}
		return $response;
	}

	/**
	 * Validates a pasted token with /me and stores it.
	 *
	 * @param string $scope Scope.
	 * @param string $token Token.
	 * @return array { ok: bool, message: string }
	 */
	public static function save_pasted_token( $scope, $token ) {
		$token = trim( (string) $token );
		if ( '' === BetweenArguments_Credentials::kind( $token ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'That does not look like a BetweenArguments token. Plugin tokens start with bap_ and API tokens with ba_, followed by 64 letters and digits.', 'betweenarguments' ),
			);
		}
		$client   = new BetweenArguments_Client( $token );
		$response = $client->me();
		$code     = isset( $response['body']['code'] ) ? $response['body']['code'] : '';
		if ( 403 === $response['status'] && 'subscription_required' === $code && 'api' === BetweenArguments_Credentials::kind( $token ) ) {
			// Keep a lapsed API token, so the subscription can be renewed without pasting it again.
			BetweenArguments_Credentials::save( $scope, $token, array(), array( 'tier' => 'api' ) );
			return array(
				'ok'      => true,
				'message' => isset( $response['body']['message'] ) ? (string) $response['body']['message'] : '',
			);
		}
		if ( 200 !== $response['status'] ) {
			return array(
				'ok'      => false,
				'message' => isset( $response['body']['message'] ) ? (string) $response['body']['message'] : __( 'BetweenArguments did not accept the token.', 'betweenarguments' ),
			);
		}
		$body = $response['body'];
		BetweenArguments_Credentials::save( $scope, $token, isset( $body['user'] ) && is_array( $body['user'] ) ? $body['user'] : array(), isset( $body['account'] ) ? $body['account'] : array() );
		BetweenArguments_Credentials::remember( BetweenArguments_Credentials::from_scope( $scope ), $body );
		return array(
			'ok'      => true,
			'message' => __( 'Connected.', 'betweenarguments' ),
		);
	}

	/**
	 * Disconnects: revokes a plugin token at the service (API tokens are managed on the site) and forgets it.
	 *
	 * @param string $scope Scope.
	 * @return array { ok: bool, message: string }
	 */
	public static function disconnect( $scope ) {
		$token   = BetweenArguments_Credentials::token( $scope );
		$message = __( 'Disconnected.', 'betweenarguments' );
		if ( 'plugin' === BetweenArguments_Credentials::kind( $token ) ) {
			$client   = new BetweenArguments_Client( $token );
			$response = $client->revoke();
			if ( 204 !== $response['status'] && 401 !== $response['status'] ) {
				$message = __( 'Disconnected here. BetweenArguments could not be reached to revoke the token, so remove it under Account, Connected apps on BetweenArguments.com.', 'betweenarguments' );
			}
		} elseif ( 'api' === BetweenArguments_Credentials::kind( $token ) ) {
			$message = __( 'Disconnected here. API tokens stay valid until you delete them in your BetweenArguments account.', 'betweenarguments' );
		}
		BetweenArguments_Credentials::forget( $scope, false );
		BetweenArguments_Credentials::dismiss_reconnect( $scope );
		return array(
			'ok'      => true,
			'message' => $message,
		);
	}
}
