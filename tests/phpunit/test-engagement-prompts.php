<?php
/**
 * Review prompt tests (2.1)
 *
 * Feature 2.1-006 FR-001, FR-003, FR-004: the threshold and the
 * capability gate, snooze and retire (every answer but snooze retires
 * the prompt for the whole site), white-label hiding, the due filter,
 * and the notice markup. Feature 2.2-006: the milestone email ask, who
 * sees it and when, and its spacing from the review prompt.
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 2.1.0
 */

use PHPUnit\Framework\TestCase;

/**
 * Engagement prompts test case
 *
 * @since 2.1.0
 */
class Test_Engagement_Prompts extends TestCase {

	/**
	 * The acting administrator.
	 *
	 * @var int
	 */
	const USER = 9;

	/**
	 * An administrator on the Certificates screen.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		ppcert_tests_reset_hooks();
		ppcert_tests_reset_transients();

		$GLOBALS['ppcert_test_options']      = [];
		$GLOBALS['ppcert_test_user_meta']    = [];
		$GLOBALS['ppcert_test_scripts_on']   = [ 'ppcert-onboarding' ];
		$GLOBALS['ppcert_test_current_user'] = self::USER;
		$GLOBALS['ppcert_test_user_caps']    = [
			'manage_options',
			PressPrimer_Certificate_Capabilities::CAP_MANAGE_SETTINGS,
			PressPrimer_Certificate_Capabilities::CAP_MANAGE_TEMPLATES,
			PressPrimer_Certificate_Capabilities::CAP_ISSUE_CERTIFICATES,
		];
		$_GET                                = [ 'page' => 'ppcert-certificates' ];

		PressPrimer_Certificate_Admin::branding( true );
		PressPrimer_Certificate_Review_Notice::init();
	}

	/**
	 * Clear the request.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$_GET = [];
		PressPrimer_Certificate_Admin::branding( true );
		parent::tearDown();
	}

	/**
	 * Set the cached site certificate count.
	 *
	 * @param int $count Count.
	 * @return void
	 */
	private function issued( $count ) {
		set_transient( PressPrimer_Certificate_Review_Notice::COUNT_TRANSIENT, $count, HOUR_IN_SECONDS );
	}

	/**
	 * The review prompt appears at 50 certificates, only for users who
	 * manage settings; the count is the site's, cached.
	 *
	 * @return void
	 */
	public function test_review_threshold_and_capability() {
		$this->issued( 49 );
		$this->assertFalse( PressPrimer_Certificate_Review_Notice::is_due( self::USER ) );

		$this->issued( 50 );
		$this->assertTrue( PressPrimer_Certificate_Review_Notice::is_due( self::USER ) );

		add_filter( 'ppcert_review_prompt_threshold', static fn() => 75 );
		$this->assertFalse( PressPrimer_Certificate_Review_Notice::is_due( self::USER ) );
		ppcert_tests_reset_hooks();
		PressPrimer_Certificate_Review_Notice::init();

		$GLOBALS['ppcert_test_user_caps'] = [ 'manage_options' ];
		$this->assertFalse( PressPrimer_Certificate_Review_Notice::is_due( self::USER ), 'Needs ppcert_manage_settings' );
	}

	/**
	 * Snooze hides it for 30 days; every other answer retires it for
	 * the whole site.
	 *
	 * @return void
	 */
	public function test_snooze_and_retire() {
		$this->issued( 60 );

		PressPrimer_Certificate_Review_Notice::record( 'snooze' );
		$this->assertSame( 'snoozed', get_option( PressPrimer_Certificate_Review_Notice::STATE_OPTION ) );
		$until = (string) get_option( PressPrimer_Certificate_Review_Notice::SNOOZED_UNTIL_OPTION );
		$this->assertEqualsWithDelta( time() + 30 * DAY_IN_SECONDS, strtotime( $until . ' UTC' ), 5 );
		$this->assertFalse( PressPrimer_Certificate_Review_Notice::is_due( self::USER ) );

		update_option( PressPrimer_Certificate_Review_Notice::SNOOZED_UNTIL_OPTION, gmdate( 'Y-m-d H:i:s', time() - 60 ) );
		$this->assertTrue( PressPrimer_Certificate_Review_Notice::is_due( self::USER ), 'The snooze ran out' );

		foreach ( [ 'review', 'feedback', 'dismiss' ] as $answer ) {
			update_option( PressPrimer_Certificate_Review_Notice::STATE_OPTION, 'active' );
			PressPrimer_Certificate_Review_Notice::record( $answer );
			$this->assertSame( 'retired', get_option( PressPrimer_Certificate_Review_Notice::STATE_OPTION ), $answer );
			$this->assertFalse( PressPrimer_Certificate_Review_Notice::is_due( self::USER ), $answer );
		}

		PressPrimer_Certificate_Review_Notice::record( 'bogus' );
		$this->assertSame( 'retired', get_option( PressPrimer_Certificate_Review_Notice::STATE_OPTION ), 'Unknown answers change nothing' );
	}

