<?php
/**
 * Uncanny Automator integration
 *
 * @package PressPrimer_Certificate
 * @subpackage Integrations\UncannyAutomator
 * @since 2.2.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Automator integration class
 *
 * @since 2.2.0
 */
class PressPrimer_Certificate_Automator_Integration extends \Uncanny_Automator\Integration {

	/**
	 * The integration's code in Automator, stored in people's recipes
	 *
	 * @since 2.2.0
	 * @var string
	 */
	const CODE = 'PPCERT';

	/**
	 * Name the integration (white-label branding applies)
	 *
	 * @since 2.2.0
	 */
	protected function setup() {
		$branding = PressPrimer_Certificate_Admin::branding();

		$this->set_integration( self::CODE );
		$this->set_name( (string) $branding['name'] );
		$this->set_icon_url( PPCERT_PLUGIN_URL . 'assets/images/certificate-icon.svg' );
	}
}
