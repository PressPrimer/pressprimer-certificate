<?php
/**
 * Held award tests (Feature 2.2-004 FR-003 to FR-007)
 *
 * The hold point, the open-request check, what a held request carries,
 * and that an award approved later equals one issued at once.
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 2.2.0
 */

use PHPUnit\Framework\TestCase;

/**
 * Held awards test case
 *
 * @since 2.2.0
 */
class Test_Award_Hold extends TestCase {

	/**
	 * The fake wpdb for the current test.
	 *
	 * @var PPCert_Fake_WPDB
	 */
	private $wpdb;

	/**
	 * Requests stored by the stand-in approval addon, as JSON.
	 *
	 * @var string[]
	 */
	private $requests = [];

	/**
	 * Hooks that ran, in order.
	 *
	 * @var string[]
	 */
	private $ran = [];

	/**
	 * Template id.
	 *
	 * @var int
	 */
	private $template_id;

	/**
	 * Seed a template that prints source values, and a recipient.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		ppcert_tests_reset_hooks();
		ppcert_tests_reset_transients();
		$this->wpdb = ppcert_tests_reset_wpdb();

		$GLOBALS['ppcert_test_options']      = [ 'ppcert_settings' => [ 'email_issued_enabled' => 1 ] ];
		$GLOBALS['ppcert_test_mail']         = [];
		$GLOBALS['ppcert_test_current_user'] = 1;
		$GLOBALS['ppcert_test_user_caps']    = [ 'ppcert_issue_certificates' => true ];
		$GLOBALS['ppcert_test_post_meta']    = [];
		$GLOBALS['ppcert_test_user_meta']    = [];
		$GLOBALS['ppcert_test_users']        = [
			7 => (object) [
				'ID'           => 7,
				'display_name' => 'Dana Whitfield',
				'first_name'   => 'Dana',
				'last_name'    => 'Whitfield',
				'user_email'   => 'dana@example.test',
			],
		];

		$this->template_id = $this->wpdb->seed_row(
			PressPrimer_Certificate_Template::table(),
			[
				'uuid'                  => 'tmpl-hold-1',
				'title'                 => 'Botany Award',
				'status'                => 'published',
				'author_id'             => 1,
				'page_size'             => 'a4',
				'orientation'           => 'landscape',
				'layout_schema_version' => 1,
				'layout_json'           => ppcert_tests_seams_layout(),
				'settings_json'         => (string) wp_json_encode( [ 'certificate_name' => '{{source.quiz_title}}, {{source.score}} on {{source.pass_date}}' ] ),
				'deleted_at'            => null,
			]
		);

		( new PressPrimer_Certificate_PPQ_Adapter() )->register();

		foreach ( [ 'ppcert_before_issue', 'ppcert_certificate_issued' ] as $hook ) {
			add_action(
				$hook,
				function () use ( $hook ) {
					$this->ran[] = $hook;
				}
			);
		}
	}

	/**
	 * Hold every award the way an approval addon does: store the request
	 * as JSON and let an approved one through.
	 *
	 * @return void
	 */
	private function hold_everything() {
		add_filter(
			'ppcert_issue_hold',
			function ( $held, $context, $request ) {
				if ( $context['approved_request'] > 0 ) {
					return $held;
				}

				$this->requests[] = (string) wp_json_encode( $request );

				return new WP_Error( 'ppcert_award_held', 'Waiting' );
			},
			10,
			3
		);
	}

	/**
	 * Approve a stored request.
	 *
	 * @param int $index Which request.
	 * @return int|WP_Error
	 */
	private function approve( $index = 0 ) {
		return ppcert_issue_certificate(
			array_merge( json_decode( $this->requests[ $index ], true ), [ 'approved_request' => $index + 1 ] )
		);
	}

