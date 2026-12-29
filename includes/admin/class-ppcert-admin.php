<?php
/**
 * Admin controller
 *
 * Menu registration, admin page routing, and designer asset loading.
 *
 * @package PressPrimer_Certificate
 * @subpackage Admin
 * @since 1.0.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin class
 *
 * The top-level menu is labeled "Certificates" at position 32 - directly
 * beneath PressPrimer Quiz (30) and Assignments (31) whenever they are
 * active (CONVENTIONS.md Terminology exception, 2026-07-21). Page titles
 * and in-page copy keep the PPCert/PressPrimer terminology.
 *
 * The top-level slug is the Dashboard (sibling pattern: the Dashboard
 * submenu replaces the main link); the Templates page lives on its own
 * ppcert-templates slug and routes between the WP_List_Table (list
 * view) and the React designer mount (?action=new opens the gallery;
 * ?action=edit with a template loads it), per the ecosystem list +
 * React-detail pattern.
 *
 * @since 1.0.0
 */
class PressPrimer_Certificate_Admin {

	/**
	 * The Templates page hook suffix (asset targeting)
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private $templates_hook = '';

	/**
	 * The Dashboard page hook suffix (asset targeting)
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private $dashboard_hook = '';

	/**
	 * The dashboard screen (renders + enqueues on the top-level slug)
	 *
	 * @since 1.0.0
	 * @var PressPrimer_Certificate_Admin_Dashboard
	 */
	private $dashboard;

