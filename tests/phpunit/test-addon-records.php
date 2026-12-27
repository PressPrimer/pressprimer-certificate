<?php
/**
 * Addon records privacy tests (Feature 2.2-004 FR-011)
 *
 * The exporter and eraser for approval requests and outside
 * certificates, which free runs whether or not the addon is active.
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 2.2.0
 */

use PHPUnit\Framework\TestCase;

/**
 * Addon records test case
 *
 * @since 2.2.0
 */
class Test_Addon_Records extends TestCase {

	/**
	 * The fake wpdb for the current test.
	 *
	 * @var PPCert_Fake_WPDB
	 */
	private $wpdb;

	/**
	 * Files and folders to remove afterwards.
	 *
	 * @var string[]
	 */
	private $paths = [];

	/**
	 * Reset state, seed two people and a template.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		ppcert_tests_reset_hooks();
		$this->wpdb = ppcert_tests_reset_wpdb();

		$GLOBALS['ppcert_test_options'] = [ 'date_format' => 'Y-m-d' ];
		$GLOBALS['ppcert_test_users']   = [
			7 => (object) [
				'ID'           => 7,
				'display_name' => 'Dana Whitfield',
				'user_email'   => 'dana@example.test',
			],
			8 => (object) [
				'ID'           => 8,
				'display_name' => 'Sam Ortega',
				'user_email'   => 'sam@example.test',
			],
		];

		$this->wpdb->seed_row( 'wp_ppcert_templates', [ 'title' => 'Completion Award' ] );
	}

	/**
	 * Remove files made by a test.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ( $this->paths as $path ) {
			if ( is_dir( $path ) ) {
				rmdir( $path );
			} elseif ( file_exists( $path ) ) {
				unlink( $path );
			}
		}

		parent::tearDown();
	}

	/**
	 * Seed an approval request.
	 *
	 * @param array $overrides Column overrides.
	 * @return int Row id.
	 */
	private function seed_request( array $overrides = [] ) {
		return $this->wpdb->seed_row(
			'wp_ppcert_approvals',
			array_merge(
				[
					'status'          => 'pending',
					'pending_key'     => str_repeat( 'a', 64 ),
					'credential_id'   => null,
					'template_id'     => 1,
					'issuer_id'       => null,
					'recipient_id'    => 7,
					'recipient_name'  => null,
					'recipient_email' => null,
					'issued_by'       => 8,
					'source_type'     => 'ppq_quiz',
					'source_ref'      => '12',
					'occurrence'      => '900',
					'issued_at'       => '2026-07-01 12:00:00',
					'expires_at'      => null,
					'args_json'       => '{"recipient_id":7,"row_values":{"recipient.job_title":"Nurse"},"row_extras":{"print":{"address":{"city":"Halifax"}}}}',
					'values_json'     => '{"source.score":"92%"}',
					'certificate_id'  => null,
					'decided_by'      => null,
					'decided_at'      => null,
					'note'            => null,
				],
				$overrides
			)
		);
	}

	/**
	 * Seed an outside certificate with its file on disk.
	 *
	 * @param int    $user_id  Owner.
	 * @param string $file_key File key.
	 * @return string The file's path.
	 */
	private function seed_upload( $user_id, $file_key ) {
		$this->wpdb->seed_row(
			'wp_ppcert_uploads',
			[
				'user_id'       => $user_id,
				'title'         => 'First Aid',
				'issuer_name'   => 'Red Cross',
				'issued_on'     => '2026-03-01',
				'expires_on'    => null,
				'link_url'      => null,
				'file_key'      => $file_key,
				'original_name' => 'first-aid.pdf',
				'mime'          => 'application/pdf',
				'file_size'     => 9,
				'created_at'    => '2026-04-02 12:00:00',
			]
		);

		$path = PressPrimer_Certificate_Addon_Records::upload_path( $file_key );
		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, 'pdf-bytes' );

		$this->paths[] = $path;

