<?php
/**
 * Uncanny Automator tests (2.2, Feature 2.2-009)
 *
 * Nothing loads without Automator; with it, one award starts the recipe
 * once, for the recipient, for any or the chosen template; suppressed
 * duplicates and one-off certificates start none; and a broken recipe
 * leaves the award in place.
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 2.2.0
 */

use PHPUnit\Framework\TestCase;

/**
 * Automator test case
 *
 * @since 2.2.0
 */
class Test_Automator extends TestCase {

	/**
	 * Two published templates.
	 *
	 * @var int[]
	 */
	private $templates = [];

	/**
	 * Seed two templates and two recipients.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		ppcert_tests_reset_hooks();
		$wpdb = ppcert_tests_reset_wpdb();

		$GLOBALS['ppcert_test_user_caps']    = true;
		$GLOBALS['ppcert_test_current_user'] = 1;
		$GLOBALS['ppcert_test_mail']         = [];
		$GLOBALS['ppcert_test_options']      = [ 'date_format' => 'Y-m-d' ];
		$GLOBALS['ppcert_test_user_meta']    = [];
		$GLOBALS['ppcert_test_bloginfo']     = [ 'name' => 'Sunrise &amp; Co' ];
		$GLOBALS['ppcert_test_users']        = [];

		foreach ( [ 7, 8 ] as $id ) {
			$GLOBALS['ppcert_test_users'][ $id ] = (object) [
				'display_name' => 'Person ' . $id,
				'first_name'   => 'Person',
				'last_name'    => (string) $id,
				'user_email'   => 'person' . $id . '@example.test',
			];
		}

		$layout = wp_json_encode(
			[
				'layout_schema_version' => 1,
				'page'                  => [
					'size'        => 'a4',
					'orientation' => 'landscape',
					'width'       => 842,
					'height'      => 595,
				],
				'background'            => [
					'color'         => '#ffffff',
					'attachment_id' => 0,
				],
				'elements'              => [],
			]
		);

		$this->templates = [];

		foreach ( [ 'Safety &amp; Health', 'First Aid' ] as $title ) {
			$this->templates[] = $wpdb->seed_row(
				PressPrimer_Certificate_Template::table(),
				[
					'uuid'                  => 'tpl-' . md5( $title ),
					'title'                 => $title,
					'status'                => 'published',
					'author_id'             => 1,
					'page_size'             => 'a4',
					'orientation'           => 'landscape',
					'layout_schema_version' => 1,
					'layout_json'           => $layout,
					'deleted_at'            => null,
				]
			);
		}

		PressPrimer_Certificate_Admin::branding( true );
	}

	/**
	 * Restore the branding cache.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		ppcert_tests_reset_hooks();
		PressPrimer_Certificate_Admin::branding( true );
		parent::tearDown();
	}

	/**
	 * Load the stand-ins and register the integration.
	 *
	 * @param array $recipe The recipe's chosen field values.
	 * @return PressPrimer_Certificate_Automator_Certificate_Awarded
	 */
	private function trigger( array $recipe = [ 'PPCERT_TEMPLATE' => '-1' ] ) {
		require_once __DIR__ . '/doubles/automator-stand-ins.php';

		\Uncanny_Automator\Integration::$registered     = [];
		\Uncanny_Automator\Recipe\Trigger::$instances = [];

		( new PressPrimer_Certificate_Automator_Loader() )->init();
		do_action( 'automator_add_integration' );

		$this->assertCount( 1, \Uncanny_Automator\Recipe\Trigger::$instances );

		$trigger         = \Uncanny_Automator\Recipe\Trigger::$instances[0];
		$trigger->recipe = $recipe;

		return $trigger;
	}

	/**
	 * Award one certificate.
	 *
	 * @param array $args Overrides.
	 * @return int|WP_Error
	 */
	private function award( array $args = [] ) {
		return ppcert_issue_certificate(
			array_merge(
				[
					'template_id'  => $this->templates[0],
					'recipient_id' => 7,
					'source_type'  => 'manual',
				],
				$args
			)
		);
	}

	/**
	 * Without Automator, the plugin loads none of the integration.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_nothing_loads_without_automator() {
		$init = new ReflectionMethod( PressPrimer_Certificate_Plugin::class, 'init_integrations' );
		$init->setAccessible( true );
		$init->invoke( ( new ReflectionClass( PressPrimer_Certificate_Plugin::class ) )->newInstanceWithoutConstructor() );

		$loaded = array_filter(
			get_included_files(),
			static function ( $file ) {
				return false !== strpos( $file, 'uncanny-automator' );
			}
		);
		$this->assertSame( [], array_values( $loaded ) );
		$this->assertArrayNotHasKey( 'automator_add_integration', $GLOBALS['ppcert_test_hooks'] );

		require_once __DIR__ . '/doubles/automator-stand-ins.php';
		$init->invoke( ( new ReflectionClass( PressPrimer_Certificate_Plugin::class ) )->newInstanceWithoutConstructor() );
		$this->assertArrayHasKey( 'automator_add_integration', $GLOBALS['ppcert_test_hooks'], 'Loads once Automator is active' );
	}

	/**
	 * One integration entry, the sentence, and the template choices.
	 *
	 * @return void
	 */
	public function test_registration() {
		$trigger = $this->trigger();

		$this->assertSame( [ 'PPCERT' ], array_column( \Uncanny_Automator\Integration::$registered, 'code' ) );
		$this->assertSame( 'PressPrimer Certificate', \Uncanny_Automator\Integration::$registered[0]['name'] );
		$this->assertSame( [ 'ppcert_certificate_issued', 100, 2 ], $trigger->set['hook'] );
		$this->assertSame( 'A user is awarded {{a certificate:PPCERT_TEMPLATE}}', $trigger->set['sentence'] );
		$this->assertFalse( $trigger->set['is_login_required'] );

		$options = $trigger->options();
		$this->assertSame(
			[
				'-1'                          => 'Any template',
				(string) $this->templates[1] => 'First Aid',
				(string) $this->templates[0] => 'Safety & Health',
			],
			array_column( $options[0]['options'], 'text', 'value' )
		);

		$ids = array_column( $trigger->define_tokens( [], [] ), 'tokenId' );
		$this->assertCount( 8, array_unique( $ids ) );
	}

