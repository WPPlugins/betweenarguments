<?php
/**
 * Text helpers: normalizing, counting, shortening and hashing the text that is sent for a check.
 *
 * @package BetweenArguments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static text helpers shared by every feature.
 */
class BetweenArguments_Text {

	/**
	 * Longest text the plugin accepts from the browser at all, in characters. A check accepts at most
	 * the account's max_length (6,000 today) and the handoff 90,000; this only stops absurd payloads.
	 */
	const MAX_INPUT = 100000;

	/**
	 * Makes a text safe to send: valid UTF-8, Unix line breaks, no control characters, trimmed.
	 *
	 * The text is never printed as HTML by the plugin, so tags are left alone: "a < b" stays as written.
	 *
	 * @param mixed $text Raw text.
	 * @return string
	 */
	public static function normalize( $text ) {
		if ( ! is_string( $text ) ) {
			return '';
		}
		$text = wp_check_invalid_utf8( $text, true );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text );
		if ( null === $text ) {
			return '';
		}
		$text = trim( $text );
		if ( self::length( $text ) > self::MAX_INPUT ) {
			$text = self::substr( $text, 0, self::MAX_INPUT );
		}
		return $text;
	}

	/**
	 * Length in Unicode code points, which is how the service counts.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	public static function length( $text ) {
		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( $text, 'UTF-8' );
		}
		return (int) preg_match_all( '/./us', $text );
	}

	/**
	 * Substring in code points.
	 *
	 * @param string $text   Text.
	 * @param int    $start  Start.
	 * @param int    $length Length.
	 * @return string
	 */
	public static function substr( $text, $start, $length ) {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, $start, $length, 'UTF-8' );
		}
		preg_match_all( '/./us', $text, $chars );
		return implode( '', array_slice( $chars[0], $start, $length ) );
	}

	/**
	 * Turns post or comment HTML into readable text with paragraph breaks.
	 *
	 * @param string $html HTML, possibly with block comments and shortcodes.
	 * @return string
	 */
	public static function from_html( $html ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return '';
		}
		$html = strip_shortcodes( $html );
		$html = preg_replace( '/<!--.*?-->/s', '', $html );
		$html = preg_replace( '#<(script|style|figure|svg|iframe|noscript)\b[^>]*>.*?</\1>#is', '', $html );
		$html = preg_replace( '#<br\s*/?>#i', "\n", $html );
		$html = preg_replace( '#</(p|div|h[1-6]|li|blockquote|pre|tr|section|article|header|footer|ul|ol|table|dd|dt)>#i', "$0\n\n", $html );
		$text = wp_strip_all_tags( $html, false );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( "\xC2\xA0", ' ', $text );
		$text = preg_replace( '/[ \t]+/u', ' ', $text );
		$text = preg_replace( '/ *\n */u', "\n", $text );
		$text = preg_replace( "/\n{3,}/u", "\n\n", $text );
		return self::normalize( $text );
	}

	/**
	 * Returns the first part of a text, at most $limit characters, cut after the last full sentence.
	 * Falls back to the last line break or space, and only cuts mid-word when there is no other choice.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Maximum length in characters.
	 * @return string
	 */
	public static function first_part( $text, $limit ) {
		$limit = max( 1, (int) $limit );
		if ( self::length( $text ) <= $limit ) {
			return $text;
		}
		$head = self::substr( $text, 0, $limit );
		$min  = (int) floor( $limit * 0.3 );
		if ( preg_match_all( '/[.!?…]["”’)\]]*(?=\s)|\n/u', $head . ' ', $matches, PREG_OFFSET_CAPTURE ) ) {
			$last = end( $matches[0] );
			$cut  = self::length( substr( $head, 0, $last[1] + strlen( $last[0] ) ) );
			if ( $cut >= $min ) {
				return rtrim( self::substr( $head, 0, $cut ) );
			}
		}
		if ( preg_match( '/^\s/u', self::substr( $text, $limit, 1 ) ) ) {
			return rtrim( $head );
		}
		$space = strrpos( $head, ' ' );
		if ( false !== $space && self::length( substr( $head, 0, $space ) ) >= $min ) {
			return rtrim( substr( $head, 0, $space ) );
		}
		return $head;
	}

	/**
	 * A short fingerprint of a text (FNV-1a, 32 bits, over UTF-8 bytes), so the editor can tell
	 * whether the post changed since its saved result. The browser computes the same value.
	 *
	 * @param string $text Text.
	 * @return string Eight hex characters.
	 */
	public static function fingerprint( $text ) {
		$hash  = 0x811c9dc5;
		$bytes = strlen( $text );
		for ( $i = 0; $i < $bytes; $i++ ) {
			$hash ^= ord( $text[ $i ] );
			$hash  = ( $hash * 0x01000193 ) & 0xffffffff;
		}
		return str_pad( dechex( $hash ), 8, '0', STR_PAD_LEFT );
	}
}
