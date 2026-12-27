<?php
/**
 * PDF document
 *
 * TCPDF, limited to files on this server.
 *
 * @package PressPrimer_Certificate
 * @subpackage Services
 * @since 2.2.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PDF document class
 *
 * TCPDF 6 fetches web addresses given to it as images and is no longer
 * maintained (ADR 002). This class refuses everything but real files in
 * the uploads folder, this plugin's folder, and the temporary folder.
 *
 * Another plugin may have loaded its own copy of TCPDF 6 first, so the
 * overrides rely on nothing but TCPDF's long-standing methods.
 *
 * @since 2.2.0
 */
class PressPrimer_Certificate_PDF_Document extends TCPDF {

	/**
	 * Whether a path is a real file the renderer may open
	 *
	 * Symbolic links are followed first, so what counts is where the file
	 * really is.
	 *
	 * @since 2.2.0
	 *
	 * @param string $path File path.
	 * @return bool
	 */
	public static function is_allowed_file( $path ) {
		$real = self::real_file( $path );

		if ( '' === $real ) {
			return false;
		}

		// A temporary folder holds other programs' folders too: only files
		// directly inside it count.
		foreach ( self::temp_dirs() as $dir ) {
			if ( self::normalize( dirname( $real ) ) === $dir ) {
				return true;
			}
		}

		return self::is_inside( $real, self::allowed_dirs() );
	}

