<?php
/**
 * Links to help articles
 *
 * The one list of Knowledge Base articles the plugin links to. Every link
 * is empty under white-label branding: a site that hides the PressPrimer
 * name must not send people to pressprimer.com. Links only; nothing is
 * requested from that site.
 *
 * @package PressPrimer_Certificate
 * @subpackage Services
 * @since 2.2.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Help links class
 *
 * @since 2.2.0
 */
class PressPrimer_Certificate_Help {

	/**
	 * Support forum on WordPress.org
	 *
	 * @since 2.2.0
	 * @var string
	 */
	const FORUM_URL = 'https://wordpress.org/support/plugin/pressprimer-certificate/';

	/**
	 * Articles: key => path below the Knowledge Base address
	 *
	 * @since 2.2.0
	 * @var array<string, string>
	 */
	const ARTICLES = [
		'home'            => '',
		'triggers'        => 'certificate-basics/awarding-certificates-automatically/',
		'merge-fields'    => 'certificate-basics/merge-fields/',
		'verification'    => 'certificate-basics/credential-ids-and-verification/',
		'emails'          => 'certificate-basics/email-notifications-certificate/',
		'issuing'         => 'certificate-basics/issuing-certificates-manually/',
		'blocks'          => 'certificate-basics/shortcodes-and-blocks-certificate/',
		'getting-started' => 'certificate-getting-started/creating-your-first-certificate/',
	];

	/**
	 * Hook the links on the Plugins screen
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'plugin_row_meta', [ __CLASS__, 'plugin_row_meta' ], 10, 2 );
	}

	/**
	 * An article's address
	 *
	 * @since 2.2.0
	 *
	 * @param string $key Article key.
	 * @return string Address, or '' under white-label and for unknown keys.
	 */
	public static function url( $key ) {
		if ( ! isset( self::ARTICLES[ $key ] ) || PressPrimer_Certificate_Admin::is_white_labeled() ) {
			return '';
		}

		return PressPrimer_Certificate_Upgrade_Page::KB_URL . self::ARTICLES[ $key ];
	}

	/**
	 * Every article's address, for boot data
	 *
	 * @since 2.2.0
	 *
	 * @return array<string, string> Key => address; empty under white-label.
	 */
	public static function links() {
		$links = [];

		foreach ( array_keys( self::ARTICLES ) as $key ) {
			$links[ $key ] = self::url( $key );
		}

		return array_filter( $links );
	}

	/**
	 * Add the support forum and Knowledge Base to the plugin's row on
	 * the Plugins screen, as Quiz does
	 *
	 * @since 2.2.0
	 *
	 * @param array  $links       The row's links.
	 * @param string $plugin_file Plugin path relative to the plugins folder.
	 * @return array
	 */
	public static function plugin_row_meta( $links, $plugin_file ) {
		$home = self::url( 'home' );

		if ( PPCERT_PLUGIN_BASENAME !== $plugin_file || '' === $home ) {
			return $links;
		}

		$links   = (array) $links;
		$links[] = '<a href="' . esc_url( self::FORUM_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Support forum', 'pressprimer-certificate' ) . '</a>';
		$links[] = '<a href="' . esc_url( $home ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Knowledge base', 'pressprimer-certificate' ) . '</a>';

		return $links;
	}
}
