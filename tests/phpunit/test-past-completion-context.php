<?php
/**
 * Past completion context tests (School S-016 S2)
 *
 * For every LMS adapter, an award for a past completion carries the same
 * details as the live award for the same completion. The LMS stand-ins
 * come from the adapter tests.
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 2.2.0
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'learndash_course_get_single_parent_step' ) ) {
	/**
	 * Stub: the lesson a topic sits under in a course.
	 *
	 * @param int $course_id Course id.
	 * @param int $step_id   Step id.
	 * @return int
	 */
	function learndash_course_get_single_parent_step( $course_id = 0, $step_id = 0 ) { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- LD API stub for the adapters under test.
		$key = $course_id . ':' . $step_id;

		return isset( $GLOBALS['ppcert_test_ld_parents'][ $key ] ) ? $GLOBALS['ppcert_test_ld_parents'][ $key ] : 0;
	}
}

/**
 * Past completion context test case
 *
 * @since 2.2.0
 */
class Test_Past_Completion_Context extends TestCase { // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test case follows its stub.

	const COURSE = 1;
	const LESSON = 2;
	const TOPIC  = 3;
	const QUIZ   = 4;
	const OTHER  = 5;

	/**
	 * The fake wpdb for the current test.
	 *
	 * @var PPCert_Fake_WPDB
	 */
	private $wpdb;

	/**
	 * The last live award's context.
	 *
	 * @var array
	 */
	private $live = [];

	/**
	 * Seed posts by two authors, a template, and a learner.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		ppcert_tests_reset_hooks();
		$this->wpdb = ppcert_tests_reset_wpdb();

		$GLOBALS['ppcert_test_options']     = [];
		$GLOBALS['ppcert_test_ld_activity'] = [];
		$GLOBALS['ppcert_test_ld_parents']  = [ self::COURSE . ':' . self::TOPIC => self::LESSON ];
		$GLOBALS['ppcert_test_llms_posts']  = [
			self::LESSON => new PPCert_Test_LLMS_Model( [ 'parent_course' => self::COURSE ] ),
		];
		$GLOBALS['ppcert_test_users']       = [];

		foreach ( [ 7 => 'Dana Whitfield', 9 => 'Prof. Marisol Vega', 10 => 'Quiz Author' ] as $id => $name ) {
			$GLOBALS['ppcert_test_users'][ $id ] = (object) [
				'ID'           => $id,
				'display_name' => $name,
				'user_email'   => 'user' . $id . '@example.test',
			];
		}

		$this->posts( 'sfwd-courses' );

		$this->wpdb->seed_row(
			PressPrimer_Certificate_Template::table(),
			[
				'uuid'                  => 'tmpl-past',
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
				$this->live = $request['context'];
				return new WP_Error( 'ppcert_award_held', 'Waiting' );
			},
			10,
			3
		);
	}

	/**
	 * Seed the posts, the course as the LMS's own type.
	 *
	 * @param string $course_type Course post type.
	 * @return void
	 */
	private function posts( $course_type ) {
		$GLOBALS['ppcert_test_posts'] = [];

		foreach ( [
			self::COURSE => [ $course_type, 'Advanced Botany', 9 ],
			self::LESSON => [ 'lesson', 'Leaf Structure', 10 ],
			self::TOPIC  => [ 'topic', 'Stomata Up Close', 10 ],
			self::QUIZ   => [ 'quiz', 'Botany Quiz', 10 ],
			self::OTHER  => [ $course_type, 'Another Course', 10 ],
		] as $id => $post ) {
			$GLOBALS['ppcert_test_posts'][ $id ] = (object) [
				'ID'           => $id,
				'post_type'    => $post[0],
				'post_title'   => $post[1],
				'post_author'  => $post[2],
				'post_status'  => 'publish',
				'post_content' => '',
			];
		}
	}