	/**
	 * White-label branding, or the filter, hides the prompt; the due
	 * filter can hold it.
	 *
	 * @return void
	 */
	public function test_white_label_and_filters() {
		$this->issued( 60 );
		$this->assertTrue( PressPrimer_Certificate_Review_Notice::is_due( self::USER ) );

		add_filter(
			'ppcert_admin_branding',
			static function ( $branding ) {
				$branding['name'] = 'Acme Credentials';
				return $branding;
			}
		);
		PressPrimer_Certificate_Admin::branding( true );

		$this->assertFalse( PressPrimer_Certificate_Review_Notice::engagement_prompts_allowed() );
		$this->assertFalse( PressPrimer_Certificate_Review_Notice::is_due( self::USER ) );

		ppcert_tests_reset_hooks();
		PressPrimer_Certificate_Admin::branding( true );
		$this->assertTrue( PressPrimer_Certificate_Review_Notice::is_due( self::USER ) );

		add_filter( 'ppcert_show_engagement_prompts', static fn() => false );
		$this->assertFalse( PressPrimer_Certificate_Review_Notice::is_due( self::USER ) );

		ppcert_tests_reset_hooks();
		$seen = [];
		add_filter(
			'ppcert_review_prompt_due',
			static function ( $due, $user_id ) use ( &$seen ) {
				$seen[] = [ $due, $user_id ];
				return false;
			},
			10,
			2
		);
		$this->assertFalse( PressPrimer_Certificate_Review_Notice::is_due( self::USER ), 'Another ask can hold it' );
		$this->assertSame( [ [ true, self::USER ] ], $seen );
	}

	/**
	 * The notice prints on Certificate screens only, with real links
	 * for the two outbound answers.
	 *
	 * @return void
	 */
	public function test_notice_markup() {
		$this->issued( 50 );

		ob_start();
		PressPrimer_Certificate_Review_Notice::maybe_render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Congratulations! Your site has issued 50 certificates with PressPrimer Certificate!', $html );
		$this->assertStringContainsString( 'href="' . PressPrimer_Certificate_Review_Notice::REVIEW_URL . '" target="_blank" rel="noopener noreferrer" data-ppcert-review="review"', $html );
		$this->assertStringContainsString( 'data-ppcert-review="feedback"', $html );
		$this->assertStringContainsString( 'data-ppcert-review="snooze"', $html );
		$this->assertStringContainsString( 'data-ppcert-review="dismiss"', $html );
		$this->assertStringContainsString( 'data-ppcert-review-nonce="', $html );

		$_GET = [ 'page' => 'some-other-plugin' ];
		ob_start();
		PressPrimer_Certificate_Review_Notice::maybe_render();
		$this->assertSame( '', (string) ob_get_clean(), 'Never on other screens' );
	}

	/**
	 * Set up the milestone ask: the tour is done and the intake is a
	 * local address.
	 *
	 * @return void
	 */
	private function with_milestone() {
		PressPrimer_Certificate_Email_Milestone::init();
		add_filter( 'ppcert_email_intake_url', static fn() => 'http://127.0.0.1:9/intake' );
		update_user_meta( self::USER, PressPrimer_Certificate_Onboarding::META_COMPLETED, 1 );
	}

	/**
	 * What the milestone ask prints.
	 *
	 * @return string
	 */
	private function milestone_html() {
		ob_start();
		PressPrimer_Certificate_Email_Milestone::maybe_render();
		return (string) ob_get_clean();
	}

	/**
	 * Move the milestone's stored times back.
	 *
	 * @param int $days Days ago.
	 * @return void
	 */
	private function milestone_seen_days_ago( $days ) {
		update_user_meta( self::USER, PressPrimer_Certificate_Email_Milestone::META_SEEN, time() - ( $days * DAY_IN_SECONDS ) );
	}

	/**
	 * Shown from 10 certificates, on Certificate screens, to
	 * administrators; it stays until closed, then never returns.
	 *
	 * @return void
	 */
	public function test_milestone_threshold_and_one_showing() {
		$this->with_milestone();
		$this->issued( 9 );
		$this->assertSame( '', $this->milestone_html() );
		$this->assertSame( '', get_user_meta( self::USER, PressPrimer_Certificate_Email_Milestone::META_SEEN, true ) );

		$this->issued( 10 );
		$html = $this->milestone_html();
		$this->assertStringContainsString( 'id="ppcert-milestone-root"', $html );
		$this->assertStringContainsString( 'Your site has issued 10 certificates!', $html );
		$this->assertEqualsWithDelta( time(), get_user_meta( self::USER, PressPrimer_Certificate_Email_Milestone::META_SEEN, true ), 5 );
		$this->assertNotSame( '', $this->milestone_html(), 'Still there until closed' );

		$_GET = [ 'page' => 'some-other-plugin' ];
		$this->assertSame( '', $this->milestone_html(), 'Never on other screens' );
		$_GET = [ 'page' => 'ppcert-certificates' ];

		$caps                             = $GLOBALS['ppcert_test_user_caps'];
		$GLOBALS['ppcert_test_user_caps'] = array_diff( $caps, [ 'manage_options' ] );
		$this->assertSame( '', $this->milestone_html(), 'Administrators only' );
		$GLOBALS['ppcert_test_user_caps'] = $caps;

		$GLOBALS['ppcert_test_scripts_on'] = [];
		$this->assertSame( '', $this->milestone_html(), 'Never an empty box' );
		$GLOBALS['ppcert_test_scripts_on'] = [ 'ppcert-onboarding' ];

		PressPrimer_Certificate_Email_Optin_Service::record_dismissal( self::USER, 'milestone' );
		$this->assertSame( '', $this->milestone_html(), 'Closed for good' );
		$this->assertFalse( PressPrimer_Certificate_Email_Optin_Service::has_answered( self::USER ), 'Closing is not an answer' );
	}

