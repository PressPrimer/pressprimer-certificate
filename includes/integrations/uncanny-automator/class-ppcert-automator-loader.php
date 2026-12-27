<?php
/**
 * Uncanny Automator loader
 *
 * Adds PressPrimer Certificate to Uncanny Automator (Feature 2.2-009).
 * The plugin loads this only when Automator is active. The integration
 * code is `PPCERT`; add-ons register their own triggers and actions under
 * the same code on `automator_add_integration`, after priority 10.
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
 * Automator loader class
 *
 * @since 2.2.0
 */
class PressPrimer_Certificate_Automator_Loader {

	/**
	 * Hook into Automator
	 *
	 * @since 2.2.0
	 */
	public function init() {
		add_action( 'automator_add_integration', [ $this, 'add_integration' ] );
	}

	/**
	 * Register the integration and its trigger
	 *
	 * @since 2.2.0
	 */
	public function add_integration() {
		new PressPrimer_Certificate_Automator_Integration();
		new PressPrimer_Certificate_Automator_Certificate_Awarded( new PressPrimer_Certificate_Automator_Helpers() );
	}
}
