<?php
/**
 * Uncanny Automator trigger: a user is awarded a certificate
 *
 * Runs on `ppcert_certificate_issued`, so every award path counts, and an
 * award waiting for approval counts once approved. One-off certificates
 * have no account to run a recipe for. Automator runs recipes at the end
 * of the request, after the certificate is saved; versions that run them
 * at once are inside the issuance service's error boundary, and the late
 * priority lets the add-ons' own work finish first.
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
 * Certificate awarded trigger class
 *
 * @since 2.2.0
 */
class PressPrimer_Certificate_Automator_Certificate_Awarded extends \Uncanny_Automator\Recipe\Trigger {

	/**
	 * Helpers
	 *
	 * @since 2.2.0
	 * @var PressPrimer_Certificate_Automator_Helpers
	 */
	protected $helpers;

	/**
	 * Describe the trigger
	 *
	 * Nobody needs to be logged in: imports, scheduled tasks, and payment
	 * webhooks award certificates too.
	 *
	 * @since 2.2.0
	 */
	protected function setup_trigger() {
		$this->helpers = array_shift( $this->dependencies );

		$this->set_integration( PressPrimer_Certificate_Automator_Integration::CODE );
		$this->set_trigger_code( 'PPCERT_CERTIFICATE_AWARDED' );
		$this->set_trigger_meta( 'PPCERT_TEMPLATE' );
		$this->set_is_login_required( false );

		$this->set_sentence(
			sprintf(
				/* translators: %1$s: Automator field code. Keep the braces and the colon. */
				esc_attr__( 'A user is awarded {{a certificate:%1$s}}', 'pressprimer-certificate' ),
				$this->get_trigger_meta()
			)
		);
		$this->set_readable_sentence( esc_attr__( 'A user is awarded {{a certificate}}', 'pressprimer-certificate' ) );

		$this->add_action( 'ppcert_certificate_issued', 100, 2 );
	}

	/**
	 * The template field
	 *
	 * @since 2.2.0
	 *
	 * @return array[]
	 */
	public function options() {
		return [
			[
				'input_type'  => 'select',
				'option_code' => $this->get_trigger_meta(),
				'label'       => esc_attr__( 'Certificate template', 'pressprimer-certificate' ),
				'required'    => true,
				'options'     => array_merge(
					[
						[
							'text'  => esc_attr__( 'Any template', 'pressprimer-certificate' ),
							'value' => PressPrimer_Certificate_Automator_Helpers::ANY,
						],
					],
					$this->helpers->get_template_options()
				),
			],
		];
	}

	/**
	 * Whether an award starts the recipe, and for whom
	 *
	 * @since 2.2.0
	 *
	 * @param array $trigger   Trigger data.
	 * @param array $hook_args Certificate ID and issuance context.
	 * @return bool
	 */
	public function validate( $trigger, $hook_args ) {
		$selected = isset( $trigger['meta'][ $this->get_trigger_meta() ] ) ? (string) $trigger['meta'][ $this->get_trigger_meta() ] : '';

		if ( '' === $selected || empty( $hook_args[0] ) ) {
			return false;
		}

		$certificate = PressPrimer_Certificate_Certificate::get( absint( $hook_args[0] ) );

		if ( ! $certificate || (int) $certificate->recipient_id <= 0 ) {
			return false;
		}

		// The recipe runs for the recipient, not the person awarding.
		$this->set_user_id( (int) $certificate->recipient_id );

		return PressPrimer_Certificate_Automator_Helpers::ANY === $selected
			|| (int) $selected === (int) $certificate->template_id;
	}

	/**
	 * The details offered to the recipe's actions
	 *
	 * @since 2.2.0
	 *
	 * @param array $trigger Trigger data.
	 * @param array $tokens  Existing tokens.
	 * @return array
	 */
	public function define_tokens( $trigger, $tokens ) {
		return array_merge( (array) $tokens, $this->helpers->get_token_definitions() );
	}

	/**
	 * Their values for one award
	 *
	 * @since 2.2.0
	 *
	 * @param array $trigger   Trigger data.
	 * @param array $hook_args Certificate ID and issuance context.
	 * @return string[]
	 */
	public function hydrate_tokens( $trigger, $hook_args ) {
		return $this->helpers->get_token_values( isset( $hook_args[0] ) ? $hook_args[0] : 0 );
	}
}
