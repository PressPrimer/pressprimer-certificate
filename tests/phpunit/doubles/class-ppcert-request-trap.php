<?php
/**
 * Request trap
 *
 * Catches every web request PHP makes while it is set: PHP's own address
 * handlers are replaced, and cURL is pointed at a listener on this
 * computer. Nothing leaves the computer.
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 2.2.0
 */

/**
 * Request trap, also PHP's address handler while set
 *
 * @since 2.2.0
 */
class PPCert_Test_Request_Trap {

	/**
	 * Addresses PHP's file functions asked for.
	 *
	 * @var string[]
	 */
	private static $addresses = [];

	/**
	 * The listener cURL is pointed at.
	 *
	 * @var resource|null
	 */
	private static $listener = null;

	/**
	 * Set by PHP on address handlers.
	 *
	 * @var resource|null
	 */
	public $context;

	/**
	 * Start catching requests.
	 *
	 * @return void
	 */
	public static function set() {
		self::$addresses = [];
		self::$listener  = stream_socket_server( 'tcp://127.0.0.1:0' );

		$proxy = 'http://' . stream_socket_get_name( self::$listener, false );

		foreach ( [ 'http_proxy', 'https_proxy', 'ftp_proxy', 'all_proxy' ] as $name ) {
			putenv( $name . '=' . $proxy );
		}

		foreach ( self::schemes() as $scheme ) {
			stream_wrapper_unregister( $scheme );
			stream_wrapper_register( $scheme, __CLASS__, STREAM_IS_URL );
		}
	}

	/**
	 * Stop catching requests.
	 *
	 * @return string[] What was asked for.
	 */
	public static function release() {
		foreach ( self::schemes() as $scheme ) {
			stream_wrapper_restore( $scheme );
		}

		foreach ( [ 'http_proxy', 'https_proxy', 'ftp_proxy', 'all_proxy' ] as $name ) {
			putenv( $name );
		}

		$read  = [ self::$listener ];
		$write = null;
		$other = null;

		while ( stream_select( $read, $write, $other, 0 ) ) {
			fclose( stream_socket_accept( self::$listener ) );
			self::$addresses[] = 'cURL';
			$read              = [ self::$listener ];
		}

		fclose( self::$listener );

		return self::$addresses;
	}

	/**
	 * The web schemes this PHP handles.
	 *
	 * @return string[]
	 */
	private static function schemes() {
		static $schemes = null;

		if ( null === $schemes ) {
			$schemes = array_intersect( [ 'http', 'https', 'ftp', 'ftps' ], stream_get_wrappers() );
		}

		return $schemes;
	}

	// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- PHP's address handler interface.
	public function stream_open( $path ) {
		self::$addresses[] = $path;
		return false;
	}

	public function url_stat( $path ) {
		self::$addresses[] = $path;
		return false;
	}
	// phpcs:enable
}
