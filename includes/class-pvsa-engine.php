<?php
/**
 * Health-check engine.
 *
 * Collects checks from the `pvsa_registered_checks` filter, runs each one in
 * isolation (a throwing check becomes a "fail", not a crash), times it, and
 * aggregates a worst-of verdict. The built-in generic checks are registered
 * through the SAME public filter third parties use — they are the reference
 * implementation of the extension API.
 *
 * A registered check is an array keyed by a unique id:
 *   'db_connection' => array(
 *       'label'    => 'Database connection',   // human label
 *       'group'    => 'Database',              // functional category (UI section)
 *       'tier'     => 1,                       // 1 (critical) .. 5 (informational)
 *       'callback' => 'my_callable',           // returns array{status, detail}
 *   )
 * The callback returns: array( 'status' => 'pass'|'warn'|'fail', 'detail' => '…' ).
 *
 * @package PressVitalsSiteAuditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PVSA_Engine {

	/**
	 * Hook the built-in checks onto the public registration filter.
	 */
	public function init() {
		add_filter( 'pvsa_registered_checks', array( $this, 'register_core_checks' ) );
		$this->record_web_php_version();
	}

	/**
	 * Default settings seeded on activation. Thresholds are in megabytes.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'error_log_warn_mb' => 10,
			'error_log_fail_mb' => 50,
			'autoload_warn_mb'  => 1,
			'autoload_fail_mb'  => 3,
			'alert_email'       => get_option( 'admin_email' ),
		);
	}

	/**
	 * Read a single setting, with a per-key filter override for developers.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback when unset.
	 * @return mixed
	 */
	public static function get_setting( $key, $default = null ) {
		$settings = get_option( PVSA_OPTION_SETTINGS, array() );
		$value    = ( is_array( $settings ) && isset( $settings[ $key ] ) ) ? $settings[ $key ] : $default;

		/**
		 * Filter a single PressVitals Site Auditor setting at read time.
		 *
		 * @param mixed $value The resolved value.
		 */
		return apply_filters( 'pvsa_setting_' . $key, $value );
	}

	/**
	 * Preferred display order of functional groups (most critical first).
	 *
	 * @return string[]
	 */
	public static function group_order() {
		return array(
			__( 'Availability', 'pressvitals-site-auditor' ),
			__( 'Security', 'pressvitals-site-auditor' ),
			__( 'Errors', 'pressvitals-site-auditor' ),
			__( 'Database', 'pressvitals-site-auditor' ),
			__( 'Files', 'pressvitals-site-auditor' ),
			__( 'Email', 'pressvitals-site-auditor' ),
			__( 'SEO', 'pressvitals-site-auditor' ),
			__( 'Performance', 'pressvitals-site-auditor' ),
			__( 'Environment', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Collect, normalize and sort the registered checks.
	 *
	 * @return array
	 */
	public function get_checks() {
		/**
		 * Register health checks. Add your own by returning the array with a
		 * new keyed entry. See PVSA_Engine::register_core_checks() for the shape.
		 *
		 * @param array $checks Map of check-id => definition.
		 */
		$checks = apply_filters( 'pvsa_registered_checks', array() );
		if ( ! is_array( $checks ) ) {
			$checks = array();
		}

		$valid = array();
		foreach ( $checks as $id => $def ) {
			if ( is_array( $def ) && isset( $def['callback'] ) && is_callable( $def['callback'] ) ) {
				$valid[ sanitize_key( $id ) ] = $def;
			}
		}
		ksort( $valid );

		return $valid;
	}

	/**
	 * Run every registered check and build the report.
	 *
	 * @return array
	 */
	public function run() {
		$started = microtime( true );
		$report  = array(
			'verdict'      => 'pass',
			'pass'         => 0,
			'warn'         => 0,
			'fail'         => 0,
			'generated_at' => current_time( 'mysql', true ),
			'duration_ms'  => 0,
			'checks'       => array(),
		);

		foreach ( $this->get_checks() as $id => $def ) {
			$t0     = microtime( true );
			$result = $this->run_one( $def );

			$result['id']          = $id;
			$result['label']       = isset( $def['label'] ) ? (string) $def['label'] : $id;
			$result['group']       = isset( $def['group'] ) ? (string) $def['group'] : __( 'Other', 'pressvitals-site-auditor' );
			$result['tier']        = isset( $def['tier'] ) ? (int) $def['tier'] : 3;
			$result['duration_ms'] = (int) round( ( microtime( true ) - $t0 ) * 1000 );

			$report['checks'][ $id ] = $result;
			++$report[ $result['status'] ];
		}

		$report['verdict']     = $report['fail'] > 0 ? 'fail' : ( $report['warn'] > 0 ? 'warn' : 'pass' );
		$report['duration_ms'] = (int) round( ( microtime( true ) - $started ) * 1000 );

		return $report;
	}

	/**
	 * Execute one check callback defensively.
	 *
	 * @param array $def Check definition.
	 * @return array{status:string,detail:string}
	 */
	private function run_one( array $def ) {
		try {
			$r = call_user_func( $def['callback'] );
			if ( ! is_array( $r ) || ! isset( $r['status'] ) ) {
				return array(
					'status' => 'fail',
					'detail' => __( 'Malformed check result.', 'pressvitals-site-auditor' ),
				);
			}
			$r['status'] = in_array( $r['status'], array( 'pass', 'warn', 'fail' ), true ) ? $r['status'] : 'fail';
			$r['detail'] = isset( $r['detail'] ) ? (string) $r['detail'] : '';
			return $r;
		} catch ( \Throwable $e ) {
			return array(
				'status' => 'fail',
				'detail' => __( 'Check threw an exception.', 'pressvitals-site-auditor' ),
			);
		}
	}

	// =======================================================================
	// Built-in generic checks — registered through the public filter.
	// =======================================================================

	/**
	 * Register the core checks. Core registers first; a third-party check can
	 * override one by re-using its id.
	 *
	 * @param array $checks Existing registry.
	 * @return array
	 */
	public function register_core_checks( $checks ) {
		if ( ! is_array( $checks ) ) {
			$checks = array();
		}

		$core = array(
			'db_connection'              => array(
				'label'    => __( 'Database connection', 'pressvitals-site-auditor' ),
				'group'    => __( 'Availability', 'pressvitals-site-auditor' ),
				'tier'     => 1,
				'callback' => array( $this, 'check_db_connection' ),
			),
			'https_home'                 => array(
				'label'    => __( 'Homepage over HTTPS', 'pressvitals-site-auditor' ),
				'group'    => __( 'Availability', 'pressvitals-site-auditor' ),
				'tier'     => 1,
				'callback' => array( $this, 'check_https_home' ),
			),
			'debug_display_off'          => array(
				'label'    => __( 'Error display off in production', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_debug_display_off' ),
			),
			'error_log_size'             => array(
				'label'    => __( 'Error log size', 'pressvitals-site-auditor' ),
				'group'    => __( 'Errors', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_error_log_size' ),
			),
			'php_fatal_errors_recent'    => array(
				'label'    => __( 'Recent PHP fatal errors', 'pressvitals-site-auditor' ),
				'group'    => __( 'Errors', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_php_fatal_errors_recent' ),
			),
			'autoloaded_options_size'    => array(
				'label'    => __( 'Autoloaded options size', 'pressvitals-site-auditor' ),
				'group'    => __( 'Database', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_autoloaded_options_size' ),
			),
			'disk_free'                  => array(
				'label'    => __( 'Free disk space', 'pressvitals-site-auditor' ),
				'group'    => __( 'Files', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_disk_free' ),
			),
			'uploads_writable'           => array(
				'label'    => __( 'Uploads directory writable', 'pressvitals-site-auditor' ),
				'group'    => __( 'Files', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_uploads_writable' ),
			),
			'memory_limit'               => array(
				'label'    => __( 'PHP memory limit', 'pressvitals-site-auditor' ),
				'group'    => __( 'Performance', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_memory_limit' ),
			),
			'object_cache'               => array(
				'label'    => __( 'Persistent object cache', 'pressvitals-site-auditor' ),
				'group'    => __( 'Performance', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_object_cache' ),
			),
			'php_version'                => array(
				'label'    => __( 'Supported PHP version', 'pressvitals-site-auditor' ),
				'group'    => __( 'Environment', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_php_version' ),
			),

			// --- Deep-audit probes that WordPress core's Site Health does NOT
			// perform (security posture, deliverability, TLS expiry, backups,
			// secret/file leaks, DB bloat). These are the auditor's signature. ---
			'env_file_exposed'           => array(
				'label'    => __( '.env file not web-accessible', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 1,
				'callback' => array( $this, 'check_env_file_exposed' ),
			),
			'stray_files'                => array(
				'label'    => __( 'No stray backup/diagnostic files in web root', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_stray_files' ),
			),
			'ssl_cert_expiry'            => array(
				'label'    => __( 'TLS certificate expiry', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 1,
				'callback' => array( $this, 'check_ssl_cert_expiry' ),
			),
			'security_headers'           => array(
				'label'    => __( 'Baseline security headers', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_security_headers' ),
			),
			'php_hardening'              => array(
				'label'    => __( 'PHP runtime hardening', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_php_hardening' ),
			),
			'https_forced'               => array(
				'label'    => __( 'HTTPS is forced', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_https_forced' ),
			),
			'xmlrpc_status'              => array(
				'label'    => __( 'XML-RPC exposure', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_xmlrpc_status' ),
			),
			'admin_username'             => array(
				'label'    => __( 'No default "admin" username', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_admin_username' ),
			),
			'db_overhead'                => array(
				'label'    => __( 'Database bloat', 'pressvitals-site-auditor' ),
				'group'    => __( 'Database', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_db_overhead' ),
			),
			'backup_recency'             => array(
				'label'    => __( 'Recent backup', 'pressvitals-site-auditor' ),
				'group'    => __( 'Files', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_backup_recency' ),
			),
			'email_dns'                  => array(
				'label'    => __( 'Email DNS (SPF + DMARC)', 'pressvitals-site-auditor' ),
				'group'    => __( 'Email', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_email_dns' ),
			),
			'homepage_indexable'         => array(
				'label'    => __( 'Homepage is indexable', 'pressvitals-site-auditor' ),
				'group'    => __( 'SEO', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_homepage_indexable' ),
			),
			'https_mixed_content'        => array(
				'label'    => __( 'HTTPS Mixed Content', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_https_mixed_content' ),
			),
			'rest_api_reachable'         => array(
				'label'    => __( 'REST API availability', 'pressvitals-site-auditor' ),
				'group'    => __( 'Environment', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_rest_api_reachable' ),
			),
			'env_file_on_disk'           => array(
				'label'    => __( '.env file not present/exposed on disk', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 1,
				'callback' => array( $this, 'check_env_file_on_disk' ),
			),
			'wp_config_permissions'      => array(
				'label'    => __( 'wp-config.php permissions', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 1,
				'callback' => array( $this, 'check_wp_config_permissions' ),
			),
			'core_tables_present'        => array(
				'label'    => __( 'Core database tables present', 'pressvitals-site-auditor' ),
				'group'    => __( 'Database', 'pressvitals-site-auditor' ),
				'tier'     => 1,
				'callback' => array( $this, 'check_core_tables_present' ),
			),
			'orphaned_tables'            => array(
				'label'    => __( 'Non-core database tables', 'pressvitals-site-auditor' ),
				'group'    => __( 'Database', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_orphaned_tables' ),
			),
			'core_update_available'      => array(
				'label'    => __( 'WordPress core up to date', 'pressvitals-site-auditor' ),
				'group'    => __( 'Environment', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_core_update_available' ),
			),
			'plugin_updates_pending'     => array(
				'label'    => __( 'Plugin updates', 'pressvitals-site-auditor' ),
				'group'    => __( 'Environment', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_plugin_updates_pending' ),
			),
			'user_enumeration'           => array(
				'label'    => __( 'User enumeration not exposed', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_user_enumeration_blocked' ),
			),
			'secret_keys_defined'        => array(
				'label'    => __( 'Secret keys defined', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_secret_keys_defined' ),
			),
			'file_editing_disabled'      => array(
				'label'    => __( 'File editing disabled', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_file_editing_disabled' ),
			),
			'directory_listing_off'      => array(
				'label'    => __( 'Directory listing disabled', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_directory_listing_off' ),
			),
			'force_ssl_admin'            => array(
				'label'    => __( 'Force SSL for Admin', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_force_ssl_admin' ),
			),
			'table_storage_engine'       => array(
				'label'    => __( 'Database storage engine', 'pressvitals-site-auditor' ),
				'group'    => __( 'Database', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_table_storage_engine' ),
			),
			'table_collation'            => array(
				'label'    => __( 'Database collation', 'pressvitals-site-auditor' ),
				'group'    => __( 'Database', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_table_collation' ),
			),
			'largest_tables'             => array(
				'label'    => __( 'Largest database tables', 'pressvitals-site-auditor' ),
				'group'    => __( 'Database', 'pressvitals-site-auditor' ),
				'tier'     => 5,
				'callback' => array( $this, 'check_largest_tables' ),
			),
			'db_charset_client'          => array(
				'label'    => __( 'Database client charset', 'pressvitals-site-auditor' ),
				'group'    => __( 'Database', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_db_charset_client' ),
			),
			'theme_updates_pending'      => array(
				'label'    => __( 'Theme updates', 'pressvitals-site-auditor' ),
				'group'    => __( 'Environment', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_theme_updates_pending' ),
			),
			'inactive_plugins_themes'    => array(
				'label'    => __( 'Inactive plugins and themes', 'pressvitals-site-auditor' ),
				'group'    => __( 'Environment', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_inactive_plugins_themes' ),
			),
			'cron_overdue'               => array(
				'label'    => __( 'Scheduled events (WP-Cron)', 'pressvitals-site-auditor' ),
				'group'    => __( 'Performance', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_cron_overdue' ),
			),
			'transient_api_backed'       => array(
				'label'    => __( 'API-backed transients', 'pressvitals-site-auditor' ),
				'group'    => __( 'Performance', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_transient_api_backed' ),
			),
			'expired_transients'         => array(
				'label'    => __( 'Expired transient bloat', 'pressvitals-site-auditor' ),
				'group'    => __( 'Database', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_expired_transients' ),
			),
			'php_execution_limits'       => array(
				'label'    => __( 'PHP execution limits', 'pressvitals-site-auditor' ),
				'group'    => __( 'Performance', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_php_execution_limits' ),
			),
			'db_index_health'            => array(
				'label'    => __( 'Core table index health', 'pressvitals-site-auditor' ),
				'group'    => __( 'Database', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_db_index_health' ),
			),
			'postmeta_orphans'           => array(
				'label'    => __( 'Orphaned post metadata', 'pressvitals-site-auditor' ),
				'group'    => __( 'Database', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_postmeta_orphans' ),
			),
			'debug_log_not_public'       => array(
				'label'    => __( 'debug.log not publicly exposed', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 1,
				'callback' => array( $this, 'check_debug_log_not_public' ),
			),
			'heavy_autoloaded_options'   => array(
				'label'    => __( 'Large individual autoloaded options', 'pressvitals-site-auditor' ),
				'group'    => __( 'Database', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_heavy_autoloaded_options' ),
			),
			'revision_and_trash_bloat'   => array(
				'label'    => __( 'Post revisions and trash accumulation', 'pressvitals-site-auditor' ),
				'group'    => __( 'Database', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_revision_and_trash_bloat' ),
			),
			'cron_loopback_health'       => array(
				'label'    => __( 'WP-Cron HTTP loopback spawn', 'pressvitals-site-auditor' ),
				'group'    => __( 'Performance', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_cron_loopback_health' ),
			),
			'opcache_status'             => array(
				'label'    => __( 'Zend OPcache enabled', 'pressvitals-site-auditor' ),
				'group'    => __( 'Performance', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_opcache_status' ),
			),
			'maintenance_mode_stuck'     => array(
				'label'    => __( 'Maintenance mode not stuck', 'pressvitals-site-auditor' ),
				'group'    => __( 'Availability', 'pressvitals-site-auditor' ),
				'tier'     => 1,
				'callback' => array( $this, 'check_maintenance_mode_stuck' ),
			),
			'development_mode_off'       => array(
				'label'    => __( 'Development mode off in production', 'pressvitals-site-auditor' ),
				'group'    => __( 'Performance', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_development_mode_off' ),
			),
			'env_type_production'        => array(
				'label'    => __( 'Environment type is production', 'pressvitals-site-auditor' ),
				'group'    => __( 'Environment', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_env_type_production' ),
			),
			'db_prefix_customized'       => array(
				'label'    => __( 'Custom database table prefix', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 4,
				'callback' => array( $this, 'check_db_prefix_customized' ),
			),
			'uploads_php_execution'      => array(
				'label'    => __( 'PHP execution blocked in uploads', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_uploads_php_execution' ),
			),
			'password_hashes_modern'     => array(
				'label'    => __( 'Password hashing algorithm', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_password_hashes_modern' ),
			),
			'modern_image_formats'       => array(
				'label'    => __( 'Modern image format support (WebP/AVIF)', 'pressvitals-site-auditor' ),
				'group'    => __( 'Performance', 'pressvitals-site-auditor' ),
				'tier'     => 3,
				'callback' => array( $this, 'check_modern_image_formats' ),
			),
			'core_auto_updates_enabled'  => array(
				'label'    => __( 'Core security auto-updates enabled', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_core_auto_updates_enabled' ),
			),
			'imagick_ghostscript_policy' => array(
				'label'    => __( 'ImageMagick Ghostscript policy', 'pressvitals-site-auditor' ),
				'group'    => __( 'Security', 'pressvitals-site-auditor' ),
				'tier'     => 2,
				'callback' => array( $this, 'check_imagick_ghostscript_policy' ),
			),
		);

		return array_merge( $core, $checks );
	}

	/**
	 * Database responds to a trivial query.
	 *
	 * @return array
	 */
	public function check_db_connection() {
		global $wpdb;
		// Static, parameterless liveness query; live state required (no cache).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->get_var( 'SELECT 1' );

		return ( '1' === (string) $result )
			? array(
				'status' => 'pass',
				'detail' => __( 'MySQL responds to SELECT 1.', 'pressvitals-site-auditor' ),
			)
			: array(
				'status' => 'fail',
				'detail' => __( 'MySQL did not return a row for SELECT 1.', 'pressvitals-site-auditor' ),
			);
	}

	/**
	 * Homepage is reachable over HTTPS and returns 200.
	 *
	 * @return array
	 */
	public function check_https_home() {
		$home = home_url( '/' );
		if ( 0 !== stripos( $home, 'https://' ) ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'Site address is not HTTPS.', 'pressvitals-site-auditor' ),
			);
		}

		$timeout  = (int) apply_filters( 'pvsa_http_timeout', 8 );
		$response = wp_remote_get( $home, array( 'timeout' => $timeout ) );
		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'fail',
				'detail' => __( 'Homepage request failed: ', 'pressvitals-site-auditor' ) . $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Homepage returns HTTP 200 over HTTPS.', 'pressvitals-site-auditor' ),
			);
		}

		$in_maintenance = function_exists( 'wp_is_maintenance_mode' ) ? wp_is_maintenance_mode() : false;
		if ( ! $in_maintenance && defined( 'ABSPATH' ) && file_exists( ABSPATH . '.maintenance' ) ) {
			$in_maintenance = true;
		}
		/**
		 * Filter whether the site is currently in scheduled maintenance mode.
		 *
		 * @param bool $in_maintenance Whether WordPress maintenance mode is active.
		 */
		$in_maintenance = (bool) apply_filters( 'pvsa_is_maintenance_mode', $in_maintenance );

		if ( 503 === $code && $in_maintenance ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'Homepage returned HTTP 503 — site is temporarily in scheduled maintenance mode (.maintenance file present).', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'fail',
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'Homepage returned HTTP %d.', 'pressvitals-site-auditor' ), $code ),
		);
	}

	/**
	 * Error display must be off for visitors in production.
	 *
	 * @return array
	 */
	public function check_debug_display_off() {
		$display_errors = ini_get( 'display_errors' );
		$on             = ( '1' === $display_errors || 'on' === strtolower( (string) $display_errors ) );

		return $on
			? array(
				'status' => 'warn',
				'detail' => __( 'display_errors is on — PHP errors may leak to visitors.', 'pressvitals-site-auditor' ),
			)
			: array(
				'status' => 'pass',
				'detail' => __( 'Error display is off for visitors.', 'pressvitals-site-auditor' ),
			);
	}

	/**
	 * Error-log file size versus configurable thresholds.
	 *
	 * @return array
	 */
	public function check_error_log_size() {
		$path = $this->resolve_log_path();
		if ( '' === $path ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'No readable error log found.', 'pressvitals-site-auditor' ),
			);
		}

		$bytes     = (int) filesize( $path );
		$warn      = (float) self::get_setting( 'error_log_warn_mb', 10 ) * MB_IN_BYTES;
		$fail      = (float) self::get_setting( 'error_log_fail_mb', 50 ) * MB_IN_BYTES;
		$readable  = size_format( $bytes, 2 );
		$file_name = basename( $path );

		if ( $bytes >= $fail ) {
			// translators: 1: file name, 2: human-readable size
			return array(
				'status' => 'fail',
				// translators: 1: dynamic value
				'detail' => sprintf( __( '%1$s is %2$s — rotate or truncate it.', 'pressvitals-site-auditor' ), $file_name, $readable ),
			);
		}
		if ( $bytes >= $warn ) {
			// translators: 1: file name, 2: human-readable size
			return array(
				'status' => 'warn',
				// translators: 1: dynamic value
				'detail' => sprintf( __( '%1$s is %2$s — growing.', 'pressvitals-site-auditor' ), $file_name, $readable ),
			);
		}
		// translators: 1: file name, 2: human-readable size
		return array(
			'status' => 'pass',
			// translators: 1: dynamic value
			'detail' => sprintf( __( '%1$s is %2$s.', 'pressvitals-site-auditor' ), $file_name, $readable ),
		);
	}

	/**
	 * Count recent PHP fatal/parse errors in the error log.
	 *
	 * Reads only WP-standard log locations (never user input) via the
	 * WP_Filesystem API, and skips files too large to scan safely.
	 *
	 * @return array
	 */
	public function check_php_fatal_errors_recent() {
		$path = $this->resolve_log_path();
		if ( '' === $path ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'No readable error log found.', 'pressvitals-site-auditor' ),
			);
		}

		$size = (int) filesize( $path );
		$cap  = (int) apply_filters( 'pvsa_fatal_scan_max_bytes', 10 * MB_IN_BYTES );
		if ( $size > $cap ) {
			return array(
				'status' => 'warn',
				// translators: %s: human-readable size
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'Error log too large to scan (%s); inspect it manually.', 'pressvitals-site-auditor' ), size_format( $size, 2 ) ),
			);
		}

		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! WP_Filesystem() || ! $wp_filesystem ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Filesystem API unavailable; skipped.', 'pressvitals-site-auditor' ),
			);
		}

		$contents = $wp_filesystem->get_contents( $path );
		if ( false === $contents ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Could not read error log; skipped.', 'pressvitals-site-auditor' ),
			);
		}

		$hours  = (int) apply_filters( 'pvsa_fatal_lookback_hours', 24 );
		$cutoff = time() - ( $hours * HOUR_IN_SECONDS );
		$count  = 0;

		foreach ( preg_split( '/\r\n|\r|\n/', $contents ) as $line ) {
			if ( false === stripos( $line, 'PHP Fatal' ) && false === stripos( $line, 'PHP Parse' ) ) {
				continue;
			}
			// Lines look like: [14-Jun-2026 02:32:04 UTC] PHP Fatal error: …
			if ( preg_match( '/^\[([^\]]+)\]/', $line, $m ) ) {
				$ts = strtotime( $m[1] );
				if ( $ts && $ts < $cutoff ) {
					continue;
				}
			}
			++$count;
		}

		if ( $count > 0 ) {
			return array(
				'status' => 'warn',
				'detail' => sprintf(
					// translators: 1: error count, 2: lookback hours
					_n( '%1$d PHP fatal/parse error in the last %2$d h.', '%1$d PHP fatal/parse errors in the last %2$d h.', $count, 'pressvitals-site-auditor' ),
					$count,
					$hours
				),
			);
		}
		return array(
			'status' => 'pass',
			// translators: %d: lookback hours
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'No PHP fatal/parse errors in the last %d h.', 'pressvitals-site-auditor' ), $hours ),
		);
	}

	/**
	 * Total size of autoloaded options versus configurable thresholds.
	 *
	 * @return array
	 */
	public function check_autoloaded_options_size() {
		global $wpdb;
		// Aggregate over a literal query; live state required (no cache).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$bytes = (int) $wpdb->get_var( "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto','auto-on')" );

		$warn = (float) self::get_setting( 'autoload_warn_mb', 1 ) * MB_IN_BYTES;
		$fail = (float) self::get_setting( 'autoload_fail_mb', 3 ) * MB_IN_BYTES;
		$h    = size_format( $bytes, 2 );

		if ( $bytes >= $fail ) {
			// translators: %s: human-readable size
			return array(
				'status' => 'fail',
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'Autoloaded options total %s — trim them.', 'pressvitals-site-auditor' ), $h ),
			);
		}
		if ( $bytes >= $warn ) {
			// translators: %s: human-readable size
			return array(
				'status' => 'warn',
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'Autoloaded options total %s.', 'pressvitals-site-auditor' ), $h ),
			);
		}
		// translators: %s: human-readable size
		return array(
			'status' => 'pass',
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'Autoloaded options total %s.', 'pressvitals-site-auditor' ), $h ),
		);
	}

	/**
	 * Free disk space on the WordPress volume.
	 *
	 * @return array
	 */
	public function check_disk_free() {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'disk_free_space() unavailable; skipped.', 'pressvitals-site-auditor' ),
			);
		}
		$free = @disk_free_space( ABSPATH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $free ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Could not read free disk space; skipped.', 'pressvitals-site-auditor' ),
			);
		}
		$min = (float) apply_filters( 'pvsa_disk_free_min_bytes', 512 * MB_IN_BYTES );
		if ( $free < $min ) {
			// translators: %s: human-readable size
			return array(
				'status' => 'warn',
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'Only %s free on the WordPress volume.', 'pressvitals-site-auditor' ), size_format( $free, 2 ) ),
			);
		}
		// translators: %s: human-readable size
		return array(
			'status' => 'pass',
			// translators: 1: dynamic value
			'detail' => sprintf( __( '%s free on the WordPress volume.', 'pressvitals-site-auditor' ), size_format( $free, 2 ) ),
		);
	}

	/**
	 * Uploads directory is writable.
	 *
	 * @return array
	 */
	public function check_uploads_writable() {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return array(
				'status' => 'fail',
				'detail' => (string) $uploads['error'],
			);
		}
		return wp_is_writable( $uploads['basedir'] )
			? array(
				'status' => 'pass',
				'detail' => __( 'Uploads directory is writable.', 'pressvitals-site-auditor' ),
			)
			: array(
				'status' => 'fail',
				'detail' => __( 'Uploads directory is not writable.', 'pressvitals-site-auditor' ),
			);
	}

	/**
	 * PHP memory limit is reasonable.
	 *
	 * @return array
	 */
	public function check_memory_limit() {
		$limit = ini_get( 'memory_limit' );
		$bytes = wp_convert_hr_to_bytes( (string) $limit );
		$min   = (int) apply_filters( 'pvsa_memory_min_bytes', 128 * MB_IN_BYTES );

		if ( $bytes > 0 && $bytes < $min ) {
			// translators: %s: configured memory limit
			return array(
				'status' => 'warn',
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'PHP memory_limit is %s.', 'pressvitals-site-auditor' ), $limit ),
			);
		}
		// translators: %s: configured memory limit
		return array(
			'status' => 'pass',
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'PHP memory_limit is %s.', 'pressvitals-site-auditor' ), $limit ),
		);
	}

	/**
	 * Persistent object cache is connected (set/get round-trip).
	 *
	 * @return array
	 */
	public function check_object_cache() {
		if ( ! wp_using_ext_object_cache() ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'No persistent object cache is in use.', 'pressvitals-site-auditor' ),
			);
		}
		$key   = 'pvsa_probe';
		$value = 'v' . time();
		wp_cache_set( $key, $value, 'pressvitals-site-auditor', 30 );
		$got = wp_cache_get( $key, 'pressvitals-site-auditor' );
		wp_cache_delete( $key, 'pressvitals-site-auditor' );

		return ( $got === $value )
			? array(
				'status' => 'pass',
				'detail' => __( 'Persistent object cache round-trip OK.', 'pressvitals-site-auditor' ),
			)
			: array(
				'status' => 'fail',
				'detail' => __( 'Object cache enabled but the round-trip failed.', 'pressvitals-site-auditor' ),
			);
	}

	/**
	 * Determine whether the current process is running in CLI or WP-Cron background context.
	 *
	 * @return bool
	 */
	public function is_cli_or_cron() {
		$is_background = ( 'cli' === php_sapi_name() )
			|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
			|| ( defined( 'DOING_CRON' ) && DOING_CRON );

		/**
		 * Filter whether execution is in CLI or background cron context.
		 *
		 * @param bool $is_background True if CLI or cron.
		 */
		return (bool) apply_filters( 'pvsa_is_cli_or_cron', $is_background );
	}

	/**
	 * Record web runtime PHP version in a transient when running in web context.
	 *
	 * @return void
	 */
	public function record_web_php_version() {
		if ( $this->is_cli_or_cron() ) {
			return;
		}

		$recorded = get_transient( 'pvsa_web_php_version' );
		if ( false === $recorded || PHP_VERSION !== $recorded ) {
			set_transient( 'pvsa_web_php_version', PHP_VERSION, 7 * DAY_IN_SECONDS );
		}
	}

	/**
	 * Retrieve detected Web runtime PHP version, falling back to HTTP inspection if running under CLI/Cron.
	 *
	 * @return string|false
	 */
	public function get_detected_web_php_version() {
		$web_version = get_transient( 'pvsa_web_php_version' );

		if ( empty( $web_version ) && $this->is_cli_or_cron() && function_exists( 'wp_remote_head' ) && function_exists( 'home_url' ) ) {
			$response = wp_remote_head(
				home_url( '/' ),
				array(
					'timeout'    => 3,
					'sslverify'  => false,
					'user-agent' => 'PressVitals-Auditor/' . ( defined( 'PVSA_VERSION' ) ? PVSA_VERSION : '1.0' ),
				)
			);

			if ( ! is_wp_error( $response ) ) {
				$powered_by = wp_remote_retrieve_header( $response, 'x-powered-by' );
				if ( ! empty( $powered_by ) && preg_match( '/PHP\/([0-9]+\.[0-9]+(?:\.[0-9]+)?)/i', $powered_by, $matches ) ) {
					$web_version = $matches[1];
					set_transient( 'pvsa_web_php_version', $web_version, 7 * DAY_IN_SECONDS );
				}
			}
		}

		/**
		 * Filter the detected web runtime PHP version.
		 *
		 * @param string|false $web_version Detected web PHP version or false.
		 */
		return apply_filters( 'pvsa_detected_web_php_version', $web_version ? (string) $web_version : false );
	}

	/**
	 * PHP version is within a security-supported range and patched against known critical CVEs.
	 *
	 * @return array{status:string,detail:string}
	 */
	public function check_php_version() {
		$version     = (string) apply_filters( 'pvsa_current_php_version', PHP_VERSION );
		$major_minor = implode( '.', array_slice( explode( '.', $version ), 0, 2 ) );

		// Official PHP End-Of-Life dates (YYYY-MM-DD, 4-year policy from PHP 8.1+).
		$eol_dates = array(
			'7.4' => '2022-11-28',
			'8.0' => '2023-11-26',
			'8.1' => '2025-12-31',
			'8.2' => '2026-12-31',
			'8.3' => '2027-12-31',
			'8.4' => '2028-12-31',
			'8.5' => '2029-12-31',
		);

		/**
		 * Filter the official PHP End-Of-Life dates.
		 *
		 * @param array $eol_dates Map of 'major.minor' => 'YYYY-MM-DD'.
		 */
		$eol_dates = (array) apply_filters( 'pvsa_php_eol_dates', $eol_dates );

		/**
		 * Filter the number of months before EOL to warn.
		 *
		 * @param int $months Number of months. Default 6.
		 */
		$horizon_months = (int) apply_filters( 'pvsa_php_eol_horizon_months', 6 );

		// Micro-patch security validation against active critical CVEs (e.g. PHP2Shell CVE-2026-109618 / 109619).
		$clean_version      = preg_replace( '/^([0-9]+\.[0-9]+\.[0-9]+).*/', '$1', $version );
		$default_min_secure = array(
			'8.2' => '8.2.35',
			'8.3' => '8.3.36',
			'8.4' => '8.4.27',
			'8.5' => '8.5.12',
		);

		/**
		 * Filter the minimum secure PHP patch versions per branch.
		 *
		 * @param array $min_secure Map of 'major.minor' => 'major.minor.patch'.
		 */
		$min_secure_patches = (array) apply_filters( 'pvsa_php_min_secure_versions', $this->get_min_secure_php_versions( $default_min_secure ) );

		// Differential Runtime Diagnosis (Web vs CLI/WP-Cron decoupling).
		$is_background = $this->is_cli_or_cron();
		$web_version   = $is_background ? $this->get_detected_web_php_version() : false;

		if ( $is_background && ! empty( $web_version ) && $web_version !== $version ) {
			$web_major_minor = implode( '.', array_slice( explode( '.', $web_version ), 0, 2 ) );
			$web_clean       = preg_replace( '/^([0-9]+\.[0-9]+\.[0-9]+).*/', '$1', $web_version );

			$web_is_eol = ! isset( $eol_dates[ $web_major_minor ] )
				? version_compare( $web_version, '7.4', '<' )
				: ( time() > strtotime( $eol_dates[ $web_major_minor ] ) );

			$cli_is_eol = ! isset( $eol_dates[ $major_minor ] )
				? version_compare( $version, '7.4', '<' )
				: ( time() > strtotime( $eol_dates[ $major_minor ] ) );

			$web_is_vulnerable = ( ! $web_is_eol && isset( $min_secure_patches[ $web_major_minor ] ) && version_compare( $web_clean, $min_secure_patches[ $web_major_minor ], '<' ) );
			$cli_is_vulnerable = ( ! $cli_is_eol && isset( $min_secure_patches[ $major_minor ] ) && version_compare( $clean_version, $min_secure_patches[ $major_minor ], '<' ) );

			// Case 3: Both Web and CLI runtimes are EOL.
			if ( $web_is_eol && $cli_is_eol ) {
				return array(
					'status' => 'fail',
					// translators: 1: Web PHP version, 2: CLI PHP version
					// translators: 1: dynamic value, 2: dynamic value
					'detail' => sprintf( __( 'Both Web server (PHP %1$s) and WP-Cron/CLI runtime (PHP %2$s) are end-of-life and require immediate upgrade.', 'pressvitals-site-auditor' ), $web_version, $version ),
				);
			}

			// Subcase: Web is EOL (critical web-facing exposure).
			if ( $web_is_eol ) {
				return array(
					'status' => 'fail',
					// translators: 1: Web PHP version, 2: CLI PHP version
					// translators: 1: dynamic value, 2: dynamic value
					'detail' => sprintf( __( 'Web server runs PHP %1$s which is end-of-life and vulnerable, although WP-Cron/CLI runs PHP %2$s — upgrade your web hosting PHP version immediately.', 'pressvitals-site-auditor' ), $web_version, $version ),
				);
			}

			// Case 2: Web server is supported, but CLI / WP-Cron is EOL.
			if ( ! $web_is_eol && $cli_is_eol ) {
				return array(
					'status' => 'warn',
					// translators: 1: Web PHP version, 2: CLI PHP version, 3: Recommended PHP version
					// translators: 1: dynamic value, 2: dynamic value, 3: dynamic value
					'detail' => sprintf( __( 'Web server operates on PHP %1$s (supported), but the current WP-Cron/CLI process was executed with PHP %2$s (end-of-life). Update the PHP binary path in your crontab or hosting panel to PHP %3$s.', 'pressvitals-site-auditor' ), $web_version, $version, $web_major_minor ),
				);
			}

			// Subcase: Web is secure, but CLI is vulnerable to unpatched CVE.
			if ( ! $web_is_vulnerable && $cli_is_vulnerable ) {
				$min_patch = $min_secure_patches[ $major_minor ];
				return array(
					'status' => 'warn',
					// translators: 1: Web PHP version, 2: CLI PHP version, 3: minimum secure patch
					// translators: 1: dynamic value, 2: dynamic value, 3: dynamic value
					'detail' => sprintf( __( 'Web server operates on secure PHP %1$s, but the current WP-Cron/CLI process was executed with PHP %2$s (below minimum secure patch %3$s). Update the CLI PHP binary path to match the web runtime.', 'pressvitals-site-auditor' ), $web_version, $version, $min_patch ),
				);
			}

			// Subcase: Both runtimes are supported and not vulnerable.
			if ( ! $web_is_eol && ! $cli_is_eol && ! $web_is_vulnerable && ! $cli_is_vulnerable ) {
				return array(
					'status' => 'pass',
					// translators: 1: Web PHP version, 2: CLI PHP version
					// translators: 1: dynamic value, 2: dynamic value
					'detail' => sprintf( __( 'PHP runtimes are actively supported (Web: PHP %1$s, WP-Cron/CLI: PHP %2$s).', 'pressvitals-site-auditor' ), $web_version, $version ),
				);
			}
		}

		if ( ! isset( $eol_dates[ $major_minor ] ) ) {
			if ( version_compare( $version, '7.4', '<' ) ) {
				return array(
					'status' => 'fail',
					// translators: %s: PHP version
					// translators: 1: dynamic value
					'detail' => sprintf( __( 'PHP %s is end-of-life — upgrade immediately.', 'pressvitals-site-auditor' ), $version ),
				);
			}

			return array(
				'status' => 'pass',
				// translators: %s: PHP version
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'PHP %s is actively supported.', 'pressvitals-site-auditor' ), $version ),
			);
		}

		$eol_time = strtotime( $eol_dates[ $major_minor ] );
		$now      = time();

		if ( $now > $eol_time ) {
			return array(
				'status' => 'fail',
				// translators: %s: PHP version
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'PHP %s is end-of-life and no longer receives security updates — upgrade.', 'pressvitals-site-auditor' ), $version ),
			);
		}

		if ( isset( $min_secure_patches[ $major_minor ] ) ) {
			$min_patch = $min_secure_patches[ $major_minor ];
			if ( version_compare( $clean_version, $min_patch, '<' ) ) {
				return array(
					'status' => 'fail',
					// translators: 1: current PHP version, 2: minimum secure PHP version
					// translators: 1: dynamic value, 2: dynamic value
					'detail' => sprintf( __( 'PHP %1$s is below the minimum secure patch (%2$s) and vulnerable to critical security issues (e.g. PHP2Shell RCE) — upgrade PHP immediately or verify host security backports.', 'pressvitals-site-auditor' ), $version, $min_patch ),
				);
			}
		}

		// Calculate horizon (approx 30 days per month).
		$horizon_time = $eol_time - ( $horizon_months * 30 * DAY_IN_SECONDS );
		if ( $now > $horizon_time ) {
			return array(
				'status' => 'warn',
				// translators: %s: PHP version
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'PHP %s is nearing its end-of-life date — plan an upgrade.', 'pressvitals-site-auditor' ), $version ),
			);
		}

		return array(
			'status' => 'pass',
			// translators: %s: PHP version
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'PHP %s is actively supported and up to date with critical security patches.', 'pressvitals-site-auditor' ), $version ),
		);
	}

	/**
	 * Get the minimum secure patch versions for PHP branches, checking cached security advisories.
	 *
	 * @param array $defaults Default hardcoded patch versions.
	 * @return array
	 */
	public function get_min_secure_php_versions( array $defaults ) {
		$advisories = get_transient( 'pvsa_php_security_advisories' );
		if ( is_array( $advisories ) && ! empty( $advisories['php_branches'] ) && is_array( $advisories['php_branches'] ) ) {
			return array_merge( $defaults, $advisories['php_branches'] );
		}

		// Check if bundled fallback data file exists.
		$plugin_dir = defined( 'PVSA_PLUGIN_DIR' ) ? PVSA_PLUGIN_DIR : dirname( __DIR__ ) . '/';
		$local_file = $plugin_dir . 'data/php-advisories.json';
		if ( file_exists( $local_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$raw = file_get_contents( $local_file );
			if ( false !== $raw ) {
				$parsed = json_decode( $raw, true );
				if ( is_array( $parsed ) && ! empty( $parsed['php_branches'] ) && is_array( $parsed['php_branches'] ) ) {
					return array_merge( $defaults, $parsed['php_branches'] );
				}
			}
		}

		return $defaults;
	}

	/**
	 * Fetch and cache remote PHP security advisories in the background.
	 *
	 * @return bool True if updated, false on failure or skipped.
	 */
	public function sync_security_advisories() {
		/**
		 * Filter the URL from which to fetch remote PHP security advisories.
		 *
		 * @param string $url Advisory endpoint. Default empty (uses local data/php-advisories.json).
		 */
		$feed_url = apply_filters( 'pvsa_php_security_feed_url', '' );

		if ( empty( $feed_url ) ) {
			return false;
		}

		$response = wp_remote_get(
			$feed_url,
			array(
				'timeout'    => 5,
				'user-agent' => 'PressVitalsSiteAuditor/' . ( defined( 'PVSA_VERSION' ) ? PVSA_VERSION : '1.5.2' ) . '; ' . home_url(),
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			// Cache fallback for 6 hours on error to prevent repeated remote requests.
			set_transient( 'pvsa_php_security_advisories', array( 'updated' => time() ), 6 * HOUR_IN_SECONDS );
			return false;
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( ! is_array( $data ) || empty( $data['php_branches'] ) ) {
			set_transient( 'pvsa_php_security_advisories', array( 'updated' => time() ), 6 * HOUR_IN_SECONDS );
			return false;
		}

		// Cache successful feed for 24 hours.
		set_transient( 'pvsa_php_security_advisories', $data, DAY_IN_SECONDS );
		return true;
	}

	/**
	 * Audits critical security directives in php.ini (expose_php, high-risk disable_functions
	 * such as exec/shell_exec/system, and allow_url_include).
	 *
	 * @return array{status:string,detail:string}
	 */
	public function check_php_hardening() {
		$issues = array();

		// 1. allow_url_include must be disabled (critical vulnerability vector).
		$allow_url_include = ini_get( 'allow_url_include' );
		if ( ! empty( $allow_url_include ) && 'off' !== strtolower( $allow_url_include ) && '0' !== $allow_url_include ) {
			return array(
				'status' => 'fail',
				'detail' => __( 'allow_url_include is enabled in php.ini — high risk of remote file inclusion; disable it immediately.', 'pressvitals-site-auditor' ),
			);
		}

		// 2. expose_php leaks runtime version banner in HTTP headers (X-Powered-By).
		$expose_php = ini_get( 'expose_php' );
		if ( ! empty( $expose_php ) && 'off' !== strtolower( $expose_php ) && '0' !== $expose_php ) {
			$issues[] = __( 'expose_php is enabled (leaks PHP version in HTTP headers)', 'pressvitals-site-auditor' );
		}

		// 3. High-risk system execution functions.
		$dangerous = array( 'exec', 'passthru', 'shell_exec', 'system', 'proc_open', 'popen' );
		/**
		 * Filter the list of dangerous execution functions checked by the hardening probe.
		 *
		 * @param array $dangerous List of function names.
		 */
		$dangerous = (array) apply_filters( 'pvsa_php_hardening_dangerous_functions', $dangerous );

		$disabled_raw = (string) ini_get( 'disable_functions' );
		$disabled     = array_filter( array_map( 'trim', explode( ',', strtolower( $disabled_raw ) ) ) );

		$enabled_dangerous = array();
		foreach ( $dangerous as $func ) {
			if ( function_exists( $func ) && ! in_array( strtolower( $func ), $disabled, true ) ) {
				$enabled_dangerous[] = $func;
			}
		}

		if ( count( $enabled_dangerous ) === count( $dangerous ) ) {
			$issues[] = __( 'all high-risk execution functions (exec, shell_exec, system, etc.) are unconstrained', 'pressvitals-site-auditor' );
		}

		if ( ! empty( $issues ) ) {
			return array(
				'status' => 'warn',
				// translators: %s: comma-separated list of hardening recommendations
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'PHP configuration needs hardening: %s.', 'pressvitals-site-auditor' ), implode( '; ', $issues ) ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'PHP runtime directives are hardened (expose_php is off and dangerous execution directives are restricted).', 'pressvitals-site-auditor' ),
		);
	}

	// =======================================================================
	// Deep-audit probes (not covered by WordPress core Site Health).
	// =======================================================================

	/**
	 * The .env file (if any) must not be served over HTTP.
	 *
	 * @return array
	 */
	public function check_env_file_exposed() {
		$timeout  = (int) apply_filters( 'pvsa_http_timeout', 8 );
		$response = wp_remote_get(
			home_url( '/.env?ohsa=' . time() ),
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Could not probe .env; skipped.', 'pressvitals-site-auditor' ),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, array( 401, 403, 404 ), true ) ) {
			// translators: %d: HTTP status code
			return array(
				'status' => 'pass',
				// translators: 1: dynamic value
				'detail' => sprintf( __( '.env is not served (HTTP %d).', 'pressvitals-site-auditor' ), $code ),
			);
		}
		if ( 200 === $code ) {
			$body = (string) wp_remote_retrieve_body( $response );
			if ( false !== stripos( $body, 'DB_' ) || false !== stripos( $body, 'SECRET' ) || false !== stripos( $body, 'PASSWORD' ) ) {
				return array(
					'status' => 'fail',
					'detail' => __( '.env appears publicly readable and may expose secrets — block it now.', 'pressvitals-site-auditor' ),
				);
			}
			return array(
				'status' => 'warn',
				'detail' => __( '.env returns HTTP 200 — verify it is not exposing secrets.', 'pressvitals-site-auditor' ),
			);
		}
		// translators: %d: HTTP status code
		return array(
			'status' => 'pass',
			// translators: 1: dynamic value
			'detail' => sprintf( __( '.env returns HTTP %d.', 'pressvitals-site-auditor' ), $code ),
		);
	}

	/**
	 * Scan the web-root TOP LEVEL for stray backup/diagnostic files. Pattern-
	 * matched (not a blanket listing) and never reads contents; secret-bearing
	 * backups (.env.* / wp-config.*) escalate to fail.
	 *
	 * @return array
	 */
	public function check_stray_files() {
		$root = untrailingslashit( ABSPATH );
		if ( ! is_dir( $root ) || ! is_readable( $root ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Web root not readable for scan; skipped.', 'pressvitals-site-auditor' ),
			);
		}
		$entries = scandir( $root );
		if ( ! is_array( $entries ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Web-root scan unavailable; skipped.', 'pressvitals-site-auditor' ),
			);
		}
		$safe     = array( '.env.example', '.env.sample', '.env.dist', 'wp-config-sample.php' );
		$patterns = array(
			'/^wp-config\..+\.php$/i',
			'/^\.env\..+$/i',
			'/\.(bak|old|orig|save|swp|swo|sql|tar|tgz|zip|gz|copy|tmp)$/i',
			'/^(phpinfo|info|adminer|shell|wso|c99)\.php$/i',
		);
		$hits     = array();
		foreach ( $entries as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			if ( in_array( strtolower( $name ), $safe, true ) ) {
				continue;
			}
			if ( ! is_file( $root . '/' . $name ) ) {
				continue;
			}
			foreach ( $patterns as $pattern ) {
				if ( preg_match( $pattern, $name ) ) {
					$hits[] = $name;
					break;
				}
			}
		}
		$count = count( $hits );
		if ( 0 === $count ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'No stray backup/diagnostic files in the web root.', 'pressvitals-site-auditor' ),
			);
		}
		$secret = (bool) array_filter(
			$hits,
			static function ( $name ) {
				return preg_match( '/^(\.env\.|wp-config\.)/i', $name );
			}
		);
		$sample = implode( ', ', array_slice( $hits, 0, 6 ) );
		if ( $secret ) {
			// translators: 1: count, 2: sample of file names
			return array(
				'status' => 'fail',
				// translators: 1: dynamic value
				'detail' => sprintf( __( '%1$d stray file(s) including secret-bearing backups: %2$s', 'pressvitals-site-auditor' ), $count, $sample ),
			);
		}
		// translators: 1: count, 2: sample of file names
		return array(
			'status' => 'warn',
			// translators: 1: dynamic value
			'detail' => sprintf( __( '%1$d stray file(s) in the web root: %2$s', 'pressvitals-site-auditor' ), $count, $sample ),
		);
	}

	/**
	 * TLS certificate days-to-expiry (core only checks that HTTPS works today).
	 *
	 * @return array
	 */
	public function check_ssl_cert_expiry() {
		$host   = wp_parse_url( home_url(), PHP_URL_HOST );
		$scheme = wp_parse_url( home_url(), PHP_URL_SCHEME );
		if ( 'https' !== $scheme ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Site is not using HTTPS; skipped TLS expiry check.', 'pressvitals-site-auditor' ),
			);
		}
		if ( ! $host || ! function_exists( 'stream_socket_client' ) || ! extension_loaded( 'openssl' ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'TLS inspection unavailable; skipped.', 'pressvitals-site-auditor' ),
			);
		}
		$context = stream_context_create(
			array(
				'ssl' => array(
					'capture_peer_cert' => true,
					'verify_peer'       => false,
					'verify_peer_name'  => false,
					'SNI_enabled'       => true,
					'peer_name'         => $host,
				),
			)
		);
		// Outbound TLS handshake to read the peer certificate's expiry only.
		// phpcs:ignore WordPress.WP.AlternativeFunctions
		$client = @stream_socket_client( 'ssl://' . $host . ':443', $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $context );
		if ( ! $client ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'Could not open a TLS connection to read the certificate.', 'pressvitals-site-auditor' ),
			);
		}
		$params = stream_context_get_params( $client );
		fclose( $client ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( empty( $params['options']['ssl']['peer_certificate'] ) ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'Could not capture the TLS certificate.', 'pressvitals-site-auditor' ),
			);
		}
		$cert = openssl_x509_parse( $params['options']['ssl']['peer_certificate'] );
		if ( empty( $cert['validTo_time_t'] ) ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'Could not parse the certificate expiry.', 'pressvitals-site-auditor' ),
			);
		}
		$days = (int) floor( ( (int) $cert['validTo_time_t'] - time() ) / DAY_IN_SECONDS );
		$warn = (int) apply_filters( 'pvsa_ssl_warn_days', 14 );
		$fail = (int) apply_filters( 'pvsa_ssl_fail_days', 5 );
		if ( $days < 0 ) {
			return array(
				'status' => 'fail',
				'detail' => __( 'TLS certificate has expired.', 'pressvitals-site-auditor' ),
			);
		}
		if ( $days <= $fail ) {
			// translators: %d: days
			return array(
				'status' => 'fail',
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'TLS certificate expires in %d days — renew now.', 'pressvitals-site-auditor' ), $days ),
			);
		}
		if ( $days <= $warn ) {
			// translators: %d: days
			return array(
				'status' => 'warn',
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'TLS certificate expires in %d days.', 'pressvitals-site-auditor' ), $days ),
			);
		}
		// translators: %d: days
		return array(
			'status' => 'pass',
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'TLS certificate valid for %d more days.', 'pressvitals-site-auditor' ), $days ),
		);
	}

	/**
	 * Baseline security headers present on the homepage response.
	 *
	 * @return array
	 */
	public function check_security_headers() {
		$timeout  = (int) apply_filters( 'pvsa_http_timeout', 8 );
		$response = wp_remote_get( home_url( '/?ohsa=' . time() ), array( 'timeout' => $timeout ) );
		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Could not fetch the homepage (loopback/local environment issue); skipped.', 'pressvitals-site-auditor' ),
			);
		}
		$want    = array(
			'strict-transport-security' => 'HSTS',
			'x-content-type-options'    => 'X-Content-Type-Options',
			'x-frame-options'           => 'X-Frame-Options',
			'referrer-policy'           => 'Referrer-Policy',
		);
		$missing = array();
		foreach ( $want as $header => $label ) {
			if ( ! wp_remote_retrieve_header( $response, $header ) ) {
				$missing[] = $label;
			}
		}
		if ( empty( $missing ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'All baseline security headers are present.', 'pressvitals-site-auditor' ),
			);
		}
		// translators: %s: comma-separated header names
		return array(
			'status' => 'warn',
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'Missing security headers: %s', 'pressvitals-site-auditor' ), implode( ', ', $missing ) ),
		);
	}

	/**
	 * HTTP requests are redirected to HTTPS.
	 *
	 * @return array
	 */
	public function check_https_forced() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! $host ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'No host to check.', 'pressvitals-site-auditor' ),
			);
		}
		if ( 0 !== stripos( (string) home_url(), 'https://' ) ) {
			return array(
				'status' => 'fail',
				'detail' => __( 'Site address is not HTTPS.', 'pressvitals-site-auditor' ),
			);
		}
		$timeout  = (int) apply_filters( 'pvsa_http_timeout', 8 );
		$response = wp_remote_get(
			'http://' . $host . '/?ohsa=' . time(),
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Site is HTTPS; the HTTP probe was inconclusive.', 'pressvitals-site-auditor' ),
			);
		}
		$code     = (int) wp_remote_retrieve_response_code( $response );
		$location = (string) wp_remote_retrieve_header( $response, 'location' );
		if ( in_array( $code, array( 301, 302, 307, 308 ), true ) && 0 === stripos( $location, 'https://' ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'HTTP requests redirect to HTTPS.', 'pressvitals-site-auditor' ),
			);
		}
		if ( 200 === $code ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'HTTP serves 200 without redirecting to HTTPS.', 'pressvitals-site-auditor' ),
			);
		}
		// translators: %d: HTTP status code
		return array(
			'status' => 'pass',
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'HTTP returns %d (no plain-HTTP content).', 'pressvitals-site-auditor' ), $code ),
		);
	}

	/**
	 * Whether xmlrpc.php is an open attack surface.
	 *
	 * @return array
	 */
	public function check_xmlrpc_status() {
		$timeout  = (int) apply_filters( 'pvsa_http_timeout', 8 );
		$response = wp_remote_get(
			home_url( '/xmlrpc.php' ),
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'xmlrpc.php probe inconclusive.', 'pressvitals-site-auditor' ),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( in_array( $code, array( 401, 403, 404 ), true ) ) {
			// translators: %d: HTTP status code
			return array(
				'status' => 'pass',
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'xmlrpc.php is blocked (HTTP %d).', 'pressvitals-site-auditor' ), $code ),
			);
		}
		if ( 405 === $code || false !== stripos( $body, 'XML-RPC server accepts POST' ) ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'xmlrpc.php is enabled — an attack surface for brute-force amplification and batched pingback DoS; disable or block it if unused.', 'pressvitals-site-auditor' ),
			);
		}
		// translators: %d: HTTP status code
		return array(
			'status' => 'pass',
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'xmlrpc.php returns HTTP %d.', 'pressvitals-site-auditor' ), $code ),
		);
	}

	/**
	 * No user literally named "admin" (the top brute-force target).
	 *
	 * @return array
	 */
	public function check_admin_username() {
		$user = get_user_by( 'login', 'admin' );
		if ( ! $user ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'No user with the login "admin".', 'pressvitals-site-auditor' ),
			);
		}
		return array(
			'status' => 'warn',
			'detail' => __( 'A user named "admin" exists — a top brute-force target; rename it.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Database bloat: expired transients, post revisions, spam/trash comments.
	 *
	 * @return array
	 */
	public function check_db_overhead() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$expired = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d",
				$wpdb->esc_like( '_transient_timeout_' ) . '%',
				time()
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$revisions = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$spam = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved IN ('spam','trash')" );

		$issues = array();
		if ( $expired > (int) apply_filters( 'pvsa_max_expired_transients', 200 ) ) {
			// translators: %d: count
			// translators: 1: dynamic value
			$issues[] = sprintf( __( '%d expired transients', 'pressvitals-site-auditor' ), $expired );
		}
		if ( $revisions > (int) apply_filters( 'pvsa_max_revisions', 500 ) ) {
			// translators: %d: count
			// translators: 1: dynamic value
			$issues[] = sprintf( __( '%d post revisions', 'pressvitals-site-auditor' ), $revisions );
		}
		if ( $spam > (int) apply_filters( 'pvsa_max_spam_comments', 500 ) ) {
			// translators: %d: count
			// translators: 1: dynamic value
			$issues[] = sprintf( __( '%d spam/trash comments', 'pressvitals-site-auditor' ), $spam );
		}
		if ( empty( $issues ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Database is tidy.', 'pressvitals-site-auditor' ),
			);
		}
		// translators: %s: comma-separated list of issues
		return array(
			'status' => 'warn',
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'Cleanup recommended: %s.', 'pressvitals-site-auditor' ), implode( ', ', $issues ) ),
		);
	}

	/**
	 * A recent backup exists. Backup-agnostic: UpdraftPlus is read directly, but
	 * ANY backup plugin or host integration can report its last successful backup
	 * via the `pvsa_last_backup_timestamp` filter, so this works the same with or
	 * without UpdraftPlus (or with host-level / off-site backups).
	 *
	 * @return array
	 */
	public function check_backup_recency() {
		$last_ts = 0;

		// Built-in provider: UpdraftPlus stores its own last-backup option.
		$ud = get_option( 'updraft_last_backup' );
		if ( is_array( $ud ) && ! empty( $ud['backup_time'] ) ) {
			$last_ts = (int) $ud['backup_time'];
		}

		/**
		 * Filter the UNIX timestamp of the last successful backup. Return 0/false
		 * if unknown. Lets any backup plugin, host, or off-site service report in
		 * so PressVitals stays backup-agnostic.
		 *
		 * @param int $last_ts Last-backup UNIX timestamp (0 if none detected yet).
		 */
		$last_ts = (int) apply_filters( 'pvsa_last_backup_timestamp', $last_ts );

		if ( $last_ts > 0 ) {
			$age_days = (int) floor( ( time() - $last_ts ) / DAY_IN_SECONDS );
			$warn     = (int) apply_filters( 'pvsa_backup_warn_days', 7 );
			$fail     = (int) apply_filters( 'pvsa_backup_fail_days', 14 );
			if ( $age_days > $fail ) {
				// translators: %d: days
				return array(
					'status' => 'fail',
					// translators: 1: dynamic value
					'detail' => sprintf( __( 'Last backup was %d days ago.', 'pressvitals-site-auditor' ), $age_days ),
				);
			}
			if ( $age_days > $warn ) {
				// translators: %d: days
				return array(
					'status' => 'warn',
					// translators: 1: dynamic value
					'detail' => sprintf( __( 'Last backup was %d days ago.', 'pressvitals-site-auditor' ), $age_days ),
				);
			}
			// translators: %d: days
			return array(
				'status' => 'pass',
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'Last backup was %d days ago.', 'pressvitals-site-auditor' ), $age_days ),
			);
		}

		// No timestamp known — is a recognised backup plugin at least active?
		/**
		 * Filter the list of backup-plugin basenames recognised by presence
		 * (plugin_file path relative to the plugins dir).
		 *
		 * @param string[] $plugins Known backup-plugin basenames.
		 */
		$known = (array) apply_filters(
			'pvsa_backup_plugins',
			array(
				'updraftplus/updraftplus.php',
				'backwpup/backwpup.php',
				'backwpup-pro/backwpup.php',
				'duplicator/duplicator.php',
				'duplicator-pro/duplicator-pro.php',
				'backupbuddy/backupbuddy.php',
				'wp-time-capsule/wp-time-capsule.php',
				'blogvault-real-time-backup/blogvault.php',
				'backupwordpress/backupwordpress.php',
				'wpvivid-backuprestore/wpvivid-backuprestore.php',
				'jetpack/jetpack.php',
			)
		);

		// Cover both single-site and network-activated plugins (multisite-safe).
		$active  = (array) get_option( 'active_plugins', array() );
		$network = array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) );
		$active  = array_merge( $active, $network );

		foreach ( $known as $plugin ) {
			if ( in_array( $plugin, $active, true ) ) {
				return array(
					'status' => 'warn',
					'detail' => __( 'A backup plugin is active but no recent backup time could be read — verify its schedule, or report it via the pvsa_last_backup_timestamp filter.', 'pressvitals-site-auditor' ),
				);
			}
		}
		return array(
			'status' => 'warn',
			'detail' => __( 'No backup plugin detected — automated backups may not be configured (host-level backups can be reported via the pvsa_last_backup_timestamp filter).', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Sending domain has SPF + DMARC TXT records (DKIM is selector-specific).
	 *
	 * @return array
	 */
	public function check_email_dns() {
		if ( ! function_exists( 'dns_get_record' ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'DNS lookups unavailable; skipped.', 'pressvitals-site-auditor' ),
			);
		}
		$domain = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$domain = preg_replace( '/^www\./i', '', $domain );
		/** Filter the domain whose SPF/DMARC records are checked. */
		$domain = (string) apply_filters( 'pvsa_sending_domain', $domain );
		if ( '' === $domain ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'No sending domain to check.', 'pressvitals-site-auditor' ),
			);
		}

		$missing = array();
		$txt     = @dns_get_record( $domain, DNS_TXT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$has_spf = false;
		if ( is_array( $txt ) ) {
			foreach ( $txt as $record ) {
				if ( ! empty( $record['txt'] ) && 0 === stripos( $record['txt'], 'v=spf1' ) ) {
					$has_spf = true;
					break;
				}
			}
		}
		if ( ! $has_spf ) {
			$missing[] = 'SPF';
		}
		$dmarc     = @dns_get_record( '_dmarc.' . $domain, DNS_TXT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$has_dmarc = false;
		if ( is_array( $dmarc ) ) {
			foreach ( $dmarc as $record ) {
				if ( ! empty( $record['txt'] ) && false !== stripos( $record['txt'], 'v=DMARC1' ) ) {
					$has_dmarc = true;
					break;
				}
			}
		}
		if ( ! $has_dmarc ) {
			$missing[] = 'DMARC';
		}
		if ( empty( $missing ) ) {
			// translators: %s: domain
			return array(
				'status' => 'pass',
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'SPF and DMARC present for %s.', 'pressvitals-site-auditor' ), $domain ),
			);
		}
		// translators: 1: missing records, 2: domain
		return array(
			'status' => 'warn',
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'Missing %1$s for %2$s — email may be marked as spam.', 'pressvitals-site-auditor' ), implode( ' + ', $missing ), $domain ),
		);
	}

	/**
	 * The front page is actually indexable (not noindex, search visibility on).
	 *
	 * @return array
	 */
	public function check_homepage_indexable() {
		if ( '1' !== (string) get_option( 'blog_public' ) ) {
			return array(
				'status' => 'fail',
				'detail' => __( 'Search engine visibility is OFF — the whole site is set to noindex.', 'pressvitals-site-auditor' ),
			);
		}
		$timeout  = (int) apply_filters( 'pvsa_http_timeout', 8 );
		$response = wp_remote_get(
			home_url( '/?ohsa=' . time() ),
			array(
				'timeout'     => $timeout,
				'redirection' => 2,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'Could not fetch the homepage to verify indexability.', 'pressvitals-site-auditor' ),
			);
		}
		$body = (string) wp_remote_retrieve_body( $response );
		if ( preg_match( '/<meta[^>]+name=["\']robots["\'][^>]+content=["\']([^"\']*)["\']/i', $body, $m ) && false !== stripos( $m[1], 'noindex' ) ) {
			return array(
				'status' => 'fail',
				'detail' => __( 'The homepage emits a noindex robots meta tag.', 'pressvitals-site-auditor' ),
			);
		}
		$x_robots = (string) wp_remote_retrieve_header( $response, 'x-robots-tag' );
		if ( $x_robots && false !== stripos( $x_robots, 'noindex' ) ) {
			return array(
				'status' => 'fail',
				'detail' => __( 'The homepage sends a noindex X-Robots-Tag header.', 'pressvitals-site-auditor' ),
			);
		}
		return array(
			'status' => 'pass',
			'detail' => __( 'Homepage is indexable.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Detect active plugin table prefixes from common ecosystem plugins.
	 *
	 * @return string[] Unprefixed table prefixes (e.g. 'actionscheduler_', 'hp_').
	 */
	public function get_active_plugin_table_prefixes() {
		$prefixes = array();

		// Action Scheduler (WooCommerce, HivePress, WPForms, etc.).
		if ( class_exists( 'ActionScheduler' ) || did_action( 'action_scheduler_init' ) ) {
			$prefixes[] = 'actionscheduler_';
		}

		// WooCommerce.
		if ( class_exists( 'WooCommerce' ) ) {
			$prefixes[] = 'woocommerce_';
			$prefixes[] = 'wc_';
		}

		// HivePress marketplace.
		if ( class_exists( 'HivePress' ) ) {
			$prefixes[] = 'hp_';
		}

		// Yoast SEO.
		if ( defined( 'WPSEO_VERSION' ) ) {
			$prefixes[] = 'yoast_';
		}

		// Rank Math SEO.
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			$prefixes[] = 'rank_math_';
		}

		// Wordfence Security.
		if ( defined( 'WORDFENCE_VERSION' ) ) {
			$prefixes[] = 'wf';
		}

		// Redirection.
		if ( defined( 'REDIRECTION_VERSION' ) ) {
			$prefixes[] = 'redirection_';
		}

		// WPForms.
		if ( function_exists( 'wpforms' ) ) {
			$prefixes[] = 'wpforms_';
		}

		// Elementor.
		if ( defined( 'ELEMENTOR_VERSION' ) ) {
			$prefixes[] = 'e_';
		}

		/**
		 * Filter table prefixes belonging to active plugins or known application schemas.
		 *
		 * @param string[] $prefixes Prefixes without the $wpdb->prefix (e.g., 'hp_', 'myplugin_').
		 */
		return (array) apply_filters( 'pvsa_known_table_prefixes', array_unique( $prefixes ) );
	}

	/**
	 * Check for orphaned or unexpected database tables sharing the site prefix.
	 * Low-noise: informational (pass) up to a filterable threshold; excludes
	 * other-blog tables on multisite, active plugin schemas, and anything allow-listed via
	 * `pvsa_known_tables` or `pvsa_known_table_prefixes`.
	 *
	 * @return array
	 */
	public function check_orphaned_tables() {
		global $wpdb;

		$prefix = $wpdb->prefix;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$all = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
		if ( empty( $all ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'No tables found for this prefix; skipped.', 'pressvitals-site-auditor' ),
			);
		}

		$expected = array(
			$wpdb->posts,
			$wpdb->postmeta,
			$wpdb->options,
			$wpdb->users,
			$wpdb->usermeta,
			$wpdb->terms,
			$wpdb->term_taxonomy,
			$wpdb->term_relationships,
			$wpdb->termmeta,
			$wpdb->comments,
			$wpdb->commentmeta,
		);
		if ( is_multisite() ) {
			foreach ( array( 'blogs', 'blogmeta', 'signups', 'site', 'sitemeta', 'registration_log' ) as $prop ) {
				if ( ! empty( $wpdb->$prop ) ) {
					$expected[] = $wpdb->$prop;
				}
			}
		}

		/**
		 * Filter full or partial table names/patterns to treat as expected (e.g. active-plugin tables).
		 * Supports full names, base names without prefix, or wildcard patterns (e.g. 'hp_*').
		 *
		 * @param string[] $known Full or wildcard table names to exclude from the orphan list.
		 */
		$custom_known   = (array) apply_filters( 'pvsa_known_tables', array() );
		$known_prefixes = $this->get_active_plugin_table_prefixes();

		$orphans = array();
		foreach ( $all as $table ) {
			if ( in_array( $table, $expected, true ) ) {
				continue;
			}
			// On multisite, skip other blogs' tables (prefix + digits + "_").
			if ( is_multisite() && preg_match( '/^' . preg_quote( $prefix, '/' ) . '\d+_/', $table ) ) {
				continue;
			}

			$table_base = substr( $table, strlen( $prefix ) );

			// Check against custom allow-list (exact or wildcard pattern).
			$is_matched = false;
			foreach ( $custom_known as $pattern ) {
				if ( ! is_string( $pattern ) || '' === $pattern ) {
					continue;
				}
				if ( $table === $pattern || $table_base === $pattern ) {
					$is_matched = true;
					break;
				}
				if ( false !== strpos( $pattern, '*' ) ) {
					$regex = '/^' . str_replace( '\*', '.*', preg_quote( $pattern, '/' ) ) . '$/i';
					if ( preg_match( $regex, $table ) || preg_match( $regex, $table_base ) ) {
						$is_matched = true;
						break;
					}
				}
			}
			if ( $is_matched ) {
				continue;
			}

			// Check against active plugin table prefixes.
			foreach ( $known_prefixes as $kp ) {
				if ( is_string( $kp ) && '' !== $kp && 0 === strpos( $table_base, $kp ) ) {
					$is_matched = true;
					break;
				}
			}
			if ( $is_matched ) {
				continue;
			}

			$orphans[] = $table;
		}

		$count = count( $orphans );
		if ( 0 === $count ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'No non-core tables for this prefix.', 'pressvitals-site-auditor' ),
			);
		}

		$sample    = implode( ', ', array_slice( $orphans, 0, 8 ) );
		$threshold = (int) apply_filters( 'pvsa_orphan_tables_warn', 40 );
		if ( $count > $threshold ) {
			// translators: 1: count, 2: sample table names
			return array(
				'status' => 'warn',
				// translators: 1: dynamic value
				'detail' => sprintf( __( '%1$d non-core tables (sample: %2$s) — review for leftovers from removed plugins; allow-list expected ones via the pvsa_known_tables or pvsa_known_table_prefixes filters.', 'pressvitals-site-auditor' ), $count, $sample ),
			);
		}
		// translators: 1: count, 2: sample table names
		return array(
			'status' => 'pass',
			// translators: 1: dynamic value
			'detail' => sprintf( __( '%1$d non-core tables present (likely active plugins): %2$s', 'pressvitals-site-auditor' ), $count, $sample ),
		);
	}

	/**
	 * WordPress core has no pending update. A same-branch (maintenance/security)
	 * update is a fail; a feature (major) update is a warn.
	 *
	 * @return array
	 */
	public function check_core_update_available() {
		if ( ! function_exists( 'get_core_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}

		/**
		 * Filter the detected WordPress core version (useful for testing).
		 *
		 * @param string $version Current WordPress version.
		 */
		$current       = (string) apply_filters( 'pvsa_current_wp_version', get_bloginfo( 'version' ) );
		$current_clean = preg_replace( '/-.*$/', '', $current );
		$cur_parts     = explode( '.', $current_clean );
		$cur_branch    = implode( '.', array_slice( $cur_parts, 0, 2 ) );

		$updates = function_exists( 'get_core_updates' ) ? get_core_updates() : false;
		$offer   = null;
		if ( ! empty( $updates ) && is_array( $updates ) ) {
			foreach ( $updates as $update ) {
				if ( isset( $update->response ) && 'upgrade' === $update->response ) {
					$offer = $update;
					break;
				}
			}
		}

		if ( null !== $offer ) {
			$offered = '';
			if ( isset( $offer->current ) ) {
				$offered = (string) $offer->current;
			} elseif ( isset( $offer->version ) ) {
				$offered = (string) $offer->version;
			}

			$offered_clean = (string) preg_replace( '/[-+].*$/', '', $offered );
			$off_branch    = '' !== $offered_clean ? implode( '.', array_slice( explode( '.', $offered_clean ), 0, 2 ) ) : '';

			if ( '' !== $offered && $cur_branch === $off_branch ) {
				return array(
					'status' => 'fail',
					/* translators: 1: current WordPress version, 2: offered WordPress version */
					'detail' => sprintf( __( 'A WordPress maintenance/security update is available (%1$s → %2$s) — apply it promptly.', 'pressvitals-site-auditor' ), $current, $offered ),
				);
			}
			return array(
				'status' => 'warn',
				/* translators: 1: current WordPress version, 2: offered WordPress version */
				'detail' => sprintf( __( 'A WordPress feature update is available (%1$s → %2$s).', 'pressvitals-site-auditor' ), $current, '' !== $offered ? $offered : __( 'newer', 'pressvitals-site-auditor' ) ),
			);
		}

		/**
		 * Minimum known security-patched WordPress versions per maintained branch.
		 *
		 * Ensures unpatched point releases (e.g. 7.1.4 missing the 7.1.5 security fixes)
		 * are flagged even if the WordPress update transient has not refreshed yet.
		 *
		 * @param array<string,string> $versions Map of branch (X.Y) => minimum secure version.
		 */
		$min_secure = apply_filters(
			'pvsa_wp_core_min_secure_versions',
			array(
				'6.8' => '6.8.12',
				'6.9' => '6.9.12',
				'7.0' => '7.0.9',
				'7.1' => '7.1.5',
			)
		);

		if ( is_array( $min_secure ) && isset( $min_secure[ $cur_branch ] ) && version_compare( $current_clean, $min_secure[ $cur_branch ], '<' ) ) {
			return array(
				'status' => 'fail',
				/* translators: 1: current WordPress version, 2: minimum secure version */
				'detail' => sprintf( __( 'WordPress %1$s is missing critical security patches — update immediately to %2$s or later.', 'pressvitals-site-auditor' ), $current, $min_secure[ $cur_branch ] ),
			);
		}

		// Offline / unpopulated update cache fallback: flag outdated or legacy branches.
		if ( empty( $updates ) || ! is_array( $updates ) ) {
			$latest_stable  = (string) apply_filters( 'pvsa_wp_latest_stable_version', '7.1.5' );
			$latest_branch  = implode( '.', array_slice( explode( '.', $latest_stable ), 0, 2 ) );
			$min_maintained = (string) apply_filters( 'pvsa_wp_min_maintained_branch', '6.8' );

			if ( version_compare( $cur_branch, $min_maintained, '<' ) ) {
				return array(
					'status' => 'fail',
					/* translators: 1: current WordPress version, 2: latest stable WordPress version */
					'detail' => sprintf( __( 'WordPress %1$s is on an outdated legacy branch — update to %2$s.', 'pressvitals-site-auditor' ), $current, $latest_stable ),
				);
			}

			if ( version_compare( $cur_branch, $latest_branch, '<' ) ) {
				return array(
					'status' => 'warn',
					/* translators: 1: current WordPress version, 2: latest stable WordPress version */
					'detail' => sprintf( __( 'WordPress %1$s is behind the latest stable release (%2$s) — plan an update.', 'pressvitals-site-auditor' ), $current, $latest_stable ),
				);
			}

			return array(
				'status' => 'pass',
				'detail' => __( 'WordPress core is up to date (or no update data yet).', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'WordPress core is up to date.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Count of plugins with a pending update (read-only; reads the update cache).
	 *
	 * @return array
	 */
	public function check_plugin_updates_pending() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! function_exists( 'get_plugin_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		$updates = function_exists( 'get_plugin_updates' ) ? get_plugin_updates() : array();
		$count   = is_array( $updates ) ? count( $updates ) : 0;

		if ( 0 === $count ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'All plugins are up to date.', 'pressvitals-site-auditor' ),
			);
		}
		return array(
			'status' => 'warn',
			// translators: %d: number of plugins
			// translators: 1: dynamic value
			'detail' => sprintf( _n( '%d plugin update is pending.', '%d plugin updates are pending.', $count, 'pressvitals-site-auditor' ), $count ),
		);
	}

	/**
	 * User enumeration is not trivially exposed via `?author=N` redirects or the
	 * anonymous REST users endpoint.
	 *
	 * @return array
	 */
	public function check_user_enumeration_blocked() {
		$timeout = (int) apply_filters( 'pvsa_http_timeout', 8 );
		$issues  = array();

		$author = wp_remote_get(
			home_url( '/?author=1' ),
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
			)
		);
		if ( ! is_wp_error( $author ) ) {
			$code     = (int) wp_remote_retrieve_response_code( $author );
			$location = (string) wp_remote_retrieve_header( $author, 'location' );
			if ( in_array( $code, array( 301, 302 ), true ) && false !== stripos( $location, '/author/' ) ) {
				$issues[] = __( '?author=N reveals usernames', 'pressvitals-site-auditor' );
			}
		}

		$rest = wp_remote_get( rest_url( 'wp/v2/users' ), array( 'timeout' => $timeout ) );
		if ( ! is_wp_error( $rest ) && 200 === (int) wp_remote_retrieve_response_code( $rest ) ) {
			$body = json_decode( (string) wp_remote_retrieve_body( $rest ), true );
			if ( is_array( $body ) && ! empty( $body ) && isset( $body[0]['slug'] ) ) {
				$issues[] = __( 'the REST users endpoint lists accounts', 'pressvitals-site-auditor' );
			}
		}

		if ( empty( $issues ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'User enumeration is not trivially exposed.', 'pressvitals-site-auditor' ),
			);
		}
		// translators: %s: semicolon-separated list of exposure vectors
		return array(
			'status' => 'warn',
			// translators: %s: list of enumeration issues found
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'User enumeration possible: %s.', 'pressvitals-site-auditor' ), implode( '; ', $issues ) ),
		);
	}

	/**
	 * A .env file on disk must not exist in a web-served/readable location. This
	 * complements check_env_file_exposed() (which probes over HTTP) by catching
	 * the file directly — useful in CLI/headless contexts.
	 *
	 * @return array
	 */
	public function check_env_file_on_disk() {
		// Fixed candidate paths only (no user input): web root + one level up.
		$candidates = array(
			ABSPATH . '.env',
			trailingslashit( dirname( untrailingslashit( ABSPATH ) ) ) . '.env',
		);

		$found = array();
		foreach ( array_unique( $candidates ) as $path ) {
			if ( is_file( $path ) ) {
				$found[] = $path;
			}
		}

		if ( empty( $found ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'No .env file found on disk.', 'pressvitals-site-auditor' ),
			);
		}

		foreach ( $found as $path ) {
			$perms = fileperms( $path );
			if ( false !== $perms && ( $perms & 0004 ) ) { // others-read bit.
				return array(
					'status' => 'fail',
					'detail' => __( 'A .env file exists and is world-readable — set it to 0600/0640 and keep it out of the web root.', 'pressvitals-site-auditor' ),
				);
			}
		}

		return array(
			'status' => 'warn',
			'detail' => __( 'A .env file exists on disk — ensure it is outside the web root and not served (see the .env HTTP probe).', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * wp-config.php must not be world-readable.
	 *
	 * @return array
	 */
	public function check_wp_config_permissions() {
		$path = ABSPATH . 'wp-config.php';
		if ( ! is_file( $path ) ) {
			// WordPress also supports wp-config.php one directory above ABSPATH.
			$alt  = trailingslashit( dirname( untrailingslashit( ABSPATH ) ) ) . 'wp-config.php';
			$path = is_file( $alt ) ? $alt : '';
		}
		if ( '' === $path ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'wp-config.php not found in a standard location; skipped.', 'pressvitals-site-auditor' ),
			);
		}

		$perms = fileperms( $path );
		if ( false === $perms ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Could not read wp-config.php permissions; skipped.', 'pressvitals-site-auditor' ),
			);
		}
		$mode = $perms & 0777;

		if ( $mode & 0004 ) { // others-read bit.
			return array(
				'status' => 'fail',
				// translators: %o: octal file mode
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'wp-config.php is world-readable (%o) — set 0640 or 0600.', 'pressvitals-site-auditor' ), $mode ),
			);
		}

		// translators: %o: octal file mode
		return array(
			'status' => 'pass',
			// translators: %o: file permissions
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'wp-config.php permissions are restrictive (%o).', 'pressvitals-site-auditor' ), $mode ),
		);
	}

	/**
	 * Every base WordPress table exists (plus the network tables on multisite).
	 *
	 * @return array
	 */
	public function check_core_tables_present() {
		global $wpdb;

		$expected = array(
			$wpdb->posts,
			$wpdb->postmeta,
			$wpdb->options,
			$wpdb->users,
			$wpdb->usermeta,
			$wpdb->terms,
			$wpdb->term_taxonomy,
			$wpdb->term_relationships,
			$wpdb->termmeta,
			$wpdb->comments,
			$wpdb->commentmeta,
		);

		if ( is_multisite() ) {
			foreach ( array( 'blogs', 'blogmeta', 'signups', 'site', 'sitemeta', 'registration_log' ) as $prop ) {
				if ( ! empty( $wpdb->$prop ) ) {
					$expected[] = $wpdb->$prop;
				}
			}
		}

		$missing = array();
		foreach ( array_unique( $expected ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( $found !== $table ) {
				$missing[] = $table;
			}
		}

		if ( empty( $missing ) ) {
			// translators: %d: number of tables
			return array(
				'status' => 'pass',
				// translators: %d: number of core tables
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'All %d core database tables are present.', 'pressvitals-site-auditor' ), count( $expected ) ),
			);
		}

		// translators: %s: comma-separated table names
		return array(
			'status' => 'fail',
			// translators: %s: list of missing core tables
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'Missing core database tables: %s', 'pressvitals-site-auditor' ), implode( ', ', $missing ) ),
		);
	}

	/**
	 * Resolve the largest readable error log from WP-standard locations only.
	 *
	 * No user input ever reaches the filesystem functions — the candidate list
	 * is fixed/server-derived (strict control for PCP).
	 *
	 * @return string Absolute path, or '' when none found.
	 */
	private function resolve_log_path() {
		$candidates = array();
		if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && '' !== WP_DEBUG_LOG ) {
			$candidates[] = WP_DEBUG_LOG;
		}
		$candidates[] = WP_CONTENT_DIR . '/debug.log';
		$ini          = ini_get( 'error_log' );
		if ( is_string( $ini ) && '' !== $ini && 'syslog' !== $ini ) {
			$candidates[] = $ini;
		}
		$candidates[] = ABSPATH . 'error_log';

		$best      = '';
		$best_size = -1;
		foreach ( array_unique( $candidates ) as $path ) {
			if ( @is_file( $path ) && @is_readable( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$size = (int) filesize( $path );
				if ( $size > $best_size ) {
					$best_size = $size;
					$best      = $path;
				}
			}
		}
		return $best;
	}
	/**
	 * Check if secret keys are properly defined.
	 *
	 * @return array
	 */
	public function check_secret_keys_defined() {
		$keys    = array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' );
		$missing = array();
		$default = array();

		foreach ( $keys as $key ) {
			if ( ! defined( $key ) ) {
				$missing[] = $key;
			} elseif ( 'put your unique phrase here' === constant( $key ) ) {
				$default[] = $key;
			}
		}

		if ( ! empty( $missing ) || ! empty( $default ) ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'One or more WordPress secret keys are missing or using the default placeholder in wp-config.php.', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'All secret keys are defined securely.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Check if file editing is disabled.
	 *
	 * @return array
	 */
	public function check_file_editing_disabled() {
		if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'File editing is disabled via wp-config.php.', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'warn',
			'detail' => __( 'File editing is currently allowed. Consider defining DISALLOW_FILE_EDIT to true.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Check if directory listing is disabled.
	 *
	 * @return array
	 */
	public function check_directory_listing_off() {
		$upload_dir = wp_upload_dir();
		$url        = trailingslashit( $upload_dir['baseurl'] );
		$response   = wp_remote_get( $url );

		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Could not reach the uploads directory to test listing.', 'pressvitals-site-auditor' ),
			);
		}

		$body = wp_remote_retrieve_body( $response );
		if ( stripos( $body, 'Index of /' ) !== false ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'Directory listing appears to be enabled on your uploads folder.', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'Directory listing is safely disabled.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Check if FORCE_SSL_ADMIN is true on HTTPS sites.
	 *
	 * @return array
	 */
	public function check_force_ssl_admin() {
		if ( strpos( home_url(), 'https://' ) !== 0 ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Site does not use HTTPS, so FORCE_SSL_ADMIN is not applicable.', 'pressvitals-site-auditor' ),
			);
		}

		if ( defined( 'FORCE_SSL_ADMIN' ) && FORCE_SSL_ADMIN ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'FORCE_SSL_ADMIN is properly enabled.', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'warn',
			'detail' => __( 'Your site uses HTTPS but FORCE_SSL_ADMIN is not enabled in wp-config.php.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Check database table storage engine.
	 *
	 * @return array
	 */
	public function check_table_storage_engine() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$tables = $wpdb->get_results( "SHOW TABLE STATUS WHERE Engine != 'InnoDB' AND Engine IS NOT NULL" );

		if ( ! empty( $tables ) ) {
			// translators: %d: number of tables
			return array(
				'status' => 'warn',
				// translators: %d: number of tables
				// translators: 1: dynamic value
				'detail' => sprintf( __( '%d tables are not using the InnoDB storage engine.', 'pressvitals-site-auditor' ), count( $tables ) ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'All database tables are using the InnoDB storage engine.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Check database table collation.
	 *
	 * @return array
	 */
	public function check_table_collation() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$tables = $wpdb->get_results( "SHOW TABLE STATUS WHERE Collation NOT LIKE 'utf8mb4%'" );

		if ( ! empty( $tables ) ) {
			// translators: %d: number of tables
			return array(
				'status' => 'warn',
				// translators: %d: number of tables
				// translators: 1: dynamic value
				'detail' => sprintf( __( '%d tables are not using the recommended utf8mb4 collation.', 'pressvitals-site-auditor' ), count( $tables ) ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'All database tables use the recommended utf8mb4 collation.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Check for pending theme updates.
	 *
	 * @return array
	 */
	public function check_theme_updates_pending() {
		$updates = get_site_transient( 'update_themes' );

		if ( ! empty( $updates->response ) ) {
			$count = count( $updates->response );
			// translators: %d: number of themes
			return array(
				'status' => 'warn',
				// translators: %d: number of themes
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'You have %d theme(s) with pending updates.', 'pressvitals-site-auditor' ), $count ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'All themes are up to date.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Check for excessive inactive plugins and themes.
	 *
	 * @return array
	 */
	public function check_inactive_plugins_themes() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins  = get_plugins();
		$active   = get_option( 'active_plugins', array() );
		$inactive = count( $plugins ) - count( $active );

		$themes          = wp_get_themes();
		$inactive_themes = count( $themes ) - 1; // Assuming 1 active theme.

		if ( $inactive > 5 || $inactive_themes > 3 ) {
			// translators: 1: number of plugins, 2: number of themes
			return array(
				'status' => 'warn',
				// translators: 1: number of plugins, 2: number of themes
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'You have %1$d inactive plugins and %2$d inactive themes. Consider removing them to reduce attack surface.', 'pressvitals-site-auditor' ), $inactive, $inactive_themes ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'Inactive plugin and theme count is low.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Check if WP-Cron tasks are overdue.
	 *
	 * @return array
	 */
	public function check_cron_overdue() {
		$crons = _get_cron_array();
		if ( empty( $crons ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'No scheduled events found.', 'pressvitals-site-auditor' ),
			);
		}

		$now     = time();
		$overdue = 0;

		foreach ( $crons as $timestamp => $cronhooks ) {
			if ( $timestamp < ( $now - 1800 ) ) { // 30 minutes overdue
				foreach ( $cronhooks as $hook => $events ) {
					++$overdue;
				}
			}
		}

		if ( $overdue > 0 ) {
			// translators: %d: number of overdue tasks
			return array(
				'status' => 'warn',
				// translators: %d: number of overdue tasks
				// translators: 1: dynamic value
				'detail' => sprintf( __( '%d scheduled tasks are overdue by more than 30 minutes. WP-Cron may not be running.', 'pressvitals-site-auditor' ), $overdue ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'WP-Cron is running normally.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Check if transients are falling back to DB unexpectedly.
	 *
	 * @return array
	 */
	public function check_transient_api_backed() {
		if ( wp_using_ext_object_cache() ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Persistent object cache is active.', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'Object cache is not explicitly enabled, falling back to database safely.', 'pressvitals-site-auditor' ),
		);
	}
	/**
	 * Report the top N largest tables and total DB size.
	 *
	 * @return array
	 */
	public function check_largest_tables() {
		global $wpdb;

		/**
		 * Filter the number of largest tables to report.
		 *
		 * @param int $count Number of tables. Default 5.
		 */
		$count = (int) apply_filters( 'pvsa_largest_tables_count', 5 );

		/**
		 * Filter the warning threshold for total database size in MB.
		 *
		 * @param int $threshold Threshold in MB. Default 500.
		 */
		$threshold_mb = (int) apply_filters( 'pvsa_total_db_size_warn_mb', 500 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_results(
			'SELECT TABLE_NAME as name, (DATA_LENGTH + INDEX_LENGTH) as size 
			FROM information_schema.TABLES 
			WHERE TABLE_SCHEMA = DATABASE() 
			ORDER BY size DESC'
		);

		if ( empty( $results ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Could not determine table sizes.', 'pressvitals-site-auditor' ),
			);
		}

		$total_bytes = 0;
		$top_tables  = array();

		foreach ( $results as $index => $row ) {
			$size         = (int) $row->size;
			$total_bytes += $size;
			if ( $index < $count ) {
				$top_tables[] = $row->name . ' (' . size_format( $size, 2 ) . ')';
			}
		}

		$total_mb = $total_bytes / 1048576; // 1024 * 1024

		if ( $total_mb > $threshold_mb ) {
			return array(
				'status' => 'warn',
				// translators: 1: total size, 2: top tables list
				// translators: 1: dynamic value
				'detail' => sprintf( __( 'Database size is %1$s. Top tables: %2$s', 'pressvitals-site-auditor' ), size_format( $total_bytes, 2 ), implode( ', ', $top_tables ) ),
			);
		}

		return array(
			'status' => 'pass',
			// translators: 1: total size, 2: top tables list
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'Database size is %1$s. Top tables: %2$s', 'pressvitals-site-auditor' ), size_format( $total_bytes, 2 ), implode( ', ', $top_tables ) ),
		);
	}

	/**
	 * Check database client character set.
	 *
	 * @return array
	 */
	public function check_db_charset_client() {
		global $wpdb;

		// The charset configured in wp-config.php DB_CHARSET.
		$charset = $wpdb->charset;

		if ( 'utf8mb4' === $charset ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Database connection uses the recommended utf8mb4 charset.', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'warn',
			// translators: %s: current charset
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'Database connection uses "%s", but utf8mb4 is recommended.', 'pressvitals-site-auditor' ), $charset ),
		);
	}

	/**
	 * Check for mixed content (HTTP resources on an HTTPS homepage).
	 *
	 * @return array
	 */
	public function check_https_mixed_content() {
		if ( ! is_ssl() && 0 !== strpos( home_url(), 'https://' ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Site does not enforce HTTPS, mixed content check skipped.', 'pressvitals-site-auditor' ),
			);
		}

		$timeout  = (int) apply_filters( 'pvsa_http_timeout', 8 );
		$response = wp_remote_get(
			home_url( '/?ohsa=' . time() ),
			array(
				'timeout'     => $timeout,
				'redirection' => 2,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'Could not fetch the homepage to verify mixed content.', 'pressvitals-site-auditor' ),
			);
		}

		$body = (string) wp_remote_retrieve_body( $response );

		// Look for src="http:// or href="http://
		if ( preg_match( '/(?:src|href)\s*=\s*["\']http:\/\/[^"\']+["\']/i', $body ) ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'The homepage contains hardcoded HTTP asset references (mixed content).', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'No mixed content (HTTP assets) detected on the homepage.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Verify the REST API is reachable (returns HTTP 200).
	 *
	 * @return array
	 */
	public function check_rest_api_reachable() {
		$timeout  = (int) apply_filters( 'pvsa_http_timeout', 8 );
		$response = wp_remote_get(
			rest_url(),
			array(
				'timeout'     => $timeout,
				'redirection' => 2,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'The REST API endpoint is unreachable or timing out.', 'pressvitals-site-auditor' ),
			);
		}

		$status_code = wp_remote_retrieve_response_code( $response );

		if ( 200 === $status_code ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'The WordPress REST API is reachable and responding normally.', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'warn',
			// translators: %d: HTTP status code
			// translators: 1: dynamic value
			'detail' => sprintf( __( 'The REST API responded with an unexpected status code (%d).', 'pressvitals-site-auditor' ), $status_code ),
		);
	}

	/**
	 * Count expired transients still stored in the options table.
	 *
	 * @return array
	 */
	public function check_expired_transients() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$expired = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d",
				$wpdb->esc_like( '_transient_timeout_' ) . '%',
				time()
			)
		);

		$warn = (int) apply_filters( 'pvsa_expired_transients_warn', 500 );
		$fail = (int) apply_filters( 'pvsa_expired_transients_fail', 2000 );

		if ( $expired >= $fail ) {
			return array(
				'status' => 'fail',
				/* translators: %d: number of expired transients */
				'detail' => sprintf( __( '%d expired transients are clogging the options table — run cleanup.', 'pressvitals-site-auditor' ), $expired ),
			);
		}
		if ( $expired >= $warn ) {
			return array(
				'status' => 'warn',
				/* translators: %d: number of expired transients */
				'detail' => sprintf( __( '%d expired transients found in the options table.', 'pressvitals-site-auditor' ), $expired ),
			);
		}
		return array(
			'status' => 'pass',
			/* translators: %d: number of expired transients */
			'detail' => sprintf( __( '%d expired transients in the options table.', 'pressvitals-site-auditor' ), $expired ),
		);
	}

	/**
	 * Check PHP max_execution_time and max_input_vars against safe minimums.
	 *
	 * @return array
	 */
	public function check_php_execution_limits() {
		$exec_time  = (int) ini_get( 'max_execution_time' );
		$input_vars = (int) ini_get( 'max_input_vars' );

		$min_exec = (int) apply_filters( 'pvsa_min_execution_time', 30 );
		$min_vars = (int) apply_filters( 'pvsa_min_input_vars', 1000 );

		$issues = array();

		// 0 means unlimited (typical for CLI); only warn when positive and low.
		if ( $exec_time > 0 && $exec_time < $min_exec ) {
			/* translators: 1: current value, 2: recommended minimum */
			$issues[] = sprintf( __( 'max_execution_time is %1$ds (recommended >= %2$ds)', 'pressvitals-site-auditor' ), $exec_time, $min_exec );
		}
		if ( $input_vars > 0 && $input_vars < $min_vars ) {
			/* translators: 1: current value, 2: recommended minimum */
			$issues[] = sprintf( __( 'max_input_vars is %1$d (recommended >= %2$d)', 'pressvitals-site-auditor' ), $input_vars, $min_vars );
		}

		if ( ! empty( $issues ) ) {
			return array(
				'status' => 'warn',
				'detail' => implode( '; ', $issues ) . '.',
			);
		}

		$exec_label = ( 0 === $exec_time )
			? __( 'unlimited', 'pressvitals-site-auditor' )
			: $exec_time . 's';

		return array(
			'status' => 'pass',
			/* translators: 1: max_execution_time value, 2: max_input_vars value */
			'detail' => sprintf( __( 'max_execution_time = %1$s, max_input_vars = %2$d.', 'pressvitals-site-auditor' ), $exec_label, $input_vars ),
		);
	}

	/**
	 * Verify that all WordPress core tables have their PRIMARY key index.
	 *
	 * @return array
	 */
	public function check_db_index_health() {
		global $wpdb;

		$core_tables = array(
			$wpdb->posts,
			$wpdb->postmeta,
			$wpdb->options,
			$wpdb->comments,
			$wpdb->commentmeta,
			$wpdb->terms,
			$wpdb->term_taxonomy,
			$wpdb->term_relationships,
			$wpdb->termmeta,
			$wpdb->users,
			$wpdb->usermeta,
		);

		$placeholders = implode( ', ', array_fill( 0, count( $core_tables ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$indexed = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT TABLE_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME = 'PRIMARY' AND TABLE_NAME IN ({$placeholders})",
				...$core_tables
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$missing = array_diff( $core_tables, $indexed );

		if ( ! empty( $missing ) ) {
			return array(
				'status' => 'fail',
				/* translators: %s: comma-separated list of table names */
				'detail' => sprintf( __( 'Missing PRIMARY key on: %s.', 'pressvitals-site-auditor' ), implode( ', ', $missing ) ),
			);
		}

		return array(
			'status' => 'pass',
			/* translators: %d: number of core tables checked */
			'detail' => sprintf( __( 'All %d core tables have their PRIMARY key index.', 'pressvitals-site-auditor' ), count( $core_tables ) ),
		);
	}

	/**
	 * Count wp_postmeta rows whose post_id has no matching wp_posts row.
	 *
	 * @return array
	 */
	public function check_postmeta_orphans() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$orphans = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON pm.post_id = p.ID WHERE p.ID IS NULL"
		);

		$warn = (int) apply_filters( 'pvsa_orphan_postmeta_warn', 1000 );
		$fail = (int) apply_filters( 'pvsa_orphan_postmeta_fail', 10000 );

		if ( $orphans >= $fail ) {
			return array(
				'status' => 'fail',
				/* translators: %s: number of orphaned rows */
				'detail' => sprintf( __( '%s orphaned postmeta rows found — consider a database cleanup.', 'pressvitals-site-auditor' ), number_format_i18n( $orphans ) ),
			);
		}
		if ( $orphans >= $warn ) {
			return array(
				'status' => 'warn',
				/* translators: %s: number of orphaned rows */
				'detail' => sprintf( __( '%s orphaned postmeta rows detected.', 'pressvitals-site-auditor' ), number_format_i18n( $orphans ) ),
			);
		}

		return array(
			'status' => 'pass',
			/* translators: %s: number of orphaned rows */
			'detail' => sprintf( __( '%s orphaned postmeta rows.', 'pressvitals-site-auditor' ), number_format_i18n( $orphans ) ),
		);
	}

	/**
	 * Probe wp-content/debug.log over HTTP to ensure error logs are not public.
	 *
	 * @return array
	 */
	public function check_debug_log_not_public() {
		$debug_log_file = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/debug.log' : ABSPATH . 'wp-content/debug.log';
		$file_exists    = file_exists( $debug_log_file );

		$debug_log_url = defined( 'WP_CONTENT_URL' ) ? WP_CONTENT_URL . '/debug.log' : content_url( 'debug.log' );
		/**
		 * Filter the URL used to probe debug.log exposure.
		 *
		 * @param string $debug_log_url The debug.log URL.
		 */
		$debug_log_url = apply_filters( 'pvsa_debug_log_url', $debug_log_url );

		$response = wp_remote_get(
			$debug_log_url,
			array(
				'timeout'     => 5,
				'redirection' => 0,
				'headers'     => array(
					'Range' => 'bytes=0-256',
				),
			)
		);

		if ( ! is_wp_error( $response ) ) {
			$code = wp_remote_retrieve_response_code( $response );
			if ( 200 === $code || 206 === $code ) {
				$body = wp_remote_retrieve_body( $response );
				if ( ! empty( $body ) ) {
					return array(
						'status' => 'fail',
						/* translators: 1: debug.log URL, 2: HTTP status code */
						'detail' => sprintf( __( 'debug.log is publicly accessible via HTTP at %1$s (code %2$d) — sensitive traces may be exposed.', 'pressvitals-site-auditor' ), esc_url( $debug_log_url ), $code ),
					);
				}
			}
		}

		if ( $file_exists ) {
			$size_kb = round( (float) @filesize( $debug_log_file ) / 1024, 1 );
			return array(
				'status' => 'pass',
				/* translators: %s: file size in kilobytes */
				'detail' => sprintf( __( 'debug.log is present on disk (%s KB) and properly protected from direct web access.', 'pressvitals-site-auditor' ), number_format_i18n( $size_kb, 1 ) ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'debug.log is not publicly exposed and not present in wp-content.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Inspect wp_options for individual heavy autoloaded option records.
	 *
	 * @return array
	 */
	public function check_heavy_autoloaded_options() {
		global $wpdb;

		$warn_bytes = (int) apply_filters( 'pvsa_heavy_autoload_warn_bytes', 102400 ); // 100 KB default.

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$heavy = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, LENGTH(option_value) AS opt_bytes FROM {$wpdb->options} WHERE autoload IN ('yes', 'on', 'auto', 'auto-on') AND LENGTH(option_value) >= %d ORDER BY opt_bytes DESC LIMIT 5",
				$warn_bytes
			)
		);

		if ( ! empty( $heavy ) ) {
			$summary = array();
			foreach ( $heavy as $row ) {
				$kb        = round( (int) $row->opt_bytes / 1024, 1 );
				$summary[] = sprintf( '%s (%s KB)', $row->option_name, number_format_i18n( $kb, 1 ) );
			}

			return array(
				'status' => 'warn',
				/* translators: 1: count of bloated options, 2: list of options with sizes */
				'detail' => sprintf( __( '%1$d heavy autoloaded option(s) found (>= 100 KB): %2$s.', 'pressvitals-site-auditor' ), count( $heavy ), implode( ', ', $summary ) ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'No individual autoloaded options exceed 100 KB.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Check post revisions, trashed posts, and trashed comments accumulation.
	 *
	 * @return array
	 */
	public function check_revision_and_trash_bloat() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$revisions = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'"
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$published_posts = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ('revision', 'attachment')"
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$trash_posts = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'trash'"
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$trash_comments = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved IN ('spam', 'trash')"
		);

		$total_trash = $trash_posts + $trash_comments;

		$warn_rev_count = (int) apply_filters( 'pvsa_revisions_warn_count', 500 );
		$warn_trash     = (int) apply_filters( 'pvsa_trash_warn_count', 200 );

		$high_ratio = ( $published_posts > 0 && $revisions > ( $published_posts * 5 ) && $revisions > 100 );
		$high_count = ( $revisions >= $warn_rev_count );
		$high_trash = ( $total_trash >= $warn_trash );

		if ( $high_count || $high_ratio || $high_trash ) {
			$details = array();
			if ( $high_count || $high_ratio ) {
				$details[] = sprintf(
					/* translators: 1: revisions count, 2: published posts count */
					__( '%1$s revisions (%2$s published posts)', 'pressvitals-site-auditor' ),
					number_format_i18n( $revisions ),
					number_format_i18n( $published_posts )
				);
			}
			if ( $high_trash ) {
				$details[] = sprintf(
					/* translators: %s: total trashed posts/comments count */
					__( '%s trashed/spam items', 'pressvitals-site-auditor' ),
					number_format_i18n( $total_trash )
				);
			}

			return array(
				'status' => 'warn',
				/* translators: %s: detailed breakdown of revision/trash accumulation */
				'detail' => sprintf( __( 'Database accumulation detected: %s. Consider limiting revisions or cleaning trash.', 'pressvitals-site-auditor' ), implode( '; ', $details ) ),
			);
		}

		return array(
			'status' => 'pass',
			/* translators: 1: revisions count, 2: trashed items count */
			'detail' => sprintf( __( 'Revisions and trash under control: %1$s revisions, %2$s trashed/spam items.', 'pressvitals-site-auditor' ), number_format_i18n( $revisions ), number_format_i18n( $total_trash ) ),
		);
	}

	/**
	 * Verify that the server can perform an HTTP loopback to wp-cron.php.
	 *
	 * @return array
	 */
	public function check_cron_loopback_health() {
		$cron_url = site_url( 'wp-cron.php' );
		/**
		 * Filter the URL used to test loopback reachability.
		 *
		 * @param string $cron_url The wp-cron.php URL.
		 */
		$cron_url = apply_filters( 'pvsa_cron_loopback_url', $cron_url );

		$response = wp_remote_get(
			$cron_url,
			array(
				'timeout'   => 5,
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter.
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'warn',
				/* translators: %s: WP_Error error message */
				'detail' => sprintf( __( 'WP-Cron loopback failed: %s. Scheduled events may not trigger.', 'pressvitals-site-auditor' ), $response->get_error_message() ),
			);
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code && 204 !== $code ) {
			return array(
				'status' => 'warn',
				/* translators: %d: HTTP response code */
				'detail' => sprintf( __( 'WP-Cron loopback returned HTTP %d. Background tasks may be failing.', 'pressvitals-site-auditor' ), $code ),
			);
		}

		return array(
			'status' => 'pass',
			/* translators: %d: HTTP status code */
			'detail' => sprintf( __( 'WP-Cron loopback reachable (HTTP %d).', 'pressvitals-site-auditor' ), $code ),
		);
	}

	/**
	 * Audit Zend OPcache status, hit rate, and memory utilization.
	 *
	 * @return array
	 */
	public function check_opcache_status() {
		$opcache_enabled = (bool) ini_get( 'opcache.enable' );

		if ( ! $opcache_enabled && ! extension_loaded( 'Zend OPcache' ) ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'Zend OPcache is disabled. Enabling OPcache significantly improves PHP execution speed.', 'pressvitals-site-auditor' ),
			);
		}

		if ( function_exists( 'opcache_get_status' ) ) {
			$status = @opcache_get_status( false );
			if ( is_array( $status ) && isset( $status['opcache_enabled'] ) && $status['opcache_enabled'] ) {
				$hit_rate = isset( $status['opcache_statistics']['opcache_hit_rate'] )
					? round( (float) $status['opcache_statistics']['opcache_hit_rate'], 1 )
					: null;

				$used_mem = isset( $status['memory_usage']['used_memory'] )
					? round( (float) $status['memory_usage']['used_memory'] / ( 1024 * 1024 ), 1 )
					: null;

				if ( null !== $hit_rate && null !== $used_mem ) {
					return array(
						'status' => 'pass',
						/* translators: 1: OPcache hit rate percentage, 2: OPcache memory used in MB */
						'detail' => sprintf( __( 'Zend OPcache active (%1$s%% hit rate, %2$s MB memory used).', 'pressvitals-site-auditor' ), number_format_i18n( $hit_rate, 1 ), number_format_i18n( $used_mem, 1 ) ),
					);
				}
			}
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'Zend OPcache is enabled.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Audit whether site is stuck in maintenance mode.
	 *
	 * Detects orphaned or stuck .maintenance files in ABSPATH exceeding 10 minutes.
	 *
	 * @return array
	 */
	public function check_maintenance_mode_stuck() {
		$maintenance_file = ABSPATH . '.maintenance';

		if ( ! file_exists( $maintenance_file ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Site is not in maintenance mode.', 'pressvitals-site-auditor' ),
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$content   = (string) file_get_contents( $maintenance_file );
		$upgrading = 0;

		if ( preg_match( '/\$upgrading\s*=\s*(\d+);/', $content, $matches ) ) {
			$upgrading = (int) $matches[1];
		}

		$elapsed_seconds = time() - $upgrading;

		// If stuck for over 10 minutes (600s), it indicates an interrupted upgrade causing site outage.
		if ( $upgrading > 0 && $elapsed_seconds > 600 ) {
			$minutes = (int) round( $elapsed_seconds / 60 );
			return array(
				'status' => 'fail',
				/* translators: %d: Number of elapsed minutes site has been in maintenance mode. */
				'detail' => sprintf( __( 'Site is stuck in maintenance mode (.maintenance file active for %d minutes). Delete the .maintenance file in your WordPress root to restore site access.', 'pressvitals-site-auditor' ), $minutes ),
			);
		}

		return array(
			'status' => 'warn',
			'detail' => __( 'Maintenance mode is currently active (an update appears to be in progress).', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Audit whether WordPress development mode is active in production.
	 *
	 * In WP 6.3+, WP_DEVELOPMENT_MODE bypasses caching for theme.json, block templates,
	 * and translations, which severely degrades production TTFB.
	 *
	 * @return array
	 */
	public function check_development_mode_off() {
		$dev_mode = '';

		if ( function_exists( 'wp_get_development_mode' ) ) {
			$dev_mode = wp_get_development_mode();
		} elseif ( defined( 'WP_DEVELOPMENT_MODE' ) ) {
			$dev_mode = (string) WP_DEVELOPMENT_MODE;
		}

		if ( ! empty( $dev_mode ) ) {
			return array(
				'status' => 'warn',
				/* translators: %s: The active development mode setting (e.g. core, plugin, theme, all). */
				'detail' => sprintf( __( 'WP_DEVELOPMENT_MODE is active ("%s"). This disables core caching for block templates, theme.json, and translations, degrading performance in production.', 'pressvitals-site-auditor' ), $dev_mode ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'Development mode is disabled. Block templates, theme.json, and translation caches are active.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Audit whether WordPress environment type is configured as production.
	 *
	 * Sites should run in production mode to avoid debug leaks and staging behavior.
	 *
	 * @return array
	 */
	public function check_env_type_production() {
		$env_type = function_exists( 'wp_get_environment_type' )
			? wp_get_environment_type()
			: ( defined( 'WP_ENVIRONMENT_TYPE' ) ? WP_ENVIRONMENT_TYPE : 'production' );

		if ( 'production' === $env_type ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Environment type is set to production.', 'pressvitals-site-auditor' ),
			);
		}

		if ( 'staging' === $env_type ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'Environment type is set to staging. Ensure staging behavior is intended for this site.', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'fail',
			/* translators: %s: The active environment type (e.g. development, local). */
			'detail' => sprintf( __( 'Environment type is set to "%s". Live sites should use production mode to prevent debug disclosure and cache bypass.', 'pressvitals-site-auditor' ), $env_type ),
		);
	}

	/**
	 * Audit whether WordPress database table prefix is customized.
	 *
	 * Default 'wp_' prefix makes automated SQL injection easier.
	 *
	 * @return array
	 */
	public function check_db_prefix_customized() {
		global $wpdb;
		$prefix = isset( $wpdb->prefix ) ? $wpdb->prefix : '';

		if ( 'wp_' === $prefix ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'Database is using the default "wp_" table prefix. Using a custom prefix provides defense-in-depth against automated SQL injection attacks.', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'pass',
			/* translators: %s: The custom database table prefix in use. */
			'detail' => sprintf( __( 'Database table prefix is customized ("%s").', 'pressvitals-site-auditor' ), $prefix ),
		);
	}

	/**
	 * Audit whether PHP execution is blocked inside wp-content/uploads.
	 *
	 * Uploads should never execute PHP scripts directly.
	 *
	 * @return array
	 */
	public function check_uploads_php_execution() {
		$uploads = wp_upload_dir();
		$basedir = isset( $uploads['basedir'] ) ? $uploads['basedir'] : '';

		if ( empty( $basedir ) || ! is_dir( $basedir ) ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'Uploads directory is not available to inspect PHP execution hardening.', 'pressvitals-site-auditor' ),
			);
		}

		// 1. Inspect .htaccess in uploads directory.
		$htaccess_file = trailingslashit( $basedir ) . '.htaccess';
		if ( file_exists( $htaccess_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$content = (string) file_get_contents( $htaccess_file );
			if ( preg_match( '/\.(php[0-9]?|phtml)/i', $content ) && preg_match( '/(Deny from all|Require all denied|SetHandler\s+none)/i', $content ) ) {
				return array(
					'status' => 'pass',
					'detail' => __( 'Direct PHP execution is blocked in uploads directory via .htaccess policy.', 'pressvitals-site-auditor' ),
				);
			}
		}

		// 2. Perform non-destructive active probe via loopback GET on dummy PHP file in uploads.
		$baseurl = isset( $uploads['baseurl'] ) ? $uploads['baseurl'] : '';
		if ( ! empty( $baseurl ) ) {
			$probe_url = trailingslashit( $baseurl ) . 'pvsa-php-probe-test.php';
			$response  = wp_remote_get(
				$probe_url,
				array(
					'timeout'   => 3,
					'sslverify' => false,
				)
			);

			if ( ! is_wp_error( $response ) ) {
				$code = wp_remote_retrieve_response_code( $response );
				// HTTP 403 Forbidden indicates server forbids PHP scripts in uploads (e.g. Nginx location block).
				if ( 403 === $code ) {
					return array(
						'status' => 'pass',
						'detail' => __( 'Web server configuration successfully forbids PHP execution in uploads directory (HTTP 403).', 'pressvitals-site-auditor' ),
					);
				}
			}
		}

		return array(
			'status' => 'warn',
			'detail' => __( 'No PHP execution restriction detected in wp-content/uploads. Consider blocking .php file execution in uploads via server configuration or .htaccess.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Audit whether user accounts have migrated from legacy phpass (MD5) to bcrypt hashing.
	 *
	 * WordPress 6.8+ upgraded core password hashing from MD5-based phpass to bcrypt.
	 * Accounts created or active prior to 6.8 retain legacy MD5 hashes until next login.
	 *
	 * @return array
	 */
	public function check_password_hashes_modern() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$legacy_hashes = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->users} WHERE user_pass LIKE %s OR user_pass LIKE %s",
				$wpdb->esc_like( '$P$' ) . '%',
				$wpdb->esc_like( '$H$' ) . '%'
			)
		);

		if ( 0 === $legacy_hashes ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'All user passwords use modern bcrypt hashing (no legacy MD5/phpass hashes detected).', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'warn',
			/* translators: %d: Number of user accounts retaining legacy MD5 phpass password hashes. */
			'detail' => sprintf( __( '%d user account(s) still use legacy MD5 (phpass) password hashes. Encourage users to log in or reset passwords to upgrade to bcrypt (introduced in WordPress 6.8+).', 'pressvitals-site-auditor' ), $legacy_hashes ),
		);
	}

	/**
	 * Audit modern compressed image format support (WebP and AVIF).
	 *
	 * WordPress 6.5+ supports AVIF, and 5.8+ supports WebP. Delivering compressed modern
	 * formats drastically improves Largest Contentful Paint (LCP) Core Web Vitals.
	 *
	 * @return array
	 */
	public function check_modern_image_formats() {
		if ( ! function_exists( 'wp_image_editor_supports' ) ) {
			require_once ABSPATH . WPINC . '/media.php';
		}

		$webp_supported = wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
		$avif_supported = wp_image_editor_supports( array( 'mime_type' => 'image/avif' ) );

		if ( $webp_supported && $avif_supported ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Active image editor (Imagick/GD) fully supports modern WebP and AVIF image generation.', 'pressvitals-site-auditor' ),
			);
		}

		if ( $webp_supported ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Active image editor supports WebP image generation (AVIF support requires updated Imagick/libavif).', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'warn',
			'detail' => __( 'Active image editor does not support modern WebP or AVIF image generation. Upgrade PHP GD or ImageMagick to optimize image delivery and LCP.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Verify that WordPress core automatic minor security updates are not disabled.
	 *
	 * Critical short-cycle security patches (e.g. WP 7.0.2, 7.1.4, 7.1.5) rely on
	 * background minor updates to close actively exploited vulnerabilities quickly.
	 *
	 * @return array
	 */
	public function check_core_auto_updates_enabled() {
		$updater_disabled = defined( 'AUTOMATIC_UPDATER_DISABLED' ) && AUTOMATIC_UPDATER_DISABLED;
		$updater_disabled = (bool) apply_filters( 'pvsa_automatic_updater_disabled', $updater_disabled );

		if ( $updater_disabled ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'AUTOMATIC_UPDATER_DISABLED is enabled — background WordPress security updates will not be applied automatically.', 'pressvitals-site-auditor' ),
			);
		}

		$core_setting = defined( 'WP_AUTO_UPDATE_CORE' ) ? WP_AUTO_UPDATE_CORE : 'minor';
		$core_setting = apply_filters( 'pvsa_wp_auto_update_core', $core_setting );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress filter.
		if ( false === $core_setting || 'false' === $core_setting || ! apply_filters( 'allow_minor_auto_core_updates', true ) ) {
			return array(
				'status' => 'warn',
				'detail' => __( 'Automatic minor core security updates are disabled (WP_AUTO_UPDATE_CORE or allow_minor_auto_core_updates). Enable minor auto-updates to receive urgent security patches promptly.', 'pressvitals-site-auditor' ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'Automatic minor security updates for WordPress core are enabled.', 'pressvitals-site-auditor' ),
		);
	}

	/**
	 * Audit ImageMagick (Imagick) for risky Ghostscript delegate formats (PS/EPS/PDF/XPS).
	 *
	 * Mitigates upload-based RCE vectors involving Ghostscript delegates (e.g. CVE-2026-65640).
	 *
	 * @return array
	 */
	public function check_imagick_ghostscript_policy() {
		/**
		 * Filter the list of Imagick formats (null falls back to Imagick::queryFormats()).
		 *
		 * @param array|null $formats Array of uppercase format strings, or null to auto-detect.
		 */
		$formats = apply_filters( 'pvsa_imagick_formats', null );

		if ( null === $formats ) {
			if ( ! class_exists( 'Imagick' ) || ! method_exists( 'Imagick', 'queryFormats' ) ) {
				return array(
					'status' => 'pass',
					'detail' => __( 'ImageMagick (Imagick) is not loaded; Ghostscript delegate surface is not exposed.', 'pressvitals-site-auditor' ),
				);
			}
			$formats = Imagick::queryFormats();
		}

		if ( ! is_array( $formats ) ) {
			return array(
				'status' => 'pass',
				'detail' => __( 'Could not enumerate ImageMagick formats.', 'pressvitals-site-auditor' ),
			);
		}

		$upper   = array_map( 'strtoupper', $formats );
		$risky   = array( 'PS', 'PS2', 'PS3', 'EPS', 'EPSF', 'EPSI', 'PDF', 'XPS' );
		$exposed = array_values( array_intersect( $risky, $upper ) );

		if ( ! empty( $exposed ) ) {
			return array(
				'status' => 'warn',
				/* translators: %s: comma-separated list of ImageMagick Ghostscript delegate formats */
				'detail' => sprintf( __( 'ImageMagick exposes Ghostscript delegate formats (%s). Restrict them in policy.xml to reduce upload-based RCE risk.', 'pressvitals-site-auditor' ), implode( ', ', $exposed ) ),
			);
		}

		return array(
			'status' => 'pass',
			'detail' => __( 'ImageMagick is loaded with risky Ghostscript delegate formats (PS/EPS/PDF/XPS) disabled.', 'pressvitals-site-auditor' ),
		);
	}
}
