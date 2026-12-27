<?php
/**
 * Text and date fixes (Feature 2.2-008: F3, F4, F5, F9, F13)
 *
 * One test or more per finding fails on 2.1.2.
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 2.2.0
 */

use PHPUnit\Framework\TestCase;

/**
 * Text and date test case
 *
 * @since 2.2.0
 */
class Test_Text_And_Dates extends TestCase {

	/**
	 * A site name as WordPress stores it, and as people should see it.
	 */
	const STORED = 'Smith &amp; Sons&#039; &quot;Academy&quot;';
	const SHOWN  = 'Smith & Sons\' "Academy"';

	/**
	 * The fake wpdb for the current test.
	 *
	 * @var PPCert_Fake_WPDB
	 */
	private $wpdb;

	/**
	 * A French site, an administrator whose profile is in English.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		ppcert_tests_reset_hooks();
		ppcert_tests_reset_transients();
		$this->wpdb = ppcert_tests_reset_wpdb();

		$GLOBALS['ppcert_test_options']      = [ 'date_format' => 'j F Y' ];
		$GLOBALS['ppcert_test_mail']         = [];
		$GLOBALS['ppcert_test_current_user'] = 1;
		$GLOBALS['ppcert_test_user_caps']    = true;
		$GLOBALS['ppcert_test_bloginfo']     = [ 'name' => self::STORED ];
		$GLOBALS['ppcert_test_site_locale']  = 'fr_FR';
		$GLOBALS['ppcert_test_user_locale']  = 'en_US';
		$GLOBALS['ppcert_test_locale_stack'] = [];
		$GLOBALS['ppcert_test_months']       = [
			'fr_FR' => [
				'March'  => 'mars',
				'August' => 'août',
			],
		];
		$GLOBALS['ppcert_test_users']        = [
			7 => (object) [
				'ID'           => 7,
				'display_name' => 'Dana O&#039;Neil &amp; Co',
				'first_name'   => '',
				'last_name'    => '',
				'user_email'   => 'dana@example.test',
			],
		];
	}

	/**
	 * Remove the globals only this case uses.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['ppcert_test_site_locale'], $GLOBALS['ppcert_test_user_locale'], $GLOBALS['ppcert_test_locale_stack'], $GLOBALS['ppcert_test_months'], $GLOBALS['ppcert_test_bloginfo'], $GLOBALS['ppcert_test_gmt_offset'] );
		parent::tearDown();
	}

	/**
	 * F9: a certificate's dates are in the site's language, and the
	 * administrator's own language is back afterwards.
	 *
	 * @return void
	 */
	public function test_certificate_dates_use_the_site_language() {
		$values = PressPrimer_Certificate_Merge_Field_Registry::resolve(
			1,
			[ 'certificate.issue_date', 'certificate.expiry_date' ],
			[
				'recipient_id' => 7,
				'issued_at'    => '2026-08-03 12:00:00',
				'expires_at'   => '2027-03-05 12:00:00',
			]
		);

		$this->assertSame( '3 août 2026', $values['certificate.issue_date'] );
		$this->assertSame( '5 mars 2027', $values['certificate.expiry_date'] );
		$this->assertSame( 'en_US', ppcert_tests_locale() );
	}

	/**
	 * F9: the shared helper: site time zone, any format, bad input empty.
	 *
	 * @return void
	 */
	public function test_format_date() {
		$GLOBALS['ppcert_test_user_locale'] = 'fr_FR';
		$GLOBALS['ppcert_test_gmt_offset']  = -5 * 3600;

		$this->assertSame( '2 août 2026', PressPrimer_Certificate_Text::format_date( '2026-08-03 02:00:00' ) );
		$this->assertSame( '2026-08-02 21:00', PressPrimer_Certificate_Text::format_date( '2026-08-03 02:00:00', 'Y-m-d H:i' ) );

		foreach ( [ '', null, 'not a date' ] as $bad ) {
			$this->assertSame( '', PressPrimer_Certificate_Text::format_date( $bad ) );
		}
	}

	/**
	 * F4: names print as people wrote them.
	 *
	 * @return void
	 */
	public function test_names_have_no_html_codes() {
		$values = PressPrimer_Certificate_Merge_Field_Registry::resolve(
			1,
			[ 'site.name', 'certificate.issuer_name', 'recipient.full_name' ],
			[
				'recipient_id'      => 7,
				'template_settings' => [ 'certificate_name' => 'Award from {{site.name}}' ],
			]
		);

		$this->assertSame( self::SHOWN, $values['site.name'] );
		$this->assertSame( self::SHOWN, $values['certificate.issuer_name'] );
		$this->assertSame( 'Dana O\'Neil & Co', $values['recipient.full_name'] );
		$this->assertSame( 'Award from ' . self::SHOWN, $values['certificate.title'] );
	}

	/**
	 * F4: a certificate issued before the fix reads correctly too, and
	 * the sender name saved at activation.
	 *
	 * @return void
	 */
	public function test_stored_codes_are_decoded_on_read() {
		$id = $this->wpdb->seed_row(
			'wp_ppcert_certificates',
			[
				'credential_id'        => 'CERTAAAA0001',
				'template_id'          => 1,
				'recipient_id'         => 7,
				'source_type'          => 'manual',
				'status'               => 'issued',
				'layout_snapshot_json' => '{}',
				'merge_data_json'      => wp_json_encode(
					[
						'certificate.issuer_name' => self::STORED,
						'certificate.title'       => 'Health &amp; Safety',
					]
				),
			]
		);

		$certificate = PressPrimer_Certificate_Certificate::get( $id );
		$this->assertSame( self::SHOWN, $certificate->merge_data['certificate.issuer_name'] );
		$this->assertSame( 'Health & Safety', PressPrimer_Certificate_Certificate::display_title( $certificate ) );
		$this->assertSame( 'Dana O\'Neil & Co', PressPrimer_Certificate_Certificate::recipient_name( $certificate ) );

		$GLOBALS['ppcert_test_options']['ppcert_settings'] = [ 'email_from_name' => self::STORED ];
		$this->assertStringStartsWith( 'From: ' . self::SHOWN . ' <', PressPrimer_Certificate_Email_Service::from_header( 'issued' ) );
	}