	/**
	 * An answer on any surface, white-label branding, and the filter all
	 * stop it.
	 *
	 * @return void
	 */
	public function test_milestone_answered_or_white_label() {
		$this->with_milestone();
		$this->issued( 500 );
		$this->assertNotSame( '', $this->milestone_html(), 'Sites already past 10 see it' );

		add_filter( 'ppcert_show_engagement_prompts', static fn() => false );
		$this->assertSame( '', $this->milestone_html() );

		ppcert_tests_reset_hooks();
		$this->with_milestone();
		add_filter(
			'ppcert_admin_branding',
			static function ( $branding ) {
				$branding['name'] = 'Acme Credentials';
				return $branding;
			}
		);
		PressPrimer_Certificate_Admin::branding( true );
		$this->assertSame( '', $this->milestone_html() );

		ppcert_tests_reset_hooks();
		PressPrimer_Certificate_Admin::branding( true );
		$this->with_milestone();
		update_user_meta( self::USER, PressPrimer_Certificate_Email_Milestone::META_SEEN, '' );
		PressPrimer_Certificate_Email_Optin_Service::record_decline( self::USER, 'wizard' );
		$this->assertSame( '', $this->milestone_html() );
	}

	/**
	 * Skipped while the tour is open and beside the Dashboard's own card.
	 *
	 * @return void
	 */
	public function test_milestone_never_doubles_up() {
		$this->with_milestone();
		$this->issued( 10 );

		update_user_meta( self::USER, PressPrimer_Certificate_Onboarding::META_COMPLETED, '' );
		$this->assertSame( '', $this->milestone_html(), 'The tour ends with the same ask' );
		update_user_meta( self::USER, PressPrimer_Certificate_Onboarding::META_COMPLETED, 1 );

		$_GET = [ 'page' => 'pressprimer-certificate' ];
		$this->assertSame( '', $this->milestone_html(), 'The Dashboard card is the same form' );

		PressPrimer_Certificate_Email_Optin_Service::record_dismissal( self::USER, 'dashboard-card' );
		$this->assertNotSame( '', $this->milestone_html() );
	}

	/**
	 * The review prompt waits for the ask, then 7 days; the two never
	 * share a page.
	 *
	 * @return void
	 */
	public function test_review_prompt_waits_for_the_milestone() {
		$this->with_milestone();
		$this->issued( 60 );

		$this->assertFalse( PressPrimer_Certificate_Review_Notice::is_due( self::USER ), 'The ask comes first' );
		$this->assertNotSame( '', $this->milestone_html() );
		$this->assertFalse( PressPrimer_Certificate_Review_Notice::is_due( self::USER ), 'Shown today' );

		$this->milestone_seen_days_ago( 6 );
		$this->assertFalse( PressPrimer_Certificate_Review_Notice::is_due( self::USER ) );

		$this->milestone_seen_days_ago( 8 );
		$this->assertTrue( PressPrimer_Certificate_Review_Notice::is_due( self::USER ), 'Left open for a week' );
		$this->assertSame( '', $this->milestone_html(), 'The ask steps aside' );

		PressPrimer_Certificate_Email_Optin_Service::record_dismissal( self::USER, 'milestone' );
		$this->assertFalse( PressPrimer_Certificate_Review_Notice::is_due( self::USER ), 'Closed today' );

		$GLOBALS['ppcert_test_user_meta'][ self::USER ][ PressPrimer_Certificate_Email_Optin_Service::META_DISMISSALS ] = [];
		PressPrimer_Certificate_Email_Optin_Service::record_opt_in( self::USER, 'milestone' );
		$this->assertFalse( PressPrimer_Certificate_Review_Notice::is_due( self::USER ), 'Answered today' );

		// Someone who is never asked is not held.
		$GLOBALS['ppcert_test_user_meta'] = [];
		$GLOBALS['ppcert_test_user_caps'] = [ PressPrimer_Certificate_Capabilities::CAP_MANAGE_SETTINGS ];
		$this->assertTrue( PressPrimer_Certificate_Review_Notice::is_due( self::USER ) );
	}
}
