<?php
/**
 * Templates REST controller
 *
 * Designer-facing template routes under ppcert/v1.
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
 * Templates REST controller class
 *
 * Prompt 3.1 scope: list, create (from starter or blank), and load.
 * Save (PUT with the validator-rebuilt response), preview, and trash
 * arrive in Prompt 3.6 (Feature 001 TR-003).
 *
 * Every route requires ppcert_manage_templates (+ the REST nonce via
 * cookie auth). Inbound layouts pass through the PHP validator - the
 * only class that sanitizes layout documents.
 *
 * @since 1.0.0
 */
class PressPrimer_Certificate_REST_Templates_Controller {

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
			'/templates',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'list_templates' ],
					'permission_callback' => [ $this, 'can_manage' ],
				],
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'create_template' ],
					'permission_callback' => [ $this, 'can_manage' ],
					'args'                => [
						'starter' => [
							'sanitize_callback' => 'sanitize_key',
						],
						'title'   => [
							'sanitize_callback' => 'sanitize_text_field',
						],
					],
				],
			]
		);

		register_rest_route(
			'ppcert/v1',
			'/templates/(?P<id>\d+)',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'get_template' ],
					'permission_callback' => [ $this, 'can_manage_template' ],
				],
				[
					'methods'             => 'PUT',
					'callback'            => [ $this, 'update_template' ],
					'permission_callback' => [ $this, 'can_manage_template' ],
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ $this, 'trash_template' ],
					'permission_callback' => [ $this, 'can_manage_template' ],
				],
			]
		);

		register_rest_route(
			'ppcert/v1',
			'/templates/(?P<id>\d+)/preview',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'preview_template' ],
				'permission_callback' => [ $this, 'can_preview_template' ],
			]
		);

		// Test email (2.0, Feature 2.0-003 TR-001): capability-gated to
		// the template-edit capability; the REST cookie auth's X-WP-Nonce
		// is the nonce. The recipient is ALWAYS the current user -
		// derived server-side, never from request input.
		register_rest_route(
			'ppcert/v1',
			'/templates/(?P<id>\d+)/test-email',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'send_test_email' ],
				'permission_callback' => [ $this, 'can_manage_template' ],
			]
		);
	}

	/**
	 * Permission for the preview route
	 *
	 * Template managers preview anything; since 2.1 a user who may issue
	 * from the template previews its saved design with merge overrides.
	 *
	 * @since 2.1.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool
	 */
	public function can_preview_template( $request ) {
		if ( $this->can_manage_template( $request ) ) {
			return true;
		}

		// Previewing the SAVED design with typed values is part of
		// issuing (2.1, Feature 2.1-004 FR-008: Educator's one-off form),
		// so anyone who may issue from the template may do it. Unsaved
		// layouts and unpublished templates stay with template managers.
		if ( null !== $request->get_param( 'layout' )
			|| ! current_user_can( PressPrimer_Certificate_Capabilities::CAP_ISSUE_CERTIFICATES ) ) {
			return false;
		}

		$template = PressPrimer_Certificate_Template::get( absint( $request->get_param( 'id' ) ) );

		if ( ! $template || 'published' !== $template->status ) {
			return false;
		}

		/** This filter is documented in includes/api/class-ppcert-rest-certificates-controller.php */
		return true === apply_filters(
			'ppcert_user_can_issue_from_template',
			true,
			absint( $request->get_param( 'id' ) ),
			get_current_user_id()
		);
	}

	/**
	 * Capability check for one template's routes (designer open, save,
	 * trash, preview, test email)
	 *
	 * The capability gate plus the addon layer: School scopes template
	 * management to issuer members through the filter (2.0 contract).
	 *
	 * @since 2.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool
	 */
	public function can_manage_template( $request ) {
		if ( ! $this->can_manage() ) {
			return false;
		}

		/**
		 * Filters whether the current user may manage one template.
		 *
		 * The free capability has already passed; addons narrow access
		 * per template (School: issuer members manage only their
		 * issuer's templates; site templates stay capability-gated).
		 *
		 * @since 2.0.0
		 *
		 * @param bool $can         Whether management is allowed.
		 * @param int  $template_id Template row id.
		 * @param int  $user_id     Current user id.
		 */
		return (bool) apply_filters(
			'ppcert_user_can_edit_template',
			true,
			absint( $request->get_param( 'id' ) ),
			get_current_user_id()
		);
	}

	/**
	 * Test emails allowed per user per window (TR-003: invisible in
	 * normal use, a wall for a leaked nonce used as a mail cannon)
	 *
	 * @since 2.0.0
	 * @var int
	 */
	const TEST_EMAIL_RATE_LIMIT = 5;

	/**
	 * Test email rate window in seconds
	 *
	 * @since 2.0.0
	 * @var int
	 */
	const TEST_EMAIL_RATE_WINDOW = 60;

	/**
	 * POST /templates/{id}/test-email - send the current user this
	 * template's award email with sample values (2.0, Feature 2.0-003)
	 *
	 * @since 2.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_test_email( $request ) {
		$template = PressPrimer_Certificate_Template::get( absint( $request->get_param( 'id' ) ) );

		if ( ! $template ) {
			return new WP_Error(
				'ppcert_template_not_found',
				__( 'Template not found.', 'pressprimer-certificate' ),
				[ 'status' => 404 ]
			);
		}

		if ( ! PressPrimer_Certificate_Rate_Limiter::allow(
			'ppcert_testmail_' . get_current_user_id(),
			self::TEST_EMAIL_RATE_LIMIT,
			self::TEST_EMAIL_RATE_WINDOW
		) ) {
			return new WP_Error(
				'ppcert_test_email_throttled',
				__( 'Too many test emails. Please wait a minute and try again.', 'pressprimer-certificate' ),
				[ 'status' => 429 ]
			);
		}

		$result = PressPrimer_Certificate_Email_Service::send_test( $template );

		if ( is_wp_error( $result ) ) {
			$result->add_data( [ 'status' => 500 ] );

			return $result;
		}

		$user = wp_get_current_user();

		return new WP_REST_Response(
			[
				'success' => true,
				'message' => sprintf(
					/* translators: %s: the address the test was sent to */
					__( 'Test email sent to %s.', 'pressprimer-certificate' ),
					(string) $user->user_email
				),
			],
			200
		);
	}

	/**
	 * Capability check for every templates route
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function can_manage() {
		return current_user_can( PressPrimer_Certificate_Capabilities::CAP_MANAGE_TEMPLATES );
	}

	/**
	 * GET /templates - list for the admin (no layout payloads)
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public function list_templates( $request ) {
		$items = [];

		foreach ( PressPrimer_Certificate_Template::get_all() as $row ) {
			$items[] = self::summary( $row );
		}

		/**
		 * Filters the REST template list items.
		 *
		 * The addon scoping surface (2.0, School contract): School
		 * removes other issuers' templates from member views here, so
		 * every picker fed by this route matches the admin list's scope.
		 *
		 * @since 2.0.0
		 *
		 * @param array $items   Template summaries.
		 * @param int   $user_id Current user id.
		 */
		$items = apply_filters( 'ppcert_rest_template_summaries', $items, get_current_user_id() );

		return new WP_REST_Response( array_values( $items ), 200 );
	}

	/**
	 * POST /templates - create from a starter or blank (FR-001)
	 *
	 * Clones the starter's layout into a new row (is_starter = 0) and
	 * returns the full template so the designer opens immediately.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_template( $request ) {
		$starter_slug = (string) $request->get_param( 'starter' );
		$title        = (string) $request->get_param( 'title' );

		if ( '' !== $starter_slug ) {
			$starters = PressPrimer_Certificate_Template::get_starters();

			if ( ! isset( $starters[ $starter_slug ] ) ) {
				return new WP_Error(
					'ppcert_unknown_starter',
					__( 'Unknown starter template.', 'pressprimer-certificate' ),
					[ 'status' => 400 ]
				);
			}

			$layout = $starters[ $starter_slug ]['layout'];

			// Brand the clone: the Appearance color selections substitute
			// the starter's role-mapped colors (shapes take primary/accent,
			// text and QR ink take the text color), and the default
			// signature/logo fill the starter's image slots.
			$layout = PressPrimer_Certificate_Appearance_Service::apply_brand_colors(
				$layout,
				$starters[ $starter_slug ]['color_roles']
			);
			$layout = PressPrimer_Certificate_Appearance_Service::apply_image_slots(
				$layout,
				$starters[ $starter_slug ]['image_slots']
			);

			if ( '' === $title ) {
				$title = $starters[ $starter_slug ]['label'];
			}
		} else {
			$layout = self::blank_layout();

			if ( '' === $title ) {
				$title = __( 'Untitled Certificate', 'pressprimer-certificate' );
			}
		}

		// Layout documents only enter storage validator-clean.
		$clean = PressPrimer_Certificate_Layout_Validator::validate( $layout );

		if ( is_wp_error( $clean ) ) {
			$clean->add_data( [ 'status' => 500 ] );
			return $clean;
		}

		// A starter's default display-name pattern rides into the clone's
		// settings (2.0, Feature 2.0-001 FR-002).
		$settings = [];

		if ( '' !== $starter_slug && '' !== (string) $starters[ $starter_slug ]['certificate_name'] ) {
			$settings['certificate_name'] = (string) $starters[ $starter_slug ]['certificate_name'];
		}

		$template_id = PressPrimer_Certificate_Template::create(
			[
				'title'     => $title,
				'layout'    => $clean,
				'author_id' => get_current_user_id(),
				'status'    => 'draft',
				'settings'  => $settings,
			]
		);

		if ( is_wp_error( $template_id ) ) {
			$template_id->add_data( [ 'status' => 500 ] );
			return $template_id;
		}

		$row = PressPrimer_Certificate_Template::get( $template_id );

		return new WP_REST_Response( self::full( $row ), 201 );
	}

	/**
	 * GET /templates/{id} - load for the designer
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_template( $request ) {
		$row = PressPrimer_Certificate_Template::get( absint( $request->get_param( 'id' ) ) );

		if ( ! $row ) {
			return new WP_Error(
				'ppcert_template_not_found',
				__( 'Template not found.', 'pressprimer-certificate' ),
				[ 'status' => 404 ]
			);
		}

		return new WP_REST_Response( self::full( $row ), 200 );
	}

	/**
	 * PUT /templates/{id} - save layout / title / status (FR-007)
	 *
	 * The submitted layout runs through the validator; the response
	 * carries the REBUILT document and the client adopts it verbatim -
	 * whatever the client sent, storage and canvas end up identical to
	 * the validator's output. An expected_updated_at mismatch returns
	 * 409 so the designer can warn before overwriting another session's
	 * work (force=true overrides).
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_template( $request ) {
		$row = PressPrimer_Certificate_Template::get( absint( $request->get_param( 'id' ) ) );

		if ( ! $row ) {
			return new WP_Error(
				'ppcert_template_not_found',
				__( 'Template not found.', 'pressprimer-certificate' ),
				[ 'status' => 404 ]
			);
		}

		// Conflict gate before any mutation.
		$expected = (string) $request->get_param( 'expected_updated_at' );
		$current  = str_replace( ' ', 'T', (string) $row->updated_at ) . 'Z';

		if ( '' !== $expected && $expected !== $current && ! $request->get_param( 'force' ) ) {
			return new WP_Error(
				'ppcert_template_conflict',
				__( 'This template was changed elsewhere since you opened it.', 'pressprimer-certificate' ),
				[
					'status'     => 409,
					'updated_at' => $current,
				]
			);
		}

		$args = [];

		$raw_layout = $request->get_param( 'layout' );

		if ( null !== $raw_layout ) {
			if ( ! is_array( $raw_layout ) ) {
				return new WP_Error(
					'ppcert_invalid_layout',
					__( 'The layout document must be an object.', 'pressprimer-certificate' ),
					[ 'status' => 400 ]
				);
			}

			// The single sanitization path for layout documents: every
			// submitted field is rebuilt against the schema. The saved
			// page rides along so a custom-size template still saves
			// when custom sizes are off (Feature 2.1-004 FR-002).
			$clean = PressPrimer_Certificate_Layout_Validator::validate( $raw_layout, self::validation_context( $row ) );

			if ( is_wp_error( $clean ) ) {
				$clean->add_data( [ 'status' => 400 ] );
				return $clean;
			}

			$args['layout'] = $clean;
		}

		$title = $request->get_param( 'title' );
		if ( null !== $title ) {
			$args['title'] = (string) $title;
		}

		$status = $request->get_param( 'status' );
		if ( null !== $status ) {
			if ( ! in_array( $status, [ 'draft', 'published', 'archived' ], true ) ) {
				return new WP_Error(
					'ppcert_invalid_status',
					__( 'Status must be draft, published, or archived.', 'pressprimer-certificate' ),
					[ 'status' => 400 ]
				);
			}

			$args['status'] = $status;
		}

		$settings = $request->get_param( 'settings' );
		if ( null !== $settings ) {
			if ( ! is_array( $settings ) ) {
				return new WP_Error(
					'ppcert_invalid_settings',
					__( 'Template settings must be an object.', 'pressprimer-certificate' ),
					[ 'status' => 400 ]
				);
			}

			/**
			 * Filters whether the submitted settings may be saved.
			 *
			 * The addon validation surface (2.0, School contract):
			 * cross-record rules a per-field sanitizer cannot express
			 * (e.g. School's unique program slugs) veto the save here
			 * with a WP_Error carrying the friendly message.
			 *
			 * @since 2.0.0
			 *
			 * @param bool|WP_Error $valid       Whether the settings may save.
			 * @param array         $settings    Raw submitted settings.
			 * @param int           $template_id Template row id.
			 */
			$valid = apply_filters( 'ppcert_template_settings_validation', true, $settings, (int) $row->id );

			if ( is_wp_error( $valid ) ) {
				$valid->add_data( [ 'status' => 400 ] );

				return $valid;
			}

			// Sanitized field by field in the model (validity_months).
			$args['settings'] = $settings;
		}

		// Issuer assignment (2.0, School contract): 0 clears back to a
		// site template. Existing certificates keep their issue-time
		// stamp regardless.
		$issuer_id = $request->get_param( 'issuer_id' );
		if ( null !== $issuer_id ) {
			$issuer_id = absint( $issuer_id );

			/**
			 * Filters whether the current user may assign this template
			 * to this issuer.
			 *
			 * School enforces its assignment rules here (admins and the
			 * target issuer's owners). Return a WP_Error for a named
			 * refusal message.
			 *
			 * @since 2.0.0
			 *
			 * @param bool|WP_Error $allowed     Whether assignment is allowed.
			 * @param int           $issuer_id   Target issuer id (0 = site template).
			 * @param int           $template_id Template row id.
			 * @param int           $user_id     Current user id.
			 */
			$allowed = apply_filters( 'ppcert_template_issuer_assignment_allowed', true, $issuer_id, (int) $row->id, get_current_user_id() );

			if ( is_wp_error( $allowed ) ) {
				$allowed->add_data( [ 'status' => 403 ] );

				return $allowed;
			}

			if ( true !== $allowed ) {
				return new WP_Error(
					'ppcert_issuer_assignment_denied',
					__( 'You are not allowed to assign this template to that issuer.', 'pressprimer-certificate' ),
					[ 'status' => 403 ]
				);
			}

			$args['issuer_id'] = $issuer_id;
		}

		$updated = PressPrimer_Certificate_Template::update( (int) $row->id, $args );

		if ( is_wp_error( $updated ) ) {
			$updated->add_data( [ 'status' => 500 ] );
			return $updated;
		}

		$previous_issuer = ! empty( $row->issuer_id ) ? (int) $row->issuer_id : 0;
		$current_issuer  = ! empty( $updated->issuer_id ) ? (int) $updated->issuer_id : 0;

		if ( array_key_exists( 'issuer_id', $args ) && $previous_issuer !== $current_issuer ) {
			/**
			 * Fires when a template's issuer assignment changes.
			 *
			 * Already-issued certificates keep their issue-time stamp;
			 * this is about future issues (School relays it to its own
			 * hook surface).
			 *
			 * @since 2.0.0
			 *
			 * @param int $template_id Template row id.
			 * @param int $issuer_id   New issuer id (0 = site template).
			 * @param int $previous    Previous issuer id (0 = site template).
			 */
			do_action( 'ppcert_template_issuer_changed', (int) $row->id, $current_issuer, $previous_issuer );
		}

		/**
		 * Fires after a template saves through the REST update path.
		 *
		 * Addons react to committed changes here (e.g. School records a
		 * program-slug change for its 301 map) with both the previous
		 * and the updated hydrated rows in hand.
		 *
		 * @since 2.0.0
		 *
		 * @param int    $template_id Template row id.
		 * @param object $updated     The updated, hydrated row.
		 * @param object $previous    The row as it was before this save.
		 */
		do_action( 'ppcert_template_updated', (int) $row->id, $updated, $row );

		return new WP_REST_Response( self::full( $updated ), 200 );
	}

	/**
	 * DELETE /templates/{id} - move to trash (soft delete)
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function trash_template( $request ) {
		$result = PressPrimer_Certificate_Template::trash( absint( $request->get_param( 'id' ) ) );

		if ( is_wp_error( $result ) ) {
			$result->add_data( [ 'status' => 404 ] );
			return $result;
		}

		return new WP_REST_Response( [ 'trashed' => true ], 200 );
	}

	/**
	 * POST /templates/{id}/preview - sample-data PDF (FR-007)
	 *
	 * Renders the submitted layout (or the saved one) with registry
	 * sample values through the same pipeline issuance uses - no
	 * separate preview renderer. Returns a short-lived URL.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview_template( $request ) {
		$row = PressPrimer_Certificate_Template::get( absint( $request->get_param( 'id' ) ) );

		if ( ! $row ) {
			return new WP_Error(
				'ppcert_template_not_found',
				__( 'Template not found.', 'pressprimer-certificate' ),
				[ 'status' => 404 ]
			);
		}

		$raw_layout = $request->get_param( 'layout' );
		$layout     = is_array( $raw_layout ) ? $raw_layout : $row->layout;

		$clean = PressPrimer_Certificate_Layout_Validator::validate( (array) $layout, self::validation_context( $row ) );

		if ( is_wp_error( $clean ) ) {
			$clean->add_data( [ 'status' => 400 ] );
			return $clean;
		}

		$overrides = $request->get_param( 'merge_overrides' );
		$dates     = self::preview_dates( $request->get_param( 'issue_context' ) );

		if ( is_wp_error( $dates ) ) {
			return $dates;
		}

		if ( null !== $dates ) {
			$fields     = PressPrimer_Certificate_Merge_Field_Registry::get_fields( 'designer' );
			$merge_data = PressPrimer_Certificate_Issuance_Service::preview_values(
				$row,
				$clean,
				PressPrimer_Certificate_Issuance_Service::clean_merge_overrides( $row, $overrides ),
				$dates['issued_at'],
				$dates['expires_at'],
				isset( $fields['certificate.credential_id'] ) ? (string) $fields['certificate.credential_id']['sample'] : ''
			);
		} else {
			$merge_data = self::preview_merge_data(
				$row,
				$overrides,
				// The designer's own preview names custom fields; a preview
				// of typed values never does.
				null === $overrides ? $clean : []
			);
		}

		$sample_credential = isset( $merge_data['certificate.credential_id'] )
			? preg_replace( '/[^A-Z0-9]/', '', strtoupper( $merge_data['certificate.credential_id'] ) )
			: 'SAMPLE000000';

		$renderer = new PressPrimer_Certificate_PDF_Renderer();
		$path     = $renderer->render_pdf(
			$clean,
			$merge_data,
			[
				'context'        => 'preview',
				'credential_id'  => $sample_credential,
				'certificate_id' => 0,
				'title'          => (string) $row->title,
			]
		);

		if ( is_wp_error( $path ) ) {
			$path->add_data( [ 'status' => 500 ] );
			return $path;
		}

		$stored = self::store_preview( $path, (int) $row->id );

		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		// The renderer's per-element warnings ride along (Feature 2.0-010
		// FR-004) so the designer can say what the PDF skipped; the
		// preview opens in a new tab, so the skip is otherwise invisible.
		$stored['warnings'] = $renderer->get_last_render_warnings();

		return new WP_REST_Response( $stored, 200 );
	}

	/**
	 * The dates of a preview that shows what issuing would produce (2.2,
	 * Feature 2.2-003)
	 *
	 * `issue_context` is { issued_at, expires_at }, both optional: a site
	 * date (Y-m-d) or a UTC datetime (Y-m-d H:i:s). Site dates become the
	 * same moments the Issue form stores: now for today, noon for another
	 * day, and the end of the day for an expiry.
	 *
	 * @since 2.2.0
	 *
	 * @param mixed $raw The issue_context parameter.
	 * @return array|null|WP_Error { issued_at, expires_at } in UTC, null
	 *                             where not given; null without a context.
	 */
	private static function preview_dates( $raw ) {
		if ( null === $raw ) {
			return null;
		}

		$invalid = new WP_Error(
			'ppcert_invalid_issue_context',
			__( 'The preview dates must be valid dates.', 'pressprimer-certificate' ),
			[ 'status' => 400 ]
		);

		if ( ! is_array( $raw ) ) {
			return $invalid;
		}

		$dates = [];

		foreach ( [
			'issued_at'  => '12:00:00',
			'expires_at' => '23:59:59',
		] as $key => $time ) {
			$value         = isset( $raw[ $key ] ) ? $raw[ $key ] : '';
			$dates[ $key ] = null;

			if ( '' === $value ) {
				continue;
			}

			if ( ! is_string( $value )
				|| ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})( ([01]\d|2[0-3]):[0-5]\d:[0-5]\d)?$/D', $value, $parts )
				|| ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
				return $invalid;
			}

			if ( isset( $parts[4] ) ) {
				$dates[ $key ] = $value;
			} elseif ( 'issued_at' !== $key || get_date_from_gmt( current_time( 'mysql', true ), 'Y-m-d' ) !== $value ) {
				$dates[ $key ] = get_gmt_from_date( $value . ' ' . $time );
			}
		}

		return $dates;
	}

	/**
	 * The merge map a template preview renders with
	 *
	 * Registry samples (FR-004: the designer never hard-codes samples),
	 * then typed values over them (2.1, Feature 2.1-004 FR-008: the
	 * one-off form previews what it will issue; same allowlist and
	 * sanitizing as issue()), then the certificate's name from the
	 * template's pattern, exactly as the canvas shows it (1.1-006).
	 *
	 * @since 2.1.0
	 *
	 * @param object $row       Template row (hydrated).
	 * @param mixed  $overrides Raw merge_overrides input.
	 * @param array  $layout    Layout whose custom fields show their name,
	 *                          [Job Title] (2.2); empty leaves them blank.
	 * @return array<string,string>
	 */
	public static function preview_merge_data( $row, $overrides = [], array $layout = [] ) {
		$merge_data = [];

		if ( ! empty( $layout ) ) {
			$settings   = is_array( $row->settings ) ? $row->settings : [];
			$merge_data = PressPrimer_Certificate_Merge_Field_Registry::meta_labels(
				array_merge(
					PressPrimer_Certificate_Merge_Field_Registry::extract_tokens( $layout ),
					PressPrimer_Certificate_Merge_Field_Registry::extract_tokens_from_text( isset( $settings['certificate_name'] ) ? (string) $settings['certificate_name'] : '' )
				)
			);
		}

		foreach ( PressPrimer_Certificate_Merge_Field_Registry::get_fields( 'designer' ) as $key => $field ) {
			$merge_data[ $key ] = (string) $field['sample'];
		}

		$merge_data = array_merge(
			$merge_data,
			PressPrimer_Certificate_Issuance_Service::clean_merge_overrides( $row, $overrides )
		);

		$merge_data['certificate.title'] = PressPrimer_Certificate_Merge_Field_Registry::resolve_title(
			[
				'template_settings' => is_array( $row->settings ) ? $row->settings : [],
				'template_title'    => (string) $row->title,
			],
			$merge_data
		);

		return $merge_data;
	}

	/**
	 * Remove previews older than a day (the daily cleanup)
	 *
	 * @since 2.2.0
	 *
	 * @return int Files removed.
	 */
	public static function prune_previews() {
		$uploads = wp_upload_dir( null, false );

		return ! empty( $uploads['error'] ) || empty( $uploads['basedir'] )
			? 0
			: self::sweep_previews( trailingslashit( $uploads['basedir'] ) . 'ppcert-previews', DAY_IN_SECONDS );
	}

	/**
	 * Remove preview PDFs older than an age
	 *
	 * @since 2.2.0
	 *
	 * @param string $dir     Previews directory.
	 * @param int    $max_age Age in seconds.
	 * @return int Files removed.
	 */
	private static function sweep_previews( $dir, $max_age ) {
		$removed = 0;

		foreach ( (array) glob( $dir . '/preview-*.pdf' ) as $old ) {
			if ( is_file( $old ) && filemtime( $old ) < time() - $max_age ) {
				wp_delete_file( $old );
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * Move a rendered preview into the short-lived previews directory
	 *
	 * Files land in uploads/ppcert-previews/ under unguessable names;
	 * anything older than an hour is swept on each new preview.
	 *
	 * @since 1.0.0
	 *
	 * @param string $temp_path Rendered temp file (consumed).
	 * @param int    $template_id Template id (filename hint only).
	 * @return array|WP_Error { url }.
	 */
	private static function store_preview( $temp_path, $template_id ) {
		$uploads = wp_upload_dir();

		if ( ! empty( $uploads['error'] ) ) {
			wp_delete_file( $temp_path );

			return new WP_Error(
				'ppcert_preview_storage',
				__( 'The uploads directory is not writable.', 'pressprimer-certificate' ),
				[ 'status' => 500 ]
			);
		}

		$dir = trailingslashit( $uploads['basedir'] ) . 'ppcert-previews';

		if ( ! wp_mkdir_p( $dir ) ) {
			wp_delete_file( $temp_path );

			return new WP_Error(
				'ppcert_preview_storage',
				__( 'The preview directory could not be created.', 'pressprimer-certificate' ),
				[ 'status' => 500 ]
			);
		}

		if ( ! file_exists( $dir . '/index.html' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Empty directory-listing guard file, standard plugin pattern.
			file_put_contents( $dir . '/index.html', '' );
		}

		// Sweep stale previews (older than an hour).
		self::sweep_previews( $dir, HOUR_IN_SECONDS );

		$name   = sprintf( 'preview-%d-%s.pdf', $template_id, wp_generate_password( 20, false, false ) );
		$target = $dir . '/' . $name;

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Moving our own freshly rendered temp file on the local filesystem; WP_Filesystem is not initialized in REST context and failure is handled below.
		if ( ! @rename( $temp_path, $target ) ) {
			wp_delete_file( $temp_path );

			return new WP_Error(
				'ppcert_preview_storage',
				__( 'The preview file could not be stored.', 'pressprimer-certificate' ),
				[ 'status' => 500 ]
			);
		}

		return [
			'url' => trailingslashit( $uploads['baseurl'] ) . 'ppcert-previews/' . $name,
		];
	}

	/**
	 * List-item shape (no layout payload)
	 *
	 * @since 1.0.0
	 *
	 * @param object $row Hydrated template row.
	 * @return array
	 */
	private static function summary( $row ) {
		return [
			'id'          => (int) $row->id,
			'title'       => (string) $row->title,
			'status'      => (string) $row->status,
			'page_size'   => (string) $row->page_size,
			'orientation' => (string) $row->orientation,
			// The issuer of record for future issues (2.0, School
			// contract): 0 = site template.
			'issuer_id'   => ! empty( $row->issuer_id ) ? (int) $row->issuer_id : 0,
			'updated_at'  => str_replace( ' ', 'T', (string) $row->updated_at ) . 'Z',
		];
	}

	/**
	 * Full template shape (designer load)
	 *
	 * @since 1.0.0
	 *
	 * @param object $row Hydrated template row.
	 * @return array
	 */
	private static function full( $row ) {
		$data             = self::summary( $row );
		$data['layout']   = $row->layout;
		$data['settings'] = isset( $row->settings ) && is_array( $row->settings ) ? $row->settings : [];

		return $data;
	}

	/**
	 * Validator context for a saved template: its stored page (a custom
	 * size saves while custom sizes are off) and its stored `ext` (addon
	 * data carried over while its owner is inactive; Feature 2.1-004
	 * FR-002, FR-005)
	 *
	 * @since 2.1.0
	 *
	 * @param object $row Hydrated template row.
	 * @return array
	 */
	private static function validation_context( $row ) {
		$layout = is_array( $row->layout ) ? $row->layout : [];

		return [
			'stored_page' => isset( $layout['page'] ) && is_array( $layout['page'] ) ? $layout['page'] : [],
			'stored_ext'  => isset( $layout['ext'] ) && is_array( $layout['ext'] ) ? $layout['ext'] : [],
		];
	}

	/**
	 * The blank layout (the low-emphasis "Start blank" card)
	 *
	 * Landscape at the Appearance default certificate size (Letter
	 * unless the site chose another registry size - Phase 5B item 7;
	 * the registry since 2.1.0).
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	private static function blank_layout() {
		$size = PressPrimer_Certificate_Appearance_Service::get()['page_size'];
		$dims = PressPrimer_Certificate_Page_Sizes::dimensions( $size, 'landscape' );

		if ( null === $dims ) {
			$size = 'letter';
			$dims = PressPrimer_Certificate_Page_Sizes::dimensions( $size, 'landscape' );
		}

		return [
			'layout_schema_version' => PressPrimer_Certificate_Layout_Validator::SCHEMA_VERSION,
			'page'                  => [
				'size'        => $size,
				'orientation' => 'landscape',
				'width'       => $dims[0],
				'height'      => $dims[1],
			],
			'background'            => [
				'color'         => '#ffffff',
				'attachment_id' => 0,
			],
			'elements'              => [],
		];
	}
}