	/**
	 * Seed a trigger.
	 *
	 * @param string $type Trigger type.
	 * @param int    $ref  Source ref.
	 * @return void
	 */
	private function trigger( $type, $ref ) {
		$this->wpdb->seed_row(
			'wp_ppcert_triggers',
			[
				'uuid'            => 'trg-' . $type,
				'template_id'     => 1,
				'trigger_type'    => $type,
				'source_ref'      => (string) $ref,
				'conditions_json' => null,
				'is_active'       => 1,
			]
		);
	}

	/**
	 * The past award's details match the live award's.
	 *
	 * @param object $adapter Adapter.
	 * @param int    $ref     Source ref.
	 * @param array  $names   Details the past award must carry.
	 * @return void
	 */
	private function assert_like_live( $adapter, $ref, array $names ) {
		$completions = $adapter->get_past_completions( (string) $ref );
		$this->assertCount( 1, $completions, $adapter->get_id() );

		$past = $adapter->past_completion_context( (string) $ref, $completions[0] );
		$live = $this->live;

		foreach ( $names as $key => $value ) {
			$this->assertSame( $value, $past[ $key ], $adapter->get_id() . ' ' . $key );
		}

		$this->assertSame( $completions[0]['completed_at'], $past['src_completed_at'] );

		// Named as the live listener named it, where the stand-ins know (2.2,
		// School S-016): someone who rejected it isn't asked again.
		if ( ! empty( $live['occurrence'] ) ) {
			$this->assertSame( $live['occurrence'], $completions[0]['occurrence'], $adapter->get_id() );
		}

		$this->assertSame( ! empty( $live['single_per_occurrence'] ), ! empty( $completions[0]['single_per_occurrence'] ), $adapter->get_id() );

		// Live listeners stamp the moment and which completion it was; issuing adds the recipient.
		unset( $live['occurrence'], $live['single_per_occurrence'], $live['src_completed_at'], $live['recipient'], $past['src_completed_at'] );
		$this->assertSame( $live, $past, $adapter->get_id() );
	}

	/**
	 * LearnDash: courses, lessons, topics, and quizzes. The course is the
	 * one the reported (earliest) completion happened in.
	 *
	 * @return void
	 */
	public function test_learndash() {
		$posts = $GLOBALS['ppcert_test_posts'];
		$user  = (object) [ 'ID' => 7 ];
		$data  = [
			'user'             => $user,
			'course'           => $posts[ self::COURSE ],
			'lesson'           => $posts[ self::LESSON ],
			'topic'            => $posts[ self::TOPIC ],
			'course_completed' => 1781256600,
		];

		foreach ( [
			'course' => self::COURSE,
			'lesson' => self::LESSON,
			'topic'  => self::TOPIC,
			'quiz'   => self::QUIZ,
		] as $type => $post_id ) {
			$this->trigger( 'course' === $type ? 'lms_learndash' : 'lms_learndash_' . $type, $post_id );

			// A later repeat elsewhere, stored first.
			foreach ( 'course' === $type ? [ [ self::COURSE, 1781256600 ] ] : [ [ self::OTHER, 1781999999 ], [ self::COURSE, 1781256600 ] ] as $run ) {
				$this->wpdb->seed_row(
					'wp_learndash_user_activity',
					[
						'activity_id'        => $post_id * 100 + $run[0],
						'user_id'            => 7,
						'post_id'            => $post_id,
						'course_id'          => $run[0],
						'activity_type'      => $type,
						'activity_status'    => 1,
						'activity_completed' => $run[1],
					]
				);
			}
		}

		$this->wpdb->seed_row(
			'wp_learndash_user_activity_meta',
			[
				'activity_id'         => self::QUIZ * 100 + self::COURSE,
				'activity_meta_key'   => 'percentage',
				'activity_meta_value' => '88.5',
			]
		);

		$course = new PressPrimer_Certificate_LearnDash_Adapter();
		$course->handle_course_completed( $data );
		$this->assert_like_live(
			$course,
			self::COURSE,
			[
				'lms_course_title' => 'Advanced Botany',
				'lms_instructor'   => 'Prof. Marisol Vega',
			]
		);

		$lesson = new PressPrimer_Certificate_LearnDash_Lesson_Adapter();
		$lesson->handle_lesson_completed( $data );
		$this->assert_like_live(
			$lesson,
			self::LESSON,
			[
				'lms_lesson_title' => 'Leaf Structure',
				'lms_course_title' => 'Advanced Botany',
				'lms_instructor'   => 'Prof. Marisol Vega',
			]
		);

		$topic = new PressPrimer_Certificate_LearnDash_Topic_Adapter();
		$topic->handle_topic_completed( $data );
		$this->assert_like_live(
			$topic,
			self::TOPIC,
			[
				'lms_topic_title'  => 'Stomata Up Close',
				'lms_lesson_title' => 'Leaf Structure',
				'lms_course_title' => 'Advanced Botany',
			]
		);

		$quiz = new PressPrimer_Certificate_LearnDash_Quiz_Adapter();
		$quiz->handle_quiz_completed(
			[
				'quiz'       => $posts[ self::QUIZ ],
				'course'     => $posts[ self::COURSE ],
				'pass'       => 1,
				'percentage' => 88.5,
				'completed'  => 1781256600,
			],
			$user
		);
		$this->assert_like_live(
			$quiz,
			self::QUIZ,
			[
				'src_quiz_title'    => 'Botany Quiz',
				'src_score_display' => '88.5%',
				'lms_course_title'  => 'Advanced Botany',
				'lms_instructor'    => 'Prof. Marisol Vega',
			]
		);
	}

