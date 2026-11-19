<?php
/**
 * WordPress 6.9+ Abilities API integration.
 *
 * Conditionally registers read-only PressVitals diagnostic abilities when the
 * WordPress Abilities API (`wp_register_ability`) is available, enabling native
 * discovery by AI agents, automation workflows, and MCP clients.
 *
 * @package PressVitalsSiteAuditor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PVSA_Abilities {

	/**
	 * Diagnostic engine instance.
	 *
	 * @var PVSA_Engine
	 */
	private $engine;

	/**
	 * Constructor.
	 *
	 * @param PVSA_Engine $engine Health-check engine.
	 */
	public function __construct( PVSA_Engine $engine ) {
		$this->engine = $engine;
	}

	/**
	 * Hook into the WordPress Abilities API lifecycle.
	 */
	public function init() {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Register the PressVitals ability category on WP 6.9+.
	 */
	public function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			'pressvitals',
			array(
				'label'       => __( 'PressVitals Site Diagnostics', 'pressvitals-site-auditor' ),
				'description' => __( 'Read-only site health, security, performance, and database diagnostic probes.', 'pressvitals-site-auditor' ),
			)
		);
	}

	/**
	 * Register read-only diagnostic abilities on WP 6.9+.
	 */
	public function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			'pressvitals/get-health',
			array(
				'label'               => __( 'Get Site Health Summary', 'pressvitals-site-auditor' ),
				'description'         => __( 'Runs PressVitals probes and returns a compact health summary (verdict, fail/warn counts, and failing probes).', 'pressvitals-site-auditor' ),
				'category'            => 'pressvitals',
				'execute_callback'    => array( $this, 'execute_get_health' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			'pressvitals/run-audit',
			array(
				'label'               => __( 'Run Full Site Audit', 'pressvitals-site-auditor' ),
				'description'         => __( 'Executes all PressVitals diagnostic probes and returns the complete structured audit report.', 'pressvitals-site-auditor' ),
				'category'            => 'pressvitals',
				'execute_callback'    => array( $this, 'execute_run_audit' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Require administrator capability to execute diagnostic abilities.
	 *
	 * @return bool
	 */
	public function check_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Execute the compact health summary ability.
	 *
	 * @return array
	 */
	public function execute_get_health() {
		$report  = $this->engine->run();
		$verdict = isset( $report['verdict'] ) ? (string) $report['verdict'] : 'pass';
		$failing = array();
		$fails   = 0;
		$warns   = 0;

		if ( isset( $report['checks'] ) && is_array( $report['checks'] ) ) {
			foreach ( $report['checks'] as $key => $check ) {
				$status = isset( $check['status'] ) ? (string) $check['status'] : '';
				if ( 'fail' === $status ) {
					++$fails;
					$failing[] = array(
						'check'  => (string) $key,
						'status' => $status,
						'label'  => isset( $check['label'] ) ? (string) $check['label'] : (string) $key,
					);
				} elseif ( 'warn' === $status ) {
					++$warns;
				}
			}
		}

		return array(
			'ok'         => ( 'fail' !== $verdict ),
			'verdict'    => $verdict,
			'fail_count' => $fails,
			'warn_count' => $warns,
			'failing'    => $failing,
			'time'       => gmdate( 'c' ),
		);
	}

	/**
	 * Execute the full audit report ability.
	 *
	 * @return array
	 */
	public function execute_run_audit() {
		return $this->engine->run();
	}
}
