<?php
/**
 * My Certificates list tests
 *
 * The front-end [ppcert_my_certificates] shortcode: login gating,
 * empty state, row fields (title, status pill, earned, expiry,
 * verify/view/download links), the revoked download suppression, and
 * escaping.
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 1.0.0
 */

use PHPUnit\Framework\TestCase;

/**
 * My Certificates test case
 *
 * @since 1.0.0
 */
class Test_My_Certificates extends TestCase {

	/**
	 * The fake wpdb for the current test.
	 *
	 * @var PPCert_Fake_WPDB
	 */
	private $wpdb;

	/**
	 * Reset state; user 7 is logged in; seed a template.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		ppcert_tests_reset_hooks();
		$this->wpdb = ppcert_tests_reset_wpdb();

		$GLOBALS['ppcert_test_options']      = [];
		$GLOBALS['ppcert_test_current_user'] = 7;

		$this->wpdb->seed_row(
			'wp_ppcert_templates',
			[
				'uuid'       => 'tpl-wallet',
				'title'      => 'Advanced Botany <b>Certification</b>',
				'status'     => 'published',
				'deleted_at' => null,
			]
		);
	}

	/**
	 * Seed a certificate for user 7.
	 *
	 * @param array $overrides Column overrides.
	 * @return int Row id.
	 */
	private function seed_certificate( array $overrides = [] ) {
		static $seq = 0;
		$seq++;

		return $this->wpdb->seed_row(
			'wp_ppcert_certificates',
			array_merge(
				[
					'uuid'                 => 'cert-wallet-' . $seq,
					'credential_id'        => 'WALT' . str_pad( (string) $seq, 8, '0', STR_PAD_LEFT ),
					'template_id'          => 1,
					'recipient_id'         => 7,
					'source_type'          => 'manual',
					'status'               => 'issued',
					'layout_snapshot_json' => '{"layout_schema_version":1,"elements":[]}',
					'merge_data_json'      => '{}',
					'issued_at'            => '2026-07-01 12:00:00',
					'expires_at'           => null,
				],
				$overrides
			)
		);
	}

	/**
	 * Logged-out visitors get the login prompt; no data leaks.
	 *
	 * @return void
	 */
	public function test_logged_out_prompt() {
		$this->seed_certificate();
		$GLOBALS['ppcert_test_current_user'] = 0;

		$html = PressPrimer_Certificate_My_Certificates::render_shortcode();

		$this->assertStringContainsString( 'ppcert-my-certificates__login', $html );
		$this->assertStringNotContainsString( 'WALT', $html );
	}

	/**
	 * A recipient with no certificates gets the empty state.
	 *
	 * @return void
	 */
	public function test_empty_state() {
		$html = PressPrimer_Certificate_My_Certificates::render_shortcode();

		$this->assertStringContainsString( 'ppcert-my-certificates__empty', $html );
	}

