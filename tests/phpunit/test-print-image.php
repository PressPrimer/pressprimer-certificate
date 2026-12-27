<?php
/**
 * Print image tests (Feature 2.2-004 FR-010)
 *
 * render_certificate_image(): exact sizes, formats, refusals, the memory
 * check, strict mode, and the GD drawing a paid print depends on (faded
 * images, thick ellipses, rounded corners).
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 2.2.0
 */

use PHPUnit\Framework\TestCase;

/**
 * Print image test case
 *
 * @since 2.2.0
 */
class Test_Print_Image extends TestCase {

	/**
	 * The fake wpdb for the current test.
	 *
	 * @var PPCert_Fake_WPDB
	 */
	private $wpdb;

	/**
	 * Files to delete.
	 *
	 * @var string[]
	 */
	private $files = [];

	/**
	 * Memory limit to restore.
	 *
	 * @var string
	 */
	private $limit = '';

	/**
	 * Reset state.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		ppcert_tests_reset_hooks();
		$this->wpdb  = ppcert_tests_reset_wpdb();
		$this->limit = (string) ini_get( 'memory_limit' );

		$GLOBALS['ppcert_test_options']          = [];
		$GLOBALS['ppcert_test_attachment_files'] = [];

		$this->wpdb->seed_row(
			'wp_ppcert_templates',
			[
				'title'      => 'Award',
				'status'     => 'published',
				'deleted_at' => null,
			]
		);
	}

	/**
	 * Remove files and restore the limit.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		ini_set( 'memory_limit', $this->limit ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Restores the test's own change.

		foreach ( $this->files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}

		parent::tearDown();
	}

	/**
	 * Seed a landscape A4 certificate.
	 *
	 * @param array  $elements Page elements.
	 * @param string $status   Certificate status.
	 * @return int Row id.
	 */
	private function certificate( array $elements = [], $status = 'issued' ) {
		return $this->wpdb->seed_row(
			'wp_ppcert_certificates',
			[
				'uuid'                 => 'print-1',
				'credential_id'        => 'CERTAAAA0001',
				'template_id'          => 1,
				'recipient_id'         => 7,
				'source_type'          => 'manual',
				'status'               => $status,
				'layout_snapshot_json' => wp_json_encode(
					[
						'layout_schema_version' => 1,
						'page'                  => [
							'size'        => 'a4',
							'orientation' => 'landscape',
							'width'       => 842,
							'height'      => 595,
						],
						'background'            => [ 'color' => '#ffffff' ],
						'elements'              => $elements,
					]
				),
				'merge_data_json'      => '{}',
				'issued_at'            => '2026-07-01 12:00:00',
				'expires_at'           => null,
			]
		);
	}

	/**
	 * An element on the page.
	 *
	 * @param string $type  Element type.
	 * @param array  $props Properties.
	 * @return array
	 */
	private function element( $type, array $props ) {
		return [
			'id'       => 'el-1',
			'type'     => $type,
			'x'        => 100,
			'y'        => 100,
			'w'        => 200,
			'h'        => 200,
			'z'        => 0,
			'rotation' => 0,
			'props'    => $props,
		];
	}

	/**
	 * Render and return the file.
	 *
	 * @param int   $id   Certificate id.
	 * @param array $args Image arguments.
	 * @return string
	 */
	private function render( $id, array $args = [] ) {
		$path = PressPrimer_Certificate_PDF_Renderer::render_certificate_image( $id, $args );

		$this->assertIsString( $path, is_wp_error( $path ) ? $path->get_error_message() : '' );
		$this->files[] = $path;

		return $path;
	}

	/**
	 * A pixel's red, green, and blue at 72 DPI, where a pixel is a point.
	 *
	 * @param string $path Image file.
	 * @param int    $x    X.
	 * @param int    $y    Y.
	 * @return int[]
	 */
	private function pixel( $path, $x, $y ) {
		$rgb = imagecolorat( imagecreatefrompng( $path ), $x, $y );

		return [ ( $rgb >> 16 ) & 255, ( $rgb >> 8 ) & 255, $rgb & 255 ];
	}

