<?php
/**
 * Setup checklist and help links (2.2, Prompt 3.1)
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 2.2.0
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'is_post_publicly_viewable' ) ) {
	/**
	 * Stub: post 40 is a block pattern; anything else can be opened.
	 *
	 * @param int $post Post ID.
	 * @return bool
	 */
	function is_post_publicly_viewable( $post ) {
		return 40 !== $post;
	}
}

/**
 * Setup checklist and help link tests
 *
 * @since 2.2.0
 */
class Test_Setup_Help extends TestCase {

	/**
	 * The fake wpdb for the current test.
	 *
	 * @var PPCert_Fake_WPDB
	 */
	private $wpdb;

	/**
	 * A new site, seen by an administrator, with one trigger type.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		ppcert_tests_reset_hooks();
		PressPrimer_Certificate_Admin::branding( true );
		$this->wpdb = ppcert_tests_reset_wpdb();

		$GLOBALS['ppcert_test_options']      = [];
		$GLOBALS['ppcert_test_user_meta']    = [];
		$GLOBALS['ppcert_test_user_caps']    = true;
		$GLOBALS['ppcert_test_current_user'] = 1;

		add_filter(
			'ppcert_register_trigger_types',
			static function () {
				return [
					[
						'id'    => 'demo_course_completed',
						'label' => 'Course completed',
					],
				];
			}
		);
	}

	/**
	 * Restore the permissive defaults.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['ppcert_test_my_certificates_pages'] );
		$GLOBALS['ppcert_test_user_caps'] = true;
		$GLOBALS['ppcert_test_user_meta'] = [];
		ppcert_tests_reset_hooks();
		PressPrimer_Certificate_Admin::branding( true );
		parent::tearDown();
	}

	/**
	 * Step id => done.
	 *
	 * @return array
	 */
	private function done() {
		return array_column( PressPrimer_Certificate_Setup_Checklist::steps(), 'done', 'id' );
	}

	/**
	 * Seed a published template.
	 *
	 * @return int
	 */
	private function template() {
		return $this->wpdb->seed_row(
			'wp_ppcert_templates',
			[
				'uuid'       => 'tpl-setup',
				'title'      => 'Completion',
				'status'     => 'published',
				'updated_at' => '2026-07-01 00:00:00',
				'deleted_at' => null,
			]
		);
	}

	/**
	 * Put the site under another brand.
	 *
	 * @return void
	 */
	private function white_label() {
		add_filter(
			'ppcert_admin_branding',
			static function ( $branding ) {
				$branding['name'] = 'Acme Credentials';
				return $branding;
			}
		);
		PressPrimer_Certificate_Admin::branding( true );
	}

	/**
	 * Steps tick as the site gets set up.
	 *
	 * @return void
	 */
	public function test_steps_follow_the_site() {
		$this->assertSame(
			[
				'template'        => false,
				'trigger'         => false,
				'email'           => false,
				'verification'    => false,
				'my-certificates' => false,
			],
			$this->done()
		);

		$id = $this->template();
		$this->assertTrue( $this->done()['template'] );
		$this->assertFalse( $this->done()['trigger'] );
		$this->assertStringContainsString( 'page=ppcert-templates&action=edit&template_id=' . $id, PressPrimer_Certificate_Setup_Checklist::steps()[1]['url'] );

		// A trigger whose plugin is off awards nothing.
		$this->wpdb->seed_row(
			'wp_ppcert_triggers',
			[
				'template_id'  => $id,
				'trigger_type' => 'gone_course_completed',
			]
		);
		$this->assertFalse( $this->done()['trigger'] );

		$this->wpdb->seed_row(
			'wp_ppcert_triggers',
			[
				'template_id'  => $id,
				'trigger_type' => 'demo_course_completed',
			]
		);
		$this->assertTrue( $this->done()['trigger'] );

		PressPrimer_Certificate_Setup_Checklist::record_test_email();
		$this->assertTrue( $this->done()['email'] );

		// Only a page people can open counts.
		$GLOBALS['ppcert_test_my_certificates_pages'] = [ 40 ];
		$this->assertFalse( $this->done()['my-certificates'] );
		$GLOBALS['ppcert_test_my_certificates_pages'] = [ 40, 41 ];
		$this->assertTrue( $this->done()['my-certificates'] );
	}

	/**
	 * With no course or quiz plugin the site issues by hand.
	 *
	 * @return void
	 */
	public function test_issue_step_without_sources() {
		ppcert_tests_reset_hooks();

		$this->assertSame( [ 'template', 'issue', 'email', 'verification', 'my-certificates' ], array_keys( $this->done() ) );
	}

	/**
	 * Nothing to show: dismissed, all done, an established site, a
	 * person who can't do the steps, or white-label.
	 *
	 * @return void
	 */
	public function test_when_the_list_is_hidden() {
		$done = static function ( $steps ) {
			foreach ( $steps as $index => $step ) {
				$steps[ $index ]['done'] = true;
			}
			return $steps;
		};
		$this->assertCount( 5, $this->done() );
		add_filter( 'ppcert_setup_checklist_steps', $done );
		$this->assertSame( [], $this->done(), 'All done' );
		remove_filter( 'ppcert_setup_checklist_steps', $done );

		$GLOBALS['ppcert_test_user_caps'] = [ 'ppcert_manage_templates', 'ppcert_view_certificates' ];
		$this->assertSame( [], $this->done(), 'Cannot manage settings' );
		$this->assertFalse( PressPrimer_Certificate_Setup_Checklist::can_view() );
		$GLOBALS['ppcert_test_user_caps'] = true;

		( new PressPrimer_Certificate_REST_Dashboard_Controller() )->dismiss_checklist();
		$this->assertSame( [], $this->done(), 'Dismissed' );
		$GLOBALS['ppcert_test_current_user'] = 2;
		$this->assertCount( 5, $this->done(), 'For that person only' );

		for ( $i = 0; $i < PressPrimer_Certificate_Setup_Checklist::ESTABLISHED; $i++ ) {
			$this->assertNotSame( [], $this->done() );
			$this->wpdb->seed_row(
				'wp_ppcert_certificates',
				[
					'uuid'   => 'c' . $i,
					'status' => 'issued',
				]
			);
		}
		$this->assertSame( [], $this->done(), 'Established' );
	}

	/**
	 * White-label hides the list and every help link.
	 *
	 * @return void
	 */
	public function test_white_label_hides_all() {
		$row = [ 'PressPrimer_Certificate_Help', 'plugin_row_meta' ];

		$this->assertSame( [ 'Version 2' ], $row( [ 'Version 2' ], 'other/other.php' ) );
		$links = $row( [ 'Version 2' ], PPCERT_PLUGIN_BASENAME );
		$this->assertCount( 3, $links );
		$this->assertStringContainsString( 'https://wordpress.org/support/plugin/pressprimer-certificate/', $links[1] );
		$this->assertStringContainsString( 'https://pressprimer.com/knowledge-base/pressprimer-certificate/', $links[2] );
		$this->assertCount( count( PressPrimer_Certificate_Help::ARTICLES ), PressPrimer_Certificate_Help::links() );
		$this->assertSame( '', PressPrimer_Certificate_Help::url( 'nope' ) );

		$this->white_label();

		$this->assertSame( [], $this->done() );
		$this->assertSame( [], PressPrimer_Certificate_Help::links() );
		$this->assertSame( [ 'Version 2' ], $row( [ 'Version 2' ], PPCERT_PLUGIN_BASENAME ) );
	}
}
