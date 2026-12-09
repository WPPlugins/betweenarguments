<?php
/**
 * Reading a check result: what needs a moderator's attention, and how to show it to staff.
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Helpers for the `data` object of a check.
 */
class BetweenArguments_Result {

	/**
	 * Score from which a rating counts as present, on the contract's 0 to 4 scale. A higher score always
	 * means more of what the rating's title names; for `respect` (titled "Rudeness") 2.5 and up are the
	 * steps "Dismissive" and "Hostile".
	 */
	const THRESHOLD = 2.5;

	/**
	 * Tone signals that count for moderation from the threshold up, besides rudeness.
	 */
	const SIGNAL_KEYS = array( 'sarcasm', 'condescension', 'bad-faith', 'loaded-wording', 'group-framing' );

	/**
	 * Labels used only when a rating arrives without a numeric score. Decisions come from `key` and
	 * `score`; label text can be reworded, so this is a fallback for incomplete data and nothing more.
	 */
	const RUDE_LABELS_FALLBACK = array( 'dismissive', 'hostile' );

	/**
	 * Attention levels, from most to least urgent.
	 */
	const HIGH = 2;
	const SOME = 1;
	const NONE = 0;

	/**
	 * Normalizes a tone key: the service may prefix them with "tone-".
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function tone_key( $key ) {
		$key = sanitize_key( (string) $key );
		return 0 === strpos( $key, 'tone-' ) ? substr( $key, 5 ) : $key;
	}

	/**
	 * What a moderator should know about a result. Tone counts more than fallacy labels: a hasty
	 * generalization is no reason to moderate, rudeness and personal attacks are.
	 *
	 * @param array $data The `data` object of a check.
	 * @return array { level: int, rude: bool, personal_attack: bool, signals: string[] }
	 */
	public static function assess( $data ) {
		$rude    = false;
		$attack  = false;
		$signals = array();

		$tone       = isset( $data['tone'] ) && is_array( $data['tone'] ) ? $data['tone'] : array();
		$highlights = isset( $tone['highlights'] ) && is_array( $tone['highlights'] ) ? $tone['highlights'] : array();
		$ratings    = isset( $tone['ratings'] ) && is_array( $tone['ratings'] ) ? $tone['ratings'] : array();

		// One entry per key: the full ratings first, then highlights for keys the ratings lack.
		$items = array();
		foreach ( array_merge( $ratings, $highlights ) as $item ) {
			if ( is_array( $item ) && isset( $item['key'] ) ) {
				$key = self::tone_key( $item['key'] );
				if ( ! isset( $items[ $key ] ) || ( null === self::level( $items[ $key ] ) && null !== self::level( $item ) ) ) {
					$items[ $key ] = $item;
				}
			}
		}

		foreach ( $items as $key => $item ) {
			$level = self::level( $item );
			$label = isset( $item['label'] ) ? (string) $item['label'] : '';
			if ( 'respect' === $key ) {
				$rude = null !== $level
					? $level >= self::THRESHOLD
					: in_array( strtolower( trim( $label ) ), self::RUDE_LABELS_FALLBACK, true );
			} elseif ( in_array( $key, self::SIGNAL_KEYS, true ) ) {
				// Without a score, a signal counts when the service highlighted it (signals are only highlighted when present).
				$present = null !== $level ? $level >= self::THRESHOLD : self::highlighted( $highlights, $key );
				if ( $present ) {
					$signals[] = ( isset( $item['title'] ) ? (string) $item['title'] : $key ) . ( '' !== $label ? ': ' . $label : '' );
				}
			}
		}
		$fallacies = isset( $data['fallacies'] ) && is_array( $data['fallacies'] ) ? $data['fallacies'] : array();
		foreach ( $fallacies as $fallacy ) {
			if ( is_array( $fallacy ) && isset( $fallacy['slug'] ) && false !== strpos( (string) $fallacy['slug'], 'ad-hominem' ) ) {
				$attack = true;
			}
		}

		$level = ( $rude || $attack ) ? self::HIGH : ( $signals ? self::SOME : self::NONE );

		$assessment = array(
			'level'           => $level,
			'rude'            => $rude,
			'personal_attack' => $attack,
			'signals'         => $signals,
		);

		/**
		 * Filters how much moderator attention a checked comment gets.
		 *
		 * @param array $assessment { level: 0 none, 1 some, 2 high; rude; personal_attack; signals }.
		 * @param array $data       The check result.
		 */
		return apply_filters( 'betweenarguments_comment_attention', $assessment, $data );
	}

