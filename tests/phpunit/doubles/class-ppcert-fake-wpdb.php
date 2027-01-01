<?php
/**
 * Fake wpdb
 *
 * An in-memory stand-in for $wpdb supporting exactly the query shapes the
 * plugin's models and issuance service use. Unrecognized queries throw -
 * a test can never silently pass against an unsupported pattern. Real-DB
 * behavior is additionally verified live on the dev site per prompt.
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 1.0.0
 */

/**
 * Fake wpdb class
 *
 * @since 1.0.0
 */
class PPCert_Fake_WPDB {

	/**
	 * The users table name (bulk lookups read $GLOBALS['ppcert_test_users']).
	 *
	 * @var string
	 */
	public $users = 'wp_users';

	/**
	 * Table prefix, like the real thing.
	 *
	 * @var string
	 */
	public $prefix = 'wp_';

	/**
	 * Core meta table names, like the real thing.
	 *
	 * @var string
	 */
	public $usermeta = 'wp_usermeta';

	/**
	 * Core post meta table name.
	 *
	 * @var string
	 */
	public $postmeta = 'wp_postmeta';

	/**
	 * Core options table name. The migration lock's direct queries
	 * (2.1.1) are served from $GLOBALS['ppcert_test_options'], the same
	 * store the get_option() stub reads.
	 *
	 * @var string
	 */
	public $options = 'wp_options';

	/**
	 * Core comments table name (the Tutor adapter reads it).
	 *
	 * @var string
	 */
	public $comments = 'wp_comments';

	/**
	 * Core posts table name (the School directory-page lookup reads it).
	 *
	 * @var string
	 */
	public $posts = 'wp_posts';

	/**
	 * Last auto-increment id from insert().
	 *
	 * @var int
	 */
	public $insert_id = 0;

	/**
	 * Test knob: fail this many upcoming insert() calls.
	 *
	 * @var int
	 */
	public $force_insert_failures = 0;

	/**
	 * Row storage: table => id => row (array).
	 *
	 * @var array
	 */
	private $tables = [];

	/**
	 * Registered table schemas: table => [ column => type ] (2.0,
	 * migrator tests; types since 2.1.0). Populated by the bootstrap's
	 * dbDelta shim; answers the migrator's SHOW TABLES / SHOW COLUMNS
	 * checks. A column registered by name only has type ''.
	 *
	 * @var array
	 */
	private $schemas = [];

	/**
	 * Registered index names per table (2.1.0, schema parity tests).
	 *
	 * @var array
	 */
	private $indexes = [];

	/**
	 * Auto-increment counters per table.
	 *
	 * @var array
	 */
	private $auto_increment = [];

	/**
	 * Seed a row directly (test setup).
	 *
	 * @param string $table Full table name.
	 * @param array  $row   Row data; id auto-assigned when absent.
	 * @return int Row id.
	 */
	public function seed_row( $table, array $row ) {
		if ( ! isset( $row['id'] ) ) {
			$this->auto_increment[ $table ] = ( isset( $this->auto_increment[ $table ] ) ? $this->auto_increment[ $table ] : 0 ) + 1;
			$row['id']                      = $this->auto_increment[ $table ];
		} else {
			$this->auto_increment[ $table ] = max(
				isset( $this->auto_increment[ $table ] ) ? $this->auto_increment[ $table ] : 0,
				(int) $row['id']
			);
		}

		$this->tables[ $table ][ $row['id'] ] = $row;

		return (int) $row['id'];
	}

	/**
	 * All rows of a table (test assertions).
	 *
	 * @param string $table Full table name.
	 * @return array[] Rows.
	 */
	public function rows( $table ) {
		return isset( $this->tables[ $table ] ) ? array_values( $this->tables[ $table ] ) : [];
	}

	/**
	 * Register a table schema (the bootstrap dbDelta shim's "CREATE TABLE").
	 *
	 * Columns are listed by name, or as name => type (lowercase, as SHOW
	 * COLUMNS reports it). Re-registering merges: new columns are added
	 * (dbDelta's ADD COLUMN) and a typed entry replaces the stored type
	 * (dbDelta's CHANGE COLUMN), unless $keep_types is set - the knob
	 * migrator tests use to simulate a CHANGE COLUMN that silently
	 * failed. Index names merge the same way.
	 *
	 * @param string $table      Full table name.
	 * @param array  $columns    Column names, or name => type.
	 * @param array  $indexes    Index names (2.1.0).
	 * @param bool   $keep_types Keep existing columns' types (2.1.0).
	 * @return void
	 */
	public function register_table( $table, array $columns, array $indexes = [], $keep_types = false ) {
		$schema = isset( $this->schemas[ $table ] ) ? $this->schemas[ $table ] : [];

		foreach ( $columns as $key => $value ) {
			$name = is_int( $key ) ? (string) $value : (string) $key;
			$type = is_int( $key ) ? null : strtolower( (string) $value );

			if ( ! isset( $schema[ $name ] ) ) {
				$schema[ $name ] = null === $type ? '' : $type;
			} elseif ( null !== $type && ! $keep_types ) {
				$schema[ $name ] = $type;
			}
		}

		$this->schemas[ $table ] = $schema;

		$existing                = isset( $this->indexes[ $table ] ) ? $this->indexes[ $table ] : [];
		$this->indexes[ $table ] = array_values( array_unique( array_merge( $existing, $indexes ) ) );
	}

	/**
	 * Forget a table's schema and rows (tests simulating a dropped table).
	 *
	 * @param string $table Full table name.
	 * @return void
	 */
	public function drop_table( $table ) {
		unset( $this->schemas[ $table ], $this->tables[ $table ], $this->indexes[ $table ] );
	}

	/**
	 * Registered column names of a table (test assertions).
	 *
	 * @param string $table Full table name.
	 * @return string[] Column names; empty when unregistered.
	 */
	public function table_columns( $table ) {
		return isset( $this->schemas[ $table ] ) ? array_keys( $this->schemas[ $table ] ) : [];
	}

	/**
	 * Registered column types of a table (2.1.0, test assertions).
	 *
	 * @param string $table Full table name.
	 * @return array<string,string> Column => lowercase type ('' when untyped).
	 */
	public function table_column_types( $table ) {
		return isset( $this->schemas[ $table ] ) ? $this->schemas[ $table ] : [];
	}

	/**
	 * Registered index names of a table (2.1.0, test assertions).
	 *
	 * @param string $table Full table name.
	 * @return string[] Index names.
	 */
	public function table_indexes( $table ) {
		return isset( $this->indexes[ $table ] ) ? $this->indexes[ $table ] : [];
	}

	/**
	 * Mutate a stored row directly (test setup, e.g. simulate an edit).
	 *
	 * @param string $table   Full table name.
	 * @param int    $id      Row id.
	 * @param array  $changes Column changes.
	 * @return void
	 */
	public function mutate_row( $table, $id, array $changes ) {
		if ( isset( $this->tables[ $table ][ $id ] ) ) {
			$this->tables[ $table ][ $id ] = array_merge( $this->tables[ $table ][ $id ], $changes );
		}
	}

	/**
	 * wpdb::insert().
	 *
	 * Enforces the credential_id unique key on the certificates table so
	 * collision-retry behavior is exercisable.
	 *
	 * @param string $table  Table name.
	 * @param array  $data   Column data.
	 * @param array  $format Value formats (unused).
	 * @return int|false Rows inserted, or false.
	 */
	public function insert( $table, $data, $format = [] ) {
		if ( $this->force_insert_failures > 0 ) {
			$this->force_insert_failures--;
			return false;
		}

		if ( isset( $data['credential_id'] ) ) {
			foreach ( $this->rows( $table ) as $row ) {
				if ( isset( $row['credential_id'] ) && $row['credential_id'] === $data['credential_id'] ) {
					return false; // Unique key violation.
				}
			}
		}

		$this->auto_increment[ $table ] = ( isset( $this->auto_increment[ $table ] ) ? $this->auto_increment[ $table ] : 0 ) + 1;
		$data['id']                     = $this->auto_increment[ $table ];
		$this->tables[ $table ][ $data['id'] ] = $data;
		$this->insert_id                = $data['id'];

		return 1;
	}

	/**
	 * wpdb::update() with a simple equality where.
	 *
	 * @param string $table        Table name.
	 * @param array  $data         Column changes.
	 * @param array  $where        Equality conditions.
	 * @param array  $format       Value formats (unused).
	 * @param array  $where_format Where formats (unused).
	 * @return int Rows updated.
	 */
	public function update( $table, $data, $where, $format = [], $where_format = [] ) {
		$count = 0;

		foreach ( $this->rows( $table ) as $row ) {
			$match = true;

			foreach ( $where as $column => $value ) {
				if ( ! isset( $row[ $column ] ) || (string) $row[ $column ] !== (string) $value ) {
					$match = false;
					break;
				}
			}

			if ( $match ) {
				$this->tables[ $table ][ $row['id'] ] = array_merge( $row, $data );
				$count++;
			}
		}

		return $count;
	}

	/**
	 * wpdb::delete() with a simple equality where.
	 *
	 * @param string $table        Table name.
	 * @param array  $where        Equality conditions.
	 * @param array  $where_format Where formats (unused).
	 * @return int Rows deleted.
	 */
	public function delete( $table, $where, $where_format = [] ) {
		$count = 0;

		foreach ( $this->rows( $table ) as $row ) {
			$match = true;

			foreach ( $where as $column => $value ) {
				if ( ! isset( $row[ $column ] ) || (string) $row[ $column ] !== (string) $value ) {
					$match = false;
					break;
				}
			}

			if ( $match ) {
				unset( $this->tables[ $table ][ $row['id'] ] );
				$count++;
			}
		}

		return $count;
	}

	/**
	 * wpdb::prepare() - encodes the query and args for the router.
	 *
	 * @param string $query SQL with placeholders.
	 * @param mixed  ...$args Placeholder values.
	 * @return string Encoded routing payload.
	 */
	public function prepare( $query, ...$args ) {
		// Like the real thing: a single array argument is the arg list.
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = array_values( $args[0] );
		}

