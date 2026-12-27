<?php
/**
 * Milestone email ask
 *
 * Once the site has issued 10 certificates, each administrator who has
 * not answered the email course ask is invited once, on Certificate's own
 * screens (Feature 2.2-006, after PressPrimer Assignment's milestone
 * notice). It stays until closed or answered. The review prompt and this
 * ask never share a page, and the review prompt waits 7 days after this
 * one is shown, closed, or answered. Never shown under white-label
 * branding.
 *
 * @package PressPrimer_Certificate
 * @subpackage Admin
 * @since 2.2.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Milestone email ask class
 *
 * @since 2.2.0
 */
class PressPrimer_Certificate_Email_Milestone {

	/**
	 * The email opt-in surface this is
	 *
	 * @since 2.2.0
	 * @var string
	 */
	const SURFACE = 'milestone';

	/**
	 * Certificates issued before the ask shows
	 *
	 * @since 2.2.0
	 * @var int
	 */
	const THRESHOLD = 10;

	/**
	 * Days the review prompt waits after this ask
	 *
	 * @since 2.2.0
	 * @var int
	 */
	const SPACING_DAYS = 7;

	/**
	 * User meta: when the ask was first shown (unix time)
	 *
	 * @since 2.2.0
	 * @var string
	 */
	const META_SEEN = 'ppcert_email_optin_milestone_seen';

	/**
	 * Hook the ask and its hold on the review prompt
	 *
	 * @since 2.2.0
	 */
	public static function init() {
		add_action( 'admin_notices', [ __CLASS__, 'maybe_render' ] );
		add_filter( 'ppcert_review_prompt_due', [ __CLASS__, 'hold_review_prompt' ], 10, 2 );
	}

	/**
	 * Whether a user still has the ask coming (any screen)
	 *
	 * The bundle that draws the ask loads only for people who can manage
	 * templates and issue certificates, so nobody else is asked.
	 *
	 * @since 2.2.0
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_pending( $user_id ) {
		$user_id = absint( $user_id );

		return PressPrimer_Certificate_Email_Optin_Service::is_eligible( $user_id, self::SURFACE )
			&& user_can( $user_id, PressPrimer_Certificate_Capabilities::CAP_MANAGE_TEMPLATES )
			&& user_can( $user_id, PressPrimer_Certificate_Capabilities::CAP_ISSUE_CERTIFICATES )
			&& PressPrimer_Certificate_Review_Notice::engagement_prompts_allowed()
			&& PressPrimer_Certificate_Review_Notice::issued_count() >= self::THRESHOLD;
	}

	/**
	 * Hold the review prompt until 7 days after this ask
	 *
	 * An ask that is left open does not hold it for longer than that:
	 * the ask then steps aside while the review prompt shows.
	 *
	 * @since 2.2.0
	 *
	 * @param bool $due     Whether the review prompt is due.
	 * @param int  $user_id User ID.
	 * @return bool
	 */
	public static function hold_review_prompt( $due, $user_id = 0 ) {
		if ( ! $due ) {
			return $due;
		}

		$last = self::last_activity( absint( $user_id ) );

		if ( 0 === $last ) {
			return ! self::is_pending( $user_id );
		}

		return time() >= $last + ( self::SPACING_DAYS * DAY_IN_SECONDS );
	}

	/**
	 * When a user last saw, closed, or answered the ask (unix time)
	 *
	 * @since 2.2.0
	 *
	 * @param int $user_id User ID.
	 * @return int 0 for never.
	 */
	private static function last_activity( $user_id ) {
		$consent    = PressPrimer_Certificate_Email_Optin_Service::get_consent( $user_id );
		$dismissals = get_user_meta( $user_id, PressPrimer_Certificate_Email_Optin_Service::META_DISMISSALS, true );

		return max(
			absint( get_user_meta( $user_id, self::META_SEEN, true ) ),
			isset( $consent['timestamp'] ) ? absint( $consent['timestamp'] ) : 0,
			is_array( $dismissals ) && isset( $dismissals[ self::SURFACE ] ) ? absint( $dismissals[ self::SURFACE ] ) : 0
		);
	}

	/**
	 * Print the ask's container when it is due on this screen
	 *
	 * The setup tour's bundle draws the ask inside it. Skipped while the
	 * tour is open and on a Dashboard that already shows the same form.
	 *
	 * @since 2.2.0
	 */
	public static function maybe_render() {
		$user_id = get_current_user_id();

		if (
			! PressPrimer_Certificate_Review_Notice::on_certificate_screen()
			|| ! self::is_pending( $user_id )
			|| ! wp_script_is( 'ppcert-onboarding', 'enqueued' )
			|| PressPrimer_Certificate_Onboarding::get_instance()->should_show_onboarding()
			|| self::dashboard_already_asks( $user_id )
			|| PressPrimer_Certificate_Review_Notice::is_due( $user_id )
		) {
			return;
		}

		if ( ! get_user_meta( $user_id, self::META_SEEN, true ) ) {
			update_user_meta( $user_id, self::META_SEEN, time() );
		}

		echo '<div id="ppcert-milestone-root" class="notice ppcert-milestone-notice ppcert-hidden" data-title="' . esc_attr(
			sprintf(
				/* translators: %s: number of certificates issued. */
				_n(
					'🎉 Your site has issued %s certificate!',
					'🎉 Your site has issued %s certificates!',
					self::THRESHOLD,
					'pressprimer-certificate'
				),
				number_format_i18n( self::THRESHOLD )
			)
		) . '"></div>';
	}

	/**
	 * Whether this is the Dashboard with its own email course card
	 *
	 * @since 2.2.0
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private static function dashboard_already_asks( $user_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		return 'pressprimer-certificate' === $page
			&& PressPrimer_Certificate_Email_Optin_Service::is_eligible( $user_id, 'dashboard-card' );
	}
}
