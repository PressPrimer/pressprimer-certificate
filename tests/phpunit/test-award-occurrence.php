<?php
/**
 * Occurrence tests (Feature 2.2-004 FR-007)
 *
 * Every adapter says which completion it is reporting, so an approval
 * addon can tell a completion sent again from a new one. The LMS
 * stand-ins come from the adapter tests.
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 2.2.0
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'learndash_get_user_activity' ) ) {
	/**
	 * Stub: LearnDash's activity record.
	 *
	 * @param array $args Lookup.
	 * @return object|null
	 */
	function learndash_get_user_activity( $args ) { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- LD API stub for the adapters under test.
		$key = $args['activity_type'] . ':' . $args['user_id'] . ':' . $args['course_id'] . ':' . $args['post_id'];

		return isset( $GLOBALS['ppcert_test_ld_activity'][ $key ] )
			? (object) [ 'activity_completed' => $GLOBALS['ppcert_test_ld_activity'][ $key ] ]
			: null;
	}
}

if ( ! function_exists( 'llms_get_student' ) ) {
	/**
	 * Stub: LifterLMS's student.
	 *
	 * @param int $user_id User id.
	 * @return object|false
	 */
	function llms_get_student( $user_id ) {
		if ( ! isset( $GLOBALS['ppcert_test_llms_completed'][ $user_id ] ) ) {
			return false;
		}

		return new class( $GLOBALS['ppcert_test_llms_completed'][ $user_id ] ) {
			/**
			 * Completion date.
			 *
			 * @var string
			 */
			private $date;

			/**
			 * Constructor.
			 *
			 * @param string $date Completion date.
			 */
			public function __construct( $date ) {
				$this->date = $date;
			}

			/**
			 * Completion date lookup.
			 *
			 * @param int    $object_id Course id (unused).
			 * @param string $format    Format (unused).
			 * @return string
			 */
			public function get_completion_date( $object_id, $format ) {
				unset( $object_id, $format );
				return $this->date;
			}
		};
	}
}

/**
 * Occurrence test case
 *
 * @since 2.2.0
 */
class Test_Award_Occurrence extends TestCase { // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test case follows its doubles.

	/**
	 * The fake wpdb for the current test.
	 *
	 * @var PPCert_Fake_WPDB
	 */
	private $wpdb;

	/**
	 * Occurrences reported, in order (null when an adapter gave none).
	 *
	 * @var array
	 */
	private $seen = [];

	/**
	 * Seed a template, posts, and a recipient; record each occurrence.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		ppcert_tests_reset_hooks();
		$this->wpdb = ppcert_tests_reset_wpdb();

		$GLOBALS['ppcert_test_options']        = [];
		$GLOBALS['ppcert_test_ld_activity']    = [];
		$GLOBALS['ppcert_test_llms_completed'] = [];
		$GLOBALS['ppcert_test_users']          = [
			7 => (object) [
				'ID'           => 7,
				'display_name' => 'Dana Whitfield',
				'user_email'   => 'dana@example.test',
			],
		];
		$GLOBALS['ppcert_test_posts']          = [];

		foreach ( [ 1 => 'course', 2 => 'lesson', 3 => 'llms_quiz', 4 => 'courses', 5 => 'tutor_quiz', 6 => 'lp_quiz' ] as $id => $type ) {
			$GLOBALS['ppcert_test_posts'][ $id ] = (object) [
				'ID'           => $id,
				'post_type'    => $type,
				'post_title'   => 'Post ' . $id,
				'post_author'  => 0,
				'post_status'  => 'publish',
				'post_content' => '',
			];
		}

		$this->wpdb->seed_row(
			PressPrimer_Certificate_Template::table(),
			[
				'uuid'                  => 'tmpl-occ',
				'title'                 => 'Award',
				'status'                => 'published',
				'author_id'             => 1,
				'page_size'             => 'a4',
				'orientation'           => 'landscape',
				'layout_schema_version' => 1,
				'layout_json'           => ppcert_tests_seams_layout(),
				'deleted_at'            => null,
			]
		);

		add_filter(
			'ppcert_issue_hold',
			function ( $held, $context, $request ) {
				$this->seen[] = isset( $request['context']['occurrence'] ) ? $request['context']['occurrence'] : null;
				return new WP_Error( 'ppcert_award_held', 'Waiting' );
			},
			10,
			3
		);
	}

	/**
	 * Seed a trigger.
	 *
	 * @param string $type Trigger type.
	 * @param string $ref  Source ref.
	 * @return void
	 */
	private function trigger( $type, $ref ) {
		$this->wpdb->seed_row(
			'wp_ppcert_triggers',
			[
				'uuid'            => 'trg-' . $type,
				'template_id'     => 1,
				'trigger_type'    => $type,
				'source_ref'      => $ref,
				'conditions_json' => null,
				'is_active'       => 1,
			]
		);
	}