	/**
	 * Rows carry the five promised fields, escape titles, and suppress
	 * downloads for revoked certificates.
	 *
	 * @return void
	 */
	public function test_rows_fields_and_revoked_download_suppression() {
		// Explicit credentials from the Crockford alphabet (no I/L/O/U -
		// normalize() rewrites confusables, which is not under test here).
		$valid_id = $this->seed_certificate(
			[
				'credential_id' => 'CERTAAAA0001',
				'expires_at'    => '2097-07-01 12:00:00',
			]
		);
		$this->seed_certificate(
			[
				'credential_id' => 'CERTAAAA0002',
				'status'        => 'revoked',
			]
		);

		$html = PressPrimer_Certificate_My_Certificates::render_shortcode();

		// Title escaped (attacker-influenced surface).
		$this->assertStringContainsString( 'Advanced Botany &lt;b&gt;Certification&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( '<b>Certification</b>', $html );

		// Status pills for both rows.
		$this->assertStringContainsString( 'ppcert-pill--valid', $html );
		$this->assertStringContainsString( 'ppcert-pill--revoked', $html );

		// Earned + expiry dates render.
		$this->assertStringContainsString( 'Earned', $html );
		$this->assertStringContainsString( 'Expires', $html );

		// Verify links for both; view-page link on the title.
		$this->assertStringContainsString( 'ppcert_id=CERTAAAA0001', $html );
		$this->assertStringContainsString( 'ppcert_id=CERTAAAA0002', $html );
		$this->assertStringContainsString( '/certificate/CERT-AAAA-0001/', $html );

		// Download only for the non-revoked certificate.
		$this->assertStringContainsString( 'certificates/CERTAAAA0001/pdf', $html );
		$this->assertStringNotContainsString( 'certificates/CERTAAAA0002/pdf', $html );

		// Verify opens in a new tab, announced to screen readers.
		$this->assertStringContainsString( 'target="_blank" rel="noopener"', $html );
		$this->assertStringContainsString( '(opens in a new tab)', $html );

		$this->assertNotEmpty( $valid_id );
	}

	/**
	 * Name sort orders alphabetically by certificate name with
	 * deleted-template rows last.
	 *
	 * @return void
	 */
	public function test_name_sort() {
		$this->wpdb->seed_row(
			'wp_ppcert_templates',
			[
				'uuid'       => 'tpl-wallet-2',
				'title'      => 'Zebra Handling Basics',
				'status'     => 'published',
				'deleted_at' => null,
			]
		);

		$this->seed_certificate( [ 'credential_id' => 'NAMEAAAA0001' ] ); // Advanced Botany (template 1).
		$this->seed_certificate(
			[
				'credential_id' => 'NAMEAAAA0002',
				'template_id'   => 2,
			]
		); // Zebra Handling.
		$this->seed_certificate(
			[
				'credential_id' => 'NAMEAAAA0003',
				'template_id'   => 999,
			]
		); // Deleted template.

		$_GET['ppcert_sort'] = 'name';
		$html                = PressPrimer_Certificate_My_Certificates::render_shortcode();
		unset( $_GET['ppcert_sort'] );

		$pos_botany  = strpos( $html, 'NAME-AAAA-0001' );
		$pos_zebra   = strpos( $html, 'NAME-AAAA-0002' );
		$pos_deleted = strpos( $html, 'NAME-AAAA-0003' );

		$this->assertNotFalse( $pos_botany );
		$this->assertLessThan( $pos_zebra, $pos_botany, 'Alphabetical: Advanced Botany before Zebra' );
		$this->assertLessThan( $pos_deleted, $pos_zebra, 'Deleted-template rows last' );
	}

	/**
	 * Name sort follows the name each row shows: certificates from one
	 * template with their own names (a shared template named after the
	 * course) sort by those names, mixed with rows that show the
	 * template title.
	 *
	 * @return void
	 */
	public function test_name_sort_uses_the_certificates_own_name() {
		foreach ( [ 'Drawing 101', 'Zoology', '', 'Algebra' ] as $i => $name ) {
			$this->seed_certificate(
				[
					'credential_id'   => 'OWNAAAAA000' . ( $i + 1 ),
					'title'           => '' === $name ? null : $name,
					'merge_data_json' => '' === $name ? '{}' : wp_json_encode( [ 'certificate.title' => $name ] ),
				]
			);
		}

		$_GET['ppcert_sort'] = 'name';
		$html                = PressPrimer_Certificate_My_Certificates::render_shortcode();
		unset( $_GET['ppcert_sort'] );

		preg_match_all( '#<h3 class="ppcert-my-certificates__title">(?:<a [^>]*>)?([^<]+)#', $html, $names );

		$this->assertSame(
			[ 'Advanced Botany &lt;b&gt;Certification&lt;/b&gt;', 'Algebra', 'Drawing 101', 'Zoology' ],
			array_map( 'trim', $names[1] )
		);
	}

	/**
	 * Eleven certificates paginate at ten per page.
	 *
	 * @return void
	 */
	public function test_pagination_appears_past_ten() {
		for ( $i = 0; $i < 11; $i++ ) {
			$this->seed_certificate();
		}

		$html = PressPrimer_Certificate_My_Certificates::render_shortcode();

		$this->assertStringContainsString( 'ppcert-my-certificates__pagination', $html );
		$this->assertSame( 10, substr_count( $html, 'ppcert-my-certificates__item' ) );
	}

	/**
	 * The control row renders with the active chips marked, and the
	 * status filter narrows the list.
	 *
	 * @return void
	 */
	public function test_controls_and_status_filter() {
		$this->seed_certificate( [ 'credential_id' => 'CTRAAAAA0001' ] );
		$this->seed_certificate(
			[
				'credential_id' => 'CTRAAAAA0002',
				'expires_at'    => '2020-01-01 00:00:00',
			]
		);

		// Default view: controls present, All + Newest active, both rows.
		$html = PressPrimer_Certificate_My_Certificates::render_shortcode();
		$this->assertStringContainsString( 'ppcert-my-certificates__controls', $html );
		$this->assertStringContainsString( 'aria-current="true"', $html );
		$this->assertSame( 2, substr_count( $html, 'ppcert-my-certificates__item' ) );

		// Expired filter: only the expired certificate remains, and its
		// past date labels as "Expired" rather than "Expires".
		$_GET['ppcert_status'] = 'expired';
		$html                  = PressPrimer_Certificate_My_Certificates::render_shortcode();
		$this->assertSame( 1, substr_count( $html, 'ppcert-my-certificates__item' ) );
		$this->assertStringContainsString( 'CTRA-AAAA-0002', $html );
		$this->assertStringNotContainsString( 'CTRA-AAAA-0001', $html );
		$this->assertStringContainsString( 'ppcert-pill--expired', $html );
		$this->assertStringContainsString( 'Expired <strong>', $html );
		$this->assertStringNotContainsString( 'Expires <strong>', $html );

		// Valid filter: only the unexpired one.
		$_GET['ppcert_status'] = 'valid';
		$html                  = PressPrimer_Certificate_My_Certificates::render_shortcode();
		$this->assertSame( 1, substr_count( $html, 'ppcert-my-certificates__item' ) );
		$this->assertStringContainsString( 'CTRA-AAAA-0001', $html );

		// Unknown value falls back to All.
		$_GET['ppcert_status'] = 'bogus';
		$html                  = PressPrimer_Certificate_My_Certificates::render_shortcode();
		$this->assertSame( 2, substr_count( $html, 'ppcert-my-certificates__item' ) );

		unset( $_GET['ppcert_status'] );
	}

	/**
	 * Expiring sort puts the soonest expiry first and never-expiring
	 * certificates last; a filtered-empty view keeps the controls.
	 *
	 * @return void
	 */
	public function test_expiring_sort_and_filtered_empty() {
		$this->seed_certificate( [ 'credential_id' => 'SRTAAAAA0001' ] );
		$this->seed_certificate(
			[
				'credential_id' => 'SRTAAAAA0002',
				'expires_at'    => '2098-01-01 00:00:00',
			]
		);
		$this->seed_certificate(
			[
				'credential_id' => 'SRTAAAAA0003',
				'expires_at'    => '2097-01-01 00:00:00',
			]
		);

		$_GET['ppcert_sort'] = 'expiring';
		$html                = PressPrimer_Certificate_My_Certificates::render_shortcode();

		$pos_soonest = strpos( $html, 'SRTA-AAAA-0003' );
		$pos_later   = strpos( $html, 'SRTA-AAAA-0002' );
		$pos_never   = strpos( $html, 'SRTA-AAAA-0001' );

		$this->assertNotFalse( $pos_soonest );
		$this->assertLessThan( $pos_later, $pos_soonest, 'Soonest expiry first' );
		$this->assertLessThan( $pos_never, $pos_later, 'Never-expiring certificates last' );

		// A filter with no matches keeps the controls so the visitor
		// can switch back.
		$_GET['ppcert_status'] = 'expired';
		$html                  = PressPrimer_Certificate_My_Certificates::render_shortcode();
		$this->assertStringContainsString( 'ppcert-my-certificates__controls', $html );
		$this->assertStringContainsString( 'No certificates match this view.', $html );
		$this->assertSame( 0, substr_count( $html, 'ppcert-my-certificates__item' ) );

		unset( $_GET['ppcert_sort'], $_GET['ppcert_status'] );
	}

	/**
	 * A stored certificate name (Feature 1.1-006) leads the row; rows
	 * without one keep showing the template title.
	 *
	 * @return void
	 */
	public function test_rows_show_stored_certificate_name() {
		$this->seed_certificate(
			[
				'credential_id'   => 'CERTAAAA0003',
				'merge_data_json' => '{"certificate.title":"Botany 101 Certificate"}',
			]
		);

		$html = PressPrimer_Certificate_My_Certificates::render_shortcode();

		$this->assertStringContainsString( 'Botany 101 Certificate', $html );
	}

	/**
	 * The row action links filter (2.0, Feature 2.0-006): added entries
	 * render per row with escaping; defaults survive.
	 *
	 * @return void
	 */
	public function test_row_actions_filter() {
		$this->seed_certificate();

		add_filter(
			'ppcert_my_certificates_row_actions',
			static function ( $actions, $certificate, $status ) {
				$actions['share'] = [
					'label' => 'Share',
					'url'   => 'https://example.test/share?c=' . $certificate->credential_id . '&s=' . $status,
					'class' => 'ppcert-educator-share',
				];

				return $actions;
			},
			10,
			3
		);

		$html = PressPrimer_Certificate_My_Certificates::render_shortcode();

		$this->assertStringContainsString( 'ppcert-educator-share', $html );
		$this->assertStringContainsString( 'Share', $html );
		$this->assertStringContainsString( 'Download PDF', $html );
		$this->assertStringContainsString( 'Verify', $html );
	}

	/**
	 * A secondary entry (2.1) renders under the row's dates (after the
	 * dates paragraph, so the left column keeps its width), and the
	 * row's buttons stay the same as every other row's.
	 *
	 * @return void
	 */
	public function test_secondary_row_actions_render_under_the_dates() {
		$this->seed_certificate();

		add_filter(
			'ppcert_my_certificates_row_actions',
			static function ( $actions ) {
				$actions['card'] = [
					'label'     => 'Download wallet card',
					'url'       => 'https://example.test/card.pdf',
					'secondary' => true,
				];

				return $actions;
			}
		);

		$html  = PressPrimer_Certificate_My_Certificates::render_shortcode();
		$meta  = substr( $html, strpos( $html, '<p class="ppcert-my-certificates__meta">' ) );
		$links = substr( $html, strpos( $html, '<span class="ppcert-my-certificates__links">' ) );

		// Right after the dates paragraph, inside the left column.
		$this->assertStringContainsString( '</p><span class="ppcert-more-links"><a class="ppcert-secondary-link" href="https://example.test/card.pdf">', $meta );
		$this->assertLessThan( strpos( $meta, '<span class="ppcert-my-certificates__links">' ), strpos( $meta, 'ppcert-more-links' ) );
		$this->assertStringNotContainsString( 'wallet card', $links, 'Never among the buttons' );
		$this->assertStringContainsString( 'Download PDF', $links );
	}

	/**
	 * Addon sections sit before and after the list, also for someone with
	 * no certificates, and with their forms intact (2.2).
	 *
	 * @return void
	 */
	public function test_addon_sections() {
		$plain = PressPrimer_Certificate_My_Certificates::render_shortcode();
		$calls = [];

		add_filter(
			'ppcert_my_certificates_sections',
			static function ( $sections, $user_id, $atts ) use ( &$calls ) {
				$calls[]    = [ $user_id, $atts ];
				$sections[] = [
					'id'   => 'outside',
					'html' => '<form method="post"><input type="file" name="ppcert_file"></form>',
				];
				$sections[] = [
					'id'       => 'print<address>',
					'position' => 'before',
					'html'     => '<p>Address</p>',
				];
				$sections[] = [ 'html' => 'no id' ];
				$sections[] = [
					'id'   => 'blank',
					'html' => ' ',
				];
				$sections[] = 'junk';
				return $sections;
			},
			10,
			3
		);

		$before = '<div class="ppcert-my-certificates__section ppcert-my-certificates__section--before" data-ppcert-section="printaddress"><p>Address</p></div>';
		$after  = '<div class="ppcert-my-certificates__section ppcert-my-certificates__section--after" data-ppcert-section="outside"><form method="post"><input type="file" name="ppcert_file"></form></div>';
		$open   = '<div class="ppcert-my-certificates">';
		$inner  = substr( $plain, strlen( $open ), -6 );

		$this->assertSame( $open . $before . $inner . $after . '</div>', PressPrimer_Certificate_My_Certificates::render_shortcode( '' ) );

		$this->seed_certificate();
		$html = PressPrimer_Certificate_My_Certificates::render_shortcode( [ 'outside' => 'no' ] );

		$this->assertStringContainsString( $before . '<div class="ppcert-my-certificates__controls">', $html );
		$this->assertStringEndsWith( $after . '</div>', $html );
		$this->assertSame( [ [ 7, [] ], [ 7, [ 'outside' => 'no' ] ] ], $calls );

		// Logged out: sections are never asked for.
		$GLOBALS['ppcert_test_current_user'] = 0;
		$this->assertStringNotContainsString( '__section', PressPrimer_Certificate_My_Certificates::render_shortcode() );
		$this->assertCount( 2, $calls );
	}

	/**
	 * show_status="no" hides the status control and the expiry sort, and
	 * old links can't reach a filtered view (2.2, Feature 2.2-002).
	 *
	 * @return void
	 */
	public function test_show_status_option() {
		$this->seed_certificate( [ 'credential_id' => 'CTRAAAAA0001' ] );
		$this->seed_certificate(
			[
				'credential_id' => 'CTRAAAAA0002',
				'issued_at'     => '2019-01-01 00:00:00',
				'expires_at'    => '2020-01-01 00:00:00',
			]
		);

		$render  = static function ( $atts ) {
			return PressPrimer_Certificate_My_Certificates::render_shortcode( $atts );
		};
		$default = $render( '' );

		$this->assertStringContainsString( 'ppcert_status=expired', $default );
		$this->assertStringContainsString( 'ppcert_sort=expiring', $default );

		foreach ( [ 'yes', 'YES', 'true', '1', '', 'off', 'bogus' ] as $on ) {
			$this->assertSame( $default, $render( [ 'show_status' => $on ] ), $on );
		}

		$hidden = $render( [ 'show_status' => 'no' ] );

		foreach ( [ 'No', ' false ', '0' ] as $off ) {
			$this->assertSame( $hidden, $render( [ 'show_status' => $off ] ), $off );
		}

		$this->assertStringNotContainsString( 'ppcert_status', $hidden );
		$this->assertStringNotContainsString( 'ppcert_sort=expiring', $hidden );
		$this->assertStringContainsString( 'ppcert_sort=name', $hidden );
		$this->assertSame( 1, substr_count( $hidden, 'ppcert-my-certificates__control-group' ) );
		$this->assertSame( 2, substr_count( $hidden, 'ppcert-my-certificates__item' ) );
		$this->assertStringContainsString( 'ppcert-pill--expired', $hidden );

		$_GET['ppcert_status'] = 'expired';
		$_GET['ppcert_sort']   = 'expiring';
		$this->assertSame( $hidden, $render( [ 'show_status' => 'no' ] ) );
		$this->assertNotSame( $default, $render( '' ) );

		$_GET['ppcert_sort'] = 'name';
		$this->assertMatchesRegularExpression( '/is-active" aria-current="true"[^>]*>Name</', $render( [ 'show_status' => 'no' ] ) );
		unset( $_GET['ppcert_status'], $_GET['ppcert_sort'] );

		// The block's setting does the same.
		$blocks = ( new ReflectionClass( 'PressPrimer_Certificate_Blocks' ) )->newInstanceWithoutConstructor();
		$this->assertStringContainsString( $hidden, $blocks->render_my_certificates_block( [ 'showStatus' => false ] ) );
		$this->assertStringContainsString( $default, $blocks->render_my_certificates_block( [ 'showStatus' => true ] ) );
		$this->assertStringContainsString( $default, $blocks->render_my_certificates_block() );
	}

	/**
	 * Block settings reach sections in the shortcode's form (2.2).
	 *
	 * @return void
	 */
	public function test_block_settings_reach_sections() {
		$seen = null;

		add_filter(
			'ppcert_my_certificates_sections',
			static function ( $sections, $user_id, $atts ) use ( &$seen ) {
				$seen = $atts;
				return 'broken answer';
			},
			10,
			3
		);

		$blocks = ( new ReflectionClass( 'PressPrimer_Certificate_Blocks' ) )->newInstanceWithoutConstructor();
		$html   = $blocks->render_my_certificates_block(
			[
				'outside'    => false,
				'other'      => true,
				'showStatus' => true,
				'align'      => 'wide',
				'style'      => [ 'nested' => 1 ],
			]
		);

		$this->assertSame(
			[
				'outside'     => 'no',
				'other'       => 'yes',
				'show_status' => 'yes',
				'align'       => 'wide',
			],
			$seen
		);
		$this->assertStringContainsString( 'ppcert-my-certificates__empty', $html );
	}
}
