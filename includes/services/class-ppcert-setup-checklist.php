<?php
/**
 * Setup checklist
 *
 * The dashboard's list of what a new site still needs before it awards
 * certificates by itself. Each step is read from the site, never stored,
 * so it ticks itself whichever way the work was done. The list is for
 * people who can do every step, and goes away when all are done, when the
 * site has issued enough certificates to be past setup, or for a person
 * who dismisses it.
 *
 * @package PressPrimer_Certificate
 * @subpackage Services
 * @since 2.2.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Setup checklist class
 *
 * @since 2.2.0
 */
class PressPrimer_Certificate_Setup_Checklist {

	/**
	 * User meta: when this person dismissed the list (unix time)
	 *
	 * @since 2.2.0
	 * @var string
	 */
	const META_DISMISSED = 'ppcert_setup_checklist_dismissed';

	/**
	 * Option: when a test award email was first sent (unix time)
	 *
	 * @since 2.2.0
	 * @var string
	 */
	const OPTION_TEST_EMAIL = 'ppcert_test_email_sent';

	/**
	 * Certificates after which a site is past setup
	 *
	 * @since 2.2.0
	 * @var int
	 */
	const ESTABLISHED = 10;

	/**
	 * Whether the current user may see and dismiss the list
	 *
	 * @since 2.2.0
	 *
	 * @return bool
	 */
	public static function can_view() {
		return current_user_can( PressPrimer_Certificate_Capabilities::CAP_MANAGE_SETTINGS )
			&& current_user_can( PressPrimer_Certificate_Capabilities::CAP_MANAGE_TEMPLATES )
			&& ! PressPrimer_Certificate_Admin::is_white_labeled();
	}

	/**
	 * The steps for the current user
	 *
	 * @since 2.2.0
	 *
	 * @return array[] `[ id, done, url ]` per step; empty when there is
	 *                 nothing to show.
	 */
	public static function steps() {
		if ( ! self::can_view() || get_user_meta( get_current_user_id(), self::META_DISMISSED, true ) ) {
			return [];
		}

		$issued = PressPrimer_Certificate_Certificate::count_all();

		if ( $issued >= self::ESTABLISHED ) {
			return [];
		}

		$templates = PressPrimer_Certificate_Template::query(
			[
				'status'   => 'published',
				'per_page' => 100,
			]
		);
		$published = array_map( 'intval', array_column( $templates['items'], 'id' ) );
		$types     = PressPrimer_Certificate_Trigger_Registry::get_types();

		$steps = [
			[
				'id'   => 'template',
				'done' => ! empty( $published ),
				'url'  => self::admin_url( 'ppcert-templates' ),
			],
		];

		// With no course or quiz plugin, certificates are issued by hand.
		if ( empty( $types ) ) {
			$steps[] = [
				'id'   => 'issue',
				'done' => $issued > 0,
				'url'  => self::admin_url( 'ppcert-certificates', [ 'ppcert_issue' => 1 ] ),
			];
		} else {
			$steps[] = [
				'id'   => 'trigger',
				'done' => self::has_working_trigger( $published, $types ),
				'url'  => empty( $published )
					? self::admin_url( 'ppcert-templates' )
					: self::admin_url(
						'ppcert-templates',
						[
							'action'      => 'edit',
							'template_id' => $published[0],
						]
					),
			];
		}

		$settings = PressPrimer_Certificate_REST_Settings_Controller::current_settings();
		$page     = PressPrimer_Certificate_REST_Settings_Controller::verification_page( isset( $settings['verification_page_id'] ) ? $settings['verification_page_id'] : 0 );

		$steps[] = [
			'id'   => 'email',
			'done' => (bool) get_option( self::OPTION_TEST_EMAIL, false ),
			'url'  => self::admin_url( 'ppcert-settings', [ 'tab' => 'email' ] ),
		];
		$steps[] = [
			'id'   => 'verification',
			'done' => $page['id'] > 0 && $page['exists'],
			'url'  => self::admin_url( 'ppcert-settings' ),
		];
		$steps[] = [
			'id'   => 'my-certificates',
			'done' => self::has_my_certificates_page(),
			'url'  => add_query_arg( 'post_type', 'page', admin_url( 'post-new.php' ) ),
		];

		/**
		 * Filters the dashboard's setup steps.
		 *
		 * Useful when a page builder keeps its content where the My
		 * Certificates block can't be found: set that step's `done`.
		 *
		 * @since 2.2.0
		 *
		 * @param array[] $steps `[ id, done, url ]` per step.
		 */
		$steps = (array) apply_filters( 'ppcert_setup_checklist_steps', $steps );

		return in_array( false, array_map( 'boolval', array_column( $steps, 'done' ) ), true ) ? array_values( $steps ) : [];
	}

	/**
	 * Hide the list for the current user
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public static function dismiss() {
		update_user_meta( get_current_user_id(), self::META_DISMISSED, time() );
	}

	/**
	 * Remember that a test award email was sent
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public static function record_test_email() {
		if ( ! get_option( self::OPTION_TEST_EMAIL, false ) ) {
			update_option( self::OPTION_TEST_EMAIL, time(), false );
		}
	}

	/**
	 * Whether a published template has a trigger whose plugin is active
	 *
	 * @since 2.2.0
	 *
	 * @param int[] $template_ids Published templates.
	 * @param array $types        Registered trigger types by id.
	 * @return bool
	 */
	private static function has_working_trigger( array $template_ids, array $types ) {
		foreach ( PressPrimer_Certificate_Trigger::get_for_templates( $template_ids ) as $triggers ) {
			foreach ( (array) $triggers as $trigger ) {
				if ( isset( $types[ (string) $trigger->trigger_type ] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether visitors can open a page with the My Certificates block or
	 * shortcode
	 *
	 * @since 2.2.0
	 *
	 * @return bool
	 */
	private static function has_my_certificates_page() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only while a new site's checklist shows; WP_Query search would match other text.
		$pages = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM %i WHERE post_status = 'publish' AND post_type NOT IN ( 'revision', 'attachment' ) AND ( post_content LIKE %s OR post_content LIKE %s ) ORDER BY post_type = 'page' DESC, ID ASC LIMIT 20",
				$wpdb->posts,
				'%' . $wpdb->esc_like( '[ppcert_my_certificates' ) . '%',
				'%' . $wpdb->esc_like( '<!-- wp:pressprimer-certificate/my-certificates' ) . '%'
			)
		);

		// Block patterns and templates hold the block too, but nobody can
		// visit them.
		foreach ( (array) $pages as $page ) {
			if ( is_post_publicly_viewable( (int) $page ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A plugin screen's address
	 *
	 * @since 2.2.0
	 *
	 * @param string $page Menu slug.
	 * @param array  $args Optional. More query arguments.
	 * @return string
	 */
	private static function admin_url( $page, array $args = [] ) {
		return add_query_arg( [ 'page' => $page ] + $args, admin_url( 'admin.php' ) );
	}
}