	/**
	 * PressPrimer Quiz and Assignment: the attempt and submission IDs.
	 *
	 * @return void
	 */
	public function test_pressprimer_plugins() {
		$this->trigger( 'ppq_quiz', '12' );
		$this->trigger( 'ppa_assignment', '11' );

		$quiz = (object) [
			'id'    => 12,
			'title' => 'Quiz',
		];
		$ppq  = new PressPrimer_Certificate_PPQ_Adapter();
		$ppq->handle_quiz_passed(
			(object) [
				'id'            => 901,
				'user_id'       => 7,
				'score_percent' => 90,
			],
			$quiz
		);
		$ppq->handle_quiz_passed( (object) [ 'user_id' => 7 ], $quiz );

		PressPrimer_Assignment_Submission::$fixtures[44] = (object) [
			'id'            => 44,
			'assignment_id' => 11,
			'user_id'       => 7,
			'score'         => 9,
			'passed'        => 1,
		];
		( new PressPrimer_Certificate_PPA_Adapter() )->handle_submission_graded( 44 );

		$this->assertSame( [ '901', '', '44' ], $this->seen );
	}

	/**
	 * LearnDash: recorded times, and none when it has no record.
	 *
	 * @return void
	 */
	public function test_learndash() {
		foreach ( [ 'lms_learndash', 'lms_learndash_lesson', 'lms_learndash_topic', 'lms_learndash_quiz' ] as $type ) {
			$this->trigger( $type, 'lms_learndash' === $type ? '1' : '2' );
		}

		$user   = (object) [ 'ID' => 7 ];
		$posts  = $GLOBALS['ppcert_test_posts'];
		$course = new PressPrimer_Certificate_LearnDash_Adapter();
		$lesson = new PressPrimer_Certificate_LearnDash_Lesson_Adapter();
		$topic  = new PressPrimer_Certificate_LearnDash_Topic_Adapter();
		$quiz   = new PressPrimer_Certificate_LearnDash_Quiz_Adapter();

		$data = [
			'user'             => $user,
			'course'           => $posts[1],
			'lesson'           => $posts[2],
			'topic'            => $posts[2],
			'course_completed' => 1781256600,
		];

		$course->handle_course_completed( $data );
		unset( $data['course_completed'] );
		$course->handle_course_completed( $data );

		$lesson->handle_lesson_completed( $data );
		$GLOBALS['ppcert_test_ld_activity'] = [
			'lesson:7:1:2' => 1781256600,
			'topic:7:1:2'  => 1781256601,
		];
		$lesson->handle_lesson_completed( $data );
		$topic->handle_topic_completed( $data );

		$payload = [
			'quiz'       => $posts[2],
			'pass'       => 1,
			'percentage' => 90,
			'time'       => 1781256700,
			'completed'  => 0,
		];
		$quiz->handle_quiz_completed( $payload, $user );
		$quiz->handle_quiz_completed( array_merge( $payload, [ 'completed' => 1781256690 ] ), $user );
		unset( $payload['time'] );
		$quiz->handle_quiz_completed( $payload, $user );

		$this->assertSame(
			[ '2026-06-12 09:30:00', '', '', '2026-06-12 09:30:00', '2026-06-12 09:30:01', '1781256700', '1781256690', '' ],
			$this->seen
		);
	}