	/**
	 * Arguments a passed quiz produces.
	 *
	 * @param array $overrides Overrides.
	 * @return array
	 */
	private function quiz_args( array $overrides = [] ) {
		return array_merge(
			[
				'template_id'  => $this->template_id,
				'recipient_id' => 7,
				'source_type'  => 'ppq_quiz',
				'source_ref'   => '12',
				'issued_by'    => 0,
				'issued_at'    => '2026-05-01 10:00:00',
				'context'      => [
					'src_quiz_title'    => 'Advanced Botany Quiz',
					'src_score_display' => '92%',
					'src_grade_display' => 'Passed',
					'src_completed_at'  => '2026-05-01 10:00:00',
					'occurrence'        => '900',
				],
			],
			$overrides
		);
	}

	/**
	 * Remove every certificate, so the same award can be made again.
	 *
	 * @return void
	 */
	private function forget_certificates() {
		foreach ( $this->wpdb->rows( 'wp_ppcert_certificates' ) as $row ) {
			$this->wpdb->delete( 'wp_ppcert_certificates', [ 'id' => $row['id'] ] );
		}
	}

	/**
	 * A certificate row without what differs between any two issues.
	 *
	 * @param int $id Certificate id.
	 * @return array
	 */
	private function comparable( $id ) {
		$row   = array_column( $this->wpdb->rows( 'wp_ppcert_certificates' ), null, 'id' )[ $id ];
		$merge = json_decode( $row['merge_data_json'], true );

		unset( $merge['certificate.credential_id'] );
		$row['merge_data_json'] = $merge;
		unset( $row['id'], $row['uuid'], $row['credential_id'], $row['created_at'], $row['updated_at'] );

		return $row;
	}

	/**
	 * Held: no certificate, event, email, or issue hook, and the result
	 * can never pass for a certificate id.
	 *
	 * @return void
	 */
	public function test_held_award_creates_nothing() {
		$this->hold_everything();

		$drawn = 0;
		add_filter(
			'ppcert_credential_id',
			static function ( $candidate ) use ( &$drawn ) {
				++$drawn;
				return $candidate;
			}
		);

		$result = ppcert_issue_certificate( $this->quiz_args() );

		$this->assertTrue( ppcert_is_held( $result ) );
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( [], $this->wpdb->rows( 'wp_ppcert_certificates' ) );
		$this->assertSame( [], $this->wpdb->rows( 'wp_ppcert_events' ) );
		$this->assertSame( [], $GLOBALS['ppcert_test_mail'] );
		$this->assertSame( [], $this->ran );
		$this->assertSame( 0, $drawn, 'No certificate number is used' );
	}

	/**
	 * What counts as held.
	 *
	 * @return void
	 */
	public function test_is_held() {
		$this->assertFalse( ppcert_is_held( 12 ) );
		$this->assertFalse( ppcert_is_held( null ) );
		$this->assertFalse( ppcert_is_held( new WP_Error( 'ppcert_issue_failed', 'x' ) ) );
		$this->assertTrue( ppcert_is_held( new WP_Error( 'ppcert_award_held', 'x' ) ) );
	}

	/**
	 * Only an unchanged false issues. A wrong answer is a failure, and an
	 * addon's own error passes through.
	 *
	 * @return void
	 */
	public function test_wrong_answers_never_issue() {
		$answer = null;

		foreach ( [ 'ppcert_issue_hold', 'ppcert_issue_open_request' ] as $hook ) {
			ppcert_tests_reset_hooks();
			add_filter(
				$hook,
				static function () use ( &$answer ) {
					return $answer;
				}
			);

			foreach ( [ true, 0, '', 5, 'held', [] ] as $answer ) {
				$this->assertSame( 'ppcert_hold_failed', ppcert_issue_certificate( $this->quiz_args() )->get_error_code(), $hook );
			}

			$answer = new WP_Error( 'addon_storage_failed', 'x' );
			$this->assertSame( 'addon_storage_failed', ppcert_issue_certificate( $this->quiz_args() )->get_error_code(), $hook );
		}

		$answer = null;
		ppcert_tests_reset_hooks();
		add_filter(
			'ppcert_issue_hold',
			static function () {
				return null;
			}
		);
		$this->assertSame( 'ppcert_hold_failed', ppcert_issue_certificate( $this->quiz_args() )->get_error_code(), 'A callback that forgot to return' );
		$this->assertSame( [], $this->wpdb->rows( 'wp_ppcert_certificates' ) );
	}

