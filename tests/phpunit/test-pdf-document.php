<?php
/**
 * PDF document tests
 *
 * Which files a PDF may contain, and proof that rendering makes no web
 * request (Feature 2.2-007).
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 2.2.0
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/doubles/class-ppcert-request-trap.php';

/**
 * PDF document test case
 *
 * @since 2.2.0
 */
class Test_PDF_Document extends TestCase {

	/**
	 * A folder of this test's own, holding "uploads" and "outside".
	 *
	 * @var string
	 */
	private $base = '';

	/**
	 * Build the folders.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		ppcert_tests_reset_hooks();

		$this->base = sys_get_temp_dir() . '/ppcert-doc-' . uniqid();
		mkdir( $this->base . '/uploads/2026', 0777, true );
		mkdir( $this->base . '/outside' );

		foreach ( [ 'uploads/2026/logo.png', 'outside/logo.png' ] as $file ) {
			$image = imagecreatetruecolor( 8, 8 );
			imagepng( $image, $this->base . '/' . $file );
		}

		$GLOBALS['ppcert_test_uploads_dir']      = $this->base . '/uploads';
		$GLOBALS['ppcert_test_attachment_files'] = [];
	}

	/**
	 * Remove the folders.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['ppcert_test_uploads_dir'], $GLOBALS['ppcert_test_multisite'] );
		$GLOBALS['ppcert_test_attachment_files'] = [];
		ppcert_tests_reset_hooks();

		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $this->base, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}

		rmdir( $this->base );
		parent::tearDown();
	}

	/**
	 * Shorthand for the check.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	private function allowed( $path ) {
		return PressPrimer_Certificate_PDF_Document::is_allowed_file( $path );
	}

	/**
	 * Real files in uploads, the plugin, and the temporary folder pass;
	 * the same kind of file anywhere else does not.
	 *
	 * @return void
	 */
	public function test_allowed_folders() {
		$temp = tempnam( sys_get_temp_dir(), 'ppcert' );

		$this->assertTrue( $this->allowed( $this->base . '/uploads/2026/logo.png' ) );
		$this->assertTrue( $this->allowed( PPCERT_PLUGIN_DIR . 'fonts/manifest.json' ) );
		$this->assertTrue( $this->allowed( $temp ) );
		unlink( $temp );

		$this->assertFalse( $this->allowed( $temp ), 'A missing file' );
		$this->assertFalse( $this->allowed( $this->base . '/uploads/2026' ), 'A folder' );
		$this->assertFalse( $this->allowed( $this->base . '/outside/logo.png' ), 'Another folder inside the temporary folder' );
		$this->assertFalse( $this->allowed( $this->base . '/uploads/../outside/logo.png' ), 'Climbing out' );
		$this->assertTrue( $this->allowed( $this->base . '/uploads/2026/../2026/logo.png' ), 'Climbing and staying inside' );

		mkdir( $this->base . '/uploads-old' );
		copy( $this->base . '/outside/logo.png', $this->base . '/uploads-old/logo.png' );
		$this->assertFalse( $this->allowed( $this->base . '/uploads-old/logo.png' ), 'A folder whose name starts the same' );
	}

	/**
	 * Addresses of every kind are refused.
	 *
	 * @return void
	 */
	public function test_addresses_are_refused() {
		$file = $this->base . '/uploads/2026/logo.png';

		foreach (
			[
				'',
				'http://example.test/logo.png',
				'HTTPS://example.test/logo.png',
				'ftp://example.test/logo.png',
				'//example.test/logo.png',
				'file://' . $file,
				'php://filter/resource=' . $file,
				'phar://' . $file,
				'data:image/png;base64,AAAA',
				'*' . $file,
				'@' . file_get_contents( $file ),
				$file . "\0.png",
			] as $address
		) {
			$this->assertFalse( $this->allowed( $address ), substr( $address, 0, 40 ) );
		}
	}

	/**
	 * Symbolic links: a linked uploads folder works, a link that leads out
	 * of it does not.
	 *
	 * @return void
	 */
	public function test_symbolic_links() {
		if ( ! @symlink( $this->base . '/uploads', $this->base . '/linked' ) ) {
			$this->markTestSkipped( 'Symbolic links are not available.' );
		}

		$GLOBALS['ppcert_test_uploads_dir'] = $this->base . '/linked';
		$this->assertTrue( $this->allowed( $this->base . '/linked/2026/logo.png' ) );

		symlink( $this->base . '/outside/logo.png', $this->base . '/uploads/link.png' );
		$this->assertFalse( $this->allowed( $this->base . '/linked/link.png' ) );
	}

