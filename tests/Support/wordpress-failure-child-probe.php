<?php
/**
 * Isolated child-process probe runner for FailureReasonsWordPressTest.
 *
 * Executes --ob-probe=<type>:<action>[:<mode>] and --fatal-probe=<mode> scenarios in a fresh
 * PHP CLI process to exercise real WordPressCorePackageExecutor output-buffer cleanup,
 * upgrader hook teardown, and fatal-shutdown temp-backup recovery without polluting PHPUnit.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests\Support;

use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\GitHubFixtureProvider;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;
use WP_Error;
use WP_Hook;

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once __DIR__ . '/wordpress-function-stubs.php';

if ( ! class_exists( 'WP_Upgrader', false ) ) {
	class_alias( FatalUpgraderStub::class, 'WP_Upgrader' );
}
if ( ! class_exists( 'WP_Filesystem_Direct', false ) ) {
	class_alias( DirectFilesystemStub::class, 'WP_Filesystem_Direct' );
}

( static function (): void {
	$cli_args = is_array( $_SERVER['argv'] ?? null ) ? $_SERVER['argv'] : array();
	$mode_arg = isset( $cli_args[1] ) && is_string( $cli_args[1] ) ? $cli_args[1] : '';
	$report   = isset( $cli_args[2] ) && is_string( $cli_args[2] ) ? $cli_args[2] : '';

	$workspace = TestWorkspace::create( 'branch-reasons-wordpress-probe' );
	$root      = $workspace->root();
	$workspace->make_dir( 'wp/wp-admin/includes' );
	$workspace->make_dir( 'custody' );
	foreach ( array( 'file', 'plugin', 'theme' ) as $include ) {
		$workspace->write_file( 'wp/wp-admin/includes/' . $include . '.php', "<?php\n" );
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines ABSPATH.
	define( 'ABSPATH', $root . '/wp/' );
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR.
	define( 'WP_PLUGIN_DIR', $root . '/wp/wp-content/plugins' );

	$plugin_entries = array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\n*/\n" );
	$theme_entries  = array( 'repository/demo/style.css' => "/*\nTheme Name: Demo\nVersion: 1.2.3\n*/\n" );
	$admit_source   = static function ( object $upgrader, array $extra ) use ( $workspace ): mixed {
		$remote = $workspace->make_dir( 'admit-' . bin2hex( random_bytes( 4 ) ) );
		$src    = $remote . '/repo';
		$workspace->make_dir( substr( $src . '/demo', strlen( $workspace->root() ) + 1 ) );
		$prev_fs = $GLOBALS['wp_filesystem'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Temporary direct-filesystem stub for source_selection_filter() proof.
		$GLOBALS['wp_filesystem'] = new DirectFilesystemStub();
		try {
			return WordPressStubState::apply_filters( 'upgrader_source_selection', $src, $remote, $upgrader, $extra );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore standalone probe $wp_filesystem global.
			$GLOBALS['wp_filesystem'] = $prev_fs;
		}
	};

	if ( str_starts_with( $mode_arg, '--ob-probe=' ) ) {
		$ob_spec   = explode( ':', substr( $mode_arg, strlen( '--ob-probe=' ) ) );
		$ob_type   = $ob_spec[0];
		$ob_action = $ob_spec[1] ?? 'update';
		$ob_mode   = $ob_spec[2] ?? 'ok';

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pass source-admission helper and mode into the isolated child WP_Upgrader stub.
		$GLOBALS['ran_wp_branch_updater_ob_admit'] = $admit_source;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pass child probe mode into the isolated WP_Upgrader stub.
		$GLOBALS['ran_wp_branch_updater_ob_mode'] = $ob_mode;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated child-only WP_Upgrader stub to exercise real run_core_operation() hooks, skin properties, and output-buffer cleanup.
		file_put_contents(
			ABSPATH . 'wp-admin/includes/class-wp-upgrader.php',
			"<?php\n"
			. "if ( ! class_exists( 'WP_Hook', false ) ) {\n"
			. "\tclass WP_Hook { public array \$callbacks = array(); }\n"
			. "}\n"
			. "class Automatic_Upgrader_Skin {}\n"
			. "class Plugin_Upgrader extends WP_Upgrader {\n"
			. "\tpublic mixed \$skin = null;\n"
			. "\tpublic function __construct( mixed \$skin = null ) { \$this->skin = \$skin; }\n"
			. "\tpublic function delete_old_plugin(): void {}\n"
			. "\tpublic function check_package( mixed \$source = null ): mixed { return \$source; }\n"
			. "\tpublic function install( string \$package, array \$args = array() ): bool {\n"
			. "\t\tunset( \$package, \$args );\n"
			. "\t\tadd_filter( 'upgrader_source_selection', array( \$this, 'check_package' ), 10 );\n"
			. "\t\tob_start( null, 0, PHP_OUTPUT_HANDLER_FLUSHABLE );\n"
			. "\t\tob_start();\n"
			. "\t\t\$GLOBALS['ran_wp_branch_updater_ob_peak'] = ob_get_level();\n"
			. "\t\t( \$GLOBALS['ran_wp_branch_updater_ob_admit'] )( \$this, array( 'type' => 'plugin', 'action' => 'install' ) );\n"
			. "\t\t\$async = apply_filters( 'async_update_translation', true );\n"
			. "\t\tdo_action( 'upgrader_process_complete', \$this, array( 'type' => 'plugin', 'action' => 'install' ) );\n"
			. "\t\tif ( false !== \$async ) {\n"
			. "\t\t\tdo_action( 'upgrader_process_complete', \$this, array( 'type' => 'translation', 'action' => 'update' ) );\n"
			. "\t\t}\n"
			. "\t\treturn true;\n"
			. "\t}\n"
			. "\tpublic function bulk_upgrade( array \$plugins, array \$args = array() ): array {\n"
			. "\t\tunset( \$args );\n"
			. "\t\tadd_filter( 'upgrader_clear_destination', array( \$this, 'delete_old_plugin' ), 10 );\n"
			. "\t\tadd_filter( 'upgrader_source_selection', array( \$this, 'check_package' ), 10 );\n"
			. "\t\tif ( is_object( \$this->skin ) ) {\n"
			. "\t\t\t\$this->skin->plugin_info = array( 'Name' => 'Demo' );\n"
			. "\t\t\t\$this->skin->plugin_active = true;\n"
			. "\t\t\t\$this->skin->plugin_network_active = true;\n"
			. "\t\t}\n"
			. "\t\tob_start( null, 0, PHP_OUTPUT_HANDLER_FLUSHABLE );\n"
			. "\t\tob_start();\n"
			. "\t\t\$GLOBALS['ran_wp_branch_updater_ob_peak'] = ob_get_level();\n"
			. "\t\tif ( 'noop' === ( \$GLOBALS['ran_wp_branch_updater_ob_mode'] ?? 'ok' ) ) {\n"
			. "\t\t\tdo_action( 'upgrader_process_complete', \$this, array( 'type' => 'plugin', 'action' => 'update', 'bulk' => true, 'plugins' => \$plugins ) );\n"
			. "\t\t\treturn array( \$plugins[0] => true );\n"
			. "\t\t}\n"
			. "\t\t\$src = ( \$GLOBALS['ran_wp_branch_updater_ob_admit'] )( \$this, array( 'plugin' => \$plugins[0] ) );\n"
			. "\t\tif ( 'foreign_complete' === ( \$GLOBALS['ran_wp_branch_updater_ob_mode'] ?? 'ok' ) ) {\n"
			. "\t\t\tdo_action( 'upgrader_process_complete', new WP_Upgrader(), array( 'type' => 'translation', 'action' => 'update' ) );\n"
			. "\t\t\tdo_action( 'upgrader_process_complete', new WP_Upgrader(), array( 'type' => 'plugin', 'action' => 'update', 'bulk' => true, 'plugins' => array( 'other/other.php' ) ) );\n"
			. "\t\t} elseif ( 'foreign_match' === ( \$GLOBALS['ran_wp_branch_updater_ob_mode'] ?? 'ok' ) ) {\n"
			. "\t\t\tdo_action( 'upgrader_process_complete', new WP_Upgrader(), array( 'type' => 'plugin', 'action' => 'update', 'bulk' => true, 'plugins' => \$plugins ) );\n"
			. "\t\t} elseif ( 'self_mismatch' === ( \$GLOBALS['ran_wp_branch_updater_ob_mode'] ?? 'ok' ) ) {\n"
			. "\t\t\tdo_action( 'upgrader_process_complete', \$this, array( 'type' => 'translation', 'action' => 'update' ) );\n"
			. "\t\t}\n"
			. "\t\tdo_action( 'upgrader_process_complete', \$this, array( 'type' => 'plugin', 'action' => 'update', 'bulk' => true, 'plugins' => \$plugins ) );\n"
			. "\t\treturn array(\n"
			. "\t\t\t\$plugins[0] => array(\n"
			. "\t\t\t\t'source'             => is_string( \$src ) ? \$src : '/tmp/demo/',\n"
			. "\t\t\t\t'source_files'       => array( 'demo.php' ),\n"
			. "\t\t\t\t'destination'        => '/tmp/plugins/demo/',\n"
			. "\t\t\t\t'destination_name'   => 'demo',\n"
			. "\t\t\t\t'local_destination'  => '/tmp/plugins',\n"
			. "\t\t\t\t'remote_destination' => '/tmp/plugins/demo/',\n"
			. "\t\t\t\t'clear_destination'  => true,\n"
			. "\t\t\t),\n"
			. "\t\t);\n"
			. "\t}\n"
			. "}\n"
			. "class Theme_Upgrader extends WP_Upgrader {\n"
			. "\tpublic mixed \$skin = null;\n"
			. "\tpublic function __construct( mixed \$skin = null ) { \$this->skin = \$skin; }\n"
			. "\tpublic function current_before(): void {}\n"
			. "\tpublic function current_after(): void {}\n"
			. "\tpublic function delete_old_theme(): void {}\n"
			. "\tpublic function check_package( mixed \$source = null ): mixed { return \$source; }\n"
			. "\tpublic function check_parent_theme_filter(): void {}\n"
			. "\tpublic function install( string \$package, array \$args = array() ): bool {\n"
			. "\t\tunset( \$package, \$args );\n"
			. "\t\tadd_filter( 'upgrader_source_selection', array( \$this, 'check_package' ), 10 );\n"
			. "\t\tadd_filter( 'upgrader_post_install', array( \$this, 'check_parent_theme_filter' ), 10 );\n"
			. "\t\tremove_action( 'upgrader_process_complete', 'wp_clean_themes_cache', 9 );\n"
			. "\t\tob_start( null, 0, PHP_OUTPUT_HANDLER_FLUSHABLE );\n"
			. "\t\tob_start();\n"
			. "\t\t\$GLOBALS['ran_wp_branch_updater_ob_peak'] = ob_get_level();\n"
			. "\t\t( \$GLOBALS['ran_wp_branch_updater_ob_admit'] )( \$this, array( 'type' => 'theme', 'action' => 'install' ) );\n"
			. "\t\t\$async = apply_filters( 'async_update_translation', true );\n"
			. "\t\tdo_action( 'upgrader_process_complete', \$this, array( 'type' => 'theme', 'action' => 'install' ) );\n"
			. "\t\tif ( false !== \$async ) {\n"
			. "\t\t\tdo_action( 'upgrader_process_complete', \$this, array( 'type' => 'translation', 'action' => 'update' ) );\n"
			. "\t\t}\n"
			. "\t\treturn true;\n"
			. "\t}\n"
			. "\tpublic function upgrade( string \$theme, array \$args = array() ): bool {\n"
			. "\t\tunset( \$args );\n"
			. "\t\tadd_action( 'upgrader_process_complete', 'wp_clean_themes_cache', 9, 0 );\n"
			. "\t\tob_start( null, 0, PHP_OUTPUT_HANDLER_FLUSHABLE );\n"
			. "\t\tob_start();\n"
			. "\t\t\$GLOBALS['ran_wp_branch_updater_ob_peak'] = ob_get_level();\n"
			. "\t\tif ( 'noop' !== ( \$GLOBALS['ran_wp_branch_updater_ob_mode'] ?? 'ok' ) ) {\n"
			. "\t\t\t( \$GLOBALS['ran_wp_branch_updater_ob_admit'] )( \$this, array( 'type' => 'theme', 'action' => 'update', 'theme' => \$theme ) );\n"
			. "\t\t}\n"
			. "\t\tdo_action( 'upgrader_process_complete', \$this, array( 'type' => 'theme', 'action' => 'update', 'theme' => \$theme ) );\n"
			. "\t\treturn true;\n"
			. "\t}\n"
			. "}\n"
		);
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		if ( 'theme' === $ob_type && 'install' === $ob_action ) {
			$pre_hook               = new WP_Hook();
			$pre_hook->callbacks[9] = array(
				'wp_clean_themes_cache' => array(
					'function'      => static function (): void {},
					'accepted_args' => 2,
				),
			);
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Model pre-existing priority-9 wp_clean_themes_cache registration before theme install.
			$GLOBALS['wp_filter'] = array( 'upgrader_process_complete' => $pre_hook );
		}
		$ob_db          = new WordPressDatabaseStub();
		$ob_db->inserts = array( 1 );
		$ob_db->deletes = array( 1 );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI child fixture models WordPress $wpdb global.
		$GLOBALS['wpdb'] = $ob_db;
		$ob_target       = new BranchTarget( $ob_type, 'demo', $ob_action, 'demo', 'update' === $ob_action ? ( 'plugin' === $ob_type ? 'demo/demo.php' : 'demo' ) : null );
		$ob_zip          = $workspace->make_zip( 'plugin' === $ob_type ? $plugin_entries : $theme_entries );
		$ob_host         = new ConfigurableBranchHost(
			static function () use ( $ob_zip, $ob_target, $root ): PreparedArchive {
				$provider = new GitHubFixtureProvider( $ob_zip, 'abc123' );
				return PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $ob_target, $root . '/custody' );
			},
			read_target: static function ( string $phase ) use ( $ob_target, $ob_mode ): ?array {
				if ( 'install' === $ob_target->operation && 'installed' !== $phase ) {
					return null;
				}
				// In noop mode the package version on disk is unchanged across commits (1.2.3 == archive 1.2.3) so postcondition alone cannot detect a skipped update.
				$version = 'noop' === $ob_mode ? '1.2.3' : ( 'installed' === $phase ? '1.2.3' : '1.0.0' );
				return array(
					'identifier' => 'plugin' === $ob_target->package_type ? 'demo/demo.php' : 'demo',
					'version'    => $version,
					'active'     => false,
				);
			},
			lock: new WordPressUpdaterLock(),
		);
		$notices         = 0;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Count any E_NOTICE or E_DEPRECATED emitted during skin assignment and output-buffer cleanup.
		set_error_handler(
			static function () use ( &$notices ): bool {
				++$notices;
				return true;
			}
		);
		set_time_limit( 3 );
		$ob_out = ( new BranchDeploymentRunner( new WordPressCorePackageExecutor(), ABSPATH . '.maintenance', static fn (): string => $root . '/absent' ) )->run( $ob_target, $ob_host );
		restore_error_handler();

		$remaining_upgrader_filters = 0;
		foreach ( array( 'upgrader_source_selection', 'upgrader_post_install', 'upgrader_clear_destination' ) as $check_hook ) {
			$remaining_upgrader_filters += count( WordPressStubState::filter_callbacks( $check_hook ) );
		}
		$theme_cache_args_after = WordPressStubState::action_accepted_args( 'upgrader_process_complete', 'wp_clean_themes_cache', 9 ) ?? -1;
		$theme_cache_remaining  = 9 === has_action( 'upgrader_process_complete', 'wp_clean_themes_cache' ) ? 1 : 0;
		$peak                   = is_int( $GLOBALS['ran_wp_branch_updater_ob_peak'] ?? null ) ? $GLOBALS['ran_wp_branch_updater_ob_peak'] : -1;
		$after_level            = ob_get_level();
		$leftovers              = glob( $root . '/custody/*' );
		$summary                = implode(
			',',
			array(
				$ob_out instanceof Outcome ? $ob_out->value : $ob_out,
				$peak - $after_level,
				$notices,
				$ob_db->delete_query_count(),
				is_array( $leftovers ) && array() !== $leftovers ? 1 : 0,
				$remaining_upgrader_filters,
				$theme_cache_remaining,
				$theme_cache_args_after,
				null !== $ob_host->reason ? $ob_host->reason->value : '-',
				$ob_host->detail ?? '-',
			)
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Persist child OB-cleanup summary before non-removable buffer prevents stdout flush.
		file_put_contents( $report, $summary );
		return;
	}

	if ( str_starts_with( $mode_arg, '--fatal-probe=' ) ) {
		$probe_mode        = substr( $mode_arg, strlen( '--fatal-probe=' ) );
		$probe_db          = new WordPressDatabaseStub();
		$probe_db->inserts = array( 1 );
		$probe_db->deletes = array( 1 );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI child fixture models WordPress $wpdb global.
		$GLOBALS['wpdb']                     = $probe_db;
		$probe_upgrader                      = new FatalUpgraderStub();
		$probe_upgrader->restore_should_fail = ( 'fail' === $probe_mode );
		$probe_upgrader->restore_should_exit = ( 'mid_finalize' === $probe_mode );
		$probe_upgrader->delete_should_exit  = ( 'mid_delete' === $probe_mode );
		$probe_live_dir                      = $workspace->make_dir( 'wp/wp-content/plugins/demo' );

		register_shutdown_function(
			static function () use ( $probe_upgrader, $probe_db, $report, $root, $workspace ): void {
				WordPressStubState::do_action( 'shutdown' );
				$remaining_custody = glob( $root . '/custody/*' );
				$summary           = implode(
					',',
					array(
						$probe_upgrader->restore_calls,
						$probe_upgrader->delete_calls,
						is_file( ABSPATH . '.maintenance' ) ? 1 : 0,
						is_array( $remaining_custody ) && array() !== $remaining_custody ? 1 : 0,
						$probe_db->delete_query_count(),
						implode( '>', $probe_upgrader->events ),
					)
				);
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Persist child shutdown summary for parent assertion.
				file_put_contents( $report, $summary );
				$workspace->cleanup();
			}
		);

		$probe_target = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php' );
		$probe_zip    = $workspace->make_zip( $plugin_entries );
		$probe_exec   = new WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path ) use ( $probe_upgrader, $probe_mode, $probe_live_dir, $admit_source ): mixed {
				unset( $action, $type );
				$extra = array( 'plugin' => 'demo/demo.php' );
				WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, $probe_upgrader, $extra );
				$admit_source( $probe_upgrader, $extra );
				// Simulate WordPress Core scheduling delete_temp_backup at shutdown:100 after move_to_temp_backup_dir().
				WordPressStubState::add_action( 'shutdown', array( $probe_upgrader, 'delete_temp_backup' ), 100, 0 );
				if ( 'mid_delete' === $probe_mode ) {
					// Simulate a healthy update that completes and only dies during best-effort delete_temp_backup() cleanup.
					WordPressStubState::do_action(
						'upgrader_process_complete',
						$probe_upgrader,
						array(
							'type'    => 'plugin',
							'action'  => 'update',
							'bulk'    => true,
							'plugins' => array( 'demo/demo.php' ),
						)
					);
					return true;
				}
				if ( 'mid_finalize' === $probe_mode ) {
					// Simulate bulk_upgrade() returning WP_Error after clearing .maintenance and scheduling shutdown:10 restore, then crashing mid-restore inside finalize_temp_backup().
					WordPressStubState::add_action( 'shutdown', array( $probe_upgrader, 'restore_temp_backup' ), 10, 0 );
					$probe_upgrader->seed_temp_backups(
						array(
							array(
								'slug' => 'demo',
								'src'  => WP_PLUGIN_DIR,
								'dir'  => 'plugins',
							),
						)
					);
					return new WP_Error( 'copy_failed', 'simulated copy failure before mid-restore crash' );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate WordPress enabling .maintenance before abrupt termination.
				file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . ';' );
				if ( 'missing_target' === $probe_mode ) {
					// Simulate crash after Core moved the live plugin directory away but before appending $temp_backups[].
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Simulate live plugin directory already moved before temp_backups[] push.
					rmdir( $probe_live_dir );
					exit( 1 );
				}
				$probe_upgrader->seed_temp_backups(
					array(
						array(
							'slug' => 'demo',
							'src'  => WP_PLUGIN_DIR,
							'dir'  => 'plugins',
						),
					)
				);
				if ( 'timeout' === $probe_mode ) {
					// Trigger a genuine PHP engine max_execution_time fatal error (CPU-bound so Linux ITIMER_PROF fires reliably in 1s).
					set_time_limit( 1 );
					$digest = 'spin';
					for ( $spin = 0; $spin < 100000000; ++$spin ) {
						$digest = hash( 'sha256', $digest );
					}
					exit( 0 === strlen( $digest ) ? 0 : 1 );
				}
				exit( 1 );
			}
		);
		$probe_host   = new ConfigurableBranchHost(
			static function () use ( $probe_zip, $probe_target, $root ): PreparedArchive {
				$provider = new GitHubFixtureProvider( $probe_zip, 'abc123' );
				return PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $probe_target, $root . '/custody' );
			},
			read_target: static fn (): array => array(
				'identifier' => 'demo/demo.php',
				'version'    => '1.0.0',
				'active'     => true,
			),
			lock: new WordPressUpdaterLock(),
		);
		( new BranchDeploymentRunner( $probe_exec, ABSPATH . '.maintenance', static fn (): string => $root . '/plugins/demo' ) )->run( $probe_target, $probe_host );
	}
} )();