	/**
	 * Whether a normalized path lies inside one of the folders
	 *
	 * @since 2.2.0
	 *
	 * @param string   $path Normalized absolute path.
	 * @param string[] $dirs Normalized folders.
	 * @return bool
	 */
	public static function is_inside( $path, array $dirs ) {
		foreach ( $dirs as $dir ) {
			if ( '' !== $dir && 0 === strpos( $path, $dir . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A path in one form: forward slashes, no slash at the end, and a
	 * capital drive letter
	 *
	 * @since 2.2.0
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function normalize( $path ) {
		return ucfirst( rtrim( str_replace( '\\', '/', (string) $path ), '/' ) );
	}

	/**
	 * Place an image, if it is an allowed file
	 *
	 * Image data ('@...') and linked images ('*http...') are refused too:
	 * the renderer uses neither.
	 *
	 * @since 2.2.0
	 *
	 * @param string $file    Image path.
	 * @param mixed  $x       See TCPDF::Image().
	 * @param mixed  $y       See TCPDF::Image().
	 * @param mixed  $w       See TCPDF::Image().
	 * @param mixed  $h       See TCPDF::Image().
	 * @param mixed  $type    See TCPDF::Image().
	 * @param mixed  $link    See TCPDF::Image().
	 * @param mixed  $align   See TCPDF::Image().
	 * @param mixed  $resize  See TCPDF::Image().
	 * @param mixed  $dpi     See TCPDF::Image().
	 * @param mixed  $palign  See TCPDF::Image().
	 * @param mixed  $ismask  See TCPDF::Image().
	 * @param mixed  $imgmask See TCPDF::Image().
	 * @param mixed  $border  See TCPDF::Image().
	 * @param mixed  $fitbox  See TCPDF::Image().
	 * @param mixed  $hidden  See TCPDF::Image().
	 * @param mixed  $fitonpage See TCPDF::Image().
	 * @param mixed  $alt     See TCPDF::Image().
	 * @param mixed  $altimgs See TCPDF::Image().
	 * @return mixed False when the image was not placed.
	 */
	public function Image( $file, $x = null, $y = null, $w = 0, $h = 0, $type = '', $link = '', $align = '', $resize = false, $dpi = 300, $palign = '', $ismask = false, $imgmask = false, $border = 0, $fitbox = false, $hidden = false, $fitonpage = false, $alt = false, $altimgs = [] ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Overrides TCPDF's method.
		if ( ! self::is_allowed_file( $file ) ) {
			return false;
		}

		return parent::Image( $file, $x, $y, $w, $h, $type, $link, $align, $resize, $dpi, $palign, $ismask, $imgmask, $border, $fitbox, $hidden, $fitonpage, $alt, $altimgs );
	}

	/**
	 * Place a PNG that has transparency
	 *
	 * Without Imagick, TCPDF blends the picture onto black before adding its
	 * transparency, so half-transparent edges print too dark. This writes
	 * the same two files (colors, and transparency) with the colors kept.
	 *
	 * @since 2.2.0
	 *
	 * @param string $file     Image path.
	 * @param mixed  $x        See TCPDF::ImagePngAlpha().
	 * @param mixed  $y        See TCPDF::ImagePngAlpha().
	 * @param mixed  $wpx      Width in pixels.
	 * @param mixed  $hpx      Height in pixels.
	 * @param mixed  $w        See TCPDF::ImagePngAlpha().
	 * @param mixed  $h        See TCPDF::ImagePngAlpha().
	 * @param mixed  $type     See TCPDF::ImagePngAlpha().
	 * @param mixed  $link     See TCPDF::ImagePngAlpha().
	 * @param mixed  $align    See TCPDF::ImagePngAlpha().
	 * @param mixed  $resize   See TCPDF::ImagePngAlpha().
	 * @param mixed  $dpi      See TCPDF::ImagePngAlpha().
	 * @param mixed  $palign   See TCPDF::ImagePngAlpha().
	 * @param string $filehash Hash naming the temporary files.
	 */
	protected function ImagePngAlpha( $file, $x, $y, $wpx, $hpx, $w, $h, $type, $link, $align, $resize, $dpi, $palign, $filehash = '' ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Overrides TCPDF's method.
		$image = ! extension_loaded( 'imagick' ) && function_exists( 'imagecreatefrompng' ) && self::is_allowed_file( $file )
			? imagecreatefrompng( $file )
			: false;

		if ( ! $image ) {
			parent::ImagePngAlpha( $file, $x, $y, $wpx, $hpx, $w, $h, $type, $link, $align, $resize, $dpi, $palign, $filehash );
			return;
		}

		// The names TCPDF uses, so it removes both files with its own.
		$hash   = '' === (string) $filehash ? md5( $file ) : $filehash;
		$colors = K_PATH_CACHE . '__tcpdf_' . $this->file_id . '_imgmask_plain_' . $hash;
		$mask   = K_PATH_CACHE . '__tcpdf_' . $this->file_id . '_imgmask_alpha_' . $hash;

		$this->split_transparency( $image, (int) $wpx, (int) $hpx, $colors, $mask );

		$placed_mask = $this->Image( $mask, $x, $y, $w, $h, 'PNG', '', '', $resize, $dpi, '', true, false );
		$this->Image( $colors, $x, $y, $w, $h, $type, $link, $align, $resize, $dpi, $palign, false, $placed_mask );
	}

	/**
	 * Write a picture's colors and its transparency as two PNG files
	 *
	 * @since 2.2.0
	 *
	 * @param resource|GdImage $image  Picture.
	 * @param int              $width  Width in pixels.
	 * @param int              $height Height in pixels.
	 * @param string           $colors Path for the opaque colors.
	 * @param string           $mask   Path for the grayscale transparency.
	 */
	private function split_transparency( $image, $width, $height, $colors, $mask ) {
		$plain = imagecreatetruecolor( $width, $height );
		$alpha = imagecreate( $width, $height );

		for ( $gray = 0; $gray < 256; $gray++ ) {
			imagecolorallocate( $alpha, $gray, $gray, $gray );
		}

		// A palette picture's pixels are palette numbers, not colors.
		if ( ! imageistruecolor( $image ) ) {
			imagepalettetotruecolor( $image );
		}

		for ( $px = 0; $px < $width; $px++ ) {
			for ( $py = 0; $py < $height; $py++ ) {
				$pixel = imagecolorat( $image, $px, $py );

				// GD's transparency runs from 0 (solid) to 127 (clear).
				$clear = ( $pixel >> 24 ) & 0x7F;

				imagesetpixel( $plain, $px, $py, $pixel & 0xFFFFFF );
				imagesetpixel( $alpha, $px, $py, (int) round( ( 127 - $clear ) * 255 / 127 ) );
			}
		}

		imagepng( $plain, $colors );
		imagepng( $alpha, $mask );
	}

	/**
	 * Load a font from a named file only when it is a real local file
	 *
	 * Fonts are not limited to the folders images are: a font's path comes
	 * from code (`ppcert_designer_fonts`), never from a layout, and may
	 * point into another plugin.
	 *
	 * @since 2.2.0
	 *
	 * @param string $family   Font family.
	 * @param string $style    Font style.
	 * @param string $fontfile Font definition path; '' for TCPDF's own lookup.
	 * @param mixed  $subset   Whether to embed only the characters used.
	 * @return mixed Font data.
	 */
	public function AddFont( $family, $style = '', $fontfile = '', $subset = 'default' ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Overrides TCPDF's method.
		if ( '' !== (string) $fontfile && '' === self::real_file( $fontfile ) ) {
			$fontfile = '';
		}

		return parent::AddFont( $family, $style, $fontfile, $subset );
	}

	/**
	 * Fail with an exception
	 *
	 * TCPDF ends the whole request by default. The renderer catches this
	 * and reports that the PDF could not be made.
	 *
	 * @since 2.2.0
	 *
	 * @param string $msg Message.
	 * @throws RuntimeException Always.
	 */
	public function Error( $msg ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Overrides TCPDF's method.
		$this->_destroy( true );

		throw new RuntimeException( esc_html( 'TCPDF: ' . $msg ) );
	}

	/**
	 * Whether a file exists, without asking a web server
	 *
	 * @since 2.2.0
	 *
	 * @param string $file File path.
	 * @return bool
	 */
	protected function fileExists( $file ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Overrides TCPDF's method.
		return self::is_allowed_file( $file );
	}

	/**
	 * Read a file, without asking a web server
	 *
	 * @since 2.2.0
	 *
	 * @param string $file File path.
	 * @return string|false
	 */
	protected function getCachedFileContents( $file ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Overrides TCPDF's method.
		if ( ! self::is_allowed_file( $file ) ) {
			return false;
		}

		return file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Checked local file, never remote.
	}

	/**
	 * The real, normalized path of a local file
	 *
	 * @since 2.2.0
	 *
	 * @param string $path File path.
	 * @return string '' when it is an address or not an existing file.
	 */
	private static function real_file( $path ) {
		$path = (string) $path;

		// A scheme has at least two letters; one letter is a Windows drive.
		if ( '' === $path || false !== strpos( $path, "\0" ) || preg_match( '/^[a-z][a-z0-9+.\-]+:/i', $path ) ) {
			return '';
		}

		$real = realpath( $path );

		return false !== $real && is_file( $real ) ? self::normalize( $real ) : '';
	}

	/**
	 * The folders whose files, at any depth, may be opened
	 *
	 * @since 2.2.0
	 *
	 * @return string[] Real, normalized paths.
	 */
	private static function allowed_dirs() {
		$uploads = wp_upload_dir( null, false );
		$basedir = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';
		$dirs    = [ $basedir, PPCERT_PLUGIN_DIR ];

		// Network media libraries serve one site's files to the others.
		if ( is_multisite() ) {
			$dirs[] = preg_replace( '#[/\\\\]sites[/\\\\]\d+[/\\\\]?$#', '', $basedir );
		}

		/**
		 * Filters the folders whose images a PDF may contain.
		 *
		 * For sites that keep media outside the uploads folder. Web
		 * addresses are refused whatever this returns.
		 *
		 * @since 2.2.0
		 *
		 * @param string[] $dirs Absolute folder paths.
		 */
		return self::real_dirs( (array) apply_filters( 'ppcert_pdf_allowed_dirs', $dirs ) );
	}

	/**
	 * The temporary folders rendering uses
	 *
	 * @since 2.2.0
	 *
	 * @return string[] Real, normalized paths.
	 */
	private static function temp_dirs() {
		return self::real_dirs( [ get_temp_dir(), defined( 'K_PATH_CACHE' ) ? K_PATH_CACHE : '' ] );
	}

	/**
	 * Resolve folders to real, normalized paths
	 *
	 * The root of a disk is dropped: it would allow everything.
	 *
	 * @since 2.2.0
	 *
	 * @param array $dirs Folder paths.
	 * @return string[]
	 */
	private static function real_dirs( array $dirs ) {
		$real = [];

		foreach ( $dirs as $dir ) {
			$path = is_string( $dir ) && '' !== $dir ? realpath( $dir ) : false;
			$path = false === $path ? '' : self::normalize( $path );

			if ( '' !== $path && ! preg_match( '/^[A-Z]:$/', $path ) ) {
				$real[] = $path;
			}
		}

		return array_values( array_unique( $real ) );
	}
}