		return wp_json_encode(
			[
				'q'    => $query,
				'args' => $args,
			]
		);
	}

	/**
	 * wpdb::esc_like() - escape LIKE wildcards, like the real thing.
	 *
	 * @param string $text Raw text.
	 * @return string Escaped text.
	 */
	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}

	/**
	 * wpdb::get_charset_collate() - empty in the fake (the schema SQL is
	 * parsed by the bootstrap's dbDelta shim, which ignores the clause).
	 *
	 * @return string
	 */
	public function get_charset_collate() {
		return '';
	}

	/**
	 * wpdb::get_var() - first column of the first matching row.
	 *
	 * @param string $prepared Encoded payload from prepare().
	 * @return string|null Value or null.
	 * @throws RuntimeException On an unsupported query shape.
	 */
	public function get_var( $prepared ) {
		// Literal server-variable reads carry no placeholders and are not
		// prepared (Educator's batch storage guard, 2.0.2).
		if ( 'SELECT @@max_allowed_packet' === $prepared ) {
			return isset( $GLOBALS['ppcert_test_max_allowed_packet'] ) ? (int) $GLOBALS['ppcert_test_max_allowed_packet'] : 1073741824;
		}

		$matches = $this->run_query( $prepared );

		if ( empty( $matches ) ) {
			return null;
		}

		$first = array_values( (array) $matches[0] );

		return isset( $first[0] ) ? (string) $first[0] : null;
	}

	/**
	 * wpdb::get_row() - routes the known query shapes.
	 *
	 * @param string $prepared Encoded payload from prepare().
	 * @return object|null Row object or null.
	 * @throws RuntimeException On an unsupported query shape.
	 */
	public function get_row( $prepared ) {
		$matches = $this->run_query( $prepared );

		return empty( $matches ) ? null : (object) $matches[0];
	}

	/**
	 * wpdb::get_results() - routes the known query shapes.
	 *
	 * @param string $prepared Encoded payload from prepare().
	 * @return object[] Row objects.
	 * @throws RuntimeException On an unsupported query shape.
	 */
	public function get_results( $prepared ) {
		return array_map(
			static function ( $row ) {
				return (object) $row;
			},
			$this->run_query( $prepared )
		);
	}

	/**
	 * wpdb::get_col() - first column of each matching row.
	 *
	 * @param string $prepared Encoded payload from prepare().
	 * @return array Column values.
	 * @throws RuntimeException On an unsupported query shape.
	 */
	public function get_col( $prepared ) {
		$payload = json_decode( (string) $prepared, true );

		// Setup checklist: pages with the My Certificates block (2.2).
		if ( is_array( $payload ) && 0 === strpos( $payload['q'], "SELECT ID FROM %i WHERE post_status = 'publish'" ) ) {
			return isset( $GLOBALS['ppcert_test_my_certificates_pages'] ) ? $GLOBALS['ppcert_test_my_certificates_pages'] : [];
		}

		// Bulk action service: the names of stored jobs (2.2).
		if ( is_array( $payload ) && 'SELECT option_name FROM %i WHERE option_name LIKE %s' === $payload['q'] ) {
			$prefix = stripslashes( rtrim( (string) $payload['args'][1], '%' ) );

			return array_values(
				array_filter(
					array_map( 'strval', array_keys( (array) $GLOBALS['ppcert_test_options'] ) ),
					static function ( $name ) use ( $prefix ) {
						return 0 === strpos( $name, $prefix );
					}
				)
			);
		}

		return array_map(
			static function ( $row ) {
				$values = array_values( (array) $row );
				return isset( $values[0] ) ? $values[0] : null;
			},
			$this->run_query( $prepared )
		);
	}

	/**
	 * wpdb::query() - supports the event pruner's batched DELETE.
	 *
	 * @param string $prepared Encoded payload from prepare().
	 * @return int Rows affected.
	 * @throws RuntimeException On an unsupported query shape.
	 */
	public function query( $prepared ) {
		$payload = json_decode( (string) $prepared, true );

		if ( ! is_array( $payload ) || ! isset( $payload['q'], $payload['args'] ) ) {
			throw new RuntimeException( 'PPCert_Fake_WPDB: unprepared query: ' . (string) $prepared );
		}

		$query = $payload['q'];
		$args  = $payload['args'];
		$table = isset( $args[0] ) ? (string) $args[0] : '';

		// Migration lock (2.1.1): INSERT IGNORE creates the row only when
		// absent. $GLOBALS['ppcert_test_before_lock_insert'] runs first,
		// standing in for a request that finishes in the meantime.
		if ( "INSERT IGNORE INTO %i ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )" === $query ) {
			if ( isset( $GLOBALS['ppcert_test_before_lock_insert'] ) && is_callable( $GLOBALS['ppcert_test_before_lock_insert'] ) ) {
				call_user_func( $GLOBALS['ppcert_test_before_lock_insert'] );
			}

			if ( isset( $GLOBALS['ppcert_test_options'] ) && array_key_exists( (string) $args[1], (array) $GLOBALS['ppcert_test_options'] ) ) {
				return 0;
			}

			$GLOBALS['ppcert_test_options'][ (string) $args[1] ] = (string) $args[2];

			return 1;
		}

		// Migration lock: compare-and-swap takeover of an abandoned lock.
		if ( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s' === $query ) {
			$name = (string) $args[2];

			if ( ! isset( $GLOBALS['ppcert_test_options'][ $name ] ) || (string) $GLOBALS['ppcert_test_options'][ $name ] !== (string) $args[3] ) {
				return 0;
			}

			$GLOBALS['ppcert_test_options'][ $name ] = (string) $args[1];

			return 1;
		}

		// Migration lock: release only a row still carrying the value.
		if ( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s' === $query ) {
			$name = (string) $args[1];

			if ( ! isset( $GLOBALS['ppcert_test_options'][ $name ] ) || (string) $GLOBALS['ppcert_test_options'][ $name ] !== (string) $args[2] ) {
				return 0;
			}

			unset( $GLOBALS['ppcert_test_options'][ $name ] );

			return 1;
		}

		// Enterprise Audit_Service::update_event_meta.
		if ( 'UPDATE %i SET meta_json = %s WHERE id = %d' === $query ) {
			$id = (int) $args[2];

			foreach ( $this->rows( $table ) as $row ) {
				if ( (int) $row['id'] === $id ) {
					$this->mutate_row( $table, $id, [ 'meta_json' => $args[1] ] );

					return 1;
				}
			}

			return 0;
		}

		// Event pruner: DELETE prunable rows older than the cutoff.
		if ( false !== strpos( $query, "DELETE FROM %i WHERE event_type IN ( 'verified', 'viewed' ) AND created_at < %s LIMIT %d" ) ) {
			$cutoff  = (string) $args[1];
			$limit   = (int) $args[2];
			$rows    = $this->rows( $table );
			$deleted = 0;

			foreach ( $rows as $row ) {
				if ( $deleted >= $limit ) {
					break;
				}

				if ( in_array( $row['event_type'], [ 'verified', 'viewed' ], true )
					&& isset( $row['created_at'] ) && $row['created_at'] < $cutoff ) {
					unset( $this->tables[ $table ][ $row['id'] ] );
					++$deleted;
				}
			}

			return $deleted;
		}

		// Enterprise audit pruning: one category prefix, or the rows whose
		// prefix is not any known category (a fixed list of NOT LIKE
		// placeholders), older than the cutoff, batched.
		if ( 'DELETE FROM %i WHERE event_type LIKE %s AND created_at < %s LIMIT %d' === $query
			|| ( 0 === strpos( $query, 'DELETE FROM %i WHERE created_at < %s' ) && false !== strpos( $query, 'event_type NOT LIKE %s' ) ) ) {
			$by_prefix = 0 === strpos( $query, 'DELETE FROM %i WHERE event_type LIKE %s' );
			$cutoff    = $by_prefix ? (string) $args[2] : (string) $args[1];
			$limit     = (int) $args[ count( $args ) - 1 ];
			$prefix    = $by_prefix ? $this->like_to_substring( (string) $args[1] ) : '';
			$excluded  = $by_prefix ? [] : array_map( [ $this, 'like_to_substring' ], array_slice( $args, 2, count( $args ) - 3 ) );
			$deleted   = 0;

			foreach ( $this->rows( $table ) as $row ) {
				if ( $deleted >= $limit ) {
					break;
				}

				if ( (string) $row['created_at'] >= $cutoff ) {
					continue;
				}

				$type = (string) $row['event_type'];

				if ( $by_prefix ) {
					$match = 0 === strpos( $type, $prefix );
				} else {
					$match = true;
					foreach ( $excluded as $ex ) {
						if ( 0 === strpos( $type, $ex ) ) {
							$match = false;
							break;
						}
					}
				}

				if ( $match ) {
					unset( $this->tables[ $table ][ $row['id'] ] );
					++$deleted;
				}
			}

			return $deleted;
		}

		// Enterprise audit purge: everything before the purge row.
		if ( 'DELETE FROM %i WHERE id < %d' === $query ) {
			$before  = (int) $args[1];
			$deleted = 0;

			foreach ( $this->rows( $table ) as $row ) {
				if ( (int) $row['id'] < $before ) {
					unset( $this->tables[ $table ][ $row['id'] ] );
					++$deleted;
				}
			}

			return $deleted;
		}

		throw new RuntimeException( 'PPCert_Fake_WPDB: unsupported query() shape: ' . $query );
	}

	/**
	 * Read queries executed (test instrumentation, e.g. asserting the
	 * checksum gate reaches the endpoint before any DB work).
	 *
	 * @var int
	 */
	public $read_queries = 0;

	/**
	 * Route a prepared query to matching rows.
	 *
	 * @param string $prepared Encoded payload.
	 * @return array[] Matching rows in id order.
	 * @throws RuntimeException On an unsupported query shape.
	 */
	private function run_query( $prepared ) {
		$this->read_queries++;
		$payload = json_decode( (string) $prepared, true );

		if ( ! is_array( $payload ) || ! isset( $payload['q'], $payload['args'] ) ) {
			throw new RuntimeException( 'PPCert_Fake_WPDB: unprepared query: ' . (string) $prepared );
		}

		$query = $payload['q'];
		$args  = $payload['args'];
		$table = isset( $args[0] ) ? (string) $args[0] : '';
		$rows  = $this->rows( $table );

		// One option read straight from the table (the migrator's lock
		// and stored-version reads, 2.1.1), from the options store.
		// $GLOBALS['ppcert_test_on_option_read'] sees each read first,
		// standing in for another request changing the row meanwhile.
		if ( 'SELECT option_value FROM %i WHERE option_name = %s' === $query ) {
			$name = (string) $args[1];

			if ( isset( $GLOBALS['ppcert_test_on_option_read'] ) && is_callable( $GLOBALS['ppcert_test_on_option_read'] ) ) {
				call_user_func( $GLOBALS['ppcert_test_on_option_read'], $name );
			}

			return isset( $GLOBALS['ppcert_test_options'][ $name ] ) ? [ [ 'option_value' => $GLOBALS['ppcert_test_options'][ $name ] ] ] : [];
		}

		// Certificate::find_for_occurrence - the newest non-revoked
		// certificate whose issued event records the occurrence (2.2).
		if ( false !== strpos( $query, "AND e.event_type = 'issued' AND e.meta_json LIKE %s ORDER BY c.id DESC" ) ) {
			$needle = stripslashes( trim( (string) $args[6], '%' ) );
			$ids    = [];

			foreach ( $this->rows( (string) $args[1] ) as $event ) {
				if ( 'issued' === $event['event_type'] && false !== strpos( (string) $event['meta_json'], $needle ) ) {
					$ids[] = (int) $event['certificate_id'];
				}
			}

			return array_slice(
				array_reverse(
					$this->filter_rows(
						$rows,
						static function ( $row ) use ( $args, $ids ) {
							return in_array( (int) $row['id'], $ids, true )
								&& (int) $row['recipient_id'] === (int) $args[2]
								&& (int) $row['template_id'] === (int) $args[3]
								&& (string) $row['source_type'] === (string) $args[4]
								&& (string) $row['source_ref'] === (string) $args[5]
								&& 'revoked' !== $row['status'];
						}
					)
				),
				0,
				1
			);
		}

		// Database write ceiling (Educator batch storage guard, 2.0.1).
		if ( 'SELECT @@max_allowed_packet' === $query ) {
			return [ [ 'max_allowed_packet' => isset( $GLOBALS['ppcert_test_max_allowed_packet'] ) ? (int) $GLOBALS['ppcert_test_max_allowed_packet'] : 1073741824 ] ];
		}

		// Recipient labels in bulk (School retroactive REST, 2.0.1).
		if ( 'SELECT ID, display_name, user_email FROM %i WHERE FIND_IN_SET( ID, %s )' === $query ) {
			$wanted = array_map( 'intval', explode( ',', (string) $args[1] ) );
			$users  = isset( $GLOBALS['ppcert_test_users'] ) ? $GLOBALS['ppcert_test_users'] : [];
			$out    = [];

			foreach ( $users as $key => $user ) {
				$id = isset( $user->ID ) ? (int) $user->ID : (int) $key;

				if ( in_array( $id, $wanted, true ) ) {
					$out[] = [
						'ID'           => $id,
						'display_name' => isset( $user->display_name ) ? (string) $user->display_name : '',
						'user_email'   => isset( $user->user_email ) ? (string) $user->user_email : '',
					];
				}
			}

			return $out;
		}

		// Bulk user resolution (Educator batch preview, 2.0.1): id-list
		// lookups against the users table, served from the user fixtures.
		if ( 'SELECT ID FROM %i WHERE FIND_IN_SET( ID, %s )' === $query ) {
			$wanted = array_map( 'intval', explode( ',', (string) $args[1] ) );
			$users  = isset( $GLOBALS['ppcert_test_users'] ) ? $GLOBALS['ppcert_test_users'] : [];
			$out    = [];

			foreach ( $users as $key => $user ) {
				$id = isset( $user->ID ) ? (int) $user->ID : (int) $key;

				if ( in_array( $id, $wanted, true ) ) {
					$out[] = [ 'ID' => $id ];
				}
			}

			return $out;
		}

		if ( 'SELECT ID, user_email FROM %i WHERE FIND_IN_SET( user_email, %s )' === $query ) {
			$wanted = array_map( 'strtolower', explode( ',', (string) $args[1] ) );
			$users  = isset( $GLOBALS['ppcert_test_users'] ) ? $GLOBALS['ppcert_test_users'] : [];
			$out    = [];

			foreach ( $users as $key => $user ) {
				$email = isset( $user->user_email ) ? strtolower( (string) $user->user_email ) : '';

				if ( '' !== $email && in_array( $email, $wanted, true ) ) {
					$out[] = [
						'ID'         => isset( $user->ID ) ? (int) $user->ID : (int) $key,
						'user_email' => (string) $user->user_email,
					];
				}
			}

			return $out;
		}

		// Bulk duplicate lookup (Educator batch preview, 2.0.1).
		// Educator Bulk Award CSV credential IDs (2.1, E-012): which supplied
		// IDs are taken, and issued certificates' IDs for the results.
		if ( 'SELECT credential_id FROM %i WHERE FIND_IN_SET( credential_id, %s )' === $query ) {
			$wanted = explode( ',', (string) $args[1] );

			return array_values(
				array_map(
					static function ( $row ) {
						return [ 'credential_id' => $row['credential_id'] ];
					},
					array_filter(
						$rows,
						static function ( $row ) use ( $wanted ) {
							return in_array( (string) $row['credential_id'], $wanted, true );
						}
					)
				)
			);
		}

		if ( 'SELECT id, credential_id, credential_display FROM %i WHERE FIND_IN_SET( id, %s )' === $query ) {
			$wanted = array_map( 'intval', explode( ',', (string) $args[1] ) );

			return array_values(
				array_map(
					static function ( $row ) {
						return [
							'id'                 => $row['id'],
							'credential_id'      => $row['credential_id'],
							'credential_display' => isset( $row['credential_display'] ) ? $row['credential_display'] : null,
						];
					},
					array_filter(
						$rows,
						static function ( $row ) use ( $wanted ) {
							return in_array( (int) $row['id'], $wanted, true );
						}
					)
				)
			);
		}

		if ( "SELECT recipient_id, source_ref FROM %i WHERE template_id = %d AND source_type = %s AND status != 'revoked' AND FIND_IN_SET( recipient_id, %s )" === $query ) {
			$template_id = (int) $args[1];
			$source_type = (string) $args[2];
			$wanted      = array_map( 'intval', explode( ',', (string) $args[3] ) );

			return array_values(
				array_map(
					static function ( $row ) {
						return [
							'recipient_id' => (int) $row['recipient_id'],
							'source_ref'   => isset( $row['source_ref'] ) ? $row['source_ref'] : null,
						];
					},
					$this->filter_rows(
						$rows,
						static function ( $row ) use ( $template_id, $source_type, $wanted ) {
							return (int) $row['template_id'] === $template_id
								&& (string) $row['source_type'] === $source_type
								&& 'revoked' !== (string) $row['status']
								&& in_array( (int) $row['recipient_id'], $wanted, true );
						}
					)
				)
			);
		}

		// Migrator::verify_targets - table presence. The LIKE pattern is
		// the exact table name (the migrator escapes nothing wild).
		if ( 'SHOW TABLES LIKE %s' === $query ) {
			$name = (string) $args[0];

			return isset( $this->schemas[ $name ] ) ? [ [ 'name' => $name ] ] : [];
		}

		// Migrator::verify_targets - column presence and type (2.1.0).
		if ( 'SHOW COLUMNS FROM %i' === $query ) {
			$rows = [];

			foreach ( $this->table_column_types( $table ) as $column => $type ) {
				$rows[] = [
					'Field' => $column,
					'Type'  => $type,
				];
			}

			return $rows;
		}

		// PPQ/PPA adapter list_sources() (2.1): published rows by id,
		// paged. args: [table, limit, offset].
		if ( "SELECT id, title FROM %i WHERE status = 'published' ORDER BY id ASC LIMIT %d OFFSET %d" === $query ) {
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) {
					return isset( $row['status'] ) && 'published' === $row['status'];
				}
			);

			return array_map(
				static function ( $row ) {
					return [
						'id'    => $row['id'],
						'title' => $row['title'],
					];
				},
				array_slice( $matches, (int) $args[2], (int) $args[1] )
			);
		}

		// PPQ/PPA adapter get_source_title() (2.1). args: [table, id].
		if ( 'SELECT title FROM %i WHERE id = %d' === $query ) {
			return array_map(
				static function ( $row ) {
					return [ 'title' => $row['title'] ];
				},
				$this->filter_rows(
					$rows,
					static function ( $row ) use ( $args ) {
						return (int) $row['id'] === (int) $args[1];
					}
				)
			);
		}

		// Migrator::backfill_certificate_titles - keyset-paginated batch
		// of NULL-title rows.
		if ( false !== strpos( $query, 'WHERE title IS NULL AND id > %d ORDER BY id ASC LIMIT %d' ) ) {
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					$title = isset( $row['title'] ) ? $row['title'] : null;

					return null === $title && (int) $row['id'] > (int) $args[1];
				}
			);

			return array_map(
				static function ( $row ) {
					return [
						'id'              => $row['id'],
						'merge_data_json' => isset( $row['merge_data_json'] ) ? $row['merge_data_json'] : '',
						'updated_at'      => isset( $row['updated_at'] ) ? $row['updated_at'] : '',
					];
				},
				array_slice( $matches, 0, (int) $args[2] )
			);
		}

		// PPQ adapter past completions: earliest passing attempt per user.
		if ( false !== strpos( $query, 'MIN(finished_at) AS completed_at' ) ) {
			return $this->group_earliest(
				$this->filter_rows(
					$rows,
					static function ( $row ) use ( $args ) {
						return isset( $row['user_id'] ) && (int) $row['user_id'] > 0
							&& (int) $row['quiz_id'] === (int) $args[1]
							&& 'submitted' === (string) ( isset( $row['status'] ) ? $row['status'] : '' )
							&& 1 === (int) ( isset( $row['passed'] ) ? $row['passed'] : 0 )
							&& empty( $row['is_practice'] )
							&& ! empty( $row['finished_at'] );
					}
				),
				'finished_at',
				static function ( $row ) {
					return isset( $row['score_percent'] ) && is_numeric( $row['score_percent'] ) ? (float) $row['score_percent'] : null;
				},
				[ 'occurrence' => 'id' ]
			);
		}

		// PPA adapter past completions (2.1): every passing graded
		// submission with its points and max (max_points_at_grading,
		// else the assignment's max_points), user then date order.
		// args: [submissions, assignments, assignment_id].
		if ( false !== strpos( $query, 'SELECT s.id, s.user_id, s.graded_at, s.score, COALESCE( NULLIF( s.max_points_at_grading, 0 ), a.max_points ) AS max_points' ) ) {
			$assignments = $this->rows( (string) $args[1] );
			$matches     = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) ( isset( $row['assignment_id'] ) ? $row['assignment_id'] : 0 ) === (int) $args[2]
						&& 1 === (int) ( isset( $row['passed'] ) ? $row['passed'] : 0 )
						&& ! empty( $row['graded_at'] );
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					$by_user = (int) $a['user_id'] <=> (int) $b['user_id'];

					return 0 !== $by_user ? $by_user : strcmp( (string) $a['graded_at'], (string) $b['graded_at'] );
				}
			);

			return array_map(
				static function ( $row ) use ( $assignments ) {
					$max = isset( $row['max_points_at_grading'] ) && (float) $row['max_points_at_grading'] > 0 ? $row['max_points_at_grading'] : null;

					if ( null === $max ) {
						foreach ( $assignments as $assignment ) {
							if ( (int) $assignment['id'] === (int) $row['assignment_id'] ) {
								$max = isset( $assignment['max_points'] ) ? $assignment['max_points'] : null;
							}
						}
					}

					return [
						'id'         => $row['id'],
						'user_id'    => $row['user_id'],
						'graded_at'  => $row['graded_at'],
						'score'      => isset( $row['score'] ) ? $row['score'] : null,
						'max_points' => $max,
					];
				},
				$matches
			);
		}

		// LearnDash quiz past completions with the best percentage (2.1):
		// activity rows LEFT JOIN their 'percentage' meta. args:
		// [activity table, meta table, type, post_id].
		if ( false !== strpos( $query, 'MIN(a.activity_completed) AS completed_at' ) ) {
			$meta = $this->rows( (string) $args[1] );

			return $this->group_earliest(
				$this->filter_rows(
					$rows,
					static function ( $row ) use ( $args ) {
						return isset( $row['user_id'] ) && (int) $row['user_id'] > 0
							&& (string) ( isset( $row['activity_type'] ) ? $row['activity_type'] : '' ) === (string) $args[2]
							&& (int) ( isset( $row['post_id'] ) ? $row['post_id'] : 0 ) === (int) $args[3]
							&& 1 === (int) ( isset( $row['activity_status'] ) ? $row['activity_status'] : 0 )
							&& (int) ( isset( $row['activity_completed'] ) ? $row['activity_completed'] : 0 ) > 0;
					}
				),
				'activity_completed',
				static function ( $row ) use ( $meta ) {
					foreach ( $meta as $entry ) {
						if ( (int) $entry['activity_id'] === (int) ( isset( $row['activity_id'] ) ? $row['activity_id'] : $row['id'] )
							&& 'percentage' === $entry['activity_meta_key'] && is_numeric( $entry['activity_meta_value'] ) ) {
							return (float) $entry['activity_meta_value'];
						}
					}

					return null;
				},
				[ 'course_id' => 'course_id' ]
			);
		}

		// LearnPress quiz scores (2.1): result JSON rows of the passing
		// quiz items. args: [results table, items table, item_id].
		if ( false !== strpos( $query, 'SELECT i.user_id, r.result FROM %i r INNER JOIN %i i' ) ) {
			$items = $this->rows( (string) $args[1] );
			$out   = [];

			foreach ( $rows as $result ) {
				foreach ( $items as $item ) {
					if ( (int) $item['user_item_id'] === (int) $result['user_item_id']
						&& 'lp_quiz' === (string) $item['item_type']
						&& (int) $item['item_id'] === (int) $args[2]
						&& 'completed' === (string) $item['status']
						&& 'passed' === (string) ( isset( $item['graduation'] ) ? $item['graduation'] : '' )
						&& (int) $item['user_id'] > 0 ) {
						$out[] = [
							'user_id' => $item['user_id'],
							'result'  => $result['result'],
						];
					}
				}
			}

			return $out;
		}

		// LearnDash adapter past completions: earliest completed activity
		// row per user for one activity type + object.
		if ( false !== strpos( $query, 'MIN(activity_completed) AS completed_at' ) ) {
			return $this->group_earliest(
				$this->filter_rows(
					$rows,
					static function ( $row ) use ( $args ) {
						return isset( $row['user_id'] ) && (int) $row['user_id'] > 0
							&& (string) ( isset( $row['activity_type'] ) ? $row['activity_type'] : '' ) === (string) $args[1]
							&& (int) ( isset( $row['post_id'] ) ? $row['post_id'] : 0 ) === (int) $args[2]
							&& 1 === (int) ( isset( $row['activity_status'] ) ? $row['activity_status'] : 0 )
							&& (int) ( isset( $row['activity_completed'] ) ? $row['activity_completed'] : 0 ) > 0;
					}
				),
				'activity_completed',
				null,
				[ 'course_id' => 'course_id' ]
			);
		}

		// LifterLMS course adapter past completions: _is_complete rows.
		if ( false !== strpos( $query, "meta_key = '_is_complete'" ) ) {
			return $this->group_earliest(
				$this->filter_rows(
					$rows,
					static function ( $row ) use ( $args ) {
						return isset( $row['user_id'] ) && (int) $row['user_id'] > 0
							&& (int) ( isset( $row['post_id'] ) ? $row['post_id'] : 0 ) === (int) $args[1]
							&& '_is_complete' === (string) ( isset( $row['meta_key'] ) ? $row['meta_key'] : '' )
							&& 'yes' === (string) ( isset( $row['meta_value'] ) ? $row['meta_value'] : '' );
					}
				),
				'updated_date'
			);
		}

		// LifterLMS quiz adapter past completions: passing attempts
		// (student_id column, normalized to user_id).
		if ( false !== strpos( $query, 'MIN(end_date) AS completed_at' ) ) {
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return isset( $row['student_id'] ) && (int) $row['student_id'] > 0
						&& (int) ( isset( $row['quiz_id'] ) ? $row['quiz_id'] : 0 ) === (int) $args[1]
						&& 'pass' === (string) ( isset( $row['status'] ) ? $row['status'] : '' )
						&& ! empty( $row['end_date'] );
				}
			);

			$matches = array_map(
				static function ( $row ) {
					$row['user_id'] = $row['student_id'];
					return $row;
				},
				$matches
			);

			return $this->group_earliest(
				$matches,
				'end_date',
				static function ( $row ) {
					return isset( $row['grade'] ) && is_numeric( $row['grade'] ) ? (float) $row['grade'] : null;
				},
				[
					'lesson_id'  => 'lesson_id',
					'occurrence' => 'id',
				]
			);
		}

		// Tutor course adapter past completions: completion comments.
		if ( false !== strpos( $query, "comment_type = 'course_completed'" ) ) {
			return $this->group_earliest(
				$this->filter_rows(
					$rows,
					static function ( $row ) use ( $args ) {
						return isset( $row['user_id'] ) && (int) $row['user_id'] > 0
							&& 'course_completed' === (string) ( isset( $row['comment_type'] ) ? $row['comment_type'] : '' )
							&& 'TutorLMSPlugin' === (string) ( isset( $row['comment_agent'] ) ? $row['comment_agent'] : '' )
							&& 'approved' === (string) ( isset( $row['comment_approved'] ) ? $row['comment_approved'] : '' )
							&& (int) ( isset( $row['comment_post_ID'] ) ? $row['comment_post_ID'] : 0 ) === (int) $args[1];
					}
				),
				'comment_date_gmt',
				null,
				[ 'occurrence' => 'comment_date' ]
			);
		}

		// Tutor quiz adapter past completions: result = 'pass' attempts.
		if ( false !== strpos( $query, 'MIN(attempt_ended_at) AS completed_at' ) ) {
			return $this->group_earliest(
				$this->filter_rows(
					$rows,
					static function ( $row ) use ( $args ) {
						return isset( $row['user_id'] ) && (int) $row['user_id'] > 0
							&& (int) ( isset( $row['quiz_id'] ) ? $row['quiz_id'] : 0 ) === (int) $args[1]
							&& 'pass' === (string) ( isset( $row['result'] ) ? $row['result'] : '' )
							&& ! empty( $row['attempt_ended_at'] );
					}
				),
				'attempt_ended_at',
				static function ( $row ) {
					$total = isset( $row['total_marks'] ) ? (float) $row['total_marks'] : 0.0;

					return $total > 0 && isset( $row['earned_marks'] ) ? (float) $row['earned_marks'] * 100 / $total : null;
				},
				[
					'course_id'  => 'course_id',
					'occurrence' => 'attempt_id',
				]
			);
		}

		// LearnPress adapters past completions: user_items rows. The
		// course variant excludes 'failed' graduations; the quiz variant
		// requires 'passed'.
		if ( false !== strpos( $query, 'MIN(end_time) AS completed_at' ) ) {
			$require_passed = false !== strpos( $query, "graduation = 'passed'" );

			return $this->group_earliest(
				$this->filter_rows(
					$rows,
					static function ( $row ) use ( $args, $require_passed ) {
						$graduation = isset( $row['graduation'] ) ? (string) $row['graduation'] : '';

						if ( $require_passed && 'passed' !== $graduation ) {
							return false;
						}

						if ( ! $require_passed && 'failed' === $graduation ) {
							return false;
						}

						return isset( $row['user_id'] ) && (int) $row['user_id'] > 0
							&& (string) ( isset( $row['item_type'] ) ? $row['item_type'] : '' ) === (string) $args[1]
							&& (int) ( isset( $row['item_id'] ) ? $row['item_id'] : 0 ) === (int) $args[2]
							&& (string) ( isset( $row['status'] ) ? $row['status'] : '' ) === (string) $args[3]
							&& ! empty( $row['end_time'] );
					}
				),
				'end_time',
				null,
				$require_passed
					? [
						'course_id' => 'ref_id',
						'item'      => 'user_item_id',
					]
					: []
			);
		}

		// Template::get - by id, excluding soft-deleted.
		if ( false !== strpos( $query, 'WHERE id = %d AND deleted_at IS NULL' ) ) {
			return $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) $row['id'] === (int) $args[1] && empty( $row['deleted_at'] );
				}
			);
		}

		// Certificate/Trigger::get - by id.
		if ( preg_match( '/WHERE id = %d\s*$/', $query ) ) {
			return $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) $row['id'] === (int) $args[1];
				}
			);
		}

		// Directory::page_url (School 2.0) - the published page hosting
		// the directory shortcode/block.
		if ( false !== strpos( $query, "post_type = 'page' AND post_status = 'publish'" ) ) {
			$needles = [ trim( (string) $args[1], '%' ), trim( (string) $args[2], '%' ) ];

			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $needles ) {
					$content = isset( $row['post_content'] ) ? (string) $row['post_content'] : '';

					if ( 'page' !== ( $row['post_type'] ?? '' ) || 'publish' !== ( $row['post_status'] ?? '' ) ) {
						return false;
					}

					foreach ( $needles as $needle ) {
						if ( '' !== $needle && false !== strpos( $content, stripslashes( $needle ) ) ) {
							return true;
						}
					}

					return false;
				}
			);

			return array_slice( $matches, 0, 1 );
		}

		// Directory_Service::search (School 2.0) - the consent-aware
		// listing. args: [table, now, policy, issuer x2, template x2,
		// has_search, recipient_csv, (limit, offset)].
		if ( false !== strpos( $query, 'directory_visibility = 1 OR ( directory_visibility IS NULL AND %d = 1 )' ) ) {
			$now           = (string) $args[1];
			$policy        = (int) $args[2];
			$issuer_id     = (int) $args[3];
			$template_id   = (int) $args[5];
			$has_search    = (int) $args[7];
			$recipient_ids = '' !== (string) $args[8] ? array_map( 'intval', explode( ',', (string) $args[8] ) ) : [];

			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $now, $policy, $issuer_id, $template_id, $has_search, $recipient_ids ) {
					if ( 'issued' !== (string) ( isset( $row['status'] ) ? $row['status'] : '' ) ) {
						return false;
					}

					$expires = isset( $row['expires_at'] ) ? (string) $row['expires_at'] : '';

					if ( '' !== $expires && $expires <= $now ) {
						return false;
					}

					$visibility = isset( $row['directory_visibility'] ) ? $row['directory_visibility'] : null;

					if ( null === $visibility ) {
						if ( 1 !== $policy ) {
							return false;
						}
					} elseif ( 1 !== (int) $visibility ) {
						return false;
					}

					$row_issuer = ! empty( $row['issuer_id'] ) ? (int) $row['issuer_id'] : 0;

					if ( $issuer_id && $row_issuer !== $issuer_id ) {
						return false;
					}

					if ( $template_id && (int) $row['template_id'] !== $template_id ) {
						return false;
					}

					if ( $has_search && ! in_array( (int) $row['recipient_id'], $recipient_ids, true ) ) {
						return false;
					}

					return true;
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					$by_time = strcmp( (string) ( $b['issued_at'] ?? '' ), (string) ( $a['issued_at'] ?? '' ) );

					return 0 !== $by_time ? $by_time : ( (int) $b['id'] <=> (int) $a['id'] );
				}
			);

			if ( false !== strpos( $query, 'SELECT COUNT(*)' ) ) {
				return [ [ 'count' => count( $matches ) ] ];
			}

			return array_slice( $matches, (int) $args[10], (int) $args[9] );
		}

		// Registry_Service::earner_count (School 2.0) - issued
		// certificates per template.
		if ( false !== strpos( $query, 'SELECT COUNT(*) FROM %i WHERE template_id = %d AND status = %s' ) ) {
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) $row['template_id'] === (int) $args[1]
						&& (string) ( isset( $row['status'] ) ? $row['status'] : '' ) === (string) $args[2];
				}
			);

			return [ [ 'count' => count( $matches ) ] ];
		}

		// Issuer::get_by_slug (School 2.0 issuer models).
		if ( preg_match( '/WHERE slug = %s\s*$/', $query ) ) {
			return $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return isset( $row['slug'] ) && (string) $row['slug'] === (string) $args[1];
				}
			);
		}

		// Issuer::get_all - optionally status-filtered, name order.
		if ( preg_match( '/(WHERE status = %s )?ORDER BY name ASC\s*$/', $query, $m ) && false !== strpos( $query, 'ORDER BY name ASC' ) ) {
			$matches = empty( $m[1] )
				? $rows
				: $this->filter_rows(
					$rows,
					static function ( $row ) use ( $args ) {
						return isset( $row['status'] ) && (string) $row['status'] === (string) $args[1];
					}
				);

			usort(
				$matches,
				static function ( $a, $b ) {
					return strcasecmp( (string) $a['name'], (string) $b['name'] );
				}
			);

			return $matches;
		}

		// Issuer_Member::get - one membership row.
		if ( preg_match( '/WHERE issuer_id = %d AND user_id = %d\s*$/', $query ) ) {
			return $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) $row['issuer_id'] === (int) $args[1] && (int) $row['user_id'] === (int) $args[2];
				}
			);
		}

		// Issuer_Member::get_for_issuer - roster in added order.
		if ( false !== strpos( $query, 'WHERE issuer_id = %d ORDER BY added_at ASC, user_id ASC' ) ) {
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) $row['issuer_id'] === (int) $args[1];
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					$by_time = strcmp( (string) $a['added_at'], (string) $b['added_at'] );

					return 0 !== $by_time ? $by_time : ( (int) $a['user_id'] <=> (int) $b['user_id'] );
				}
			);

			return $matches;
		}

		// Issuer_Member::count_for_issuers / Issuer::template_counts -
		// batched per-issuer counts for the Issuers list columns. The
		// templates variant excludes soft-deleted rows.
		if ( false !== strpos( $query, 'SELECT issuer_id, COUNT(*) AS total FROM %i WHERE FIND_IN_SET( issuer_id, %s )' ) ) {
			$ids           = array_map( 'intval', explode( ',', (string) $args[1] ) );
			$skip_deleted  = false !== strpos( $query, 'deleted_at IS NULL' );
			$counts        = [];

			foreach ( $rows as $row ) {
				$issuer_id = isset( $row['issuer_id'] ) ? (int) $row['issuer_id'] : 0;

				if ( ! in_array( $issuer_id, $ids, true ) ) {
					continue;
				}

				if ( $skip_deleted && ! empty( $row['deleted_at'] ) ) {
					continue;
				}

				$counts[ $issuer_id ] = ( isset( $counts[ $issuer_id ] ) ? $counts[ $issuer_id ] : 0 ) + 1;
			}

			$result = [];

			foreach ( $counts as $issuer_id => $total ) {
				$result[] = [
					'issuer_id' => $issuer_id,
					'total'     => $total,
				];
			}

			return $result;
		}

		// Issuer_Member::get_for_user - a user's memberships.
		if ( false !== strpos( $query, 'WHERE user_id = %d ORDER BY issuer_id ASC' ) ) {
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) $row['user_id'] === (int) $args[1];
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					return (int) $a['issuer_id'] <=> (int) $b['issuer_id'];
				}
			);

			return $matches;
		}

		// Certificate::get_for_verification - joined single lookup.
		if ( false !== strpos( $query, 'LEFT JOIN' ) && false !== strpos( $query, 'WHERE c.credential_id = %s' ) ) {
			$templates = $this->rows( (string) $args[1] );
			$matches   = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return isset( $row['credential_id'] ) && $row['credential_id'] === $args[2];
				}
			);

			return array_map(
				static function ( $row ) use ( $templates ) {
					$row['template_title'] = null;
					foreach ( $templates as $template ) {
						if ( (int) $template['id'] === (int) $row['template_id'] ) {
							$row['template_title'] = isset( $template['title'] ) ? $template['title'] : null;
							break;
						}
					}
					return $row;
				},
				$matches
			);
		}

		// Trigger::get_for_templates - batch fetch by template id CSV.
		if ( false !== strpos( $query, 'WHERE FIND_IN_SET( template_id, %s )' ) ) {
			$ids = array_map( 'intval', explode( ',', (string) $args[1] ) );

			return $this->filter_rows(
				$rows,
				static function ( $row ) use ( $ids ) {
					return in_array( (int) $row['template_id'], $ids, true );
				}
			);
		}

		// Template::query - the templates admin list (sentinel filters +
		// EXISTS trigger-type subquery + issuer filter/scope since 2.0).
		// args: [templates_table, status x2, search x2, types_csv,
		// triggers_table, types_csv, issuer x2, scoped, scope_csv,
		// (limit, offset)].
		if ( false !== strpos( $query, 'FROM %i t WHERE t.deleted_at IS NULL' ) ) {
			$status    = (string) $args[1];
			$needle    = $this->like_to_substring( (string) $args[3] );
			$types_csv = (string) $args[5];
			$types     = '' !== $types_csv ? explode( ',', $types_csv ) : [];
			$trigger_rows = $this->rows( (string) $args[6] );
			$issuer    = (string) $args[8];
			$scoped    = (int) $args[10];
			$scope_csv = (string) $args[11];
			$scope_ids = '' !== $scope_csv ? array_map( 'intval', explode( ',', $scope_csv ) ) : [];

			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $status, $needle, $types, $trigger_rows, $issuer, $scoped, $scope_ids ) {
					if ( ! empty( $row['deleted_at'] ) ) {
						return false;
					}

					if ( '' !== $status && $row['status'] !== $status ) {
						return false;
					}

					if ( '' !== $needle && false === stripos( isset( $row['title'] ) ? (string) $row['title'] : '', $needle ) ) {
						return false;
					}

					if ( ! empty( $types ) ) {
						$has_type = false;

						foreach ( $trigger_rows as $trigger ) {
							if ( (int) $trigger['template_id'] === (int) $row['id']
								&& in_array( (string) $trigger['trigger_type'], $types, true ) ) {
								$has_type = true;
								break;
							}
						}

						if ( ! $has_type ) {
							return false;
						}
					}

					$row_issuer = ! empty( $row['issuer_id'] ) ? (int) $row['issuer_id'] : 0;

					// Issuer filter: '' all, '0' site, 'N' issuer N.
					if ( '' !== $issuer && (string) $row_issuer !== $issuer ) {
						return false;
					}

					// Member scope: site templates (no issuer) never pass.
					if ( $scoped && ( $row_issuer <= 0 || ! in_array( $row_issuer, $scope_ids, true ) ) ) {
						return false;
					}

					return true;
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					return strcmp( isset( $b['updated_at'] ) ? $b['updated_at'] : '', isset( $a['updated_at'] ) ? $a['updated_at'] : '' );
				}
			);

			if ( false !== strpos( $query, 'SELECT COUNT(*)' ) ) {
				return [ [ 'count' => count( $matches ) ] ];
			}

			return array_slice( $matches, (int) $args[13], (int) $args[12] );
		}

		// Certificate::get_list_for_recipient - the My Certificates
		// front-end list. Args: (table, template_table, recipient_id,
		// status, status, now, status, now, limit, offset). Mirrors the
		// SQL's status semantics and both hardcoded sort branches.
		if ( false !== strpos( $query, "( %s = 'all' OR ( %s = 'valid'" ) && false !== strpos( $query, 'LEFT JOIN' ) ) {
			$templates = $this->rows( (string) $args[1] );
			$status    = (string) $args[3];
			$now       = (string) $args[5];

			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args, $status, $now ) {
					if ( (int) $row['recipient_id'] !== (int) $args[2] ) {
						return false;
					}

					$expires = isset( $row['expires_at'] ) ? (string) $row['expires_at'] : '';

					if ( 'valid' === $status ) {
						return 'issued' === (string) $row['status'] && ( '' === $expires || $expires > $now );
					}

					if ( 'expired' === $status ) {
						return 'issued' === (string) $row['status'] && '' !== $expires && $expires <= $now;
					}

					return true;
				}
			);

			if ( false !== strpos( $query, "ORDER BY COALESCE( NULLIF( c.title, '' ), t.title ) IS NULL" ) ) {
				$title_of = static function ( $row ) use ( $templates ) {
					if ( isset( $row['title'] ) && '' !== (string) $row['title'] ) {
						return (string) $row['title'];
					}

					foreach ( $templates as $template ) {
						if ( (int) $template['id'] === (int) $row['template_id'] ) {
							return isset( $template['title'] ) ? (string) $template['title'] : null;
						}
					}
					return null;
				};

				usort(
					$matches,
					static function ( $a, $b ) use ( $title_of ) {
						$a_title = $title_of( $a );
						$b_title = $title_of( $b );

						if ( ( null === $a_title ) !== ( null === $b_title ) ) {
							return null === $a_title ? 1 : -1;
						}

						$by_title = strcmp( (string) $a_title, (string) $b_title );
						return 0 !== $by_title ? $by_title : ( (int) $b['id'] <=> (int) $a['id'] );
					}
				);
			} elseif ( false !== strpos( $query, 'ORDER BY c.expires_at IS NULL, c.expires_at ASC' ) ) {
				usort(
					$matches,
					static function ( $a, $b ) {
						$a_exp = isset( $a['expires_at'] ) ? (string) $a['expires_at'] : '';
						$b_exp = isset( $b['expires_at'] ) ? (string) $b['expires_at'] : '';

						if ( ( '' === $a_exp ) !== ( '' === $b_exp ) ) {
							return '' === $a_exp ? 1 : -1;
						}

						$by_exp = strcmp( $a_exp, $b_exp );
						return 0 !== $by_exp ? $by_exp : ( (int) $b['id'] <=> (int) $a['id'] );
					}
				);
			} else {
				usort(
					$matches,
					static function ( $a, $b ) {
						$by_date = strcmp( (string) $b['issued_at'], (string) $a['issued_at'] );
						return 0 !== $by_date ? $by_date : ( (int) $b['id'] <=> (int) $a['id'] );
					}
				);
			}

			$matches = array_slice( $matches, (int) $args[9], (int) $args[8] );

			return array_map(
				static function ( $row ) use ( $templates ) {
					$row['template_title'] = null;
					foreach ( $templates as $template ) {
						if ( (int) $template['id'] === (int) $row['template_id'] ) {
							$row['template_title'] = isset( $template['title'] ) ? $template['title'] : null;
							break;
						}
					}
					return $row;
				},
				$matches
			);
		}

		// Certificate::count_list_for_recipient - same status semantics,
		// count only. Args: (table, recipient_id, status, status, now,
		// status, now).
		if ( false !== strpos( $query, "( %s = 'all' OR ( %s = 'valid'" ) && false !== strpos( $query, 'SELECT COUNT(*)' ) ) {
			$status = (string) $args[2];
			$now    = (string) $args[4];

			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args, $status, $now ) {
					if ( (int) $row['recipient_id'] !== (int) $args[1] ) {
						return false;
					}

					$expires = isset( $row['expires_at'] ) ? (string) $row['expires_at'] : '';

					if ( 'valid' === $status ) {
						return 'issued' === (string) $row['status'] && ( '' === $expires || $expires > $now );
					}

					if ( 'expired' === $status ) {
						return 'issued' === (string) $row['status'] && '' !== $expires && $expires <= $now;
					}

					return true;
				}
			);

			return [ [ 'count' => count( $matches ) ] ];
		}

		// Certificate::get_recent_for_recipient - newest first for the
		// user profile.
		if ( false !== strpos( $query, 'WHERE c.recipient_id = %d ORDER BY c.issued_at DESC, c.id DESC LIMIT %d OFFSET %d' ) ) {
			$templates = $this->rows( (string) $args[1] );
			$matches   = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) $row['recipient_id'] === (int) $args[2];
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					$by_date = strcmp( (string) $b['issued_at'], (string) $a['issued_at'] );
					return 0 !== $by_date ? $by_date : ( (int) $b['id'] <=> (int) $a['id'] );
				}
			);

			$matches = array_slice( $matches, (int) $args[4], (int) $args[3] );

			return array_map(
				static function ( $row ) use ( $templates ) {
					$row['template_title'] = null;
					foreach ( $templates as $template ) {
						if ( (int) $template['id'] === (int) $row['template_id'] ) {
							$row['template_title'] = isset( $template['title'] ) ? $template['title'] : null;
							break;
						}
					}
					return $row;
				},
				$matches
			);
		}

		// Certificate::count_for_recipient.
		if ( false !== strpos( $query, 'SELECT COUNT(*) FROM %i WHERE recipient_id = %d' ) ) {
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) $row['recipient_id'] === (int) $args[1];
				}
			);

			return [ [ 'count' => count( $matches ) ] ];
		}

		// Addon_Records::person_requests (2.2) - the account's approval
		// requests plus one-offs addressed to the email. args:
		// [approvals, templates, user_id x2, email, limit, offset].
		if ( false !== strpos( $query, "WHERE ( ( %d > 0 AND a.recipient_id = %d ) OR ( a.source_type = 'one_off' AND a.recipient_email = %s ) ) ORDER BY a.id ASC LIMIT %d OFFSET %d" ) ) {
			$titles  = array_column( $this->rows( (string) $args[1] ), 'title', 'id' );
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return ( (int) $args[2] > 0 && (int) $row['recipient_id'] === (int) $args[3] )
						|| ( 'one_off' === $row['source_type'] && null !== $row['recipient_email'] && 0 === strcasecmp( (string) $row['recipient_email'], (string) $args[4] ) );
				}
			);

			return array_map(
				static function ( $row ) use ( $titles ) {
					$row['template_title'] = isset( $titles[ $row['template_id'] ] ) ? $titles[ $row['template_id'] ] : null;
					return $row;
				},
				array_slice( $matches, (int) $args[6], (int) $args[5] )
			);
		}

		// Addon_Records::person_orders (2.2). args: [orders, templates,
		// user_id x2, email, limit, offset].
		if ( false !== strpos( $query, 'WHERE ( ( %d > 0 AND o.user_id = %d ) OR o.recipient_email = %s ) ORDER BY o.id ASC LIMIT %d OFFSET %d' ) ) {
			$titles  = array_column( $this->rows( (string) $args[1] ), 'title', 'id' );
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return ( (int) $args[2] > 0 && (int) $row['user_id'] === (int) $args[3] )
						|| ( null !== $row['recipient_email'] && 0 === strcasecmp( (string) $row['recipient_email'], (string) $args[4] ) );
				}
			);

			return array_map(
				static function ( $row ) use ( $titles ) {
					$row['template_title'] = isset( $titles[ $row['template_id'] ] ) ? $titles[ $row['template_id'] ] : null;
					return $row;
				},
				array_slice( $matches, (int) $args[6], (int) $args[5] )
			);
		}

		// Addon_Records::person_uploads (2.2).
		if ( false !== strpos( $query, 'WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d' ) ) {
			return array_slice(
				$this->filter_rows(
					$rows,
					static function ( $row ) use ( $args ) {
						return (int) $row['user_id'] === (int) $args[1];
					}
				),
				(int) $args[3],
				(int) $args[2]
			);
		}

		// Certificate::get_batch_for_privacy (2.1) - the account's rows
		// plus one-offs issued to the email. args: [certificates,
		// templates, user_id x2, email, limit, offset].
		if ( false !== strpos( $query, "WHERE ( ( %d > 0 AND c.recipient_id = %d ) OR ( c.source_type = 'one_off' AND c.recipient_email = %s ) ) ORDER BY c.id ASC LIMIT %d OFFSET %d" ) ) {
			$templates = $this->rows( (string) $args[1] );
			$matches   = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					$account = (int) $args[2] > 0 && (int) $row['recipient_id'] === (int) $args[3];
					$one_off = isset( $row['source_type'], $row['recipient_email'] )
						&& 'one_off' === $row['source_type']
						// MySQL's default collation compares emails case-insensitively.
						&& 0 === strcasecmp( (string) $row['recipient_email'], (string) $args[4] );

					return $account || $one_off;
				}
			);

			$matches = array_slice( $matches, (int) $args[6], (int) $args[5] );

			return array_map(
				static function ( $row ) use ( $templates ) {
					$row['template_title'] = null;
					foreach ( $templates as $template ) {
						if ( (int) $template['id'] === (int) $row['template_id'] ) {
							$row['template_title'] = isset( $template['title'] ) ? $template['title'] : null;
							break;
						}
					}
					return $row;
				},
				$matches
			);
		}

		// Certificate::get_batch_for_recipient - the privacy batch query.
		if ( false !== strpos( $query, 'WHERE c.recipient_id = %d ORDER BY c.id ASC LIMIT %d OFFSET %d' ) ) {
			$templates = $this->rows( (string) $args[1] );
			$matches   = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) $row['recipient_id'] === (int) $args[2];
				}
			);

			$matches = array_slice( $matches, (int) $args[4], (int) $args[3] );

			return array_map(
				static function ( $row ) use ( $templates ) {
					$row['template_title'] = null;
					foreach ( $templates as $template ) {
						if ( (int) $template['id'] === (int) $row['template_id'] ) {
							$row['template_title'] = isset( $template['title'] ) ? $template['title'] : null;
							break;
						}
					}
					return $row;
				},
				$matches
			);
		}

		// Privacy::user_credits - the credit ledger with type names.
		if ( false !== strpos( $query, 'WHERE cr.user_id = %d' ) ) {
			$types   = $this->rows( (string) $args[1] );
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) $row['user_id'] === (int) $args[2];
				}
			);

			return array_map(
				static function ( $row ) use ( $types ) {
					$row['credit_type_name'] = null;
					foreach ( $types as $type ) {
						if ( (int) $type['id'] === (int) $row['credit_type_id'] ) {
							$row['credit_type_name'] = isset( $type['name'] ) ? $type['name'] : null;
							break;
						}
					}
					return $row;
				},
				$matches
			);
		}

		// Addon_Records::is_credential_reserved (2.2).
		if ( false !== strpos( $query, "WHERE credential_id = %s AND status IN ( 'pending', 'processing' )" ) ) {
			foreach ( $rows as $row ) {
				if ( $row['credential_id'] === $args[1] && in_array( $row['status'], [ 'pending', 'processing' ], true ) ) {
					return [ [ 'id' => $row['id'] ] ];
				}
			}

			return [];
		}

		// Certificate::get_by_credential_id.
		if ( false !== strpos( $query, 'WHERE credential_id = %s' ) ) {
			return $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return isset( $row['credential_id'] ) && $row['credential_id'] === $args[1];
				}
			);
		}

		// Certificate::find_by_refs (2.1) - the fixed 20-slot IN list, one
		// type or any (''), optional NULL-ref branch, newest first.
		// args: [table, recipient, template, type x2, ref x20, has_null].
		if ( false !== strpos( $query, 'AND ( source_ref IN ( %s, %s, %s' ) ) {
			$refs     = array_slice( $args, 5, 20 );
			$has_null = 1 === (int) $args[25];
			$matches  = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args, $refs, $has_null ) {
					$ref = isset( $row['source_ref'] ) ? $row['source_ref'] : null;

					return (int) $row['recipient_id'] === (int) $args[1]
						&& (int) $row['template_id'] === (int) $args[2]
						&& ( '' === (string) $args[3] || $row['source_type'] === $args[4] )
						&& ( ( null !== $ref && in_array( (string) $ref, $refs, true ) ) || ( $has_null && null === $ref ) )
						&& 'revoked' !== $row['status'];
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					return (int) $b['id'] <=> (int) $a['id'];
				}
			);

			return array_slice( $matches, 0, 1 );
		}

		// Certificate::find_any_for_template (2.1). args: [table,
		// template, recipient].
		if ( "SELECT * FROM %i WHERE template_id = %d AND recipient_id = %d AND status != 'revoked' ORDER BY id DESC LIMIT 1" === $query ) {
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) $row['template_id'] === (int) $args[1]
						&& (int) $row['recipient_id'] === (int) $args[2]
						&& 'revoked' !== $row['status'];
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					return (int) $b['id'] <=> (int) $a['id'];
				}
			);

			return array_slice( $matches, 0, 1 );
		}

		// Certificate::has_source_type (2.1). args: [table, source_type].
		if ( 'SELECT id FROM %i WHERE source_type = %s LIMIT 1' === $query ) {
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return isset( $row['source_type'] ) && $row['source_type'] === $args[1];
				}
			);

			return array_slice(
				array_map(
					static function ( $row ) {
						return [ 'id' => $row['id'] ];
					},
					$matches
				),
				0,
				1
			);
		}

		// Certificate::find_duplicate - null source_ref variant.
		if ( false !== strpos( $query, 'WHERE recipient_id = %d AND template_id = %d' ) && false !== strpos( $query, 'AND source_ref IS NULL' ) ) {
			return $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) $row['recipient_id'] === (int) $args[1]
						&& (int) $row['template_id'] === (int) $args[2]
						&& $row['source_type'] === $args[3]
						&& ( ! isset( $row['source_ref'] ) || null === $row['source_ref'] )
						&& 'revoked' !== $row['status'];
				}
			);
		}

		// Certificate::find_duplicate - source_ref variant.
		if ( false !== strpos( $query, 'WHERE recipient_id = %d AND template_id = %d' ) && false !== strpos( $query, 'AND source_ref = %s' ) ) {
			return $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) $row['recipient_id'] === (int) $args[1]
						&& (int) $row['template_id'] === (int) $args[2]
						&& $row['source_type'] === $args[3]
						&& isset( $row['source_ref'] ) && $row['source_ref'] === $args[4]
						&& 'revoked' !== $row['status'];
				}
			);
		}

		// Template::get_all.
		if ( false !== strpos( $query, 'WHERE deleted_at IS NULL ORDER BY updated_at DESC' ) ) {
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) {
					return empty( $row['deleted_at'] );
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					return strcmp( isset( $b['updated_at'] ) ? $b['updated_at'] : '', isset( $a['updated_at'] ) ? $a['updated_at'] : '' );
				}
			);

			return $matches;
		}

		// Trigger::get_for_template.
		if ( false !== strpos( $query, 'WHERE template_id = %d ORDER BY id ASC' ) ) {
			return $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return (int) $row['template_id'] === (int) $args[1];
				}
			);
		}

		// Trigger::find_active (1.1: exact ref OR the reserved 'any'
		// sentinel, bound as args[3]).
		if ( false !== strpos( $query, 'WHERE trigger_type = %s AND ( source_ref = %s OR source_ref = %s ) AND is_active = 1' ) ) {
			return $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return $row['trigger_type'] === $args[1]
						&& isset( $row['source_ref'] )
						&& ( $row['source_ref'] === $args[2] || $row['source_ref'] === $args[3] )
						&& 1 === (int) $row['is_active'];
				}
			);
		}

		// Trigger::find_active, null-ref form (2.0 value-only types):
		// NULL rows or the 'any' sentinel.
		if ( false !== strpos( $query, 'WHERE trigger_type = %s AND ( source_ref IS NULL OR source_ref = %s ) AND is_active = 1' ) ) {
			return $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return $row['trigger_type'] === $args[1]
						&& ( ! isset( $row['source_ref'] ) || null === $row['source_ref'] || $row['source_ref'] === $args[2] )
						&& 1 === (int) $row['is_active'];
				}
			);
		}

		// Certificates admin list (fixed-shape query, 2.0 shape):
		// sentinel-driven filters, pill-semantics status, exact
		// credential, title LIKE, one-off email/name (2.1), and UTC date
		// bounds. args: [table, template_id x2, status x3 + now, status +
		// now, source_type x2, search, credential_exact, recipient_csv x2,
		// title_like x2, one_off_like x2, one_off_name (REGEXP), issued_after x2,
		// issued_before x2, scoped, scope_csv, issued_by x2, (per_page,
		// offset) or (limit) for query_ids()].
		if ( false !== strpos( $query, 'FIND_IN_SET( recipient_id, %s )' ) ) {
			$scope            = $this->scope_from_args( $args, 24 );
			$template_id      = (int) $args[1];
			$status           = (string) $args[3];
			$now              = (string) $args[6];
			$source_type      = (string) $args[9];
			$search           = (string) $args[11];
			$credential_exact = (string) $args[12];
			$recipient_ids    = array_filter( array_map( 'intval', explode( ',', (string) $args[13] ) ) );
			$title_needle     = $this->like_to_substring( (string) $args[15] );
			$email_needle     = $this->like_to_substring( (string) $args[17] );
			$name_pattern     = "\1" . (string) $args[19] . "\1i";
			$issued_after     = 0 !== (int) $args[20] ? (string) $args[21] : '';
			$issued_before    = 0 !== (int) $args[22] ? (string) $args[23] : '';

			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $scope, $template_id, $status, $now, $source_type, $search, $credential_exact, $recipient_ids, $title_needle, $email_needle, $name_pattern, $issued_after, $issued_before ) {
					if ( ! PPCert_Fake_WPDB::scope_allows( $row, $scope ) ) {
						return false;
					}

					if ( $template_id > 0 && (int) $row['template_id'] !== $template_id ) {
						return false;
					}

					if ( '' !== $status ) {
						$row_status = (string) $row['status'];
						$expires    = isset( $row['expires_at'] ) ? (string) $row['expires_at'] : '';

						if ( 'revoked' === $status && 'revoked' !== $row_status ) {
							return false;
						}

						if ( 'issued' === $status && ( 'issued' !== $row_status || ( '' !== $expires && $expires <= $now ) ) ) {
							return false;
						}

						if ( 'expired' === $status && ( 'issued' !== $row_status || '' === $expires || $expires > $now ) ) {
							return false;
						}
					}

					if ( '' !== $source_type && (string) $row['source_type'] !== $source_type ) {
						return false;
					}

					if ( '' !== $search ) {
						$credential_hit = '' !== $credential_exact && (string) $row['credential_id'] === $credential_exact;
						$recipient_hit  = ! empty( $recipient_ids ) && in_array( (int) $row['recipient_id'], $recipient_ids, true );
						$title_hit      = '' !== $title_needle && isset( $row['title'] ) && null !== $row['title']
							&& false !== stripos( (string) $row['title'], $title_needle );
						$email_hit      = '' !== $email_needle && isset( $row['recipient_email'] ) && null !== $row['recipient_email']
							&& false !== stripos( (string) $row['recipient_email'], $email_needle );
						$name_hit       = isset( $row['source_type'], $row['merge_data_json'] )
							&& 'one_off' === $row['source_type']
							&& 1 === preg_match( $name_pattern, (string) $row['merge_data_json'] );

						if ( ! $credential_hit && ! $recipient_hit && ! $title_hit && ! $email_hit && ! $name_hit ) {
							return false;
						}
					}

					if ( '' !== $issued_after && (string) $row['issued_at'] < $issued_after ) {
						return false;
					}

					if ( '' !== $issued_before && (string) $row['issued_at'] > $issued_before ) {
						return false;
					}

					return true;
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					$by_date = strcmp( (string) $b['issued_at'], (string) $a['issued_at'] );

					return 0 !== $by_date ? $by_date : ( (int) $b['id'] <=> (int) $a['id'] );
				}
			);

			if ( 0 === strpos( $query, 'SELECT COUNT(*)' ) ) {
				return [ [ 'total' => count( $matches ) ] ];
			}

			// Certificate::query_ids() (2.1): ids in id order, LIMIT only.
			if ( 0 === strpos( $query, 'SELECT id FROM' ) ) {
				usort(
					$matches,
					static function ( $a, $b ) {
						return (int) $a['id'] <=> (int) $b['id'];
					}
				);

				return array_map(
					static function ( $row ) {
						return [ 'id' => $row['id'] ];
					},
					array_slice( $matches, 0, (int) $args[28] )
				);
			}

			$per_page = (int) $args[28];
			$offset   = (int) $args[29];

			return array_slice( $matches, $offset, $per_page );
		}

		// Template::get_certificate_filter_templates - non-deleted plus
		// deleted-with-certificates, title order.
		if ( false !== strpos( $query, 'EXISTS ( SELECT 1 FROM %i c WHERE c.template_id = t.id )' ) ) {
			$certificates = $this->rows( (string) $args[1] );

			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $certificates ) {
					if ( empty( $row['deleted_at'] ) ) {
						return true;
					}

					foreach ( $certificates as $certificate ) {
						if ( (int) $certificate['template_id'] === (int) $row['id'] ) {
							return true;
						}
					}

					return false;
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					return strcasecmp( (string) $a['title'], (string) $b['title'] );
				}
			);

			return $matches;
		}

		// LearnPress quiz cascade: quiz item ids of a course's sections.
		// Test convenience: seed wp_learnpress_section_items rows carrying
		// section_course_id directly (the real query joins the sections
		// table; the double flattens the join).
		if ( false !== strpos( $query, "AND si.item_type = 'lp_quiz'" ) ) {
			$course_id = (int) $args[2];

			return array_map(
				static function ( $row ) {
					return [ 'item_id' => $row['item_id'] ];
				},
				$this->filter_rows(
					$rows,
					static function ( $row ) use ( $course_id ) {
						return isset( $row['section_course_id'], $row['item_id'] )
							&& (int) $row['section_course_id'] === $course_id
							&& ( ! isset( $row['item_type'] ) || 'lp_quiz' === $row['item_type'] );
					}
				)
			);
		}

		// PPQ adapter sources: published quizzes by title.
		if ( false !== strpos( $query, "WHERE status = 'published' AND title LIKE %s" ) ) {
			$needle  = $this->like_to_substring( (string) $args[1] );
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $needle ) {
					if ( ! isset( $row['status'] ) || 'published' !== $row['status'] ) {
						return false;
					}

					return '' === $needle
						|| false !== stripos( (string) $row['title'], $needle );
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					return strcmp( (string) $a['title'], (string) $b['title'] );
				}
			);

			return array_map(
				static function ( $row ) {
					return [
						'id'    => $row['id'],
						'title' => $row['title'],
					];
				},
				array_slice( $matches, 0, 50 )
			);
		}

		// Dashboard: count events of one type since a cutoff.
		// args: [events table, certificates table, type, cutoff, scoped,
		// scope_csv, issued_by x2]. The join only bites under a scope.
		if ( false !== strpos( $query, 'WHERE e.event_type = %s AND e.created_at >= %s' ) ) {
			$scope        = $this->scope_from_args( $args, 4 );
			$certificates = $this->rows( (string) $args[1] );
			$matches      = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args, $scope, $certificates ) {
					if ( ! isset( $row['event_type'] ) || (string) $row['event_type'] !== (string) $args[2] ) {
						return false;
					}

					if ( ! isset( $row['created_at'] ) || (string) $row['created_at'] < (string) $args[3] ) {
						return false;
					}

					if ( null === $scope ) {
						return true;
					}

					foreach ( $certificates as $certificate ) {
						if ( (int) $certificate['id'] === (int) $row['certificate_id'] ) {
							return PPCert_Fake_WPDB::scope_allows( $certificate, $scope );
						}
					}

					return false;
				}
			);

			return [ [ 'count' => count( $matches ) ] ];
		}

		// Dashboard: daily issuance counts since a cutoff.
		if ( false !== strpos( $query, 'SELECT DATE( issued_at ) AS day' ) ) {
			$scope  = $this->scope_from_args( $args, 2 );
			$counts = [];

			foreach ( $rows as $row ) {
				if ( ! isset( $row['issued_at'] ) || (string) $row['issued_at'] < (string) $args[1] ) {
					continue;
				}

				if ( ! self::scope_allows( $row, $scope ) ) {
					continue;
				}

				$day = substr( (string) $row['issued_at'], 0, 10 );

				$counts[ $day ] = ( isset( $counts[ $day ] ) ? $counts[ $day ] : 0 ) + 1;
			}

			ksort( $counts );

			$result = [];

			foreach ( $counts as $day => $total ) {
				$result[] = [
					'day'   => $day,
					'total' => $total,
				];
			}

			return $result;
		}

		// Dashboard: templates ranked by certificates issued.
		if ( false !== strpos( $query, 'GROUP BY c.template_id, t.title' ) ) {
			$scope     = $this->scope_from_args( $args, 2 );
			$templates = $this->rows( (string) $args[1] );
			$totals    = [];

			foreach ( $rows as $row ) {
				if ( ! self::scope_allows( $row, $scope ) ) {
					continue;
				}

				$template_id = (int) $row['template_id'];

				$totals[ $template_id ] = ( isset( $totals[ $template_id ] ) ? $totals[ $template_id ] : 0 ) + 1;
			}

			$result = [];

			foreach ( $totals as $template_id => $total ) {
				$title = null;

				foreach ( $templates as $template ) {
					if ( (int) $template['id'] === $template_id ) {
						$title = isset( $template['title'] ) ? $template['title'] : null;
						break;
					}
				}

				$result[] = [
					'template_id' => $template_id,
					'title'       => $title,
					'total'       => $total,
				];
			}

			usort(
				$result,
				static function ( $a, $b ) {
					$by_total = $b['total'] <=> $a['total'];

					return 0 !== $by_total ? $by_total : ( $a['template_id'] <=> $b['template_id'] );
				}
			);

			return array_slice( $result, 0, (int) $args[6] );
		}

		// Dashboard: certificates issued since a cutoff.
		if ( false !== strpos( $query, 'SELECT COUNT(*) FROM %i WHERE issued_at >= %s' ) ) {
			$scope   = $this->scope_from_args( $args, 2 );
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args, $scope ) {
					return isset( $row['issued_at'] ) && (string) $row['issued_at'] >= (string) $args[1]
						&& PPCert_Fake_WPDB::scope_allows( $row, $scope );
				}
			);

			return [ [ 'count' => count( $matches ) ] ];
		}

		// Dashboard: total certificates under the scope clause alone
		// (the shape starts with the clause so it never swallows the
		// more specific COUNT shapes above).
		if ( 0 === strpos( $query, 'SELECT COUNT(*) FROM %i WHERE ( %d = 0 OR FIND_IN_SET( COALESCE( issuer_id, 0 ), %s )' ) ) {
			$scope   = $this->scope_from_args( $args, 1 );
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $scope ) {
					return PPCert_Fake_WPDB::scope_allows( $row, $scope );
				}
			);

			return [ [ 'count' => count( $matches ) ] ];
		}

		// Distinct values of one column (School's capability sync reads the
		// members table this way).
		if ( preg_match( '/^SELECT DISTINCT ([a-z_]+) FROM %i( WHERE \\( %d = 0 OR FIND_IN_SET\\( COALESCE\\( issuer_id, 0 \\), %s \\) OR \\( %d > 0 AND issued_by = %d \\) \\)( ORDER BY [a-z_]+ ASC)?)?$/', $query, $distinct ) ) {
			$column = $distinct[1];
			$scope  = isset( $distinct[2] ) && '' !== $distinct[2] ? $this->scope_from_args( $args, 1 ) : null;
			$seen   = [];
			$result = [];

			foreach ( $rows as $row ) {
				$value = isset( $row[ $column ] ) ? $row[ $column ] : null;

				if ( null === $value || in_array( $value, $seen, true ) || ! self::scope_allows( $row, $scope ) ) {
					continue;
				}

				$seen[]   = $value;
				$result[] = [ $column => $value ];
			}

			return $result;
		}

		// Bare total (older shape kept for direct model calls in tests).
		if ( 'SELECT COUNT(*) FROM %i' === $query ) {
			return [ [ 'count' => count( $rows ) ] ];
		}

		// Merge-fields picker: distinct user meta keys.
		if ( false !== strpos( $query, 'SELECT DISTINCT meta_key FROM %i' ) ) {
			$needle = $this->like_to_substring( (string) $args[1] );
			$keys   = [];

			foreach ( $rows as $row ) {
				$key = isset( $row['meta_key'] ) ? (string) $row['meta_key'] : '';

				if ( '' === $key || '_' === $key[0] ) {
					continue;
				}

				if ( '' !== $needle && false === strpos( $key, $needle ) ) {
					continue;
				}

				$keys[ $key ] = true;
			}

			$keys = array_keys( $keys );
			sort( $keys );
			$keys = array_slice( $keys, 0, (int) $args[3] );

			return array_map(
				static function ( $key ) {
					return [ 'meta_key' => $key ];
				},
				$keys
			);
		}

		// Merge-fields picker: current-user sample value. Projected to the
		// selected column so get_var() reads meta_value, not the row id.
		if ( false !== strpos( $query, 'WHERE meta_key = %s AND user_id = %d' ) ) {
			$matches = array_slice(
				$this->filter_rows(
					$rows,
					static function ( $row ) use ( $args ) {
						return isset( $row['meta_key'], $row['user_id'] )
							&& $row['meta_key'] === $args[1]
							&& (int) $row['user_id'] === (int) $args[2]
							&& '' !== (string) $row['meta_value'];
					}
				),
				0,
				1
			);

			return $this->project_column( $matches, 'meta_value' );
		}

		// Merge-fields picker: most-recent-user sample value.
		if ( false !== strpos( $query, "WHERE meta_key = %s AND meta_value != '' ORDER BY user_id DESC" ) ) {
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					return isset( $row['meta_key'] )
						&& $row['meta_key'] === $args[1]
						&& '' !== (string) $row['meta_value'];
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					return (int) $b['user_id'] <=> (int) $a['user_id'];
				}
			);

			return $this->project_column( array_slice( $matches, 0, 1 ), 'meta_value' );
		}

		// Merge-fields picker: one post's meta keys + values.
		if ( false !== strpos( $query, 'SELECT meta_key, meta_value FROM %i WHERE post_id = %d' ) ) {
			$needle  = $this->like_to_substring( (string) $args[2] );
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args, $needle ) {
					$key = isset( $row['meta_key'] ) ? (string) $row['meta_key'] : '';

					if ( (int) $row['post_id'] !== (int) $args[1] || '' === $key || '_' === $key[0] ) {
						return false;
					}

					return '' === $needle || false !== strpos( $key, $needle );
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					return strcmp( (string) $a['meta_key'], (string) $b['meta_key'] );
				}
			);

			return $matches;
		}

		// Educator Reminder_Service scan: keyset-paginated batch of
		// issued certificates expiring inside the horizon window.
		if ( false !== strpos( $query, 'expires_at IS NOT NULL AND expires_at > %s AND expires_at <= %s AND id > %d ORDER BY id ASC LIMIT %d' ) ) {
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args ) {
					$expires = isset( $row['expires_at'] ) ? (string) $row['expires_at'] : '';

					return (string) ( isset( $row['status'] ) ? $row['status'] : '' ) === (string) $args[1]
						&& '' !== $expires
						&& $expires > (string) $args[2]
						&& $expires <= (string) $args[3]
						&& (int) $row['id'] > (int) $args[4];
				}
			);

			return array_map(
				static function ( $row ) {
					return [
						'id'          => $row['id'],
						'template_id' => isset( $row['template_id'] ) ? $row['template_id'] : 0,
						'expires_at'  => isset( $row['expires_at'] ) ? $row['expires_at'] : '',
					];
				},
				array_slice( $matches, 0, (int) $args[5] )
			);
		}

		// Educator Reminder_Service dedupe ledger: event meta rows for
		// one certificate and event type.
		if ( false !== strpos( $query, 'WHERE certificate_id = %d AND event_type = %s' ) ) {
			return array_map(
				static function ( $row ) {
					return [ 'meta_json' => isset( $row['meta_json'] ) ? $row['meta_json'] : null ];
				},
				$this->filter_rows(
					$rows,
					static function ( $row ) use ( $args ) {
						return (int) ( isset( $row['certificate_id'] ) ? $row['certificate_id'] : 0 ) === (int) $args[1]
							&& (string) ( isset( $row['event_type'] ) ? $row['event_type'] : '' ) === (string) $args[2];
					}
				)
			);
		}

		// Educator reminder content: the single reminder-context email
		// template row (with or without the status filter).
		if ( false !== strpos( $query, 'WHERE context = %s' ) && false !== strpos( $query, 'ORDER BY id ASC LIMIT 1' ) ) {
			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $args, $query ) {
					if ( (string) ( isset( $row['context'] ) ? $row['context'] : '' ) !== (string) $args[1] ) {
						return false;
					}

					if ( ! empty( $row['deleted_at'] ) ) {
						return false;
					}

					if ( false !== strpos( $query, 'AND status = %s' )
						&& (string) ( isset( $row['status'] ) ? $row['status'] : '' ) !== (string) $args[2] ) {
						return false;
					}

					return true;
				}
			);

			return array_slice( $matches, 0, 1 );
		}

		// Certificate::get_latest_for_recipient (2.0-008): newest
		// non-revoked row for a recipient under optional template /
		// source-ref + FIND_IN_SET type filters. args: [table, recipient,
		// template x2, ref x2, types_csv x2].
		if ( false !== strpos( $query, "AND ( %s = '' OR FIND_IN_SET( source_type, %s ) ) ORDER BY issued_at DESC, id DESC LIMIT 1" ) ) {
			$recipient = (int) $args[1];
			$template  = (int) $args[2];
			$ref       = (string) $args[4];
			$types_csv = (string) $args[6];
			$types     = '' !== $types_csv ? explode( ',', $types_csv ) : [];

			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $recipient, $template, $ref, $types ) {
					if ( (int) $row['recipient_id'] !== $recipient ) {
						return false;
					}

					if ( 'revoked' === ( isset( $row['status'] ) ? $row['status'] : '' ) ) {
						return false;
					}

					if ( $template > 0 && (int) $row['template_id'] !== $template ) {
						return false;
					}

					if ( '' !== $ref && (string) ( isset( $row['source_ref'] ) ? $row['source_ref'] : '' ) !== $ref ) {
						return false;
					}

					if ( ! empty( $types ) && ! in_array( (string) ( isset( $row['source_type'] ) ? $row['source_type'] : '' ), $types, true ) ) {
						return false;
					}

					return true;
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					$cmp = strcmp( (string) $b['issued_at'], (string) $a['issued_at'] );

					return 0 !== $cmp ? $cmp : $b['id'] <=> $a['id'];
				}
			);

			return array_slice( $matches, 0, 1 );
		}

		// Generic by-id read (Enterprise Audit_Service::get_event and
		// any model reading one row by primary key).
		if ( 'SELECT * FROM %i WHERE id = %d' === $query ) {
			$id = (int) $args[1];

			return $this->filter_rows(
				$rows,
				static function ( $row ) use ( $id ) {
					return (int) $row['id'] === $id;
				}
			);
		}

		// Enterprise Audit_Log_Service::query()/count() - the merged
		// UNION ALL over the audit and events stores. args: [audit_table,
		// audit_on, type x2, object_type x2, object_id x2, actor x2,
		// has_from+from, has_to+to, category_like x2, search x4,
		// events_table, events_on, ev_type x2, object_id x2, actor x2,
		// has_from+from, has_to+to, search x3, (limit, offset)].
		if ( false !== strpos( $query, "UNION ALL SELECT 'events' AS source, id, CONCAT( 'certificate.', event_type ) AS event_type" ) ) {
			$audit_on    = (int) $args[1];
			$type        = (string) $args[2];
			$object_type = (string) $args[4];
			$object_id   = (int) $args[6];
			$actor       = (int) $args[8];
			$from        = (int) $args[10] ? (string) $args[11] : '';
			$to          = (int) $args[12] ? (string) $args[13] : '';
			$prefix      = $this->like_to_substring( (string) $args[14] );
			$needle      = $this->like_to_substring( (string) $args[17] );
			$events_tbl  = (string) $args[20];
			$events_on   = (int) $args[21];
			$ev_type     = (string) $args[22];

			$merged = [];

			if ( $audit_on ) {
				foreach ( $this->rows( $table ) as $row ) {
					if ( '' !== $type && (string) $row['event_type'] !== $type ) {
						continue;
					}
					if ( '' !== $object_type && (string) ( isset( $row['object_type'] ) ? $row['object_type'] : '' ) !== $object_type ) {
						continue;
					}
					if ( $object_id > 0 && (int) ( isset( $row['object_id'] ) ? $row['object_id'] : 0 ) !== $object_id ) {
						continue;
					}
					if ( $actor > 0 && (int) ( isset( $row['actor_id'] ) ? $row['actor_id'] : 0 ) !== $actor ) {
						continue;
					}
					if ( '' !== $from && (string) $row['created_at'] < $from ) {
						continue;
					}
					if ( '' !== $to && (string) $row['created_at'] > $to ) {
						continue;
					}
					if ( '' !== $prefix && 0 !== strpos( (string) $row['event_type'], $prefix ) ) {
						continue;
					}
					if ( '' !== $needle ) {
						$haystack = (string) $row['event_type'] . ' ' . (string) ( isset( $row['object_type'] ) ? $row['object_type'] : '' ) . ' ' . (string) ( isset( $row['meta_json'] ) ? $row['meta_json'] : '' );
						if ( false === stripos( $haystack, $needle ) ) {
							continue;
						}
					}

					$merged[] = [
						'source'      => 'audit',
						'id'          => (int) $row['id'],
						'event_type'  => (string) $row['event_type'],
						'object_type' => isset( $row['object_type'] ) ? $row['object_type'] : null,
						'object_id'   => isset( $row['object_id'] ) ? $row['object_id'] : null,
						'actor_id'    => isset( $row['actor_id'] ) ? $row['actor_id'] : null,
						'meta_json'   => isset( $row['meta_json'] ) ? $row['meta_json'] : null,
						'created_at'  => (string) $row['created_at'],
					];
				}
			}

			if ( $events_on ) {
				foreach ( $this->rows( $events_tbl ) as $row ) {
					if ( '' !== $ev_type && (string) $row['event_type'] !== $ev_type ) {
						continue;
					}
					if ( $object_id > 0 && (int) $row['certificate_id'] !== $object_id ) {
						continue;
					}
					if ( $actor > 0 && (int) ( isset( $row['actor_id'] ) ? $row['actor_id'] : 0 ) !== $actor ) {
						continue;
					}
					if ( '' !== $from && (string) $row['created_at'] < $from ) {
						continue;
					}
					if ( '' !== $to && (string) $row['created_at'] > $to ) {
						continue;
					}
					if ( '' !== $needle ) {
						$haystack = (string) $row['event_type'] . ' ' . (string) ( isset( $row['meta_json'] ) ? $row['meta_json'] : '' );
						if ( false === stripos( $haystack, $needle ) ) {
							continue;
						}
					}

					$merged[] = [
						'source'      => 'events',
						'id'          => (int) $row['id'],
						'event_type'  => 'certificate.' . (string) $row['event_type'],
						'object_type' => 'certificate',
						'object_id'   => (int) $row['certificate_id'],
						'actor_id'    => isset( $row['actor_id'] ) ? $row['actor_id'] : null,
						'meta_json'   => isset( $row['meta_json'] ) ? $row['meta_json'] : null,
						'created_at'  => (string) $row['created_at'],
					];
				}
			}

			if ( 0 === strpos( $query, 'SELECT COUNT(*)' ) ) {
				return [ [ 'count' => count( $merged ) ] ];
			}

			// The hardcoded ORDER BY branches: a primary key, then
			// created_at, source ASC, id.
			$primary = 'created_at';
			if ( false !== strpos( $query, 'ORDER BY event_type' ) ) {
				$primary = 'event_type';
			} elseif ( false !== strpos( $query, 'ORDER BY actor_id' ) ) {
				$primary = 'actor_id';
			}
			$desc = false !== strpos( $query, 'ORDER BY ' . $primary . ' DESC' );

			usort(
				$merged,
				static function ( $a, $b ) use ( $primary, $desc ) {
					$cmp = 'actor_id' === $primary
						? ( (int) $a['actor_id'] <=> (int) $b['actor_id'] )
						: strcmp( (string) $a[ $primary ], (string) $b[ $primary ] );
					if ( 0 === $cmp && 'created_at' !== $primary ) {
						$cmp = strcmp( $a['created_at'], $b['created_at'] );
					}
					if ( 0 === $cmp ) {
						// source ASC is always ascending, even in DESC branches.
						$src = strcmp( $a['source'], $b['source'] );
						if ( 0 !== $src ) {
							return $src;
						}
						$cmp = $a['id'] <=> $b['id'];
					}

					return $desc ? -$cmp : $cmp;
				}
			);

			$limit  = (int) $args[ count( $args ) - 2 ];
			$offset = (int) $args[ count( $args ) - 1 ];

			return array_slice( $merged, $offset, $limit );
		}

		// Enterprise Audit_Service::get_events / count: sentinel filters
		// (event_type, object_type, object_id, actor_id, date range,
		// category prefix LIKE, LIKE search), fixed-direction ORDER BY,
		// LIMIT/OFFSET. args: [table, type x2, object_type x2,
		// object_id x2, actor x2, has_from+from, has_to+to,
		// category_like x2, search x4, (limit, offset)].
		if ( false !== strpos( $query, "AND ( %s = '' OR event_type LIKE %s ) AND ( %s = '' OR event_type LIKE %s OR object_type LIKE %s OR meta_json LIKE %s )" ) ) {
			$type        = (string) $args[1];
			$object_type = (string) $args[3];
			$object_id   = (int) $args[5];
			$actor       = (int) $args[7];
			$from        = (int) $args[9] ? (string) $args[10] : '';
			$to          = (int) $args[11] ? (string) $args[12] : '';
			$prefix      = $this->like_to_substring( (string) $args[13] );
			$needle      = $this->like_to_substring( (string) $args[16] );

			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $type, $object_type, $object_id, $actor, $from, $to, $prefix, $needle ) {
					if ( '' !== $type && (string) $row['event_type'] !== $type ) {
						return false;
					}
					if ( '' !== $object_type && (string) ( isset( $row['object_type'] ) ? $row['object_type'] : '' ) !== $object_type ) {
						return false;
					}
					if ( $object_id > 0 && (int) ( isset( $row['object_id'] ) ? $row['object_id'] : 0 ) !== $object_id ) {
						return false;
					}
					if ( $actor > 0 && (int) ( isset( $row['actor_id'] ) ? $row['actor_id'] : 0 ) !== $actor ) {
						return false;
					}
					if ( '' !== $from && (string) $row['created_at'] < $from ) {
						return false;
					}
					if ( '' !== $to && (string) $row['created_at'] > $to ) {
						return false;
					}
					if ( '' !== $prefix && 0 !== strpos( (string) $row['event_type'], $prefix ) ) {
						return false;
					}
					if ( '' !== $needle ) {
						$haystack = (string) $row['event_type'] . ' ' . (string) ( isset( $row['object_type'] ) ? $row['object_type'] : '' ) . ' ' . (string) ( isset( $row['meta_json'] ) ? $row['meta_json'] : '' );
						if ( false === stripos( $haystack, $needle ) ) {
							return false;
						}
					}

					return true;
				}
			);

			if ( 0 === strpos( $query, 'SELECT COUNT(*)' ) ) {
				return [ [ 'count' => count( $matches ) ] ];
			}

			$desc = false !== strpos( $query, 'ORDER BY created_at DESC, id DESC' );
			usort(
				$matches,
				static function ( $a, $b ) use ( $desc ) {
					$cmp = strcmp( (string) $a['created_at'], (string) $b['created_at'] );
					if ( 0 === $cmp ) {
						$cmp = $a['id'] <=> $b['id'];
					}

					return $desc ? -$cmp : $cmp;
				}
			);

			$limit  = (int) $args[ count( $args ) - 2 ];
			$offset = (int) $args[ count( $args ) - 1 ];

			return array_slice( $matches, $offset, $limit );
		}

		// Enterprise Audit_Service::find_daily_summary - today's row for
		// a type and object (null object = keyless).
		if ( false !== strpos( $query, "AND ( ( %d = 0 AND object_id IS NULL ) OR ( %d <> 0 AND object_id = %d ) ) AND created_at >= %s AND created_at < %s ORDER BY id DESC LIMIT 1" ) ) {
			$type   = (string) $args[1];
			$object = (int) $args[2];
			$start  = (string) $args[5];
			$end    = (string) $args[6];

			$matches = $this->filter_rows(
				$rows,
				static function ( $row ) use ( $type, $object, $start, $end ) {
					if ( (string) $row['event_type'] !== $type ) {
						return false;
					}
					$row_object = isset( $row['object_id'] ) ? $row['object_id'] : null;
					if ( 0 === $object ? null !== $row_object : (int) $row_object !== $object ) {
						return false;
					}

					return (string) $row['created_at'] >= $start && (string) $row['created_at'] < $end;
				}
			);

			usort(
				$matches,
				static function ( $a, $b ) {
					return $b['id'] <=> $a['id'];
				}
			);

			return array_slice( $matches, 0, 1 );
		}

		// Enterprise audit stats / previews.
		if ( 'SELECT MAX(id) FROM %i' === $query ) {
			$max = 0;
			foreach ( $rows as $row ) {
				$max = max( $max, (int) $row['id'] );
			}

			return [ [ 'max' => $max ] ];
		}

		if ( 'SELECT MIN(created_at) FROM %i' === $query || 'SELECT MAX(created_at) FROM %i' === $query ) {
			$dates = array_map(
				static function ( $row ) {
					return (string) $row['created_at'];
				},
				$rows
			);
			sort( $dates );

			if ( empty( $dates ) ) {
				return [ [ 'value' => null ] ];
			}

			return [ [ 'value' => 0 === strpos( $query, 'SELECT MIN' ) ? $dates[0] : end( $dates ) ] ];
		}

		if ( 'SELECT COUNT(*) FROM %i WHERE created_at < %s' === $query || 'SELECT MIN(created_at) FROM %i WHERE created_at < %s' === $query ) {
			$cutoff = (string) $args[1];
			$older  = array_filter(
				$rows,
				static function ( $row ) use ( $cutoff ) {
					return (string) $row['created_at'] < $cutoff;
				}
			);

			if ( 0 === strpos( $query, 'SELECT COUNT' ) ) {
				return [ [ 'count' => count( $older ) ] ];
			}

			$dates = array_map(
				static function ( $row ) {
					return (string) $row['created_at'];
				},
				$older
			);
			sort( $dates );

			return [ [ 'value' => empty( $dates ) ? null : $dates[0] ] ];
		}

		throw new RuntimeException( 'PPCert_Fake_WPDB: unsupported query shape: ' . $query );
	}

	/**
	 * Group rows to (user_id, earliest datetime column) tuples - the
	 * past-completions GROUP BY user_id / MIN(column) shape.
	 *
	 * @param array[]       $rows   Matching rows.
	 * @param string        $column Datetime column to minimize.
	 * @param callable|null $score  Since 2.1: row => float|null; adds the
	 *                              MAX(score) column (null when none).
	 * @param array         $extra  Since 2.2: alias => column; adds those
	 *                              columns of the earliest row.
	 * @return array[] Rows of [ user_id, completed_at (, score) ], user_id order.
	 */
	private function group_earliest( $rows, $column, $score = null, $extra = [] ) {
		$earliest = [];
		$extras   = [];
		$best     = [];

		foreach ( $rows as $row ) {
			$user_id = (int) $row['user_id'];
			$value   = $row[ $column ];
			// Numeric columns (LearnDash unix timestamps) compare
			// numerically; datetimes lexically.
			$value = is_numeric( $value ) ? (int) $value : (string) $value;

			if ( ! isset( $earliest[ $user_id ] ) || $value < $earliest[ $user_id ] ) {
				$earliest[ $user_id ] = $value;
				$extras[ $user_id ]   = [];

				foreach ( $extra as $alias => $name ) {
					$extras[ $user_id ][ $alias ] = isset( $row[ $name ] ) ? $row[ $name ] : null;
				}
			}

			// MAX(score) semantics (2.1): NULLs ignored.
			$points = null === $score ? null : $score( $row );

			if ( null !== $points && ( ! isset( $best[ $user_id ] ) || $points > $best[ $user_id ] ) ) {
				$best[ $user_id ] = $points;
			}
		}

		ksort( $earliest );

		$result = [];

		foreach ( $earliest as $user_id => $completed_at ) {
			$entry = [
				'user_id'      => $user_id,
				'completed_at' => $completed_at,
			];

			if ( null !== $score ) {
				$entry['score'] = isset( $best[ $user_id ] ) ? $best[ $user_id ] : null;
			}

			$result[] = $entry + $extras[ $user_id ];
		}

		return $result;
	}

	/**
	 * Reduce a SQL LIKE pattern ('%needle%', esc_like-escaped) to its
	 * substring needle.
	 *
	 * @param string $like LIKE pattern.
	 * @return string Needle.
	 */
	private function like_to_substring( $like ) {
		$needle = trim( $like, '%' );

		return str_replace( [ '\\_', '\\%', '\\\\' ], [ '_', '%', '\\' ], $needle );
	}

	/**
	 * Project rows down to one column (mirrors a SELECT column list).
	 *
	 * @param array[] $rows   Full rows.
	 * @param string  $column Column to keep.
	 * @return array[] Projected rows.
	 */
	private function project_column( $rows, $column ) {
		return array_map(
			static function ( $row ) use ( $column ) {
				return [ $column => isset( $row[ $column ] ) ? $row[ $column ] : null ];
			},
			$rows
		);
	}

	/**
	 * Filter rows and reindex by id order.
	 *
	 * @param array[]  $rows      Candidate rows.
	 * @param callable $predicate Match predicate.
	 * @return array[] Matching rows.
	 */
	private function filter_rows( $rows, $predicate ) {
		$matches = array_values( array_filter( $rows, $predicate ) );

		usort(
			$matches,
			static function ( $a, $b ) {
				return $a['id'] <=> $b['id'];
			}
		);

		return $matches;
	}

	/**
	 * Read the certificate scope bindings (scoped flag, id csv, issued_by x2)
	 * starting at one argument offset.
	 *
	 * @param array $args   Prepared arguments.
	 * @param int   $offset Index of the scoped flag.
	 * @return array|null { issuer_ids: int[], issued_by: int } or null when unscoped.
	 */
	private function scope_from_args( array $args, $offset ) {
		if ( ! isset( $args[ $offset ] ) || 0 === (int) $args[ $offset ] ) {
			return null;
		}

		return [
			'issuer_ids' => array_filter( array_map( 'intval', explode( ',', (string) $args[ $offset + 1 ] ) ) ),
			'issued_by'  => (int) $args[ $offset + 2 ],
		];
	}

	/**
	 * The certificate scope rule: unscoped, or issuer in the list, or issued by the user.
	 *
	 * @param array      $row   Certificate row.
	 * @param array|null $scope Scope from scope_from_args().
	 * @return bool
	 */
	public static function scope_allows( array $row, $scope ) {
		if ( null === $scope ) {
			return true;
		}

		$issuer_id = isset( $row['issuer_id'] ) ? (int) $row['issuer_id'] : 0;
		$issued_by = isset( $row['issued_by'] ) ? (int) $row['issued_by'] : 0;

		return ( $issuer_id > 0 && in_array( $issuer_id, $scope['issuer_ids'], true ) )
			|| ( $scope['issued_by'] > 0 && $issued_by === $scope['issued_by'] );
	}
}