	/**
	 * F4: decoded text is still escaped in an email.
	 *
	 * @return void
	 */
	public function test_decoded_names_are_escaped_in_email() {
		$this->assertSame(
			'<p>&lt;b&gt; &amp; co</p>',
			PressPrimer_Certificate_Email_Service::substitute_html( '<p>{site_name}</p>', [ '{site_name}' => PressPrimer_Certificate_Text::decode( '&lt;b&gt; &amp; co' ) ] )
		);
	}

	/**
	 * F3: URL tokens inside a link's address.
	 *
	 * @return void
	 */
	public function test_url_tokens_in_a_link() {
		$tokens = [
			'{verification_url}'   => 'https://example.test/verify/?ppcert_id=A&x=1',
			'{certificate_button}' => 'https://example.test/certificate/A',
			'{recipient_name}'     => 'Dana "D"',
		];
		$render = static function ( $html ) use ( $tokens ) {
			return PressPrimer_Certificate_Email_Service::substitute_html( $html, $tokens, [ 'site.url' => 'https://example.test' ] );
		};
		$verify = esc_url( $tokens['{verification_url}'] );

		$this->assertSame( '<a href="' . $verify . '" target="_blank">Check it</a>', $render( '<a href="{verification_url}" target="_blank">Check it</a>' ) );
		$this->assertSame( '<a href="' . $verify . '">Check it</a>', $render( '<a href="http://{verification_url}">Check it</a>' ), 'The link dialog adds http://' );
		$this->assertSame( "<a href='https://example.test/certificate/A'>Open</a>", $render( "<a href='{certificate_button}'>Open</a>" ) );
		$this->assertSame( '<a href="https://example.test">Site</a>', $render( '<a href="https://{{site.url}}">Site</a>' ) );
		$this->assertSame( '<a href="https://other.test/?n=Dana &quot;D&quot;">x</a>', $render( '<a href="https://other.test/?n={recipient_name}">x</a>' ), 'Other tokens stay escaped' );

		// Outside an address nothing changes.
		$this->assertSame( '<p><a href="' . $verify . '">' . esc_html( $tokens['{verification_url}'] ) . '</a></p>', $render( '<p>{verification_url}</p>' ) );
	}

	/**
	 * F5: long text is cut between characters.
	 *
	 * @return void
	 */
	public function test_long_text_is_cut_between_characters() {
		$text = str_repeat( 'a', 100 ) . str_repeat( '証', 200 );
		$id   = $this->wpdb->seed_row(
			'wp_ppcert_certificates',
			[
				'template_id' => 1,
				'status'      => 'issued',
			]
		);

		$this->assertTrue( PressPrimer_Certificate_Certificate::revoke( $id, $text ) );
		$this->assertSame( mb_substr( $text, 0, 191 ), $this->wpdb->rows( 'wp_ppcert_certificates' )[0]['revoke_reason'] );
		$this->assertSame( [ mb_substr( $text, 0, 191 ) ], PressPrimer_Certificate_Certificate::normalize_refs( $text ) );

		$template = PressPrimer_Certificate_Template::create(
			[
				'title'     => $text,
				'layout'    => json_decode( (string) file_get_contents( __DIR__ . '/fixtures/sample-document.json' ), true ),
				'author_id' => 1,
			]
		);
		$this->assertIsInt( $template );
		$this->assertSame( mb_substr( $text, 0, 200 ), PressPrimer_Certificate_Template::get( $template )->title );
	}

	/**
	 * F5: a bulk job that isn't stored says so and frees the way.
	 *
	 * @return void
	 */
	public function test_unsaved_bulk_job_reports_and_unlocks() {
		$id = $this->wpdb->seed_row(
			'wp_ppcert_certificates',
			[
				'template_id' => 1,
				'status'      => 'issued',
			]
		);

		$GLOBALS['ppcert_test_option_write_fails'] = 'ppcert_bulk_job_';
		$result = PressPrimer_Certificate_Bulk_Action_Service::create( 1, 'revoke', [ $id ] );
		unset( $GLOBALS['ppcert_test_option_write_fails'] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ppcert_bulk_not_saved', $result->get_error_code() );

		$this->assertIsArray( PressPrimer_Certificate_Bulk_Action_Service::create( 1, 'revoke', [ $id ] ), 'The next one starts at once' );
	}

	/**
	 * F13: a supplied ID is shown as typed at every length.
	 *
	 * @return void
	 */
	public function test_supplied_id_is_shown_as_typed() {
		foreach ( [ 'AB12CD34EF56', 'AB-12CD34EF56', 'AB12-CD34-EF56', 'HR2026001' ] as $typed ) {
			$id = PressPrimer_Certificate_Credential_ID_Service::accept_supplied( $typed );
			$this->assertSame( $typed, PressPrimer_Certificate_Credential_ID_Service::format_display( $id['id'], $id['display'] ) );
		}
	}
}
