<?php
/**
 * Privacy handling for the records addons keep in core tables
 *
 * Free creates `ppcert_approvals` (Enterprise's approval requests),
 * `ppcert_uploads` (Educator's outside certificates), and
 * `ppcert_orders` (School's print orders) but writes to none of them.
 * All hold personal data that outlives a deactivated addon, so the
 * personal data exporter and eraser for them live here and work whether
 * or not the addon is active (Feature 2.2-004 FR-011).
 *
 * @package PressPrimer_Certificate
 * @subpackage Utilities
 * @since 2.2.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Addon records class
 *
 * @since 2.2.0
 */
class PressPrimer_Certificate_Addon_Records {

	/**
	 * Rows of each table handled per exporter/eraser page
	 *
	 * @since 2.2.0
	 * @var int
	 */
	const BATCH_SIZE = 25;

	/**
	 * Folder in the uploads directory that holds outside certificate files
	 *
	 * Part of the contract with Educator: a row's file is
	 * `{uploads}/ppcert-uploads/{file_key}`, with no extension.
	 *
	 * @since 2.2.0
	 * @var string
	 */
	const UPLOADS_DIR = 'ppcert-uploads';

	/**
	 * Register the exporter and eraser
	 *
	 * @since 2.2.0
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', [ __CLASS__, 'register_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ __CLASS__, 'register_eraser' ] );
	}

	/**
	 * Register the exporter
	 *
	 * @since 2.2.0
	 *
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['ppcert-addon-records'] = [
			'exporter_friendly_name' => __( 'PressPrimer Certificate Requests, Outside Certificates, and Print Orders', 'pressprimer-certificate' ),
			'callback'               => [ __CLASS__, 'export' ],
		];

		return $exporters;
	}

	/**
	 * Register the eraser
	 *
	 * @since 2.2.0
	 *
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['ppcert-addon-records'] = [
			'eraser_friendly_name' => __( 'PressPrimer Certificate Requests, Outside Certificates, and Print Orders', 'pressprimer-certificate' ),
			'callback'             => [ __CLASS__, 'erase' ],
		];

		return $erasers;
	}

	/**
	 * Approvals table name
	 *
	 * @since 2.2.0
	 *
	 * @return string
	 */
	public static function approvals_table() {
		global $wpdb;

		return $wpdb->prefix . 'ppcert_approvals';
	}

	/**
	 * Outside certificates table name
	 *
	 * @since 2.2.0
	 *
	 * @return string
	 */
	public static function uploads_table() {
		global $wpdb;

		return $wpdb->prefix . 'ppcert_uploads';
	}

	/**
	 * Print orders table name
	 *
	 * @since 2.2.0
	 *
	 * @return string
	 */
	public static function orders_table() {
		global $wpdb;

		return $wpdb->prefix . 'ppcert_orders';
	}

