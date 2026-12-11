<?php
/**
 * Manages the database schema for form funnel analytics.
 *
 * @package PRC\Platform\Block_Forms
 */

namespace PRC\Platform\Block_Forms;

/**
 * Handles creation of the daily funnel counter table.
 *
 * Each row is one bucket of a day's funnel for one form: a stage, an optional
 * page index, and an optional field name. Rows hold counts only, never raw
 * events, field values, or visitor identifiers. The table name uses
 * `$wpdb->prefix`, so each multisite site keeps its own counters.
 *
 * @package PRC\Platform\Block_Forms
 */
class Form_Analytics_Schema {
	// Schema management necessarily uses direct queries against the dedicated analytics table.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

	/**
	 * Database table name (without prefix).
	 */
	const TABLE_NAME = 'prc_form_analytics';

	/**
	 * Option key storing the synchronized analytics table schema version.
	 */
	const SCHEMA_VERSION_OPTION = 'prc_form_analytics_schema_version';

	/**
	 * Current analytics table schema version.
	 */
	const SCHEMA_VERSION = '1';

	/**
	 * Ensures the analytics table matches the current schema version.
	 *
	 * The version option alone cannot tell that the table is gone: a database
	 * sync can copy the option without the table. A failed write calls this
	 * with `$force` to run the install anyway.
	 *
	 * @param bool $force Run the install even when the version option is current.
	 */
	public function maybe_upgrade_table( $force = false ) {
		$previous = (string) get_option( self::SCHEMA_VERSION_OPTION, '' );
		if ( ! $force && self::SCHEMA_VERSION === $previous ) {
			return;
		}

		$this->create_table();

		if ( ! $this->table_exists() ) {
			return;
		}

		update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, false );
	}

	/**
	 * Returns the full table name with prefix.
	 *
	 * @return string The prefixed table name.
	 */
	public function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_NAME;
	}

	/**
	 * Checks whether the analytics table already exists.
	 *
	 * @return bool True when the table exists.
	 */
	public function table_exists() {
		global $wpdb;

		$table_name     = $this->get_table_name();
		$existing_table = $wpdb->get_var(
			$wpdb->prepare(
				'SHOW TABLES LIKE %s',
				$table_name
			)
		);

		return $existing_table === $table_name;
	}

	/**
	 * Creates (or upgrades) the analytics database table via dbDelta.
	 */
	private function create_table() {
		global $wpdb;

		$table_name      = $this->get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			form_id BIGINT UNSIGNED NOT NULL,
			day DATE NOT NULL,
			stage VARCHAR(32) NOT NULL,
			page_index SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			field_name VARCHAR(191) NOT NULL DEFAULT '',
			hits INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (form_id,day,stage,page_index,field_name),
			KEY idx_day (day)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
}
