<?php
/**
 * The "Check reasoning" panel in the block editor (sidebar and pre-publish panel) and the
 * classic editor (meta box), plus the remembered last result of a post.
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Editor integration.
 */
class BetweenArguments_Editor {

	const META_LAST = '_betweenarguments_last';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue_block_editor' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_classic' ) );
	}

	/**
	 * Post types that get the panel: those with an editor and an admin screen.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$types = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'names' ) as $type ) {
			if ( post_type_supports( $type, 'editor' ) && 'attachment' !== $type && 'wp_block' !== $type ) {
				$types[] = $type;
			}
		}
		/**
		 * Filters the post types that get the "Check reasoning" panel.
		 *
		 * @param string[] $types Post type names.
		 */
		return (array) apply_filters( 'betweenarguments_post_types', $types );
	}

	/**
	 * Registers the shared panel script and its configuration.
	 *
	 * @param int $post_id Post being edited.
	 */
	private static function register_panel( $post_id ) {
		wp_register_style( 'betweenarguments-panel', BETWEENARGUMENTS_URL . 'assets/css/panel.css', array( 'wp-components' ), BETWEENARGUMENTS_VERSION );
		wp_register_script(
			'betweenarguments-panel',
			BETWEENARGUMENTS_URL . 'assets/js/panel.js',
			array( 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n' ),
			BETWEENARGUMENTS_VERSION,
			true
		);
		wp_add_inline_script(
			'betweenarguments-panel',
			'window.betweenargumentsConfig = ' . wp_json_encode(
				array(
					'postId'     => (int) $post_id,
					'remember'   => (bool) BetweenArguments_Settings::get( 'remember_results' ),
					'locale'     => str_replace( '_', '-', get_user_locale() ),
					// Without a connection the panel checks from the author's browser, as a guest.
					'browserApi' => BetweenArguments_Client::browser_base_url() . '/api/plugin/v1',
					'client'     => BetweenArguments_Client::client_header(),
				)
			) . ';',
			'before'
		);
		wp_set_script_translations( 'betweenarguments-panel', 'betweenarguments', BETWEENARGUMENTS_DIR . 'languages' );
	}

	/**
	 * Block editor: sidebar and pre-publish panel, for allowed users and post types.
	 */
	public static function enqueue_block_editor() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || ! in_array( $screen->post_type, self::post_types(), true ) ) {
			return;
		}
		if ( ! current_user_can( BetweenArguments_Settings::CAP_POSTS ) ) {
			return;
		}
		$post_id = get_the_ID();
		self::register_panel( $post_id ? $post_id : 0 );
		wp_enqueue_style( 'betweenarguments-panel' );
		wp_enqueue_script(
			'betweenarguments-editor',
			BETWEENARGUMENTS_URL . 'assets/js/editor.js',
			array( 'betweenarguments-panel', 'wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-data', 'wp-blocks', 'wp-element', 'wp-i18n' ),
			BETWEENARGUMENTS_VERSION,
			true
		);
		wp_set_script_translations( 'betweenarguments-editor', 'betweenarguments', BETWEENARGUMENTS_DIR . 'languages' );
	}

	/**
	 * Classic editor meta box. The flag hides it from the block editor, which has its own panel.
	 *
	 * @param string $post_type Post type.
	 */
	public static function add_meta_box( $post_type ) {
		if ( ! in_array( $post_type, self::post_types(), true ) || ! current_user_can( BetweenArguments_Settings::CAP_POSTS ) ) {
			return;
		}
		add_meta_box(
			'betweenarguments',
			__( 'Check reasoning', 'betweenarguments' ),
			array( __CLASS__, 'render_meta_box' ),
			$post_type,
			'side',
			'default',
			array( '__back_compat_meta_box' => true )
		);
	}

	/**
	 * Meta box markup; the script fills it in.
	 */
	public static function render_meta_box() {
		echo '<div id="betweenarguments-classic" class="betweenarguments-classic"><p class="hide-if-js">' . esc_html__( 'The reasoning check needs JavaScript.', 'betweenarguments' ) . '</p></div>';
	}

	/**
	 * Scripts for the classic editor screen.
	 *
	 * @param string $hook Admin page.
	 */
	public static function enqueue_classic( $hook ) {
		if ( 'post.php' !== $hook && 'post-new.php' !== $hook ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || $screen->is_block_editor() || ! in_array( $screen->post_type, self::post_types(), true ) || ! current_user_can( BetweenArguments_Settings::CAP_POSTS ) ) {
			return;
		}
		$post_id = get_the_ID();
		self::register_panel( $post_id ? $post_id : 0 );
		wp_enqueue_style( 'betweenarguments-panel' );
		wp_enqueue_script( 'betweenarguments-classic', BETWEENARGUMENTS_URL . 'assets/js/classic.js', array( 'betweenarguments-panel', 'wp-element', 'wp-i18n' ), BETWEENARGUMENTS_VERSION, true );
		wp_set_script_translations( 'betweenarguments-classic', 'betweenarguments', BETWEENARGUMENTS_DIR . 'languages' );
	}

	/**
	 * Stores the last whole-post result in private post meta, when that setting is on.
	 *
	 * @param int    $post_id Post.
	 * @param string $text    Text that was checked.
	 * @param string $mode    Mode.
	 * @param string $scope   post, selection or first_part.
	 * @param array  $body    Check response body.
	 * @return array|null What the panel shows as the saved result.
	 */
	public static function save_result( $post_id, $text, $mode, $scope, $body ) {
		if ( ! BetweenArguments_Settings::get( 'remember_results' ) || ! in_array( $scope, array( 'post', 'first_part' ), true ) || ! get_post( $post_id ) ) {
			return null;
		}
		$saved = array(
			'checked_at'  => time(),
			'mode'        => $mode,
			'scope'       => $scope,
			'length'      => BetweenArguments_Text::length( $text ),
			'fingerprint' => BetweenArguments_Text::fingerprint( $text ),
			'tier'        => isset( $body['account']['tier'] ) ? sanitize_key( $body['account']['tier'] ) : '',
			'result'      => $body['data'],
		);
		update_post_meta( $post_id, self::META_LAST, wp_slash( $saved ) );
		return $saved;
	}

	/**
	 * The stored result of a post, or null.
	 *
	 * @param int $post_id Post.
	 * @return array|null
	 */
	public static function saved_result( $post_id ) {
		if ( ! BetweenArguments_Settings::get( 'remember_results' ) ) {
			return null;
		}
		$saved = get_post_meta( $post_id, self::META_LAST, true );
		return is_array( $saved ) && isset( $saved['result'] ) ? $saved : null;
	}
}
