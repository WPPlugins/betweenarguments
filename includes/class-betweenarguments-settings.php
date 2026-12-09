<?php
/**
 * Settings storage, defaults and the plugin's capabilities.
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the single settings option and maps the plugin's meta capabilities.
 */
class BetweenArguments_Settings {

	const OPTION = 'betweenarguments_settings';

	/**
	 * Capability for checking posts. Mapped to edit_posts for the allowed roles.
	 */
	const CAP_POSTS = 'betweenarguments_check_posts';

	/**
	 * Capability for checking comments. Mapped to moderate_comments for the allowed roles.
	 */
	const CAP_COMMENTS = 'betweenarguments_check_comments';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_meta_cap' ), 10, 4 );
	}

	/**
	 * Default settings. Everything that sends other people's text or changes the public site is off.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'post_roles'           => null,
			'comment_roles'        => null,
			'remember_results'     => true,
			'personal_connections' => true,
			'auto_check_comments'  => false,
			'hold_rude_comments'   => false,
			'public_self_check'    => false,
		);
	}

	/**
	 * All settings merged with the defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$stored = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Sanitizes the settings form. Unchecked boxes arrive as missing keys.
	 *
	 * @param mixed $input Submitted values.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = self::defaults();
		foreach ( array( 'remember_results', 'personal_connections', 'auto_check_comments', 'hold_rude_comments', 'public_self_check' ) as $key ) {
			$clean[ $key ] = ! empty( $input[ $key ] );
		}
		$roles = array_keys( wp_roles()->roles );
		foreach ( array( 'post_roles', 'comment_roles' ) as $key ) {
			$picked        = isset( $input[ $key ] ) && is_array( $input[ $key ] ) ? array_map( 'sanitize_key', $input[ $key ] ) : array();
			$clean[ $key ] = array_values( array_intersect( $roles, $picked ) );
		}
		if ( ! $clean['auto_check_comments'] ) {
			$clean['hold_rude_comments'] = false;
		}
		return $clean;
	}

	/**
	 * Roles that may hold a capability, and so may be offered for a check.
	 *
	 * @param string $base_cap Underlying capability, such as edit_posts.
	 * @return array Role slug => translated role name.
	 */
	public static function roles_with( $base_cap ) {
		$roles = array();
		foreach ( wp_roles()->roles as $slug => $role ) {
			if ( ! empty( $role['capabilities'][ $base_cap ] ) ) {
				$roles[ $slug ] = translate_user_role( $role['name'] );
			}
		}
		return $roles;
	}

	/**
	 * Roles allowed for one kind of check. When the setting was never saved, every role with the base capability.
	 *
	 * @param string $kind 'post' or 'comment'.
	 * @return array Role slugs.
	 */
	public static function allowed_roles( $kind ) {
		$base   = 'post' === $kind ? 'edit_posts' : 'moderate_comments';
		$stored = self::get( 'post' === $kind ? 'post_roles' : 'comment_roles' );
		return is_array( $stored ) ? $stored : array_keys( self::roles_with( $base ) );
	}

	/**
	 * Maps the plugin's capabilities: a user may check when one of their roles is allowed and
	 * they also hold the underlying capability.
	 *
	 * @param array  $caps    Primitive capabilities required.
	 * @param string $cap     Capability being checked.
	 * @param int    $user_id User.
	 * @return array
	 */
	public static function map_meta_cap( $caps, $cap, $user_id ) {
		if ( self::CAP_POSTS !== $cap && self::CAP_COMMENTS !== $cap ) {
			return $caps;
		}
		$kind = self::CAP_POSTS === $cap ? 'post' : 'comment';
		$user = get_userdata( $user_id );
		if ( ! $user || ! array_intersect( (array) $user->roles, self::allowed_roles( $kind ) ) ) {
			return array( 'do_not_allow' );
		}
		return array( 'post' === $kind ? 'edit_posts' : 'moderate_comments' );
	}

	/**
	 * Activation: store the defaults once so the option exists and does not autoload more than needed.
	 */
	public static function activate() {
		add_option( self::OPTION, self::defaults() );
	}

	/**
	 * Deactivation: stop scheduled work. Settings, connections and results stay until uninstall.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'betweenarguments_process_queue' );
		wp_clear_scheduled_hook( 'betweenarguments_run_job' );
	}
}
