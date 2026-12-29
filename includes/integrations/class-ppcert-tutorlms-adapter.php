<?php
/**
 * Tutor LMS adapter
 *
 * Course-completion adapter (Feature 004 FR-004 lms_tutorlms row).
 * Sources are posts, so the shared course helpers in the abstract class
 * do the field work; this class is the Tutor-specific listener.
 *
 * @package PressPrimer_Certificate
 * @subpackage Integrations
 * @since 1.0.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tutor LMS adapter class
 *
 * Monitor-only, like every adapter: Tutor marks the course complete,
 * then we issue. The listener performs no Tutor writes.
 *
 * @since 1.0.0
 */
class PressPrimer_Certificate_TutorLMS_Adapter extends PressPrimer_Certificate_LMS_Adapter {

	/**
	 * Trigger type id (FR-004 contract)
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const TRIGGER_TYPE = 'lms_tutorlms';

	/**
	 * Tutor LMS course post type
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const COURSE_POST_TYPE = 'courses';

	/**
	 * Adapter id
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_id(): string {
		return self::TRIGGER_TYPE;
	}

	/**
	 * Trigger type label for the designer's Award tab
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_label(): string {
		return __( 'Course completed (Tutor LMS)', 'pressprimer-certificate' );
	}

	/**
	 * Source noun for the Award tab and merge-field palette
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_source_group_label(): string {
		return __( 'Course', 'pressprimer-certificate' );
	}

	/**
	 * "Any" option label (leaf-only Any, Feature 1.1-002 FR-003).
	 *
	 * @since 1.1.0
	 *
	 * @return string
	 */
	public function get_any_source_label(): string {
		return __( 'Any course', 'pressprimer-certificate' );
	}

	/**
	 * Integration name for the two-step trigger picker
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_integration_label(): string {
		return __( 'Tutor LMS', 'pressprimer-certificate' );
	}

	/**
	 * Short trigger label (integration already chosen)
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_short_label(): string {
		return __( 'Course completed', 'pressprimer-certificate' );
	}

	/**
	 * Courses are posts: unlocks the source-meta picker (Feature 002).
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public function get_source_post_types(): array {
		return [ self::COURSE_POST_TYPE ];
	}

	/**
	 * Availability: cheap constant check (FR-002)
	 *
	 * TUTOR_VERSION is defined unconditionally in tutor.php (verified
	 * against Tutor LMS 4.0.0).
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return defined( 'TUTOR_VERSION' );
	}

	/**
	 * Listen for completed courses
	 *
	 * Hook citation (Tutor LMS 2.0.7 through 4.1.1): `tutor_course_complete_after`
	 * fires in Tutor\Models\CourseModel::mark_course_as_completed()
	 * AFTER the course_completed comment row is inserted - completion
	 * state is final when we run (TR-003). (Method names only: line
	 * numbers move every Tutor release.)
	 * Signature: ( int $course_id, int $user_id ). Priority 20 keeps us
	 * after Tutor's own default-priority listeners.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_listeners(): void {
		add_action( 'tutor_course_complete_after', [ $this, 'handle_course_completed' ], 20, 2 );
	}

	/**
	 * Selectable sources: published Tutor courses
	 *
	 * @since 1.0.0
	 *
	 * @param string $search Search term.
	 * @return array<int,array{id:string,title:string}>
	 */
	public function get_sources( string $search = '' ): array {
		return $this->get_post_sources( self::COURSE_POST_TYPE, $search );
	}

	/**
	 * Conditions schema: none in 1.0 (FR-004)
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public function get_conditions_schema(): array {
		return [];
	}

	/**
	 * Contributed merge fields: the shared course set (FR-004)
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public function get_merge_fields(): array {
		return $this->course_merge_fields();
	}

	/**
	 * Bulk merge resolution (abstract contract)
	 *
	 * @since 1.0.0
	 *
	 * @param array $context Issuance context.
	 * @return array<string,string>
	 */
	public function resolve_merge_data( array $context ): array {
		return $this->resolve_course_merge_data( $context );
	}

