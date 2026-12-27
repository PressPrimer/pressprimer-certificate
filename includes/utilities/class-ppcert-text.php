<?php
/**
 * Text helper
 *
 * Dates and stored names, prepared for display the same way everywhere.
 *
 * @package PressPrimer_Certificate
 * @subpackage Utilities
 * @since 2.2.0
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Text helper class
 *
 * Addons use ppcert_format_date() and ppcert_decode_text().
 *
 * @since 2.2.0
 */
class PressPrimer_Certificate_Text {

	/**
	 * A UTC datetime in the site's time zone, with translated month and
	 * day names
	 *
	 * @since 2.2.0
	 *
	 * @param string|null $utc    MySQL UTC datetime (Y-m-d H:i:s).
	 * @param string      $format Date format. Default: the site's.
	 * @return string '' for an empty or unreadable date.
	 */
	public static function format_date( $utc, $format = '' ) {
		$utc       = trim( (string) $utc );
		$timestamp = '' === $utc ? false : strtotime( $utc . ' UTC' );

		if ( false === $timestamp ) {
			return '';
		}

		return (string) wp_date( '' !== (string) $format ? (string) $format : (string) get_option( 'date_format' ), $timestamp );
	}

	/**
	 * Stored text with its HTML codes turned back into characters
	 *
	 * WordPress stores site names, people's names, and some titles with
	 * `&` as `&amp;` and quotes as codes. The result is plain text: escape
	 * it where it is printed.
	 *
	 * @since 2.2.0
	 *
	 * @param mixed $text Stored text.
	 * @return string
	 */
	public static function decode( $text ) {
		$text = is_scalar( $text ) ? (string) $text : '';

		return false === strpos( $text, '&' ) ? $text : wp_specialchars_decode( $text, ENT_QUOTES );
	}

	/**
	 * The site's name as plain text
	 *
	 * @since 2.2.0
	 *
	 * @return string
	 */
	public static function site_name() {
		return self::decode( get_bloginfo( 'name' ) );
	}

	/**
	 * A certificate's stored merge values as plain text
	 *
	 * Certificates issued before 2.2 hold HTML codes in some values.
	 *
	 * @since 2.2.0
	 *
	 * @param array $values Merge values.
	 * @return array
	 */
	public static function decode_values( array $values ) {
		foreach ( $values as $key => $value ) {
			if ( is_string( $value ) ) {
				$values[ $key ] = self::decode( $value );
			}
		}

		return $values;
	}
}