	/**
	 * A quiz award approved later equals one issued at once, though the
	 * quiz was renamed and the adapter's context is gone by then.
	 *
	 * @return void
	 */
	public function test_approved_quiz_award_equals_direct() {
		$direct = ppcert_issue_certificate( $this->quiz_args() );
		$want   = $this->comparable( $direct );

		$this->forget_certificates();
		$this->hold_everything();

		$args                       = $this->quiz_args();
		$args['context']['attempt'] = new ArrayObject( [ 'secret' => 'object' ] );
		ppcert_issue_certificate( $args );

		$request = json_decode( $this->requests[0], true );
		$this->assertSame( '900', $request['context']['occurrence'] );
		$this->assertArrayNotHasKey( 'attempt', $request['context'], 'Objects are not stored' );
		$this->assertSame( '92%', $request['values']['source.score'] );
		$this->assertSame( 'Passed', $request['values']['source.grade'], 'Fields the template does not print are kept too' );

		// The source answers differently by the time it is approved.
		$request['context']['src_quiz_title']    = 'Renamed Quiz';
		$request['context']['src_score_display'] = '10%';
		$this->requests[0]                       = (string) wp_json_encode( $request );

		$id = $this->approve();
		$this->assertIsInt( $id );
		$this->assertSame( $want, $this->comparable( $id ) );
		$this->assertCount( 1, $GLOBALS['ppcert_test_mail'] ? array_slice( $GLOBALS['ppcert_test_mail'], 1 ) : [], 'The email goes out on approval' );
	}

	/**
	 * A CSV row's values and an addon's extras survive the wait.
	 *
	 * @return void
	 */
	public function test_approved_csv_row_equals_direct() {
		$args = $this->quiz_args(
			[
				'source_type' => 'manual',
				'source_ref'  => null,
				'row_values'  => [
					'source.score'      => '88%',
					'{{recipient.job}}' => " Nurse\n",
					'bad'               => [ 'x' ],
				],
				'row_extras'  => [
					'print' => [
						'city'   => 'Halifax',
						'object' => new stdClass(),
					],
				],
			]
		);

		$seen = null;
		add_action(
			'ppcert_certificate_issued',
			static function ( $id, $context ) use ( &$seen ) {
				$seen = $context['row_extras'];
			},
			10,
			2
		);

		$want = $this->comparable( ppcert_issue_certificate( $args ) );
		$this->assertSame( '88%', $want['merge_data_json']['source.score'] );
		$this->assertSame( 'Nurse', $want['merge_data_json']['recipient.job'] );
		$this->assertStringContainsString( '92%', $want['title'], 'Row values apply after the name, as the filter did' );
		$this->assertSame( [ 'print' => [ 'city' => 'Halifax' ] ], $seen );

		$this->forget_certificates();
		$seen = null;
		$this->hold_everything();
		ppcert_issue_certificate( $args );
		$this->assertSame( $want, $this->comparable( $this->approve() ) );
		$this->assertSame( [ 'print' => [ 'city' => 'Halifax' ] ], $seen );
	}

	/**
	 * Row values give what Educator's temporary filter gave.
	 *
	 * @return void
	 */
	public function test_row_values_match_the_old_filter() {
		$values = [
			'source.score'      => '88%',
			'certificate.title' => 'Typed name',
			'extra.column'      => 'x',
		];
		$filter = static function ( $merge ) use ( $values ) {
			return array_merge( $merge, $values );
		};

		add_filter( 'ppcert_merge_data', $filter, 100 );
		$old = $this->comparable( ppcert_issue_certificate( $this->quiz_args() ) );
		remove_filter( 'ppcert_merge_data', $filter, 100 );

		$new = $this->comparable(
			ppcert_issue_certificate(
				$this->quiz_args(
					[
						'force'      => true,
						'row_values' => $values,
					]
				)
			)
		);

		$this->assertSame( $old, $new );
	}