	/**
	 * Initialize
	 *
	 * @since 1.0.0
	 */
	public function init() {
		$this->dashboard = new PressPrimer_Certificate_Admin_Dashboard();

		add_action( 'admin_menu', [ $this, 'register_menus' ] );
		// The addon extension point fires after Certificates (20) and
		// before Settings (30), so addon pages sit between Certificates
		// and Settings instead of splitting Templates from Certificates;
		// Settings stays at the end of the working items and Upgrade
		// stays last (99). Ryan, 2026-09-17.
		add_action( 'admin_menu', [ $this, 'announce_menu_registered' ], 25 );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'admin_init', [ $this, 'handle_trash_action' ] );
		add_action( 'admin_init', [ $this, 'handle_duplicate_action' ] );
		add_action( 'admin_init', [ $this, 'maybe_redirect_to_setup' ] );
	}

	/**
	 * Handle the list table's Duplicate row action
	 *
	 * Nonce-verified, capability-gated design copy (triggers do not
	 * copy - duplication exists to award the same design from a
	 * different trigger), then a redirect back to the list.
	 *
	 * @since 1.0.0
	 */
	public function handle_duplicate_action() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing check only; the nonce verifies below before any action.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing check only; the nonce verifies below before any action.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';

		if ( 'ppcert-templates' !== $page || 'duplicate' !== $action ) {
			return;
		}

		if ( ! current_user_can( PressPrimer_Certificate_Capabilities::CAP_MANAGE_TEMPLATES ) ) {
			wp_die( esc_html__( 'You are not allowed to duplicate certificate templates.', 'pressprimer-certificate' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified by check_admin_referer immediately below.
		$template_id = isset( $_GET['template_id'] ) ? absint( wp_unslash( $_GET['template_id'] ) ) : 0;

		check_admin_referer( 'ppcert_duplicate_template_' . $template_id );

		/** This filter is documented in includes/api/class-ppcert-rest-templates-controller.php */
		if ( ! apply_filters( 'ppcert_user_can_edit_template', true, $template_id, get_current_user_id() ) ) {
			wp_die( esc_html__( 'You are not allowed to duplicate this template.', 'pressprimer-certificate' ) );
		}

		$result     = PressPrimer_Certificate_Template::duplicate( $template_id, get_current_user_id() );
		$duplicated = ! is_wp_error( $result ) ? 1 : 0;

		wp_safe_redirect(
			add_query_arg(
				[
					'page'              => 'ppcert-templates',
					'ppcert_duplicated' => $duplicated,
				],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle the list table's Trash row action
	 *
	 * Nonce-verified, capability-gated soft delete, then a redirect back
	 * to the list with a notice flag.
	 *
	 * @since 1.0.0
	 */
	public function handle_trash_action() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing check only; the nonce verifies below before any action.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing check only; the nonce verifies below before any action.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';

		if ( 'ppcert-templates' !== $page || 'trash' !== $action ) {
			return;
		}

		if ( ! current_user_can( PressPrimer_Certificate_Capabilities::CAP_MANAGE_TEMPLATES ) ) {
			wp_die( esc_html__( 'You are not allowed to trash certificate templates.', 'pressprimer-certificate' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified by check_admin_referer immediately below.
		$template_id = isset( $_GET['template_id'] ) ? absint( wp_unslash( $_GET['template_id'] ) ) : 0;

		check_admin_referer( 'ppcert_trash_template_' . $template_id );

		/** This filter is documented in includes/api/class-ppcert-rest-templates-controller.php */
		if ( ! apply_filters( 'ppcert_user_can_edit_template', true, $template_id, get_current_user_id() ) ) {
			wp_die( esc_html__( 'You are not allowed to trash this template.', 'pressprimer-certificate' ) );
		}

		$result  = PressPrimer_Certificate_Template::trash( $template_id );
		$trashed = ! is_wp_error( $result ) ? 1 : 0;

		wp_safe_redirect(
			add_query_arg(
				[
					'page'           => 'ppcert-templates',
					'ppcert_trashed' => $trashed,
				],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Redirect the activating user to the dashboard - once, ever
	 *
	 * Consumes the short-lived flag the activator set; the setup tour
	 * auto-opens on the dashboard for users whose onboarding state is
	 * fresh. All guards live in get_setup_redirect_url(); this wrapper
	 * only performs the redirect. Mirrors PressPrimer Assignment 2.2.
	 *
	 * @since 1.0.0
	 */
	public function maybe_redirect_to_setup() {
		$url = $this->get_setup_redirect_url();

		if ( $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * Resolve whether this request should redirect to the dashboard
	 *
	 * Redirects only when ALL guards pass:
	 * - normal web request (not AJAX, cron, or WP-CLI)
	 * - not the network admin
	 * - the flag exists and records the current user
	 * - not a bulk activation (activate-multi)
	 * - the user can manage templates (the tour builds one)
	 * - no templates exist yet (reinstall guard)
	 *
	 * The flag is deleted before any redirect (and on terminal guard
	 * failures for the matched user), so the redirect can never fire
	 * twice.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null Redirect URL, or null when no redirect happens.
	 */
	private function get_setup_redirect_url() {
		if ( wp_doing_ajax() || wp_doing_cron() ) {
			return null;
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return null;
		}

		if ( is_network_admin() ) {
			return null;
		}

		$flag_user = (int) get_transient( 'ppcert_setup_redirect' );

		if ( ! $flag_user || get_current_user_id() !== $flag_user ) {
			// No flag, or it belongs to another user - leave it for them
			// (it expires on its own).
			return null;
		}

		// Bulk activation: never redirect, and never retry.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only detection of the bulk-activation context.
		if ( isset( $_GET['activate-multi'] ) ) {
			delete_transient( 'ppcert_setup_redirect' );
			return null;
		}

		if ( ! current_user_can( PressPrimer_Certificate_Capabilities::CAP_MANAGE_TEMPLATES ) ) {
			delete_transient( 'ppcert_setup_redirect' );
			return null;
		}

		// Single-shot: the flag is consumed before redirecting.
		delete_transient( 'ppcert_setup_redirect' );

		// Reinstall guard: an install with existing templates never
		// redirects.
		global $wpdb;

		$template_count = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'ppcert_templates' )
		);

		if ( $template_count > 0 ) {
			return null;
		}

		// The setup tour auto-opens on the dashboard for users whose
		// onboarding state is fresh - that's where the redirect lands.
		return admin_url( 'admin.php?page=pressprimer-certificate' );
	}

	/**
	 * The suite's admin branding (2.0, Enterprise contract item 11)
	 *
	 * One structured, filterable map read by every surface that names or
	 * marks the plugin: the top-level menu label and icon, the dashboard
	 * heading and logo, and the onboarding tour copy. The legacy
	 * single-value filters (ppcert_plugin_name, ppcert_dashboard_logo)
	 * run AFTER this map at each surface with the map's value as their
	 * input, so existing callbacks keep winning. Sanitized after the
	 * filter; empty values fall back to the defaults.
	 *
	 * @since 2.0.0
	 *
	 * @param bool $refresh Recompute instead of returning the per-request cache.
	 * @return array { name, menu_label, logo_url, menu_icon }.
	 */
	public static function branding( $refresh = false ) {
		static $cache = null;

		if ( null !== $cache && ! $refresh ) {
			return $cache;
		}

		$defaults = [
			'name'       => __( 'PressPrimer Certificate', 'pressprimer-certificate' ),
			'menu_label' => __( 'Certificates', 'pressprimer-certificate' ),
			'logo_url'   => PPCERT_PLUGIN_URL . 'assets/images/PressPrimer-Logo-White.svg',
			'menu_icon'  => self::default_menu_icon(),
		];

		/**
		 * Filters the suite's admin naming and marks (2.0, Enterprise
		 * contract item 11 - white-label admin branding).
		 *
		 * @since 2.0.0
		 *
		 * @param array $branding {
		 *     @type string $name       Product name (dashboard heading, tour copy).
		 *     @type string $menu_label Top-level admin menu label.
		 *     @type string $logo_url   Dashboard header logo URL.
		 *     @type string $menu_icon  Admin menu icon (dashicon slug or data URI).
		 * }
		 */
		$filtered = apply_filters( 'ppcert_admin_branding', $defaults );
		$filtered = is_array( $filtered ) ? $filtered : [];

		$branding = [];

		foreach ( $defaults as $key => $default_value ) {
			$value = isset( $filtered[ $key ] ) && is_scalar( $filtered[ $key ] ) ? (string) $filtered[ $key ] : '';

			if ( 'logo_url' === $key ) {
				// http(s) or a site-relative path only: a logo URL is
				// printed into an img src on every admin page.
				$scheme = strtolower( (string) wp_parse_url( $value, PHP_URL_SCHEME ) );
				$value  = in_array( $scheme, [ 'http', 'https' ], true ) || 0 === strpos( $value, '/' )
					? esc_url_raw( $value )
					: '';
			} elseif ( 'menu_icon' === $key ) {
				$value = 0 === strpos( $value, 'data:image/' ) ? $value : sanitize_text_field( $value );
			} else {
				$value = sanitize_text_field( $value );
			}

			$branding[ $key ] = '' !== $value ? $value : $default_value;
		}

		$cache = $branding;

		return $branding;
	}

	/**
	 * Whether the admin runs under another product name (white-label)
	 *
	 * Decides whether PressPrimer's own prompts may show: the review
	 * prompt, the milestone email ask, and the upgrade prompts.
	 *
	 * @since 2.2.0
	 *
	 * @return bool
	 */
	public static function is_white_labeled() {
		return __( 'PressPrimer Certificate', 'pressprimer-certificate' ) !== (string) self::branding()['name'];
	}

	/**
	 * A shipped product string, or the brand name when the admin is
	 * branded (2.0, Enterprise white-label)
	 *
	 * Free copy that names the product in a form other than the plain
	 * product name (the plural section heading, a sentence) passes its
	 * shipped text here: it stays as shipped until the branding map's
	 * name differs from the default, then reads as the brand.
	 *
	 * @since 2.0.0
	 *
	 * @param string $shipped The shipped, translated text.
	 * @return string
	 */
	public static function branded_name( $shipped ) {
		$name = self::branding()['name'];

		return __( 'PressPrimer Certificate', 'pressprimer-certificate' ) === $name ? (string) $shipped : $name;
	}

	/**
	 * Register the admin menu
	 *
	 * @since 1.0.0
	 */
	public function register_menus() {
		$branding = self::branding();

		/**
		 * Filters the plugin name displayed in the admin menu.
		 *
		 * Used by the Enterprise addon for white-label branding (sibling
		 * parity with pressprimer_quiz_plugin_name). Since 2.0 the
		 * incoming value is the ppcert_admin_branding menu_label, so
		 * callbacks on this legacy filter still win.
		 *
		 * @since 1.0.0
		 *
		 * @param string $name Default menu label.
		 */
		$menu_label = apply_filters( 'ppcert_plugin_name', $branding['menu_label'] );

		// The top-level slug renders the Dashboard; viewing certificates
		// is the broadest gate (Templates/Settings submenus keep their
		// own stricter capabilities).
		add_menu_page(
			$menu_label,
			$menu_label,
			PressPrimer_Certificate_Capabilities::CAP_VIEW_CERTIFICATES,
			'pressprimer-certificate',
			[ $this->dashboard, 'render_page' ],
			$branding['menu_icon'],
			32 // Beneath PressPrimer Quiz (30) and Assignments (31).
		);

		// First submenu replaces the top-level link (sibling pattern).
		$this->dashboard_hook = add_submenu_page(
			'pressprimer-certificate',
			__( 'Dashboard', 'pressprimer-certificate' ),
			__( 'Dashboard', 'pressprimer-certificate' ),
			PressPrimer_Certificate_Capabilities::CAP_VIEW_CERTIFICATES,
			'pressprimer-certificate',
			[ $this->dashboard, 'render_page' ]
		);

		$this->templates_hook = add_submenu_page(
			'pressprimer-certificate',
			__( 'Certificate Templates', 'pressprimer-certificate' ),
			__( 'Templates', 'pressprimer-certificate' ),
			PressPrimer_Certificate_Capabilities::CAP_MANAGE_TEMPLATES,
			'ppcert-templates',
			[ $this, 'render_templates_page' ]
		);
	}

	/**
	 * A count badge for an addon's menu label
	 *
	 * Owns its styling, like PressPrimer Assignment's grading badge:
	 * WordPress 7.0 drops the core bubble's background on hover. The
	 * style loads on every admin page, but only when a badge is used.
	 *
	 * @since 2.2.0
	 *
	 * @param int $count How many are waiting.
	 * @return string Markup to append to the menu label; '' for zero.
	 */
	public static function menu_count_badge( $count ) {
		$count = (int) $count;

		if ( $count < 1 ) {
			return '';
		}

		if ( ! has_filter( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_menu_badge_style' ] ) ) {
			add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_menu_badge_style' ] );
		}

		return ' <span class="ppcert-menu-counter">' . esc_html( number_format_i18n( $count ) ) . '</span>';
	}

	/**
	 * Style the menu count badge
	 *
	 * @since 2.2.0
	 */
	public static function enqueue_menu_badge_style() {
		wp_register_style( 'ppcert-menu-counter', false, [], PPCERT_VERSION );
		wp_enqueue_style( 'ppcert-menu-counter' );

		// Static literal CSS only.
		wp_add_inline_style(
			'ppcert-menu-counter',
			'#adminmenu .ppcert-menu-counter {'
			. 'display: inline-block;'
			. 'vertical-align: top;'
			. 'box-sizing: border-box;'
			. 'margin: 1px 0 -1px 4px;'
			. 'padding: 0 6px;'
			. 'min-width: 18px;'
			. 'height: 18px;'
			. 'border-radius: 9px;'
			. 'background-color: #2271b1;'
			. 'color: #fff;'
			. 'font-size: 11px;'
			. 'line-height: 18px;'
			. 'text-align: center;'
			. '}'
		);
	}

	/**
	 * Announce the core menu to addons
	 *
	 * Runs on admin_menu at priority 25, after Dashboard and Templates
	 * (10) and Certificates (20) have registered and before Settings
	 * (30) and Upgrade (99), so addon submenus land between Certificates
	 * and Settings.
	 *
	 * @since 2.0.0
	 */
	public function announce_menu_registered() {
		/**
		 * Fires after the core admin menu items are registered.
		 *
		 * Premium addons append their submenus here. Since 2.0.0 this
		 * fires at admin_menu priority 25 - after Dashboard, Templates,
		 * and Certificates, before Settings - so addon pages sit between
		 * Certificates and Settings.
		 *
		 * @since 1.0.0
		 *
		 * @param string $parent_slug The top-level menu slug.
		 */
		do_action( 'ppcert_admin_menu_registered', 'pressprimer-certificate' );
	}

	/**
	 * Render the Templates page: list view or designer mount
	 *
	 * @since 1.0.0
	 */
	public function render_templates_page() {
		if ( '' !== $this->current_designer_action() ) {
			echo '<div class="wrap ppcert-designer-wrap"><div id="ppcert-designer-root"></div></div>';
			return;
		}

		$list_table = new PressPrimer_Certificate_Templates_List_Table();
		$list_table->prepare_items();

		$add_new_url = add_query_arg(
			[
				'page'   => 'ppcert-templates',
				'action' => 'new',
			],
			admin_url( 'admin.php' )
		);

		echo '<div class="wrap">';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag set by the nonce-verified trash handler.
		if ( isset( $_GET['ppcert_trashed'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag.
			$trashed = absint( wp_unslash( $_GET['ppcert_trashed'] ) );

			echo '<div class="notice notice-' . ( $trashed ? 'success' : 'error' ) . ' is-dismissible"><p>';
			echo $trashed
				? esc_html__( 'Template moved to the trash.', 'pressprimer-certificate' )
				: esc_html__( 'The template could not be trashed.', 'pressprimer-certificate' );
			echo '</p></div>';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag set by the nonce-verified duplicate handler.
		if ( isset( $_GET['ppcert_duplicated'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag.
			$duplicated = absint( wp_unslash( $_GET['ppcert_duplicated'] ) );

			echo '<div class="notice notice-' . ( $duplicated ? 'success' : 'error' ) . ' is-dismissible"><p>';
			echo $duplicated
				? esc_html__( 'Template duplicated. The copy is a draft with no trigger - open it to attach one.', 'pressprimer-certificate' )
				: esc_html__( 'The template could not be duplicated.', 'pressprimer-certificate' );
			echo '</p></div>';
		}

		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Certificate Templates', 'pressprimer-certificate' ) . '</h1> ';
		echo '<a href="' . esc_url( $add_new_url ) . '" class="page-title-action">' . esc_html__( 'Add New', 'pressprimer-certificate' ) . '</a>';

		/**
		 * Fires after the Templates list's Add New button.
		 *
		 * Addons print their own `page-title-action` links here
		 * (Educator's Import). Printed as is: escape everything.
		 *
		 * @since 2.2.0
		 */
		do_action( 'ppcert_template_list_header_actions' );

		PressPrimer_Certificate_Touchpoints::render_templates_prompt();
		echo '<hr class="wp-header-end" />';

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="ppcert-templates" />';
		$list_table->search_box( __( 'Search templates', 'pressprimer-certificate' ), 'ppcert-templates' );
		$list_table->display();
		echo '</form>';

		echo '</div>';
	}

	/**
	 * Register the shared components handle (2.1, Feature 2.1-001
	 * TR-004)
	 *
	 * 'ppcert-components' publishes window.ppcert_components (the email
	 * RichTextEditor) for addon screens; they enqueue the handle and call
	 * wp_enqueue_editor(). Registered on suite pages only, never
	 * enqueued here.
	 *
	 * @since 2.1.0
	 */
	public static function register_components() {
		$asset_file = PPCERT_PLUGIN_DIR . 'build/components.asset.php';

		if ( wp_script_is( 'ppcert-components', 'registered' ) || ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;

		wp_register_script(
			'ppcert-components',
			PPCERT_PLUGIN_URL . 'build/components.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		if ( file_exists( PPCERT_PLUGIN_DIR . 'build/components.css' ) ) {
			wp_register_style(
				'ppcert-components',
				PPCERT_PLUGIN_URL . 'build/components.css',
				[],
				$asset['version']
			);
		}
	}

	/**
	 * Enqueue the designer app on its screen only
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue_assets( $hook_suffix ) {
		// Global WP-admin / Ant Design conflict overrides (Select focus
		// reset, modal close button) on EVERY suite admin page - free and
		// addon submenus alike (ecosystem pattern - see the
		// Quiz/Assignment admin.css twins). Addon slugs all start with
		// "ppcert" (Decision 003), so match the page slug, with the hook
		// suffix as a fallback for filtered menu titles.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check for conditional asset loading.
		$current_page   = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		$is_ppcert_page = 0 === strpos( $current_page, 'ppcert' )
			|| 0 === strpos( $current_page, 'pressprimer-certificate' )
			|| false !== strpos( (string) $hook_suffix, 'ppcert' )
			|| false !== strpos( (string) $hook_suffix, 'pressprimer-certificate' );

		if ( $is_ppcert_page ) {
			wp_enqueue_style(
				'ppcert-admin',
				PPCERT_PLUGIN_URL . 'assets/css/ppcert-admin.css',
				[],
				PPCERT_VERSION
			);

			self::register_components();
		}

		$is_dashboard = '' !== $this->dashboard_hook && $hook_suffix === $this->dashboard_hook;

		if ( ! $is_dashboard && $hook_suffix !== $this->templates_hook ) {
			return;
		}

		if ( $is_dashboard ) {
			$this->dashboard->enqueue();
			return;
		}

		if ( '' === $this->current_designer_action() ) {
			return;
		}

		$asset_file = PPCERT_PLUGIN_DIR . 'build/designer.asset.php';

		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;

		wp_enqueue_script(
			'ppcert-designer',
			PPCERT_PLUGIN_URL . 'build/designer.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( 'ppcert-designer', 'pressprimer-certificate', PPCERT_PLUGIN_DIR . 'languages' );

		// The image/signature/background pickers use the WP media modal
		// (attachment IDs only - never raw file handling).
		wp_enqueue_media();

		$fonts = PressPrimer_Certificate_Layout_Validator::get_registered_fonts();

		if ( file_exists( PPCERT_PLUGIN_DIR . 'build/style-designer.css' ) ) {
			wp_enqueue_style(
				'ppcert-designer',
				PPCERT_PLUGIN_URL . 'build/style-designer.css',
				[],
				$asset['version']
			);

			// Canvas text must render the real bundled variants - the PDF
			// uses them, and synthetic styling would break parity.
			wp_add_inline_style( 'ppcert-designer', self::build_font_face_css( $fonts ) );
		}

		// wp-scripts emits a SECOND CSS file per entry - designer.css -
		// for styles imported by components outside the entry's own
		// style.css (the shared UpsellPrompt.css). Without it those
		// components render unstyled.
		if ( file_exists( PPCERT_PLUGIN_DIR . 'build/designer.css' ) ) {
			wp_enqueue_style(
				'ppcert-designer-components',
				PPCERT_PLUGIN_URL . 'build/designer.css',
				[],
				$asset['version']
			);
		}

		// Read-only routing context; capability enforcement happens on
		// every REST route, never from request parameters.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$template_id = isset( $_GET['template_id'] ) ? absint( wp_unslash( $_GET['template_id'] ) ) : 0;

		$starters = [];

		foreach ( PressPrimer_Certificate_Template::get_starters() as $starter ) {
			$starters[] = [
				'slug'   => $starter['slug'],
				'label'  => $starter['label'],
				'layout' => $starter['layout'],
			];
		}

		// The canvas paints the PHP encoder's sample matrix - it never
		// encodes QR codes itself (one encoder, ADR-004 / parity).
		$sample_credential = 'SAMPLE000000';

		foreach ( PressPrimer_Certificate_Merge_Field_Registry::get_fields( 'designer' ) as $field_key => $field ) {
			if ( 'certificate.credential_id' === $field_key ) {
				$sample_credential = preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) $field['sample'] ) );
				break;
			}
		}

		$sample_qr = PressPrimer_Certificate_QR_Service::generate( ppcert_verification_url( $sample_credential ) );

		wp_localize_script(
			'ppcert-designer',
			'ppcert_designer_data',
			[
				'template_id'   => $template_id,
				'list_url'      => add_query_arg( 'page', 'ppcert-templates', admin_url( 'admin.php' ) ),
				'fonts'         => $fonts,
				// Image formats this server can place in PDFs (Feature
				// 2.0-010 FR-004): the image and background pickers warn
				// when a chosen attachment falls outside the list.
				'image_mimes'   => PressPrimer_Certificate_PDF_Renderer::renderable_image_mimes(),
				'element_types' => PressPrimer_Certificate_Element_Types::get_types(),
				// Appearance brand colors feed the ColorField presets.
				'appearance'    => PressPrimer_Certificate_Appearance_Service::get(),
				'fitting'       => PressPrimer_Certificate_PDF_Renderer::fitting_thresholds(),
				'sample_qr'     => is_wp_error( $sample_qr ) ? null : $sample_qr,
				'starters'      => $starters,
				// The page-size registry in menu order, with labels
				// (2.1.0; was a hand-copied A4/Letter table).
				'page_presets'  => PressPrimer_Certificate_Page_Sizes::all(),
				// Upsell touchpoints this user may see in the designer
				// (2.0, Feature 2.0-005): resolved server-side, empty
				// for non-admins and for active tiers.
				'touchpoints'   => class_exists( 'PressPrimer_Certificate_Touchpoints' )
					? PressPrimer_Certificate_Touchpoints::get_eligible_for_surface( PressPrimer_Certificate_Touchpoints::SURFACE_DESIGNER )
					: [],
			]
		);

		/**
		 * Fires after the designer bundle and its boot data are enqueued.
		 *
		 * The designer extension surface (2.0, Feature 2.0-006 addon
		 * contract): addons enqueue their designer extension bundles here
		 * with a dependency on the 'ppcert-designer' handle, so they load
		 * after the app and can use `window.ppcert_designer_api` once the
		 * `ppcert-designer-ready` event fires. See docs/architecture/HOOKS.md.
		 *
		 * @since 2.0.0
		 *
		 * @param string $handle The designer script handle ('ppcert-designer').
		 */
		do_action( 'ppcert_designer_enqueued', 'ppcert-designer' );
	}

	/**
	 * Build @font-face CSS for the registered fonts
	 *
	 * One rule per bundled variant so the canvas uses the same real
	 * bold/italic files as the PDF renderer. Values come from the
	 * validated manifest / font filter, sanitized per rule: family names
	 * via sanitize_key(), URLs via esc_url().
	 *
	 * @since 1.0.0
	 *
	 * Public and static so the settings screen reuses it - the
	 * Appearance tab's font picker and preview render each family in
	 * its real face.
	 *
	 * @param array $fonts Map of font slug => family definition.
	 * @return string CSS.
	 */
	public static function build_font_face_css( array $fonts ) {
		$variant_face = [
			'regular'     => [ 400, 'normal' ],
			'bold'        => [ 700, 'normal' ],
			'italic'      => [ 400, 'italic' ],
			'bold_italic' => [ 700, 'italic' ],
		];

		$css = '';

		foreach ( $fonts as $slug => $family ) {
			if ( empty( $family['variants'] ) || ! is_array( $family['variants'] ) ) {
				continue;
			}

			foreach ( $variant_face as $variant => $face ) {
				if ( empty( $family['variants'][ $variant ] ) ) {
					continue;
				}

				$def = $family['variants'][ $variant ];

				if ( ! empty( $def['url'] ) ) {
					// Filter-registered fonts (Educator custom fonts)
					// provide their own absolute URL.
					$url = esc_url( $def['url'] );
				} elseif ( ! empty( $def['ttf'] ) ) {
					// Bundled TTF when present, else the inflated
					// uploads cache (trimmed release ZIP).
					$resolved = PressPrimer_Certificate_Font_Cache_Service::ttf_url( $def );

					if ( '' === $resolved ) {
						continue;
					}

					$url = esc_url( $resolved );
				} else {
					continue;
				}

				$css .= sprintf(
					'@font-face{font-family:"%1$s";src:url("%2$s") format("truetype");font-weight:%3$d;font-style:%4$s;font-display:block;}',
					sanitize_key( $slug ),
					$url,
					(int) $face[0],
					'italic' === $face[1] ? 'italic' : 'normal'
				);
			}
		}

		return $css;
	}

	/**
	 * The current designer action ('new', 'edit', or '' for the list)
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	private function current_designer_action() {
		// Read-only view routing - no state changes from this parameter.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';

		return in_array( $action, [ 'new', 'edit' ], true ) ? $action : '';
	}

	/**
	 * The menu icon (inline SVG data URI, sibling pattern)
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	private static function default_menu_icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="#a7aaad">'
			. '<path d="M4 4h16a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-6.5l-1.5 3-1.5-3H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zm1 4v1.5h14V8H5zm0 3.5V13h9v-1.5H5z"/>'
			. '<path d="M15.75 14.5a3.25 3.25 0 1 1 0 6.5 3.25 3.25 0 0 1 0-6.5zm0 1.5a1.75 1.75 0 1 0 0 3.5 1.75 1.75 0 0 0 0-3.5z"/>'
			. '</svg>';

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required for the data URI in add_menu_page() (sibling pattern).
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}
}
