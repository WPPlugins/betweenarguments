<?php
/**
 * Settings page (Settings → BetweenArguments), the personal connection on the profile page, and
 * the one notice the plugin shows outside its own screens: a revoked site connection.
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin screens.
 */
class BetweenArguments_Admin {

	const PAGE = 'betweenarguments';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'profile_section' ) );
		add_action( 'admin_notices', array( __CLASS__, 'reconnect_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BETWEENARGUMENTS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Adds the settings page.
	 */
	public static function menu() {
		add_options_page( __( 'BetweenArguments', 'betweenarguments' ), __( 'BetweenArguments', 'betweenarguments' ), 'manage_options', self::PAGE, array( __CLASS__, 'render_page' ) );
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Settings', 'betweenarguments' ) . '</a>' );
		return $links;
	}

	/**
	 * Registers the settings option.
	 */
	public static function register_settings() {
		register_setting(
			self::PAGE,
			BetweenArguments_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'BetweenArguments_Settings', 'sanitize' ),
				'default'           => BetweenArguments_Settings::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Scripts for the settings page, the profile page, and the dismissible notice.
	 *
	 * @param string $hook Admin page.
	 */
	public static function enqueue( $hook ) {
		$settings = 'settings_page_' . self::PAGE === $hook;
		$profile  = 'profile.php' === $hook && self::profile_allowed();
		$notice   = self::show_reconnect_notice();
		if ( ! $settings && ! $profile && ! $notice ) {
			return;
		}
		wp_enqueue_style( 'betweenarguments-admin', BETWEENARGUMENTS_URL . 'assets/css/admin.css', array(), BETWEENARGUMENTS_VERSION );
		wp_enqueue_script( 'betweenarguments-connect', BETWEENARGUMENTS_URL . 'assets/js/connect.js', array( 'wp-api-fetch', 'wp-i18n' ), BETWEENARGUMENTS_VERSION, true );
		wp_set_script_translations( 'betweenarguments-connect', 'betweenarguments', BETWEENARGUMENTS_DIR . 'languages' );
	}

	/**
	 * Whether the current user gets the personal connection on their profile.
	 *
	 * @return bool
	 */
	public static function profile_allowed() {
		return BetweenArguments_Settings::get( 'personal_connections' ) && current_user_can( BetweenArguments_Settings::CAP_POSTS );
	}

	/**
	 * Whether to show the revoked-connection notice on this screen.
	 *
	 * @return bool
	 */
	private static function show_reconnect_notice() {
		if ( ! current_user_can( 'manage_options' ) || ! BetweenArguments_Credentials::needs_reconnect( 'site' ) || '' !== BetweenArguments_Credentials::token( 'site' ) ) {
			return false;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && in_array( $screen->id, array( 'dashboard', 'plugins' ), true );
	}

	/**
	 * Notice after the service rejected the site's token. Dismissible; it also goes away on reconnecting.
	 */
	public static function reconnect_notice() {
		if ( ! self::show_reconnect_notice() ) {
			return;
		}
		printf(
			'<div class="notice notice-warning is-dismissible betweenarguments-reconnect-notice" data-scope="site"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'BetweenArguments no longer accepts this site’s connection. Comment checks are stopped and post checks run from each author’s browser as a guest until it is reconnected.', 'betweenarguments' ),
			esc_url( admin_url( 'options-general.php?page=' . self::PAGE . '#betweenarguments-connection' ) ),
			esc_html__( 'Reconnect', 'betweenarguments' )
		);
	}

	/**
	 * Human wording for a wait in seconds.
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	public static function wait_words( $seconds ) {
		$seconds = (int) $seconds;
		if ( $seconds <= 0 ) {
			return __( 'no wait between checks', 'betweenarguments' );
		}
		if ( 0 === $seconds % 60 ) {
			$minutes = $seconds / 60;
			/* translators: %s: number of minutes. */
			return sprintf( _n( 'a %s-minute wait between checks', 'a %s-minute wait between checks', $minutes, 'betweenarguments' ), number_format_i18n( $minutes ) );
		}
		/* translators: %s: number of seconds. */
		return sprintf( _n( 'a %s-second wait between checks', 'a %s-second wait between checks', $seconds, 'betweenarguments' ), number_format_i18n( $seconds ) );
	}

	/**
	 * One sentence about an account's limits, built from the service's account object.
	 *
	 * @param array|null $account Account.
	 * @return string
	 */
	public static function limits_sentence( $account ) {
		if ( ! is_array( $account ) ) {
			return '';
		}
		$parts = array();
		if ( isset( $account['max_length'] ) && null !== $account['max_length'] ) {
			/* translators: %s: number of characters. */
			$parts[] = sprintf( __( 'up to %s characters per check', 'betweenarguments' ), number_format_i18n( (int) $account['max_length'] ) );
		}
		$parts[] = self::wait_words( isset( $account['cooldown'] ) ? (int) $account['cooldown'] : 0 );
		$modes   = isset( $account['modes'] ) ? array_map( array( 'BetweenArguments_Result', 'mode_label' ), (array) $account['modes'] ) : array();
		if ( $modes ) {
			/* translators: %s: list of kinds of check. */
			$parts[] = sprintf( __( 'checks: %s', 'betweenarguments' ), implode( ', ', $modes ) );
		}
		if ( ! empty( $account['deep']['limit'] ) ) {
			/* translators: 1: remaining deep reviews, 2: monthly deep reviews. */
			$parts[] = sprintf( __( '%1$s of %2$s deep reviews left this month', 'betweenarguments' ), number_format_i18n( (int) $account['deep']['remaining'] ), number_format_i18n( (int) $account['deep']['limit'] ) );
		}
		if ( ! empty( $account['api']['limit'] ) ) {
			/* translators: 1: checks used, 2: monthly allowance. */
			$parts[] = sprintf( __( '%1$s of %2$s checks used this month', 'betweenarguments' ), number_format_i18n( (int) $account['api']['used'] ), number_format_i18n( (int) $account['api']['limit'] ) );
		}
		return ucfirst( implode( '; ', $parts ) ) . '.';
	}

	/**
	 * The connection box for a scope. Connect, disconnect and the token field are handled by connect.js.
	 *
	 * @param string $scope 'site' or 'user'.
	 */
	public static function render_connection( $scope ) {
		$cred_scope = 'site' === $scope ? 'site' : 'user:' . get_current_user_id();
		$status     = BetweenArguments_Service::status( BetweenArguments_Credentials::from_scope( $cred_scope ) );
		$info       = BetweenArguments_Credentials::info( $cred_scope );
		$reconnect  = BetweenArguments_Credentials::needs_reconnect( $cred_scope ) && ! $info;
		$account    = $status['account'];
		?>
		<div class="betweenarguments-connect" data-scope="<?php echo esc_attr( $scope ); ?>">
			<?php if ( $reconnect ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'BetweenArguments no longer accepts the saved connection (it was revoked or expired). Connect again below.', 'betweenarguments' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $status['error'] && ! empty( $status['error']['message'] ) ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $status['error']['message'] ); ?></p></div>
			<?php endif; ?>

			<?php if ( $info ) : ?>
				<p class="betweenarguments-connect__who">
					<?php
					if ( 'api' === $info['kind'] ) {
						/* translators: %s: plan name. */
						echo esc_html( sprintf( __( 'Connected with an API token (%s).', 'betweenarguments' ), BetweenArguments_Result::tier_label( isset( $account['tier'] ) ? $account['tier'] : $info['tier'], $status['plans'] ) ) );
					} else {
						echo esc_html(
							sprintf(
								/* translators: 1: account name, 2: account email, 3: plan name. */
								__( 'Connected as %1$s (%2$s), %3$s.', 'betweenarguments' ),
								'' !== $info['name'] ? $info['name'] : __( 'a BetweenArguments account', 'betweenarguments' ),
								'' !== $info['email'] ? $info['email'] : '-',
								BetweenArguments_Result::tier_label( isset( $account['tier'] ) ? $account['tier'] : $info['tier'], $status['plans'] )
							)
						);
					}
					?>
				</p>
				<?php if ( '' !== $info['token_name'] ) : ?>
					<p class="description">
						<?php
						/* translators: %s: name of the connection in the BetweenArguments account. */
						echo esc_html( sprintf( __( 'Shown in the account’s connected apps as “%s”.', 'betweenarguments' ), $info['token_name'] ) );
						?>
					</p>
				<?php endif; ?>
				<p><?php echo esc_html( self::limits_sentence( $account ) ); ?></p>
				<p>
					<button type="button" class="button betweenarguments-disconnect"><?php esc_html_e( 'Disconnect', 'betweenarguments' ); ?></button>
					<?php
					$apps = BetweenArguments_Result::safe_url( isset( $status['urls']['connected_apps'] ) ? $status['urls']['connected_apps'] : '' );
					if ( $apps && 'plugin' === $info['kind'] ) :
						?>
						<a href="<?php echo $apps; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by safe_url(). ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Connected apps in your BetweenArguments account', 'betweenarguments' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'betweenarguments' ); ?></span></a>
					<?php endif; ?>
				</p>
			<?php else : ?>
				<p class="betweenarguments-connect__who">
					<?php
					echo esc_html(
						'site' === $scope
							? __( 'Not connected. Checks run as a guest, without an account.', 'betweenarguments' )
							: __( 'Your own account is not connected. Your checks use the site’s connection, or run as a guest when the site has none.', 'betweenarguments' )
					);
					?>
				</p>
				<?php if ( 'site' === $scope ) : ?>
					<p><?php esc_html_e( 'Without a connection, authors can still check posts: the check then runs from their own browser as a guest, counted per their own network, so it costs the site nothing. Comment checks run from this server and need a connection, because guest checks from a server would be counted against the server’s address and shared with every other site on the same host.', 'betweenarguments' ); ?></p>
				<?php endif; ?>
				<p>
					<button type="button" class="button button-primary betweenarguments-connect-start"><?php esc_html_e( 'Connect to BetweenArguments', 'betweenarguments' ); ?></button>
				</p>
				<p class="description"><?php esc_html_e( 'Opens BetweenArguments.com in a new tab, where you sign in or create a free account and approve this site. The site keeps the token on its server.', 'betweenarguments' ); ?></p>
			<?php endif; ?>
			<div class="betweenarguments-connect__flow" aria-live="polite" hidden></div>

			<details class="betweenarguments-advanced">
				<summary><?php esc_html_e( 'Advanced: paste a token', 'betweenarguments' ); ?></summary>
				<p class="description"><?php esc_html_e( 'Paste a plugin token (starts with bap_, created under Account, Connected apps on BetweenArguments.com) or an API token (starts with ba_, from the API subscription). An API token has no wait between checks, which suits checking many comments.', 'betweenarguments' ); ?></p>
				<p>
					<label class="screen-reader-text" for="betweenarguments-token-<?php echo esc_attr( $scope ); ?>"><?php esc_html_e( 'Token', 'betweenarguments' ); ?></label>
					<input type="password" class="regular-text betweenarguments-token" id="betweenarguments-token-<?php echo esc_attr( $scope ); ?>" autocomplete="off" spellcheck="false" placeholder="bap_… / ba_…">
					<button type="button" class="button betweenarguments-token-save"><?php esc_html_e( 'Save token', 'betweenarguments' ); ?></button>
				</p>
			</details>
		</div>
		<?php
	}

	/**
	 * Plans as the service describes them, so the owner can compare. No prices or copy are hardcoded.
	 *
	 * @param array $plans Plans from /me.
	 */
	private static function render_plans( $plans ) {
		if ( ! $plans ) {
			return;
		}
		?>
		<details class="betweenarguments-plans">
			<summary><?php esc_html_e( 'What each BetweenArguments plan includes', 'betweenarguments' ); ?></summary>
			<ul>
				<?php foreach ( $plans as $plan ) : ?>
					<?php
					if ( ! is_array( $plan ) || empty( $plan['name'] ) ) {
						continue;
					}
					$url = BetweenArguments_Result::safe_url( isset( $plan['url'] ) ? $plan['url'] : '' );
					?>
					<li>
						<strong><?php echo esc_html( $plan['name'] ); ?></strong>
						<?php if ( ! empty( $plan['price'] ) ) : ?>
							(<?php echo esc_html( $plan['price'] ); ?>)
						<?php endif; ?>
						<?php if ( ! empty( $plan['features'] ) && is_array( $plan['features'] ) ) : ?>
							: <?php echo esc_html( implode( '; ', array_map( 'strval', $plan['features'] ) ) ); ?>.
						<?php endif; ?>
						<?php if ( $url ) : ?>
							<a href="<?php echo $url; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by safe_url(). ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Details', 'betweenarguments' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'betweenarguments' ); ?></span></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</details>
		<?php
	}

	/**
	 * A checkbox row.
	 *
	 * @param string $key         Setting.
	 * @param string $label       Label.
	 * @param string $description Help text.
	 * @param bool   $disabled    Disabled.
	 */
	private static function checkbox( $key, $label, $description, $disabled = false ) {
		$id = 'betweenarguments-' . str_replace( '_', '-', $key );
		?>
		<p>
			<label for="<?php echo esc_attr( $id ); ?>">
				<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( BetweenArguments_Settings::OPTION . '[' . $key . ']' ); ?>" value="1" <?php checked( (bool) BetweenArguments_Settings::get( $key ) ); ?> <?php disabled( $disabled ); ?> aria-describedby="<?php echo esc_attr( $id ); ?>-help">
				<?php echo esc_html( $label ); ?>
			</label>
		</p>
		<p class="description" id="<?php echo esc_attr( $id ); ?>-help"><?php echo esc_html( $description ); ?></p>
		<?php
	}

	/**
	 * Role checkboxes for one kind of check.
	 *
	 * @param string $kind 'post' or 'comment'.
	 */
	private static function roles( $kind ) {
		$base    = 'post' === $kind ? 'edit_posts' : 'moderate_comments';
		$key     = 'post' === $kind ? 'post_roles' : 'comment_roles';
		$allowed = BetweenArguments_Settings::allowed_roles( $kind );
		foreach ( BetweenArguments_Settings::roles_with( $base ) as $slug => $name ) {
			$id = 'betweenarguments-' . $kind . '-role-' . $slug;
			?>
			<label for="<?php echo esc_attr( $id ); ?>" class="betweenarguments-role">
				<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( BetweenArguments_Settings::OPTION . '[' . $key . '][]' ); ?>" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $allowed, true ) ); ?>>
				<?php echo esc_html( $name ); ?>
			</label>
			<?php
		}
	}

	/**
	 * The settings page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$base    = BetweenArguments_Client::base_url();
		$status  = BetweenArguments_Service::status( BetweenArguments_Credentials::for_comments() );
		$urls    = $status['urls'];
		$privacy = BetweenArguments_Result::safe_url( isset( $urls['privacy'] ) ? $urls['privacy'] : $base . '/privacy' );
		$terms   = BetweenArguments_Result::safe_url( isset( $urls['terms'] ) ? $urls['terms'] : $base . '/terms' );
		$api_tok = 'api' === ( isset( $status['account']['tier'] ) ? $status['account']['tier'] : '' );
		?>
		<div class="wrap betweenarguments-settings">
			<h1><?php esc_html_e( 'BetweenArguments', 'betweenarguments' ); ?></h1>
			<p><?php esc_html_e( 'BetweenArguments checks a passage for the strength of its reasoning and for likely logical fallacies. This plugin adds that check to the post editor and gives moderators a private check for comments.', 'betweenarguments' ); ?></p>

			<?php if ( BetweenArguments_Client::DEFAULT_BASE_URL !== $base ) : ?>
				<div class="notice notice-info inline"><p>
					<?php
					/* translators: %s: base URL. */
					echo esc_html( sprintf( __( 'This site calls BetweenArguments at %s, set in wp-config.php or by a filter. Remove the setting to use BetweenArguments.com.', 'betweenarguments' ), $base ) );
					?>
				</p></div>
			<?php endif; ?>

			<h2 id="betweenarguments-connection"><?php esc_html_e( 'Connection', 'betweenarguments' ); ?></h2>
			<p><?php esc_html_e( 'The site’s connection is used for comment checks, and for post checks by authors who have not connected an account of their own.', 'betweenarguments' ); ?></p>
			<?php self::render_connection( 'site' ); ?>
			<?php self::render_plans( $status['plans'] ); ?>

			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>

				<h2><?php esc_html_e( 'Who may run checks', 'betweenarguments' ); ?></h2>
				<fieldset>
					<legend class="betweenarguments-legend"><?php esc_html_e( 'Check posts in the editor', 'betweenarguments' ); ?></legend>
					<?php self::roles( 'post' ); ?>
				</fieldset>
				<fieldset>
					<legend class="betweenarguments-legend"><?php esc_html_e( 'Check comments on the Comments screen', 'betweenarguments' ); ?></legend>
					<?php self::roles( 'comment' ); ?>
				</fieldset>
				<input type="hidden" name="<?php echo esc_attr( BetweenArguments_Settings::OPTION . '[post_roles][]' ); ?>" value="">
				<input type="hidden" name="<?php echo esc_attr( BetweenArguments_Settings::OPTION . '[comment_roles][]' ); ?>" value="">

				<h2><?php esc_html_e( 'Editor', 'betweenarguments' ); ?></h2>
				<?php
				self::checkbox( 'remember_results', __( 'Remember the last check of each post', 'betweenarguments' ), __( 'Stored privately with the post, so the panel shows it when the post is opened again. Only people who can edit the post see it.', 'betweenarguments' ) );
				self::checkbox( 'personal_connections', __( 'Let authors connect their own BetweenArguments account on their profile', 'betweenarguments' ), __( 'Their checks then use their own limits and saved reviews instead of sharing the site’s wait and allowance.', 'betweenarguments' ) );
				?>

				<h2><?php esc_html_e( 'Comments', 'betweenarguments' ); ?></h2>
				<p><?php esc_html_e( 'Moderators can check comments from the Comments screen once the site is connected. Results are visible only to staff and nothing is shown on the public site.', 'betweenarguments' ); ?></p>
				<?php
				self::checkbox(
					'auto_check_comments',
					__( 'Check new comments automatically, in the background', 'betweenarguments' ),
					$api_tok
						? __( 'Each new comment is queued and checked by WP-Cron after it is posted; the commenter never waits. Results appear on the Comments screen.', 'betweenarguments' )
						: __( 'Each new comment is queued and checked by WP-Cron after it is posted; the commenter never waits. Recommended only with an API token: other accounts wait between checks and have smaller allowances, so a busy site falls behind.', 'betweenarguments' )
				);
				self::checkbox( 'hold_rude_comments', __( 'Hold a comment for moderation when its tone is rude', 'betweenarguments' ), __( 'Only for comments checked automatically, and only when the account has tone ratings. The comment can already be visible for the short time before the check runs. Nothing else happens on its own.', 'betweenarguments' ), ! BetweenArguments_Settings::get( 'auto_check_comments' ) );
				?>

				<h2><?php esc_html_e( 'Comment form', 'betweenarguments' ); ?></h2>
				<?php
				self::checkbox( 'public_self_check', __( 'Add a “Check my reasoning” button below the comment field', 'betweenarguments' ), __( 'A visitor can check their own comment before posting. Their browser sends the text straight to BetweenArguments.com as a guest, counted per the visitor’s own network, so it does not use this site’s connection or cost the site anything. The box says so before anything is sent, links to the BetweenArguments privacy policy, and shows the service’s own suggestion to create an account when the visitor reaches the guest limit. The result is shown only to that visitor.', 'betweenarguments' ) );
				?>

				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Privacy', 'betweenarguments' ); ?></h2>
			<p><?php esc_html_e( 'The plugin sends BetweenArguments only the text being checked and the kind of check, plus the token when one is connected. It sends no page addresses, no names or e-mail addresses of commenters, and no analytics. Checking comments sends your visitors’ words to BetweenArguments, so mention it in your privacy policy; suggested text is under Settings, Privacy.', 'betweenarguments' ); ?></p>
			<p>
				<?php if ( $privacy ) : ?>
					<a href="<?php echo $privacy; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by safe_url(). ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'BetweenArguments privacy policy', 'betweenarguments' ); ?></a>
				<?php endif; ?>
				<?php if ( $terms ) : ?>
					· <a href="<?php echo $terms; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by safe_url(). ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms of use', 'betweenarguments' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * The personal connection on the user's own profile page.
	 *
	 * @param WP_User $user User whose profile is shown (always the current user for show_user_profile).
	 */
	public static function profile_section( $user ) {
		if ( ! self::profile_allowed() || get_current_user_id() !== (int) $user->ID ) {
			return;
		}
		?>
		<h2 id="betweenarguments"><?php esc_html_e( 'BetweenArguments', 'betweenarguments' ); ?></h2>
		<p><?php esc_html_e( 'Connect your own BetweenArguments account so your reasoning checks in the editor use your own limits and are saved to your account, instead of sharing the site’s connection.', 'betweenarguments' ); ?></p>
		<?php
		self::render_connection( 'user' );
	}
}
