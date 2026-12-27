<?php
/**
 * Merge field registry
 *
 * One registry defines every merge field: the designer palette reads it
 * for labels and samples; the issuance engine reads it to resolve real
 * values into the immutable merge_data_json snapshot.
 *
 * @package PressPrimer_Certificate
 * @subpackage Services
 * @since 1.0.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Merge field registry class
 *
 * Implements Feature 002 FR-001/FR-002/FR-003/FR-005. Core registers the
 * recipient, certificate, and site groups; adapters register source
 * fields and addons extend - all through the same
 * `ppcert_register_merge_fields` filter (HOOKS.md). No DB storage: the
 * registry is code + filters, and resolved values live only in
 * certificate snapshots.
 *
 * Merge data keys are the inner token form (`recipient.display_name`,
 * no braces); the extraction helper strips braces from layout tokens.
 * Unresolvable or errored tokens resolve to "" - certificates never leak
 * template syntax (Edge US-5) - and each failure is recorded for the
 * issuance engine to note in the event meta (FR-005).
 *
 * @since 1.0.0
 */
class PressPrimer_Certificate_Merge_Field_Registry {

	/**
	 * Meta token key grammar (layout-schema.md): lowercase alphanumerics,
	 * underscores, hyphens, max 64 chars
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const META_KEY_PATTERN = '/^[a-z0-9_\-]{1,64}$/';

	/**
	 * Failures recorded by the most recent resolve() call
	 *
	 * Each entry: [ 'token' => string, 'reason' => string ]. The issuance
	 * engine (Prompt 2.1) writes these into the issued event's meta as
	 * resolver_failed notes.
	 *
	 * @since 1.0.0
	 * @var array
	 */
	private static $last_failures = [];

	/**
	 * Get the full field registry for a context
	 *
	 * Defaults plus the `ppcert_register_merge_fields` filter. Entries are
	 * keyed by their token key; malformed filter additions are dropped.
	 *
	 * @since 1.0.0
	 *
	 * @param string $context 'designer' (palette building) or 'issue' (value resolution).
	 * @param array  $args    Optional scoping. 'trigger_types' (string[]) keeps
	 *                        adapter-tagged fields only when their contributing
	 *                        trigger type is listed; untagged (core) fields
	 *                        always pass. Absent = no scoping.
	 * @return array<string,array> Map of token key => field definition.
	 */
	public static function get_fields( $context, $args = [] ) {
		$defaults = self::get_core_fields();

		/** This filter is documented in docs/architecture/HOOKS.md */
		$fields = apply_filters( 'ppcert_register_merge_fields', $defaults, $context );

		if ( ! is_array( $fields ) ) {
			$fields = $defaults;
		}

		$clean = [];

		foreach ( $fields as $key => $field ) {
			// Adapters register group-keyed maps (HOOKS.md example shape:
			// $fields['source']['course_title']); core registers flat
			// token-keyed entries. Accept both, normalizing to flat.
			//
			// A field is detected POSITIVELY - a string top-level 'key'
			// (every field definition carries its token key as a string).
			// Anything else that contains array values is a group, its
			// sub-key NAMES irrelevant. The 1.x absence-of-reserved-keys
			// heuristic silently dropped whole groups whose SUB-KEY was
			// named label/key/resolver (found by a third-party
			// integration, 2026-08-31 - a group registered as
			// $fields['credits']['label'] vanished; Feature 2.0-007
			// FR-003).
			$is_field = is_array( $field ) && isset( $field['key'] ) && is_string( $field['key'] );
			$is_group = false;

			if ( ! $is_field && is_array( $field ) ) {
				foreach ( $field as $sub_field ) {
					if ( is_array( $sub_field ) ) {
						$is_group = true;
						break;
					}
				}
			}

			if ( $is_group ) {
				foreach ( $field as $sub_field ) {
					// A stray scalar in a group drops per-field, never
					// the whole group (Feature 2.0-007 Edge Cases).
					if ( ! is_array( $sub_field ) ) {
						continue;
					}

					$normalized = self::normalize_field( $sub_field, (string) $key );
					if ( null !== $normalized ) {
						$clean[ $normalized['key'] ] = $normalized;
					}
				}
				continue;
			}

			$normalized = self::normalize_field( $field, '' );
			if ( null !== $normalized ) {
				$clean[ $normalized['key'] ] = $normalized;
			}
		}

		if ( isset( $args['trigger_types'] ) && is_array( $args['trigger_types'] ) ) {
			$scope = array_map( 'strval', $args['trigger_types'] );

			$clean = array_filter(
				$clean,
				static function ( $field ) use ( $scope ) {
					// Untagged (core) fields always pass; tagged fields
					// pass when ANY of their contributing trigger types
					// is in scope (shared keys like source.course_title
					// carry every course adapter's tag).
					return empty( $field['trigger_types'] )
						|| array_intersect( $field['trigger_types'], $scope );
				}
			);
		}

		return $clean;
	}