	/**
	 * LifterLMS: courses, and quizzes through the attempt's lesson.
	 *
	 * @return void
	 */
	public function test_lifterlms() {
		$this->posts( 'course' );
		$this->trigger( 'lms_lifterlms', self::COURSE );
		$this->trigger( 'lms_lifterlms_quiz', self::QUIZ );
		$this->wpdb->seed_row(
			'wp_lifterlms_user_postmeta',
			[
				'user_id'      => 7,
				'post_id'      => self::COURSE,
				'meta_key'     => '_is_complete',
				'meta_value'   => 'yes',
				'updated_date' => '2026-05-01 09:00:00',
			]
		);
		$this->wpdb->seed_row(
			'wp_lifterlms_quiz_attempts',
			[
				'id'         => 55,
				'student_id' => 7,
				'quiz_id'    => self::QUIZ,
				'lesson_id'  => self::LESSON,
				'status'     => 'pass',
				'grade'      => 77.25,
				'end_date'   => '2026-05-01 09:00:00',
			]
		);

		$course = new PressPrimer_Certificate_LifterLMS_Adapter();
		$course->handle_course_completed( 7, self::COURSE );
		$this->assert_like_live( $course, self::COURSE, [ 'lms_instructor' => 'Prof. Marisol Vega' ] );

		$quiz = new PressPrimer_Certificate_LifterLMS_Quiz_Adapter();
		$quiz->handle_quiz_passed(
			7,
			self::QUIZ,
			new PPCert_Test_LLMS_Model(
				[
					'id'        => 55,
					'grade'     => 77.25,
					'lesson_id' => self::LESSON,
				]
			)
		);
		$this->assert_like_live(
			$quiz,
			self::QUIZ,
			[
				'lms_course_title' => 'Advanced Botany',
				'lms_instructor'   => 'Prof. Marisol Vega',
			]
		);
	}