	/**
	 * Media kept elsewhere: the whole network's uploads on multisite, and
	 * folders a site adds itself. The root of the disk can't be added.
	 *
	 * @return void
	 */
	public function test_other_media_folders() {
		$network = $this->base . '/uploads/2026/logo.png';
		mkdir( $this->base . '/uploads/sites/7', 0777, true );
		$GLOBALS['ppcert_test_uploads_dir'] = $this->base . '/uploads/sites/7';

		$this->assertFalse( $this->allowed( $network ) );
		$GLOBALS['ppcert_test_multisite'] = true;
		$this->assertTrue( $this->allowed( $network ) );

		$outside = $this->base . '/outside/logo.png';
		$extra   = '/';
		add_filter(
			'ppcert_pdf_allowed_dirs',
			static function ( $dirs ) use ( &$extra ) {
				$dirs[] = $extra;
				return $dirs;
			}
		);

		$this->assertFalse( $this->allowed( $outside ) );
		$extra = $this->base . '/outside';
		$this->assertTrue( $this->allowed( $outside ) );
	}

	/**
	 * Windows paths compare in one form.
	 *
	 * @return void
	 */
	public function test_windows_paths() {
		$normalize = [ PressPrimer_Certificate_PDF_Document::class, 'normalize' ];
		$dirs      = [ $normalize( 'c:\\inetpub\\wp-content\\uploads\\' ), $normalize( '\\\\server\\share\\uploads' ) ];

		$inside = static function ( $path ) use ( $normalize, $dirs ) {
			return PressPrimer_Certificate_PDF_Document::is_inside( $normalize( $path ), $dirs );
		};

		$this->assertTrue( $inside( 'C:\\inetpub\\wp-content\\uploads\\2026\\logo.png' ) );
		$this->assertTrue( $inside( 'C:/inetpub/wp-content/uploads/logo.png' ) );
		$this->assertTrue( $inside( '\\\\server\\share\\uploads\\logo.png' ) );
		$this->assertFalse( $inside( 'D:\\inetpub\\wp-content\\uploads\\logo.png' ) );
		$this->assertFalse( $inside( 'C:\\inetpub\\wp-content\\uploads-old\\logo.png' ) );
	}

	/**
	 * The trap catches requests, so the tests below mean something.
	 *
	 * @return void
	 */
	public function test_the_trap_catches_requests() {
		PPCert_Test_Request_Trap::set();
		@file_get_contents( 'http://example.test/a.png' );
		@getimagesize( 'https://example.test/b.png' );

		if ( function_exists( 'curl_init' ) ) {
			$curl = curl_init( 'http://example.test/c.png' );
			curl_setopt_array( $curl, [ CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 300 ] );
			curl_exec( $curl );
		}

		$expected = [ 'http://example.test/a.png', 'https://example.test/b.png' ];
		$this->assertSame( function_exists( 'curl_init' ) ? array_merge( $expected, [ 'cURL' ] ) : $expected, PPCert_Test_Request_Trap::release() );
	}

	/**
	 * Given web addresses directly, the document places nothing and asks
	 * for nothing.
	 *
	 * @return void
	 */
	public function test_the_document_requests_nothing() {
		$pdf = new PressPrimer_Certificate_PDF_Document( 'P', 'pt', [ 200, 200 ], true, 'UTF-8', false );
		$pdf->AddPage();

		PPCert_Test_Request_Trap::set();
		$results = [
			$pdf->Image( 'http://example.test/a.png', 0, 0, 50, 50 ),
			$pdf->Image( '*https://example.test/a.png', 0, 0, 50, 50 ),
			$pdf->Image( '//example.test/a.png', 0, 0, 50, 50 ),
		];
		$pdf->writeHTML( '<link rel="stylesheet" type="text/css" href="http://example.test/a.css"><img src="http://example.test/a.png" width="20" height="20">' );
		$requests = PPCert_Test_Request_Trap::release();

		$this->assertSame( [ false, false, false ], $results );
		$this->assertSame( [], $requests );
	}

	/**
	 * A library failure is an exception, not the end of the request.
	 *
	 * @return void
	 */
	public function test_errors_are_exceptions() {
		$pdf = new PressPrimer_Certificate_PDF_Document( 'P', 'pt', [ 200, 200 ], true, 'UTF-8', false );

		$this->expectException( RuntimeException::class );
		$pdf->Error( 'No.' );
	}

