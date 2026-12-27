<?php
/**
 * Database schema
 *
 * Defines all database table structures for PressPrimer Certificate.
 *
 * @package PressPrimer_Certificate
 * @subpackage Database
 * @since 1.0.0
 */

// Prevent direct access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schema class
 *
 * Provides SQL definitions for all plugin database tables, exactly matching
 * docs/architecture/DATABASE.md (any deviation updates that document in the
 * same commit - 008-foundation TR-002). Uses dbDelta-compatible syntax.
 *
 * All DATETIME columns store UTC. Code writes them with
 * current_time( 'mysql', true ) - never local time (CLAUDE.md Datetime
 * Standard). The CURRENT_TIMESTAMP defaults are a safety net only; every
 * insert/update in plugin code supplies explicit UTC values.
 *
 * The issuer, credit, and event foundation tables ship in 1.0 with no UI so
 * that later features land without migrations; the email templates table
 * ships schema-only in 2.0 (Decision 005), and the approvals and uploads
 * tables ship in 2.2 for Enterprise and Educator. Do not remove or "clean
 * up" dormant tables.
 *
 * @since 1.0.0
 */
class PressPrimer_Certificate_Schema {

	/**
	 * Get the complete schema SQL
	 *
	 * Returns SQL for creating all plugin tables.
	 * Uses dbDelta-compatible syntax.
	 *
	 * @since 1.0.0
	 *
	 * @return string SQL for all table creation.
	 */
	public static function get_schema() {
		return implode( '', self::get_core_table_sql() );
	}

	/**
	 * Get the unprefixed names of all plugin tables
	 *
	 * Single source of truth for the table list. Consumed by the migrator's
	 * presence verification; keep uninstall.php's drop list in sync.
	 *
	 * @since 1.0.0
	 *
	 * @return string[] Unprefixed table names.
	 */
	public static function get_table_names() {
		return [
			'ppcert_templates',
			'ppcert_certificates',
			'ppcert_triggers',
			'ppcert_issuers',
			'ppcert_issuer_members',
			'ppcert_credit_types',
			'ppcert_credits',
			'ppcert_events',
			'ppcert_email_templates',
			'ppcert_audit',
			'ppcert_approvals',
			'ppcert_uploads',
			'ppcert_orders',
		];
	}

	/**
	 * Get the CREATE TABLE statement for every core table, keyed by table name.
	 *
	 * Single source of truth for the plugin's schema: get_schema() concatenates
	 * these statements for dbDelta().
	 *
	 * @since 1.0.0
	 *
	 * @return array<string,string> Map of full table name => CREATE TABLE SQL.
	 */
	private static function get_core_table_sql() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();