	/**
	 * Sizes: the largest that fits, turned to match the page, with the
	 * page's shape kept; or by resolution.
	 *
	 * @return void
	 */
	public function test_sizes() {
		$id    = $this->certificate();
		$cases = [
			[ [], 3508, 2479 ],
			[ [ 'dpi' => 72 ], 842, 595 ],
			[ [ 'width' => 1000 ], 1000, 707 ],
			[ [ 'height' => 1000 ], 1415, 1000 ],
			[
				[
					'width'  => 1000,
					'height' => 1000,
				],
				1000,
				707,
			],
			// Letter portrait, for a landscape certificate.
			[
				[
					'width'  => 850,
					'height' => 1100,
				],
				1100,
				777,
			],
		];

		foreach ( $cases as $case ) {
			$info = getimagesize( $this->render( $id, $case[0] ) );
			$this->assertSame( [ $case[1], $case[2], 'image/png' ], [ $info[0], $info[1], $info['mime'] ] );
		}

		$jpg = $this->render(
			$id,
			[
				'dpi'    => 150,
				'format' => 'jpg',
			]
		);
		$this->assertSame( 'image/jpeg', getimagesize( $jpg )['mime'] );
		$this->assertSame( [ 150, 150 ], imageresolution( imagecreatefromjpeg( $jpg ) ), 'Prints at its real size' );
	}

	/**
	 * Refusals are errors, never images.
	 *
	 * @return void
	 */
	public function test_refusals() {
		$code = static function ( $result ) {
			return is_wp_error( $result ) ? $result->get_error_code() : 'none';
		};

		$this->assertSame( 'ppcert_invalid_certificate', $code( PressPrimer_Certificate_PDF_Renderer::render_certificate_image( 999 ) ) );
		$this->assertSame( 'ppcert_certificate_revoked', $code( PressPrimer_Certificate_PDF_Renderer::render_certificate_image( $this->certificate( [], 'revoked' ) ) ) );
		$this->assertSame( 'ppcert_invalid_image_size', $code( PressPrimer_Certificate_PDF_Renderer::render_certificate_image( $this->certificate(), [ 'width' => 90000 ] ) ) );
	}

	/**
	 * Too little memory: a clear error before anything is made.
	 *
	 * @return void
	 */
	public function test_memory_check() {
		$id = $this->certificate();

		ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + ( 60 * 1048576 ) ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The condition under test.

		$result = PressPrimer_Certificate_PDF_Renderer::render_certificate_image( $id );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ppcert_image_memory', $result->get_error_code() );
		$this->assertGreaterThan( $result->get_error_data()['limit'], $result->get_error_data()['needed'] );
		$this->assertContains( 'image', $GLOBALS['ppcert_test_memory_raises'] );

		// The same server can still make a smaller one.
		$this->render( $id, [ 'dpi' => 150 ] );
	}

	/**
	 * Strict: a missing picture stops a print, and only then.
	 *
	 * @return void
	 */
	public function test_strict() {
		$id = $this->certificate(
			[
				$this->element(
					'image',
					[
						'attachment_id' => 404,
						'fit'           => 'contain',
						'opacity'       => 1,
					]
				),
			]
		);

		$this->render( $id, [ 'dpi' => 72 ] );

		$result = PressPrimer_Certificate_PDF_Renderer::render_certificate_image(
			$id,
			[
				'dpi'    => 72,
				'strict' => true,
			]
		);
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ppcert_image_incomplete', $result->get_error_code() );
		$this->assertSame( 'attachment_missing', $result->get_error_data()['warnings'][0]['warning'] );
	}

