<?php
/**
 * PDF renderer
 *
 * The server-side render path: layout JSON in, print-quality PDF out.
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
 * PDF renderer class
 *
 * The ONLY class that instantiates TCPDF (Feature 007 TR-001 /
 * CODE-STRUCTURE rule 4). Walks a validator-clean layout document
 * coordinate by coordinate in z order - no HTML-to-PDF path exists and
 * writeHTML is prohibited in this codebase (text mode only, Security
 * Requirements).
 *
 * The renderer trusts the validator: documents are assumed
 * validator-clean and structural violations hard-fail rather than guess
 * (FR-001). Per-element failures that are content problems - a missing
 * attachment, an unbundled font variant - degrade gracefully with a
 * render warning instead (Edge Cases).
 *
 * QR elements render as vector module rectangles from the QR service's
 * matrix (ADR 004 - one encoder for canvas and PDF). render_png()
 * rasterizes page 1: Imagick preferred where a PDF delegate exists, with
 * a geometry-identical GD direct rasterizer as the everywhere fallback.
 *
 * @since 1.0.0
 */
class PressPrimer_Certificate_PDF_Renderer {

	/**
	 * Longest side of a print image, in pixels (A3 at 900 DPI)
	 *
	 * @since 2.2.0
	 * @var int
	 */
	const MAX_IMAGE_SIDE = 15000;

	/**
	 * Render warnings collected during the last render
	 *
	 * Callers note these in issuance/preview event meta.
	 *
	 * @since 1.0.0
	 * @var array
	 */
	private $warnings = [];

	/**
	 * Temporary files created during the current PDF render (transcoded
	 * WebP/AVIF images, Feature 2.0-010), deleted when the render ends -
	 * on success or failure.
	 *
	 * @since 2.0.0
	 * @var string[]
	 */
	private $temp_files = [];

	/**
	 * The variant the last render applied ('' for the certificate itself)
	 *
	 * @since 2.1.0
	 * @var string
	 */
	private $variant = '';

	/**
	 * Cached font manifest
	 *
	 * @since 1.0.0
	 * @var array|null
	 */
	private static $manifest = null;

	/**
	 * Render a layout document to a PDF temp file
	 *
	 * @since 1.0.0
	 *
	 * @param array $layout     Validator-clean layout document.
	 * @param array $merge_data Resolved merge data (token => value).
	 * @param array $args {
	 *     Render arguments.
	 *
	 *     @type string $context        'download' | 'email' | 'preview' | 'parity'.
	 *     @type string $credential_id  Credential ID (QR content, Prompt 2.4).
	 *     @type int    $certificate_id Certificate row id when rendering an
	 *                                  issued certificate; 0 otherwise.
	 *     @type string $title          Document title (template title).
	 *     @type string $recipient_name Recipient display name for metadata.
	 *     @type string $variant        Since 2.1: an addon render variant
	 *                                  ('card'); '' for the document itself.
	 * }
	 * @return string|WP_Error Absolute path to the PDF temp file. The caller
	 *                         owns the file (stream/attach, then delete).
	 */
	public function render_pdf( array $layout, array $merge_data, array $args = [] ) {
		return $this->render_document( $this->render_layout( $layout, $merge_data, $args ), $merge_data, $args );
	}

	/**
	 * The variant the last render applied
	 *
	 * '' when none was requested, or when no addon supplied a layout for
	 * the requested one (the certificate itself rendered; Feature 2.1-004
	 * FR-005 edge case). Callers append it to file names.
	 *
	 * @since 2.1.0
	 *
	 * @return string
	 */
	public function get_last_variant() {
		return $this->variant;
	}

	/**
	 * The layout to render, after `ppcert_render_layout`
	 *
	 * @since 2.1.0
	 *
	 * @param array $layout     Layout document.
	 * @param array $merge_data Merge data.
	 * @param array $args       Render arguments.
	 * @return array
	 */
	private function render_layout( array $layout, array $merge_data, array $args ) {
		$this->variant   = '';
		$args['variant'] = isset( $args['variant'] ) ? sanitize_key( (string) $args['variant'] ) : '';

		/**
		 * Filters the layout document just before rendering.
		 *
		 * Runs before structural verification, so an addon can supply a
		 * variant's layout (Educator's wallet card, built from the
		 * snapshot's `ext` data). The result must be a validator-clean
		 * document; anything else hard-fails like any malformed layout.
		 *
		 * @since 2.1.0
		 *
		 * @param array $layout     Layout document (the snapshot for issued certificates).
		 * @param array $merge_data Resolved merge data.
		 * @param array $args       Render arguments: context, certificate_id,
		 *                          credential_id, variant ('' for none), ...
		 */
		$filtered = apply_filters( 'ppcert_render_layout', $layout, $merge_data, $args );

		if ( ! is_array( $filtered ) ) {
			return $layout;
		}

		// A requested variant counts only when an addon supplied it.
		if ( '' !== $args['variant'] && $filtered !== $layout ) {
			$this->variant = $args['variant'];
		}

		return $filtered;
	}

