<?php
/**
 * Verification REST controller
 *
 * The public credential lookup endpoint.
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
 * Verification REST controller class
 *
 * THE PLUGIN'S HIGHEST-EXPOSURE SURFACE (CODE-STRUCTURE rule 2, Feature
 * 006): public, unauthenticated, and therefore paranoid. Request flow:
 *
 *  1. Rate limit - 429 before any other work (FR-004; cheap by design)
 *  2. Normalize + checksum gate - a malformed credential never reaches
 *     the database, and its response is byte-identical in shape to a
 *     missing one (no oracle distinguishing the two)
 *  3. One prepared, indexed lookup (template title joined - no 2nd query)
 *  4. Authoritative status precedence: revoked > expired > valid
 *  5. ppcert_verification_result filter, then core RE-ASSERTS valid and
 *     status - addons may brand or extend, never weaken
 *  6. verified event: privacy-minimal (no IP, actor null unless logged in)
 *
 * Responses carry Cache-Control: no-store (TR-003 - status can change).
 * The response shape is locked by a snapshot test: exactly valid, status,
 * recipient_name, subject, issuer_name, issued_at (ISO 8601 UTC),
 * expires_at (nullable), and - since 2.0 - display (the branding
 * structure from ppcert_verification_display: logo_url, accent_color,
 * intro, footer, issuer_id; neutral empties with no addons).
 *
 * @since 1.0.0
 */
class PressPrimer_Certificate_REST_Verification_Controller {

