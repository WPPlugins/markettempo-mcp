<?php
/**
 * Database tables.
 *
 * @package MarketTempo_MCP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and names the plugin's tables.
 */
class MTMCP_DB {

	/**
	 * Table name helper.
	 *
	 * @param string $name Short name: clients, codes, tokens, log.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'mtmcp_' . $name;
	}

	/** Activation. */
	public static function activate() {
		self::install();
		if ( false === get_option( MTMCP_Settings::OPTION, false ) ) {
			add_option( MTMCP_Settings::OPTION, MTMCP_Settings::defaults() );
		}
		if ( ! wp_next_scheduled( 'mtmcp_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'mtmcp_cleanup' );
		}
	}

	/** Deactivation. Tokens stay so reactivating keeps connections; uninstall removes everything. */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'mtmcp_cleanup' );
	}

	/** Create or upgrade tables when the schema version changes. */
	public static function maybe_upgrade() {
		if ( get_option( 'mtmcp_db_version' ) !== MTMCP_DB_VERSION ) {
			self::install();
		}
		add_action( 'mtmcp_cleanup', array( __CLASS__, 'cleanup' ) );
	}

	/** dbDelta the schema. */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$clients = self::table( 'clients' );
		$codes   = self::table( 'codes' );
		$tokens  = self::table( 'tokens' );
		$log     = self::table( 'log' );

		dbDelta(
			"CREATE TABLE {$clients} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			client_id varchar(255) NOT NULL,
			secret_hash varchar(64) NOT NULL DEFAULT '',
			client_name varchar(190) NOT NULL DEFAULT '',
			client_uri varchar(255) NOT NULL DEFAULT '',
			logo_uri varchar(255) NOT NULL DEFAULT '',
			redirect_uris text NOT NULL,
			auth_method varchar(40) NOT NULL DEFAULT 'none',
			source varchar(20) NOT NULL DEFAULT 'dcr',
			created_at datetime NOT NULL,
			last_used_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY client_id (client_id(191))
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$codes} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			code_hash varchar(64) NOT NULL,
			client_id varchar(255) NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			redirect_uri text NOT NULL,
			code_challenge varchar(128) NOT NULL,
			scope varchar(190) NOT NULL DEFAULT '',
			resource varchar(255) NOT NULL DEFAULT '',
			expires_at datetime NOT NULL,
			used tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY code_hash (code_hash)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$tokens} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			token_hash varchar(64) NOT NULL,
			token_type varchar(10) NOT NULL,
			family varchar(64) NOT NULL,
			client_id varchar(255) NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			scope varchar(190) NOT NULL DEFAULT '',
			resource varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			last_used_at datetime NULL,
			revoked tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY family (family),
			KEY user_id (user_id)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$log} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			client_id varchar(255) NOT NULL DEFAULT '',
			client_name varchar(190) NOT NULL DEFAULT '',
			tool varchar(80) NOT NULL,
			access varchar(10) NOT NULL DEFAULT 'read',
			status varchar(10) NOT NULL DEFAULT 'ok',
			object_type varchar(40) NOT NULL DEFAULT '',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			summary text NOT NULL,
			details longtext NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY object (object_type, object_id)
			) {$charset};"
		);

		update_option( 'mtmcp_db_version', MTMCP_DB_VERSION );
	}

	/** Daily cleanup of expired codes/tokens and old log rows. */
	public static function cleanup() {
		global $wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );
		$days = (int) MTMCP_Settings::get( 'log_days' );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table( 'codes' ) . ' WHERE expires_at < %s', $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table( 'tokens' ) . ' WHERE expires_at < %s', gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table( 'log' ) . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// Unused dynamically registered clients with no tokens after 30 days.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'DELETE FROM ' . self::table( 'clients' ) . ' WHERE created_at < %s AND client_id NOT IN ( SELECT client_id FROM ' . self::table( 'tokens' ) . ' )', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS )
			)
		);
	}
}
