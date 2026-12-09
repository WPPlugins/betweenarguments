<?php
/**
 * Plugin Name:       BetweenArguments
 * Description:       Check the reasoning of a post before you publish it, and give moderators a private reasoning and tone check for comments. Uses the BetweenArguments.com service.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            BetweenArguments.com
 * Author URI:        https://betweenarguments.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       betweenarguments
 * Domain Path:       /languages
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BETWEENARGUMENTS_VERSION', '0.1.0' );
define( 'BETWEENARGUMENTS_FILE', __FILE__ );
define( 'BETWEENARGUMENTS_DIR', plugin_dir_path( __FILE__ ) );
define( 'BETWEENARGUMENTS_URL', plugin_dir_url( __FILE__ ) );

require_once BETWEENARGUMENTS_DIR . 'includes/class-betweenarguments-text.php';
require_once BETWEENARGUMENTS_DIR . 'includes/class-betweenarguments-settings.php';
require_once BETWEENARGUMENTS_DIR . 'includes/class-betweenarguments-client.php';
require_once BETWEENARGUMENTS_DIR . 'includes/class-betweenarguments-credentials.php';
require_once BETWEENARGUMENTS_DIR . 'includes/class-betweenarguments-service.php';
require_once BETWEENARGUMENTS_DIR . 'includes/class-betweenarguments-result.php';
require_once BETWEENARGUMENTS_DIR . 'includes/class-betweenarguments-jobs.php';
require_once BETWEENARGUMENTS_DIR . 'includes/class-betweenarguments-comment-queue.php';
require_once BETWEENARGUMENTS_DIR . 'includes/class-betweenarguments-rest.php';
require_once BETWEENARGUMENTS_DIR . 'includes/class-betweenarguments-admin.php';
require_once BETWEENARGUMENTS_DIR . 'includes/class-betweenarguments-editor.php';
require_once BETWEENARGUMENTS_DIR . 'includes/class-betweenarguments-comments-screen.php';
require_once BETWEENARGUMENTS_DIR . 'includes/class-betweenarguments-public-form.php';
require_once BETWEENARGUMENTS_DIR . 'includes/class-betweenarguments-privacy.php';

register_activation_hook( __FILE__, array( 'BetweenArguments_Settings', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'BetweenArguments_Settings', 'deactivate' ) );

add_action( 'plugins_loaded', 'betweenarguments_boot' );

/**
 * Hooks every part of the plugin into WordPress.
 */
function betweenarguments_boot() {
	BetweenArguments_Settings::init();
	BetweenArguments_Jobs::init();
	BetweenArguments_Comment_Queue::init();
	BetweenArguments_Rest::init();
	BetweenArguments_Admin::init();
	BetweenArguments_Editor::init();
	BetweenArguments_Comments_Screen::init();
	BetweenArguments_Public_Form::init();
	BetweenArguments_Privacy::init();
}