	/**
	 * LifterLMS: the recorded course completion and the attempt ID.
	 *
	 * @return void
	 */
	public function test_lifterlms() {
		$this->trigger( 'lms_lifterlms', '1' );
		$this->trigger( 'lms_lifterlms_quiz', '3' );

		$course = new PressPrimer_Certificate_LifterLMS_Adapter();
		$course->handle_course_completed( 7, 1 );
		$GLOBALS['ppcert_test_llms_completed'][7] = '2026-06-12 09:30:00';
		$course->handle_course_completed( 7, 1 );

		$quiz = new PressPrimer_Certificate_LifterLMS_Quiz_Adapter();
		$quiz->handle_quiz_passed( 7, 3, new PPCert_Test_LLMS_Model( [ 'id' => 55, 'grade' => 90, 'lesson_id' => 0 ] ) );
		$quiz->handle_quiz_passed( 7, 3 );

		$this->assertSame( [ '', '2026-06-12 09:30:00', '55', '' ], $this->seen );
	}

	/**
	 * Tutor LMS: the recorded course completion and the attempt ID.
	 *
	 * @return void
	 */
	public function test_tutorlms() {
		$this->trigger( 'lms_tutorlms', '4' );
		$this->trigger( 'lms_tutorlms_quiz', '5' );

		$course = new PressPrimer_Certificate_TutorLMS_Adapter();
		$course->handle_course_completed( 4, 7 );
		PPCert_Test_Tutor_Utils::$completed['4:7'] = '2026-06-12 09:30:00';
		$course->handle_course_completed( 4, 7 );
		PPCert_Test_Tutor_Utils::$completed = [];

		PPCert_Test_Tutor_Utils::$attempts[77] = (object) [
			'attempt_id'   => 77,
			'quiz_id'      => 5,
			'course_id'    => 4,
			'user_id'      => 7,
			'earned_marks' => 95,
			'total_marks'  => 100,
		];
		( new PressPrimer_Certificate_TutorLMS_Quiz_Adapter() )->handle_attempt_ended( 77, 4, 7 );

		$this->assertSame( [ '', '2026-06-12 09:30:00', '77' ], $this->seen );
	}

	/**
	 * LearnPress: the recorded finish; a quiz retake reuses the record, so
	 * its end time tells the attempts apart.
	 *
	 * @return void
	 */
	public function test_learnpress() {
		$this->trigger( 'lms_learnpress', '1' );
		$this->trigger( 'lms_learnpress_quiz', '6' );

		$GLOBALS['ppcert_test_posts'][1]->post_type = 'lp_course';

		$course = new PressPrimer_Certificate_LearnPress_Adapter();

		$GLOBALS['ppcert_test_lp_graduations'][7][1] = 'passed';
		$course->handle_course_finished( 1, 7, 11 );
		$GLOBALS['ppcert_test_lp_end_times'][7][1] = '2026-06-12 09:30:00';
		$course->handle_course_finished( 1, 7, 11 );
		unset( $GLOBALS['ppcert_test_lp_graduations'][7], $GLOBALS['ppcert_test_lp_end_times'] );

		$quiz   = new PressPrimer_Certificate_LearnPress_Quiz_Adapter();
		$result = [
			'pass'   => 1,
			'result' => 90,
		];
		$quiz->handle_quiz_finished( 6, 1, 7, new PPCert_Test_LP_User_Quiz( $result ) );

		foreach ( [ '2026-06-12 09:30:00', '2026-06-13 09:30:00' ] as $ended ) {
			$attempt = new class( $result ) extends PPCert_Test_LP_User_Quiz {
				/**
				 * End time.
				 *
				 * @var string
				 */
				public $ended = '';

				/**
				 * Record id: the same on a retake.
				 *
				 * @return int
				 */
				public function get_user_item_id() {
					return 88;
				}

				/**
				 * End time.
				 *
				 * @param string $format Format (unused).
				 * @return string
				 */
				public function get_end_time( $format = '' ) {
					unset( $format );
					return $this->ended;
				}
			};

			$attempt->ended = $ended;
			$quiz->handle_quiz_finished( 6, 1, 7, $attempt );
		}

		$this->assertSame( [ '', '2026-06-12 09:30:00', '', '88:2026-06-12 09:30:00', '88:2026-06-13 09:30:00' ], $this->seen );
	}
}