		return [
			$wpdb->prefix . 'ppcert_templates'       => self::get_templates_table( $charset_collate ),
			$wpdb->prefix . 'ppcert_certificates'    => self::get_certificates_table( $charset_collate ),
			$wpdb->prefix . 'ppcert_triggers'        => self::get_triggers_table( $charset_collate ),
			$wpdb->prefix . 'ppcert_issuers'         => self::get_issuers_table( $charset_collate ),
			$wpdb->prefix . 'ppcert_issuer_members'  => self::get_issuer_members_table( $charset_collate ),
			$wpdb->prefix . 'ppcert_credit_types'    => self::get_credit_types_table( $charset_collate ),
			$wpdb->prefix . 'ppcert_credits'         => self::get_credits_table( $charset_collate ),
			$wpdb->prefix . 'ppcert_events'          => self::get_events_table( $charset_collate ),
			$wpdb->prefix . 'ppcert_email_templates' => self::get_email_templates_table( $charset_collate ),
			$wpdb->prefix . 'ppcert_audit'           => self::get_audit_table( $charset_collate ),
			$wpdb->prefix . 'ppcert_approvals'       => self::get_approvals_table( $charset_collate ),
			$wpdb->prefix . 'ppcert_uploads'         => self::get_uploads_table( $charset_collate ),
			$wpdb->prefix . 'ppcert_orders'          => self::get_orders_table( $charset_collate ),
		];
	}

	/**
	 * Get templates table schema
	 *
	 * Certificate designs. The layout JSON is the single source of truth
	 * consumed by the designer canvas and the PDF renderer.
	 *
	 * page_size is VARCHAR since DB 2.1.0 (was ENUM('a4','letter')): the
	 * page-size registry is an open value set (Letter, Legal, A4, A3,
	 * addon presets, and Educator's gated `custom`), so new sizes need no
	 * migration (Feature 2.1-003 TR-002).
	 *
	 * @since 1.0.0
	 *
	 * @param string $charset_collate Character set and collation.
	 * @return string SQL for templates table.
	 */
	private static function get_templates_table( $charset_collate ) {
		global $wpdb;

		return "CREATE TABLE {$wpdb->prefix}ppcert_templates (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			title VARCHAR(200) NOT NULL,
			status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
			author_id BIGINT UNSIGNED NOT NULL,
			issuer_id BIGINT UNSIGNED DEFAULT NULL,
			page_size VARCHAR(32) NOT NULL DEFAULT 'a4',
			orientation ENUM('landscape','portrait') NOT NULL DEFAULT 'landscape',
			layout_schema_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			layout_json LONGTEXT NOT NULL,
			settings_json LONGTEXT DEFAULT NULL,
			is_starter TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			deleted_at DATETIME DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			KEY status (status),
			KEY author_id (author_id),
			KEY issuer_id (issuer_id)
		) $charset_collate;\n";
	}

	/**
	 * Get certificates table schema
	 *
	 * Issued certificates. Immutable after issuance except for status
	 * transitions; layout_snapshot_json + merge_data_json freeze the
	 * certificate exactly as issued.
	 *
	 * DB 2.1.0 (Feature 2.1-004 FR-001) appends credential_display (the
	 * display form of an addon-generated credential ID, snapshotted at
	 * issue; NULL for core IDs) and recipient_email (one-off certificates
	 * issued to someone without an account; NULL otherwise), plus the
	 * issued_at and issued_by indexes the bulk-action filters use. New
	 * columns go at the end so fresh and upgraded tables match.
	 *
	 * @since 1.0.0
	 *
	 * @param string $charset_collate Character set and collation.
	 * @return string SQL for certificates table.
	 */
	private static function get_certificates_table( $charset_collate ) {
		global $wpdb;

		return "CREATE TABLE {$wpdb->prefix}ppcert_certificates (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			credential_id VARCHAR(32) NOT NULL,
			template_id BIGINT UNSIGNED NOT NULL,
			issuer_id BIGINT UNSIGNED DEFAULT NULL,
			recipient_id BIGINT UNSIGNED NOT NULL,
			issued_by BIGINT UNSIGNED NOT NULL,
			source_type VARCHAR(32) NOT NULL DEFAULT 'manual',
			source_ref VARCHAR(191) DEFAULT NULL,
			status ENUM('issued','revoked','expired') NOT NULL DEFAULT 'issued',
			title VARCHAR(200) DEFAULT NULL,
			directory_visibility TINYINT(1) DEFAULT NULL,
			layout_schema_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			layout_snapshot_json LONGTEXT NOT NULL,
			merge_data_json LONGTEXT NOT NULL,
			issued_at DATETIME NOT NULL,
			expires_at DATETIME DEFAULT NULL,
			revoked_at DATETIME DEFAULT NULL,
			revoke_reason VARCHAR(191) DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			credential_display VARCHAR(40) DEFAULT NULL,
			recipient_email VARCHAR(190) DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY credential_id (credential_id),
			KEY recipient_id (recipient_id),
			KEY template_id (template_id),
			KEY issuer_id (issuer_id),
			KEY status (status),
			KEY source (source_type,source_ref),
			KEY title (title(60)),
			KEY directory_visibility (directory_visibility),
			KEY issued_at (issued_at),
			KEY issued_by (issued_by),
			KEY recipient_email (recipient_email)
		) $charset_collate;\n";
	}

	/**
	 * Get triggers table schema
	 *
	 * Maps templates to issuance events. trigger_lookup is the hot index:
	 * issuance listeners query by (trigger_type, source_ref, is_active) on
	 * every candidate event.
	 *
	 * @since 1.0.0
	 *
	 * @param string $charset_collate Character set and collation.
	 * @return string SQL for triggers table.
	 */
	private static function get_triggers_table( $charset_collate ) {
		global $wpdb;

		return "CREATE TABLE {$wpdb->prefix}ppcert_triggers (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			template_id BIGINT UNSIGNED NOT NULL,
			trigger_type VARCHAR(32) NOT NULL,
			source_ref VARCHAR(191) DEFAULT NULL,
			conditions_json LONGTEXT DEFAULT NULL,
			is_active TINYINT(1) NOT NULL DEFAULT 1,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			KEY template_id (template_id),
			KEY trigger_lookup (trigger_type,source_ref,is_active)
		) $charset_collate;\n";
	}

	/**
	 * Get issuers table schema (dormant foundation - no UI yet)
	 *
	 * DB 2.1.0 appends settings_json for the School addon's organization
	 * settings (credential ID format, program order). Free never reads
	 * it; brand_json stays branding only.
	 *
	 * @since 1.0.0
	 *
	 * @param string $charset_collate Character set and collation.
	 * @return string SQL for issuers table.
	 */
	private static function get_issuers_table( $charset_collate ) {
		global $wpdb;

		return "CREATE TABLE {$wpdb->prefix}ppcert_issuers (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			name VARCHAR(200) NOT NULL,
			slug VARCHAR(200) NOT NULL,
			description TEXT DEFAULT NULL,
			logo_id BIGINT UNSIGNED DEFAULT NULL,
			website VARCHAR(191) DEFAULT NULL,
			brand_json LONGTEXT DEFAULT NULL,
			status ENUM('active','archived') NOT NULL DEFAULT 'active',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			settings_json LONGTEXT DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY slug (slug),
			KEY status (status)
		) $charset_collate;\n";
	}

	/**
	 * Get issuer members table schema (dormant foundation - no UI yet)
	 *
	 * Issuer membership model (public identity + delegated issuance rights),
	 * not a classroom Groups model - see docs/decisions/001.
	 *
	 * @since 1.0.0
	 *
	 * @param string $charset_collate Character set and collation.
	 * @return string SQL for issuer members table.
	 */
	private static function get_issuer_members_table( $charset_collate ) {
		global $wpdb;

		return "CREATE TABLE {$wpdb->prefix}ppcert_issuer_members (
			issuer_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL,
			role ENUM('owner','issuer','signatory') NOT NULL DEFAULT 'issuer',
			added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			added_by BIGINT UNSIGNED NOT NULL,
			PRIMARY KEY  (issuer_id,user_id),
			KEY user_id (user_id),
			KEY role (role)
		) $charset_collate;\n";
	}

	/**
	 * Get credit types table schema (dormant foundation - no UI yet)
	 *
	 * @since 1.0.0
	 *
	 * @param string $charset_collate Character set and collation.
	 * @return string SQL for credit types table.
	 */
	private static function get_credit_types_table( $charset_collate ) {
		global $wpdb;

		return "CREATE TABLE {$wpdb->prefix}ppcert_credit_types (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			name VARCHAR(200) NOT NULL,
			slug VARCHAR(200) NOT NULL,
			unit_label VARCHAR(50) DEFAULT NULL,
			description TEXT DEFAULT NULL,
			status ENUM('active','archived') NOT NULL DEFAULT 'active',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY slug (slug)
		) $charset_collate;\n";
	}

	/**
	 * Get credits table schema (dormant foundation - no UI yet)
	 *
	 * The credit ledger. certificate_id is nullable so credits can one day
	 * be recorded from sources other than a certificate without a schema
	 * change.
	 *
	 * @since 1.0.0
	 *
	 * @param string $charset_collate Character set and collation.
	 * @return string SQL for credits table.
	 */
	private static function get_credits_table( $charset_collate ) {
		global $wpdb;

		return "CREATE TABLE {$wpdb->prefix}ppcert_credits (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			certificate_id BIGINT UNSIGNED DEFAULT NULL,
			user_id BIGINT UNSIGNED NOT NULL,
			credit_type_id BIGINT UNSIGNED NOT NULL,
			amount DECIMAL(8,2) NOT NULL DEFAULT 0.00,
			awarded_at DATETIME NOT NULL,
			expires_at DATETIME DEFAULT NULL,
			source_json LONGTEXT DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY user_credit (user_id,credit_type_id),
			KEY certificate_id (certificate_id),
			KEY expires_at (expires_at)
		) $charset_collate;\n";
	}

	/**
	 * Get email templates table schema (dormant foundation - Decision 005)
	 *
	 * Ships schema-only in free 2.0. The Educator addon writes the
	 * expiry-reminder subject/body as a reminder-context row and provides
	 * the manager UI for issuance-context rows mapped from certificate
	 * templates via settings_json.email_template_id. The free plugin owns
	 * the table and the resolution chain, so deactivating Educator
	 * degrades cleanly.
	 *
	 * context is VARCHAR, not ENUM, so future email kinds need no migration
	 * (recognized values: 'issuance', 'reminder').
	 *
	 * @since 2.0.0
	 *
	 * @param string $charset_collate Character set and collation.
	 * @return string SQL for email templates table.
	 */
	private static function get_email_templates_table( $charset_collate ) {
		global $wpdb;

		return "CREATE TABLE {$wpdb->prefix}ppcert_email_templates (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			uuid CHAR(36) NOT NULL,
			title VARCHAR(200) NOT NULL,
			context VARCHAR(32) NOT NULL DEFAULT 'issuance',
			subject VARCHAR(255) NOT NULL,
			body LONGTEXT NOT NULL,
			status ENUM('active','archived') NOT NULL DEFAULT 'active',
			author_id BIGINT UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			deleted_at DATETIME DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			KEY context (context),
			KEY status (status),
			KEY author_id (author_id)
		) $charset_collate;\n";
	}

	/**
	 * Get audit table schema (schema only in 2.0; Enterprise owns the behavior)
	 *
	 * Administrative actions around the credential system (template,
	 * settings, issuer, membership, font, key, and license events),
	 * dot-namespaced by event_type (object.verb). Certificate lifecycle
	 * events stay in wp_ppcert_events. Free ships the table so the
	 * Enterprise addon lands without a migration (the issuers and
	 * email-templates pattern); no free code writes to it. Privacy rule
	 * inherited: no IP addresses, user agents, or secrets in meta_json.
	 *
	 * @since 2.0.0
	 *
	 * @param string $charset_collate Charset and collation clause.
	 * @return string CREATE TABLE statement.
	 */
	private static function get_audit_table( $charset_collate ) {
		global $wpdb;

		return "CREATE TABLE {$wpdb->prefix}ppcert_audit (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_type VARCHAR(64) NOT NULL,
			object_type VARCHAR(32) NOT NULL,
			object_id BIGINT UNSIGNED DEFAULT NULL,
			actor_id BIGINT UNSIGNED DEFAULT NULL,
			meta_json LONGTEXT DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY event_type (event_type),
			KEY object (object_type, object_id),
			KEY actor_id (actor_id),
			KEY created_at (created_at)
		) $charset_collate;\n";
	}

	/**
	 * Get approvals table schema (Enterprise writes it)
	 *
	 * Awards waiting for sign-off, and the decisions made. No certificate
	 * exists until a request is approved.
	 *
	 * Two nullable unique columns apply only while a request is open and
	 * are set to NULL once it is decided: pending_key (one open request
	 * per award) and credential_id (a supplied ID stays reserved, in the
	 * stored form wp_ppcert_certificates.credential_id uses).
	 *
	 * @since 2.2.0
	 *
	 * @param string $charset_collate Character set and collation.
	 * @return string SQL for approvals table.
	 */
	private static function get_approvals_table( $charset_collate ) {
		global $wpdb;

		return "CREATE TABLE {$wpdb->prefix}ppcert_approvals (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			pending_key CHAR(64) DEFAULT NULL,
			credential_id VARCHAR(32) DEFAULT NULL,
			template_id BIGINT UNSIGNED NOT NULL,
			issuer_id BIGINT UNSIGNED DEFAULT NULL,
			recipient_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			recipient_name VARCHAR(190) DEFAULT NULL,
			recipient_email VARCHAR(190) DEFAULT NULL,
			issued_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			source_type VARCHAR(32) NOT NULL DEFAULT 'manual',
			source_ref VARCHAR(191) DEFAULT NULL,
			occurrence VARCHAR(100) DEFAULT NULL,
			issued_at DATETIME NOT NULL,
			expires_at DATETIME DEFAULT NULL,
			args_json LONGTEXT DEFAULT NULL,
			values_json LONGTEXT DEFAULT NULL,
			certificate_id BIGINT UNSIGNED DEFAULT NULL,
			decided_by BIGINT UNSIGNED DEFAULT NULL,
			decided_at DATETIME DEFAULT NULL,
			note TEXT DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY pending_key (pending_key),
			UNIQUE KEY credential_id (credential_id),
			KEY status_created (status,created_at),
			KEY recipient_template (recipient_id,template_id),
			KEY template_id (template_id),
			KEY issuer_id (issuer_id),
			KEY recipient_email (recipient_email),
			KEY certificate_id (certificate_id)
		) $charset_collate;\n";
	}

	/**
	 * Get uploads table schema (Educator writes it)
	 *
	 * Outside certificates people add to My Certificates. Kept apart from
	 * wp_ppcert_certificates so nothing can treat one as issued here.
	 * issued_on and expires_on are calendar dates with no time zone.
	 *
	 * @since 2.2.0
	 *
	 * @param string $charset_collate Character set and collation.
	 * @return string SQL for uploads table.
	 */
	private static function get_uploads_table( $charset_collate ) {
		global $wpdb;

		return "CREATE TABLE {$wpdb->prefix}ppcert_uploads (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			title VARCHAR(200) NOT NULL,
			issuer_name VARCHAR(200) NOT NULL,
			issued_on DATE NOT NULL,
			expires_on DATE DEFAULT NULL,
			link_url VARCHAR(500) DEFAULT NULL,
			file_key CHAR(64) NOT NULL,
			original_name VARCHAR(255) NOT NULL,
			mime VARCHAR(100) NOT NULL,
			file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY file_key (file_key),
			KEY user_id (user_id)
		) $charset_collate;\n";
	}

	/**
	 * Get print orders table schema (School writes it)
	 *
	 * One row per printed copy, for any printing company. The unique
	 * origin_key is what stops one request from being printed twice, so
	 * a writer inserts first and acts only if the insert worked.
	 * recipient_email is set for one-off recipients, who have no account.
	 *
	 * @since 2.2.0
	 *
	 * @param string $charset_collate Character set and collation.
	 * @return string SQL for print orders table.
	 */
	private static function get_orders_table( $charset_collate ) {
		global $wpdb;

		return "CREATE TABLE {$wpdb->prefix}ppcert_orders (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			origin VARCHAR(20) NOT NULL,
			origin_key VARCHAR(64) NOT NULL,
			certificate_id BIGINT UNSIGNED DEFAULT NULL,
			template_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			recipient_email VARCHAR(190) DEFAULT NULL,
			provider VARCHAR(20) NOT NULL,
			mode VARCHAR(20) NOT NULL DEFAULT 'test',
			product VARCHAR(100) NOT NULL DEFAULT '',
			status VARCHAR(30) NOT NULL DEFAULT 'waiting',
			status_reason VARCHAR(190) DEFAULT NULL,
			address_json LONGTEXT DEFAULT NULL,
			provider_order_id VARCHAR(100) DEFAULT NULL,
			provider_asset_id VARCHAR(100) DEFAULT NULL,
			cost DECIMAL(10,2) DEFAULT NULL,
			currency CHAR(3) DEFAULT NULL,
			tracking_json LONGTEXT DEFAULT NULL,
			attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			next_run_at DATETIME DEFAULT NULL,
			last_error TEXT DEFAULT NULL,
			created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			submitted_at DATETIME DEFAULT NULL,
			finished_at DATETIME DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY origin_key (origin_key),
			KEY status_next_run (status,next_run_at),
			KEY certificate_id (certificate_id),
			KEY template_id (template_id),
			KEY user_id (user_id),
			KEY recipient_email (recipient_email),
			KEY provider_order_id (provider_order_id),
			KEY mode_submitted (mode,submitted_at)
		) $charset_collate;\n";
	}

	/**
	 * Get events table schema
	 *
	 * Certificate lifecycle event log. Privacy rule: no raw IP addresses or
	 * user agents in meta_json; anonymous events store actor_id NULL and
	 * nothing identifying (DATABASE.md).
	 *
	 * @since 1.0.0
	 *
	 * @param string $charset_collate Character set and collation.
	 * @return string SQL for events table.
	 */
	private static function get_events_table( $charset_collate ) {
		global $wpdb;

		return "CREATE TABLE {$wpdb->prefix}ppcert_events (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			certificate_id BIGINT UNSIGNED NOT NULL,
			event_type VARCHAR(32) NOT NULL,
			actor_id BIGINT UNSIGNED DEFAULT NULL,
			meta_json LONGTEXT DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY certificate_id (certificate_id),
			KEY event_type (event_type),
			KEY created_at (created_at)
		) $charset_collate;\n";
	}
}
