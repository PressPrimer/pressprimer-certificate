<?php
/**
 * Certificate model
 *
 * Read access, status evaluation, and status transitions for the
 * wp_ppcert_certificates table.
 *
 * @package PressPrimer_Certificate
 * @subpackage Models
 * @since 1.0.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Certificate model class
 *
 * New certificate rows are written exclusively by the issuance service
 * (CODE-STRUCTURE rule 1); this model provides reads, the read-time
 * status evaluation (Feature 003 FR-005), the revoke transition (the one
 * code path for status transitions, per HOOKS.md), and the lifecycle
 * event writer.
 *
 * @since 1.0.0
 */
class PressPrimer_Certificate_Certificate {

	/**
	 * Source type of certificates issued to someone without an account
	 * (Feature 2.1-004 FR-007). Built in like 'manual': never a trigger.
	 *
	 * @since 2.1.0
	 * @var string
	 */
	const SOURCE_ONE_OFF = 'one_off';

	/**
	 * Most duplicate refs one lookup considers (the IN list's fixed
	 * width; Feature 2.1-005 FR-001)
	 *
	 * @since 2.1.0
	 * @var int
	 */
	const MAX_DUPLICATE_REFS = 20;

	/**
	 * Explicit actors of the lifecycle calls in progress, innermost last
	 * (2.1, Feature 2.1-004 FR-012)
	 *
	 * @since 2.1.0
	 * @var int[]
	 */
	private static $actor_stack = [];

	/**
	 * The actions user_can_manage() answers for
	 *
	 * @since 2.1.0
	 * @var string[]
	 */
	const MANAGE_ACTIONS = [ 'revoke', 'reinstate', 'resend', 'delete' ];

