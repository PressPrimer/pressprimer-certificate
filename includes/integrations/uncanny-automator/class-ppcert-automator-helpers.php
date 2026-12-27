<?php
/**
 * Uncanny Automator helpers
 *
 * The template choices and the certificate details a recipe can use.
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
 * Automator helpers class
 *
 * @since 2.2.0
 */
class PressPrimer_Certificate_Automator_Helpers {

	/**
	 * The choice for "any template"
	 *
	 * @since 2.2.0
	 * @var string
	 */
	const ANY = '-1';

	/**
	 * Template choices for a select field, by title
	 *
	 * @since 2.2.0
	 *
	 * @return array[] Each `text` and `value`.
	 */
	public function get_template_options() {
		$options = [];

		foreach ( PressPrimer_Certificate_Template::get_all() as $template ) {
			$title = PressPrimer_Certificate_Text::decode( $template->title );

			$options[] = [
				'text'  => '' !== trim( $title )
					? $title
					/* translators: %d: template ID. */
					: sprintf( __( 'Template #%d', 'pressprimer-certificate' ), (int) $template->id ),
				'value' => (string) (int) $template->id,
			];
		}

		usort(
			$options,
			static function ( $a, $b ) {
				return strnatcasecmp( $a['text'], $b['text'] );
			}
		);

		return $options;
	}

	/**
	 * The certificate details a recipe can use
	 *
	 * @since 2.2.0
	 *
	 * @return array[]
	 */
	public function get_token_definitions() {
		return [
			[
				'tokenId'   => 'CERTIFICATE_NAME',
				'tokenName' => __( 'Certificate name', 'pressprimer-certificate' ),
				'tokenType' => 'text',
			],
			[
				'tokenId'   => 'CREDENTIAL_ID',
				'tokenName' => __( 'Credential ID', 'pressprimer-certificate' ),
				'tokenType' => 'text',
			],
			[
				'tokenId'   => 'CERTIFICATE_URL',
				'tokenName' => __( 'Certificate page link', 'pressprimer-certificate' ),
				'tokenType' => 'url',
			],
			[
				'tokenId'   => 'VERIFICATION_URL',
				'tokenName' => __( 'Verification link', 'pressprimer-certificate' ),
				'tokenType' => 'url',
			],
			[
				'tokenId'   => 'ISSUE_DATE',
				'tokenName' => __( 'Issue date', 'pressprimer-certificate' ),
				'tokenType' => 'text',
			],
			[
				'tokenId'   => 'EXPIRY_DATE',
				'tokenName' => __( 'Expiry date', 'pressprimer-certificate' ),
				'tokenType' => 'text',
			],
			[
				'tokenId'   => 'TEMPLATE_NAME',
				'tokenName' => __( 'Template name', 'pressprimer-certificate' ),
				'tokenType' => 'text',
			],
			[
				'tokenId'   => 'ORGANIZATION_NAME',
				'tokenName' => __( 'Organization name', 'pressprimer-certificate' ),
				'tokenType' => 'text',
			],
		];
	}

	/**
	 * A certificate's details, by token ID
	 *
	 * @since 2.2.0
	 *
	 * @param int $certificate_id Certificate ID.
	 * @return string[] Every token; all '' when the certificate is gone.
	 */
	public function get_token_values( $certificate_id ) {
		$values      = array_fill_keys( array_column( $this->get_token_definitions(), 'tokenId' ), '' );
		$certificate = PressPrimer_Certificate_Certificate::get( absint( $certificate_id ) );

		if ( ! $certificate ) {
			return $values;
		}

		$template       = PressPrimer_Certificate_Template::get( (int) $certificate->template_id );
		$template_title = $template ? PressPrimer_Certificate_Text::decode( $template->title ) : '';

		return array_merge(
			$values,
			[
				'CERTIFICATE_NAME'  => PressPrimer_Certificate_Certificate::display_title( $certificate, $template_title ),
				'CREDENTIAL_ID'     => PressPrimer_Certificate_Certificate::display_credential_id( $certificate ),
				'CERTIFICATE_URL'   => PressPrimer_Certificate_View_Page::view_url(
					(string) $certificate->credential_id,
					isset( $certificate->credential_display ) ? (string) $certificate->credential_display : ''
				),
				'VERIFICATION_URL'  => ppcert_verification_url( (string) $certificate->credential_id ),
				'ISSUE_DATE'        => ppcert_format_date( $certificate->issued_at ),
				'EXPIRY_DATE'       => ppcert_format_date( $certificate->expires_at ),
				'TEMPLATE_NAME'     => $template_title,
				'ORGANIZATION_NAME' => PressPrimer_Certificate_Merge_Field_Registry::issuer_name(
					[
						'template_id'    => (int) $certificate->template_id,
						'issuer_id'      => ! empty( $certificate->issuer_id ) ? (int) $certificate->issuer_id : 0,
						'certificate_id' => (int) $certificate->id,
					]
				),
			]
		);
	}
}