	/**
	 * Default lookups allowed per window (override: PPCERT_VERIFY_RATE_LIMIT)
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const DEFAULT_RATE_LIMIT = 30;

	/**
	 * Default rate window in seconds (override: PPCERT_VERIFY_RATE_WINDOW)
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const DEFAULT_RATE_WINDOW = 60;

	/**
	 * Initialize the controller
	 *
	 * @since 1.0.0
	 */
	public function init() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Register the public verification route
	 *
	 * @since 1.0.0
	 */
	public function register_routes() {
		register_rest_route(
			'ppcert/v1',
			'/verify/(?P<credential_id>[A-Za-z0-9\-_.]{1,40})',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'verify' ],
				'permission_callback' => '__return_true', // Public by design (FR-003).
				'args'                => [
					'credential_id' => [
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);
	}

	/**
	 * Handle a verification lookup
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public function verify( $request ) {
		// Step 1: rate limit before ANY other work (FR-004).
		if ( ! self::within_rate_limit() ) {
			$response = new WP_REST_Response(
				[ 'message' => __( 'Too many verification requests. Please wait a minute and try again.', 'pressprimer-certificate' ) ],
				429
			);
			$response->header( 'Cache-Control', 'no-store' );
			$response->header( 'Retry-After', (string) self::rate_window() );

			return $response;
		}

		return $this->respond( self::lookup( (string) $request->get_param( 'credential_id' ) ) );
	}

	/**
	 * The lookup pipeline (FR-003) - shared by the REST route and the
	 * verification page's server-side render (no-JS fallback and direct
	 * links), so exactly one code path resolves credentials
	 *
	 * NOT rate-limited itself: callers gate first (the REST route above;
	 * the page render via check_rate_limit()).
	 *
	 * @since 1.0.0
	 *
	 * @param string $raw Raw credential input.
	 * @return array The locked-shape result array.
	 */
	public static function lookup( $raw ) {
		// Validity gate. A malformed ID cannot exist, so it skips the
		// database and returns the identical not-found shape (the "check
		// for typos" UX runs client-side in the shortcode, never here -
		// no oracle). Core IDs pass on their checksum; since 2.1 a site
		// holding pattern IDs passes any pattern-shaped input to the
		// exact lookup (Credential_ID_Service::is_valid()).
		if ( ! PressPrimer_Certificate_Credential_ID_Service::is_valid( $raw ) ) {
			return self::with_actions( self::with_display( self::not_found_result(), null ), null, 'not_found' );
		}

		// The single prepared, indexed lookup.
		$certificate = PressPrimer_Certificate_Certificate::get_for_verification( $raw );

		if ( ! $certificate ) {
			return self::with_actions( self::with_display( self::not_found_result(), null ), null, 'not_found' );
		}

		// Authoritative status.
		$effective = PressPrimer_Certificate_Certificate::effective_status( $certificate );
		$status    = 'issued' === $effective ? 'valid' : $effective;
		$valid     = 'valid' === $status;

		$result = [
			'valid'          => $valid,
			'status'         => $status,
			'recipient_name' => self::snapshot_recipient_name( $certificate ),
			'subject'        => PressPrimer_Certificate_Certificate::display_title( $certificate ),
			'issuer_name'    => self::snapshot_issuer_name( $certificate ),
			'issued_at'      => self::to_iso8601( (string) $certificate->issued_at ),
			'expires_at'     => ! empty( $certificate->expires_at ) ? self::to_iso8601( (string) $certificate->expires_at ) : null,
		];

		// Brand/extend filter with post-filter re-assertion - addons can
		// never weaken the verdict.
		/** This filter is documented in docs/architecture/HOOKS.md */
		$filtered = apply_filters( 'ppcert_verification_result', $result, $certificate );

		if ( ! is_array( $filtered ) ) {
			$filtered = $result;
		}

		$filtered['valid']  = $valid;
		$filtered['status'] = $status;

		// Branding display structure (2.0, Feature 2.0-006 FR-003):
		// assembled and filtered on this single path so REST and the
		// no-JS page always agree. Neutral defaults in free.
		$filtered = self::with_display( $filtered, $certificate );

		// Action links (2.0, Feature 2.0-009): appended AFTER the verdict
		// re-assertion so no filter can attach a download to a revoked
		// result; both render paths draw from this one array.
		$filtered = self::with_actions( $filtered, $certificate, $status );

		// Privacy-minimal verified event (no IP, no user agent; actor
		// only when a logged-in user performed the lookup). Site admins
		// never record: browsers preload the verify links that admin
		// screens list, writing phantom verifications while an admin
		// merely browses (observed 2026-07-24). Teacher and public
		// checks always count.
		$actor   = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		$counted = ! current_user_can( 'manage_options' );

		if ( $counted ) {
			PressPrimer_Certificate_Certificate::record_event(
				(int) $certificate->id,
				'verified',
				$actor > 0 ? $actor : null
			);
		}

		// Every successful lookup is subscribable (2.0, FR-006):
		// Enterprise's audit logging hooks here. Fires for every resolved
		// certificate regardless of status - a revoked-certificate check
		// is exactly what an auditor wants to see. `counted` says whether
		// a verified event row was recorded (admin lookups are excluded
		// from the stats by the preload rule above; subscribers get the
		// context and decide for themselves).
		/** This action is documented in docs/architecture/HOOKS.md */
		do_action(
			'ppcert_certificate_verified',
			$certificate,
			[
				'status'   => $status,
				'valid'    => $valid,
				'actor_id' => $actor > 0 ? $actor : null,
				'counted'  => $counted,
			]
		);

		return $filtered;
	}

	/**
	 * Attach the action links to a lookup result
	 *
	 * Free supplies one entry, `download` (the public PDF route), for
	 * valid and expired results. Revoked and not-found results carry an
	 * empty list and the filter does not run for them - the PDF route
	 * returns 410 for revoked certificates and the page must never offer
	 * what the route refuses. Entries use the house action shape
	 * (label, url, class, new_tab); malformed entries drop.
	 *
	 * @since 2.0.0
	 *
	 * @param array       $result      Lookup result (post re-assertion).
	 * @param object|null $certificate Resolved certificate, or null.
	 * @param string      $status      Effective status.
	 * @return array The result with `actions` attached.
	 */
	private static function with_actions( array $result, $certificate, $status ) {
		$result['actions'] = self::build_actions( $certificate, $status );

		return $result;
	}

	/**
	 * Build the filtered action list for a resolved certificate
	 *
	 * @since 2.0.0
	 *
	 * @param object|null $certificate Resolved certificate, or null.
	 * @param string      $status      Effective status.
	 * @return array List of [ label, url, class, new_tab ] entries.
	 */
	public static function build_actions( $certificate, $status ) {
		if ( ! $certificate || ! in_array( $status, [ 'valid', 'expired' ], true ) ) {
			return [];
		}

		$actions = [
			'download' => [
				'label'   => __( 'Download PDF', 'pressprimer-certificate' ),
				'url'     => PressPrimer_Certificate_View_Page::pdf_url(
					(string) $certificate->credential_id,
					isset( $certificate->credential_display ) ? (string) $certificate->credential_display : ''
				),
				'class'   => 'ppcert-button-primary',
				'new_tab' => false,
			],
		];

		/**
		 * Filters the verification result's action links (2.0, Feature
		 * 2.0-009). Same entry shape and escaping rules as
		 * ppcert_view_page_actions and ppcert_my_certificates_row_actions;
		 * runs only for valid and expired results - revoked and not-found
		 * results never carry actions.
		 *
		 * @since 2.0.0
		 *
		 * @param array  $actions     Map of action id => link definition.
		 * @param object $certificate Resolved certificate row.
		 * @param string $status      Effective status (valid|expired).
		 */
		$actions = apply_filters( 'ppcert_verification_actions', $actions, $certificate, $status );

		$clean = [];

		foreach ( is_array( $actions ) ? $actions : [] as $action ) {
			if ( ! is_array( $action ) || empty( $action['label'] ) || empty( $action['url'] ) ) {
				continue;
			}

			$clean[] = [
				'label'   => sanitize_text_field( (string) $action['label'] ),
				'url'     => esc_url_raw( (string) $action['url'] ),
				'class'   => sanitize_text_field( isset( $action['class'] ) ? (string) $action['class'] : '' ),
				'new_tab' => ! empty( $action['new_tab'] ),
			];
		}

		return $clean;
	}

	/**
	 * Assemble, filter, and re-sanitize the branding display structure
	 *
	 * The ppcert_verification_display extension point (2.0, Feature
	 * 2.0-006 FR-003): free supplies neutral defaults; Educator fills
	 * site-level branding; School overrides per issuer at a later
	 * priority using the issuer context. Filters supply DATA, never
	 * markup - values are sanitized here at the data level and escaped
	 * again by every renderer. accent_color travels as data for branding
	 * consumers to render (free's output does not paint with it);
	 * issuer_id is context, re-asserted after the filter.
	 *
	 * @since 2.0.0
	 *
	 * @param array       $result      Lookup result (post re-assertion).
	 * @param object|null $certificate Resolved certificate, or null for
	 *                                 not-found results (site-level
	 *                                 branding still applies).
	 * @return array The result with its display structure attached.
	 */
	private static function with_display( array $result, $certificate ) {
		$issuer_id = $certificate && ! empty( $certificate->issuer_id ) ? (int) $certificate->issuer_id : 0;

		$defaults = [
			'logo_url'     => '',
			'accent_color' => '',
			'intro'        => '',
			'footer'       => '',
			'issuer_id'    => $issuer_id,
		];

		/** This filter is documented in docs/architecture/HOOKS.md */
		$display = apply_filters( 'ppcert_verification_display', $defaults, $certificate, $result );

		if ( ! is_array( $display ) ) {
			$display = $defaults;
		}

		$accent = isset( $display['accent_color'] ) ? sanitize_hex_color( (string) $display['accent_color'] ) : '';

		$result['display'] = [
			'logo_url'     => isset( $display['logo_url'] ) ? esc_url_raw( (string) $display['logo_url'] ) : '',
			'accent_color' => is_string( $accent ) ? $accent : '',
			'intro'        => isset( $display['intro'] ) ? sanitize_text_field( (string) $display['intro'] ) : '',
			'footer'       => isset( $display['footer'] ) ? sanitize_text_field( (string) $display['footer'] ) : '',
			'issuer_id'    => $issuer_id,
		];

		return $result;
	}

	/**
	 * Public rate-limit check for non-REST callers (the page's
	 * server-side render path)
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when the request is within the limit.
	 */
	public static function check_rate_limit() {
		return self::within_rate_limit();
	}

	/**
	 * The not-found result - byte-identical shape to a found result
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	private static function not_found_result() {
		return [
			'valid'          => false,
			'status'         => 'not_found',
			'recipient_name' => '',
			'subject'        => '',
			'issuer_name'    => '',
			'issued_at'      => null,
			'expires_at'     => null,
		];
	}

	/**
	 * Build the response with the mandatory cache header
	 *
	 * @since 1.0.0
	 *
	 * @param array $data Response payload.
	 * @return WP_REST_Response
	 */
	private function respond( $data ) {
		$response = new WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Rate limit check: salted-hash keyed transient counter (FR-004)
	 *
	 * The raw IP is never stored - the key is wp_hash( ip . wp_salt() ).
	 * Limits are constants-configurable.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when the request is within the limit.
	 */
	private static function within_rate_limit() {
		$limit = defined( 'PPCERT_VERIFY_RATE_LIMIT' ) ? (int) PPCERT_VERIFY_RATE_LIMIT : self::DEFAULT_RATE_LIMIT;

		// Same key, limit, and window as the 1.0 inline implementation;
		// the counter itself moved to the shared utility in 2.0.
		return PressPrimer_Certificate_Rate_Limiter::allow(
			PressPrimer_Certificate_Rate_Limiter::client_key( 'verify' ),
			$limit,
			self::rate_window()
		);
	}

	/**
	 * The configured rate window in seconds
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	private static function rate_window() {
		return defined( 'PPCERT_VERIFY_RATE_WINDOW' ) ? (int) PPCERT_VERIFY_RATE_WINDOW : self::DEFAULT_RATE_WINDOW;
	}

	/**
	 * Recipient name from the issuance snapshot
	 *
	 * The snapshotted name displays even if the WP user was later deleted
	 * (Feature 003 Edge Cases); a live lookup is only the fallback for
	 * templates that carried no name token.
	 *
	 * @since 1.0.0
	 *
	 * @param object $certificate Certificate row.
	 * @return string
	 */
	private static function snapshot_recipient_name( $certificate ) {
		$merge = is_array( $certificate->merge_data ) ? $certificate->merge_data : [];

		foreach ( [ 'recipient.full_name', 'recipient.display_name' ] as $token ) {
			if ( isset( $merge[ $token ] ) && '' !== (string) $merge[ $token ] ) {
				return (string) $merge[ $token ];
			}
		}

		$user = get_userdata( (int) $certificate->recipient_id );

		return $user ? PressPrimer_Certificate_Text::decode( $user->display_name ) : '';
	}

	/**
	 * Issuer name from the snapshot, site name fallback (1.0 semantics)
	 *
	 * @since 1.0.0
	 *
	 * @param object $certificate Certificate row.
	 * @return string
	 */
	private static function snapshot_issuer_name( $certificate ) {
		$merge = is_array( $certificate->merge_data ) ? $certificate->merge_data : [];

		if ( isset( $merge['certificate.issuer_name'] ) && '' !== (string) $merge['certificate.issuer_name'] ) {
			return (string) $merge['certificate.issuer_name'];
		}

		return PressPrimer_Certificate_Text::site_name();
	}

	/**
	 * Convert a stored UTC datetime to ISO 8601 (TR-001)
	 *
	 * Stored values are UTC by the datetime standard; never mysql2date.
	 *
	 * @since 1.0.0
	 *
	 * @param string $datetime UTC datetime (Y-m-d H:i:s).
	 * @return string|null ISO 8601 UTC (Y-m-d\TH:i:sZ), or null when empty.
	 */
	private static function to_iso8601( $datetime ) {
		if ( '' === $datetime ) {
			return null;
		}

		return str_replace( ' ', 'T', $datetime ) . 'Z';
	}
}
