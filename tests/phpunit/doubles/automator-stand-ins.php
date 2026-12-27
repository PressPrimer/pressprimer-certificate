<?php
/**
 * Stand-ins for the Uncanny Automator classes the integration extends
 *
 * Load them only through ppcert_tests_load_automator(): the "no
 * Automator" test needs them absent.
 *
 * @package PressPrimer_Certificate
 * @subpackage Tests
 * @since 2.2.0
 */

// phpcs:disable -- Mirrors Automator's own names and signatures.

namespace Uncanny_Automator {
	class Automator_Functions {}

	abstract class Integration {
		public static $registered = [];
		private $data = [];

		final public function __construct( $helpers = null ) {
			$this->setup();
			self::$registered[] = $this->data;
		}

		abstract protected function setup();
		public function set_integration( $code ) { $this->data['code'] = $code; }
		public function set_name( $name ) { $this->data['name'] = $name; }
		public function set_icon_url( $url ) { $this->data['icon'] = $url; }
	}
}

namespace Uncanny_Automator\Recipe {
	abstract class Trigger {
		public static $instances = [];
		public $set = [];
		public $runs = [];
		public $throw = false;
		public $recipe = [];
		protected $dependencies;
		protected $user_id;

		final public function __construct( ...$dependencies ) {
			$this->dependencies = $dependencies;
			$this->setup_trigger();
			self::$instances[] = $this;
		}

		abstract protected function setup_trigger();

		public function __call( $name, $args ) {
			if ( 0 === strpos( $name, 'set_' ) ) {
				$this->set[ substr( $name, 4 ) ] = $args[0];
			}
			return null;
		}

		public function get_trigger_meta() { return $this->set['trigger_meta']; }
		public function set_user_id( $user_id ) { $this->user_id = $user_id; }

		protected function add_action( $hook, $priority = 10, $args = 1 ) {
			$this->set['hook'] = [ $hook, $priority, $args ];
			\add_action( $hook, [ $this, 'validate_hook' ], $priority, $args );
		}

		public function validate_hook( ...$hook_args ) {
			if ( $this->throw ) {
				throw new \Error( 'A recipe broke' );
			}
			if ( $this->recipe && $this->validate( [ 'meta' => $this->recipe ], $hook_args ) ) {
				$this->runs[] = [ $this->user_id, $this->hydrate_tokens( [], $hook_args ) ];
			}
		}
	}
}