	/**
	 * The layouts to render: every starter, and a wallet-size card with an
	 * image, an uploaded font, and a QR code.
	 *
	 * @return array
	 */
	public static function layouts() {
		$sets = [];

		foreach ( glob( PPCERT_PLUGIN_DIR . 'templates/starter-*.json' ) as $file ) {
			$sets[ basename( $file ) ] = [ json_decode( (string) file_get_contents( $file ), true ) ];
		}

		$sets['card'] = [ json_decode( (string) file_get_contents( PPCERT_PLUGIN_DIR . 'tests/playwright/fixtures/parity-card-wallet.json' ), true ) ];

		return $sets;
	}

	/**
	 * No render makes a web request, in the PDF or the preview, even when
	 * an attachment resolves to a web address.
	 *
	 * @dataProvider layouts
	 *
	 * @param array $layout Layout document.
	 * @return void
	 */
	public function test_renders_request_nothing( $layout ) {
		if ( isset( $layout['pages'] ) ) {
			$elements = &$layout['pages'][0]['elements'];
		} else {
			$elements = &$layout['elements'];
		}

		$this->assertNotEmpty( $elements );

		// An uploaded font, as Educator registers one.
		foreach ( [ 'playfairdisplay.php', 'playfairdisplay.z', 'playfairdisplay.ctg.z' ] as $name ) {
			copy( PPCERT_PLUGIN_DIR . 'fonts/tcpdf/' . $name, $this->base . '/uploads/' . $name );
		}

		$fonts = $this->base . '/uploads/';
		add_filter(
			'ppcert_designer_fonts',
			static function ( $registered ) use ( $fonts ) {
				$registered['uploaded'] = [
					'label'    => 'Uploaded',
					'variants' => [
						'regular' => [
							'tcpdf_font' => 'playfairdisplay',
							'tcpdf_file' => $fonts . 'playfairdisplay.php',
							'ttf_file'   => PPCERT_PLUGIN_DIR . 'fonts/playfair-display/PlayfairDisplay-Regular.ttf',
							'metrics'    => [ 'ascent' => 1082 ],
						],
					],
				];
				return $registered;
			}
		);

		$GLOBALS['ppcert_test_attachment_files'] = [
			901 => $this->base . '/uploads/2026/logo.png',
			902 => 'http://example.test/logo.png',
			903 => $this->base . '/outside/logo.png',
		];

		$box = [ 'x' => 5, 'y' => 5, 'w' => 60, 'h' => 60, 'z' => 90 ];

		foreach ( [ 901, 902, 903 ] as $id ) {
			$elements[] = $box + [
				'id'    => 'el_image' . $id,
				'type'  => 'image',
				'props' => [ 'attachment_id' => $id, 'fit' => 'contain', 'opacity' => 0.5 ],
			];
		}

		$elements[] = $box + [
			'id'    => 'el_font',
			'type'  => 'text',
			'props' => [
				'content'     => 'Uploaded',
				'font_family' => 'uploaded',
				'font_size'   => 10,
				'color'       => '#000000',
				'align'       => 'left',
				'line_height' => 1.2,
				'bold'        => false,
				'italic'      => false,
			],
		];
		$elements[] = $box + [
			'id'    => 'el_code',
			'type'  => 'qr',
			'props' => [ 'dark_color' => '#000000', 'light_color' => '' ],
		];

		$renderer = new PressPrimer_Certificate_PDF_Renderer();

		PPCert_Test_Request_Trap::set();
		$pdf          = $renderer->render_pdf( $layout, [], [ 'context' => 'download', 'credential_id' => 'AAAA-BBBB-CCCC' ] );
		$pdf_warnings = $renderer->get_last_render_warnings();
		$png          = $renderer->render_png( $layout, [], [ 'dpi' => 40 ] );
		$png_warnings = $renderer->get_last_render_warnings();
		$requests     = PPCert_Test_Request_Trap::release();

		$this->assertSame( [], $requests );
		$this->assertIsString( $pdf );
		$this->assertIsString( $png );
		unlink( $pdf );
		is_file( $png ) && unlink( $png );

		foreach ( [ $pdf_warnings, $png_warnings ] as $warnings ) {
			$skipped = array_column( $warnings, 'warning', 'element' );
			$this->assertArrayNotHasKey( 'el_image901', $skipped );
			$this->assertSame( 'attachment_not_allowed', $skipped['el_image902'] );
			$this->assertSame( 'attachment_not_allowed', $skipped['el_image903'] );
			$this->assertNotContains( 'font_family_fallback', $skipped );
		}
	}
}