	/**
	 * One award runs the recipe once, for the recipient, with every
	 * detail; a suppressed duplicate runs none.
	 *
	 * @return void
	 */
	public function test_one_award_one_run() {
		$trigger = $this->trigger();

		$id = $this->award( [ 'issued_at' => '2026-03-04 12:00:00' ] );
		$this->assertIsInt( $id );
		$this->assertCount( 1, $trigger->runs );

		list( $user_id, $tokens ) = $trigger->runs[0];
		$row                      = PressPrimer_Certificate_Certificate::get( $id );

		$this->assertSame( 7, $user_id, 'The recipient, not the person awarding' );
		$this->assertSame( 'Safety & Health', $tokens['CERTIFICATE_NAME'] );
		$this->assertSame( 'Safety & Health', $tokens['TEMPLATE_NAME'] );
		$this->assertSame( 'Sunrise & Co', $tokens['ORGANIZATION_NAME'] );
		$this->assertSame( PressPrimer_Certificate_Certificate::display_credential_id( $row ), $tokens['CREDENTIAL_ID'] );
		$this->assertSame( PressPrimer_Certificate_View_Page::view_url( $row->credential_id ), $tokens['CERTIFICATE_URL'] );
		$this->assertSame( ppcert_verification_url( $row->credential_id ), $tokens['VERIFICATION_URL'] );
		$this->assertSame( ppcert_format_date( $row->issued_at ), $tokens['ISSUE_DATE'] );
		$this->assertNotSame( '', $tokens['ISSUE_DATE'] );
		$this->assertSame( '', $tokens['EXPIRY_DATE'], 'Blank when it never expires' );

		$this->award();
		$this->assertCount( 1, $trigger->runs, 'A suppressed duplicate starts nothing' );

		$this->award( [ 'recipient_id' => 8, 'expires_at' => '2099-01-02 12:00:00' ] );
		$this->assertCount( 2, $trigger->runs );
		$this->assertSame( 8, $trigger->runs[1][0] );
		$this->assertSame( ppcert_format_date( '2099-01-02 12:00:00' ), $trigger->runs[1][1]['EXPIRY_DATE'] );
	}

	/**
	 * A chosen template, an unset field, and a certificate that is gone.
	 *
	 * @return void
	 */
	public function test_chosen_template() {
		$trigger = $this->trigger( [ 'PPCERT_TEMPLATE' => (string) $this->templates[1] ] );

		$this->award();
		$this->assertCount( 0, $trigger->runs, 'Another template' );

		$this->award( [ 'template_id' => $this->templates[1] ] );
		$this->assertCount( 1, $trigger->runs );

		$this->assertFalse( $trigger->validate( [ 'meta' => [] ], [ 1, [] ] ) );
		$this->assertFalse( $trigger->validate( [ 'meta' => [ 'PPCERT_TEMPLATE' => '-1' ] ], [ 9999, [] ] ) );
		$this->assertSame( [ '' ], array_values( array_unique( $trigger->hydrate_tokens( [], [ 9999 ] ) ) ) );
	}

	/**
	 * One-off certificates and held awards start nothing.
	 *
	 * @return void
	 */
	public function test_one_off_and_held() {
		$trigger = $this->trigger();

		$id = $this->award(
			[
				'recipient_id' => 0,
				'source_type'  => 'one_off',
				'context'      => [
					'recipient' => [
						'name'  => 'Guest Speaker',
						'email' => 'guest@example.test',
					],
				],
			]
		);
		$this->assertIsInt( $id );
		$this->assertCount( 0, $trigger->runs );

		$hold = static function ( $held, $context ) {
			return empty( $context['approved_request'] ) ? new WP_Error( 'ppcert_award_held', 'Waiting' ) : $held;
		};
		add_filter( 'ppcert_issue_hold', $hold, 10, 2 );

		$this->assertTrue( ppcert_is_held( $this->award() ) );
		$this->assertCount( 0, $trigger->runs );

		$this->assertIsInt( $this->award( [ 'approved_request' => 5 ] ) );
		$this->assertCount( 1, $trigger->runs, 'Once approved' );
	}

	/**
	 * A recipe that breaks leaves the certificate, and the add-ons' own
	 * work on the award has already run.
	 *
	 * @return void
	 */
	public function test_a_broken_recipe_never_undoes_an_award() {
		$trigger        = $this->trigger();
		$trigger->throw = true;
		$addon          = 0;

		add_action(
			'ppcert_certificate_issued',
			static function () use ( &$addon ) {
				++$addon;
			}
		);

		$id = $this->award();
		$this->assertIsInt( $id );
		$this->assertSame( 'issued', PressPrimer_Certificate_Certificate::get( $id )->status );
		$this->assertSame( 1, $addon );
	}
}