		return $path;
	}

	/**
	 * An export item's fields as name => value.
	 *
	 * @param array $item Export item.
	 * @return array
	 */
	private function pairs( array $item ) {
		return array_column( $item['data'], 'value', 'name' );
	}

	/**
	 * Both handlers register through the WordPress filters.
	 *
	 * @return void
	 */
	public function test_handlers_register() {
		$exporters = PressPrimer_Certificate_Addon_Records::register_exporter( [] );
		$erasers   = PressPrimer_Certificate_Addon_Records::register_eraser( [] );

		$this->assertIsCallable( $exporters['ppcert-addon-records']['callback'] );
		$this->assertIsCallable( $erasers['ppcert-addon-records']['callback'] );
	}

	/**
	 * Export holds the person's own records, with their typed values, and
	 * leaves out other people's and the approver's internal note.
	 *
	 * @return void
	 */
	public function test_export() {
		$this->seed_request( [ 'note' => 'Internal remark' ] );
		$this->seed_request( [ 'recipient_id' => 8 ] );
		$this->seed_upload( 7, str_repeat( 'b', 32 ) );
		$this->seed_upload( 8, str_repeat( 'c', 32 ) );

		$result = PressPrimer_Certificate_Addon_Records::export( 'dana@example.test' );

		$this->assertTrue( $result['done'] );
		$this->assertCount( 2, $result['data'] );

		$request = $this->pairs( $result['data'][0] );
		$this->assertSame( 'Completion Award', $request['Certificate'] );
		$this->assertSame( 'Waiting for approval', $request['Status'] );
		$this->assertSame( '2026-07-01', $request['Earned'] );
		$this->assertSame( '92%', $request['source.score'] );
		$this->assertSame( 'Nurse', $request['recipient.job_title'] );
		$this->assertSame( 'Halifax', $request['print.address.city'] );
		$this->assertStringNotContainsString( 'Internal remark', (string) wp_json_encode( $result ) );

		$upload = $this->pairs( $result['data'][1] );
		$this->assertSame( 'First Aid', $upload['Certificate'] );
		$this->assertSame( '2026-03-01', $upload['Issued'] );
		$this->assertSame( 'first-aid.pdf', $upload['File'] );
		$this->assertArrayNotHasKey( 'Expires', $upload );
	}

	/**
	 * Damaged stored JSON exports the rest of the request.
	 *
	 * @return void
	 */
	public function test_export_survives_damaged_json() {
		$this->seed_request(
			[
				'args_json'   => '{broken',
				'values_json' => 'null',
			]
		);

		$result = PressPrimer_Certificate_Addon_Records::export( 'dana@example.test' );

		$this->assertSame( 'ppq_quiz', $this->pairs( $result['data'][0] )['Source'] );
	}

	/**
	 * A one-off request is found by email, with no account, whatever the
	 * letter case; an account request never matches by email alone.
	 *
	 * @return void
	 */
	public function test_one_off_matches_by_email() {
		$one_off = [
			'recipient_id'    => 0,
			'recipient_name'  => 'Lee Park',
			'recipient_email' => 'Lee@example.test',
			'source_type'     => 'one_off',
		];
		$this->seed_request( $one_off );
		$this->seed_request( array_merge( $one_off, [ 'source_type' => 'manual' ] ) );

		$result = PressPrimer_Certificate_Addon_Records::export( 'lee@example.test' );
		$this->assertCount( 1, $result['data'] );
		$this->assertSame( 'Lee Park', $this->pairs( $result['data'][0] )['Name'] );

		$erased = PressPrimer_Certificate_Addon_Records::erase( 'lee@example.test' );
		$this->assertSame( 1, $erased['items_removed'] );
		$this->assertCount( 1, $this->wpdb->rows( 'wp_ppcert_approvals' ) );
	}

	/**
	 * Erase: open requests go, decided ones lose the person, files go
	 * with their rows, and other people's records stay.
	 *
	 * @return void
	 */
	public function test_erase() {
		$this->seed_request();
		$this->seed_request( [ 'status' => 'processing' ] );
		$decided = $this->seed_request(
			[
				'status'         => 'rejected',
				'pending_key'    => null,
				'decided_by'     => 8,
				'decided_at'     => '2026-07-02 09:00:00',
				'note'           => 'About Dana',
			]
		);
		$other   = $this->seed_request(
			[
				'status'       => 'approved',
				'recipient_id' => 8,
				'issued_by'    => 7,
				'decided_by'   => 7,
			]
		);
		$mine    = $this->seed_upload( 7, str_repeat( 'd', 64 ) );
		$theirs  = $this->seed_upload( 8, str_repeat( 'e', 64 ) );

		$result = PressPrimer_Certificate_Addon_Records::erase( 'dana@example.test' );

		$this->assertTrue( $result['done'] );
		$this->assertSame( 0, $result['items_retained'] );
		$this->assertSame( [], $result['messages'] );

		$rows = array_column( $this->wpdb->rows( 'wp_ppcert_approvals' ), null, 'id' );
		$this->assertSame( [ $decided, $other ], array_keys( $rows ) );

		$this->assertSame( 0, $rows[ $decided ]['recipient_id'] );
		foreach ( [ 'args_json', 'values_json', 'note', 'occurrence', 'recipient_name', 'recipient_email' ] as $column ) {
			$this->assertNull( $rows[ $decided ][ $column ], $column );
		}
		$this->assertSame( 'rejected', $rows[ $decided ]['status'] );
		$this->assertSame( 8, $rows[ $decided ]['decided_by'], 'The approver is another person' );

		$this->assertSame( 8, $rows[ $other ]['recipient_id'] );
		$this->assertSame( 0, $rows[ $other ]['issued_by'] );
		$this->assertNull( $rows[ $other ]['decided_by'] );

		$this->assertFileDoesNotExist( $mine );
		$this->assertFileExists( $theirs );
		$this->assertCount( 1, $this->wpdb->rows( 'wp_ppcert_uploads' ) );
	}

	/**
	 * More than one batch is erased over several passes.
	 *
	 * @return void
	 */
	public function test_erase_pages_through_batches() {
		$total = PressPrimer_Certificate_Addon_Records::BATCH_SIZE + 3;

		for ( $i = 0; $i < $total; $i++ ) {
			$this->seed_request( [ 'status' => 0 === $i % 2 ? 'pending' : 'approved' ] );
		}

		$this->assertFalse( PressPrimer_Certificate_Addon_Records::erase( 'dana@example.test' )['done'] );
		$this->assertTrue( PressPrimer_Certificate_Addon_Records::erase( 'dana@example.test', 2 )['done'] );
		$this->assertSame( [], PressPrimer_Certificate_Addon_Records::export( 'dana@example.test' )['data'] );
	}

	/**
	 * A file that can't be deleted keeps its row, is reported, and can't
	 * make the eraser run forever.
	 *
	 * @return void
	 */
	public function test_undeletable_file_is_reported() {
		for ( $i = 0; $i < PressPrimer_Certificate_Addon_Records::BATCH_SIZE; $i++ ) {
			$key  = str_pad( dechex( $i ), 32, 'f', STR_PAD_LEFT );
			$path = $this->seed_upload( 7, $key );

			// A folder in the file's place can't be removed as a file.
			unlink( $path );
			mkdir( $path );
		}

		// The stub warns where WordPress's own function stays silent.
		$result = @PressPrimer_Certificate_Addon_Records::erase( 'dana@example.test' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$this->assertTrue( $result['done'] );
		$this->assertSame( 0, $result['items_removed'] );
		$this->assertSame( PressPrimer_Certificate_Addon_Records::BATCH_SIZE, $result['items_retained'] );
		$this->assertCount( 1, $result['messages'] );
		$this->assertCount( PressPrimer_Certificate_Addon_Records::BATCH_SIZE, $this->wpdb->rows( 'wp_ppcert_uploads' ) );
	}

	/**
	 * Only a plain key becomes a path.
	 *
	 * @return void
	 */
	public function test_upload_path_refuses_anything_but_a_key() {
		$key = str_repeat( 'a', 32 );

		$this->assertStringEndsWith( '/ppcert-uploads/' . $key, PressPrimer_Certificate_Addon_Records::upload_path( $key ) );

		foreach ( [ '', '../../wp-config.php', $key . "\n", $key . '/..', $key . '.php', strtoupper( $key ), str_repeat( 'a', 31 ), str_repeat( 'a', 65 ) ] as $bad ) {
			$this->assertSame( '', PressPrimer_Certificate_Addon_Records::upload_path( $bad ) );
		}
	}

	/**
	 * An unknown email does nothing.
	 *
	 * @return void
	 */
	public function test_unknown_email() {
		$this->seed_request();

		$this->assertSame( [], PressPrimer_Certificate_Addon_Records::export( 'nobody@example.test' )['data'] );
		$this->assertSame( 0, PressPrimer_Certificate_Addon_Records::erase( 'nobody@example.test' )['items_removed'] );
		$this->assertCount( 1, $this->wpdb->rows( 'wp_ppcert_approvals' ) );
	}

	/**
	 * Seed a print order.
	 *
	 * @param array $overrides Column overrides.
	 * @return int Row id.
	 */
	private function seed_order( array $overrides = [] ) {
		static $seq = 0;
		$seq++;

		return $this->wpdb->seed_row(
			'wp_ppcert_orders',
			array_merge(
				[
					'origin'            => 'template',
					'origin_key'        => 'key-' . $seq,
					'certificate_id'    => 1,
					'template_id'       => 1,
					'user_id'           => 7,
					'recipient_email'   => null,
					'provider'          => 'prodigi',
					'mode'              => 'live',
					'product'           => 'Letter',
					'status'            => 'waiting',
					'status_reason'     => null,
					'address_json'      => '{"name":"Dana Whitfield","city":"Halifax"}',
					'provider_order_id' => null,
					'provider_asset_id' => null,
					'cost'              => null,
					'currency'          => null,
					'tracking_json'     => null,
					'last_error'        => 'Internal: 422',
					'created_by'        => 8,
					'created_at'        => '2026-07-01 12:00:00',
					'submitted_at'      => null,
					'finished_at'       => null,
				],
				$overrides
			)
		);
	}

	/**
	 * Print orders: exported with address and tracking; unsent ones are
	 * deleted, sent ones keep only what was bought.
	 *
	 * @return void
	 */
	public function test_print_orders() {
		$this->seed_order();
		$this->seed_order( [ 'status' => 'cancelled' ] );
		$sending = $this->seed_order( [ 'status' => 'sending' ] );
		$shipped = $this->seed_order(
			[
				'status'            => 'shipped',
				'provider_order_id' => 'ord_1',
				'cost'              => '12.50',
				'tracking_json'     => '[{"number":"CP123"}]',
				'submitted_at'      => '2026-07-02 09:00:00',
			]
		);
		$theirs  = $this->seed_order(
			[
				'user_id'    => 8,
				'created_by' => 7,
			]
		);
		$one_off = $this->seed_order(
			[
				'user_id'         => 0,
				'recipient_email' => 'Lee@example.test',
			]
		);

		$export = PressPrimer_Certificate_Addon_Records::export( 'dana@example.test' );
		$this->assertCount( 4, $export['data'] );
		$this->assertSame(
			[
				'Certificate'       => 'Completion Award',
				'Product'           => 'Letter',
				'Status'            => 'Shipped',
				'Requested'         => '2026-07-01',
				'Sent to printer'   => '2026-07-02',
				'address.name'      => 'Dana Whitfield',
				'address.city'      => 'Halifax',
				'tracking.0.number' => 'CP123',
			],
			$this->pairs( $export['data'][3] )
		);

		$result = PressPrimer_Certificate_Addon_Records::erase( 'dana@example.test' );
		$this->assertTrue( $result['done'] );
		$this->assertSame( 0, $result['items_retained'] );
		$this->assertCount( 1, $result['messages'], 'Told that the printing company has its own records' );

		$rows = array_column( $this->wpdb->rows( 'wp_ppcert_orders' ), null, 'id' );
		$this->assertSame( [ $sending, $shipped, $theirs, $one_off ], array_keys( $rows ) );

		foreach ( [ $sending, $shipped ] as $id ) {
			$this->assertSame( 0, $rows[ $id ]['user_id'] );
			foreach ( [ 'address_json', 'tracking_json', 'last_error' ] as $column ) {
				$this->assertNull( $rows[ $id ][ $column ], $column );
			}
		}
		$this->assertSame( 'ord_1', $rows[ $shipped ]['provider_order_id'] );
		$this->assertSame( '12.50', $rows[ $shipped ]['cost'] );
		$this->assertSame( 0, $rows[ $theirs ]['created_by'] );
		$this->assertNotNull( $rows[ $theirs ]['address_json'] );

		// Someone with no account, and nothing sent: no message.
		$result = PressPrimer_Certificate_Addon_Records::erase( 'lee@example.test' );
		$this->assertSame( [ 1, [] ], [ $result['items_removed'], $result['messages'] ] );
		$this->assertSame( [], PressPrimer_Certificate_Addon_Records::export( 'lee@example.test' )['data'] );
	}
}