	/**
	 * A rating's score on the contract's 0 to 4 scale, or null when it has no numeric score.
	 *
	 * @param array $item Rating or highlight.
	 * @return float|null
	 */
	public static function level( $item ) {
		if ( ! isset( $item['score'] ) || ! is_numeric( $item['score'] ) ) {
			return null;
		}
		$max = isset( $item['max_score'] ) && is_numeric( $item['max_score'] ) && (float) $item['max_score'] > 0 ? (float) $item['max_score'] : 4.0;
		return (float) $item['score'] * 4.0 / $max;
	}

	/**
	 * Whether a key is among the highlights.
	 *
	 * @param array  $highlights Highlights.
	 * @param string $key        Normalized key.
	 * @return bool
	 */
	private static function highlighted( $highlights, $key ) {
		foreach ( $highlights as $item ) {
			if ( is_array( $item ) && isset( $item['key'] ) && self::tone_key( $item['key'] ) === $key ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Escaped URL when it is http or https, else ''.
	 *
	 * @param mixed $url URL from the service.
	 * @return string
	 */
	public static function safe_url( $url ) {
		return is_string( $url ) && preg_match( '#^https?://#i', $url ) ? esc_url( $url ) : '';
	}

	/**
	 * Translated mode name.
	 *
	 * @param string $mode Mode.
	 * @return string
	 */
	public static function mode_label( $mode ) {
		switch ( $mode ) {
			case 'tone':
				return __( 'Quick check with tone', 'betweenarguments' );
			case 'deep':
				return __( 'Deep review', 'betweenarguments' );
			default:
				return __( 'Quick check', 'betweenarguments' );
		}
	}

	/**
	 * Name of a tier for people. The plan names come from the service's `plans` list (contract: never a
	 * name of the plugin's own); the translated names below are only for when no list is at hand yet.
	 *
	 * @param string     $tier  Tier.
	 * @param array|null $plans Plans from /me; when empty, the ones cached for the site or the current user.
	 * @return string
	 */
	public static function tier_label( $tier, $plans = null ) {
		$tier = sanitize_key( (string) $tier );
		if ( 'guest' === $tier ) {
			return __( 'Guest (no account)', 'betweenarguments' );
		}
		if ( empty( $plans ) ) {
			$plans = self::known_plans();
		}
		foreach ( (array) $plans as $plan ) {
			if ( is_array( $plan ) && isset( $plan['tier'], $plan['name'] ) && $tier === $plan['tier'] && '' !== trim( (string) $plan['name'] ) ) {
				return sanitize_text_field( (string) $plan['name'] );
			}
		}
		switch ( $tier ) {
			case 'member':
				return __( 'Free account', 'betweenarguments' );
			case 'api':
				return __( 'API access', 'betweenarguments' );
			default:
				return ucfirst( $tier );
		}
	}

	/**
	 * Plans cached from /me for the site's or the current user's connection. Makes no request.
	 *
	 * @return array
	 */
	private static function known_plans() {
		$scopes = array( 'site' );
		if ( get_current_user_id() ) {
			$scopes[] = 'user:' . get_current_user_id();
		}
		foreach ( $scopes as $scope ) {
			$cached = BetweenArguments_Credentials::cached( array( 'scope' => $scope ) );
			if ( ! empty( $cached['plans'] ) && is_array( $cached['plans'] ) ) {
				return $cached['plans'];
			}
		}
		return array();
	}

	/**
	 * HTML for the details of a result, for staff only. Every value is escaped.
	 *
	 * @param array $data The `data` object of a check.
	 * @return string
	 */
	public static function details_html( $data ) {
		$out      = '';
		$strength = isset( $data['strength'] ) && is_array( $data['strength'] ) ? $data['strength'] : array();
		$reason   = isset( $data['reasoning'] ) && is_array( $data['reasoning'] ) ? $data['reasoning'] : array();

		if ( ! empty( $reason['heading'] ) ) {
			$out .= '<p class="betweenarguments-strength"><strong>' . esc_html( $reason['heading'] ) . '</strong>';
			if ( ! empty( $reason['description'] ) ) {
				$out .= '<br>' . esc_html( $reason['description'] );
			}
			$out .= '</p>';
		} elseif ( ! empty( $strength['label'] ) ) {
			$out .= '<p class="betweenarguments-strength">' . esc_html__( 'Strength:', 'betweenarguments' ) . ' <strong>' . esc_html( $strength['label'] ) . '</strong>';
			if ( isset( $strength['steps'] ) && is_numeric( $strength['steps'] ) ) {
				$max = isset( $strength['max_steps'] ) ? (int) $strength['max_steps'] : 5;
				/* translators: 1: rating steps, 2: maximum steps. */
				$out .= ' <span class="betweenarguments-steps">' . esc_html( sprintf( __( '(%1$d of %2$d)', 'betweenarguments' ), (int) $strength['steps'], $max ) ) . '</span>';
			}
			$out .= '</p>';
		}

		$fallacies = isset( $data['fallacies'] ) && is_array( $data['fallacies'] ) ? $data['fallacies'] : array();
		if ( $fallacies ) {
			$out .= '<p class="betweenarguments-subhead">' . esc_html__( 'Likely fallacies', 'betweenarguments' ) . '</p><ul class="betweenarguments-list">';
			foreach ( $fallacies as $fallacy ) {
				if ( ! is_array( $fallacy ) ) {
					continue;
				}
				$title = isset( $fallacy['title'] ) ? $fallacy['title'] : '';
				$url   = self::safe_url( isset( $fallacy['url'] ) ? $fallacy['url'] : '' );
				$out  .= '<li>' . ( $url ? '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . esc_html( $title ) . '</a>' : '<strong>' . esc_html( $title ) . '</strong>' );
				if ( ! empty( $fallacy['definition'] ) ) {
					$out .= ': ' . esc_html( $fallacy['definition'] );
				}
				$out .= '</li>';
			}
			$out .= '</ul>';
		} elseif ( ! empty( $strength['steps'] ) ) {
			$out .= '<p>' . esc_html__( 'No likely fallacies found.', 'betweenarguments' ) . '</p>';
		}

		$tone = isset( $data['tone'] ) && is_array( $data['tone'] ) ? $data['tone'] : null;
		if ( $tone ) {
			$highlights = isset( $tone['highlights'] ) && is_array( $tone['highlights'] ) ? $tone['highlights'] : array();
			$out       .= '<p class="betweenarguments-subhead">' . esc_html__( 'Tone', 'betweenarguments' ) . '</p>';
			if ( $highlights ) {
				$out .= '<ul class="betweenarguments-list">';
				foreach ( $highlights as $item ) {
					if ( is_array( $item ) ) {
						$out .= '<li>' . esc_html( isset( $item['title'] ) ? $item['title'] : '' ) . ': <strong>' . esc_html( isset( $item['label'] ) ? $item['label'] : '' ) . '</strong></li>';
					}
				}
				$out .= '</ul>';
			} else {
				$out .= '<p>' . esc_html__( 'Nothing stands out in the tone.', 'betweenarguments' ) . '</p>';
			}
		}

		$report = self::safe_url( isset( $data['report_url'] ) ? $data['report_url'] : '' );
		if ( $report ) {
			$out .= '<p><a href="' . $report . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Full report on BetweenArguments', 'betweenarguments' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'betweenarguments' ) . '</span></a></p>';
		}
		return $out;
	}
}
