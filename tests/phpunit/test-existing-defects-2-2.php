<?php
/**
 * Defects fixed in 2.2 (Feature 2.2-008, Prompt 2.7)
 *
 * Source titles (F11), discarding a running bulk job (F12), large
 * networks (F14), left-behind previews (F16), page caches (F10), and
 * half-transparent images in PDFs. F6 is tested with its adapters.
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 2.2.0
 */

use PHPUnit\Framework\TestCase;

/**
 * A PDF document that shows what it writes for a transparent picture.
 */
class PPCert_Test_Transparency_Document extends PressPrimer_Certificate_PDF_Document {

	/**
	 * Center color of each temporary file: mask, then colors.
	 *
	 * @var int[][]
	 */
	public $centers = [];

	/**
	 * Read the file instead of placing it.
	 *
	 * @param string $file File.
	 * @param mixed  ...$args The rest.
	 * @return int
	 */
	public function Image( $file, $x = null, $y = null, $w = 0, $h = 0, $type = '', $link = '', $align = '', $resize = false, $dpi = 300, $palign = '', $ismask = false, $imgmask = false, $border = 0, $fitbox = false, $hidden = false, $fitonpage = false, $alt = false, $altimgs = [] ) { // phpcs:ignore
		$image           = imagecreatefrompng( $file );
		$this->centers[] = array_values( imagecolorsforindex( $image, imagecolorat( $image, 5, 5 ) ) );

		return 1;
	}

	/**
	 * Run the transparency handling on a file.
	 *
	 * @param string $file File.
	 * @return void
	 */
	public function place( $file ) {
		$this->ImagePngAlpha( $file, 0, 0, 10, 10, 10, 10, 'PNG', '', '', false, 72, '' );
	}
}

/**
 * Test case.
 *
 * @since 2.2.0
 */
class Test_Existing_Defects_2_2 extends TestCase { // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test case follows its double.

	/**
	 * The fake wpdb for the current test.
	 *
	 * @var PPCert_Fake_WPDB
	 */
	private $wpdb;

	/**
	 * Reset state.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		ppcert_tests_reset_hooks();
		ppcert_tests_reset_transients();
		$this->wpdb = ppcert_tests_reset_wpdb();

		$GLOBALS['ppcert_test_options']      = [];
		$GLOBALS['ppcert_test_posts']        = [];
		$GLOBALS['ppcert_test_user_caps']    = true;
		$GLOBALS['ppcert_test_current_user'] = 1;
	}

	/**
	 * Leave no network behind for other tests.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['ppcert_test_multisite'], $GLOBALS['ppcert_test_sites'], $GLOBALS['ppcert_test_switched'] );
		$_GET = [];
		parent::tearDown();
	}

	/**
	 * A quiz outside the picker's first page is named by its own plugin,
	 * never by a post that happens to have the same ID (F11).
	 *
	 * @return void
	 */
	public function test_award_tab_names_the_right_source() {
		add_filter(
			'ppcert_register_trigger_types',
			static function ( $types ) {
				foreach ( [ 'own_ids', 'posts_only' ] as $id ) {
					$types[ $id ] = [
						'id'            => $id,
						'label'         => $id,
						'source_picker' => static fn() => [],
					];
				}

				$types['own_ids']['source_title'] = static function ( $ref ) {
					return '12' === $ref ? 'Fire Safety Quiz' : '';
				};

				return $types;
			}
		);

		foreach ( [ 12, 13 ] as $id ) {
			$GLOBALS['ppcert_test_posts'][ $id ] = (object) [
				'ID'         => $id,
				'post_type'  => 'page',
				'post_title' => 'Privacy Policy',
			];
		}

		$template_id = $this->wpdb->seed_row(
			'wp_ppcert_templates',
			[
				'title'       => 'Award',
				'status'      => 'draft',
				'layout_json' => '{}',
				'deleted_at'  => null,
			]
		);

		$rows = [];

		foreach ( [ [ 'own_ids', '12' ], [ 'own_ids', '13' ], [ 'posts_only', '12' ] ] as $pair ) {
			$rows[] = [
				'trigger_type' => $pair[0],
				'source_ref'   => $pair[1],
				'conditions'   => [],
				'is_active'    => true,
			];
		}

		PressPrimer_Certificate_Trigger::replace_for_template( $template_id, $rows );

		$items = ( new PressPrimer_Certificate_REST_Triggers_Controller() )
			->get_triggers( new WP_REST_Request( [ 'id' => $template_id ] ) )->get_data();

		$this->assertSame( [ 'Fire Safety Quiz', '', 'Privacy Policy' ], array_column( $items, 'source_label' ) );
		$this->assertSame( [ true, false, true ], array_column( $items, 'source_found' ) );
	}