	/**
	 * Whether an award waiting for approval has reserved a credential ID
	 *
	 * @since 2.2.0
	 *
	 * @param string $credential_id Stored-form ID.
	 * @param int    $except        Request id to ignore: the one being approved.
	 * @return bool
	 */
	public static function is_credential_reserved( $credential_id, $except = 0 ) {
		global $wpdb;

		$request_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE credential_id = %s AND status IN ( 'pending', 'processing' )",
				self::approvals_table(),
				(string) $credential_id
			)
		);

		return $request_id > 0 && $request_id !== (int) $except;
	}

	/**
	 * Absolute path of an outside certificate's file
	 *
	 * The key is checked before it becomes part of a path: 32 to 64
	 * lowercase hexadecimal characters, so it can never leave the folder.
	 *
	 * @since 2.2.0
	 *
	 * @param string $file_key The row's file_key.
	 * @return string Path, or '' for an invalid key or unusable uploads folder.
	 */
	public static function upload_path( $file_key ) {
		if ( ! preg_match( '/\A[a-f0-9]{32,64}\z/', (string) $file_key ) ) {
			return '';
		}

		$uploads = wp_upload_dir( null, false );

		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}

		return trailingslashit( $uploads['basedir'] ) . self::UPLOADS_DIR . '/' . $file_key;
	}

	/**
	 * Export a person's approval requests, outside certificates, and
	 * print orders
	 *
	 * An approver's internal note is not included.
	 *
	 * @since 2.2.0
	 *
	 * @param string $email Email address being exported.
	 * @param int    $page  Batch page (1-based).
	 * @return array { data: array, done: bool }
	 */
	public static function export( $email, $page = 1 ) {
		$user    = get_user_by( 'email', $email );
		$user_id = $user ? (int) $user->ID : 0;
		$offset  = ( max( 1, (int) $page ) - 1 ) * self::BATCH_SIZE;

		$requests = self::person_requests( $user_id, (string) $email, $offset );
		$uploads  = self::person_uploads( $user_id, $offset );
		$orders   = self::person_orders( $user_id, (string) $email, $offset );
		$items    = [];

		foreach ( $requests as $request ) {
			$items[] = [
				'group_id'    => 'ppcert-requests',
				'group_label' => __( 'Certificate Requests', 'pressprimer-certificate' ),
				'item_id'     => 'ppcert-request-' . (int) $request->id,
				'data'        => self::request_data( $request ),
			];
		}

		foreach ( $uploads as $upload ) {
			$items[] = [
				'group_id'    => 'ppcert-uploads',
				'group_label' => __( 'Outside Certificates', 'pressprimer-certificate' ),
				'item_id'     => 'ppcert-upload-' . (int) $upload->id,
				'data'        => self::upload_data( $upload ),
			];
		}

		foreach ( $orders as $order ) {
			$items[] = [
				'group_id'    => 'ppcert-orders',
				'group_label' => __( 'Printed Certificates', 'pressprimer-certificate' ),
				'item_id'     => 'ppcert-order-' . (int) $order->id,
				'data'        => self::order_data( $order ),
			];
		}

		return [
			'data' => $items,
			'done' => max( count( $requests ), count( $uploads ), count( $orders ) ) < self::BATCH_SIZE,
		];
	}

	/**
	 * Erase a person's approval requests, outside certificates, and print
	 * orders
	 *
	 * Open requests are deleted. Decided ones stay as a record that a
	 * decision was made, with everything about the person removed.
	 * Outside certificates are deleted with their files. Print orders not
	 * sent yet are deleted; a sent one stays as a record of what was
	 * bought, with everything about the person removed.
	 *
	 * @since 2.2.0
	 *
	 * @param string $email Email address being erased.
	 * @param int    $page  Batch page (1-based); every pass reads the first
	 *                      batch, because handled rows no longer match.
	 * @return array { items_removed: int, items_retained: int, messages: string[], done: bool }
	 */
	public static function erase( $email, $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress eraser signature.
		$user    = get_user_by( 'email', $email );
		$user_id = $user ? (int) $user->ID : 0;

		$requests = self::person_requests( $user_id, (string) $email, 0 );
		$uploads  = self::person_uploads( $user_id, 0 );
		$orders   = self::person_orders( $user_id, (string) $email, 0 );
		$removed  = 0;
		$retained = 0;
		$sent     = false;

		foreach ( $requests as $request ) {
			if ( self::erase_request( $request ) ) {
				++$removed;
			} else {
				++$retained;
			}
		}

		foreach ( $uploads as $upload ) {
			if ( self::erase_upload( $upload ) ) {
				++$removed;
			} else {
				++$retained;
			}
		}

		foreach ( $orders as $order ) {
			if ( self::erase_order( $order ) ) {
				++$removed;
				$sent = $sent || ! self::is_unsent_order( $order );
			} else {
				++$retained;
			}
		}

		// A row that could not be handled is still in the first batch, so
		// a pass that achieved nothing ends the run instead of repeating.
		$done = max( count( $requests ), count( $uploads ), count( $orders ) ) < self::BATCH_SIZE || 0 === $removed;

		if ( $done && $user_id > 0 ) {
			$removed += self::clear_actor( $user_id );
		}

		$messages = [];

		if ( $retained > 0 ) {
			$messages[] = __( 'Some certificate requests, outside certificates, or print orders could not be removed. Check that the uploads folder is writable, then try again.', 'pressprimer-certificate' );
		}

		if ( $sent ) {
			$messages[] = __( 'The printing company keeps its own records of printed certificates. Contact it to have those removed.', 'pressprimer-certificate' );
		}

		return [
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => $done,
		];
	}

	/**
	 * One batch of requests about a person: their account's, plus one-off
	 * requests addressed to their email
	 *
	 * @since 2.2.0
	 *
	 * @param int    $user_id User id (0 when the email has no account).
	 * @param string $email   Email address.
	 * @param int    $offset  Row offset.
	 * @return object[]
	 */
	private static function person_requests( $user_id, $email, $offset ) {
		global $wpdb;

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.*, t.title AS template_title FROM %i a LEFT JOIN %i t ON t.id = a.template_id WHERE ( ( %d > 0 AND a.recipient_id = %d ) OR ( a.source_type = 'one_off' AND a.recipient_email = %s ) ) ORDER BY a.id ASC LIMIT %d OFFSET %d",
				self::approvals_table(),
				PressPrimer_Certificate_Template::table(),
				absint( $user_id ),
				absint( $user_id ),
				(string) $email,
				self::BATCH_SIZE,
				absint( $offset )
			)
		);
	}

	/**
	 * One batch of a person's outside certificates
	 *
	 * @since 2.2.0
	 *
	 * @param int $user_id User id.
	 * @param int $offset  Row offset.
	 * @return object[]
	 */
	private static function person_uploads( $user_id, $offset ) {
		global $wpdb;

		if ( $user_id < 1 ) {
			return [];
		}

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d',
				self::uploads_table(),
				absint( $user_id ),
				self::BATCH_SIZE,
				absint( $offset )
			)
		);
	}

	/**
	 * One batch of a person's print orders: their account's, plus orders
	 * for one-off certificates sent to their email
	 *
	 * @since 2.2.0
	 *
	 * @param int    $user_id User id (0 when the email has no account).
	 * @param string $email   Email address.
	 * @param int    $offset  Row offset.
	 * @return object[]
	 */
	private static function person_orders( $user_id, $email, $offset ) {
		global $wpdb;

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT o.*, t.title AS template_title FROM %i o LEFT JOIN %i t ON t.id = o.template_id WHERE ( ( %d > 0 AND o.user_id = %d ) OR o.recipient_email = %s ) ORDER BY o.id ASC LIMIT %d OFFSET %d',
				self::orders_table(),
				PressPrimer_Certificate_Template::table(),
				absint( $user_id ),
				absint( $user_id ),
				(string) $email,
				self::BATCH_SIZE,
				absint( $offset )
			)
		);
	}

	/**
	 * Whether a print order certainly never reached the printing company
	 *
	 * An order being sent may exist there before its number is stored
	 * here, so it counts as sent.
	 *
	 * @since 2.2.0
	 *
	 * @param object $order Orders row.
	 * @return bool
	 */
	private static function is_unsent_order( $order ) {
		return '' === (string) $order->provider_order_id
			&& empty( $order->submitted_at )
			&& in_array( (string) $order->status, [ 'waiting', 'scheduled', 'attention', 'cancelled' ], true );
	}

	/**
	 * Delete an unsent print order, or remove the person from a sent one
	 *
	 * @since 2.2.0
	 *
	 * @param object $order Orders row.
	 * @return bool Whether it was handled.
	 */
	private static function erase_order( $order ) {
		global $wpdb;

		if ( self::is_unsent_order( $order ) ) {
			return (bool) $wpdb->delete( self::orders_table(), [ 'id' => (int) $order->id ], [ '%d' ] );
		}

		return (bool) $wpdb->update(
			self::orders_table(),
			[
				'user_id'         => 0,
				'recipient_email' => null,
				'address_json'    => null,
				'tracking_json'   => null,
				'last_error'      => null,
				'updated_at'      => current_time( 'mysql', true ),
			],
			[ 'id' => (int) $order->id ],
			[ '%d', '%s', '%s', '%s', '%s', '%s' ],
			[ '%d' ]
		);
	}

	/**
	 * Delete an open request, or remove the person from a decided one
	 *
	 * @since 2.2.0
	 *
	 * @param object $request Approvals row.
	 * @return bool Whether it was handled.
	 */
	private static function erase_request( $request ) {
		global $wpdb;

		if ( ! in_array( (string) $request->status, [ 'approved', 'rejected', 'cancelled' ], true ) ) {
			return (bool) $wpdb->delete( self::approvals_table(), [ 'id' => (int) $request->id ], [ '%d' ] );
		}

		return (bool) $wpdb->update(
			self::approvals_table(),
			[
				'recipient_id'    => 0,
				'recipient_name'  => null,
				'recipient_email' => null,
				'pending_key'     => null,
				'credential_id'   => null,
				'occurrence'      => null,
				'args_json'       => null,
				'values_json'     => null,
				'note'            => null,
				'updated_at'      => current_time( 'mysql', true ),
			],
			[ 'id' => (int) $request->id ],
			[ '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ],
			[ '%d' ]
		);
	}

	/**
	 * Delete an outside certificate and its file
	 *
	 * The row stays when its file can't be deleted, so the file is never
	 * left behind with nothing pointing to it.
	 *
	 * @since 2.2.0
	 *
	 * @param object $upload Uploads row.
	 * @return bool Whether both are gone.
	 */
	private static function erase_upload( $upload ) {
		global $wpdb;

		$path = self::upload_path( (string) $upload->file_key );

		if ( '' !== $path && file_exists( $path ) ) {
			wp_delete_file( $path );
			clearstatcache( true, $path );

			if ( file_exists( $path ) ) {
				return false;
			}
		}

		return (bool) $wpdb->delete( self::uploads_table(), [ 'id' => (int) $upload->id ], [ '%d' ] );
	}

	/**
	 * Clear a person's user id from requests they made or decided, and
	 * print orders they started, for other people
	 *
	 * @since 2.2.0
	 *
	 * @param int $user_id User id.
	 * @return int Rows changed.
	 */
	private static function clear_actor( $user_id ) {
		global $wpdb;

		$now     = current_time( 'mysql', true );
		$changed = (int) $wpdb->update(
			self::approvals_table(),
			[
				'issued_by'  => 0,
				'updated_at' => $now,
			],
			[ 'issued_by' => $user_id ],
			[ '%d', '%s' ],
			[ '%d' ]
		);

		$changed += (int) $wpdb->update(
			self::approvals_table(),
			[
				'decided_by' => null,
				'updated_at' => $now,
			],
			[ 'decided_by' => $user_id ],
			[ '%d', '%s' ],
			[ '%d' ]
		);

		$changed += (int) $wpdb->update(
			self::orders_table(),
			[
				'created_by' => 0,
				'updated_at' => $now,
			],
			[ 'created_by' => $user_id ],
			[ '%d', '%s' ],
			[ '%d' ]
		);

		return $changed;
	}

	/**
	 * A request's exported fields
	 *
	 * @since 2.2.0
	 *
	 * @param object $request Approvals row with template_title.
	 * @return array[] Name and value pairs.
	 */
	private static function request_data( $request ) {
		$statuses = [
			'approved'  => __( 'Approved', 'pressprimer-certificate' ),
			'rejected'  => __( 'Rejected', 'pressprimer-certificate' ),
			'cancelled' => __( 'Cancelled', 'pressprimer-certificate' ),
		];
		$status   = (string) $request->status;

		$fields = [
			__( 'Certificate', 'pressprimer-certificate' ) => isset( $request->template_title ) ? (string) $request->template_title : '',
			__( 'Name', 'pressprimer-certificate' )        => (string) $request->recipient_name,
			__( 'Email', 'pressprimer-certificate' )       => (string) $request->recipient_email,
			__( 'Source', 'pressprimer-certificate' )      => (string) $request->source_type,
			__( 'Status', 'pressprimer-certificate' )      => isset( $statuses[ $status ] ) ? $statuses[ $status ] : __( 'Waiting for approval', 'pressprimer-certificate' ),
			__( 'Earned', 'pressprimer-certificate' )      => self::display_datetime( $request->issued_at ),
			__( 'Expires', 'pressprimer-certificate' )     => self::display_datetime( $request->expires_at ),
			__( 'Decided', 'pressprimer-certificate' )     => self::display_datetime( $request->decided_at ),
		];

		$args = json_decode( (string) $request->args_json, true );
		$args = is_array( $args ) ? $args : [];

		// Later sources win, as they do when the certificate is issued.
		$values = self::flatten( json_decode( (string) $request->values_json, true ) );

		foreach ( [ 'merge_overrides', 'row_values', 'row_extras' ] as $key ) {
			if ( isset( $args[ $key ] ) ) {
				$values = array_merge( $values, self::flatten( $args[ $key ] ) );
			}
		}

		return self::pairs( $fields + $values );
	}

	/**
	 * An outside certificate's exported fields
	 *
	 * @since 2.2.0
	 *
	 * @param object $upload Uploads row.
	 * @return array[] Name and value pairs.
	 */
	private static function upload_data( $upload ) {
		return self::pairs(
			[
				__( 'Certificate', 'pressprimer-certificate' ) => (string) $upload->title,
				__( 'Issued by', 'pressprimer-certificate' ) => (string) $upload->issuer_name,
				__( 'Issued', 'pressprimer-certificate' )  => self::display_day( $upload->issued_on ),
				__( 'Expires', 'pressprimer-certificate' ) => self::display_day( $upload->expires_on ),
				__( 'Link', 'pressprimer-certificate' )    => (string) $upload->link_url,
				__( 'File', 'pressprimer-certificate' )    => (string) $upload->original_name,
				__( 'Added', 'pressprimer-certificate' )   => self::display_datetime( $upload->created_at ),
			]
		);
	}

	/**
	 * A print order's exported fields
	 *
	 * @since 2.2.0
	 *
	 * @param object $order Orders row with template_title.
	 * @return array[] Name and value pairs.
	 */
	private static function order_data( $order ) {
		$statuses = [
			'waiting'   => __( 'Waiting', 'pressprimer-certificate' ),
			'scheduled' => __( 'Scheduled', 'pressprimer-certificate' ),
			'sending'   => __( 'Sending', 'pressprimer-certificate' ),
			'ordered'   => __( 'Ordered', 'pressprimer-certificate' ),
			'printing'  => __( 'Printing', 'pressprimer-certificate' ),
			'shipped'   => __( 'Shipped', 'pressprimer-certificate' ),
			'finished'  => __( 'Finished', 'pressprimer-certificate' ),
			'attention' => __( 'Needs attention', 'pressprimer-certificate' ),
			'cancelled' => __( 'Cancelled', 'pressprimer-certificate' ),
		];
		$status   = (string) $order->status;

		$fields = [
			__( 'Certificate', 'pressprimer-certificate' ) => isset( $order->template_title ) ? (string) $order->template_title : '',
			__( 'Email', 'pressprimer-certificate' )       => (string) $order->recipient_email,
			__( 'Product', 'pressprimer-certificate' )     => (string) $order->product,
			__( 'Status', 'pressprimer-certificate' )      => isset( $statuses[ $status ] ) ? $statuses[ $status ] : $status,
			__( 'Requested', 'pressprimer-certificate' )   => self::display_datetime( $order->created_at ),
			__( 'Sent to printer', 'pressprimer-certificate' ) => self::display_datetime( $order->submitted_at ),
			__( 'Finished', 'pressprimer-certificate' )    => self::display_datetime( $order->finished_at ),
		];

		return self::pairs(
			$fields
			+ self::flatten( json_decode( (string) $order->address_json, true ), 'address' )
			+ self::flatten( json_decode( (string) $order->tracking_json, true ), 'tracking' )
		);
	}

	/**
	 * Turn a label => value map into export pairs, without empty values
	 *
	 * @since 2.2.0
	 *
	 * @param array $fields Label => value.
	 * @return array[]
	 */
	private static function pairs( array $fields ) {
		$pairs = [];

		foreach ( $fields as $name => $value ) {
			if ( '' !== (string) $value ) {
				$pairs[] = [
					'name'  => (string) $name,
					'value' => (string) $value,
				];
			}
		}

		return $pairs;
	}

	/**
	 * Flatten stored values to dotted name => text
	 *
	 * @since 2.2.0
	 *
	 * @param mixed  $values Decoded JSON.
	 * @param string $prefix Name so far.
	 * @param int    $depth  Levels left.
	 * @return array<string,string>
	 */
	private static function flatten( $values, $prefix = '', $depth = 4 ) {
		$flat = [];

		if ( ! is_array( $values ) || $depth < 1 ) {
			return $flat;
		}

		foreach ( $values as $key => $value ) {
			$name = '' === $prefix ? (string) $key : $prefix . '.' . $key;

			if ( is_array( $value ) ) {
				$flat = array_merge( $flat, self::flatten( $value, $name, $depth - 1 ) );
			} elseif ( is_scalar( $value ) ) {
				$flat[ $name ] = (string) $value;
			}
		}

		return $flat;
	}

	/**
	 * A UTC datetime in the site's date format and time zone
	 *
	 * @since 2.2.0
	 *
	 * @param string|null $utc MySQL UTC datetime.
	 * @return string
	 */
	private static function display_datetime( $utc ) {
		return empty( $utc ) ? '' : (string) wp_date( get_option( 'date_format' ), strtotime( $utc . ' UTC' ) );
	}

	/**
	 * A calendar date in the site's date format, with no time zone shift
	 *
	 * @since 2.2.0
	 *
	 * @param string|null $day Y-m-d.
	 * @return string
	 */
	private static function display_day( $day ) {
		return empty( $day ) ? '' : (string) wp_date( get_option( 'date_format' ), strtotime( $day . ' UTC' ), new DateTimeZone( 'UTC' ) );
	}
}
