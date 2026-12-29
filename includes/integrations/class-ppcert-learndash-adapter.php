<?php
/**
 * LearnDash adapter
 *
 * Course-completion adapter (Feature 004 FR-004 lms_learndash row).
 * Sources are posts, so the shared course helpers in the abstract class
 * do the field work; this class is the LearnDash-specific listener.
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
 * LearnDash adapter class
 *
 * Monitor-only, like every adapter: LearnDash marks the course
 * complete, then we issue. The listener performs no LearnDash writes.
 * Supported identically to every other LMS and never headlined (FR-005).
 *
 * @since 1.0.0
 */
class PressPrimer_Certificate_LearnDash_Adapter extends PressPrimer_Certificate_LMS_Adapter {

	/**
	 * Trigger type id (FR-004 contract)
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const TRIGGER_TYPE = 'lms_learndash';

	/**
	 * LearnDash course post type
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const COURSE_POST_TYPE = 'sfwd-courses';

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
		return __( 'Course completed (LearnDash)', 'pressprimer-certificate' );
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
		return __( 'LearnDash', 'pressprimer-certificate' );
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
	 * LEARNDASH_VERSION is defined unconditionally in sfwd_lms.php
	 * (verified against LearnDash 4.23.0).
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return defined( 'LEARNDASH_VERSION' );
	}

	/**
	 * Steps of one type within a course, as picker options
	 *
	 * Uses LearnDash's course-steps API (includes nested steps and
	 * shared course steps); available whenever this adapter is, since it
	 * only registers with LearnDash active.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $course_id Course post id.
	 * @param string $post_type Step post type.
	 * @param string $search    Search term.
	 * @return array<int,array{id:string,title:string}>
	 */
	protected function ld_step_sources( int $course_id, string $post_type, string $search = '' ): array {
		if ( ! function_exists( 'learndash_course_get_steps_by_type' ) ) {
			return [];
		}

		$ids = learndash_course_get_steps_by_type( $course_id, $post_type );

		return $this->posts_to_options( array_map( 'get_post', array_filter( array_map( 'absint', (array) $ids ) ) ), $search );
	}