	/**
	 * Bundled adapters hand their title lookup to the registry (F11).
	 *
	 * @return void
	 */
	public function test_adapters_register_a_title_lookup() {
		( new PPCert_Test_Double_Adapter() )->register();

		$types = PressPrimer_Certificate_Trigger_Registry::get_types();

		$this->assertIsCallable( $types['double_lms']['source_title'] );
	}

	/**
	 * Seed certificates and start a bulk job.
	 *
	 * @return array The job.
	 */
	private function start_bulk_job() {
		$GLOBALS['ppcert_test_users'] = [
			1 => (object) [
				'ID'           => 1,
				'display_name' => 'Avery Admin',
				'user_email'   => 'avery@example.test',
			],
		];

		$ids = [];

		for ( $i = 1; $i <= 6; $i++ ) {
			$ids[] = $this->wpdb->seed_row(
				PressPrimer_Certificate_Certificate::table(),
				[
					'uuid'                 => 'bulk-' . $i,
					'credential_id'        => 'CRED0000000' . $i,
					'recipient_id'         => 7,
					'template_id'          => 1,
					'status'               => 'issued',
					'issued_at'            => '2026-06-12 00:00:00',
					'expires_at'           => null,
					'layout_snapshot_json' => '{}',
					'merge_data_json'      => '{}',
				]
			);
		}

		add_filter( 'ppcert_bulk_chunk_size', static fn() => 2 );

		return PressPrimer_Certificate_Bulk_Action_Service::create( 1, 'revoke', $ids );
	}

	/**
	 * Certificates revoked so far.
	 *
	 * @return int
	 */
	private function revoked() {
		return count( array_keys( array_column( $this->wpdb->rows( PressPrimer_Certificate_Certificate::table() ), 'status' ), 'revoked', true ) );
	}

	/**
	 * Discarding a job from another window stops it at the next chunk, for
	 * good (F12).
	 *
	 * @return void
	 */
	public function test_discarding_a_running_bulk_job_stops_it() {
		$job       = $this->start_bulk_job();
		$completed = 0;
		$seen      = 0;

		add_action(
			'ppcert_certificates_bulk_completed',
			static function () use ( &$completed ) {
				++$completed;
			}
		);
		// The other window, while the second chunk (rows 3 and 4) runs.
		add_action(
			'ppcert_certificate_revoked',
			static function () use ( &$seen, $job ) {
				if ( 3 === ++$seen ) {
					PressPrimer_Certificate_Bulk_Action_Service::cancel( $job['id'], 1 );
				}
			}
		);

		$result = PressPrimer_Certificate_Bulk_Action_Service::run( $job['id'], 1 );

		$this->assertSame( 4, $this->revoked(), 'The chunk under way finishes; no other starts' );
		$this->assertSame( 'discarded', $result['status'] );
		$this->assertSame( 'discarded', PressPrimer_Certificate_Bulk_Action_Service::get( $job['id'] )['status'] );
		$this->assertSame( 4, PressPrimer_Certificate_Bulk_Action_Service::get( $job['id'] )['counts']['done'], 'The counts say how far it got' );
		$this->assertNull( PressPrimer_Certificate_Bulk_Action_Service::lock_holder(), 'The next job can start' );
		$this->assertSame( 0, $completed );

		PressPrimer_Certificate_Bulk_Action_Service::run( $job['id'], 1 );
		$this->assertSame( 4, $this->revoked(), 'It does not come back' );
	}

	/**
	 * A job removed while it runs is not written back (F12).
	 *
	 * @return void
	 */
	public function test_a_removed_bulk_job_stays_removed() {
		$job = $this->start_bulk_job();

		add_action(
			'ppcert_certificate_revoked',
			static function () use ( $job ) {
				delete_option( PressPrimer_Certificate_Bulk_Action_Service::JOB_PREFIX . $job['id'] );
			}
		);

		PressPrimer_Certificate_Bulk_Action_Service::run( $job['id'], 1 );

		$this->assertSame( 2, $this->revoked() );
		$this->assertNull( PressPrimer_Certificate_Bulk_Action_Service::get( $job['id'] ) );
	}