	/**
	 * A faded picture is faded, and its transparent part stays clear.
	 *
	 * @return void
	 */
	public function test_gd_opacity() {
		$file    = tempnam( sys_get_temp_dir(), 'ppcert' ) . '.png';
		$picture = imagecreatetruecolor( 100, 100 );
		imagealphablending( $picture, false );
		imagesavealpha( $picture, true );
		imagefilledrectangle( $picture, 0, 0, 99, 99, imagecolorallocate( $picture, 0, 0, 0 ) );
		imagefilledrectangle( $picture, 0, 0, 49, 99, imagecolorallocatealpha( $picture, 0, 0, 0, 127 ) );
		imagepng( $picture, $file );

		$this->files[]                              = $file;
		$GLOBALS['ppcert_test_attachment_files'][9] = $file;

		$path = $this->render(
			$this->certificate(
				[
					$this->element(
						'image',
						[
							'attachment_id' => 9,
							'fit'           => 'contain',
							'opacity'       => 0.2,
						]
					),
				]
			),
			[
				'dpi'    => 72,
				'strict' => true,
			]
		);

		$this->assertSame( [ 255, 255, 255 ], $this->pixel( $path, 150, 200 ) );
		$this->assertEqualsWithDelta( 204, $this->pixel( $path, 250, 200 )[0], 3 );
	}

	/**
	 * Ellipse outlines have their thickness, and rounded corners are
	 * round, centered on the edge as in the PDF.
	 *
	 * @return void
	 */
	public function test_gd_shapes() {
		$shape = [
			'shape'        => 'ellipse',
			'stroke_width' => 20,
			'stroke_color' => '#ff0000',
			'fill_color'   => '',
			'radius'       => 0,
		];
		$red   = [ 255, 0, 0 ];
		$white = [ 255, 255, 255 ];
		$args  = [ 'dpi' => 72 ];

		// Edge at x = 100; the 20 pt line covers 90 to 110.
		$path = $this->render( $this->certificate( [ $this->element( 'shape', $shape ) ] ), $args );
		$this->assertSame( [ $white, $red, $red, $white, $white ], [ $this->pixel( $path, 88, 200 ), $this->pixel( $path, 93, 200 ), $this->pixel( $path, 107, 200 ), $this->pixel( $path, 112, 200 ), $this->pixel( $path, 200, 200 ) ] );

		// The same thickness top and bottom.
		$this->assertSame( [ $white, $red, $red, $white ], [ $this->pixel( $path, 200, 88 ), $this->pixel( $path, 200, 92 ), $this->pixel( $path, 200, 107 ), $this->pixel( $path, 200, 112 ) ] );

		$shape = array_merge(
			$shape,
			[
				'shape'      => 'rect',
				'radius'     => 60,
				'fill_color' => '#0000ff',
			]
		);
		$path  = $this->render( $this->certificate( [ $this->element( 'shape', $shape ) ] ), $args );
		$this->assertSame( [ $white, $red, $red, [ 0, 0, 255 ] ], [ $this->pixel( $path, 102, 102 ), $this->pixel( $path, 118, 118 ), $this->pixel( $path, 100, 200 ), $this->pixel( $path, 200, 200 ) ] );
		$this->assertSame( [ $white, $red, [ 0, 0, 255 ] ], [ $this->pixel( $path, 200, 88 ), $this->pixel( $path, 200, 107 ), $this->pixel( $path, 200, 112 ) ] );
	}

	/**
	 * A corner radius larger than the shape is held to half its shorter
	 * side, so the PDF draws the same as the designer.
	 *
	 * @return void
	 */
	public function test_pdf_radius_is_held_to_the_shape() {
		$radius = null;
		$pdf    = $this->getMockBuilder( 'TCPDF' )->onlyMethods( [ 'RoundedRect' ] )->getMock();
		$pdf->method( 'RoundedRect' )->willReturnCallback(
			static function ( $x, $y, $w, $h, $r ) use ( &$radius ) {
				$radius = $r;
			}
		);

		$method = new ReflectionMethod( PressPrimer_Certificate_PDF_Renderer::class, 'render_shape' );
		$method->setAccessible( true );

		$shape      = $this->element(
			'shape',
			[
				'shape'        => 'rect',
				'stroke_width' => 1,
				'stroke_color' => '#000000',
				'fill_color'   => '',
				'radius'       => 100,
			]
		);
		$shape['h'] = 60;
		$method->invoke( new PressPrimer_Certificate_PDF_Renderer(), $pdf, $shape );

		$this->assertEqualsWithDelta( 30, $radius, 0.001 );
	}
}
