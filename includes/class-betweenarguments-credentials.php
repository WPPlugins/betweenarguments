<?php
/**
 * Where tokens live, which credential a check uses, and the local record of waits and limits.
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Credentials are arrays: array( 'scope' => 'site' | 'user:<id>' | 'guest', 'token' => string ).
 *
 * The site's token is an option that does not autoload; an author's own token is user meta. Both are
 * encrypted with a key derived from the site's salts in wp-config.php when OpenSSL is available, so a
 * copy of the database alone does not reveal them. Tokens are never sent to the browser.
 */
class BetweenArguments_Credentials {

	const SITE_TOKEN     = 'betweenarguments_site_token';
	const SITE_INFO      = 'betweenarguments_site_connection';
	const SITE_RECONNECT = 'betweenarguments_site_reconnect';
	const USER_TOKEN     = 'betweenarguments_token';
	const USER_INFO      = 'betweenarguments_connection';
	const USER_RECONNECT = 'betweenarguments_reconnect';

	/**
	 * Seconds a cached /me answer is trusted for limits and locks.
	 */
	const ACCOUNT_TTL = 300;

	/**
	 * Whether a string looks like a plugin token (bap_) or an API token (ba_).
	 *
	 * @param string $token Token.
	 * @return string 'plugin', 'api' or '' when it is neither.
	 */
	public static function kind( $token ) {
		if ( preg_match( '/^bap_[a-f0-9]{64}$/', $token ) ) {
			return 'plugin';
		}
		if ( preg_match( '/^ba_[a-f0-9]{64}$/', $token ) ) {
			return 'api';
		}
		return '';
	}

	/**
	 * User ID from a scope, or 0 for site and guest.
	 *
	 * @param string $scope Scope.
	 * @return int
	 */
	public static function user_id( $scope ) {
		return 0 === strpos( $scope, 'user:' ) ? (int) substr( $scope, 5 ) : 0;
	}