	/**
	 * Listen for completed courses
	 *
	 * Hook citation (LearnDash 4.23.0): `learndash_course_completed`
	 * fires in learndash_process_mark_complete()
	 * (includes/course/ld-course-progress.php:974) with ONE array arg:
	 * [ 'user' => WP_User, 'course' => WP_Post, 'progress' => array,
	 * 'course_completed' => Unix timestamp ]. It is guarded by
	 * $do_course_complete_action, which is set only when progress
	 * reaches 100% AND the stored activity was not already complete -
	 * the user activity row is written BEFORE the action, so completion
	 * state is final when we run (TR-003). Re-marking an already
	 * complete course does not re-fire; the engine's duplicate
	 * suppression backstops any recalc path that does. Priority 20
	 * keeps us after LearnDash's own default-priority listeners.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_listeners(): void {
		add_action( 'learndash_course_completed', [ $this, 'handle_course_completed' ], 20, 1 );
	}

	/**
	 * Selectable sources: published LearnDash courses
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
	 * Context is built server-side from LearnDash's own event payload -
	 * never from request data (Security Requirements).
	 *
	 * @since 1.0.0
	 *
	 * @param array $course_data LearnDash payload (user, course, course_completed).
	 * @return void
	 */
	public function handle_course_completed( $course_data ) {
		if ( ! is_array( $course_data ) || empty( $course_data['course'] ) || ! is_object( $course_data['course'] ) ) {
			return;
		}

		$course  = $course_data['course'];
		$user_id = isset( $course_data['user']->ID ) ? (int) $course_data['user']->ID : 0;

		if ( $user_id < 1 || empty( $course->ID ) ) {
			return;
		}

		$triggers = PressPrimer_Certificate_Trigger::find_active( self::TRIGGER_TYPE, (string) $course->ID );

		if ( empty( $triggers ) ) {
			return;
		}

		// LearnDash hands us the completion moment as a Unix timestamp;
		// gmdate() renders it UTC per the context contract.
		$completed_ts = isset( $course_data['course_completed'] ) && is_numeric( $course_data['course_completed'] )
			? (int) $course_data['course_completed']
			: time();

		$context = $this->build_course_context( $course, gmdate( 'Y-m-d H:i:s', $completed_ts ) );

		// Which completion this is, for an award that needs approval (2.2).
		// Without LearnDash's own completion time there is nothing to go by.
		$context['occurrence'] = empty( $course_data['course_completed'] ) ? '' : gmdate( 'Y-m-d H:i:s', $completed_ts );

		foreach ( $triggers as $trigger ) {
			// No conditions in 1.0: every completion issues, and the
			// engine suppresses duplicates (Feature 003).
			PressPrimer_Certificate_Issuance_Service::issue(
				[
					'template_id'  => (int) $trigger->template_id,
					'recipient_id' => $user_id,
					'source_type'  => self::TRIGGER_TYPE,
					'source_ref'   => (string) $course->ID,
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
	 * Users who completed this course, from wp_learndash_user_activity
	 *
	 * Course completions are activity rows of type 'course' with
	 * activity_status = 1; activity_completed is a UNIX timestamp
	 * written with time() - already UTC (verified against LearnDash
	 * 5.1.2 sources, 2026-08-30).
	 *
	 * @since 2.0.0
	 *
	 * @param string $source_ref Course post id.
	 * @return array [ [ 'user_id' => int, 'completed_at' => UTC ], ... ]
	 */
	public function get_past_completions( string $source_ref ) {
		return $this->activity_completions( 'course', absint( $source_ref ) );
	}

	/**
	 * Earliest completed activity rows of one type for one object
	 *
	 * The shared LearnDash history query (course/lesson/topic/quiz
	 * adapters all read the same activity table; quiz rows use
	 * activity_status as the PASS flag). Since 2.1 quiz rows carry
	 * `score`, the best passing `percentage` from activity meta, so
	 * callers can apply min_score conditions
	 * (Trigger_Registry::conditions_met()). Since 2.2 each row carries
	 * `course_id`, the course that completion happened in.
	 *
	 * @since 2.0.0
	 * @since 2.1.0 The $with_score argument.
	 *
	 * @param string $activity_type LearnDash activity type.
	 * @param int    $post_id       Source post id.
	 * @param bool   $with_score    Read each user's best percentage (quizzes).
	 * @return array [ [ 'user_id' => int, 'completed_at' => UTC, 'score'? => float ], ... ]
	 */
	protected function activity_completions( string $activity_type, int $post_id, bool $with_score = false ) {
		global $wpdb;

		if ( $post_id < 1 ) {
			return [];
		}

		if ( $with_score ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT a.user_id, MIN(a.activity_completed) AS completed_at, SUBSTRING_INDEX( GROUP_CONCAT( a.course_id ORDER BY a.activity_completed ASC ), ',', 1 ) AS course_id, MAX( CAST( m.activity_meta_value AS DECIMAL(10,2) ) ) AS score FROM %i a LEFT JOIN %i m ON m.activity_id = a.activity_id AND m.activity_meta_key = 'percentage' WHERE a.activity_type = %s AND a.post_id = %d AND a.activity_status = 1 AND a.user_id > 0 AND a.activity_completed > 0 GROUP BY a.user_id ORDER BY a.user_id ASC",
					$wpdb->prefix . 'learndash_user_activity',
					$wpdb->prefix . 'learndash_user_activity_meta',
					$activity_type,
					$post_id
				)
			);

			return $this->completion_rows( $rows, 'U' );
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, MIN(activity_completed) AS completed_at, SUBSTRING_INDEX( GROUP_CONCAT( course_id ORDER BY activity_completed ASC ), ',', 1 ) AS course_id FROM %i WHERE activity_type = %s AND post_id = %d AND activity_status = 1 AND user_id > 0 AND activity_completed > 0 GROUP BY user_id ORDER BY user_id ASC",
				$wpdb->prefix . 'learndash_user_activity',
				$activity_type,
				$post_id
			)
		);

		return $this->completion_rows( $rows );
	}

	/**
	 * Activity rows to completion tuples
	 *
	 * @since 2.1.0
	 *
	 * @param array  $rows   Query rows (user_id, completed_at, course_id, score?).
	 * @param string $format How the live listener writes the completion time
	 *                       it names the completion by (2.2).
	 * @return array
	 */
	private function completion_rows( $rows, $format = 'Y-m-d H:i:s' ) {
		$completions = [];

		foreach ( (array) $rows as $row ) {
			$completion = [
				'user_id'      => (int) $row->user_id,
				// UNIX timestamp, already UTC (time() in LearnDash).
				'completed_at' => gmdate( 'Y-m-d H:i:s', (int) $row->completed_at ),
				'occurrence'   => gmdate( $format, (int) $row->completed_at ),
			];

			// The best passing score (2.1, Feature 2.1-004 FR-016);
			// completed_at stays the earliest pass.
			if ( isset( $row->score ) && is_numeric( $row->score ) ) {
				$completion['score'] = round( (float) $row->score, 2 );
			}

			// The course this completion happened in (2.2, School S-016 S2).
			if ( ! empty( $row->course_id ) ) {
				$completion['course_id'] = (int) $row->course_id;
			}

			$completions[] = $completion;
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