	/**
	 * Get group labels for the palette
	 *
	 * Core group labels plus a readable fallback for any group present in
	 * the registry (adapter/addon groups).
	 *
	 * @since 1.0.0
	 *
	 * @param string $context Registry context.
	 * @return array<string,string> Map of group id => label.
	 */
	public static function get_groups( $context = 'designer' ) {
		$labels = [
			'recipient'   => __( 'Recipient', 'pressprimer-certificate' ),
			'certificate' => __( 'Certificate', 'pressprimer-certificate' ),
			'site'        => __( 'Site', 'pressprimer-certificate' ),
			'source'      => __( 'Source', 'pressprimer-certificate' ),
		];

		foreach ( self::get_fields( $context ) as $field ) {
			if ( ! isset( $labels[ $field['group'] ] ) ) {
				$labels[ $field['group'] ] = ucwords( str_replace( [ '_', '-' ], ' ', $field['group'] ) );
			}
		}

		return $labels;
	}

	/**
	 * Extract the merge tokens used by a layout document
	 *
	 * Walks merge_field elements and returns their tokens in inner form
	 * (braces stripped), unique, in order of first appearance. Used by
	 * the issuance engine to know what to resolve (FR-005).
	 *
	 * @since 1.0.0
	 *
	 * @param array $layout Validated layout document.
	 * @return string[] Token keys, e.g. [ 'recipient.display_name' ].
	 */
	public static function extract_tokens( array $layout ) {
		$tokens = [];

		// Every page of the document (v3 multi-page wraps elements in
		// pages[]; v1/v2 normalize to one page) - a token on ANY page
		// must resolve into the snapshot at issue time.
		$pages = PressPrimer_Certificate_Layout_Validator::layout_pages( $layout );

		/**
		 * Filters the pages whose tokens are snapshotted at issue.
		 *
		 * Lets token extraction see pages an addon stores under the
		 * layout's `ext` key (Educator's wallet card), so their merge
		 * fields resolve into the certificate's snapshot.
		 *
		 * @since 2.1.0
		 *
		 * @param array[] $pages  Element arrays, one per page.
		 * @param array   $layout The layout document.
		 */
		$pages    = apply_filters( 'ppcert_layout_token_pages', $pages, $layout );
		$elements = [];

		foreach ( is_array( $pages ) ? $pages : [] as $page ) {
			if ( is_array( $page ) ) {
				$elements = array_merge( $elements, array_values( $page ) );
			}
		}

		// Inline tokens in text content (schema v2+, Feature 1.1-001):
		// the renderer interpolates them, so issuance must resolve them.
		// v1 documents render text literally and are never scanned.
		$scan_text = isset( $layout['layout_schema_version'] ) && (int) $layout['layout_schema_version'] >= 2;

		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) || ! isset( $element['type'] ) ) {
				continue;
			}

			if ( 'merge_field' === $element['type'] ) {
				$token = isset( $element['props']['token'] ) ? (string) $element['props']['token'] : '';
				$inner = self::strip_braces( $token );

				if ( '' !== $inner && ! in_array( $inner, $tokens, true ) ) {
					$tokens[] = $inner;
				}

				continue;
			}

			if ( $scan_text && 'text' === $element['type'] && isset( $element['props']['content'] ) ) {
				foreach ( self::extract_tokens_from_text( (string) $element['props']['content'] ) as $inner ) {
					if ( ! in_array( $inner, $tokens, true ) ) {
						$tokens[] = $inner;
					}
				}
			}
		}

		return $tokens;
	}

	/**
	 * The inline merge-token grammar embedded in free text
	 *
	 * One pattern for every scan and substitution surface (PDF text
	 * content, email subject/body): {{group.field}} / {{group.meta.key}}
	 * per layout-schema.md "Merge Token Grammar".
	 *
	 * @since 1.1.0
	 * @var string
	 */
	const INLINE_TOKEN_PATTERN = '/\{\{([a-z0-9_]+\.[a-z0-9_.\-]+)\}\}/';

	/**
	 * Extract the merge tokens embedded in a text run
	 *
	 * @since 1.1.0
	 *
	 * @param string $text Text that may contain {{tokens}}.
	 * @return string[] Unique token keys in inner form, in order.
	 */
	public static function extract_tokens_from_text( $text ) {
		if ( ! preg_match_all( self::INLINE_TOKEN_PATTERN, (string) $text, $matches ) ) {
			return [];
		}

		return array_values( array_unique( $matches[1] ) );
	}

	/**
	 * A custom field's key as a readable name (2.2, Feature 2.2-001
	 * FR-002): job_title reads Job Title
	 *
	 * The same rule as metaLabel() in src/designer/schema/metaLabels.js;
	 * tests/fixtures/meta-field-labels.json checks both.
	 *
	 * @since 2.2.0
	 *
	 * @param string $key Meta key.
	 * @return string Name, or the key when nothing readable is left.
	 */
	public static function meta_label( $key ) {
		$words = preg_split( '/[ _\-]+/', (string) $key, -1, PREG_SPLIT_NO_EMPTY );

		if ( empty( $words ) ) {
			return (string) $key;
		}

		return implode(
			' ',
			array_map(
				static function ( $word ) {
					return mb_strtoupper( mb_substr( $word, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $word, 1, null, 'UTF-8' );
				},
				$words
			)
		);
	}

	/**
	 * Display values for the custom fields among some tokens
	 *
	 * For the designer's preview only: certificates print the real value,
	 * or nothing.
	 *
	 * @since 2.2.0
	 *
	 * @param string[] $tokens Token keys.
	 * @return array<string,string> Token key => '[Name]'.
	 */
	public static function meta_labels( array $tokens ) {
		$labels = [];

		foreach ( $tokens as $token ) {
			if ( preg_match( '/^(?:recipient|source)\.meta\.(.+)$/', (string) $token, $matches ) ) {
				$labels[ (string) $token ] = '[' . self::meta_label( $matches[1] ) . ']';
			}
		}

		return $labels;
	}

	/**
	 * Resolve tokens into the merge data snapshot
	 *
	 * Resolves each token via its registered resolver (meta tokens per
	 * FR-003), applies the `ppcert_merge_data` filter, and returns the
	 * map the issuance engine snapshots. Unresolvable or errored tokens
	 * yield "" and are recorded (see get_last_resolution_failures()).
	 *
	 * @since 1.0.0
	 *
	 * @param int      $template_id Template row id.
	 * @param string[] $tokens      Token keys (inner form; braced input tolerated).
	 * @param array    $context     Issuance context (recipient_id, trigger_type,
	 *                              source_ref, source_post_id, credential_id,
	 *                              issued_at, ...).
	 * @return array<string,string> Map of token key => resolved value.
	 */
	public static function resolve( $template_id, array $tokens, array $context ) {
		return self::in_site_language(
			static function () use ( $template_id, $tokens, $context ) {
				return self::resolve_values( $template_id, $tokens, $context );
			}
		);
	}

	/**
	 * Run a callback in the site's language
	 *
	 * An administrator whose profile uses another language must not
	 * change what is printed on someone's certificate.
	 *
	 * @since 2.2.0
	 *
	 * @param callable $callback Returns the values.
	 * @return array
	 */
	private static function in_site_language( callable $callback ) {
		$switched = switch_to_locale( get_locale() );

		try {
			return call_user_func( $callback );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Resolve tokens (see resolve())
	 *
	 * @since 2.2.0 Split from resolve().
	 *
	 * @param int      $template_id Template row id.
	 * @param string[] $tokens      Token keys.
	 * @param array    $context     Issuance context.
	 * @return array<string,string>
	 */
	private static function resolve_values( $template_id, array $tokens, array $context ) {
		self::$last_failures    = [];
		$context['template_id'] = absint( $template_id );

		$fields = self::get_fields( 'issue' );
		$values = [];

		foreach ( $tokens as $raw_token ) {
			$token = self::strip_braces( (string) $raw_token );

			if ( '' === $token || isset( $values[ $token ] ) ) {
				continue;
			}

			// Captured when a held award was earned (2.2, Feature 2.2-004
			// FR-004): the source may have changed since.
			$values[ $token ] = isset( $context['source_values'][ $token ] ) && is_scalar( $context['source_values'][ $token ] )
				? (string) $context['source_values'][ $token ]
				: self::resolve_token( $token, $fields, $context );
		}

		// Typed values (2.1, Feature 2.1-004 FR-008): merge overrides
		// replace resolved values BEFORE the name pass, so a typed course
		// title or name feeds the certificate's name. issue() and the
		// preview route have already limited them to this template's
		// tokens outside certificate.* and site.*.
		if ( isset( $context['merge_overrides'] ) && is_array( $context['merge_overrides'] ) ) {
			foreach ( $context['merge_overrides'] as $token => $value ) {
				if ( array_key_exists( (string) $token, $values ) && is_scalar( $value ) ) {
					$values[ (string) $token ] = (string) $value;
				}
			}
		}

		// Post-pass (Feature 1.1-006): the certificate's own name is the
		// template's name pattern interpolated against everything resolved
		// above, so it resolves LAST and always lands in the snapshot.
		$values['certificate.title'] = self::resolve_title( $context, $values );

		/** This filter is documented in docs/architecture/HOOKS.md */
		$values = apply_filters( 'ppcert_merge_data', $values, $context );
		$values = is_array( $values ) ? $values : [];

		// This award's own values, such as a CSV row's columns (2.2,
		// Feature 2.2-004 FR-005): explicit data wins over everything.
		if ( ! empty( $context['row_values'] ) && is_array( $context['row_values'] ) ) {
			$values = array_merge( $values, $context['row_values'] );
		}

		return $values;
	}

	/**
	 * Every source field as it stands now (Feature 2.2-004 FR-004)
	 *
	 * For an award held for approval: all registered `source.*` fields,
	 * not only the ones the template prints today, plus the source meta
	 * tokens it uses. A field the source doesn't provide is stored empty,
	 * so it can't change later either.
	 *
	 * @since 2.2.0
	 *
	 * @param string[] $tokens  The template's tokens.
	 * @param array    $context Issuance context.
	 * @return array<string,string>
	 */
	public static function source_values( array $tokens, array $context ) {
		return self::in_site_language(
			static function () use ( $tokens, $context ) {
				return self::resolve_source_values( $tokens, $context );
			}
		);
	}

	/**
	 * Resolve the source fields (see source_values())
	 *
	 * @since 2.2.0
	 *
	 * @param string[] $tokens  The template's tokens.
	 * @param array    $context Issuance context.
	 * @return array<string,string>
	 */
	private static function resolve_source_values( array $tokens, array $context ) {
		$failures = self::$last_failures;
		$fields   = self::get_fields( 'issue' );
		$values   = [];

		foreach ( array_unique( array_merge( array_map( 'strval', array_keys( $fields ) ), $tokens ) ) as $token ) {
			if ( 0 === strpos( $token, 'source.' ) ) {
				$values[ $token ] = self::resolve_token( $token, $fields, $context );
			}
		}

		self::$last_failures = $failures;

		return $values;
	}

	/**
	 * Maximum resolved certificate-name length (Feature 1.1-006)
	 *
	 * @since 1.1.0
	 * @var int
	 */
	const TITLE_MAX_LENGTH = 200;

	/**
	 * Resolve the certificate's name from the template's pattern
	 *
	 * `$context['template_settings']['certificate_name']` is the pattern
	 * (merge tokens allowed); interpolated against the already-resolved
	 * map. An empty pattern, or a pattern that resolves to nothing, falls
	 * back to the template title from `$context['template_title']`.
	 *
	 * @since 1.1.0
	 *
	 * @param array $context Issuance context.
	 * @param array $values  Resolved merge values so far.
	 * @return string
	 */
	public static function resolve_title( array $context, array $values ) {
		$pattern = isset( $context['template_settings']['certificate_name'] )
			? trim( (string) $context['template_settings']['certificate_name'] )
			: '';

		$title = '' !== $pattern
			? trim( PressPrimer_Certificate_PDF_Renderer::interpolate_tokens( $pattern, $values ) )
			: '';

		if ( '' === $title ) {
			$title = self::resolve_title_fallback( $context );
		}

		return function_exists( 'mb_substr' )
			? mb_substr( $title, 0, self::TITLE_MAX_LENGTH )
			: substr( $title, 0, self::TITLE_MAX_LENGTH );
	}

	/**
	 * The certificate-name fallback: the template title
	 *
	 * Registered as the field's resolver so the token is never
	 * "unregistered"; resolve() overrides it with the pattern result.
	 *
	 * @since 1.1.0
	 *
	 * @param array $context Issuance context.
	 * @return string
	 */
	public static function resolve_title_fallback( array $context ) {
		return isset( $context['template_title'] ) ? PressPrimer_Certificate_Text::decode( $context['template_title'] ) : '';
	}

	/**
	 * Failures recorded by the most recent resolve() call
	 *
	 * @since 1.0.0
	 *
	 * @return array Entries of [ 'token' => string, 'reason' => string ].
	 */
	public static function get_last_resolution_failures() {
		return self::$last_failures;
	}

	/**
	 * Resolve a single token
	 *
	 * @since 1.0.0
	 *
	 * @param string $token   Token key (inner form).
	 * @param array  $fields  Registry fields for the issue context.
	 * @param array  $context Issuance context.
	 * @return string Resolved value ('' on any failure).
	 */
	private static function resolve_token( $token, $fields, $context ) {
		// Meta tokens: {{group.meta.key}} resolve dynamically (FR-003).
		if ( preg_match( '/^([a-z0-9_]+)\.meta\.(.+)$/', $token, $matches ) ) {
			return self::resolve_meta_token( $token, $matches[1], $matches[2], $context );
		}

		if ( ! isset( $fields[ $token ] ) || ! is_callable( $fields[ $token ]['resolver'] ) ) {
			self::record_failure( $token, 'unregistered' );
			return '';
		}

		try {
			$value = call_user_func( $fields[ $token ]['resolver'], $context );
		} catch ( \Throwable $e ) {
			self::record_failure( $token, 'resolver_failed' );
			return '';
		}

		if ( ! is_scalar( $value ) ) {
			self::record_failure( $token, 'non_scalar' );
			return '';
		}

		return PressPrimer_Certificate_Text::decode( $value );
	}

	/**
	 * Resolve a meta token (FR-003)
	 *
	 * Tokens under recipient.meta.* read user meta (denylist enforced);
	 * source.meta.* reads post meta from the adapter-supplied
	 * source_post_id. Scalar values only; anything else resolves empty.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token   Full token key (for failure notes).
	 * @param string $group   Token group.
	 * @param string $key     Meta key.
	 * @param array  $context Issuance context.
	 * @return string Resolved value ('' on any failure).
	 */
	private static function resolve_meta_token( $token, $group, $key, $context ) {
		if ( ! preg_match( self::META_KEY_PATTERN, $key ) ) {
			self::record_failure( $token, 'invalid_meta_key' );
			return '';
		}

		if ( 'recipient' === $group ) {
			if ( self::is_denylisted_user_meta_key( $key ) ) {
				self::record_failure( $token, 'denylisted' );
				return '';
			}

			$recipient_id = isset( $context['recipient_id'] ) ? absint( $context['recipient_id'] ) : 0;

			if ( $recipient_id < 1 ) {
				self::record_failure( $token, 'missing_recipient' );
				return '';
			}

			$value = get_user_meta( $recipient_id, $key, true );
		} elseif ( 'source' === $group ) {
			$source_post_id = isset( $context['source_post_id'] ) ? absint( $context['source_post_id'] ) : 0;

			if ( $source_post_id < 1 ) {
				self::record_failure( $token, 'missing_source' );
				return '';
			}

			$value = get_post_meta( $source_post_id, $key, true );
		} else {
			self::record_failure( $token, 'unregistered' );
			return '';
		}

		// Scalar-only in 1.0: array/object meta resolves empty.
		if ( ! is_scalar( $value ) ) {
			self::record_failure( $token, 'non_scalar' );
			return '';
		}

		return PressPrimer_Certificate_Text::decode( $value );
	}

	/**
	 * Whether a user meta key is denylisted for certificate resolution
	 *
	 * Keys beginning with an underscore, session tokens, and the
	 * capabilities/user-level keys never resolve (Feature 002 FR-003 and
	 * Security Requirements) - enforced here at resolution and again in
	 * the designer pickers (Prompt 3.4).
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public static function is_denylisted_user_meta_key( $key ) {
		if ( '' === $key || '_' === $key[0] ) {
			return true;
		}

		global $wpdb;
		$prefix = isset( $wpdb->prefix ) ? $wpdb->prefix : 'wp_';

		$denylist = [
			'session_tokens',
			$prefix . 'capabilities',
			$prefix . 'user_level',
		];

		return in_array( $key, $denylist, true );
	}

	/**
	 * Core field definitions (FR-002)
	 *
	 * @since 1.0.0
	 *
	 * @return array<string,array>
	 */
	private static function get_core_fields() {
		return [
			'recipient.display_name'    => [
				'group'    => 'recipient',
				'key'      => 'recipient.display_name',
				'label'    => __( 'Recipient Name', 'pressprimer-certificate' ),
				'sample'   => __( 'Jordan Rivera', 'pressprimer-certificate' ),
				'resolver' => [ __CLASS__, 'resolve_display_name' ],
			],
			'recipient.first_name'      => [
				'group'    => 'recipient',
				'key'      => 'recipient.first_name',
				'label'    => __( 'First Name', 'pressprimer-certificate' ),
				'sample'   => __( 'Jordan', 'pressprimer-certificate' ),
				'resolver' => [ __CLASS__, 'resolve_first_name' ],
			],
			'recipient.last_name'       => [
				'group'    => 'recipient',
				'key'      => 'recipient.last_name',
				'label'    => __( 'Last Name', 'pressprimer-certificate' ),
				'sample'   => __( 'Rivera', 'pressprimer-certificate' ),
				'resolver' => [ __CLASS__, 'resolve_last_name' ],
			],
			'recipient.full_name'       => [
				'group'    => 'recipient',
				'key'      => 'recipient.full_name',
				'label'    => __( 'Full Name', 'pressprimer-certificate' ),
				'sample'   => __( 'Jordan Rivera', 'pressprimer-certificate' ),
				'resolver' => [ __CLASS__, 'resolve_full_name' ],
			],
			'recipient.email'           => [
				'group'    => 'recipient',
				'key'      => 'recipient.email',
				'label'    => __( 'Email', 'pressprimer-certificate' ),
				'sample'   => 'jordan@example.com',
				'resolver' => [ __CLASS__, 'resolve_email' ],
			],
			'certificate.issue_date'    => [
				'group'    => 'certificate',
				'key'      => 'certificate.issue_date',
				'label'    => __( 'Issue Date', 'pressprimer-certificate' ),
				'sample'   => __( 'June 12, 2026', 'pressprimer-certificate' ),
				'resolver' => [ __CLASS__, 'resolve_issue_date' ],
			],
			'certificate.credential_id' => [
				'group'    => 'certificate',
				'key'      => 'certificate.credential_id',
				'label'    => __( 'Credential ID', 'pressprimer-certificate' ),
				'sample'   => '7Q4M-K9P2-XT3A',
				'resolver' => [ __CLASS__, 'resolve_credential_id' ],
			],
			'certificate.issuer_name'   => [
				'group'    => 'certificate',
				'key'      => 'certificate.issuer_name',
				'label'    => __( 'Issuer Name', 'pressprimer-certificate' ),
				'sample'   => __( 'Sunrise Training Academy', 'pressprimer-certificate' ),
				'resolver' => [ __CLASS__, 'resolve_issuer_name' ],
			],
			'certificate.expiry_date'   => [
				'group'    => 'certificate',
				'key'      => 'certificate.expiry_date',
				'label'    => __( 'Expiry Date', 'pressprimer-certificate' ),
				'sample'   => __( 'June 12, 2028', 'pressprimer-certificate' ),
				'resolver' => [ __CLASS__, 'resolve_expiry_date' ],
			],
			'certificate.title'         => [
				'group'    => 'certificate',
				'key'      => 'certificate.title',
				'label'    => __( 'Display Name', 'pressprimer-certificate' ),
				'sample'   => __( 'Certificate of Completion', 'pressprimer-certificate' ),
				// Placeholder resolver: resolve() computes the real value
				// LAST from the template's name pattern (Feature 1.1-006).
				'resolver' => [ __CLASS__, 'resolve_title_fallback' ],
			],
			'site.name'                 => [
				'group'    => 'site',
				'key'      => 'site.name',
				'label'    => __( 'Site Name', 'pressprimer-certificate' ),
				'sample'   => __( 'Sunrise Training Academy', 'pressprimer-certificate' ),
				'resolver' => [ __CLASS__, 'resolve_site_name' ],
			],
			'site.tagline'              => [
				'group'    => 'site',
				'key'      => 'site.tagline',
				'label'    => __( 'Site Tagline', 'pressprimer-certificate' ),
				'sample'   => __( 'Learn. Grow. Achieve.', 'pressprimer-certificate' ),
				'resolver' => [ __CLASS__, 'resolve_site_tagline' ],
			],
			'site.url'                  => [
				'group'    => 'site',
				'key'      => 'site.url',
				'label'    => __( 'Site URL', 'pressprimer-certificate' ),
				'sample'   => 'https://example.com',
				'resolver' => [ __CLASS__, 'resolve_site_url' ],
			],
		];
	}

	/*
	 * ------------------------------------------------------------------
	 * Core resolvers. Each receives the issuance context (FR-001).
	 * ------------------------------------------------------------------
	 */

	/**
	 * Resolve recipient display name.
	 *
	 * @since 1.0.0
	 *
	 * @param array $context Issuance context.
	 * @return string
	 */
	public static function resolve_display_name( array $context ) {
		$user = self::get_recipient( $context );
		return $user ? (string) $user->display_name : '';
	}

	/**
	 * Resolve recipient first name.
	 *
	 * @since 1.0.0
	 *
	 * @param array $context Issuance context.
	 * @return string
	 */
	public static function resolve_first_name( array $context ) {
		$user = self::get_recipient( $context );
		return $user ? (string) $user->first_name : '';
	}

	/**
	 * Resolve recipient last name.
	 *
	 * @since 1.0.0
	 *
	 * @param array $context Issuance context.
	 * @return string
	 */
	public static function resolve_last_name( array $context ) {
		$user = self::get_recipient( $context );
		return $user ? (string) $user->last_name : '';
	}

	/**
	 * Resolve recipient full name: first + last, display_name fallback
	 * (Feature 002 Edge Cases).
	 *
	 * @since 1.0.0
	 *
	 * @param array $context Issuance context.
	 * @return string
	 */
	public static function resolve_full_name( array $context ) {
		// One-off certificates (2.1): the typed name, exactly as typed.
		$one_off = self::get_one_off_recipient( $context );

		if ( null !== $one_off ) {
			return $one_off['name'];
		}

		$user = self::get_recipient( $context );

		if ( ! $user ) {
			return '';
		}

		$full = trim( (string) $user->first_name . ' ' . (string) $user->last_name );

		return '' !== $full ? $full : (string) $user->display_name;
	}

	/**
	 * Resolve recipient email.
	 *
	 * @since 1.0.0
	 *
	 * @param array $context Issuance context.
	 * @return string
	 */
	public static function resolve_email( array $context ) {
		$user = self::get_recipient( $context );
		return $user ? (string) $user->user_email : '';
	}

	/**
	 * Resolve the issue date: site date format, from the UTC issued_at
	 * (CLAUDE.md Datetime Standard: UTC in, localized out).
	 *
	 * @since 1.0.0
	 *
	 * @param array $context Issuance context.
	 * @return string
	 */
	public static function resolve_issue_date( array $context ) {
		$issued_at = isset( $context['issued_at'] ) ? (string) $context['issued_at'] : '';

		if ( '' === $issued_at ) {
			return '';
		}

		return PressPrimer_Certificate_Text::format_date( $issued_at );
	}

	/**
	 * Resolve the credential ID in display form (XXXX-XXXX-XXXX) - the
	 * printed certificate shows the human-formatted grouping, or a pattern
	 * ID's display form (2.1, `credential_display` in the context).
	 *
	 * @since 1.0.0
	 *
	 * @param array $context Issuance context.
	 * @return string
	 */
	public static function resolve_credential_id( array $context ) {
		$credential_id = isset( $context['credential_id'] ) ? (string) $context['credential_id'] : '';

		if ( '' === $credential_id ) {
			return '';
		}

		return PressPrimer_Certificate_Credential_ID_Service::format_display(
			$credential_id,
			isset( $context['credential_display'] ) ? (string) $context['credential_display'] : ''
		);
	}

	/**
	 * Resolve the issuer name: site name by default; an issuer entity
	 * fills this same field through `ppcert_issuer_name` (2.1: School's
	 * organization name for organization templates), so it is snapshotted
	 * at issue and the PDF, emails, and verification agree.
	 *
	 * @since 1.0.0
	 * @since 2.1.0 The ppcert_issuer_name filter.
	 *
	 * @param array $context Issuance context (template_id, issuer_id, ...).
	 * @return string
	 */
	public static function resolve_issuer_name( array $context ) {
		return self::issuer_name( $context );
	}

	/**
	 * The issuer name for a context (merge field and email token)
	 *
	 * @since 2.1.0
	 *
	 * @param array $context template_id, issuer_id, and the caller's keys
	 *                       (certificate_id for emails, test for tests).
	 * @return string Plain text.
	 */
	public static function issuer_name( array $context ) {
		/**
		 * Filters the issuer name printed on certificates and in emails.
		 *
		 * @since 2.1.0
		 *
		 * @param string $name    Default: the site name.
		 * @param array  $context template_id, issuer_id (0 for site
		 *                        templates), and the caller's keys.
		 */
		$default = PressPrimer_Certificate_Text::site_name();
		$name    = apply_filters( 'ppcert_issuer_name', $default, $context );

		if ( $name === $default || ! is_string( $name ) ) {
			return $default;
		}

		return PressPrimer_Certificate_Text::decode( sanitize_text_field( $name ) );
	}

	/**
	 * Resolve the expiry date: empty in free issuance (the field exists so
	 * addons need no new token).
	 *
	 * @since 1.0.0
	 *
	 * @param array $context Issuance context.
	 * @return string
	 */
	public static function resolve_expiry_date( array $context ) {
		$expires_at = isset( $context['expires_at'] ) ? (string) $context['expires_at'] : '';

		if ( '' === $expires_at ) {
			return '';
		}

		// UTC in, localized out (CLAUDE.md Datetime Standard).
		return PressPrimer_Certificate_Text::format_date( $expires_at );
	}

	/**
	 * Resolve the site name.
	 *
	 * @since 1.0.0
	 *
	 * @param array $context Issuance context.
	 * @return string
	 */
	public static function resolve_site_name( array $context ) {
		return (string) get_bloginfo( 'name' );
	}

	/**
	 * Resolve the site tagline.
	 *
	 * @since 1.0.0
	 *
	 * @param array $context Issuance context.
	 * @return string
	 */
	public static function resolve_site_tagline( array $context ) {
		return (string) get_bloginfo( 'description' );
	}

	/**
	 * Resolve the site URL.
	 *
	 * @since 1.0.0
	 *
	 * @param array $context Issuance context.
	 * @return string
	 */
	public static function resolve_site_url( array $context ) {
		return (string) get_bloginfo( 'url' );
	}

	/*
	 * ------------------------------------------------------------------
	 * Internals.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Get the recipient user object from the context.
	 *
	 * @since 1.0.0
	 *
	 * @param array $context Issuance context.
	 * @return WP_User|object|false User, a one-off stand-in (2.1), or false.
	 */
	private static function get_recipient( array $context ) {
		$recipient_id = isset( $context['recipient_id'] ) ? absint( $context['recipient_id'] ) : 0;

		if ( $recipient_id > 0 ) {
			return get_userdata( $recipient_id );
		}

		// One-off certificates (2.1): the typed recipient stands in for an
		// account, with the properties the recipient resolvers read.
		$one_off = self::get_one_off_recipient( $context );

		if ( null === $one_off ) {
			return false;
		}

		return (object) [
			'display_name' => $one_off['name'],
			'first_name'   => $one_off['first_name'],
			'last_name'    => $one_off['last_name'],
			'user_email'   => $one_off['email'],
		];
	}

	/**
	 * The one-off recipient from the context, or null
	 *
	 * Only issue() sets `recipient`, for source_type one_off with no
	 * account (Feature 2.1-004 FR-007).
	 *
	 * @since 2.1.0
	 *
	 * @param array $context Issuance context.
	 * @return array|null { name, email, first_name, last_name }.
	 */
	private static function get_one_off_recipient( array $context ) {
		if ( empty( $context['recipient'] ) || ! is_array( $context['recipient'] ) || ! empty( $context['recipient_id'] ) ) {
			return null;
		}

		$recipient = $context['recipient'];

		if ( ! isset( $recipient['name'] ) || '' === (string) $recipient['name'] ) {
			return null;
		}

		return [
			'name'       => (string) $recipient['name'],
			'email'      => isset( $recipient['email'] ) ? (string) $recipient['email'] : '',
			'first_name' => isset( $recipient['first_name'] ) ? (string) $recipient['first_name'] : '',
			'last_name'  => isset( $recipient['last_name'] ) ? (string) $recipient['last_name'] : '',
		];
	}

	/**
	 * Strip token braces: '{{recipient.display_name}}' => 'recipient.display_name'.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token Token in either form.
	 * @return string Inner token key.
	 */
	private static function strip_braces( $token ) {
		return trim( str_replace( [ '{{', '}}' ], '', trim( $token ) ) );
	}

	/**
	 * Normalize a field definition; null when malformed.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $field Raw field definition.
	 * @param string $group Group hint when registered group-keyed.
	 * @return array|null
	 */
	private static function normalize_field( $field, $group ) {
		if ( ! is_array( $field ) ) {
			return null;
		}

		$key = isset( $field['key'] ) ? (string) $field['key'] : '';

		if ( '' === $key ) {
			return null;
		}

		$field_group = isset( $field['group'] ) ? (string) $field['group'] : $group;

		if ( '' === $field_group ) {
			$parts       = explode( '.', $key );
			$field_group = $parts[0];
		}

		// Empty = core field (always in scope); adapters tag their
		// fields with their trigger type id(s) for designer scoping. A
		// key shared by several trigger types (source.course_title
		// across course adapters) carries all of their tags.
		$trigger_types = [];

		if ( isset( $field['trigger_types'] ) && is_array( $field['trigger_types'] ) ) {
			$trigger_types = array_values( array_filter( array_map( 'strval', $field['trigger_types'] ) ) );
		} elseif ( isset( $field['trigger_type'] ) && is_string( $field['trigger_type'] ) && '' !== $field['trigger_type'] ) {
			$trigger_types = [ $field['trigger_type'] ];
		}

		return [
			'group'         => $field_group,
			'key'           => $key,
			'label'         => isset( $field['label'] ) ? (string) $field['label'] : $key,
			'sample'        => isset( $field['sample'] ) && is_scalar( $field['sample'] ) ? (string) $field['sample'] : '',
			'resolver'      => isset( $field['resolver'] ) && is_callable( $field['resolver'] ) ? $field['resolver'] : null,
			'trigger_types' => $trigger_types,
		];
	}

	/**
	 * Record a resolution failure.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token  Token key.
	 * @param string $reason Failure reason slug.
	 */
	private static function record_failure( $token, $reason ) {
		self::$last_failures[] = [
			'token'  => $token,
			'reason' => $reason,
		];
	}
}