	/**
	 * The stored token for a scope, or ''.
	 *
	 * @param string $scope 'site' or 'user:<id>'.
	 * @return string
	 */
	public static function token( $scope ) {
		if ( 'site' === $scope ) {
			$stored = get_option( self::SITE_TOKEN, '' );
		} elseif ( self::user_id( $scope ) ) {
			$stored = get_user_meta( self::user_id( $scope ), self::USER_TOKEN, true );
		} else {
			return '';
		}
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}
		$token = self::decrypt( $stored );
		return '' !== self::kind( $token ) ? $token : '';
	}

	/**
	 * Connection details for display (account name, token name, tier). Never the token.
	 *
	 * @param string $scope Scope.
	 * @return array|null
	 */
	public static function info( $scope ) {
		if ( 'site' === $scope ) {
			$info = get_option( self::SITE_INFO, null );
		} elseif ( self::user_id( $scope ) ) {
			$info = get_user_meta( self::user_id( $scope ), self::USER_INFO, true );
		} else {
			return null;
		}
		return is_array( $info ) && '' !== self::token( $scope ) ? $info : null;
	}

	/**
	 * Stores a token after it was checked with /me or returned by the connect flow.
	 *
	 * @param string $scope Scope.
	 * @param string $token Token.
	 * @param array  $user  The service's user object, may be empty for API tokens.
	 * @param array  $account The service's account object.
	 */
	public static function save( $scope, $token, $user, $account ) {
		$info = array(
			'kind'         => self::kind( $token ),
			'name'         => isset( $user['name'] ) ? sanitize_text_field( $user['name'] ) : '',
			'email'        => isset( $user['email'] ) ? sanitize_email( $user['email'] ) : '',
			'token_name'   => isset( $user['token_name'] ) ? sanitize_text_field( $user['token_name'] ) : '',
			'tier'         => isset( $account['tier'] ) ? sanitize_key( $account['tier'] ) : '',
			'connected_at' => time(),
		);
		if ( 'site' === $scope ) {
			update_option( self::SITE_TOKEN, self::encrypt( $token ), false );
			update_option( self::SITE_INFO, $info, false );
			delete_option( self::SITE_RECONNECT );
		} elseif ( self::user_id( $scope ) ) {
			update_user_meta( self::user_id( $scope ), self::USER_TOKEN, self::encrypt( $token ) );
			update_user_meta( self::user_id( $scope ), self::USER_INFO, wp_slash( $info ) );
			delete_user_meta( self::user_id( $scope ), self::USER_RECONNECT );
		}
		self::clear_cache( $scope );
	}

	/**
	 * Forgets a token. With $reconnect the screens show a "reconnect" prompt until someone connects again
	 * or dismisses it.
	 *
	 * @param string $scope     Scope.
	 * @param bool   $reconnect Whether the service rejected the token.
	 */
	public static function forget( $scope, $reconnect = false ) {
		if ( 'site' === $scope ) {
			delete_option( self::SITE_TOKEN );
			delete_option( self::SITE_INFO );
			if ( $reconnect ) {
				update_option( self::SITE_RECONNECT, time(), false );
			}
		} elseif ( self::user_id( $scope ) ) {
			delete_user_meta( self::user_id( $scope ), self::USER_TOKEN );
			delete_user_meta( self::user_id( $scope ), self::USER_INFO );
			if ( $reconnect ) {
				update_user_meta( self::user_id( $scope ), self::USER_RECONNECT, time() );
			}
		}
		self::clear_cache( $scope );
	}

	/**
	 * Whether the service rejected this scope's token since it was last connected.
	 *
	 * @param string $scope Scope.
	 * @return bool
	 */
	public static function needs_reconnect( $scope ) {
		if ( 'site' === $scope ) {
			return (bool) get_option( self::SITE_RECONNECT, false );
		}
		if ( self::user_id( $scope ) ) {
			return (bool) get_user_meta( self::user_id( $scope ), self::USER_RECONNECT, true );
		}
		return false;
	}

	/**
	 * Hides the reconnect prompt.
	 *
	 * @param string $scope Scope.
	 */
	public static function dismiss_reconnect( $scope ) {
		if ( 'site' === $scope ) {
			delete_option( self::SITE_RECONNECT );
		} elseif ( self::user_id( $scope ) ) {
			delete_user_meta( self::user_id( $scope ), self::USER_RECONNECT );
		}
	}

	/**
	 * Credential for checking posts: the author's own connection when allowed, then the site's, then guest.
	 *
	 * @param int $user_id User running the check.
	 * @return array
	 */
	public static function for_posts( $user_id ) {
		if ( $user_id && BetweenArguments_Settings::get( 'personal_connections' ) ) {
			$token = self::token( 'user:' . $user_id );
			if ( '' !== $token ) {
				return array(
					'scope' => 'user:' . $user_id,
					'token' => $token,
				);
			}
		}
		return self::for_comments();
	}

	/**
	 * Credential for moderation: the site's connection, else guest.
	 *
	 * @return array
	 */
	public static function for_comments() {
		$token = self::token( 'site' );
		return '' !== $token
			? array(
				'scope' => 'site',
				'token' => $token,
			)
			: array(
				'scope' => 'guest',
				'token' => '',
			);
	}

	/**
	 * Rebuilds a credential from its scope, falling back to guest when its token is gone.
	 *
	 * @param string $scope Scope.
	 * @return array
	 */
	public static function from_scope( $scope ) {
		$token = 'guest' === $scope ? '' : self::token( $scope );
		return '' === $token
			? array(
				'scope' => 'guest',
				'token' => '',
			)
			: array(
				'scope' => $scope,
				'token' => $token,
			);
	}

	/**
	 * Cache key fragment for a scope.
	 *
	 * @param string $scope Scope.
	 * @return string
	 */
	private static function key( $scope ) {
		return substr( md5( $scope ), 0, 12 );
	}

	/**
	 * Seconds until this credential may run a fresh check, as far as the plugin knows.
	 *
	 * @param array $cred Credential.
	 * @return int
	 */
	public static function wait_remaining( $cred ) {
		$until = (int) get_transient( 'betweenarguments_wait_' . self::key( $cred['scope'] ) );
		return max( 0, $until - time() );
	}

	/**
	 * Records a wait the service announced.
	 *
	 * @param array $cred    Credential.
	 * @param int   $seconds Seconds.
	 */
	public static function set_wait( $cred, $seconds ) {
		$seconds = (int) $seconds;
		$key     = 'betweenarguments_wait_' . self::key( $cred['scope'] );
		if ( $seconds <= 0 ) {
			delete_transient( $key );
			return;
		}
		set_transient( $key, time() + $seconds, $seconds + 5 );
	}

	/**
	 * Cached /me answer (user, account, upgrade, plans, urls) with the time it was fetched.
	 *
	 * @param array $cred Credential.
	 * @return array|null
	 */
	public static function cached( $cred ) {
		$cached = get_transient( 'betweenarguments_me_' . self::key( $cred['scope'] ) );
		return is_array( $cached ) ? $cached : null;
	}

	/**
	 * Merges fresh service data into the cache, for example the account and upgrade sent with a check.
	 *
	 * @param array $cred  Credential.
	 * @param array $fresh Keys among user, account, upgrade, plans, urls.
	 */
	public static function remember( $cred, $fresh ) {
		$cached = self::cached( $cred );
		$cached = is_array( $cached ) ? $cached : array();
		foreach ( array( 'user', 'account', 'upgrade', 'plans', 'urls' ) as $key ) {
			if ( array_key_exists( $key, $fresh ) ) {
				$cached[ $key ] = $fresh[ $key ];
			}
		}
		$cached['fetched'] = time();
		set_transient( 'betweenarguments_me_' . self::key( $cred['scope'] ), $cached, DAY_IN_SECONDS );
		if ( isset( $fresh['account']['retry_after'] ) ) {
			self::set_wait( $cred, (int) $fresh['account']['retry_after'] );
		}
		if ( 'site' === $cred['scope'] || self::user_id( $cred['scope'] ) ) {
			self::update_tier( $cred['scope'], $cached );
		}
	}

	/**
	 * Keeps the stored connection details in step when an account changes plan.
	 *
	 * @param string $scope  Scope.
	 * @param array  $cached Cached service data.
	 */
	private static function update_tier( $scope, $cached ) {
		$info = self::info( $scope );
		if ( ! $info || empty( $cached['account']['tier'] ) || $info['tier'] === $cached['account']['tier'] ) {
			return;
		}
		$info['tier'] = sanitize_key( $cached['account']['tier'] );
		if ( 'site' === $scope ) {
			update_option( self::SITE_INFO, $info, false );
		} else {
			update_user_meta( self::user_id( $scope ), self::USER_INFO, wp_slash( $info ) );
		}
	}

	/**
	 * Drops cached limits and waits for a scope.
	 *
	 * @param string $scope Scope.
	 */
	public static function clear_cache( $scope ) {
		delete_transient( 'betweenarguments_me_' . self::key( $scope ) );
		delete_transient( 'betweenarguments_wait_' . self::key( $scope ) );
	}

	/**
	 * Encryption key derived from the site's salts.
	 *
	 * @return string 32 raw bytes.
	 */
	private static function secret() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|betweenarguments-token', true );
	}

	/**
	 * Encrypts a token for storage.
	 *
	 * @param string $plain Token.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		if ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			$iv     = random_bytes( 12 );
			$tag    = '';
			$cipher = openssl_encrypt( $plain, 'aes-256-gcm', self::secret(), OPENSSL_RAW_DATA, $iv, $tag );
			if ( false !== $cipher ) {
				return 'v1:' . base64_encode( $iv . $tag . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext stored as text, not obfuscation.
			}
		}
		return 'v0:' . $plain;
	}

	/**
	 * Decrypts a stored token. Returns '' when the salts changed and it can no longer be read.
	 *
	 * @param string $stored Stored value.
	 * @return string
	 */
	public static function decrypt( $stored ) {
		if ( 0 === strpos( $stored, 'v0:' ) ) {
			return substr( $stored, 3 );
		}
		if ( 0 !== strpos( $stored, 'v1:' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext stored as text, not obfuscation.
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::secret(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $plain ? '' : $plain;
	}
}