	/**
	 * A one-off keeps its person and its ref, so approving twice after an
	 * interruption gives one certificate.
	 *
	 * @return void
	 */
	public function test_approved_one_off() {
		$args = [
			'template_id'  => $this->template_id,
			'recipient_id' => 0,
			'source_type'  => 'one_off',
			'issued_by'    => 1,
			'issued_at'    => '2026-05-01 10:00:00',
			'context'      => [
				'recipient' => [
					'name'  => 'Mary Ann Smith',
					'email' => 'mary@example.test',
				],
			],
		];
		$want = $this->comparable( ppcert_issue_certificate( $args ) );

		$this->forget_certificates();
		$this->hold_everything();
		ppcert_issue_certificate( $args );

		$ref = json_decode( $this->requests[0], true )['source_ref'];
		$id  = $this->approve();
		$got = $this->comparable( $id );

		$this->assertSame( $ref, $got['source_ref'] );
		unset( $want['source_ref'], $got['source_ref'] );
		$this->assertSame( $want, $got );
		$this->assertSame( $id, $this->approve(), 'Run again, it finds the certificate' );
		$this->assertCount( 1, $this->wpdb->rows( 'wp_ppcert_certificates' ) );

		// Without an approval, a caller's ref is still ignored.
		ppcert_tests_reset_hooks();
		$other = ppcert_issue_certificate( array_merge( $args, [ 'source_ref' => $ref ] ) );
		$this->assertNotSame( $id, $other );
	}

	/**
	 * Dates are fixed when earned: a validity added or changed while the
	 * award waited doesn't touch them, "never expires" included.
	 *
	 * @return void
	 */
	public function test_dates_are_fixed_when_earned() {
		$this->hold_everything();
		ppcert_issue_certificate( $this->quiz_args() );

		$this->wpdb->mutate_row(
			PressPrimer_Certificate_Template::table(),
			$this->template_id,
			[
				'settings_json' => (string) wp_json_encode(
					[
						'validity_mode'   => 'period',
						'validity_amount' => 1,
						'validity_unit'   => 'years',
					]
				),
			]
		);
		ppcert_issue_certificate( $this->quiz_args( [ 'source_ref' => '13' ] ) );

		$never = $this->comparable( $this->approve( 0 ) );
		$this->assertNull( $never['expires_at'] );
		$this->assertSame( '2026-05-01 10:00:00', $never['issued_at'] );

		$this->wpdb->mutate_row( PressPrimer_Certificate_Template::table(), $this->template_id, [ 'settings_json' => '{}' ] );
		$this->assertSame( '2027-05-01 10:00:00', $this->comparable( $this->approve( 1 ) )['expires_at'] );

		// For everyone else a null expiry still means "use the template's".
		$this->assertNull( json_decode( $this->requests[0], true )['expires_at'] );
	}

	/**
	 * Being approved skips no other check.
	 *
	 * @return void
	 */
	public function test_approval_still_validates() {
		$this->hold_everything();
		ppcert_issue_certificate( $this->quiz_args() );

		add_filter(
			'ppcert_issue_validation',
			static function () {
				return new WP_Error( 'addon_refused', 'x' );
			}
		);
		$this->assertSame( 'addon_refused', $this->approve()->get_error_code() );

		$this->wpdb->mutate_row( PressPrimer_Certificate_Template::table(), $this->template_id, [ 'status' => 'draft' ] );
		$this->assertSame( 'ppcert_template_not_published', $this->approve()->get_error_code() );
	}

	/**
	 * An open request suppresses a repeat, forced or not, before the hold
	 * point; an existing certificate still wins.
	 *
	 * @return void
	 */
	public function test_open_request_suppresses() {
		$contexts = [];
		add_filter(
			'ppcert_issue_open_request',
			static function ( $open, $context ) use ( &$contexts ) {
				$contexts[] = $context;
				return new WP_Error( 'ppcert_award_held', 'Already waiting' );
			},
			10,
			2
		);
		$this->hold_everything();

		$this->assertTrue( ppcert_is_held( ppcert_issue_certificate( $this->quiz_args() ) ) );
		$this->assertTrue( ppcert_is_held( ppcert_issue_certificate( $this->quiz_args( [ 'force' => true ] ) ) ) );
		$this->assertSame( [], $this->requests, 'No second request is made' );
		$this->assertSame( [ '12' ], $contexts[0]['duplicate_refs'] );
		$this->assertSame( 'source', $contexts[0]['duplicate_scope'] );

		ppcert_tests_reset_hooks();
		$id = ppcert_issue_certificate( $this->quiz_args() );
		add_filter(
			'ppcert_issue_open_request',
			static function () {
				return new WP_Error( 'ppcert_award_held', 'Already waiting' );
			}
		);
		$this->assertSame( $id, ppcert_issue_certificate( $this->quiz_args() ) );
	}

