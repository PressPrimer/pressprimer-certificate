<?php
/**
 * Certificates REST controller
 *
 * The Certificates admin screen's data layer (Feature 003 TR-002):
 * capability-gated list/detail, manual issuance with the duplicate
 * "Issue anyway" flow, and the recipient picker search.
 *
 * @package PressPrimer_Certificate
 * @subpackage API
 * @since 1.0.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Certificates controller class
 *
 * @since 1.0.0
 */
class PressPrimer_Certificate_REST_Certificates_Controller {

	/**
	 * Recipient picker page size (TR-002)
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const USER_SEARCH_LIMIT = 20;

	/**
	 * Initialize the controller
	 *
	 * @since 1.0.0
	 */
	public function init() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Register routes
	 *
	 * @since 1.0.0
	 */
	public function register_routes() {
		register_rest_route(
			'ppcert/v1',
			'/certificates',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'get_list' ],
					'permission_callback' => [ $this, 'can_view' ],
					'args'                => [
						'template_id'   => [ 'sanitize_callback' => 'absint' ],
						'status'        => [
							'sanitize_callback' => 'sanitize_key',
							'validate_callback' => [ $this, 'validate_status_filter' ],
						],
						'source_type'   => [ 'sanitize_callback' => 'sanitize_key' ],
						'search'        => [ 'sanitize_callback' => 'sanitize_text_field' ],
						'issued_after'  => [
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => [ $this, 'validate_filter_date' ],
						],
						'issued_before' => [
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => [ $this, 'validate_filter_date' ],
						],
						'page'          => [ 'sanitize_callback' => 'absint' ],
						'per_page'      => [ 'sanitize_callback' => 'absint' ],
					],
				],
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'issue' ],
					'permission_callback' => [ $this, 'can_issue' ],
				],
			]
		);

		register_rest_route(
			'ppcert/v1',
			'/certificates/(?P<id>\d+)',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'get_detail' ],
				'permission_callback' => [ $this, 'can_view_detail' ],
			]
		);

		// Public download (Feature 005 FR-004): resolves strictly by full
		// credential ID - the same public-by-URL model as the view page.
		register_rest_route(
			'ppcert/v1',
			'/certificates/(?P<credential_id>[A-Za-z0-9\-]+)/pdf',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'download_pdf' ],
				'permission_callback' => '__return_true',
			]
		);

		register_rest_route(
			'ppcert/v1',
			'/users/search',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'search_users' ],
				'permission_callback' => [ $this, 'can_issue' ],
				'args'                => [
					'search' => [ 'sanitize_callback' => 'sanitize_text_field' ],
				],
			]
		);
	}

	/**
	 * Capability check: list viewing
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function can_view() {
		return current_user_can( PressPrimer_Certificate_Capabilities::CAP_VIEW_CERTIFICATES );
	}

	/**
	 * Capability check: manual issuance + recipient picker
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function can_issue() {
		return current_user_can( PressPrimer_Certificate_Capabilities::CAP_ISSUE_CERTIFICATES );
	}

	/**
	 * Capability check: detail is viewable by staff or the recipient
	 * themselves (TR-002 "capability or own-certificate")
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool
	 */
	public function can_view_detail( $request ) {
		$certificate = PressPrimer_Certificate_Certificate::get( absint( $request->get_param( 'id' ) ) );

		if ( $this->can_view() ) {
			// A scoped viewer (2.0, School members) sees their issuers'
			// certificates and their own issues; an unknown id falls
			// through to the handler's own not-found answer.
			return ! $certificate || PressPrimer_Certificate_Certificate::user_can_access( $certificate, get_current_user_id() );
		}

		return $certificate
			&& get_current_user_id() > 0
			&& (int) $certificate->recipient_id === get_current_user_id();
	}

	/**
	 * GET /certificates - the admin list
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public function get_list( $request ) {
		$issued_after  = (string) $request->get_param( 'issued_after' );
		$issued_before = (string) $request->get_param( 'issued_before' );

		// A reversed range is a caller mistake, not an empty query
		// (Feature 2.0-002 Edge Cases).
		if ( '' !== $issued_after && '' !== $issued_before && $issued_after > $issued_before ) {
			return new WP_Error(
				'ppcert_invalid_date_range',
				__( 'The issued-date range is reversed: the from date is after the to date.', 'pressprimer-certificate' ),
				[ 'status' => 400 ]
			);
		}

		$result = PressPrimer_Certificate_Certificate::query(
			[
				'template_id'   => absint( $request->get_param( 'template_id' ) ),
				'status'        => (string) $request->get_param( 'status' ),
				'source_type'   => (string) $request->get_param( 'source_type' ),
				'search'        => (string) $request->get_param( 'search' ),
				'issued_after'  => $issued_after,
				'issued_before' => $issued_before,
				'page'          => absint( $request->get_param( 'page' ) ),
				'per_page'      => absint( $request->get_param( 'per_page' ) ),
			]
		);

		return new WP_REST_Response(
			[
				'items' => array_map( [ $this, 'prepare_item' ], $result['items'] ),
				'total' => $result['total'],
			],
			200
		);
	}

	/**
	 * Validate a list filter date (Y-m-d, site timezone)
	 *
	 * @since 2.0.0
	 *
	 * @param mixed $value Parameter value.
	 * @return bool
	 */
	public function validate_filter_date( $value ) {
		return is_string( $value ) && ( '' === $value || (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) );
	}

	/**
	 * Validate the status filter enum
	 *
	 * @since 2.0.0
	 *
	 * @param mixed $value Parameter value.
	 * @return bool
	 */
	public function validate_status_filter( $value ) {
		return is_string( $value ) && in_array( $value, [ '', 'issued', 'revoked', 'expired' ], true );
	}

	/**
	 * GET /certificates/{id} - detail
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_detail( $request ) {
		$certificate = PressPrimer_Certificate_Certificate::get( absint( $request->get_param( 'id' ) ) );

		if ( ! $certificate ) {
			return new WP_Error(
				'ppcert_certificate_not_found',
				__( 'Certificate not found.', 'pressprimer-certificate' ),
				[ 'status' => 404 ]
			);
		}

		return new WP_REST_Response( $this->prepare_item( $certificate ), 200 );
	}

	/**
	 * POST /certificates - manual issuance (FR-003)
	 *
	 * Duplicate handling per 003 Edge Cases: without `force`, an
	 * existing certificate for the same recipient + template returns a
	 * 409 carrying the existing credential so the UI can offer "Issue
	 * anyway"; with `force`, the engine bypasses suppression.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function issue( $request ) {
		$template_id  = absint( $request->get_param( 'template_id' ) );
		$recipient_id = absint( $request->get_param( 'recipient_id' ) );
		$force        = (bool) $request->get_param( 'force' );
		$earned_date  = sanitize_text_field( (string) $request->get_param( 'earned_date' ) );

		/**
		 * Filters whether the current user may award from this template.
		 *
		 * The free capability has already passed; addons narrow awarding
		 * per template (School: issuer templates require awarding rights
		 * on that issuer). Applies to every acting-user award path -
		 * manual issue here, Educator bulk award, School retroactive.
		 * Automatic trigger-driven issuance never asks (no acting user).
		 * Return a WP_Error for a refusal message naming the issuer.
		 *
		 * @since 2.0.0
		 *
		 * @param bool|WP_Error $can         Whether awarding is allowed.
		 * @param int           $template_id Template row id.
		 * @param int           $user_id     Acting user id.
		 */
		$can_award = apply_filters( 'ppcert_user_can_issue_from_template', true, $template_id, get_current_user_id() );

		if ( is_wp_error( $can_award ) ) {
			$can_award->add_data( [ 'status' => 403 ] );

			return $can_award;
		}

		if ( true !== $can_award ) {
			return new WP_Error(
				'ppcert_award_denied',
				__( 'You are not allowed to award certificates from this template.', 'pressprimer-certificate' ),
				[ 'status' => 403 ]
			);
		}

		// Earned date (Phase 5B item 6): a Y-m-d site-local date. Today
		// stamps the exact current moment; a backdate stores that date
		// at local noon, converted to UTC (never a future date).
		$issued_at_override = null;

		if ( '' !== $earned_date ) {
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $earned_date ) ) {
				return new WP_Error(
					'ppcert_invalid_earned_date',
					__( 'The earned date must be a valid date.', 'pressprimer-certificate' ),
					[ 'status' => 400 ]
				);
			}

			$today_local = get_date_from_gmt( current_time( 'mysql', true ), 'Y-m-d' );

			if ( $earned_date > $today_local ) {
				return new WP_Error(
					'ppcert_invalid_earned_date',
					__( 'The earned date cannot be in the future.', 'pressprimer-certificate' ),
					[ 'status' => 400 ]
				);
			}

			if ( $earned_date !== $today_local ) {
				$issued_at_override = get_gmt_from_date( $earned_date . ' 12:00:00' );
			}
		}

		// Optional expiry (validity feature): a Y-m-d site-local date,
		// stored as that day's end converted to UTC. Must land after
		// the earned date. Absent, the template's validity policy (or
		// never) applies in the issuance service.
		$expires_date        = sanitize_text_field( (string) $request->get_param( 'expires_date' ) );
		$expires_at_override = null;

		if ( '' !== $expires_date ) {
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $expires_date ) ) {
				return new WP_Error(
					'ppcert_invalid_expires_date',
					__( 'The expiry date must be a valid date.', 'pressprimer-certificate' ),
					[ 'status' => 400 ]
				);
			}

			$earned_for_compare = '' !== $earned_date
				? $earned_date
				: get_date_from_gmt( current_time( 'mysql', true ), 'Y-m-d' );

			if ( $expires_date <= $earned_for_compare ) {
				return new WP_Error(
					'ppcert_invalid_expires_date',
					__( 'The expiry date must be after the earned date.', 'pressprimer-certificate' ),
					[ 'status' => 400 ]
				);
			}

			$expires_at_override = get_gmt_from_date( $expires_date . ' 23:59:59' );
		}

		if ( ! $force ) {
			$existing = PressPrimer_Certificate_Certificate::find_duplicate(
				$recipient_id,
				$template_id,
				'manual',
				null
			);

			if ( $existing ) {
				return new WP_Error(
					'ppcert_duplicate_certificate',
					__( 'This recipient already has a certificate from this template.', 'pressprimer-certificate' ),
					[
						'status'        => 409,
						'existing_id'   => (int) $existing->id,
						'credential_id' => PressPrimer_Certificate_Certificate::display_credential_id( $existing ),
					]
				);
			}
		}

		$issue_args = [
			'template_id'  => $template_id,
			'recipient_id' => $recipient_id,
			'source_type'  => 'manual',
			'source_ref'   => null,
			'issued_by'    => get_current_user_id(),
			'force'        => $force,
		];

		if ( null !== $issued_at_override ) {
			$issue_args['issued_at'] = $issued_at_override;
		}

		if ( null !== $expires_at_override ) {
			$issue_args['expires_at'] = $expires_at_override;
		}

		$result = PressPrimer_Certificate_Issuance_Service::issue( $issue_args );

		// Held for approval (2.2): accepted, but there is no certificate yet.
		if ( PressPrimer_Certificate_Issuance_Service::is_held( $result ) ) {
			return new WP_REST_Response(
				[
					'held'    => true,
					'message' => __( 'Waiting for approval', 'pressprimer-certificate' ),
				],
				202
			);
		}

		if ( is_wp_error( $result ) ) {
			$result->add_data( [ 'status' => 400 ] );

			return $result;
		}

		$certificate = PressPrimer_Certificate_Certificate::get( (int) $result );

		return new WP_REST_Response( $this->prepare_item( $certificate ), 201 );
	}

	/**
	 * GET /certificates/{credential_id}/pdf - public download (005 FR-004)
	 *
	 * Public by URL: the non-guessable credential ID is the access token,
	 * matching the view page's visibility model. Renders from the
	 * immutable snapshot and records a `downloaded` event (anonymous
	 * actor when logged out). Revoked certificates are not served - the
	 * artifact was administratively withdrawn.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_Error|WP_REST_Response On failure (success streams the file and exits).
	 */
	public function download_pdf( $request ) {
		// Per-visitor limit before any work (2.1, Feature 2.1-004 FR-009):
		// the certificate page's bucket, so walking IDs through either
		// surface draws on one allowance.
		if ( ! PressPrimer_Certificate_View_Page::check_rate_limit() ) {
			$response = new WP_REST_Response(
				[
					'code'    => 'ppcert_rate_limited',
					'message' => __( 'Too many requests. Please wait a minute and try again.', 'pressprimer-certificate' ),
					'data'    => [ 'status' => 429 ],
				],
				429
			);
			$response->header( 'Cache-Control', 'no-store' );
			$response->header( 'Retry-After', (string) PressPrimer_Certificate_View_Page::rate_window() );

			return $response;
		}

		$certificate = PressPrimer_Certificate_Certificate::get_by_credential_id(
			(string) $request->get_param( 'credential_id' )
		);

		if ( ! $certificate || ! is_array( $certificate->layout_snapshot ) ) {
			return new WP_Error(
				'ppcert_certificate_not_found',
				__( 'Certificate not found.', 'pressprimer-certificate' ),
				[ 'status' => 404 ]
			);
		}

		if ( 'revoked' === PressPrimer_Certificate_Certificate::effective_status( $certificate ) ) {
			return new WP_Error(
				'ppcert_certificate_revoked',
				__( 'This certificate has been revoked.', 'pressprimer-certificate' ),
				[ 'status' => 410 ]
			);
		}

		$renderer = new PressPrimer_Certificate_PDF_Renderer();
		$pdf_path = $renderer->render_pdf(
			$certificate->layout_snapshot,
			is_array( $certificate->merge_data ) ? $certificate->merge_data : [],
			[
				'context'        => 'download',
				// The certificate and its recipient (2.1, Feature 2.1-007
				// FR-003): ppcert_pdf_generated gets the real id and the
				// metadata matches the emailed copy.
				'certificate_id' => (int) $certificate->id,
				'recipient_name' => PressPrimer_Certificate_Certificate::recipient_name( $certificate ),
				'credential_id'  => (string) $certificate->credential_id,
				// PDF metadata title = the certificate's own name (1.1-006).
				'title'          => PressPrimer_Certificate_Certificate::display_title( $certificate ),
				// An addon render variant (2.1, Feature 2.1-004 FR-005):
				// ?variant=card; unknown variants render the certificate.
				'variant'        => sanitize_key( (string) $request->get_param( 'variant' ) ),
			]
		);

		if ( is_wp_error( $pdf_path ) ) {
			$pdf_path->add_data( [ 'status' => 500 ] );

			return $pdf_path;
		}

		PressPrimer_Certificate_Certificate::record_event(
			(int) $certificate->id,
			'downloaded',
			get_current_user_id() > 0 ? get_current_user_id() : null
		);

		$this->stream_pdf( $pdf_path, PressPrimer_Certificate_Certificate::pdf_filename( $certificate, $renderer->get_last_variant() ) );
	}

	/**
	 * Stream a rendered PDF and exit
	 *
	 * Separated so tests can override streaming; production always exits
	 * here (REST response serialization never sees the binary).
	 *
	 * @since 1.0.0
	 *
	 * @param string $pdf_path Rendered temp file path.
	 * @param string $filename Download filename.
	 */
	protected function stream_pdf( $pdf_path, $filename ) {
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . (string) filesize( $pdf_path ) );

		readfile( $pdf_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming a locally rendered temp file.
		wp_delete_file( $pdf_path );

		exit;
	}

	/**
	 * GET /users/search - the recipient picker (TR-002: LIMIT 20)
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public function search_users( $request ) {
		return new WP_REST_Response( self::user_matches( (string) $request->get_param( 'search' ) ), 200 );
	}

	/**
	 * The recipient picker's matches for a search term
	 *
	 * Users who may list the site's users (`list_users`, administrators)
	 * search every column by fragment and see email addresses. Anyone
	 * else holding the issue capability (School's organization members,
	 * 2026-09-24 review) gets an exact match on email address or
	 * username only, and the email comes back only when it was the
	 * term: the picker still finds the learner they know, but it cannot
	 * browse the user base or learn addresses.
	 *
	 * @since 2.0.0
	 *
	 * @param string $search Search term.
	 * @return array[] Items `[ id, name, email ]` (email '' when withheld).
	 */
	public static function user_matches( $search ) {
		$search = trim( (string) $search );
		$broad  = current_user_can( 'list_users' );

		if ( ! $broad && '' === $search ) {
			return [];
		}

		$users = get_users(
			$broad
				? [
					'search'         => '*' . $search . '*',
					'search_columns' => [ 'user_login', 'user_email', 'user_nicename', 'display_name' ],
					'number'         => self::USER_SEARCH_LIMIT,
				]
				: [
					'search'         => $search,
					'search_columns' => [ 'user_email', 'user_login' ],
					'number'         => self::USER_SEARCH_LIMIT,
				]
		);

		$term  = strtolower( $search );
		$items = [];

		foreach ( (array) $users as $user ) {
			$email = strtolower( (string) $user->user_email );
			$login = strtolower( isset( $user->user_login ) ? (string) $user->user_login : '' );

			if ( ! $broad && $term !== $email && $term !== $login ) {
				continue;
			}

			$items[] = [
				'id'    => (int) $user->ID,
				'name'  => PressPrimer_Certificate_Text::decode( $user->display_name ),
				'email' => $broad || $term === $email ? (string) $user->user_email : '',
			];
		}

		return $items;
	}

	/**
	 * Shape a certificate row for clients
	 *
	 * Snapshots and merge data never serialize into list/detail
	 * responses - they are render-time inputs, not admin data.
	 *
	 * @since 1.0.0
	 *
	 * @param object $certificate Hydrated row.
	 * @return array
	 */
	private function prepare_item( $certificate ) {
		$template = PressPrimer_Certificate_Template::get( (int) $certificate->template_id );

		// One-off certificates (2.1) have no account: the name captured
		// at issue stands in.
		if ( PressPrimer_Certificate_Certificate::is_one_off( $certificate ) ) {
			$recipient_name = PressPrimer_Certificate_Certificate::recipient_name( $certificate );
		} else {
			$recipient      = get_userdata( (int) $certificate->recipient_id );
			$recipient_name = $recipient ? PressPrimer_Certificate_Text::decode( $recipient->display_name ) : __( '(deleted user)', 'pressprimer-certificate' );
		}

		return [
			'id'                => (int) $certificate->id,
			'credential_id'     => PressPrimer_Certificate_Certificate::display_credential_id( $certificate ),
			'recipient'         => [
				'id'   => (int) $certificate->recipient_id,
				'name' => $recipient_name,
			],
			'title'             => PressPrimer_Certificate_Certificate::display_title(
				$certificate,
				$template ? (string) $template->title : __( '(deleted template)', 'pressprimer-certificate' )
			),
			'template'          => [
				'id'    => (int) $certificate->template_id,
				'title' => $template ? (string) $template->title : __( '(deleted template)', 'pressprimer-certificate' ),
			],
			'source_type'       => (string) $certificate->source_type,
			'status'            => PressPrimer_Certificate_Certificate::effective_status( $certificate ),
			// UTC in, localized out (CLAUDE.md Datetime Standard).
			'issued_at'         => (string) $certificate->issued_at,
			'issued_at_display' => PressPrimer_Certificate_Text::format_date(
				$certificate->issued_at,
				get_option( 'date_format' ) . ' ' . get_option( 'time_format' )
			),
		];
	}
}