	/**
	 * The course-completed listener (FR-003)
	 *
	 * Context is built server-side from the persisted course post -
	 * never from request data (Security Requirements). The event
	 * carries no completion moment, so the listener stamps the event
	 * time in UTC.
	 *
	 * @since 1.0.0
	 *
	 * @param int $course_id Completed course id.
	 * @param int $user_id   Student user id.
	 * @return void
	 */
	public function handle_course_completed( $course_id, $user_id ) {
		$course_id = absint( $course_id );
		$user_id   = absint( $user_id );

		if ( $course_id < 1 || $user_id < 1 ) {
			return;
		}

		$triggers = PressPrimer_Certificate_Trigger::find_active( self::TRIGGER_TYPE, (string) $course_id );

		if ( empty( $triggers ) ) {
			return;
		}

		$course = get_post( $course_id );

		if ( ! is_object( $course ) || self::COURSE_POST_TYPE !== (string) $course->post_type ) {
			return;
		}

		$context = $this->build_course_context( $course, gmdate( 'Y-m-d H:i:s' ) );

		// Which completion this is, for an award that needs approval (2.2).
		$completion            = function_exists( 'tutor_utils' ) && method_exists( tutor_utils(), 'is_completed_course' )
			? tutor_utils()->is_completed_course( $course_id, $user_id, false )
			: null;
		$context['occurrence'] = is_object( $completion ) && ! empty( $completion->completion_date ) ? (string) $completion->completion_date : '';

		foreach ( $triggers as $trigger ) {
			// No conditions in 1.0: every completion issues, and the
			// engine suppresses duplicates (Feature 003).
			PressPrimer_Certificate_Issuance_Service::issue(
				[
					'template_id'  => (int) $trigger->template_id,
					'recipient_id' => $user_id,
					'source_type'  => self::TRIGGER_TYPE,
					'source_ref'   => (string) $course_id,
					'issued_by'    => 0,
					'context'      => $context,
				]
			);
		}
	}

	/**
	 * Past completions: SUPPORTED (2.0, Feature 2.0-006 FR-005)
	 *
	 * @since 2.0.0
	 *
	 * @return bool
	 */
	public function supports_past_completions(): bool {
		return true;
	}

	/**
	 * Users who completed this course, from Tutor's completion comments
	 *
	 * Tutor records course completion as a wp_comments row
	 * (comment_type 'course_completed', agent 'TutorLMSPlugin',
	 * approved 'approved', user in user_id). comment_date_gmt is
	 * populated in UTC by Tutor (get_gmt_from_date at insert, verified
	 * against Tutor LMS 4.0.5 sources, 2026-08-30) and is read
	 * directly.
	 *
	 * @since 2.0.0
	 *
	 * @param string $source_ref Course post id.
	 * @return array [ [ 'user_id' => int, 'completed_at' => UTC ], ... ]
	 */
	public function get_past_completions( string $source_ref ) {
		global $wpdb;

		$course_id = absint( $source_ref );

		if ( $course_id < 1 ) {
			return [];
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, MIN(comment_date_gmt) AS completed_at, SUBSTRING_INDEX( GROUP_CONCAT( comment_date ORDER BY comment_date_gmt ASC, comment_ID ASC ), ',', 1 ) AS occurrence FROM %i WHERE comment_type = 'course_completed' AND comment_agent = 'TutorLMSPlugin' AND comment_approved = 'approved' AND comment_post_ID = %d AND user_id > 0 GROUP BY user_id ORDER BY user_id ASC",
				$wpdb->comments,
				$course_id
			)
		);

		$completions = [];

		foreach ( (array) $rows as $row ) {
			$completions[] = [
				'user_id'      => (int) $row->user_id,
				// comment_date_gmt is already UTC.
				'completed_at' => (string) $row->completed_at,
				// Tutor's own date, as the live listener reads it (2.2).
				'occurrence'   => (string) $row->occurrence,
			];
		}

		return $completions;
	}

	/**
	 * The course's details, for an award for a past completion
	 *
	 * @since 2.2.0
	 *
	 * @param string $source_ref Course post id.
	 * @param array  $completion A get_past_completions() row.
	 * @return array
	 */
	public function past_completion_context( string $source_ref, array $completion ): array {
		return $this->past_course_context( $source_ref, $completion );
	}
}