	/**
	 * Tutor LMS: courses and quizzes.
	 *
	 * @return void
	 */
	public function test_tutorlms() {
		$this->posts( 'courses' );
		$this->trigger( 'lms_tutorlms', self::COURSE );
		$this->trigger( 'lms_tutorlms_quiz', self::QUIZ );
		$this->wpdb->seed_row(
			'wp_comments',
			[
				'user_id'          => 7,
				'comment_post_ID'  => self::COURSE,
				'comment_type'     => 'course_completed',
				'comment_agent'    => 'TutorLMSPlugin',
				'comment_approved' => 'approved',
				'comment_date_gmt' => '2026-05-01 09:00:00',
			]
		);
		$this->wpdb->seed_row(
			'wp_tutor_quiz_attempts',
			[
				'attempt_id'       => 78,
				'user_id'          => 7,
				'quiz_id'          => self::QUIZ,
				'course_id'        => self::COURSE,
				'result'           => 'pass',
				'earned_marks'     => 17,
				'total_marks'      => 20,
				'attempt_ended_at' => '2026-05-02 09:00:00',
			]
		);

		$course = new PressPrimer_Certificate_TutorLMS_Adapter();
		$course->handle_course_completed( self::COURSE, 7 );
		$this->assert_like_live( $course, self::COURSE, [ 'lms_instructor' => 'Prof. Marisol Vega' ] );

		PPCert_Test_Tutor_Utils::$attempts[78] = (object) [
			'attempt_id'   => 78,
			'quiz_id'      => self::QUIZ,
			'course_id'    => self::COURSE,
			'user_id'      => 7,
			'earned_marks' => 17,
			'total_marks'  => 20,
		];

		$quiz = new PressPrimer_Certificate_TutorLMS_Quiz_Adapter();
		$quiz->handle_attempt_ended( 78, self::COURSE, 7 );
		$this->assert_like_live(
			$quiz,
			self::QUIZ,
			[
				'src_score_display' => '85%',
				'lms_course_title'  => 'Advanced Botany',
				'lms_instructor'    => 'Prof. Marisol Vega',
			]
		);
	}

	/**
	 * LearnPress: courses and quizzes. A quiz item without a course keeps
	 * what is known.
	 *
	 * @return void
	 */
	public function test_learnpress() {
		$this->posts( 'lp_course' );
		$this->trigger( 'lms_learnpress', self::COURSE );
		$this->trigger( 'lms_learnpress_quiz', self::QUIZ );

		foreach ( [ [ self::COURSE, 'lp_course', 'finished', 0 ], [ self::QUIZ, 'lp_quiz', 'completed', self::COURSE ] ] as $index => $item ) {
			$this->wpdb->seed_row(
				'wp_learnpress_user_items',
				[
					'user_item_id' => $index + 1,
					'user_id'      => 7,
					'item_id'      => $item[0],
					'item_type'    => $item[1],
					'status'       => $item[2],
					'graduation'   => 'passed',
					'ref_id'       => $item[3],
					'end_time'     => '2026-05-03 09:00:00',
				]
			);
		}

		$this->wpdb->seed_row(
			'wp_learnpress_user_item_results',
			[
				'user_item_id' => 2,
				'result'       => wp_json_encode( [ 'result' => 93.333 ] ),
			]
		);

		$course = new PressPrimer_Certificate_LearnPress_Adapter();
		$course->handle_course_finished( self::COURSE, 7, 1 );
		$this->assert_like_live( $course, self::COURSE, [ 'lms_instructor' => 'Prof. Marisol Vega' ] );

		$quiz = new PressPrimer_Certificate_LearnPress_Quiz_Adapter();
		$quiz->handle_quiz_finished(
			self::QUIZ,
			self::COURSE,
			7,
			new PPCert_Test_LP_User_Quiz(
				[
					'pass'   => 1,
					'result' => 93.333,
				]
			)
		);
		$this->assert_like_live(
			$quiz,
			self::QUIZ,
			[
				'src_score_display' => '93.33%',
				'lms_course_title'  => 'Advanced Botany',
				'lms_instructor'    => 'Prof. Marisol Vega',
			]
		);

		$unknown = $quiz->past_completion_context( (string) self::QUIZ, [ 'completed_at' => '2026-05-03 09:00:00' ] );
		$this->assertSame( '', $unknown['lms_course_title'] );
		$this->assertSame( 'Quiz Author', $unknown['lms_instructor'] );
		$this->assertSame( '', $unknown['src_score_display'], 'No score is not 0%' );
		$this->assertSame( [], $course->past_completion_context( '999', [ 'completed_at' => '2026-05-03 09:00:00' ] ), 'A deleted course adds nothing' );
	}
}