	/**
	 * Get the full certificates table name
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . 'ppcert_certificates';
	}

	/**
	 * Get the full events table name
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function events_table() {
		global $wpdb;

		return $wpdb->prefix . 'ppcert_events';
	}

	/**
	 * Get one certificate by row id
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Certificate row id.
	 * @return object|null Hydrated row, or null.
	 */
	public static function get( $id ) {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				self::table(),
				absint( $id )
			)
		);

		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Query certificates for the admin list (FR-003)
	 *
	 * Fixed-shape SQL: every filter is always present with a sentinel
	 * ("0"/'') meaning "no filter", so the prepared statement is one
	 * stable string (no clause interpolation). Recipient search resolves
	 * user ids first (name/email/login) and matches via FIND_IN_SET;
	 * credential search matches the normalized stored form. Ordering is
	 * hardcoded newest-first.
	 *
	 * @since 1.0.0
	 *
	 * @param array $args {
	 *     Optional filters.
	 *
	 *     @type int    $template_id   Filter to one template. Default 0 (all).
	 *     @type string $status        'issued'|'revoked'|'expired' - matching
	 *                                 the status PILL semantics (2.0, Feature
	 *                                 2.0-002 FR-002): 'issued' means
	 *                                 currently valid, 'expired' means issued
	 *                                 but past expiry. Default '' (all).
	 *     @type string $source_type   Trigger type or 'manual'. Default '' (all).
	 *     @type string $search        One input (FR-001): matches recipient
	 *                                 name/email, certificate title, and (2.1)
	 *                                 one-off certificates' stored email and
	 *                                 name; a term that could be a credential
	 *                                 ID also matches it exactly.
	 *     @type string $issued_after  Y-m-d (site timezone), inclusive. Default ''.
	 *     @type string $issued_before Y-m-d (site timezone), inclusive. Default ''.
	 *     @type int    $per_page      Page size (1-100). Default 20.
	 *     @type int    $page          1-based page. Default 1.
	 * }
	 * @return array{items:array,total:int} Hydrated rows + unpaged total.
	 */
	public static function query( array $args = [] ) {
		global $wpdb;

		$per_page = isset( $args['per_page'] ) ? min( 100, max( 1, absint( $args['per_page'] ) ) ) : 20;
		$page     = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;

		// Scope (2.0, School contract): null = unscoped; otherwise the
		// rows are limited to the scope's issuers plus the user's own
		// issues. Callers may pass 'scope' explicitly; by default the
		// current user's scope applies (Certificate::scope_for()).
		$scope    = array_key_exists( 'scope', $args ) ? self::normalize_scope( $args['scope'] ) : self::scope_for( get_current_user_id() );
		$bindings = self::list_where_bindings( $args, $scope );

		// The WHERE clause below is identical in all three list queries
		// (COUNT, page, and query_ids()); the bindings come from one
		// builder (2.1, Feature 2.1-002 TR-001), so the bulk set always
		// equals what the list shows.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Twenty-eight placeholders, twenty-eight values bound through the args array (table plus list_where_bindings()).
				"SELECT COUNT(*) FROM %i WHERE ( %d = 0 OR template_id = %d ) AND ( %s = '' OR ( %s = 'revoked' AND status = 'revoked' ) OR ( %s = 'issued' AND status = 'issued' AND ( expires_at IS NULL OR expires_at > %s ) ) OR ( %s = 'expired' AND status = 'issued' AND expires_at IS NOT NULL AND expires_at <= %s ) ) AND ( %s = '' OR source_type = %s ) AND ( %s = '' OR credential_id = %s OR ( %s <> '' AND FIND_IN_SET( recipient_id, %s ) ) OR ( %s <> '' AND title LIKE %s ) OR ( %s <> '' AND ( recipient_email LIKE %s OR ( source_type = 'one_off' AND merge_data_json REGEXP %s ) ) ) ) AND ( %d = 0 OR issued_at >= %s ) AND ( %d = 0 OR issued_at <= %s ) AND ( %d = 0 OR FIND_IN_SET( COALESCE( issuer_id, 0 ), %s ) OR ( %d > 0 AND issued_by = %d ) )",
				array_merge( [ self::table() ], $bindings )
			)
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Thirty placeholders, thirty values bound through the args array (table, list_where_bindings(), limit, offset).
				"SELECT * FROM %i WHERE ( %d = 0 OR template_id = %d ) AND ( %s = '' OR ( %s = 'revoked' AND status = 'revoked' ) OR ( %s = 'issued' AND status = 'issued' AND ( expires_at IS NULL OR expires_at > %s ) ) OR ( %s = 'expired' AND status = 'issued' AND expires_at IS NOT NULL AND expires_at <= %s ) ) AND ( %s = '' OR source_type = %s ) AND ( %s = '' OR credential_id = %s OR ( %s <> '' AND FIND_IN_SET( recipient_id, %s ) ) OR ( %s <> '' AND title LIKE %s ) OR ( %s <> '' AND ( recipient_email LIKE %s OR ( source_type = 'one_off' AND merge_data_json REGEXP %s ) ) ) ) AND ( %d = 0 OR issued_at >= %s ) AND ( %d = 0 OR issued_at <= %s ) AND ( %d = 0 OR FIND_IN_SET( COALESCE( issuer_id, 0 ), %s ) OR ( %d > 0 AND issued_by = %d ) ) ORDER BY issued_at DESC, id DESC LIMIT %d OFFSET %d",
				array_merge( [ self::table() ], $bindings, [ $per_page, ( $page - 1 ) * $per_page ] )
			)
		);

		return [
			'items' => array_map( [ __CLASS__, 'hydrate' ], (array) $rows ),
			'total' => $total,
		];
	}

	/**
	 * The ids of every certificate matching the list filters (2.1,
	 * Feature 2.1-002 TR-001)
	 *
	 * The same filters and WHERE clause as query(), for the bulk
	 * actions' "all matching" set. The scope is always explicit (the
	 * bulk scope of the job's creator), never the current user's
	 * default. Ids come back in id order with no paging; at most $limit.
	 *
	 * @since 2.1.0
	 *
	 * @param array      $args  query()'s filters (paging keys ignored).
	 * @param array|null $scope null (every certificate) or
	 *                          { issuer_ids: int[], issued_by: int }.
	 * @param int        $limit Most ids to return (1-100000).
	 * @return int[]
	 */
	public static function query_ids( array $args, $scope, $limit ) {
		global $wpdb;

		$limit    = min( 100000, max( 1, absint( $limit ) ) );
		$bindings = self::list_where_bindings( $args, self::normalize_scope( $scope ) );

		$ids = $wpdb->get_col(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Twenty-nine placeholders, twenty-nine values bound through the args array (table, list_where_bindings(), limit).
				"SELECT id FROM %i WHERE ( %d = 0 OR template_id = %d ) AND ( %s = '' OR ( %s = 'revoked' AND status = 'revoked' ) OR ( %s = 'issued' AND status = 'issued' AND ( expires_at IS NULL OR expires_at > %s ) ) OR ( %s = 'expired' AND status = 'issued' AND expires_at IS NOT NULL AND expires_at <= %s ) ) AND ( %s = '' OR source_type = %s ) AND ( %s = '' OR credential_id = %s OR ( %s <> '' AND FIND_IN_SET( recipient_id, %s ) ) OR ( %s <> '' AND title LIKE %s ) OR ( %s <> '' AND ( recipient_email LIKE %s OR ( source_type = 'one_off' AND merge_data_json REGEXP %s ) ) ) ) AND ( %d = 0 OR issued_at >= %s ) AND ( %d = 0 OR issued_at <= %s ) AND ( %d = 0 OR FIND_IN_SET( COALESCE( issuer_id, 0 ), %s ) OR ( %d > 0 AND issued_by = %d ) ) ORDER BY id ASC LIMIT %d",
				array_merge( [ self::table() ], $bindings, [ $limit ] )
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * The list WHERE clause's bindings, in placeholder order
	 *
	 * The one filter builder behind query() and query_ids(): every
	 * filter is always present with a sentinel ("0"/'') meaning "no
	 * filter", so each prepared statement is one fixed string (no
	 * clause interpolation).
	 *
	 * @since 2.1.0
	 *
	 * @param array      $args  List filters (see query()).
	 * @param array|null $scope Normalized scope.
	 * @return array 27 values for the WHERE placeholders.
	 */
	private static function list_where_bindings( array $args, $scope ) {
		global $wpdb;

		$template_id = isset( $args['template_id'] ) ? absint( $args['template_id'] ) : 0;
		$status      = isset( $args['status'] ) && in_array( $args['status'], [ 'issued', 'revoked', 'expired' ], true )
			? (string) $args['status']
			: '';
		$source_type = isset( $args['source_type'] ) ? sanitize_key( (string) $args['source_type'] ) : '';
		$search      = isset( $args['search'] ) ? sanitize_text_field( (string) $args['search'] ) : '';

		list( $scoped, $scope_csv, $scope_issued_by ) = self::scope_bindings( $scope );

		// Issued date range (FR-002): Y-m-d in SITE timezone, inclusive
		// day bounds, converted to UTC for the query (Datetime Standard).
		// Reversed bounds swap defensively - the REST layer rejects them
		// before they get here; the model never returns a nonsense empty.
		$issued_after  = self::day_bound_utc( isset( $args['issued_after'] ) ? (string) $args['issued_after'] : '', '00:00:00' );
		$issued_before = self::day_bound_utc( isset( $args['issued_before'] ) ? (string) $args['issued_before'] : '', '23:59:59' );

		if ( '' !== $issued_after && '' !== $issued_before && $issued_after > $issued_before ) {
			$issued_after  = self::day_bound_utc( (string) $args['issued_before'], '00:00:00' );
			$issued_before = self::day_bound_utc( (string) $args['issued_after'], '23:59:59' );
		}

		// Search semantics (FR-001; combined since 2.1.0, Feature 2.1-004
		// FR-009): every term matches recipients (name/email via the core
		// user query) and certificate title (the 2.0 search-only column),
		// plus one-off certificates by stored email and by the name in
		// their snapshot (one-off rows only; the name's value, never the
		// rest of the JSON, since 2.1.2). A term shaped
		// like a credential ALSO matches that exact credential - both,
		// never either, so short words are never taken for IDs alone.
		$credential_exact = '';
		$recipient_csv    = '';
		$title_like       = '';
		$one_off_like     = '';
		$one_off_name     = '^$'; // Never empty: MySQL rejects an empty pattern.

		if ( '' !== $search ) {
			$normalized = PressPrimer_Certificate_Credential_ID_Service::normalize( $search );

			// Core-shaped input matches exactly with or without a valid
			// check character (the 2.0 shape gate: a typo simply matches
			// no row); pattern IDs through the validity gate.
			if ( PressPrimer_Certificate_Credential_ID_Service::is_credential_shaped( $normalized )
				|| PressPrimer_Certificate_Credential_ID_Service::is_valid( $normalized ) ) {
				$credential_exact = $normalized;
			}

			$user_ids = get_users(
				[
					'search'         => '*' . $search . '*',
					'search_columns' => [ 'user_login', 'user_email', 'user_nicename', 'display_name' ],
					'fields'         => 'ID',
					'number'         => 100,
				]
			);

			$recipient_csv = implode( ',', array_map( 'absint', (array) $user_ids ) );
			$title_like    = '%' . $wpdb->esc_like( $search ) . '%';
			$one_off_like  = $title_like;
			$one_off_name  = self::snapshot_name_pattern( $search );
		}

		// The status pill's read-time expiry semantics, applied in SQL so
		// the filter and the pill can never disagree (FR-002).
		$now = current_time( 'mysql', true );

		// Unused date bounds bind an int flag 0 plus a VALID placeholder
		// datetime: strict-mode MySQL type-checks a DATETIME comparison
		// against '' even when the other side of the OR already decided
		// the row ("Incorrect DATETIME value", found on the dev site
		// 2026-08-31) - the string-column sentinel pattern must never be
		// used on DATETIME columns.
		$has_after  = '' !== $issued_after ? 1 : 0;
		$has_before = '' !== $issued_before ? 1 : 0;

		return [
			$template_id,
			$template_id,
			$status,
			$status,
			$status,
			$now,
			$status,
			$now,
			$source_type,
			$source_type,
			$search,
			$credential_exact,
			$recipient_csv,
			$recipient_csv,
			$title_like,
			$title_like,
			$one_off_like,
			$one_off_like,
			$one_off_name,
			$has_after,
			$has_after ? $issued_after : '1970-01-01 00:00:00',
			$has_before,
			$has_before ? $issued_before : '1970-01-01 00:00:00',
			$scoped,
			$scope_csv,
			$scope_issued_by,
			$scope_issued_by,
		];
	}

	/**
	 * The REGEXP pattern that finds a term inside a snapshot's recipient
	 * name
	 *
	 * Anchored to the values recipient_name() shows, so a term never
	 * matches the snapshot's field keys or its other values: before 2.1.2
	 * "certificate" matched every one-off through the `certificate.title`
	 * key, and "all matching" bulk actions included them. The term is
	 * encoded the way the snapshot stores it. The syntax is what MySQL 5.x
	 * (Spencer), MySQL 8 (ICU), and MariaDB (PCRE) all accept, and escape
	 * sequences are consumed whole, so a term cannot match half of one.
	 *
	 * @since 2.1.2
	 *
	 * @param string $search Search term (sanitized, not empty).
	 * @return string
	 */
	private static function snapshot_name_pattern( $search ) {
		$term = substr( (string) wp_json_encode( $search ), 1, -1 );

		return '"recipient\\.(full_name|display_name)":"([^"\\\\]|\\\\u[0-9a-f]{4}|\\\\[^u])*' . preg_quote( $term, '/' );
	}

	/**
	 * Convert a site-timezone Y-m-d day edge to a UTC datetime bound
	 *
	 * @since 2.0.0
	 *
	 * @param string $ymd  Y-m-d date (site timezone).
	 * @param string $edge '00:00:00' (day start) or '23:59:59' (day end).
	 * @return string UTC MySQL datetime, or '' for invalid input.
	 */
	private static function day_bound_utc( $ymd, $edge ) {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ymd ) ) {
			return '';
		}

		return (string) get_gmt_from_date( $ymd . ' ' . $edge );
	}

	/**
	 * Get one certificate by credential ID
	 *
	 * Input is normalized first (case, separators, confusables) so any
	 * accepted user-typed form matches the stored form. Checksum gating
	 * before the lookup is the REST layer's job (Prompt 2.6).
	 *
	 * @since 1.0.0
	 *
	 * @param string $credential_id Credential ID in any accepted input form.
	 * @return object|null Hydrated row, or null.
	 */
	public static function get_by_credential_id( $credential_id ) {
		global $wpdb;

		$normalized = PressPrimer_Certificate_Credential_ID_Service::normalize( $credential_id );

		if ( '' === $normalized ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE credential_id = %s',
				self::table(),
				$normalized
			)
		);

		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Get a certificate for public verification: one indexed lookup
	 *
	 * The single prepared query the verification endpoint runs (Feature
	 * 006 FR-003/Security Requirements) - the template title joins in for
	 * the response's subject field, so no second query is needed.
	 *
	 * @since 1.0.0
	 *
	 * @param string $credential_id Credential ID in any accepted input form.
	 * @return object|null Hydrated row with a template_title property, or null.
	 */
	public static function get_for_verification( $credential_id ) {
		global $wpdb;

		$normalized = PressPrimer_Certificate_Credential_ID_Service::normalize( $credential_id );

		if ( '' === $normalized ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT c.*, t.title AS template_title FROM %i c LEFT JOIN %i t ON t.id = c.template_id WHERE c.credential_id = %s',
				self::table(),
				PressPrimer_Certificate_Template::table(),
				$normalized
			)
		);

		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Evaluate a certificate's effective status at read time
	 *
	 * Feature 003 FR-005: a certificate with a past expires_at reports
	 * expired everywhere without a row update (no cron in 1.0); revoked
	 * always wins. Verification, the wallet, and the admin list all read
	 * status through this method.
	 *
	 * @since 1.0.0
	 *
	 * @param object $certificate Certificate row.
	 * @return string 'issued', 'revoked', or 'expired'.
	 */
	public static function effective_status( $certificate ) {
		if ( 'revoked' === $certificate->status ) {
			return 'revoked';
		}

		if ( ! empty( $certificate->expires_at ) ) {
			$expires = strtotime( $certificate->expires_at . ' +0000' );

			if ( false !== $expires && $expires <= time() ) {
				return 'expired';
			}
		}

		return (string) $certificate->status;
	}

	/**
	 * Revoke a certificate
	 *
	 * The single issued-to-revoked code path (the Certificates screen's
	 * Revoke action and any addon share it) so the hook contract is
	 * stable. Records a `revoked` event (since 2.0); the reason stays on
	 * the row, never in event meta.
	 *
	 * @since 1.0.0
	 * @since 2.1.0 The $actor_id argument.
	 *
	 * @param int      $id       Certificate row id.
	 * @param string   $reason   Revocation reason (stored, max 191 chars).
	 * @param int|null $actor_id Acting user for the event and listeners
	 *                           (current_actor()); null for the current user.
	 * @return true|WP_Error True on success.
	 */
	public static function revoke( $id, $reason = '', $actor_id = null ) {
		return self::with_actor(
			$actor_id,
			static function () use ( $id, $reason ) {
				return self::revoke_as_current( $id, $reason );
			}
		);
	}

	/**
	 * Revoke under the current actor
	 *
	 * @since 2.1.0
	 *
	 * @param int    $id     Certificate row id.
	 * @param string $reason Staff-only reason.
	 * @return true|WP_Error
	 */
	private static function revoke_as_current( $id, $reason ) {
		global $wpdb;

		$certificate = self::get( $id );

		if ( ! $certificate ) {
			return new WP_Error(
				'ppcert_invalid_certificate',
				__( 'Certificate not found.', 'pressprimer-certificate' )
			);
		}

		if ( 'revoked' === $certificate->status ) {
			return true;
		}

		$reason = mb_substr( sanitize_text_field( (string) $reason ), 0, 191 );

		$updated = $wpdb->update(
			self::table(),
			[
				'status'        => 'revoked',
				'revoked_at'    => current_time( 'mysql', true ),
				'revoke_reason' => $reason,
				'updated_at'    => current_time( 'mysql', true ),
			],
			[ 'id' => absint( $id ) ],
			[ '%s', '%s', '%s', '%s' ],
			[ '%d' ]
		);

		if ( false === $updated ) {
			return new WP_Error(
				'ppcert_revoke_failed',
				__( 'Certificate revocation failed.', 'pressprimer-certificate' )
			);
		}

		// Lifecycle event (2.0, Feature 2.0-006 FR-006): the staff-only
		// reason stays on the certificate row, never in event meta.
		self::record_event( absint( $id ), 'revoked', self::current_actor() );

		/** This action is documented in docs/architecture/HOOKS.md */
		do_action( 'ppcert_certificate_revoked', absint( $id ), $reason );

		return true;
	}

	/**
	 * Reinstate a revoked certificate
	 *
	 * The undo for a mistaken revocation: status returns to issued and
	 * the revocation record clears. Expiry is untouched - a reinstated
	 * certificate whose expires_at has passed reports expired, exactly
	 * as if it had never been revoked.
	 *
	 * @since 1.0.0
	 * @since 2.1.0 The $actor_id argument.
	 *
	 * @param int      $id       Certificate row id.
	 * @param int|null $actor_id Acting user; null for the current user.
	 * @return true|WP_Error True on success.
	 */
	public static function reinstate( $id, $actor_id = null ) {
		return self::with_actor(
			$actor_id,
			static function () use ( $id ) {
				return self::reinstate_as_current( $id );
			}
		);
	}

	/**
	 * Reinstate under the current actor
	 *
	 * @since 2.1.0
	 *
	 * @param int $id Certificate row id.
	 * @return true|WP_Error
	 */
	private static function reinstate_as_current( $id ) {
		global $wpdb;

		$certificate = self::get( $id );

		if ( ! $certificate ) {
			return new WP_Error(
				'ppcert_invalid_certificate',
				__( 'Certificate not found.', 'pressprimer-certificate' )
			);
		}

		if ( 'revoked' !== $certificate->status ) {
			return true;
		}

		$updated = $wpdb->update(
			self::table(),
			[
				'status'        => 'issued',
				'revoked_at'    => null,
				'revoke_reason' => null,
				'updated_at'    => current_time( 'mysql', true ),
			],
			[ 'id' => absint( $id ) ],
			[ '%s', '%s', '%s', '%s' ],
			[ '%d' ]
		);

		if ( false === $updated ) {
			return new WP_Error(
				'ppcert_reinstate_failed',
				__( 'Certificate reinstatement failed.', 'pressprimer-certificate' )
			);
		}

		// Lifecycle event (2.0, Feature 2.0-006 FR-006).
		self::record_event( absint( $id ), 'reinstated', self::current_actor() );

		/**
		 * Fires when a revoked certificate is reinstated.
		 *
		 * @since 1.0.0
		 *
		 * @param int $certificate_id Certificate row id.
		 */
		do_action( 'ppcert_certificate_reinstated', absint( $id ) );

		return true;
	}

	/**
	 * Set a certificate's directory visibility (School contract item 6)
	 *
	 * NULL = follow the site policy, 1 = listed, 0 = unlisted. The
	 * consent semantics, policy resolution, and all directory behavior
	 * live in the School addon; the free plugin only owns the column.
	 *
	 * @since 2.0.0
	 *
	 * @param int      $id         Certificate row id.
	 * @param int|null $visibility NULL, 0, or 1.
	 * @return true|WP_Error
	 */
	public static function set_directory_visibility( $id, $visibility ) {
		global $wpdb;

		if ( ! self::get( $id ) ) {
			return new WP_Error(
				'ppcert_invalid_certificate',
				__( 'Certificate not found.', 'pressprimer-certificate' )
			);
		}

		$updated = $wpdb->update(
			self::table(),
			[
				'directory_visibility' => null === $visibility ? null : ( $visibility ? 1 : 0 ),
				'updated_at'           => current_time( 'mysql', true ),
			],
			[ 'id' => absint( $id ) ],
			[ '%d', '%s' ],
			[ '%d' ]
		);

		if ( false === $updated ) {
			return new WP_Error(
				'ppcert_visibility_update_failed',
				__( 'The directory visibility could not be saved.', 'pressprimer-certificate' )
			);
		}

		return true;
	}

	/**
	 * The acting user for lifecycle event rows and listeners
	 *
	 * The explicit actor of the lifecycle call in progress (2.1: the
	 * bulk service passes the job's creator, so work done under cron
	 * still records a person), else the current user. Listeners of
	 * ppcert_certificate_revoked/_reinstated/_deleted and
	 * ppcert_before_certificate_delete read it here. Null for system
	 * paths without a user (anonymous per the privacy rules).
	 *
	 * @since 2.1.0
	 *
	 * @return int|null
	 */
	public static function current_actor() {
		if ( ! empty( self::$actor_stack ) ) {
			$actor = (int) end( self::$actor_stack );

			return $actor > 0 ? $actor : null;
		}

		return self::acting_user_id();
	}

	/**
	 * Run a callback with an explicit lifecycle actor
	 *
	 * @since 2.1.0
	 *
	 * @param int|null $actor_id Acting user id; null keeps the current user.
	 * @param callable $callback The work.
	 * @return mixed The callback's result.
	 */
	public static function with_actor( $actor_id, callable $callback ) {
		self::$actor_stack[] = null === $actor_id ? (int) self::acting_user_id() : absint( $actor_id );

		try {
			return $callback();
		} finally {
			array_pop( self::$actor_stack );
		}
	}

	/**
	 * Whether a user may revoke, reinstate, resend, or delete one
	 * certificate (2.1, Feature 2.1-004 FR-011)
	 *
	 * Default: the 2.0 rule - the issue capability and the user's
	 * certificate scope. `ppcert_user_can_manage_certificate` may narrow
	 * it (School: delete is owner-only) or widen the scope, but never
	 * past the capability. Used by the Certificates list's row actions,
	 * the single-action handlers, and the bulk service per row.
	 *
	 * @since 2.1.0
	 *
	 * @param object|null $certificate Certificate row.
	 * @param int         $user_id     User id.
	 * @param string      $action      revoke | reinstate | resend | delete.
	 * @return bool
	 */
	public static function user_can_manage( $certificate, $user_id, $action ) {
		$user_id = absint( $user_id );

		if ( ! $certificate || ! in_array( $action, self::MANAGE_ACTIONS, true )
			|| ! user_can( $user_id, PressPrimer_Certificate_Capabilities::CAP_ISSUE_CERTIFICATES ) ) {
			return false;
		}

		/**
		 * Filters whether a user may act on one certificate.
		 *
		 * @since 2.1.0
		 *
		 * @param bool   $can         Default: the user's certificate scope allows it.
		 * @param int    $user_id     User id.
		 * @param string $action      revoke | reinstate | resend | delete.
		 * @param object $certificate Certificate row.
		 */
		return (bool) apply_filters(
			'ppcert_user_can_manage_certificate',
			self::user_can_access( $certificate, $user_id ),
			$user_id,
			$action,
			$certificate
		);
	}

	/**
	 * Whether a user may run bulk actions (2.1, Feature 2.1-004 FR-011;
	 * consumed by the bulk service, Feature 2.1-002)
	 *
	 * Default: the issue capability and an unrestricted certificate
	 * scope. `ppcert_user_can_bulk_manage_certificates` may grant scoped
	 * users (School issuer owners) or refuse, never past the capability.
	 *
	 * @since 2.1.0
	 *
	 * @param int    $user_id User id.
	 * @param string $action  revoke | reinstate | resend | delete.
	 * @return bool
	 */
	public static function user_can_bulk_manage( $user_id, $action ) {
		$user_id = absint( $user_id );

		if ( ! in_array( $action, self::MANAGE_ACTIONS, true )
			|| ! user_can( $user_id, PressPrimer_Certificate_Capabilities::CAP_ISSUE_CERTIFICATES ) ) {
			return false;
		}

		/**
		 * Filters whether a user may run a bulk certificate action.
		 *
		 * @since 2.1.0
		 *
		 * @param bool   $can     Default: the user is unscoped.
		 * @param int    $user_id User id.
		 * @param string $action  revoke | reinstate | resend | delete.
		 */
		return (bool) apply_filters(
			'ppcert_user_can_bulk_manage_certificates',
			null === self::scope_for( $user_id ),
			$user_id,
			$action
		);
	}

	/**
	 * The certificates a user's bulk actions may touch (2.1, Feature
	 * 2.1-004 FR-011)
	 *
	 * Default: the user's normal certificate scope (null = every
	 * certificate). School narrows an owner to the issuers they own,
	 * without the issued_by branch.
	 *
	 * @since 2.1.0
	 *
	 * @param int $user_id User id.
	 * @return array|null { issuer_ids: int[], issued_by: int } or null.
	 */
	public static function bulk_scope( $user_id ) {
		$user_id = absint( $user_id );

		/**
		 * Filters the certificate scope of a user's bulk actions.
		 *
		 * @since 2.1.0
		 *
		 * @param array|null $scope   null (every certificate), or
		 *                            { issuer_ids: int[], issued_by: int }.
		 * @param int        $user_id User id.
		 */
		return self::normalize_scope( apply_filters( 'ppcert_bulk_certificate_scope', self::scope_for( $user_id ), $user_id ) );
	}

	/**
	 * The current user as an actor id (null when logged out)
	 *
	 * @since 2.0.0
	 *
	 * @return int|null
	 */
	private static function acting_user_id() {
		$actor = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;

		return $actor > 0 ? $actor : null;
	}

	/**
	 * Permanently delete a certificate and its event history
	 *
	 * Removal for test data and mistakes: the credential stops
	 * verifying entirely, as if never issued. Invalidating an EARNED
	 * credential while keeping its record is revoke()'s job - the
	 * Certificates screen says so in the delete confirmation.
	 *
	 * @since 1.0.0
	 * @since 2.1.0 The $actor_id and $context arguments.
	 *
	 * @param int      $id       Certificate row id.
	 * @param int|null $actor_id Acting user; null for the current user.
	 * @param string   $context  Deletion source: admin, bulk, privacy, api.
	 * @return true|WP_Error True on success.
	 */
	public static function delete( $id, $actor_id = null, $context = 'admin' ) {
		return self::with_actor(
			$actor_id,
			static function () use ( $id, $context ) {
				return self::delete_as_current( $id, $context );
			}
		);
	}

	/**
	 * Announce a deletion before anything is removed (2.1, Feature
	 * 2.1-004 FR-013)
	 *
	 * Every deletion path calls this: delete(), the bulk service, and
	 * the privacy eraser.
	 *
	 * @since 2.1.0
	 *
	 * @param object $certificate Hydrated certificate row.
	 * @param string $context     admin | bulk | privacy | api.
	 * @return void
	 */
	public static function before_delete( $certificate, $context ) {
		/**
		 * Fires before a certificate and its events are deleted.
		 *
		 * The row is still readable: consumers remove what they derived
		 * from it (Educator's share images, School's caches, Enterprise's
		 * badge status list). The actor is current_actor().
		 *
		 * @since 2.1.0
		 *
		 * @param int    $certificate_id Certificate row id.
		 * @param object $certificate    The full hydrated row.
		 * @param string $context        admin | bulk | privacy | api.
		 */
		do_action( 'ppcert_before_certificate_delete', (int) $certificate->id, $certificate, sanitize_key( (string) $context ) );
	}

	/**
	 * Delete under the current actor
	 *
	 * @since 2.1.0
	 *
	 * @param int    $id      Certificate row id.
	 * @param string $context Deletion source.
	 * @return true|WP_Error
	 */
	private static function delete_as_current( $id, $context ) {
		global $wpdb;

		$certificate = self::get( $id );

		if ( ! $certificate ) {
			return new WP_Error(
				'ppcert_invalid_certificate',
				__( 'Certificate not found.', 'pressprimer-certificate' )
			);
		}

		$credential_id = (string) $certificate->credential_id;

		self::before_delete( $certificate, $context );

		$wpdb->delete( self::events_table(), [ 'certificate_id' => absint( $id ) ], [ '%d' ] );

		$deleted = $wpdb->delete( self::table(), [ 'id' => absint( $id ) ], [ '%d' ] );

		if ( false === $deleted || 0 === $deleted ) {
			return new WP_Error(
				'ppcert_delete_failed',
				__( 'Certificate deletion failed.', 'pressprimer-certificate' )
			);
		}

		/**
		 * Fires after a certificate is permanently deleted.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $certificate_id Certificate row id.
		 * @param string $credential_id  Its credential ID (stored form).
		 */
		do_action( 'ppcert_certificate_deleted', absint( $id ), $credential_id );

		return true;
	}

	/**
	 * Record a lifecycle event
	 *
	 * Privacy rules per DATABASE.md: no raw IPs or user agents in meta;
	 * anonymous events pass 0/null actor and store actor_id NULL.
	 *
	 * @since 1.0.0
	 *
	 * @param int      $certificate_id Certificate row id.
	 * @param string   $event_type     Event type slug (e.g. 'issued').
	 * @param int|null $actor_id       Acting user id; null/0 for anonymous.
	 * @param array    $meta           Optional event meta.
	 * @return int Event row id, or 0 on failure.
	 */
	public static function record_event( $certificate_id, $event_type, $actor_id = null, $meta = [] ) {
		global $wpdb;

		$inserted = $wpdb->insert(
			self::events_table(),
			[
				'certificate_id' => absint( $certificate_id ),
				'event_type'     => sanitize_key( (string) $event_type ),
				'actor_id'       => $actor_id ? absint( $actor_id ) : null,
				'meta_json'      => ! empty( $meta ) ? wp_json_encode( $meta ) : null,
				'created_at'     => current_time( 'mysql', true ),
			],
			[ '%d', '%s', '%d', '%s', '%s' ]
		);

		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Find an existing non-revoked duplicate
	 *
	 * Duplicate suppression key: (recipient_id, template_id, source_type,
	 * source_ref) - Feature 003 FR-001 step 2. Revoked certificates do
	 * not suppress (an admin may legitimately reissue after revocation).
	 *
	 * 2.1.0 (Feature 2.1-005 FR-001, Feature 2.1-004 FR-010): the ref may
	 * be a list, matching when ANY entry matches (a null entry matches a
	 * NULL ref), and a null source_type means any source: with refs, the
	 * refs match whatever their type; with no ref, any certificate from
	 * the template matches (School's one-certificate-per-person rule).
	 *
	 * @since 1.0.0
	 * @since 2.1.0 Ref lists and the any-source (null) source_type.
	 *
	 * @param int                      $recipient_id Recipient user id.
	 * @param int                      $template_id  Template row id.
	 * @param string|null              $source_type  Source type slug, or null for any source.
	 * @param string|null|array<mixed> $source_ref  Source reference(s); null for none.
	 * @return object|null Existing certificate row, or null.
	 */
	public static function find_duplicate( $recipient_id, $template_id, $source_type, $source_ref ) {
		$refs = self::normalize_refs( $source_ref );
		$type = null === $source_type ? '' : sanitize_key( (string) $source_type );

		if ( '' === $type && [ null ] === $refs ) {
			return self::find_any_for_template( $recipient_id, $template_id );
		}

		// One ref of one type: the 2.0 query, unchanged.
		if ( '' !== $type && 1 === count( $refs ) ) {
			return self::find_by_ref( $recipient_id, $template_id, $type, $refs[0] );
		}

		return self::find_by_refs( $recipient_id, $template_id, $type, $refs );
	}

	/**
	 * The recipient's non-revoked certificate for one submission or attempt
	 *
	 * Read from the issued event, which records the occurrence. Awards made
	 * before 2.2 have none recorded and never match.
	 *
	 * @since 2.2.0
	 *
	 * @param int         $recipient_id Recipient user id.
	 * @param int         $template_id  Template row id.
	 * @param string      $source_type  Source type slug.
	 * @param string|null $source_ref   Source reference.
	 * @param string      $occurrence   Submission or attempt id.
	 * @return object|null
	 */
	public static function find_for_occurrence( $recipient_id, $template_id, $source_type, $source_ref, $occurrence ) {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT c.* FROM %i c INNER JOIN %i e ON e.certificate_id = c.id WHERE c.recipient_id = %d AND c.template_id = %d AND c.source_type = %s AND c.source_ref = %s AND c.status != 'revoked' AND e.event_type = 'issued' AND e.meta_json LIKE %s ORDER BY c.id DESC LIMIT 1",
				self::table(),
				self::events_table(),
				absint( $recipient_id ),
				absint( $template_id ),
				sanitize_key( $source_type ),
				(string) $source_ref,
				'%' . $wpdb->esc_like( '"occurrence":' . wp_json_encode( (string) $occurrence ) ) . '%'
			)
		);

		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * The recipient's newest non-revoked certificate from a template, from
	 * any source (Feature 2.1-004 FR-010)
	 *
	 * @since 2.1.0
	 *
	 * @param int $recipient_id Recipient user id.
	 * @param int $template_id  Template row id.
	 * @return object|null
	 */
	public static function find_any_for_template( $recipient_id, $template_id ) {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE template_id = %d AND recipient_id = %d AND status != 'revoked' ORDER BY id DESC LIMIT 1",
				self::table(),
				absint( $template_id ),
				absint( $recipient_id )
			)
		);

		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Normalize a ref argument to a list of refs (null = no ref)
	 *
	 * Strings are cut to the column's 191 characters; empty strings mean
	 * no ref; duplicates collapse; at most 20 refs are considered.
	 *
	 * @since 2.1.0
	 *
	 * @param mixed $source_ref A ref, null, or a list of refs.
	 * @return array<int,string|null> Never empty.
	 */
	public static function normalize_refs( $source_ref ) {
		$refs = [];

		foreach ( is_array( $source_ref ) ? $source_ref : [ $source_ref ] as $ref ) {
			if ( null === $ref || '' === $ref || ! is_scalar( $ref ) ) {
				$ref = null;
			} else {
				$ref = mb_substr( (string) $ref, 0, 191 );
			}

			if ( ! in_array( $ref, $refs, true ) ) {
				$refs[] = $ref;
			}
		}

		return empty( $refs ) ? [ null ] : array_slice( $refs, 0, self::MAX_DUPLICATE_REFS );
	}

	/**
	 * One duplicate lookup: a source type and one ref (the 2.0 query)
	 *
	 * @since 2.1.0
	 *
	 * @param int         $recipient_id Recipient user id.
	 * @param int         $template_id  Template row id.
	 * @param string      $source_type  Source type slug.
	 * @param string|null $source_ref   Source reference, or null.
	 * @return object|null
	 */
	private static function find_by_ref( $recipient_id, $template_id, $source_type, $source_ref ) {
		global $wpdb;

		if ( null === $source_ref ) {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE recipient_id = %d AND template_id = %d AND source_type = %s AND source_ref IS NULL AND status != 'revoked'",
					self::table(),
					absint( $recipient_id ),
					absint( $template_id ),
					sanitize_key( $source_type )
				)
			);
		} else {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE recipient_id = %d AND template_id = %d AND source_type = %s AND source_ref = %s AND status != 'revoked'",
					self::table(),
					absint( $recipient_id ),
					absint( $template_id ),
					sanitize_key( $source_type ),
					(string) $source_ref
				)
			);
		}

		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * One duplicate lookup over a ref list, one type or any
	 *
	 * A fixed 20-slot IN list (normalize_refs() caps lists at 20), unused
	 * slots repeating the first ref, so the statement is static - no
	 * placeholder assembly. A null entry adds the NULL-ref branch. The
	 * newest match wins.
	 *
	 * @since 2.1.0
	 *
	 * @param int                    $recipient_id Recipient user id.
	 * @param int                    $template_id  Template row id.
	 * @param string                 $source_type  Source type slug, or '' for any.
	 * @param array<int,string|null> $refs         From normalize_refs(); holds at least one string.
	 * @return object|null
	 */
	private static function find_by_refs( $recipient_id, $template_id, $source_type, array $refs ) {
		global $wpdb;

		$strings = array_values( array_filter( $refs, 'is_string' ) );

		if ( empty( $strings ) ) {
			return null;
		}

		$slots    = array_pad( array_slice( $strings, 0, self::MAX_DUPLICATE_REFS ), self::MAX_DUPLICATE_REFS, $strings[0] );
		$has_null = in_array( null, $refs, true ) ? 1 : 0;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE recipient_id = %d AND template_id = %d AND ( %s = '' OR source_type = %s ) AND ( source_ref IN ( %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s ) OR ( %d = 1 AND source_ref IS NULL ) ) AND status != 'revoked' ORDER BY id DESC LIMIT 1",
				self::table(),
				absint( $recipient_id ),
				absint( $template_id ),
				(string) $source_type,
				(string) $source_type,
				$slots[0],
				$slots[1],
				$slots[2],
				$slots[3],
				$slots[4],
				$slots[5],
				$slots[6],
				$slots[7],
				$slots[8],
				$slots[9],
				$slots[10],
				$slots[11],
				$slots[12],
				$slots[13],
				$slots[14],
				$slots[15],
				$slots[16],
				$slots[17],
				$slots[18],
				$slots[19],
				$has_null
			)
		);

		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Whether any certificate has a given source type
	 *
	 * @since 2.1.0
	 *
	 * @param string $source_type Source type slug.
	 * @return bool
	 */
	public static function has_source_type( $source_type ) {
		global $wpdb;

		return null !== $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE source_type = %s LIMIT 1',
				self::table(),
				sanitize_key( (string) $source_type )
			)
		);
	}

	/**
	 * Whether a certificate was issued to someone without an account
	 * (one-off, Feature 2.1-004 FR-007)
	 *
	 * @since 2.1.0
	 *
	 * @param object $row Certificate row.
	 * @return bool
	 */
	public static function is_one_off( $row ) {
		return isset( $row->source_type ) && self::SOURCE_ONE_OFF === (string) $row->source_type && 0 === (int) $row->recipient_id;
	}

	/**
	 * The recipient's name as captured at issue (the snapshot)
	 *
	 * `recipient.full_name`, then `recipient.display_name` from the merge
	 * snapshot; then, for account holders, the account's current display
	 * name. One-off certificates always have the snapshot name.
	 *
	 * @since 2.1.0
	 *
	 * @param object $row Certificate row (hydrated or raw).
	 * @return string
	 */
	public static function recipient_name( $row ) {
		$merge = self::merge_snapshot( $row );

		foreach ( [ 'recipient.full_name', 'recipient.display_name' ] as $key ) {
			if ( isset( $merge[ $key ] ) && '' !== trim( (string) $merge[ $key ] ) ) {
				return (string) $merge[ $key ];
			}
		}

		$user = (int) $row->recipient_id > 0 ? get_userdata( (int) $row->recipient_id ) : false;

		return $user ? PressPrimer_Certificate_Text::decode( $user->display_name ) : '';
	}

	/**
	 * A certificate's credential ID as people see it
	 *
	 * The snapshotted display form of a pattern ID, else the core
	 * XXXX-XXXX-XXXX grouping; filtered through
	 * `ppcert_credential_id_display` (Feature 2.1-004 FR-009).
	 *
	 * @since 2.1.0
	 *
	 * @param object $row Certificate row.
	 * @return string
	 */
	public static function display_credential_id( $row ) {
		$display = PressPrimer_Certificate_Credential_ID_Service::format_display(
			(string) $row->credential_id,
			isset( $row->credential_display ) ? (string) $row->credential_display : ''
		);

		/**
		 * Filters a certificate's credential ID wherever it is shown.
		 *
		 * @since 2.1.0
		 *
		 * @param string $display     Display form.
		 * @param object $certificate Certificate row.
		 */
		return (string) apply_filters( 'ppcert_credential_id_display', $display, $row );
	}

	/**
	 * The download file name for a certificate's PDF
	 *
	 * One form everywhere (Feature 2.1-004 FR-009): `certificate-` plus
	 * the lowercased display ID, plus `-{variant}` for a variant render.
	 *
	 * @since 2.1.0
	 *
	 * @param object $row     Certificate row.
	 * @param string $variant Optional variant key.
	 * @return string
	 */
	public static function pdf_filename( $row, $variant = '' ) {
		$name = 'certificate-' . strtolower( self::display_credential_id( $row ) );
		$name = preg_replace( '/[^a-z0-9\-]/', '', $name );

		if ( '' !== (string) $variant ) {
			$name .= '-' . sanitize_key( (string) $variant );
		}

		return $name . '.pdf';
	}

	/**
	 * The decoded merge snapshot of a row
	 *
	 * @since 2.1.0
	 *
	 * @param object $row Certificate row.
	 * @return array
	 */
	private static function merge_snapshot( $row ) {
		if ( isset( $row->merge_data ) && is_array( $row->merge_data ) ) {
			return $row->merge_data;
		}

		if ( ! empty( $row->merge_data_json ) ) {
			$decoded = json_decode( (string) $row->merge_data_json, true );

			if ( is_array( $decoded ) ) {
				return PressPrimer_Certificate_Text::decode_values( $decoded );
			}
		}

		return [];
	}

	/**
	 * The recipient's most recent non-revoked certificate for a source
	 * and/or template (Feature 2.0-008, the certificate link)
	 *
	 * One prepared statement with sentinel-style optional filters (the
	 * query() pattern - no placeholder assembly): template_id when set,
	 * source_ref plus a FIND_IN_SET type list when scoped to a source.
	 * Callers pass at least one of the two; with neither the method
	 * returns null without querying, so the link never falls back to
	 * "any certificate at all". Revoked rows are excluded in SQL; the
	 * newest issuance wins (re-certification produces newer rows).
	 *
	 * @since 2.0.0
	 *
	 * @param int   $recipient_id Recipient user id.
	 * @param array $args {
	 *     @type int      $template_id  Template id, 0 for any.
	 *     @type string   $source_ref   Source ref, '' for any.
	 *     @type string[] $source_types Trigger type ids the ref must
	 *                                  belong to (required with a ref).
	 * }
	 * @return object|null Hydrated row, or null.
	 */
	public static function get_latest_for_recipient( $recipient_id, array $args = [] ) {
		global $wpdb;

		$recipient_id = absint( $recipient_id );
		$template_id  = isset( $args['template_id'] ) ? absint( $args['template_id'] ) : 0;
		$source_ref   = isset( $args['source_ref'] ) ? (string) $args['source_ref'] : '';
		$types        = isset( $args['source_types'] ) && is_array( $args['source_types'] )
			? array_values( array_filter( array_map( 'sanitize_key', $args['source_types'] ) ) )
			: [];

		// A source scope needs both halves: a ref without a type list
		// could match a same-numbered object of another family.
		if ( '' !== $source_ref && empty( $types ) ) {
			return null;
		}

		if ( $recipient_id < 1 || ( 0 === $template_id && '' === $source_ref ) ) {
			return null;
		}

		$types_csv = implode( ',', $types );

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE recipient_id = %d AND status != 'revoked' AND ( %d = 0 OR template_id = %d ) AND ( %s = '' OR source_ref = %s ) AND ( %s = '' OR FIND_IN_SET( source_type, %s ) ) ORDER BY issued_at DESC, id DESC LIMIT 1",
				self::table(),
				$recipient_id,
				$template_id,
				$template_id,
				$source_ref,
				$source_ref,
				$types_csv,
				$types_csv
			)
		);

		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * The certificate's display name (Feature 1.1-006)
	 *
	 * The name stored in the snapshot at issuance (`certificate.title`
	 * in merge data), else the joined template title, else the caller's
	 * fallback. Pre-1.1 certificates have no stored name and display
	 * exactly as before. Accepts hydrated rows (`merge_data` array) and
	 * raw rows (`merge_data_json`).
	 *
	 * @since 1.1.0
	 *
	 * @param object $row      Certificate row.
	 * @param string $fallback Used when no name and no template title exist.
	 * @return string
	 */
	public static function display_title( $row, $fallback = '' ) {
		$merge = self::merge_snapshot( $row );

		if ( isset( $merge['certificate.title'] ) && '' !== trim( (string) $merge['certificate.title'] ) ) {
			return (string) $merge['certificate.title'];
		}

		if ( isset( $row->template_title ) && null !== $row->template_title && '' !== (string) $row->template_title ) {
			return PressPrimer_Certificate_Text::decode( $row->template_title );
		}

		return (string) $fallback;
	}

	/**
	 * One batch of a recipient's certificates, oldest first
	 *
	 * The privacy exporter/eraser's paging query (Feature 008 FR-005):
	 * template titles join in for the export's subject field, fixed
	 * batch stride, no filtering beyond the recipient.
	 *
	 * @since 1.0.0
	 *
	 * @param int $recipient_id Recipient user id.
	 * @param int $limit        Batch size.
	 * @param int $offset       Row offset.
	 * @return object[] Hydrated rows with a template_title property.
	 */
	public static function get_batch_for_recipient( $recipient_id, $limit, $offset = 0 ) {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.*, t.title AS template_title FROM %i c LEFT JOIN %i t ON t.id = c.template_id WHERE c.recipient_id = %d ORDER BY c.id ASC LIMIT %d OFFSET %d',
				self::table(),
				PressPrimer_Certificate_Template::table(),
				absint( $recipient_id ),
				absint( $limit ),
				absint( $offset )
			)
		);

		return array_map( [ __CLASS__, 'hydrate' ], (array) $rows );
	}

	/**
	 * One batch of a person's certificates for the privacy tools, oldest
	 * first (2.1): their account's certificates plus one-off certificates
	 * issued to their email address (Feature 2.1-004 FR-007)
	 *
	 * @since 2.1.0
	 *
	 * @param int    $user_id User id (0 when the email has no account).
	 * @param string $email   Email address.
	 * @param int    $limit   Batch size.
	 * @param int    $offset  Row offset.
	 * @return object[] Hydrated rows with a template_title property.
	 */
	public static function get_batch_for_privacy( $user_id, $email, $limit, $offset = 0 ) {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.*, t.title AS template_title FROM %i c LEFT JOIN %i t ON t.id = c.template_id WHERE ( ( %d > 0 AND c.recipient_id = %d ) OR ( c.source_type = 'one_off' AND c.recipient_email = %s ) ) ORDER BY c.id ASC LIMIT %d OFFSET %d",
				self::table(),
				PressPrimer_Certificate_Template::table(),
				absint( $user_id ),
				absint( $user_id ),
				(string) $email,
				absint( $limit ),
				absint( $offset )
			)
		);

		return array_map( [ __CLASS__, 'hydrate' ], (array) $rows );
	}

	/**
	 * Filtered, sorted certificate list for one recipient
	 *
	 * The My Certificates front-end query. Status filtering evaluates
	 * expiry read-time in SQL (UTC now, mirroring effective_status());
	 * both sort orders are separate fully-prepared branches with
	 * hardcoded directions (SQL Security rules).
	 *
	 * @since 1.0.0
	 * @since 2.1.1 Name sort uses the certificate's own name, not only the template's title.
	 *
	 * @param int   $recipient_id Recipient user id.
	 * @param array $args         {
	 *     @type string $status 'all' | 'valid' | 'expired'. Default 'all'.
	 *     @type string $sort   'newest' | 'expiring' | 'name'. Default 'newest'.
	 *     @type int    $limit  Page size. Default 10.
	 *     @type int    $offset Row offset. Default 0.
	 * }
	 * @return object[] Hydrated rows with a template_title property.
	 */
	public static function get_list_for_recipient( $recipient_id, array $args = [] ) {
		global $wpdb;

		$status = isset( $args['status'] ) && in_array( $args['status'], [ 'valid', 'expired' ], true )
			? (string) $args['status']
			: 'all';
		$sort   = isset( $args['sort'] ) && in_array( $args['sort'], [ 'expiring', 'name' ], true )
			? (string) $args['sort']
			: 'newest';
		$limit  = isset( $args['limit'] ) ? absint( $args['limit'] ) : 10;
		$offset = isset( $args['offset'] ) ? absint( $args['offset'] ) : 0;
		$now    = gmdate( 'Y-m-d H:i:s' );

		if ( 'name' === $sort ) {
			// Alphabetical by the name display_title() shows: the title column
			// (the issued certificate's own name), else the template title;
			// rows with neither last.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT c.*, t.title AS template_title FROM %i c LEFT JOIN %i t ON t.id = c.template_id WHERE c.recipient_id = %d AND ( %s = 'all' OR ( %s = 'valid' AND c.status = 'issued' AND ( c.expires_at IS NULL OR c.expires_at > %s ) ) OR ( %s = 'expired' AND c.status = 'issued' AND c.expires_at IS NOT NULL AND c.expires_at <= %s ) ) ORDER BY COALESCE( NULLIF( c.title, '' ), t.title ) IS NULL, COALESCE( NULLIF( c.title, '' ), t.title ) ASC, c.id DESC LIMIT %d OFFSET %d",
					self::table(),
					PressPrimer_Certificate_Template::table(),
					absint( $recipient_id ),
					$status,
					$status,
					$now,
					$status,
					$now,
					$limit,
					$offset
				)
			);
		} elseif ( 'expiring' === $sort ) {
			// Expiring soonest first; never-expiring certificates last.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT c.*, t.title AS template_title FROM %i c LEFT JOIN %i t ON t.id = c.template_id WHERE c.recipient_id = %d AND ( %s = 'all' OR ( %s = 'valid' AND c.status = 'issued' AND ( c.expires_at IS NULL OR c.expires_at > %s ) ) OR ( %s = 'expired' AND c.status = 'issued' AND c.expires_at IS NOT NULL AND c.expires_at <= %s ) ) ORDER BY c.expires_at IS NULL, c.expires_at ASC, c.id DESC LIMIT %d OFFSET %d",
					self::table(),
					PressPrimer_Certificate_Template::table(),
					absint( $recipient_id ),
					$status,
					$status,
					$now,
					$status,
					$now,
					$limit,
					$offset
				)
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT c.*, t.title AS template_title FROM %i c LEFT JOIN %i t ON t.id = c.template_id WHERE c.recipient_id = %d AND ( %s = 'all' OR ( %s = 'valid' AND c.status = 'issued' AND ( c.expires_at IS NULL OR c.expires_at > %s ) ) OR ( %s = 'expired' AND c.status = 'issued' AND c.expires_at IS NOT NULL AND c.expires_at <= %s ) ) ORDER BY c.issued_at DESC, c.id DESC LIMIT %d OFFSET %d",
					self::table(),
					PressPrimer_Certificate_Template::table(),
					absint( $recipient_id ),
					$status,
					$status,
					$now,
					$status,
					$now,
					$limit,
					$offset
				)
			);
		}

		return array_map( [ __CLASS__, 'hydrate' ], (array) $rows );
	}

	/**
	 * Count one recipient's certificates under a status filter
	 *
	 * @since 1.0.0
	 *
	 * @param int    $recipient_id Recipient user id.
	 * @param string $status       'all' | 'valid' | 'expired'.
	 * @return int
	 */
	public static function count_list_for_recipient( $recipient_id, $status = 'all' ) {
		global $wpdb;

		$status = in_array( $status, [ 'valid', 'expired' ], true ) ? (string) $status : 'all';
		$now    = gmdate( 'Y-m-d H:i:s' );

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i c WHERE c.recipient_id = %d AND ( %s = 'all' OR ( %s = 'valid' AND c.status = 'issued' AND ( c.expires_at IS NULL OR c.expires_at > %s ) ) OR ( %s = 'expired' AND c.status = 'issued' AND c.expires_at IS NOT NULL AND c.expires_at <= %s ) )",
				self::table(),
				absint( $recipient_id ),
				$status,
				$status,
				$now,
				$status,
				$now
			)
		);
	}

	/**
	 * A recipient's certificates, most recently earned first
	 *
	 * The user-profile listing (Phase 5B item 9): newest issued_at at
	 * the top, id as the tiebreaker, template titles joined in.
	 * Separate from get_batch_for_recipient because ORDER direction is
	 * never interpolated - each direction is its own prepared statement
	 * (CLAUDE.md SQL rules).
	 *
	 * @since 1.0.0
	 *
	 * @param int $recipient_id Recipient user id.
	 * @param int $limit        Page size.
	 * @param int $offset       Row offset.
	 * @return object[] Hydrated rows with a template_title property.
	 */
	public static function get_recent_for_recipient( $recipient_id, $limit, $offset = 0 ) {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.*, t.title AS template_title FROM %i c LEFT JOIN %i t ON t.id = c.template_id WHERE c.recipient_id = %d ORDER BY c.issued_at DESC, c.id DESC LIMIT %d OFFSET %d',
				self::table(),
				PressPrimer_Certificate_Template::table(),
				absint( $recipient_id ),
				absint( $limit ),
				absint( $offset )
			)
		);

		return array_map( [ __CLASS__, 'hydrate' ], (array) $rows );
	}

	/**
	 * Count a recipient's certificates
	 *
	 * @since 1.0.0
	 *
	 * @param int $recipient_id Recipient user id.
	 * @return int
	 */
	public static function count_for_recipient( $recipient_id ) {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE recipient_id = %d',
				self::table(),
				absint( $recipient_id )
			)
		);
	}

	/**
	 * Count every certificate ever issued
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public static function count_all() {
		global $wpdb;

		list( $scoped, $scope_csv, $issued_by ) = self::scope_bindings( self::scope_for( get_current_user_id() ) );

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE ( %d = 0 OR FIND_IN_SET( COALESCE( issuer_id, 0 ), %s ) OR ( %d > 0 AND issued_by = %d ) )',
				self::table(),
				$scoped,
				$scope_csv,
				$issued_by,
				$issued_by
			)
		);
	}

	/**
	 * Every certificate on the site, unscoped (2.1: the review prompt's
	 * threshold counts the site, not the viewer)
	 *
	 * @since 2.1.0
	 *
	 * @return int
	 */
	public static function count_site() {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) );
	}

	/**
	 * Count certificates issued on or after a UTC cutoff
	 *
	 * @since 1.0.0
	 *
	 * @param string $cutoff UTC MySQL datetime.
	 * @return int
	 */
	public static function count_issued_since( $cutoff ) {
		global $wpdb;

		list( $scoped, $scope_csv, $issued_by ) = self::scope_bindings( self::scope_for( get_current_user_id() ) );

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE issued_at >= %s AND ( %d = 0 OR FIND_IN_SET( COALESCE( issuer_id, 0 ), %s ) OR ( %d > 0 AND issued_by = %d ) )',
				self::table(),
				$cutoff,
				$scoped,
				$scope_csv,
				$issued_by,
				$issued_by
			)
		);
	}

	/**
	 * Count events of one type recorded on or after a UTC cutoff
	 *
	 * Feeds the dashboard's verification counter from wp_ppcert_events.
	 *
	 * @since 1.0.0
	 *
	 * @param string $event_type Event type slug (e.g. 'verified').
	 * @param string $cutoff     UTC MySQL datetime.
	 * @return int
	 */
	public static function count_events_since( $event_type, $cutoff ) {
		global $wpdb;

		list( $scoped, $scope_csv, $issued_by ) = self::scope_bindings( self::scope_for( get_current_user_id() ) );

		// Joined to the certificate so a scope can apply; events never
		// outlive their certificate (delete removes both).
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i e INNER JOIN %i c ON c.id = e.certificate_id WHERE e.event_type = %s AND e.created_at >= %s AND ( %d = 0 OR FIND_IN_SET( COALESCE( c.issuer_id, 0 ), %s ) OR ( %d > 0 AND c.issued_by = %d ) )',
				self::events_table(),
				self::table(),
				sanitize_key( $event_type ),
				$cutoff,
				$scoped,
				$scope_csv,
				$issued_by,
				$issued_by
			)
		);
	}

	/**
	 * Daily issuance counts on or after a UTC cutoff
	 *
	 * Grouped by the UTC calendar day of issued_at; days with no
	 * certificates are absent (the dashboard controller zero-fills).
	 *
	 * @since 1.0.0
	 *
	 * @param string $cutoff UTC MySQL datetime.
	 * @return array Map of 'Y-m-d' => count.
	 */
	public static function get_daily_issue_counts( $cutoff ) {
		global $wpdb;

		list( $scoped, $scope_csv, $issued_by ) = self::scope_bindings( self::scope_for( get_current_user_id() ) );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DATE( issued_at ) AS day, COUNT(*) AS total FROM %i WHERE issued_at >= %s AND ( %d = 0 OR FIND_IN_SET( COALESCE( issuer_id, 0 ), %s ) OR ( %d > 0 AND issued_by = %d ) ) GROUP BY DATE( issued_at ) ORDER BY day ASC',
				self::table(),
				$cutoff,
				$scoped,
				$scope_csv,
				$issued_by,
				$issued_by
			)
		);

		$counts = [];

		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row->day ] = (int) $row->total;
		}

		return $counts;
	}

	/**
	 * Templates ranked by certificates issued
	 *
	 * All-time counts; a NULL title marks a deleted template (the
	 * dashboard labels it). Ties break on template id so the order is
	 * deterministic.
	 *
	 * @since 1.0.0
	 *
	 * @param int $limit Max rows.
	 * @return object[] Rows with template_id, title, total.
	 */
	public static function get_top_templates( $limit ) {
		global $wpdb;

		list( $scoped, $scope_csv, $issued_by ) = self::scope_bindings( self::scope_for( get_current_user_id() ) );

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.template_id, t.title, COUNT(*) AS total FROM %i c LEFT JOIN %i t ON t.id = c.template_id WHERE ( %d = 0 OR FIND_IN_SET( COALESCE( c.issuer_id, 0 ), %s ) OR ( %d > 0 AND c.issued_by = %d ) ) GROUP BY c.template_id, t.title ORDER BY total DESC, c.template_id ASC LIMIT %d',
				self::table(),
				PressPrimer_Certificate_Template::table(),
				$scoped,
				$scope_csv,
				$issued_by,
				$issued_by,
				absint( $limit )
			)
		);
	}

	/**
	 * The source types present among the certificates a user can see
	 *
	 * The Certificates list's source filter offers only these to a
	 * scoped user (2.0, School members); unscoped users keep the full
	 * registry list.
	 *
	 * @since 2.0.0
	 *
	 * @param int $user_id User id.
	 * @return string[] Source type ids, sorted.
	 */
	public static function source_types_for( $user_id ) {
		global $wpdb;

		list( $scoped, $scope_csv, $issued_by ) = self::scope_bindings( self::scope_for( $user_id ) );

		$types = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT source_type FROM %i WHERE ( %d = 0 OR FIND_IN_SET( COALESCE( issuer_id, 0 ), %s ) OR ( %d > 0 AND issued_by = %d ) ) ORDER BY source_type ASC',
				self::table(),
				$scoped,
				$scope_csv,
				$issued_by,
				$issued_by
			)
		);

		$types = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $types ) ) ) );
		sort( $types );

		return $types;
	}

	/**
	 * The certificate scope for a user (2.0, School contract)
	 *
	 * A null scope means unscoped (every certificate). A scope limits the list
	 * query, the dashboard statistics, and per-certificate access to
	 * certificates whose issuer is in `issuer_ids`, plus those the user
	 * issued personally (`issued_by`), so awards from site templates stay
	 * visible to the person who made them.
	 *
	 * @since 2.0.0
	 *
	 * @param int $user_id User id.
	 * @return array|null { issuer_ids: int[], issued_by: int } or null.
	 */
	public static function scope_for( $user_id ) {
		/**
		 * Filters the certificate scope for a user.
		 *
		 * School returns the active issuers a member manages or awards
		 * for, plus the member's own id, for users without
		 * manage_options; null leaves the user unscoped.
		 *
		 * @since 2.0.0
		 *
		 * @param array|null $scope   null, or { issuer_ids: int[], issued_by: int }.
		 * @param int        $user_id User id.
		 */
		return self::normalize_scope( apply_filters( 'ppcert_certificate_scope', null, absint( $user_id ) ) );
	}

	/**
	 * Whether a user may see and act on one certificate under their scope
	 *
	 * @since 2.0.0
	 *
	 * @param object|null $certificate Hydrated certificate row.
	 * @param int         $user_id     User id.
	 * @return bool
	 */
	public static function user_can_access( $certificate, $user_id ) {
		if ( ! $certificate ) {
			return false;
		}

		return self::in_scope( $certificate, self::scope_for( $user_id ) );
	}

	/**
	 * Whether a certificate falls inside a scope
	 *
	 * The row test behind user_can_access() (the user's normal scope)
	 * and the bulk service's per-row check (the job's stored bulk
	 * scope, 2.1).
	 *
	 * @since 2.1.0
	 *
	 * @param object|null $certificate Certificate row.
	 * @param array|null  $scope       null (every certificate) or
	 *                                 { issuer_ids: int[], issued_by: int }.
	 * @return bool
	 */
	public static function in_scope( $certificate, $scope ) {
		if ( ! $certificate ) {
			return false;
		}

		$scope = self::normalize_scope( $scope );

		if ( null === $scope ) {
			return true;
		}

		$issuer_id = ! empty( $certificate->issuer_id ) ? (int) $certificate->issuer_id : 0;
		$issued_by = ! empty( $certificate->issued_by ) ? (int) $certificate->issued_by : 0;

		return ( $issuer_id > 0 && in_array( $issuer_id, $scope['issuer_ids'], true ) )
			|| ( $scope['issued_by'] > 0 && $issued_by === $scope['issued_by'] );
	}

	/**
	 * Normalize a filtered scope value
	 *
	 * @since 2.0.0
	 *
	 * @param mixed $scope Raw filter result.
	 * @return array|null
	 */
	private static function normalize_scope( $scope ) {
		if ( ! is_array( $scope ) ) {
			return null;
		}

		$ids = isset( $scope['issuer_ids'] ) && is_array( $scope['issuer_ids'] ) ? $scope['issuer_ids'] : [];

		return [
			'issuer_ids' => array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ),
			'issued_by'  => isset( $scope['issued_by'] ) ? absint( $scope['issued_by'] ) : 0,
		];
	}

	/**
	 * The prepared-statement bindings for a scope: flag, id list, user
	 *
	 * @since 2.0.0
	 *
	 * @param array|null $scope Normalized scope.
	 * @return array [ int $scoped, string $csv, int $issued_by ]
	 */
	private static function scope_bindings( $scope ) {
		if ( null === $scope ) {
			return [ 0, '', 0 ];
		}

		return [ 1, implode( ',', $scope['issuer_ids'] ), $scope['issued_by'] ];
	}

	/**
	 * Hydrate a raw row: decode the JSON snapshot columns
	 *
	 * Adds `layout_snapshot` and `merge_data` array properties (null when
	 * the column is empty or malformed). The raw *_json strings remain
	 * untouched - the stored snapshot is never rewritten (migrate-on-read
	 * happens in the renderer path, per layout-schema.md).
	 *
	 * @since 1.0.0
	 *
	 * @param object $row Raw wpdb row.
	 * @return object Hydrated row.
	 */
	private static function hydrate( $row ) {
		$row->layout_snapshot = null;
		$row->merge_data      = null;

		if ( ! empty( $row->layout_snapshot_json ) ) {
			$decoded = json_decode( $row->layout_snapshot_json, true );

			if ( is_array( $decoded ) ) {
				$row->layout_snapshot = $decoded;
			}
		}

		if ( ! empty( $row->merge_data_json ) ) {
			$decoded = json_decode( $row->merge_data_json, true );

			if ( is_array( $decoded ) ) {
				$row->merge_data = PressPrimer_Certificate_Text::decode_values( $decoded );
			}
		}

		return $row;
	}
}