	/**
	 * A credential ID reserved by a waiting award can't be supplied for or
	 * drawn by another, and is free for the award that reserved it.
	 *
	 * @return void
	 */
	public function test_reserved_credential_id() {
		$this->hold_everything();
		$args = $this->quiz_args( [ 'credential_id' => 'ACME-2026-001' ] );
		ppcert_issue_certificate( $args );
		$this->assertSame( 'ACME-2026-001', json_decode( $this->requests[0], true )['credential_id'] );

		$row = $this->wpdb->seed_row(
			'wp_ppcert_approvals',
			[
				'status'        => 'processing',
				'credential_id' => 'ACME2026001',
			]
		);
		$this->assertSame( 1, $row );

		$again = ppcert_issue_certificate( array_merge( $args, [ 'source_ref' => '99' ] ) );
		$this->assertSame( 'ppcert_credential_id_taken', $again->get_error_code() );

		// A numbered ID skips the reserved one.
		ppcert_tests_reset_hooks();
		add_filter(
			'ppcert_credential_id',
			static function ( $candidate, $template, $context, $attempt ) {
				return [
					'id'      => 'ACME202600' . $attempt,
					'display' => 'ACME-2026-00' . $attempt,
				];
			},
			10,
			4
		);
		$other = ppcert_issue_certificate( $this->quiz_args( [ 'source_ref' => '50' ] ) );
		$rows  = array_column( $this->wpdb->rows( 'wp_ppcert_certificates' ), null, 'id' );
		$this->assertSame( 'ACME2026002', $rows[ $other ]['credential_id'] );

		// The award that reserved it gets it.
		$id   = $this->approve();
		$rows = array_column( $this->wpdb->rows( 'wp_ppcert_certificates' ), null, 'id' );
		$this->assertSame( 'ACME2026001', $rows[ $id ]['credential_id'] );
	}

	/**
	 * With no hold filter nothing is captured, and an adapter can't fake
	 * the server-built context keys.
	 *
	 * @return void
	 */
	public function test_context_keys_are_server_built() {
		$seen = null;
		add_action(
			'ppcert_before_issue',
			static function ( $context ) use ( &$seen ) {
				$seen = $context;
			}
		);

		$args            = $this->quiz_args();
		$args['context'] = array_merge(
			$args['context'],
			[
				'approved_request' => 5,
				'row_values'       => [ 'source.score' => '100%' ],
				'source_values'    => [ 'source.score' => '100%' ],
				'row_extras'       => [ 'x' ],
			]
		);

		$row = $this->comparable( ppcert_issue_certificate( $args ) );
		$this->assertSame( 0, $seen['approved_request'] );
		$this->assertSame( [], $seen['row_values'] );
		$this->assertSame( [], $seen['source_values'] );
		$this->assertSame( [], $seen['row_extras'] );
		$this->assertStringContainsString( '92%', $row['title'] );
	}

	/**
	 * The manual award route answers 202, not an error.
	 *
	 * @return void
	 */
	public function test_rest_answers_202() {
		$this->hold_everything();

		$response = ( new PressPrimer_Certificate_REST_Certificates_Controller() )->issue(
			new WP_REST_Request(
				[
					'template_id'  => $this->template_id,
					'recipient_id' => 7,
				]
			)
		);

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 202, $response->get_status() );
		$this->assertSame(
			[
				'held'    => true,
				'message' => 'Waiting for approval',
			],
			$response->get_data()
		);
		$this->assertCount( 1, $this->requests );
	}
}