	/**
	 * Render a (filtered) layout document to a PDF temp file
	 *
	 * @since 2.1.0 Split from render_pdf().
	 *
	 * @param array $layout     Layout document.
	 * @param array $merge_data Merge data.
	 * @param array $args       Render arguments.
	 * @return string|WP_Error
	 */
	private function render_document( array $layout, array $merge_data, array $args ) {
		$this->warnings = [];

		$structure = $this->verify_structure( $layout );

		if ( is_wp_error( $structure ) ) {
			return $structure;
		}

		// Embedded fonts are decompressed whole for glyph subsetting, so
		// a large custom font (Chinese, Japanese, and Korean faces run
		// 15-60 MB) needs several times its size in memory. Learner
		// downloads and issuance run outside wp-admin, where WordPress
		// does not raise the limit itself; lift it to the admin ceiling
		// (WP_MAX_MEMORY_LIMIT) the way Bulk Award does (2.0.2).
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'ppcert_pdf' );
		}

		$context = isset( $args['context'] ) ? (string) $args['context'] : 'download';

		self::load_file_api();

		$temp_path = wp_tempnam( 'ppcert-render' );

		if ( ! $temp_path ) {
			return new WP_Error(
				'ppcert_render_tempfile',
				__( 'Could not create a temporary file for rendering.', 'pressprimer-certificate' )
			);
		}

		try {
			$pdf = $this->create_document( $layout, $args );

			// One PDF page per pages[] entry (v3, uniform dimensions);
			// v1/v2 documents normalize to a single page. Element
			// rendering, QR content, and link annotations are identical
			// on any page - TCPDF targets the current page throughout.
			$pages       = PressPrimer_Certificate_Layout_Validator::layout_pages( $layout );
			$orientation = (float) $layout['page']['width'] >= (float) $layout['page']['height'] ? 'L' : 'P';

			foreach ( array_values( $pages ) as $page_index => $elements ) {
				if ( $page_index > 0 ) {
					$pdf->AddPage( $orientation, [ (float) $layout['page']['width'], (float) $layout['page']['height'] ] );
				}

				if ( self::is_parity_debug( $args ) ) {
					// Parity-only mode: white page, one solid rect per
					// element in its index color (per page - the harness
					// captures pages individually) - the harness extracts
					// bounding boxes from these (FR-005 drift assertions).
					$pdf->SetFillColorArray( [ 255, 255, 255 ] );
					$pdf->Rect( 0, 0, (float) $layout['page']['width'], (float) $layout['page']['height'], 'F' );

					foreach ( array_values( $elements ) as $index => $element ) {
						$pdf->SetFillColorArray( self::parity_color( $index ) );
						$pdf->Rect( (float) $element['x'], (float) $element['y'], (float) $element['w'], (float) $element['h'], 'F' );
					}
				} else {
					$this->render_background( $pdf, $layout );

					foreach ( $elements as $element ) {
						$this->render_element( $pdf, $element, $merge_data, $layout, $args );
					}
				}
			}

			$pdf->Output( $temp_path, 'F' );
			$this->cleanup_temp_files();
		} catch ( \Throwable $e ) {
			$this->cleanup_temp_files();

			if ( file_exists( $temp_path ) ) {
				wp_delete_file( $temp_path );
			}

			return new WP_Error(
				'ppcert_render_failed',
				__( 'PDF rendering failed.', 'pressprimer-certificate' )
			);
		}

		$certificate_id = isset( $args['certificate_id'] ) ? absint( $args['certificate_id'] ) : 0;

		/** This action is documented in docs/architecture/HOOKS.md */
		do_action( 'ppcert_pdf_generated', $temp_path, $certificate_id, $context );

		return $temp_path;
	}

	/**
	 * Render warnings from the most recent render
	 *
	 * @since 1.0.0
	 *
	 * @return array Entries of [ 'element' => id, 'warning' => slug ].
	 */
	public function get_last_render_warnings() {
		return $this->warnings;
	}

	/**
	 * Render an ISSUED certificate to a PDF temp file (2.0, Feature
	 * 2.0-007 FR-001)
	 *
	 * The load-row-render-snapshot step integrations need to attach the
	 * PDF to their own emails: loads the certificate, renders its
	 * immutable snapshot with its merge data, and returns a temp file
	 * with a recipient-friendly name (certificate-xxxx-xxxx-xxxx.pdf, the
	 * one file-name form since 2.1; a rendered variant appends
	 * -{variant}). The email service's attachment path delegates here.
	 * The caller owns the file: attach or stream it, then
	 * wp_delete_file().
	 *
	 * @since 2.0.0
	 * @since 2.1.0 The $args argument (`variant`).
	 *
	 * @param int    $certificate_id Certificate row id.
	 * @param string $context        'download' | 'email' | 'preview'.
	 * @param array  $args           Optional: `variant` (an addon render
	 *                               variant such as 'card'; unknown
	 *                               variants render the certificate).
	 * @return string|WP_Error Absolute temp path, or WP_Error.
	 */
	public static function render_certificate( $certificate_id, $context = 'download', array $args = [] ) {
		$certificate = PressPrimer_Certificate_Certificate::get( absint( $certificate_id ) );

		if ( ! $certificate || ! is_array( $certificate->layout_snapshot ) ) {
			return new WP_Error(
				'ppcert_invalid_certificate',
				__( 'Certificate not found.', 'pressprimer-certificate' )
			);
		}

		$renderer = new self();

		$path = $renderer->render_pdf(
			$certificate->layout_snapshot,
			is_array( $certificate->merge_data ) ? $certificate->merge_data : [],
			self::certificate_args(
				$certificate,
				in_array( $context, [ 'download', 'email', 'preview' ], true ) ? $context : 'download',
				isset( $args['variant'] ) ? sanitize_key( (string) $args['variant'] ) : ''
			)
		);

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		// A recipient-friendly filename: mail clients and download
		// managers type the file by extension (wp_tempnam yields .tmp).
		// Each render gets its own folder (2.1, Feature 2.1-007 FR-003):
		// two renders of one certificate used to rename to the same
		// certificate-{ID}.pdf and could delete each other's output.
		$folder = trailingslashit( dirname( $path ) ) . 'ppcert-' . strtolower( wp_generate_password( 12, false ) );

		if ( ! wp_mkdir_p( $folder ) ) {
			return $path;
		}

		$friendly = $folder . '/' . PressPrimer_Certificate_Certificate::pdf_filename( $certificate, $renderer->get_last_variant() );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Temp-to-temp rename; WP_Filesystem is for user-visible storage.
		if ( ! rename( $path, $friendly ) ) {
			self::remove_empty_temp_folder( $folder );

			return $path;
		}

		// Callers delete the file when done (the email send, the
		// stream); the folder goes at the end of the request once empty.
		add_action(
			'shutdown',
			static function () use ( $folder ) {
				self::remove_empty_temp_folder( $folder );
			}
		);

		return $friendly;
	}

	/**
	 * Render arguments for an issued certificate
	 *
	 * @since 2.2.0 Split from render_certificate().
	 *
	 * @param object $certificate Hydrated certificate row.
	 * @param string $context     Render context.
	 * @param string $variant     Addon render variant, or ''.
	 * @return array
	 */
	private static function certificate_args( $certificate, $context, $variant = '' ) {
		$template = PressPrimer_Certificate_Template::get( (int) $certificate->template_id );

		return [
			'context'        => $context,
			'certificate_id' => (int) $certificate->id,
			'credential_id'  => (string) $certificate->credential_id,
			'title'          => PressPrimer_Certificate_Certificate::display_title(
				$certificate,
				$template ? (string) $template->title : ''
			),
			'recipient_name' => PressPrimer_Certificate_Certificate::recipient_name( $certificate ),
			'variant'        => $variant,
		];
	}

	/**
	 * Render an issued certificate as an image for printing (Feature
	 * 2.2-004 FR-010)
	 *
	 * Page 1, front side, from the certificate's own snapshot. The image
	 * is the largest that fits the given size without changing the
	 * certificate's shape; a size given the other way around (portrait
	 * for a landscape certificate) is turned to match. Memory is checked
	 * before anything large is made, so a server that is too small gets
	 * an error it can report instead of a dead page.
	 *
	 * @since 2.2.0
	 *
	 * @param int   $certificate_id Certificate row id.
	 * @param array $args {
	 *     @type int    $width   Most pixels across. With no width or height,
	 *     @type int    $height  or down, the size comes from `dpi`.
	 *     @type int    $dpi     Pixels per inch at the page's real size
	 *                           (36 to 1200). Default 300.
	 *     @type string $format  'png' (default) or 'jpg'.
	 *     @type int    $quality JPG quality, 60 to 100. Default 95.
	 *     @type bool   $strict  Fail when anything is missing or cut off (an
	 *                           image, a font, the QR code, long text)
	 *                           instead of leaving it out. For orders that
	 *                           cost money.
	 * }
	 * @return string|WP_Error Absolute path to a temp file the caller owns.
	 */
	public static function render_certificate_image( $certificate_id, array $args = [] ) {
		$certificate = PressPrimer_Certificate_Certificate::get( absint( $certificate_id ) );

		if ( ! $certificate || ! is_array( $certificate->layout_snapshot ) ) {
			return new WP_Error(
				'ppcert_invalid_certificate',
				__( 'Certificate not found.', 'pressprimer-certificate' )
			);
		}

		if ( 'revoked' === PressPrimer_Certificate_Certificate::effective_status( $certificate ) ) {
			return new WP_Error(
				'ppcert_certificate_revoked',
				__( 'This certificate has been revoked, so it can\'t be printed.', 'pressprimer-certificate' )
			);
		}

		$renderer = new self();

		return $renderer->render_image(
			$certificate->layout_snapshot,
			is_array( $certificate->merge_data ) ? $certificate->merge_data : [],
			self::certificate_args( $certificate, 'print' ),
			$args
		);
	}

	/**
	 * Render page 1 of a layout at an exact pixel size
	 *
	 * @since 2.2.0
	 *
	 * @param array $layout     Layout document.
	 * @param array $merge_data Resolved merge data.
	 * @param array $args       Render arguments.
	 * @param array $image      Size, format, quality, and strict (see
	 *                          render_certificate_image()).
	 * @return string|WP_Error Temp file path.
	 */
	private function render_image( array $layout, array $merge_data, array $args, array $image ) {
		$layout    = $this->render_layout( $layout, $merge_data, $args );
		$structure = $this->verify_structure( $layout );

		if ( is_wp_error( $structure ) ) {
			return $structure;
		}

		$target = self::image_target( $layout['page'], $image );

		if ( is_wp_error( $target ) ) {
			return $target;
		}

		$pages    = PressPrimer_Certificate_Layout_Validator::layout_pages( $layout );
		$elements = $pages[0];
		$path     = null;

		if ( extension_loaded( 'imagick' ) ) {
			// Imagick keeps the finished image outside PHP's memory; only
			// the PDF's own pictures count here.
			$memory = self::check_image_memory( $layout, $elements, null );

			if ( is_wp_error( $memory ) ) {
				return $memory;
			}

			$pdf_path = $this->render_document( $layout, $merge_data, $args );

			if ( is_wp_error( $pdf_path ) ) {
				return $pdf_path;
			}

			$path = $this->imagick_raster( $pdf_path, $target['dpi'], 1, $target );
			wp_delete_file( $pdf_path );
		}

		if ( null === $path ) {
			$memory = self::check_image_memory( $layout, $elements, $target );

			if ( is_wp_error( $memory ) ) {
				return $memory;
			}

			$this->warnings = [];

			$path = $this->gd_rasterize( $layout, $merge_data, $args, $target['dpi'], $elements, $target );
			$this->cleanup_temp_files();
		}

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		// A style the family never had is drawn the same way everywhere,
		// so it is the one warning that isn't a fault in the print.
		$faults = array_filter(
			$this->warnings,
			static function ( $warning ) {
				return ! isset( $warning['warning'] ) || 'font_variant_fallback' !== $warning['warning'];
			}
		);

		if ( ! empty( $image['strict'] ) && ! empty( $faults ) ) {
			wp_delete_file( $path );

			return new WP_Error(
				'ppcert_image_incomplete',
				__( 'Part of the certificate could not be drawn: an image or font is missing, or text does not fit. Open its PDF to see what is affected.', 'pressprimer-certificate' ),
				[ 'warnings' => array_values( $faults ) ]
			);
		}

		return $path;
	}

	/**
	 * Work out an image's exact size and format
	 *
	 * @since 2.2.0
	 *
	 * @param array $page  Layout page (width and height in points).
	 * @param array $image Requested size, format, and quality.
	 * @return array|WP_Error { width, height, dpi, format, quality }
	 */
	private static function image_target( array $page, array $image ) {
		$page_w = (float) $page['width'];
		$page_h = (float) $page['height'];
		$width  = isset( $image['width'] ) ? absint( $image['width'] ) : 0;
		$height = isset( $image['height'] ) ? absint( $image['height'] ) : 0;

		if ( $width > 0 && $height > 0 && ( $width - $height ) * ( $page_w - $page_h ) < 0 ) {
			list( $width, $height ) = [ $height, $width ];
		}

		if ( $width > 0 || $height > 0 ) {
			$scale = min(
				$width > 0 ? $width / $page_w : INF,
				$height > 0 ? $height / $page_h : INF
			);
		} else {
			$dpi   = isset( $image['dpi'] ) ? absint( $image['dpi'] ) : 300;
			$scale = min( 1200, max( 36, $dpi ) ) / 72;
		}

		$target = [
			'width'   => (int) round( $page_w * $scale ),
			'height'  => (int) round( $page_h * $scale ),
			'dpi'     => $scale * 72,
			'format'  => isset( $image['format'] ) && in_array( $image['format'], [ 'jpg', 'jpeg' ], true ) ? 'jpg' : 'png',
			'quality' => isset( $image['quality'] ) ? min( 100, max( 60, absint( $image['quality'] ) ) ) : 95,
		];

		if ( min( $target['width'], $target['height'] ) < 1 || max( $target['width'], $target['height'] ) > self::MAX_IMAGE_SIDE ) {
			return new WP_Error(
				'ppcert_invalid_image_size',
				__( 'That image size is not supported.', 'pressprimer-certificate' )
			);
		}

		return $target;
	}

	/**
	 * Check that an image fits in PHP's memory before making it
	 *
	 * GD holds 4 bytes a pixel, plus the largest picture on the page
	 * while it is drawn, or a second copy of the page while a PNG is
	 * written, whichever is bigger.
	 *
	 * @since 2.2.0
	 *
	 * @param array      $layout   Layout document.
	 * @param array      $elements Page 1's elements.
	 * @param array|null $target   Image target; null when PHP doesn't hold
	 *                             the finished image.
	 * @return true|WP_Error
	 */
	private static function check_image_memory( array $layout, array $elements, $target ) {
		$ids     = [ isset( $layout['background']['attachment_id'] ) ? absint( $layout['background']['attachment_id'] ) : 0 ];
		$picture = 0;

		foreach ( $elements as $element ) {
			if ( isset( $element['props']['attachment_id'] ) ) {
				$ids[] = absint( $element['props']['attachment_id'] );
			}
		}

		foreach ( array_filter( array_unique( $ids ) ) as $id ) {
			$file = get_attached_file( $id );
			$info = $file && PressPrimer_Certificate_PDF_Document::is_allowed_file( $file ) ? @getimagesize( $file ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Non-image files return false and are skipped, as when drawing.

			if ( $info ) {
				// Every decoder but JPEG's holds the picture twice.
				$picture = max( $picture, $info[0] * $info[1] * ( 'image/jpeg' === $info['mime'] ? 4 : 8 ) );
			}
		}

		$needed = $picture;

		if ( null !== $target ) {
			$pixels = $target['width'] * $target['height'];
			$needed = ( $pixels * 4 ) + max( $picture, 'png' === $target['format'] ? $pixels * 4 : 0 );
		}

		// Room for row tables, fonts, and everything else a page needs.
		$needed = (int) ( $needed * 1.05 ) + ( 12 * MB_IN_BYTES );

		wp_raise_memory_limit( 'image' );

		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		if ( $limit <= 0 || $needed <= $limit - memory_get_usage() ) {
			return true;
		}

		return new WP_Error(
			'ppcert_image_memory',
			sprintf(
				/* translators: 1: memory needed, e.g. "160 MB", 2: the server's limit, e.g. "128 MB" */
				__( 'This server doesn\'t have enough memory to make this image. It needs about %1$s, and PHP\'s limit is %2$s.', 'pressprimer-certificate' ),
				size_format( $needed + memory_get_usage() ),
				size_format( $limit )
			),
			[
				'needed' => $needed + memory_get_usage(),
				'limit'  => $limit,
			]
		);
	}

	/**
	 * Remove a render's temp folder when it is empty
	 *
	 * @since 2.1.0
	 *
	 * @param string $folder Absolute folder path.
	 * @return void
	 */
	public static function remove_empty_temp_folder( $folder ) {
		if ( is_dir( $folder ) && array() === array_diff( (array) scandir( $folder ), [ '.', '..' ] ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removing this render's own emptied temp folder.
			rmdir( $folder );
		}
	}

	/*
	 * ------------------------------------------------------------------
	 * Document setup.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Hard structural verification (the renderer never guesses)
	 *
	 * @since 1.0.0
	 *
	 * @param array $layout Layout document.
	 * @return true|WP_Error
	 */
	private function verify_structure( $layout ) {
		// Every supported historical version renders (migrate-on-read
		// contract): v1 snapshots render literally forever, the version
		// gate in text_content_for_render() reads the stored value. v3
		// documents (2.0) carry pages[] instead of a root elements array.
		$version = isset( $layout['layout_schema_version'] ) ? (int) $layout['layout_schema_version'] : 0;

		$valid = PressPrimer_Certificate_Layout_Validator::MIN_SUPPORTED_SCHEMA_VERSION <= $version
			&& $version <= PressPrimer_Certificate_Layout_Validator::MAX_SCHEMA_VERSION
			&& isset( $layout['page']['width'], $layout['page']['height'] )
			&& is_numeric( $layout['page']['width'] )
			&& is_numeric( $layout['page']['height'] );

		if ( $valid && $version >= 3 ) {
			$valid = isset( $layout['pages'] ) && is_array( $layout['pages'] ) && ! empty( $layout['pages'] );

			if ( $valid ) {
				foreach ( $layout['pages'] as $page ) {
					if ( ! is_array( $page ) || ! isset( $page['elements'] ) || ! is_array( $page['elements'] ) ) {
						$valid = false;
						break;
					}
				}
			}
		} elseif ( $valid ) {
			$valid = isset( $layout['elements'] ) && is_array( $layout['elements'] );
		}

		if ( ! $valid ) {
			return new WP_Error(
				'ppcert_render_invalid_layout',
				__( 'The layout document is not validator-clean; refusing to render.', 'pressprimer-certificate' )
			);
		}

		return true;
	}

	/**
	 * Create the TCPDF document for a layout page
	 *
	 * @since 1.0.0
	 *
	 * @param array $layout Layout document.
	 * @param array $args   Render arguments.
	 * @return TCPDF
	 */
	private function create_document( $layout, $args ) {
		$width       = (float) $layout['page']['width'];
		$height      = (float) $layout['page']['height'];
		$orientation = $width >= $height ? 'L' : 'P';

		$pdf = new PressPrimer_Certificate_PDF_Document( $orientation, 'pt', [ $width, $height ], true, 'UTF-8', false );

		// Document metadata (FR-006), filterable (2.0, Enterprise contract
		// item 10 - white-label PDF metadata). Producer is TCPDF's own
		// and has no setter in 6.11; the four keys below are the whole
		// filterable surface. Metadata never touches the raster, so
		// parity is unaffected.
		$title     = isset( $args['title'] ) ? (string) $args['title'] : __( 'Certificate', 'pressprimer-certificate' );
		$recipient = isset( $args['recipient_name'] ) ? (string) $args['recipient_name'] : '';

		$metadata = [
			'title'    => '' !== $recipient ? $title . ' - ' . $recipient : $title,
			'author'   => '',
			'subject'  => '',
			'keywords' => '',
			'creator'  => 'PressPrimer Certificate',
		];

		/**
		 * Filters the PDF document metadata (2.0, Enterprise contract
		 * item 10). Keys: title, author, subject, keywords, creator -
		 * plain strings, sanitized after the filter. The document's
		 * Producer is TCPDF's and is not filterable.
		 *
		 * @since 2.0.0
		 *
		 * @param array $metadata Metadata map.
		 * @param array $args     Render arguments (title, recipient_name, context, ...).
		 * @param array $layout   Layout document.
		 */
		$filtered = apply_filters( 'ppcert_pdf_metadata', $metadata, $args, $layout );

		foreach ( $metadata as $key => $default_value ) {
			$metadata[ $key ] = is_array( $filtered ) && isset( $filtered[ $key ] ) && is_scalar( $filtered[ $key ] )
				? sanitize_text_field( (string) $filtered[ $key ] )
				: $default_value;
		}

		$pdf->SetCreator( '' !== $metadata['creator'] ? $metadata['creator'] : 'PressPrimer Certificate' );
		$pdf->SetTitle( $metadata['title'] );

		if ( '' !== $metadata['author'] ) {
			$pdf->SetAuthor( $metadata['author'] );
		}

		if ( '' !== $metadata['subject'] ) {
			$pdf->SetSubject( $metadata['subject'] );
		}

		if ( '' !== $metadata['keywords'] ) {
			$pdf->SetKeywords( $metadata['keywords'] );
		}

		// Editing is denied in PDF viewers (2026-07-24): the empty user
		// password keeps the file readable everywhere, while a discarded
		// random owner password locks Acrobat's edit tools so a
		// recipient can't casually retype the name or date. Printing
		// and text copying stay allowed (accessibility, and pasting the
		// credential ID). This is deterrence, not proof - the
		// authoritative record is always the verification page. AES-256
		// where openssl exists; TCPDF's pure-PHP RC4 otherwise.
		$pdf->setProtection(
			[ 'modify', 'annot-forms', 'fill-forms', 'assemble' ],
			'',
			wp_generate_password( 32, false, false ),
			extension_loaded( 'openssl' ) ? 3 : 1
		);

		// Exact-size page: no margins, headers, footers, or auto page breaks.
		$pdf->setPrintHeader( false );
		$pdf->setPrintFooter( false );
		$pdf->SetMargins( 0, 0, 0 );
		$pdf->SetAutoPageBreak( false );
		$pdf->AddPage( $orientation, [ $width, $height ] );

		return $pdf;
	}

	/**
	 * Render the root background: fill color, then full-bleed cover image
	 *
	 * @since 1.0.0
	 *
	 * @param TCPDF $pdf    Document.
	 * @param array $layout Layout document.
	 */
	private function render_background( $pdf, $layout ) {
		$width  = (float) $layout['page']['width'];
		$height = (float) $layout['page']['height'];
		$color  = isset( $layout['background']['color'] ) ? (string) $layout['background']['color'] : '#ffffff';

		$pdf->SetFillColorArray( self::hex_to_rgb( $color, [ 255, 255, 255 ] ) );
		$pdf->Rect( 0, 0, $width, $height, 'F' );

		$attachment_id = isset( $layout['background']['attachment_id'] ) ? absint( $layout['background']['attachment_id'] ) : 0;

		if ( $attachment_id > 0 ) {
			$this->place_attachment_image(
				$pdf,
				$attachment_id,
				0,
				0,
				$width,
				$height,
				'cover',
				1.0,
				'background'
			);
		}
	}

	/*
	 * ------------------------------------------------------------------
	 * Element dispatch.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Render one element
	 *
	 * @since 1.0.0
	 *
	 * @param TCPDF $pdf        Document.
	 * @param array $element    Clean element.
	 * @param array $merge_data Resolved merge data.
	 * @param array $layout     Layout document (for page context).
	 * @param array $args       Render arguments.
	 */
	private function render_element( $pdf, $element, $merge_data, $layout, $args ) {
		switch ( $element['type'] ) {
			case 'text':
				$this->render_text( $pdf, $element, self::text_content_for_render( $layout, $element, $merge_data ) );
				break;

			case 'merge_field':
				$token = trim( str_replace( [ '{{', '}}' ], '', (string) $element['props']['token'] ) );
				$value = isset( $merge_data[ $token ] ) && is_scalar( $merge_data[ $token ] )
					? (string) $merge_data[ $token ]
					: '';
				$this->render_text( $pdf, $element, $value );

				// The credential ID is clickable evidence (Feature
				// 1.1-003): issued renders link it to the same
				// verification URL the QR encodes.
				if ( 'certificate.credential_id' === $token ) {
					$this->link_to_verification( $pdf, $element, $args );
				}
				break;

			case 'image':
			case 'signature':
				$this->place_attachment_image(
					$pdf,
					absint( $element['props']['attachment_id'] ),
					(float) $element['x'],
					(float) $element['y'],
					(float) $element['w'],
					(float) $element['h'],
					(string) $element['props']['fit'],
					(float) $element['props']['opacity'],
					$element['id']
				);
				break;

			case 'shape':
				$this->render_shape( $pdf, $element );
				break;

			case 'qr':
				$this->render_qr( $pdf, $element, $args );
				$this->link_to_verification( $pdf, $element, $args );
				break;
		}
	}

	/*
	 * ------------------------------------------------------------------
	 * Text (shared by text and merge_field).
	 * ------------------------------------------------------------------
	 */

	/**
	 * Render a text box with the FR-004 fitting rule
	 *
	 * Text mode only - merge values are data, never markup.
	 *
	 * @since 1.0.0
	 *
	 * @param TCPDF  $pdf     Document.
	 * @param array  $element Clean text/merge_field element.
	 * @param string $text    The literal text to render.
	 */
	private function render_text( $pdf, $element, $text ) {
		if ( '' === $text ) {
			return;
		}

		$props       = $element['props'];
		$box_w       = (float) $element['w'];
		$box_h       = (float) $element['h'];
		$font_size   = (float) $props['font_size'];
		$line_height = (float) $props['line_height'];

		$font = $this->resolve_font(
			(string) $props['font_family'],
			! empty( $props['bold'] ),
			! empty( $props['italic'] ),
			$element['id']
		);

		$pdf->setCellHeightRatio( $line_height );
		$pdf->SetTextColorArray( self::hex_to_rgb( (string) $props['color'], [ 0, 0, 0 ] ) );

		// FR-004 fitting with real TCPDF line measurement.
		$measure = function ( $candidate_text, $candidate_size ) use ( $pdf, $font, $box_w ) {
			$pdf->SetFont( $font['key'], '', $candidate_size, $font['file'] );
			return (int) $pdf->getNumLines( $candidate_text, $box_w );
		};

		$thresholds = self::fitting_thresholds();
		$fitted     = self::fit_text( $text, $box_w, $box_h, $font_size, $line_height, $measure, $thresholds );

		if ( $fitted['truncated'] ) {
			$this->warn( $element['id'], 'text_truncated' );
		}

		$pdf->SetFont( $font['key'], '', $fitted['size'], $font['file'] );

		$align_map = [
			'left'   => 'L',
			'center' => 'C',
			'right'  => 'R',
		];
		$align     = isset( $align_map[ $props['align'] ] ) ? $align_map[ $props['align'] ] : 'L';

		$pdf->MultiCell(
			$box_w,
			$box_h,
			$fitted['text'],
			0,          // No border.
			$align,
			false,      // No fill.
			1,          // Move below.
			(float) $element['x'],
			(float) $element['y'],
			true,       // Reset height.
			0,          // No stretch.
			false,      // Not HTML - text mode only, always.
			false,      // No autopadding: exact box positioning.
			$box_h,     // Max height.
			'T',        // Top vertical alignment.
			false       // No fitcell (fitting is ours, FR-004).
		);
	}

	/**
	 * The FR-004 fitting rule (pure; unit-tested against shared fixtures)
	 *
	 * Shrink in shrink_step_pt steps down to min_scale of the specified
	 * size; if still overflowing, truncate with an ellipsis. The canvas
	 * implements this identical rule from the same manifest thresholds.
	 *
	 * @since 1.0.0
	 *
	 * @param string   $text        Text to fit.
	 * @param float    $box_w       Box width (pt).
	 * @param float    $box_h       Box height (pt).
	 * @param float    $font_size   Specified font size (pt).
	 * @param float    $line_height Line height multiplier.
	 * @param callable $measure     fn( string $text, float $size ): int line count.
	 * @param array    $thresholds  [ 'shrink_step_pt' => float, 'min_scale' => float ].
	 * @return array [ 'size' => float, 'text' => string, 'truncated' => bool ].
	 */
	public static function fit_text( $text, $box_w, $box_h, $font_size, $line_height, $measure, $thresholds ) {
		$step  = (float) $thresholds['shrink_step_pt'];
		$floor = $font_size * (float) $thresholds['min_scale'];
		$size  = $font_size;

		while ( true ) {
			$lines  = max( 1, (int) call_user_func( $measure, $text, $size ) );
			$height = $lines * $size * $line_height;

			if ( $height <= $box_h ) {
				return [
					'size'      => $size,
					'text'      => $text,
					'truncated' => false,
				];
			}

			if ( $size - $step < $floor ) {
				break;
			}

			$size -= $step;
		}

		// At the floor: truncate with ellipsis until it fits.
		$max_lines = max( 1, (int) floor( $box_h / ( $size * $line_height ) ) );
		$kept      = $text;

		while ( '' !== $kept ) {
			$lines = max( 1, (int) call_user_func( $measure, $kept . "\u{2026}", $size ) );

			if ( $lines <= $max_lines ) {
				break;
			}

			$kept = function_exists( 'mb_substr' )
				? mb_substr( $kept, 0, max( 0, mb_strlen( $kept ) - 1 ) )
				: substr( $kept, 0, max( 0, strlen( $kept ) - 1 ) );
		}

		return [
			'size'      => $size,
			'text'      => $kept . "\u{2026}",
			'truncated' => true,
		];
	}

	/**
	 * Resolve a font family + style to a bundled TCPDF font
	 *
	 * Real variants only (parity requirement - no synthetic styling). A
	 * requested variant missing from the family falls back to regular
	 * with a warning, matching validator behavior.
	 *
	 * @since 1.0.0
	 *
	 * @param string $family_slug Font family slug.
	 * @param bool   $bold        Bold requested.
	 * @param bool   $italic      Italic requested.
	 * @param string $element_id  Element id (for warnings).
	 * @return array {
	 *     @type string $key    TCPDF font key.
	 *     @type string $file   TCPDF definition path.
	 *     @type string $ttf    Source TTF path (GD raster path).
	 *     @type int    $ascent Ascent in per-1000-em units (manifest metrics).
	 * }
	 */
	private function resolve_font( $family_slug, $bold, $italic, $element_id ) {
		// The FILTERED font registry - the same ppcert_designer_fonts set
		// that drives the picker, validation, and canvas @font-face - so
		// filter-registered families (Educator custom fonts, Feature
		// 2.0-006 addon contract) resolve in the PDF identically and the
		// surfaces cannot drift. Addon variant entries carry absolute
		// paths ('tcpdf_file', 'ttf_file'); bundled entries keep their
		// manifest-relative resolution.
		$families = PressPrimer_Certificate_Layout_Validator::get_registered_fonts();

		// Unknown family: use the default family (validator already
		// prevents this for stored documents; a deleted addon font at
		// render time substitutes identically on canvas and PDF).
		if ( ! isset( $families[ $family_slug ] ) ) {
			$this->warn( $element_id, 'font_family_fallback' );
			$family_slug = PressPrimer_Certificate_Layout_Validator::DEFAULT_FONT;
		}

		$variant = 'regular';
		if ( $bold && $italic ) {
			$variant = 'bold_italic';
		} elseif ( $bold ) {
			$variant = 'bold';
		} elseif ( $italic ) {
			$variant = 'italic';
		}

		$variants = isset( $families[ $family_slug ]['variants'] ) ? $families[ $family_slug ]['variants'] : [];

		if ( ! isset( $variants[ $variant ] ) ) {
			if ( 'regular' !== $variant ) {
				$this->warn( $element_id, 'font_variant_fallback' );
			}
			$variant = 'regular';
		}

		$font_key = isset( $variants[ $variant ]['tcpdf_font'] ) ? (string) $variants[ $variant ]['tcpdf_font'] : '';
		$ascent   = isset( $variants[ $variant ]['metrics']['ascent'] ) ? (int) $variants[ $variant ]['metrics']['ascent'] : 1000;

		// Filter-registered variants name their TCPDF definition by
		// absolute path; bundled variants live in fonts/tcpdf/.
		$font_file = isset( $variants[ $variant ]['tcpdf_file'] ) && '' !== (string) $variants[ $variant ]['tcpdf_file']
			? (string) $variants[ $variant ]['tcpdf_file']
			: PPCERT_PLUGIN_DIR . 'fonts/tcpdf/' . $font_key . '.php';

		return [
			'key'    => $font_key,
			'file'   => $font_file,
			// Bundled TTF when present, else the inflate-on-demand
			// cache (the release ZIP ships fonts only in .z form);
			// addon variants may carry an absolute ttf_file instead.
			'ttf'    => PressPrimer_Certificate_Font_Cache_Service::ttf_path( $variants[ $variant ] ),
			'ascent' => $ascent,
		];
	}

	/*
	 * ------------------------------------------------------------------
	 * Images.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Place an attachment image into a box per fit mode
	 *
	 * Local files only: attachment IDs resolve via attachment_path()
	 * with the MIME re-checked (Security Requirements). A missing or
	 * non-image attachment skips the element with a warning - never a
	 * fatal (Edge Cases).
	 *
	 * @since 1.0.0
	 *
	 * @param TCPDF  $pdf           Document.
	 * @param int    $attachment_id Attachment id.
	 * @param float  $box_x         Box X (pt).
	 * @param float  $box_y         Box Y (pt).
	 * @param float  $box_w         Box width (pt).
	 * @param float  $box_h         Box height (pt).
	 * @param string $fit           'contain' | 'cover' | 'stretch'.
	 * @param float  $opacity       0-1.
	 * @param string $element_id    Element id (for warnings).
	 */
	private function place_attachment_image( $pdf, $attachment_id, $box_x, $box_y, $box_w, $box_h, $fit, $opacity, $element_id ) {
		$file = $this->attachment_path( $attachment_id, $element_id );

		if ( '' === $file ) {
			return;
		}

		$filetype = wp_check_filetype( $file );
		$size     = @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Non-image files return false; handled below.

		$allowed = self::renderable_image_mimes();
		$mime    = empty( $filetype['type'] ) ? '' : (string) $filetype['type'];

		// An image WordPress accepted whose format this server cannot
		// place (Feature 2.0-010 FR-004): its own slug, so the designer
		// can name the cause. GD may not even size such a file (HEIC),
		// so the type check comes first.
		if ( self::is_unsupported_image_mime( $mime, $allowed ) ) {
			$this->warn( $element_id, 'attachment_format_unsupported' );
			return;
		}

		if ( false === $size || '' === $mime || ! in_array( $mime, $allowed, true ) ) {
			$this->warn( $element_id, 'attachment_not_image' );
			return;
		}

		// WebP and AVIF (2.0, Feature 2.0-010): transcode to a temporary
		// PNG with alpha preserved and hand THAT to TCPDF. TCPDF's own
		// fallback for unknown types goes through JPEG and flattens
		// transparency - logos and signatures are exactly the files that
		// need it kept.
		if ( in_array( $filetype['type'], [ 'image/webp', 'image/avif' ], true ) ) {
			$file = $this->transcode_to_png( $file, $filetype['type'] );

			if ( ! $file ) {
				$this->warn( $element_id, 'attachment_unreadable' );
				return;
			}
		}

		$placement = self::fit_box( (float) $size[0], (float) $size[1], $box_w, $box_h, $fit );

		if ( $opacity < 1 ) {
			$pdf->SetAlpha( $opacity );
		}

		$crops = 'cover' === $fit && ( $placement['dx'] < 0 || $placement['dy'] < 0 );

		if ( $crops ) {
			$pdf->StartTransform();
			$pdf->Rect( $box_x, $box_y, $box_w, $box_h, 'CNZ' );
		}

		$pdf->Image(
			$file,
			$box_x + $placement['dx'],
			$box_y + $placement['dy'],
			$placement['dw'],
			$placement['dh'],
			'',
			'',
			'',
			false,
			300
		);

		if ( $crops ) {
			$pdf->StopTransform();
		}

		if ( $opacity < 1 ) {
			$pdf->SetAlpha( 1 );
		}
	}

	/**
	 * The file behind an attachment, when a render may open it
	 *
	 * Shared by the PDF and preview paths, so both skip the same images.
	 *
	 * @since 2.2.0
	 *
	 * @param int    $attachment_id Attachment id.
	 * @param string $element_id    Element id (for warnings).
	 * @return string '' when the image is skipped, with a warning noted.
	 */
	private function attachment_path( $attachment_id, $element_id ) {
		$file = $attachment_id > 0 ? (string) get_attached_file( $attachment_id ) : '';

		if ( PressPrimer_Certificate_PDF_Document::is_allowed_file( $file ) ) {
			return $file;
		}

		// An address is never looked up, not even to see if it exists.
		$refused = false !== strpos( $file, '://' ) || ( '' !== $file && file_exists( $file ) );

		$this->warn( $element_id, $refused ? 'attachment_not_allowed' : 'attachment_missing' );

		return '';
	}

	/**
	 * Whether a MIME type is an image this server cannot render
	 *
	 * True for any `image/*` type outside the renderable allowlist:
	 * WebP or AVIF without the GD decoder, HEIC, BMP, and so on. Empty
	 * and non-image types are not "unsupported images"; they fall to the
	 * generic not-an-image warning.
	 *
	 * @since 2.0.0
	 *
	 * @param string $mime    MIME type from wp_check_filetype().
	 * @param array  $allowed Renderable allowlist.
	 * @return bool
	 */
	public static function is_unsupported_image_mime( $mime, array $allowed ) {
		$mime = (string) $mime;

		return '' !== $mime && 0 === strpos( $mime, 'image/' ) && ! in_array( $mime, $allowed, true );
	}

	/**
	 * Image MIME types this server can place in a PDF and a preview
	 *
	 * JPEG, PNG, and GIF always; WebP and AVIF only when GD exposes the
	 * decoder (Feature 2.0-010). One list for the PDF path, the GD
	 * preview path, and the Status tab, so what the admin sees is what
	 * the renderer does.
	 *
	 * @since 2.0.0
	 *
	 * @return string[] MIME types.
	 */
	public static function renderable_image_mimes() {
		$mimes = [ 'image/jpeg', 'image/png', 'image/gif' ];

		if ( function_exists( 'imagecreatefromwebp' ) ) {
			$mimes[] = 'image/webp';
		}

		if ( function_exists( 'imagecreatefromavif' ) ) {
			$mimes[] = 'image/avif';
		}

		return $mimes;
	}

	/**
	 * Decode a WebP/AVIF file with GD and preserve its alpha channel
	 *
	 * Shared by the PDF transcode and the GD preview path.
	 *
	 * @since 2.0.0
	 *
	 * @param string $file Image path.
	 * @param string $mime image/webp or image/avif.
	 * @return resource|GdImage|false
	 */
	private static function decode_modern_image( $file, $mime ) {
		$image = false;

		if ( 'image/webp' === $mime && function_exists( 'imagecreatefromwebp' ) ) {
			$image = @imagecreatefromwebp( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Corrupt files return false; handled by the caller.
		} elseif ( 'image/avif' === $mime && function_exists( 'imagecreatefromavif' ) ) {
			$image = @imagecreatefromavif( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, PHPCompatibility.FunctionUse.NewFunctions.imagecreatefromavifFound -- Guarded by function_exists(); corrupt files return false; handled by the caller.
		}

		if ( false === $image ) {
			return false;
		}

		imagealphablending( $image, false );
		imagesavealpha( $image, true );

		return $image;
	}

	/**
	 * Transcode a WebP/AVIF attachment to a temporary PNG for TCPDF
	 *
	 * The temp file is tracked and removed when the render ends.
	 *
	 * @since 2.0.0
	 *
	 * @param string $file Attachment path.
	 * @param string $mime image/webp or image/avif.
	 * @return string|false Temp PNG path, or false when undecodable.
	 */
	private function transcode_to_png( $file, $mime ) {
		$image = self::decode_modern_image( $file, $mime );

		if ( false === $image ) {
			return false;
		}

		self::load_file_api();

		$png_path = wp_tempnam( 'ppcert-image' );

		if ( ! $png_path ) {
			return false;
		}

		$this->temp_files[] = $png_path;

		if ( ! imagepng( $image, $png_path ) ) {
			return false;
		}

		if ( PHP_VERSION_ID < 80000 ) {
			imagedestroy( $image ); // phpcs:ignore Generic.PHP.DeprecatedFunctions.Deprecated, PHPCompatibility.FunctionUse.RemovedFunctions.imagedestroyDeprecated -- Guarded: needed on PHP 7.x, no-op 8.0+, deprecated 8.5.
		}

		return $png_path;
	}

	/**
	 * Delete the temp files of the current render
	 *
	 * @since 2.0.0
	 */
	private function cleanup_temp_files() {
		foreach ( $this->temp_files as $path ) {
			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}

		$this->temp_files = [];
	}

	/**
	 * The fit-mode aspect math (pure; shared fixtures with the canvas)
	 *
	 * Returns the draw rectangle relative to the element box. The JS
	 * canvas implements identical math against the same fixture file
	 * (tests/fixtures/fit-modes.json).
	 *
	 * @since 1.0.0
	 *
	 * @param float  $image_w Image intrinsic width.
	 * @param float  $image_h Image intrinsic height.
	 * @param float  $box_w   Box width.
	 * @param float  $box_h   Box height.
	 * @param string $fit     'contain' | 'cover' | 'stretch'.
	 * @return array [ 'dx' => float, 'dy' => float, 'dw' => float, 'dh' => float ].
	 */
	public static function fit_box( $image_w, $image_h, $box_w, $box_h, $fit ) {
		if ( 'stretch' === $fit || $image_w <= 0 || $image_h <= 0 ) {
			return [
				'dx' => 0.0,
				'dy' => 0.0,
				'dw' => $box_w,
				'dh' => $box_h,
			];
		}

		$scale_contain = min( $box_w / $image_w, $box_h / $image_h );
		$scale_cover   = max( $box_w / $image_w, $box_h / $image_h );
		$scale         = 'cover' === $fit ? $scale_cover : $scale_contain;

		$dw = $image_w * $scale;
		$dh = $image_h * $scale;

		return [
			'dx' => ( $box_w - $dw ) / 2,
			'dy' => ( $box_h - $dh ) / 2,
			'dw' => $dw,
			'dh' => $dh,
		];
	}

	/*
	 * ------------------------------------------------------------------
	 * QR (Feature 006 FR-005 via the QR service - ADR 004).
	 * ------------------------------------------------------------------
	 */

	/**
	 * Render a QR element as vector module rectangles
	 *
	 * The module matrix comes from the QR service (one encoder for canvas
	 * and PDF - the parity guarantee); modules draw as vector rects, so
	 * output is crisp at any DPI. Content is always the verification URL
	 * for the credential; previews encode a sample URL (FR-005).
	 *
	 * @since 1.0.0
	 *
	 * @param TCPDF $pdf     Document.
	 * @param array $element Clean qr element.
	 * @param array $args    Render arguments.
	 */
	private function render_qr( $pdf, $element, $args ) {
		$qr = PressPrimer_Certificate_QR_Service::generate( self::qr_content( $args ) );

		if ( is_wp_error( $qr ) ) {
			$this->warn( $element['id'], 'qr_generation_failed' );
			return;
		}

		$box_x = (float) $element['x'];
		$box_y = (float) $element['y'];
		$box_w = (float) $element['w']; // Square: validator snaps w === h.

		$total       = (int) $qr['total_modules'];
		$module_size = $box_w / $total;
		$offset      = (int) $qr['quiet_zone'];
		$props       = $element['props'];

		// Light modules + quiet zone: filled only when a light color is
		// set; empty means transparent (the page shows through).
		if ( '' !== $props['light_color'] ) {
			$pdf->SetFillColorArray( self::hex_to_rgb( (string) $props['light_color'], [ 255, 255, 255 ] ) );
			$pdf->Rect( $box_x, $box_y, $box_w, $box_w, 'F' );
		}

		$pdf->SetFillColorArray( self::hex_to_rgb( (string) $props['dark_color'], [ 0, 0, 0 ] ) );

		foreach ( $qr['matrix'] as $row_index => $row ) {
			foreach ( $row as $col_index => $module ) {
				if ( 1 !== $module ) {
					continue;
				}

				$pdf->Rect(
					$box_x + ( ( $offset + $col_index ) * $module_size ),
					$box_y + ( ( $offset + $row_index ) * $module_size ),
					$module_size,
					$module_size,
					'F'
				);
			}
		}
	}

	/**
	 * Link an element's box to the credential's verification URL
	 *
	 * Clickable evidence (Feature 1.1-003): issued renders carry an
	 * invisible link annotation over the QR and any credential-ID
	 * field, targeting the exact URL the QR encodes (one builder, the
	 * two can never diverge). Previews and sample renders carry no
	 * credential and get no annotation - never a dead link. Annotations
	 * do not rasterize (parity untouched) and survive the AES-256
	 * protection settings (links are annotations, not content edits).
	 *
	 * @since 1.1.0
	 *
	 * @param TCPDF $pdf     Document.
	 * @param array $element Clean element (box in page points).
	 * @param array $args    Render arguments.
	 */
	private function link_to_verification( $pdf, $element, $args ) {
		if ( empty( $args['credential_id'] ) ) {
			return;
		}

		$pdf->Link(
			(float) $element['x'],
			(float) $element['y'],
			(float) $element['w'],
			(float) $element['h'],
			self::qr_content( $args )
		);
	}

	/**
	 * The QR content URL for a render
	 *
	 * Issued renders encode the credential's verification URL; previews
	 * without a credential encode a sample URL.
	 *
	 * @since 1.0.0
	 *
	 * @param array $args Render arguments.
	 * @return string
	 */
	private static function qr_content( $args ) {
		$credential = isset( $args['credential_id'] ) ? (string) $args['credential_id'] : '';

		if ( '' !== $credential && function_exists( 'ppcert_verification_url' ) ) {
			return ppcert_verification_url( $credential );
		}

		// Unit-test path only: the bootstrap stubs don't load the plugin
		// bootstrap file, so the canonical builder above may be absent.
		if ( '' !== $credential ) {
			return home_url( '/?ppcert_id=' . rawurlencode( $credential ) );
		}

		return home_url( '/?ppcert_id=SAMPLE' );
	}

	/*
	 * ------------------------------------------------------------------
	 * Inline merge tokens (schema v2, Feature 1.1-001).
	 * ------------------------------------------------------------------
	 */

	/**
	 * Substitute inline merge tokens in a text run
	 *
	 * Scans for the schema doc's token grammar ({{group.field}} and
	 * {{group.meta.key}}) embedded in text. A grammar-matching token
	 * resolves to its scalar merge-data value, or to empty string when
	 * unknown or non-scalar - rendered output never leaks template
	 * syntax. Brace runs that do not match the grammar are left as
	 * literal text. Tokens cannot span line breaks (the character class
	 * excludes them).
	 *
	 * @since 1.1.0
	 *
	 * @param string $content    Text content.
	 * @param array  $merge_data Resolved merge data (token => value).
	 * @return string
	 */
	public static function interpolate_tokens( $content, array $merge_data ) {
		return (string) preg_replace_callback(
			PressPrimer_Certificate_Merge_Field_Registry::INLINE_TOKEN_PATTERN,
			static function ( $matches ) use ( $merge_data ) {
				return isset( $merge_data[ $matches[1] ] ) && is_scalar( $merge_data[ $matches[1] ] )
					? (string) $merge_data[ $matches[1] ]
					: '';
			},
			(string) $content
		);
	}

	/**
	 * The content string a text element renders
	 *
	 * Applies the stored-version interpolation gate: only documents
	 * whose own layout_schema_version is 2+ interpolate inline tokens.
	 * Version-1 documents - every pre-1.1 template and issued snapshot -
	 * render their content literally forever, preserving the issued-
	 * certificate immutability promise (schema doc, Versioning).
	 *
	 * @since 1.1.0
	 *
	 * @param array $layout     Layout document (version source of truth).
	 * @param array $element    Clean text element.
	 * @param array $merge_data Resolved merge data.
	 * @return string
	 */
	public static function text_content_for_render( array $layout, array $element, array $merge_data ) {
		$content = isset( $element['props']['content'] ) ? (string) $element['props']['content'] : '';
		$version = isset( $layout['layout_schema_version'] ) ? (int) $layout['layout_schema_version'] : 0;

		if ( $version < 2 ) {
			return $content;
		}

		return self::interpolate_tokens( $content, $merge_data );
	}

	/*
	 * ------------------------------------------------------------------
	 * Shapes.
	 * ------------------------------------------------------------------
	 */

	/**
	 * A line shape's endpoints in points
	 *
	 * The bounding box defines the endpoints, top-left to bottom-right
	 * (layout-schema.md), except that a box 1 pt or less across is a
	 * straight rule through its center: horizontal when the box is no
	 * taller than it is wide, else vertical. Before 2.1 those boxes drew
	 * corner to corner too, so every starter rule (h 1) slanted by 1 pt.
	 * The designer canvas (ShapeElement) applies the same rule.
	 *
	 * @since 2.1.0
	 *
	 * @param float $x Box left.
	 * @param float $y Box top.
	 * @param float $w Box width.
	 * @param float $h Box height.
	 * @return float[] [ x1, y1, x2, y2 ].
	 */
	public static function line_endpoints( $x, $y, $w, $h ) {
		if ( min( $w, $h ) <= 1 ) {
			if ( $h <= $w ) {
				$middle = $y + ( $h / 2 );

				return [ $x, $middle, $x + $w, $middle ];
			}

			$middle = $x + ( $w / 2 );

			return [ $middle, $y, $middle, $y + $h ];
		}

		return [ $x, $y, $x + $w, $y + $h ];
	}

	/**
	 * Render a shape element (line / rect / ellipse)
	 *
	 * @since 1.0.0
	 *
	 * @param TCPDF $pdf     Document.
	 * @param array $element Clean shape element.
	 */
	private function render_shape( $pdf, $element ) {
		$props        = $element['props'];
		$x            = (float) $element['x'];
		$y            = (float) $element['y'];
		$w            = (float) $element['w'];
		$h            = (float) $element['h'];
		$stroke_width = (float) $props['stroke_width'];
		$has_stroke   = $stroke_width > 0;
		$has_fill     = '' !== $props['fill_color'];

		if ( $has_stroke ) {
			$pdf->SetLineWidth( $stroke_width );
			$pdf->SetDrawColorArray( self::hex_to_rgb( (string) $props['stroke_color'], [ 0, 0, 0 ] ) );
		}

		if ( $has_fill ) {
			$pdf->SetFillColorArray( self::hex_to_rgb( (string) $props['fill_color'], [ 255, 255, 255 ] ) );
		}

		$style = $has_stroke && $has_fill ? 'DF' : ( $has_fill ? 'F' : 'D' );

		switch ( $props['shape'] ) {
			case 'line':
				if ( $has_stroke ) {
					list( $x1, $y1, $x2, $y2 ) = self::line_endpoints( $x, $y, $w, $h );
					$pdf->Line( $x1, $y1, $x2, $y2 );
				}
				break;

			case 'ellipse':
				if ( $has_stroke || $has_fill ) {
					$pdf->Ellipse( $x + ( $w / 2 ), $y + ( $h / 2 ), $w / 2, $h / 2, 0, 0, 360, $style );
				}
				break;

			case 'rect':
			default:
				if ( ! $has_stroke && ! $has_fill ) {
					break;
				}

				// Half the shorter side at most, as on the canvas: TCPDF
				// draws a larger radius as a broken shape (2.2).
				$radius = min( (float) $props['radius'], $w / 2, $h / 2 );

				if ( $radius > 0 ) {
					$pdf->RoundedRect( $x, $y, $w, $h, $radius, '1111', $style );
				} else {
					$pdf->Rect( $x, $y, $w, $h, $style );
				}
				break;
		}
	}

	/*
	 * ------------------------------------------------------------------
	 * PNG rasterization (Feature 007 FR-001, TR-002).
	 * ------------------------------------------------------------------
	 */

	/**
	 * Rasterize page 1 of a layout to a PNG temp file
	 *
	 * Imagick (with a PDF delegate) is preferred: it rasterizes the real
	 * PDF, so the PNG is the ground truth. Where Imagick is unavailable -
	 * most shared hosting - the GD path draws the layout directly with
	 * identical geometry (same fit math, same fitting rule, same manifest
	 * metrics, same QR matrix). The GD-vs-Imagick equivalence is held to
	 * the parity threshold by the test suite wherever Imagick exists.
	 *
	 * @since 1.0.0
	 *
	 * @param array $layout     Validator-clean layout document.
	 * @param array $merge_data Resolved merge data.
	 * @param array $args       Render arguments plus 'dpi' (default 300).
	 * @return string|WP_Error Absolute path to the PNG temp file (caller owns).
	 */
	public function render_png( array $layout, array $merge_data, array $args = [] ) {
		$layout    = $this->render_layout( $layout, $merge_data, $args );
		$structure = $this->verify_structure( $layout );

		if ( is_wp_error( $structure ) ) {
			return $structure;
		}

		$dpi = isset( $args['dpi'] ) ? max( 36, absint( $args['dpi'] ) ) : 300;

		// Which page to rasterize (1-based; v3 documents have several -
		// the parity harness captures them one at a time). Out-of-range
		// requests clamp to the document.
		$pages = PressPrimer_Certificate_Layout_Validator::layout_pages( $layout );
		$page  = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
		$page  = min( $page, count( $pages ) );

		if ( extension_loaded( 'imagick' ) ) {
			$pdf_path = $this->render_document( $layout, $merge_data, $args );

			if ( is_wp_error( $pdf_path ) ) {
				return $pdf_path;
			}

			$png_path = $this->imagick_raster( $pdf_path, $dpi, $page );
			wp_delete_file( $pdf_path );

			if ( null !== $png_path ) {
				return $png_path;
			}
			// No PDF delegate (Ghostscript) behind Imagick: fall through to GD.
		}

		$this->warnings = [];

		return $this->gd_rasterize( $layout, $merge_data, $args, $dpi, $pages[ $page - 1 ] );
	}

	/**
	 * Load wp-admin/includes/file.php when wp_tempnam() is missing
	 *
	 * The temp-file function lives there, and REST and front-end requests
	 * (the preview route, the certificate page, email hooks) never load
	 * it. Every temp-file path of the renderer calls this first.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	private static function load_file_api() {
		if ( ! function_exists( 'wp_tempnam' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
	}

	/**
	 * Rasterize one PDF page with Imagick
	 *
	 * @since 1.0.0
	 * @since 2.0.0 Accepts the 1-based page number (v3 multi-page).
	 * @since 2.2.0 Accepts an image target.
	 *
	 * @param string     $pdf_path PDF file path.
	 * @param float      $dpi      Target resolution.
	 * @param int        $page     1-based page number. Default 1.
	 * @param array|null $target   Exact size and format (image_target());
	 *                             null writes a PNG at the resolution.
	 * @return string|null Temp path, or null when Imagick cannot read PDFs.
	 */
	private function imagick_raster( $pdf_path, $dpi, $page = 1, $target = null ) {
		try {
			$imagick = new \Imagick();
			$imagick->setResolution( $dpi, $dpi );
			$imagick->readImage( $pdf_path . '[' . ( max( 1, (int) $page ) - 1 ) . ']' );
			$imagick->setImageBackgroundColor( '#ffffff' );
			$imagick->setImageAlphaChannel( \Imagick::ALPHACHANNEL_REMOVE );

			if ( null !== $target && ( $imagick->getImageWidth() !== $target['width'] || $imagick->getImageHeight() !== $target['height'] ) ) {
				// Ghostscript rounds the page up or down by a pixel.
				$imagick->resizeImage( $target['width'], $target['height'], \Imagick::FILTER_LANCZOS, 1 );
			}

			if ( null !== $target && 'jpg' === $target['format'] ) {
				$imagick->setImageFormat( 'jpeg' );
				$imagick->setImageCompressionQuality( $target['quality'] );
			} else {
				$imagick->setImageFormat( 'png24' );
			}

			self::load_file_api();

			$png_path = wp_tempnam( 'ppcert-raster' );

			if ( ! $png_path ) {
				return null;
			}

			if ( null === $target ) {
				$imagick->writeImage( $png_path );
			} else {
				$imagick->setImageUnits( \Imagick::RESOLUTION_PIXELSPERINCH );
				$imagick->setImageResolution( $dpi, $dpi );

				// The temp file's name has no image extension, so the
				// format is named here.
				$written = $imagick->writeImage( ( 'jpg' === $target['format'] ? 'jpeg:' : 'png24:' ) . $png_path );

				if ( ! $written || ! filesize( $png_path ) ) {
					wp_delete_file( $png_path );
					$png_path = null;
				}
			}

			$imagick->clear();

			return $png_path;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Draw one page of the layout directly onto a GD canvas
	 *
	 * @since 1.0.0
	 * @since 2.0.0 Accepts the page's element array (v3 multi-page).
	 * @since 2.2.0 Accepts an image target.
	 *
	 * @param array      $layout     Layout document.
	 * @param array      $merge_data Resolved merge data.
	 * @param array      $args       Render arguments.
	 * @param float      $dpi        Target resolution.
	 * @param array|null $elements   The page's elements; null renders the
	 *                               document's first page.
	 * @param array|null $target     Exact size and format (image_target());
	 *                               null writes a PNG at the resolution.
	 * @return string|WP_Error Temp path.
	 */
	private function gd_rasterize( $layout, $merge_data, $args, $dpi, $elements = null, $target = null ) {
		// Hosts without Imagick land here from front-end requests (the
		// certificate page's preview, Educator's social image, Enterprise's
		// badge image), which never load wp_tempnam() (2.1 fix: the page
		// died on GD-only hosts since 2.0.0).
		self::load_file_api();

		if ( null === $elements ) {
			$pages    = PressPrimer_Certificate_Layout_Validator::layout_pages( $layout );
			$elements = $pages[0];
		}

		$scale  = $dpi / 72;
		$width  = (int) round( (float) $layout['page']['width'] * $scale );
		$height = (int) round( (float) $layout['page']['height'] * $scale );

		$canvas = imagecreatetruecolor( $width, $height );

		if ( false === $canvas ) {
			return new WP_Error(
				'ppcert_raster_failed',
				__( 'PNG rasterization failed (GD).', 'pressprimer-certificate' )
			);
		}

		imagealphablending( $canvas, true );

		if ( self::is_parity_debug( $args ) ) {
			// Parity-only mode: mirror of the PDF path's debug rendering.
			imagefilledrectangle( $canvas, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate( $canvas, 255, 255, 255 ) );

			foreach ( array_values( $elements ) as $index => $element ) {
				$rgb = self::parity_color( $index );
				imagefilledrectangle(
					$canvas,
					(int) round( (float) $element['x'] * $scale ),
					(int) round( (float) $element['y'] * $scale ),
					(int) round( ( (float) $element['x'] + (float) $element['w'] ) * $scale ) - 1,
					(int) round( ( (float) $element['y'] + (float) $element['h'] ) * $scale ) - 1,
					(int) imagecolorallocate( $canvas, $rgb[0], $rgb[1], $rgb[2] )
				);
			}

			$png_path = wp_tempnam( 'ppcert-raster' );

			if ( ! $png_path ) {
				if ( PHP_VERSION_ID < 80000 ) {
					imagedestroy( $canvas ); // phpcs:ignore Generic.PHP.DeprecatedFunctions.Deprecated, PHPCompatibility.FunctionUse.RemovedFunctions.imagedestroyDeprecated -- Guarded: needed on PHP 7.x, no-op 8.0+, deprecated 8.5.
				}

				return new WP_Error(
					'ppcert_raster_tempfile',
					__( 'Could not create a temporary file for rasterization.', 'pressprimer-certificate' )
				);
			}

			imagepng( $canvas, $png_path );
			if ( PHP_VERSION_ID < 80000 ) {
				imagedestroy( $canvas ); // phpcs:ignore Generic.PHP.DeprecatedFunctions.Deprecated, PHPCompatibility.FunctionUse.RemovedFunctions.imagedestroyDeprecated -- Guarded: needed on PHP 7.x, no-op 8.0+, deprecated 8.5.
			}

			return $png_path;
		}

		// Background color, then full-bleed cover image.
		$bg_color = isset( $layout['background']['color'] ) ? (string) $layout['background']['color'] : '#ffffff';
		imagefilledrectangle( $canvas, 0, 0, $width - 1, $height - 1, $this->gd_color( $canvas, $bg_color, [ 255, 255, 255 ] ) );

		$bg_attachment = isset( $layout['background']['attachment_id'] ) ? absint( $layout['background']['attachment_id'] ) : 0;

		if ( $bg_attachment > 0 ) {
			$this->gd_image( $canvas, $bg_attachment, 0, 0, $width, $height, 'cover', 1.0, 'background', $scale );
		}

		foreach ( $elements as $element ) {
			$x = (float) $element['x'] * $scale;
			$y = (float) $element['y'] * $scale;
			$w = (float) $element['w'] * $scale;
			$h = (float) $element['h'] * $scale;

			switch ( $element['type'] ) {
				case 'text':
					$this->gd_text( $canvas, $element, self::text_content_for_render( $layout, $element, $merge_data ), $scale );
					break;

				case 'merge_field':
					$token = trim( str_replace( [ '{{', '}}' ], '', (string) $element['props']['token'] ) );
					$value = isset( $merge_data[ $token ] ) && is_scalar( $merge_data[ $token ] )
						? (string) $merge_data[ $token ]
						: '';
					$this->gd_text( $canvas, $element, $value, $scale );
					break;

				case 'image':
				case 'signature':
					$this->gd_image(
						$canvas,
						absint( $element['props']['attachment_id'] ),
						$x,
						$y,
						$w,
						$h,
						(string) $element['props']['fit'],
						(float) $element['props']['opacity'],
						$element['id'],
						$scale
					);
					break;

				case 'shape':
					$this->gd_shape( $canvas, $element, $scale );
					break;

				case 'qr':
					$this->gd_qr( $canvas, $element, $args, $scale );
					break;
			}
		}

		$png_path = wp_tempnam( 'ppcert-raster' );

		if ( ! $png_path ) {
			if ( PHP_VERSION_ID < 80000 ) {
				imagedestroy( $canvas ); // phpcs:ignore Generic.PHP.DeprecatedFunctions.Deprecated, PHPCompatibility.FunctionUse.RemovedFunctions.imagedestroyDeprecated -- Guarded: needed on PHP 7.x, no-op 8.0+, deprecated 8.5.
			}

			return new WP_Error(
				'ppcert_raster_tempfile',
				__( 'Could not create a temporary file for rasterization.', 'pressprimer-certificate' )
			);
		}

		if ( null === $target ) {
			$written = imagepng( $canvas, $png_path );
		} else {
			// Stored with its resolution, so it prints at its real size.
			imageresolution( $canvas, (int) round( $dpi ), (int) round( $dpi ) );

			$written = 'jpg' === $target['format']
				? imagejpeg( $canvas, $png_path, $target['quality'] )
				: imagepng( $canvas, $png_path );
		}

		if ( PHP_VERSION_ID < 80000 ) {
			imagedestroy( $canvas ); // phpcs:ignore Generic.PHP.DeprecatedFunctions.Deprecated, PHPCompatibility.FunctionUse.RemovedFunctions.imagedestroyDeprecated -- Guarded: needed on PHP 7.x, no-op 8.0+, deprecated 8.5.
		}

		if ( null !== $target && ! $written ) {
			wp_delete_file( $png_path );

			return new WP_Error(
				'ppcert_raster_failed',
				__( 'The image could not be saved. The server may be out of disk space.', 'pressprimer-certificate' )
			);
		}

		return $png_path;
	}

	/**
	 * GD: draw a text box with the shared fitting rule
	 *
	 * Same wrap-and-fit geometry as the PDF path: greedy word wrap
	 * (character-break for over-wide words), FR-004 fitting, per-variant
	 * ascent from the manifest metrics.
	 *
	 * @since 1.0.0
	 *
	 * @param resource|GdImage $canvas  GD canvas.
	 * @param array            $element Text/merge_field element.
	 * @param string           $text    Literal text.
	 * @param float            $scale   Pixels per point.
	 */
	private function gd_text( $canvas, $element, $text, $scale ) {
		if ( '' === $text ) {
			return;
		}

		$props       = $element['props'];
		$box_w_px    = (float) $element['w'] * $scale;
		$line_height = (float) $props['line_height'];

		$font = $this->resolve_font(
			(string) $props['font_family'],
			! empty( $props['bold'] ),
			! empty( $props['italic'] ),
			$element['id']
		);

		$ttf = $font['ttf'];

		if ( '' === $ttf || ! file_exists( $ttf ) ) {
			$this->warn( $element['id'], 'font_file_missing' );
			return;
		}

		$measure = function ( $candidate_text, $candidate_size ) use ( $ttf, $box_w_px, $scale ) {
			return count( $this->gd_wrap_lines( $candidate_text, $candidate_size, $ttf, $box_w_px, $scale ) );
		};

		$fitted = self::fit_text(
			$text,
			(float) $element['w'],
			(float) $element['h'],
			(float) $props['font_size'],
			$line_height,
			$measure,
			self::fitting_thresholds()
		);

		if ( $fitted['truncated'] ) {
			$this->warn( $element['id'], 'text_truncated' );
		}

		$lines     = $this->gd_wrap_lines( $fitted['text'], $fitted['size'], $ttf, $box_w_px, $scale );
		$gd_size   = self::gd_font_size( $fitted['size'], $scale );
		$line_h_px = $fitted['size'] * $line_height * $scale;
		$ascent_px = ( $font['ascent'] / 1000 ) * $fitted['size'] * $scale;
		$color     = $this->gd_color( $canvas, (string) $props['color'], [ 0, 0, 0 ] );
		$box_x_px  = (float) $element['x'] * $scale;
		$box_y_px  = (float) $element['y'] * $scale;

		foreach ( $lines as $index => $line ) {
			if ( '' === $line ) {
				continue;
			}

			$bbox   = imagettfbbox( $gd_size, 0, $ttf, $line );
			$line_w = $bbox[2] - $bbox[0];

			$x = $box_x_px;
			if ( 'center' === $props['align'] ) {
				$x = $box_x_px + ( ( $box_w_px - $line_w ) / 2 );
			} elseif ( 'right' === $props['align'] ) {
				$x = $box_x_px + ( $box_w_px - $line_w );
			}

			imagettftext(
				$canvas,
				$gd_size,
				0,
				(int) round( $x ),
				(int) round( $box_y_px + ( $index * $line_h_px ) + $ascent_px ),
				$color,
				$ttf,
				$line
			);
		}
	}

	/**
	 * GD: greedy word wrap with character-break for over-wide words
	 *
	 * @since 1.0.0
	 *
	 * @param string $text     Text (may contain newlines).
	 * @param float  $size_pt  Font size in points.
	 * @param string $ttf      TTF file path.
	 * @param float  $box_w_px Box width in pixels.
	 * @param float  $scale    Pixels per point.
	 * @return string[] Wrapped lines.
	 */
	private function gd_wrap_lines( $text, $size_pt, $ttf, $box_w_px, $scale ) {
		$gd_size = self::gd_font_size( $size_pt, $scale );
		$fits    = static function ( $candidate ) use ( $gd_size, $ttf, $box_w_px ) {
			$bbox = imagettfbbox( $gd_size, 0, $ttf, $candidate );
			return ( $bbox[2] - $bbox[0] ) <= $box_w_px;
		};

		$lines = [];

		foreach ( explode( "\n", $text ) as $paragraph ) {
			if ( '' === trim( $paragraph ) ) {
				$lines[] = '';
				continue;
			}

			$current = '';

			foreach ( explode( ' ', $paragraph ) as $word ) {
				$candidate = '' === $current ? $word : $current . ' ' . $word;

				if ( $fits( $candidate ) ) {
					$current = $candidate;
					continue;
				}

				if ( '' !== $current ) {
					$lines[] = $current;
					$current = '';
				}

				// The word alone is wider than the box: break by character.
				if ( ! $fits( $word ) ) {
					$chunk = '';
					$chars = function_exists( 'mb_str_split' ) ? mb_str_split( $word ) : str_split( $word );

					foreach ( $chars as $char ) {
						if ( $fits( $chunk . $char ) || '' === $chunk ) {
							$chunk .= $char;
						} else {
							$lines[] = $chunk;
							$chunk   = $char;
						}
					}

					$current = $chunk;
				} else {
					$current = $word;
				}
			}

			$lines[] = $current;
		}

		return $lines;
	}

	/**
	 * GD: place an attachment image per fit mode using source-crop math
	 *
	 * Cover crops the SOURCE rectangle (no clipping needed in GD); the
	 * visible result is identical to the PDF path's clipped placement.
	 *
	 * @since 1.0.0
	 *
	 * @param resource|GdImage $canvas        GD canvas.
	 * @param int              $attachment_id Attachment id.
	 * @param float            $box_x         Box X in pixels.
	 * @param float            $box_y         Box Y in pixels.
	 * @param float            $box_w         Box width in pixels.
	 * @param float            $box_h         Box height in pixels.
	 * @param string           $fit           Fit mode.
	 * @param float            $opacity       0-1.
	 * @param string           $element_id    Element id (warnings).
	 * @param float            $scale         Pixels per point.
	 */
	private function gd_image( $canvas, $attachment_id, $box_x, $box_y, $box_w, $box_h, $fit, $opacity, $element_id, $scale ) {
		$file = $this->attachment_path( $attachment_id, $element_id );

		if ( '' === $file ) {
			return;
		}

		$info = @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Non-image files return false; handled below.

		// Same classification as the PDF path (Feature 2.0-010 FR-004):
		// an image in a format this server cannot render gets its own
		// slug, whether GD could size the file or not.
		$filetype = wp_check_filetype( $file );
		$mime     = empty( $filetype['type'] ) ? '' : (string) $filetype['type'];

		if ( self::is_unsupported_image_mime( $mime, self::renderable_image_mimes() ) ) {
			$this->warn( $element_id, 'attachment_format_unsupported' );
			return;
		}

		if ( false === $info ) {
			$this->warn( $element_id, 'attachment_not_image' );
			return;
		}

		switch ( $info['mime'] ) {
			case 'image/jpeg':
				$source = imagecreatefromjpeg( $file );
				break;
			case 'image/png':
				$source = imagecreatefrompng( $file );
				break;
			case 'image/gif':
				$source = imagecreatefromgif( $file );
				break;
			case 'image/webp':
			case 'image/avif':
				// Feature 2.0-010: only when GD has the decoder (the same
				// allowlist as the PDF path).
				if ( ! in_array( $info['mime'], self::renderable_image_mimes(), true ) ) {
					$this->warn( $element_id, 'attachment_format_unsupported' );
					return;
				}

				$source = self::decode_modern_image( $file, $info['mime'] );
				break;
			default:
				$this->warn(
					$element_id,
					0 === strpos( (string) $info['mime'], 'image/' ) ? 'attachment_format_unsupported' : 'attachment_not_image'
				);
				return;
		}

		if ( false === $source ) {
			$this->warn( $element_id, 'attachment_unreadable' );
			return;
		}

		if ( $opacity < 1 ) {
			// Fade the picture itself, so its own transparent parts stay
			// transparent (2.2; until then GD drew it at full strength).
			imagepalettetotruecolor( $source );
			imagealphablending( $source, false );
			imagefilter( $source, IMG_FILTER_COLORIZE, 0, 0, 0, (int) round( 127 * ( 1 - max( 0, $opacity ) ) ) );
		}

		$iw = (float) $info[0];
		$ih = (float) $info[1];

		$placement = self::fit_box( $iw, $ih, $box_w, $box_h, $fit );

		if ( 'cover' === $fit ) {
			// Invert to a source crop: draw exactly the box, sampling the
			// visible source region.
			$ratio = $placement['dw'] / $iw;
			$sx    = (int) round( -$placement['dx'] / $ratio );
			$sy    = (int) round( -$placement['dy'] / $ratio );
			$sw    = (int) round( $box_w / $ratio );
			$sh    = (int) round( $box_h / $ratio );

			imagecopyresampled( $canvas, $source, (int) round( $box_x ), (int) round( $box_y ), $sx, $sy, (int) round( $box_w ), (int) round( $box_h ), $sw, $sh );
		} else {
			imagecopyresampled(
				$canvas,
				$source,
				(int) round( $box_x + $placement['dx'] ),
				(int) round( $box_y + $placement['dy'] ),
				0,
				0,
				(int) round( $placement['dw'] ),
				(int) round( $placement['dh'] ),
				(int) $iw,
				(int) $ih
			);
		}

		if ( PHP_VERSION_ID < 80000 ) {
			imagedestroy( $source ); // phpcs:ignore Generic.PHP.DeprecatedFunctions.Deprecated, PHPCompatibility.FunctionUse.RemovedFunctions.imagedestroyDeprecated -- Guarded: needed on PHP 7.x, no-op 8.0+, deprecated 8.5.
		}
	}

	/**
	 * GD: draw a shape element
	 *
	 * @since 1.0.0
	 *
	 * @param resource|GdImage $canvas  GD canvas.
	 * @param array            $element Shape element.
	 * @param float            $scale   Pixels per point.
	 */
	private function gd_shape( $canvas, $element, $scale ) {
		$props        = $element['props'];
		$x            = (int) round( (float) $element['x'] * $scale );
		$y            = (int) round( (float) $element['y'] * $scale );
		$w            = (int) round( (float) $element['w'] * $scale );
		$h            = (int) round( (float) $element['h'] * $scale );
		$stroke_px    = (int) round( (float) $props['stroke_width'] * $scale );
		$has_stroke   = (float) $props['stroke_width'] > 0;
		$has_fill     = '' !== $props['fill_color'];
		$stroke_color = $has_stroke ? $this->gd_color( $canvas, (string) $props['stroke_color'], [ 0, 0, 0 ] ) : 0;
		$fill_color   = $has_fill ? $this->gd_color( $canvas, (string) $props['fill_color'], [ 255, 255, 255 ] ) : 0;

		if ( $has_stroke ) {
			imagesetthickness( $canvas, max( 1, $stroke_px ) );
		}

		switch ( $props['shape'] ) {
			case 'line':
				if ( $has_stroke ) {
					// Endpoints in points (the straight-rule test is in
					// points), then to pixels.
					$ends = self::line_endpoints( (float) $element['x'], (float) $element['y'], (float) $element['w'], (float) $element['h'] );

					imageline(
						$canvas,
						(int) round( $ends[0] * $scale ),
						(int) round( $ends[1] * $scale ),
						(int) round( $ends[2] * $scale ),
						(int) round( $ends[3] * $scale ),
						$stroke_color
					);
				}
				break;

			case 'ellipse':
				// Centers round to int explicitly - odd pixel sizes halve
				// to floats, a PHP 8.1+ deprecation in the GD calls.
				if ( $has_fill ) {
					imagefilledellipse( $canvas, (int) round( $x + ( $w / 2 ) ), (int) round( $y + ( $h / 2 ) ), (int) round( $w ), (int) round( $h ), $fill_color );
				}
				if ( $has_stroke ) {
					// imageellipse() ignores the line thickness (2.2).
					$this->gd_outline( $canvas, $x, $y, $w, $h, null, max( 1, $stroke_px ), $stroke_color );
				}
				break;

			case 'rect':
			default:
				$radius = min( (float) $props['radius'] * $scale, $w / 2, $h / 2 );

				if ( $radius >= 1 ) {
					// Rounded corners (2.2; square until then).
					if ( $has_fill ) {
						self::gd_polygon( $canvas, self::rounded_points( $x, $y, $w, $h, $radius ), $fill_color );
					}
					if ( $has_stroke ) {
						$this->gd_outline( $canvas, $x, $y, $w, $h, $radius, max( 1, $stroke_px ), $stroke_color );
					}
					break;
				}

				if ( $has_fill ) {
					imagefilledrectangle( $canvas, $x, $y, $x + $w, $y + $h, $fill_color );
				}
				if ( $has_stroke ) {
					// Four filled bands CENTERED on each edge - GD's
					// imagerectangle spreads thickness asymmetrically,
					// while TCPDF (and the canvas SVG) center strokes on
					// the path. [edge - floor(t/2), edge + ceil(t/2) - 1]
					// covers exactly t pixels symmetrically.
					$t_out = (int) floor( max( 1, $stroke_px ) / 2 );
					$t_in  = max( 1, $stroke_px ) - $t_out;

					// Top and bottom bands span the stroke's outer corners.
					imagefilledrectangle( $canvas, $x - $t_out, $y - $t_out, $x + $w + $t_in - 1, $y + $t_in - 1, $stroke_color );
					imagefilledrectangle( $canvas, $x - $t_out, $y + $h - $t_out, $x + $w + $t_in - 1, $y + $h + $t_in - 1, $stroke_color );
					// Left and right bands fill between them.
					imagefilledrectangle( $canvas, $x - $t_out, $y + $t_in, $x + $t_in - 1, $y + $h - $t_out - 1, $stroke_color );
					imagefilledrectangle( $canvas, $x + $w - $t_out, $y + $t_in, $x + $w + $t_in - 1, $y + $h - $t_out - 1, $stroke_color );
				}
				break;
		}

		imagesetthickness( $canvas, 1 );
	}

	/**
	 * GD: draw an ellipse or rounded rectangle's outline at its thickness
	 *
	 * One polygon around the outer edge and back along the inner one, with
	 * the line centered on the shape's edge as in the PDF.
	 *
	 * @since 2.2.0
	 *
	 * @param resource|GdImage $canvas    GD canvas.
	 * @param float            $x         Left, in pixels.
	 * @param float            $y         Top.
	 * @param float            $w         Width.
	 * @param float            $h         Height.
	 * @param float|null       $radius    Corner radius; null for an ellipse.
	 * @param int              $thickness Line thickness.
	 * @param int              $color     Color.
	 */
	private function gd_outline( $canvas, $x, $y, $w, $h, $radius, $thickness, $color ) {
		// The same pixels as the square outline: GD fills both edges of a
		// polygon, so the inner edge steps in by one.
		$out    = (int) floor( $thickness / 2 );
		$in     = $thickness - $out - 1;
		$half   = $thickness / 2;
		$outer  = self::rounded_points( $x - $out, $y - $out, $w + $out + $in, $h + $out + $in, null === $radius ? null : $radius + $half );
		$hole_w = $w - $out - $in;
		$hole_h = $h - $out - $in;

		if ( $hole_w < 1 || $hole_h < 1 ) {
			self::gd_polygon( $canvas, $outer, $color );
			return;
		}

		$inner = self::rounded_points( $x + $in, $y + $in, $hole_w, $hole_h, null === $radius ? null : max( 0, $radius - $half ) );

		self::gd_polygon(
			$canvas,
			array_merge( $outer, [ $outer[0] ], [ $inner[0] ], array_reverse( $inner ) ),
			$color
		);
	}

	/**
	 * Points along an ellipse or rounded rectangle
	 *
	 * @since 2.2.0
	 *
	 * @param float      $x      Left.
	 * @param float      $y      Top.
	 * @param float      $w      Width.
	 * @param float      $h      Height.
	 * @param float|null $radius Corner radius; null for an ellipse.
	 * @return array[] [ x, y ] pairs, clockwise from the right-hand side.
	 */
	private static function rounded_points( $x, $y, $w, $h, $radius ) {
		$rx    = null === $radius ? $w / 2 : min( $radius, $w / 2, $h / 2 );
		$ry    = null === $radius ? $h / 2 : $rx;
		$steps = (int) min( 256, max( 8, ceil( max( $rx, $ry ) / 3 ) ) );

		// Corner centers: bottom right, bottom left, top left, top right.
		$centers = [
			[ $x + $w - $rx, $y + $h - $ry ],
			[ $x + $rx, $y + $h - $ry ],
			[ $x + $rx, $y + $ry ],
			[ $x + $w - $rx, $y + $ry ],
		];
		$points  = [];

		foreach ( $centers as $quarter => $center ) {
			for ( $step = 0; $step <= $steps; $step++ ) {
				$angle    = ( $quarter + ( $step / $steps ) ) * M_PI / 2;
				$points[] = [ $center[0] + ( $rx * cos( $angle ) ), $center[1] + ( $ry * sin( $angle ) ) ];
			}
		}

		return $points;
	}

	/**
	 * GD: fill a polygon
	 *
	 * @since 2.2.0
	 *
	 * @param resource|GdImage $canvas GD canvas.
	 * @param array[]          $points [ x, y ] pairs.
	 * @param int              $color  Color.
	 */
	private static function gd_polygon( $canvas, array $points, $color ) {
		$flat = [];

		foreach ( $points as $point ) {
			$flat[] = (int) round( $point[0] );
			$flat[] = (int) round( $point[1] );
		}

		// GD draws a filled polygon's edges at the current line thickness.
		imagesetthickness( $canvas, 1 );

		if ( PHP_VERSION_ID < 80000 ) {
			imagefilledpolygon( $canvas, $flat, count( $points ), $color ); // phpcs:ignore PHPCompatibility.FunctionUse.RemovedFunctionParameters.imagefilledpolygon_num_pointsDeprecated -- Guarded: required on PHP 7.x, deprecated 8.1.
		} else {
			imagefilledpolygon( $canvas, $flat, $color ); // phpcs:ignore PHPCompatibility.FunctionUse.OptionalToRequiredFunctionParameters, PHPCompatibility.FunctionUse.RequiredToOptionalFunctionParameters -- Guarded: the point count is optional from 8.0.
		}
	}

	/**
	 * GD: draw a QR element from the shared matrix
	 *
	 * @since 1.0.0
	 *
	 * @param resource|GdImage $canvas  GD canvas.
	 * @param array            $element QR element.
	 * @param array            $args    Render arguments.
	 * @param float            $scale   Pixels per point.
	 */
	private function gd_qr( $canvas, $element, $args, $scale ) {
		$qr = PressPrimer_Certificate_QR_Service::generate( self::qr_content( $args ) );

		if ( is_wp_error( $qr ) ) {
			$this->warn( $element['id'], 'qr_generation_failed' );
			return;
		}

		$props    = $element['props'];
		$box_x    = (float) $element['x'] * $scale;
		$box_y    = (float) $element['y'] * $scale;
		$box_size = (float) $element['w'] * $scale;
		$total    = (int) $qr['total_modules'];
		$module   = $box_size / $total;
		$offset   = (int) $qr['quiet_zone'];

		if ( '' !== $props['light_color'] ) {
			imagefilledrectangle(
				$canvas,
				(int) round( $box_x ),
				(int) round( $box_y ),
				(int) round( $box_x + $box_size ),
				(int) round( $box_y + $box_size ),
				$this->gd_color( $canvas, (string) $props['light_color'], [ 255, 255, 255 ] )
			);
		}

		$dark = $this->gd_color( $canvas, (string) $props['dark_color'], [ 0, 0, 0 ] );

		foreach ( $qr['matrix'] as $row_index => $row ) {
			foreach ( $row as $col_index => $value ) {
				if ( 1 !== $value ) {
					continue;
				}

				$x1 = $box_x + ( ( $offset + $col_index ) * $module );
				$y1 = $box_y + ( ( $offset + $row_index ) * $module );

				imagefilledrectangle(
					$canvas,
					(int) round( $x1 ),
					(int) round( $y1 ),
					(int) round( $x1 + $module ) - 1,
					(int) round( $y1 + $module ) - 1,
					$dark
				);
			}
		}
	}

	/**
	 * Whether a render is in parity-debug mode
	 *
	 * @since 1.0.0
	 *
	 * @param array $args Render arguments.
	 * @return bool
	 */
	private static function is_parity_debug( $args ) {
		return ! empty( $args['parity_debug'] );
	}

	/**
	 * The deterministic debug color for an element index
	 *
	 * Unique for up to the 100-element cap and never white; the parity
	 * harness groups pixels by exact color to recover each element's
	 * rendered bounding box.
	 *
	 * @since 1.0.0
	 *
	 * @param int $index Element index in canonical (z-normalized) order.
	 * @return int[] [ r, g, b ].
	 */
	public static function parity_color( $index ) {
		return [
			40 + ( ( $index * 2 ) % 200 ),
			70 + ( ( (int) floor( $index / 100 ) * 60 ) % 150 ),
			90 + ( ( $index * 3 ) % 160 ),
		];
	}

	/**
	 * GD font size parameter for a target point size at a scale
	 *
	 * GD2 interprets the size parameter at 96 DPI; converting through
	 * 72/96 yields glyphs whose pixel height matches size_pt * scale.
	 *
	 * @since 1.0.0
	 *
	 * @param float $size_pt Point size.
	 * @param float $scale   Pixels per point.
	 * @return float
	 */
	private static function gd_font_size( $size_pt, $scale ) {
		return $size_pt * $scale * 72 / 96;
	}

	/**
	 * GD color allocation from hex
	 *
	 * @since 1.0.0
	 *
	 * @param resource|GdImage $canvas   GD canvas.
	 * @param string           $hex      Hex color.
	 * @param int[]            $fallback RGB fallback.
	 * @return int
	 */
	private function gd_color( $canvas, $hex, $fallback ) {
		$rgb = self::hex_to_rgb( $hex, $fallback );

		return (int) imagecolorallocate( $canvas, $rgb[0], $rgb[1], $rgb[2] );
	}

	/*
	 * ------------------------------------------------------------------
	 * Shared internals.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Read the font manifest (cached)
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	private static function manifest() {
		if ( null !== self::$manifest ) {
			return self::$manifest;
		}

		self::$manifest = [];
		$path           = PPCERT_PLUGIN_DIR . 'fonts/manifest.json';

		if ( is_readable( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local bundled file, not a remote URL.
			$decoded = json_decode( (string) file_get_contents( $path ), true );

			if ( is_array( $decoded ) ) {
				self::$manifest = $decoded;
			}
		}

		return self::$manifest;
	}

	/**
	 * The FR-004 fitting thresholds from the manifest
	 *
	 * @since 1.0.0
	 *
	 * @return array [ 'shrink_step_pt' => float, 'min_scale' => float ].
	 */
	public static function fitting_thresholds() {
		$manifest = self::manifest();

		return [
			'shrink_step_pt' => isset( $manifest['fitting']['shrink_step_pt'] ) ? (float) $manifest['fitting']['shrink_step_pt'] : 0.5,
			'min_scale'      => isset( $manifest['fitting']['min_scale'] ) ? (float) $manifest['fitting']['min_scale'] : 0.6,
		];
	}

	/**
	 * Parse a hex color into an RGB triple
	 *
	 * @since 1.0.0
	 *
	 * @param string $hex      Hex color (#rgb or #rrggbb).
	 * @param int[]  $fallback RGB triple used when the hex is invalid.
	 * @return int[] [ r, g, b ].
	 */
	private static function hex_to_rgb( $hex, $fallback ) {
		$sanitized = sanitize_hex_color( $hex );

		if ( empty( $sanitized ) ) {
			return $fallback;
		}

		$sanitized = ltrim( $sanitized, '#' );

		if ( 3 === strlen( $sanitized ) ) {
			$sanitized = $sanitized[0] . $sanitized[0] . $sanitized[1] . $sanitized[1] . $sanitized[2] . $sanitized[2];
		}

		return [
			(int) hexdec( substr( $sanitized, 0, 2 ) ),
			(int) hexdec( substr( $sanitized, 2, 2 ) ),
			(int) hexdec( substr( $sanitized, 4, 2 ) ),
		];
	}

	/**
	 * Record a render warning
	 *
	 * @since 1.0.0
	 *
	 * @param string $element_id Element id ('background' for the root).
	 * @param string $warning    Warning slug.
	 */
	private function warn( $element_id, $warning ) {
		$this->warnings[] = [
			'element' => $element_id,
			'warning' => $warning,
		];
	}
}