	/**
	 * Network activation and uninstall reach every site (F14).
	 *
	 * @return void
	 */
	public function test_every_site_of_a_large_network() {
		$GLOBALS['ppcert_test_multisite'] = true;
		$GLOBALS['ppcert_test_sites']     = range( 1, 130 );
		$GLOBALS['ppcert_test_switched']  = [];

		PressPrimer_Certificate_Activator::activate( true );
		$this->assertCount( 130, $GLOBALS['ppcert_test_switched'] );

		$this->assertMatchesRegularExpression(
			"/get_sites\(\s*array\([^;]*'number' => 0/",
			(string) file_get_contents( PPCERT_PLUGIN_DIR . 'uninstall.php' ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		);
	}

	/**
	 * A site activation missed is set up once, on a network only (F14).
	 *
	 * @return void
	 */
	public function test_a_missed_site_is_set_up_later() {
		PressPrimer_Certificate_Activator::maybe_setup_site();
		$this->assertFalse( get_option( 'ppcert_version' ), 'Not on a single site' );

		$GLOBALS['ppcert_test_multisite'] = true;
		$GLOBALS['ppcert_test_cron']      = [];
		PressPrimer_Certificate_Activator::maybe_setup_site();
		$this->assertSame( PPCERT_VERSION, get_option( 'ppcert_version' ) );
		$this->assertArrayHasKey( 'ppcert_prune_events', $GLOBALS['ppcert_test_cron'] );

		$GLOBALS['ppcert_test_cron'] = [];
		PressPrimer_Certificate_Activator::maybe_setup_site();
		$this->assertSame( [], $GLOBALS['ppcert_test_cron'], 'Only once' );
	}

	/**
	 * The daily cleanup removes previews older than a day (F16).
	 *
	 * @return void
	 */
	public function test_daily_cleanup_removes_old_previews() {
		$uploads = wp_upload_dir();
		$dir     = $uploads['basedir'] . '/ppcert-previews';
		wp_mkdir_p( $dir );

		$files = [
			'preview-1-old.pdf'   => 25,
			'preview-1-today.pdf' => 23,
			'index.html'          => 99,
		];

		foreach ( $files as $name => $hours ) {
			touch( $dir . '/' . $name, time() - $hours * HOUR_IN_SECONDS );
		}

		$this->assertSame( 1, PressPrimer_Certificate_REST_Templates_Controller::prune_previews() );
		clearstatcache();
		$this->assertFileDoesNotExist( $dir . '/preview-1-old.pdf' );
		$this->assertFileExists( $dir . '/preview-1-today.pdf' );
		$this->assertFileExists( $dir . '/index.html' );

		unlink( $dir . '/preview-1-today.pdf' );
	}

	/**
	 * Verification results are kept out of page caches; the empty form is
	 * not (F10).
	 *
	 * @return void
	 */
	public function test_verification_results_are_not_cached() {
		$told = 0;
		add_action(
			'litespeed_control_set_nocache',
			static function () use ( &$told ) {
				++$told;
			}
		);

		PressPrimer_Certificate_Verification_Page::prevent_result_caching();
		$this->assertSame( 0, $told );

		$_GET['ppcert_id'] = 'CRED00000042';
		PressPrimer_Certificate_Verification_Page::prevent_result_caching();
		$this->assertSame( 1, $told );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	}

	/**
	 * Certificate pages are kept out of page caches, found or not (F10).
	 *
	 * @return void
	 */
	public function test_certificate_pages_are_not_cached() {
		$told = 0;
		add_action(
			'litespeed_control_set_nocache',
			static function () use ( &$told ) {
				++$told;
			}
		);

		$query = new class() {
			/**
			 * The credential asked for.
			 *
			 * @var string
			 */
			public $credential = '';

			/**
			 * Main query.
			 *
			 * @return bool
			 */
			public function is_main_query() {
				return true;
			}

			/**
			 * Query var.
			 *
			 * @return string
			 */
			public function get() {
				return $this->credential;
			}

			/**
			 * Not found.
			 *
			 * @return void
			 */
			public function set_404() {}
		};

		PressPrimer_Certificate_View_Page::inject_virtual_page( [], $query );
		$this->assertSame( 0, $told, 'Other pages are left alone' );

		$query->credential = 'CRED00000042';
		PressPrimer_Certificate_View_Page::inject_virtual_page( [], $query );
		$this->assertSame( 1, $told );
	}

	/**
	 * A half-transparent picture keeps its colors, with an even
	 * transparency (ADR 007).
	 *
	 * @return void
	 */
	public function test_half_transparent_images_keep_their_colors() {
		if ( extension_loaded( 'imagick' ) ) {
			$this->markTestSkipped( 'Imagick handles transparency here.' );
		}

		$image = imagecreatetruecolor( 10, 10 );
		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		imagefill( $image, 0, 0, imagecolorallocatealpha( $image, 200, 30, 30, 64 ) );
		$file = tempnam( sys_get_temp_dir(), 'ppcert' );
		imagepng( $image, $file );

		$document = new PPCert_Test_Transparency_Document();
		$document->place( $file );
		unlink( $file );

		$this->assertSame( [ 126, 126, 126, 0 ], $document->centers[0], 'Half transparent' );
		$this->assertSame( [ 200, 30, 30, 0 ], $document->centers[1], 'The original red' );
	}
}
