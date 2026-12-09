<?php
/**
 * Optional "Check my reasoning" button on the public comment form. Off by default.
 *
 * The visitor's browser calls BetweenArguments directly, as a guest: the site's token is never used,
 * the site's server is not involved, and the result is shown only in that visitor's browser.
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public comment form integration.
 */
class BetweenArguments_Public_Form {

	/**
	 * Hooks.
	 */
	public static function init() {
		if ( ! BetweenArguments_Settings::get( 'public_self_check' ) ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'comment_form_field_comment', array( __CLASS__, 'field' ), 20 );
	}

	/**
	 * Whether this page has an open comment form.
	 *
	 * @return bool
	 */
	private static function applies() {
		return is_singular() && comments_open();
	}

	/**
	 * Script and style, only where a comment form is shown.
	 */
	public static function enqueue() {
		if ( ! self::applies() ) {
			return;
		}
		$base = BetweenArguments_Client::browser_base_url();
		wp_enqueue_style( 'betweenarguments-public', BETWEENARGUMENTS_URL . 'assets/css/public.css', array(), BETWEENARGUMENTS_VERSION );
		wp_enqueue_script( 'betweenarguments-public', BETWEENARGUMENTS_URL . 'assets/js/public.js', array(), BETWEENARGUMENTS_VERSION, true );
		wp_add_inline_script(
			'betweenarguments-public',
			'window.betweenargumentsPublic = ' . wp_json_encode(
				array(
					'endpoint' => $base . '/api/plugin/v1',
					'client'   => BetweenArguments_Client::client_header(),
					'locale'   => str_replace( '_', '-', get_locale() ),
					'strings'  => array(
						'empty'         => __( 'Write your comment first.', 'betweenarguments' ),
						'checking'      => __( 'Checking…', 'betweenarguments' ),
						'strength'      => __( 'Strength', 'betweenarguments' ),
						/* translators: 1: strength label, 2: steps, 3: maximum steps. */
						'strengthAria'  => __( 'Strength: %1$s, %2$s of %3$s', 'betweenarguments' ),
						'fallacies'     => __( 'Likely fallacies', 'betweenarguments' ),
						'noFallacies'   => __( 'No likely fallacies found.', 'betweenarguments' ),
						'tone'          => __( 'Tone', 'betweenarguments' ),
						/* translators: 1: length of the text, 2: limit. */
						'tooLong'       => __( 'Your text has %1$s characters. A check without an account takes up to %2$s.', 'betweenarguments' ),
						/* translators: %s: number of characters. */
						'firstPart'     => __( 'Check the first %s characters', 'betweenarguments' ),
						'handoff'       => __( 'Continue on BetweenArguments', 'betweenarguments' ),
						'handoffReady'  => __( 'Open your text on BetweenArguments', 'betweenarguments' ),
						'handoffOpened' => __( 'Opened on BetweenArguments in a new tab. Nothing is analyzed until you press the button there.', 'betweenarguments' ),
						/* translators: %s: time such as 4:12. */
						'wait'          => __( 'You can check again in %s.', 'betweenarguments' ),
						'retry'         => __( 'Try again', 'betweenarguments' ),
						'newTab'        => __( '(opens in a new tab)', 'betweenarguments' ),
						'failed'        => __( 'BetweenArguments could not be reached. Try again in a moment.', 'betweenarguments' ),
						'private'       => __( 'Only you can see this result. It is not posted with your comment.', 'betweenarguments' ),
					),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Adds the button below the comment field. Hidden until the script runs.
	 *
	 * @param string $field Comment field HTML.
	 * @return string
	 */
	public static function field( $field ) {
		if ( ! self::applies() ) {
			return $field;
		}
		$privacy = BetweenArguments_Client::browser_base_url() . '/privacy';
		$box     = '<div class="betweenarguments-selfcheck" hidden>'
			. '<p class="betweenarguments-selfcheck__note" id="betweenarguments-selfcheck-note">'
			. esc_html__( 'Optional: check the reasoning of your comment before you post it. Pressing the button sends your text from your browser to BetweenArguments.com, a separate service; nothing is posted, and the result is shown only to you.', 'betweenarguments' )
			. ' <a href="' . esc_url( $privacy ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'BetweenArguments privacy policy', 'betweenarguments' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'betweenarguments' ) . '</span></a></p>'
			. '<button type="button" class="betweenarguments-selfcheck__button" aria-describedby="betweenarguments-selfcheck-note">' . esc_html__( 'Check my reasoning', 'betweenarguments' ) . '</button>'
			. '<div class="betweenarguments-selfcheck__result" role="status" aria-live="polite"></div>'
			. '</div>';
		return $field . $box;
	}
}
