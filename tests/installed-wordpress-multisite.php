<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;
use RuntimeException;
use WP_Error;
use ZipArchive;

/** Real Multisite WordPress proof covering plugins, themes, child themes, locking, switch refusal, and crash recovery. */
final class InstalledWordPressMultisiteProof {
	private int $subsite_id;
	private string $staging;

	public function __construct( int $subsite_id ) {
		$this->subsite_id = $subsite_id;
		$this->staging    = get_temp_dir() . 'ran-branch-ms-proof-custody';
	}

	public static function check( bool $condition, string $message ): void {
		if ( ! $condition ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion identifies the failing Multisite integration boundary, not HTML output.
			throw new RuntimeException( $message );
		}
	}

	public function run(): void {
		$this->plugin_lifecycle();
		$this->theme_and_child_theme_lifecycle();
		$this->cross_blog_locking_and_switch_refusal();
		$this->multisite_crash_recovery();
	}

	private function plugin_lifecycle(): void {
		$runner     = new BranchDeploymentRunner();
		$slug       = 'ran-ms-plugin';
		$identifier = $slug . '/' . $slug . '.php';
		$v1         = $this->make_plugin_zip( $slug, "<?php\n/*\nPlugin Name: Multisite Proof Plugin\nVersion: 1.0.0\n*/\n" );
		$v2         = $this->make_plugin_zip( $slug, "<?php\n/*\nPlugin Name: Multisite Proof Plugin\nVersion: 2.0.0\n*/\n" );
		$v3         = $this->make_plugin_zip( $slug, "<?php\n/*\nPlugin Name: Multisite Proof Plugin\nVersion: 3.0.0\n*/\n" );
		$v4         = $this->make_plugin_zip( $slug, "<?php\n/*\nPlugin Name: Multisite Proof Plugin\nVersion: 4.0.0\n*/\n" );
		try {
			// 1. Fresh install stays inactive on both main site and network.
			$res = $runner->deploy_plugin( $slug, 'ms-p-1', $this->copy_zip( $v1 ), new BranchDeploymentOptions( operation: 'install', staging_directory: $this->staging, subdirectory: $slug ) );
			self::check( Outcome::DEPLOYED === $res['outcome'] && ! is_plugin_active( $identifier ) && ! is_plugin_active_for_network( $identifier ), 'Multisite plugin install must succeed and remain inactive.' );

			// 2. Inactive update succeeds and stays inactive.
			$res = $runner->deploy_plugin( $identifier, 'ms-p-2', $this->copy_zip( $v2 ), new BranchDeploymentOptions( staging_directory: $this->staging, subdirectory: $slug ) );
			self::check( Outcome::DEPLOYED === $res['outcome'] && ! is_plugin_active( $identifier ) && ! is_plugin_active_for_network( $identifier ), 'Inactive Multisite plugin update must succeed.' );
			self::check( '2.0.0' === get_plugin_data( WP_PLUGIN_DIR . '/' . $identifier, false, false )['Version'], 'Inactive plugin must reach v2.0.0.' );

			// 3. Subsite-only-active plugin update preserves subsite active state and non-network-active state.
			switch_to_blog( $this->subsite_id );
			try {
				$activated = activate_plugin( $identifier, '', false );
				self::check( null === $activated && is_plugin_active( $identifier ) && ! is_plugin_active_for_network( $identifier ), 'Plugin must activate on subsite only.' );
			} finally {
				restore_current_blog();
			}
			self::check( ! is_plugin_active( $identifier ) && ! is_plugin_active_for_network( $identifier ), 'Subsite-only plugin must stay inactive on main site.' );
			$res = $runner->deploy_plugin( $identifier, 'ms-p-3', $this->copy_zip( $v3 ), new BranchDeploymentOptions( staging_directory: $this->staging, subdirectory: $slug ) );
			self::check( Outcome::DEPLOYED === $res['outcome'] && '3.0.0' === get_plugin_data( WP_PLUGIN_DIR . '/' . $identifier, false, false )['Version'], 'Subsite-only-active plugin update must reach v3.0.0.' );
			switch_to_blog( $this->subsite_id );
			try {
				self::check( is_plugin_active( $identifier ) && ! is_plugin_active_for_network( $identifier ), 'Subsite-only plugin must remain active on subsite after update.' );
				deactivate_plugins( $identifier, true, false );
			} finally {
				restore_current_blog();
			}

			// 4. Network-active plugin update preserves network_active and issues zero HTTP loopback calls.
			$net_act = activate_plugin( $identifier, '', true );
			self::check( null === $net_act && is_plugin_active_for_network( $identifier ), 'Plugin must network-activate cleanly.' );
			$http_calls = 0;
			$block_http = static function () use ( &$http_calls ): WP_Error {
				++$http_calls;
				return new WP_Error( 'http_blocked', 'Direct upgrader must not issue loopback HTTP calls.' );
			};
			add_filter( 'pre_http_request', $block_http, 10, 0 );
			try {
				$res = $runner->deploy_plugin( $identifier, 'ms-p-4', $this->copy_zip( $v4 ), new BranchDeploymentOptions( staging_directory: $this->staging, subdirectory: $slug ) );
				self::check( Outcome::DEPLOYED === $res['outcome'] && 0 === $http_calls && is_plugin_active_for_network( $identifier ), 'Network-active plugin update must succeed with zero HTTP calls and preserve network_active.' );
				self::check( '4.0.0' === get_plugin_data( WP_PLUGIN_DIR . '/' . $identifier, false, false )['Version'], 'Network-active plugin must reach v4.0.0.' );
			} finally {
				remove_filter( 'pre_http_request', $block_http, 10 );
			}
			self::check( false === get_option( 'auto_updater.lock' ) && ! file_exists( ABSPATH . '.maintenance' ), 'Plugin updates must leave no lock or .maintenance.' );
		} finally {
			deactivate_plugins( $identifier, true, true );
			wp_delete_file( $v1 );
			wp_delete_file( $v2 );
			wp_delete_file( $v3 );
			wp_delete_file( $v4 );
			$this->remove_dir( WP_PLUGIN_DIR . '/' . $slug );
			wp_clean_plugins_cache( false );
		}
	}

	private function theme_and_child_theme_lifecycle(): void {
		$runner      = new BranchDeploymentRunner();
		$parent_slug = 'ran-ms-parent-theme';
		$child_slug  = 'ran-ms-child-theme';
		$stale_slug  = 'ran-ms-stale-theme';
		$p1          = $this->make_theme_zip( $parent_slug, "/*\nTheme Name: Multisite Parent\nVersion: 1.0.0\n*/\n" );
		$p2          = $this->make_theme_zip( $parent_slug, "/*\nTheme Name: Multisite Parent\nVersion: 2.0.0\n*/\n" );
		$c1          = $this->make_theme_zip( $child_slug, "/*\nTheme Name: Multisite Child\nTemplate: {$parent_slug}\nVersion: 1.0.0\n*/\n" );
		$c2          = $this->make_theme_zip( $child_slug, "/*\nTheme Name: Multisite Child\nTemplate: {$parent_slug}\nVersion: 2.0.0\n*/\n" );
		$s1          = $this->make_theme_zip( $stale_slug, "/*\nTheme Name: Stale Allowed Theme\nVersion: 1.0.0\n*/\n" );
		try {
			// 1. Child theme install with missing parent is refused pre-lock.
			$missing_parent = $runner->deploy_theme( $child_slug, 'ms-c-missing', $this->copy_zip( $c1 ), new BranchDeploymentOptions( operation: 'install', staging_directory: $this->staging, subdirectory: $child_slug ) );
			self::check( Outcome::PREFLIGHT_FAILED === $missing_parent['outcome'] && 'theme_parent_missing' === $missing_parent['detail'], 'Child theme with missing parent must refuse pre-lock on Multisite.' );

			// 2. Install parent + child themes, network-enable both, activate child ONLY on subsite (blog 2).
			$res = $runner->deploy_theme( $parent_slug, 'ms-p-1', $this->copy_zip( $p1 ), new BranchDeploymentOptions( operation: 'install', staging_directory: $this->staging, subdirectory: $parent_slug ) );
			self::check( Outcome::DEPLOYED === $res['outcome'], 'Parent theme must install on Multisite.' );
			$res = $runner->deploy_theme( $child_slug, 'ms-c-1', $this->copy_zip( $c1 ), new BranchDeploymentOptions( operation: 'install', staging_directory: $this->staging, subdirectory: $child_slug ) );
			self::check( Outcome::DEPLOYED === $res['outcome'], 'Child theme must install once parent exists.' );

			\WP_Theme::network_enable_theme( array( $parent_slug, $child_slug ) );
			switch_to_blog( $this->subsite_id );
			try {
				switch_theme( $child_slug );
				self::check( get_stylesheet() === $child_slug && get_template() === $parent_slug, 'Subsite must activate child theme.' );
			} finally {
				restore_current_blog();
			}
			self::check( get_stylesheet() !== $child_slug && get_stylesheet() !== $parent_slug, 'Main site must NOT use the subsite-active themes.' );

			// 3. Updating subsite-active child and parent themes must enter network-wide .maintenance during swap and preserve allowedthemes.
			foreach ( array(
				array( $child_slug, $c2 ),
				array( $parent_slug, $p2 ),
			) as [$theme_slug, $zip_path] ) {
				$maint_during_swap = false;
				$observe_clear     = static function ( mixed $removed, string $local_dest, string $remote_dest, array $extra ) use ( $theme_slug, &$maint_during_swap ): mixed {
					unset( $local_dest, $remote_dest );
					if ( ( $extra['theme'] ?? null ) === $theme_slug ) {
						$maint_during_swap = is_file( ABSPATH . '.maintenance' );
					}
					return $removed;
				};
				add_filter( 'upgrader_clear_destination', $observe_clear, 5, 4 );
				try {
					$res = $runner->deploy_theme( $theme_slug, 'ms-t-2', $this->copy_zip( $zip_path ), new BranchDeploymentOptions( staging_directory: $this->staging, subdirectory: $theme_slug ) );
				} finally {
					remove_filter( 'upgrader_clear_destination', $observe_clear, 5 );
				}
				self::check( Outcome::DEPLOYED === $res['outcome'], 'Multisite theme update must deploy cleanly for ' . $theme_slug );
				self::check( $maint_during_swap, 'Multisite subsite-active theme update must activate .maintenance during directory swap for ' . $theme_slug );
				self::check( ! file_exists( ABSPATH . '.maintenance' ), '.maintenance must be removed after Multisite theme update for ' . $theme_slug );
				wp_clean_themes_cache( false );
				$allowed = get_site_option( 'allowedthemes' );
				self::check( '2.0.0' === wp_get_theme( $theme_slug )->get( 'Version' ) && is_array( $allowed ) && ! empty( $allowed[ $theme_slug ] ), 'Theme must reach v2.0.0 and preserve allowedthemes for ' . $theme_slug );
			}

			// 4. Pre-existing stale allowedthemes entry on a fresh theme install must NOT false-positive ACTIVATION_STATE_CHANGED.
			$allowed_before                = get_site_option( 'allowedthemes' );
			$allowed_before                = is_array( $allowed_before ) ? $allowed_before : array();
			$allowed_before[ $stale_slug ] = true;
			update_site_option( 'allowedthemes', $allowed_before );
			$stale_res = $runner->deploy_theme( $stale_slug, 'ms-stale-1', $this->copy_zip( $s1 ), new BranchDeploymentOptions( operation: 'install', staging_directory: $this->staging, subdirectory: $stale_slug ) );
			self::check( Outcome::DEPLOYED === $stale_res['outcome'], 'Fresh theme install with pre-existing stale allowedthemes entry must return DEPLOYED without false-positive ACTIVATION_STATE_CHANGED.' );
		} finally {
			\WP_Theme::network_disable_theme( array( $parent_slug, $child_slug, $stale_slug ) );
			wp_delete_file( $p1 );
			wp_delete_file( $p2 );
			wp_delete_file( $c1 );
			wp_delete_file( $c2 );
			wp_delete_file( $s1 );
			foreach ( array( $child_slug, $parent_slug, $stale_slug ) as $slug ) {
				$this->remove_dir( get_theme_root() . '/' . $slug );
			}
			wp_clean_themes_cache( false );
		}
	}

	private function cross_blog_locking_and_switch_refusal(): void {
		$lock1 = new WordPressUpdaterLock();
		$lock2 = new WordPressUpdaterLock();
		$token = $lock1->acquire();
		try {
			// Verify main-site options cache sees the acquired token, and subsite blog 2 sees contention against the exact same main-site row.
			self::check( get_option( 'auto_updater.lock' ) === $token, 'Main site must see acquired auto_updater.lock in options cache.' );
			switch_to_blog( $this->subsite_id );
			try {
				self::check( ms_is_switched(), 'Subsite context must report ms_is_switched() === true.' );
				$contended = false;
				try {
					$lock2->acquire();
				} catch ( BranchFailure $err ) {
					$contended = ! $err->ambiguous && FailureReason::LOCK_HELD === $err->reason;
				}
				self::check( $contended && $lock2->current_token() === $token, 'Subsite must contend against main-site auto_updater.lock.' );

				// Deployment while ms_is_switched() is true must refuse pre-lock with POLICY_BLOCKED before download.
				$downloaded = false;
				$runner     = new BranchDeploymentRunner();
				$res        = $runner->deploy_plugin(
					'ran-ms-switched',
					'ms-switched',
					static function () use ( &$downloaded ): void {
						$downloaded = true;
					},
					new BranchDeploymentOptions( operation: 'install', staging_directory: $this->staging )
				);
				self::check( Outcome::POLICY_BLOCKED === $res['outcome'] && ! $downloaded, 'deploy_plugin() under switch_to_blog() must fail pre-lock with POLICY_BLOCKED.' );
			} finally {
				restore_current_blog();
			}
		} finally {
			self::check( $lock1->release( $token ), 'Main-site owner must release its exact lock token.' );
		}
		self::check( false === get_option( 'auto_updater.lock' ) && null === $lock2->current_token(), 'Releasing auto_updater.lock must invalidate main-site options cache.' );

		// Subsite can acquire/release on main site table and invalidate main site cache.
		switch_to_blog( $this->subsite_id );
		try {
			$sub_token = $lock2->acquire();
			self::check( $lock2->release( $sub_token ), 'Subsite lock acquisition and exact release must succeed against main-site row.' );
		} finally {
			restore_current_blog();
		}
		self::check( false === get_option( 'auto_updater.lock' ), 'Main-site options cache must stay clean after subsite release.' );
	}

	private function multisite_crash_recovery(): void {
		$runner     = new BranchDeploymentRunner();
		$slug       = 'ran-ms-crash-plugin';
		$identifier = $slug . '/' . $slug . '.php';
		$v1         = $this->make_plugin_zip( $slug, "<?php\n/*\nPlugin Name: Multisite Crash Proof\nVersion: 1.0.0\n*/\nfunction ran_branch_ms_crash_version(): string { return '1.0.0'; }\n" );
		$v2         = $this->make_plugin_zip( $slug, "<?php\n/*\nPlugin Name: Multisite Crash Proof\nVersion: 2.0.0\n*/\nfunction ran_branch_ms_crash_version(): string { return '2.0.0'; }\n" );
		$v3         = $this->make_plugin_zip( $slug, "<?php\n/*\nPlugin Name: Multisite Crash Proof\nVersion: 3.0.0\n*/\nfunction ran_branch_ms_crash_version(): string { return '3.0.0'; }\n" );
		$backup_dir = WP_CONTENT_DIR . '/upgrade-temp-backup/plugins/' . $slug;
		try {
			$res = $runner->deploy_plugin( $slug, 'ms-crash-1', $this->copy_zip( $v1 ), new BranchDeploymentOptions( operation: 'install', staging_directory: $this->staging, subdirectory: $slug ) );
			self::check( Outcome::DEPLOYED === $res['outcome'], 'Crash-proof v1.0.0 must install on Multisite.' );
			self::check( null === activate_plugin( $identifier, '', true ) && is_plugin_active_for_network( $identifier ), 'Crash-proof v1.0.0 must network-activate.' );
			self::check( 'healthy:1.0.0' === self::run_child_probe( array( '--boot-check' ) ), 'Fresh Multisite boot must load network-active v1.0.0.' );

			// 1. Synchronous post-move restore under auto_updater.lock on Multisite.
			$fail_postmove = static function ( mixed $result, array $extra ) use ( $identifier ): mixed {
				return ( $extra['plugin'] ?? null ) === $identifier ? new WP_Error( 'copy_failed', 'controlled ms post-move failure' ) : $result;
			};
			add_filter( 'upgrader_install_package_result', $fail_postmove, 10, 2 );
			try {
				$post = $runner->deploy_plugin( $identifier, 'ms-crash-2', $this->copy_zip( $v2 ), new BranchDeploymentOptions( staging_directory: $this->staging, subdirectory: $slug ) );
				self::check( Outcome::UPGRADER_FAILED === $post['outcome'] && 'copy_failed' === $post['detail'], 'Post-move failure on Multisite must restore synchronously and return UPGRADER_FAILED/copy_failed.' );
				self::check( ! is_dir( $backup_dir ) && false === get_option( 'auto_updater.lock' ) && ! file_exists( ABSPATH . '.maintenance' ), 'Post-move rollback must clean backup, lock, and .maintenance.' );
				self::check( is_plugin_active_for_network( $identifier ) && 'healthy:1.0.0' === self::run_child_probe( array( '--boot-check' ) ), 'Network-active v1.0.0 must stay intact and boot healthy after synchronous rollback.' );
			} finally {
				remove_filter( 'upgrader_install_package_result', $fail_postmove, 10 );
			}

			// 2. Clean upgrade to v2.0.0, then child-process abrupt mid-update fatal crash to v3.0.0.
			$up = $runner->deploy_plugin( $identifier, 'ms-crash-2-ok', $this->copy_zip( $v2 ), new BranchDeploymentOptions( staging_directory: $this->staging, subdirectory: $slug ) );
			self::check( Outcome::DEPLOYED === $up['outcome'] && 'healthy:2.0.0' === self::run_child_probe( array( '--boot-check' ) ), 'Multisite network-active plugin must upgrade cleanly to v2.0.0.' );

			$receipt      = get_temp_dir() . 'ran-branch-ms-crash-receipt-' . wp_generate_uuid4() . '.txt';
			$crash_status = 0;
			try {
				self::run_child_probe( array( '--fatal-crash-probe', $identifier, $slug, $v3, $this->staging, $receipt ), true, $crash_status );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local crash-hook receipt written before controlled exit.
				$body = is_file( $receipt ) ? trim( (string) file_get_contents( $receipt ) ) : '';
				self::check( 1 === $crash_status && 'crash_hook_reached' === $body, 'Multisite fatal crash probe must reach upgrader_clear_destination and exit 1.' );
				self::check( false === get_option( 'auto_updater.lock' ) && ! file_exists( ABSPATH . '.maintenance' ) && ! is_dir( $backup_dir ), 'Multisite shutdown recovery must restore backup, clear .maintenance, and release auto_updater.lock.' );
				self::check( array() === glob( $this->staging . '/*' ), 'Multisite shutdown recovery must unlink staged archive.' );
				wp_clean_plugins_cache( false );
				self::check( is_plugin_active_for_network( $identifier ) && 'healthy:2.0.0' === self::run_child_probe( array( '--boot-check' ) ), 'Multisite site must boot healthy at network-active v2.0.0 after mid-update fatal crash.' );
			} finally {
				if ( is_file( $receipt ) ) {
					wp_delete_file( $receipt );
				}
			}
		} finally {
			deactivate_plugins( $identifier, true, true );
			wp_delete_file( $v1 );
			wp_delete_file( $v2 );
			wp_delete_file( $v3 );
			$this->remove_dir( WP_PLUGIN_DIR . '/' . $slug );
			wp_clean_plugins_cache( false );
		}
	}

	private function make_plugin_zip( string $slug, string $body ): string {
		$source = wp_tempnam( 'branch-ms-plugin.zip' );
		$zip    = new ZipArchive();
		self::check( true === $zip->open( $source, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Plugin ZIP must open.' );
		$zip->addFromString( 'repository/' . $slug . '/' . $slug . '.php', $body );
		$zip->close();
		return $source;
	}

	private function make_theme_zip( string $slug, string $style_css ): string {
		$source = wp_tempnam( 'branch-ms-theme.zip' );
		$zip    = new ZipArchive();
		self::check( true === $zip->open( $source, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Theme ZIP must open.' );
		$zip->addFromString( 'repository/' . $slug . '/style.css', $style_css );
		$zip->addFromString( 'repository/' . $slug . '/index.php', '<?php // Multisite theme fixture.' );
		$zip->close();
		return $source;
	}

	/** @return \Closure(string, int): void */
	private function copy_zip( string $source ): \Closure {
		return static function ( string $destination, int $maximum_bytes ) use ( $source ): void {
			self::check( filesize( $source ) <= $maximum_bytes && copy( $source, $destination ), 'Copy Multisite fixture into custody.' );
		};
	}

	private function remove_dir( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean disposable Multisite fixture tree.
			( $entry->isLink() || ! $entry->isDir() ) ? unlink( $entry->getPathname() ) : rmdir( $entry->getPathname() );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean disposable Multisite fixture directory.
		rmdir( $directory );
	}

	/**
	 * @param list<string> $arguments
	 * @param-out int      $exit_status
	 */
	private static function run_child_probe( array $arguments, bool $allow_nonzero = false, ?int &$exit_status = null ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Fresh child PHP process proves Multisite boot and mid-update crash recovery.
		$process = proc_open(
			array_merge( array( PHP_BINARY, __FILE__ ), $arguments ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'Cannot start child Multisite WordPress probe.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close unused stdin pipe.
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close stdout pipe.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close stderr pipe.
		fclose( $pipes[2] );
		$status      = proc_close( $process );
		$exit_status = $status;
		if ( ! $allow_nonzero && 0 !== $status ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI proof diagnostics only.
			throw new RuntimeException( 'Child Multisite probe failed with exit ' . $status . ': ' . ( is_string( $stderr ) ? trim( $stderr ) : '' ) );
		}
		return is_string( $stdout ) ? trim( $stdout ) : '';
	}
}

$ran_wp_branch_updater_site = getenv( 'RAN_BRANCH_WORDPRESS_PATH' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local disposable-site marker before loading WordPress.
if ( ! is_string( $ran_wp_branch_updater_site ) || '1' !== getenv( 'RAN_BRANCH_DISPOSABLE' ) || '1' !== getenv( 'WP_MULTISITE' ) || ! is_file( $ran_wp_branch_updater_site . '/.ran-branch-disposable' ) || 'RAN Branch disposable site' !== trim( (string) file_get_contents( $ran_wp_branch_updater_site . '/.ran-branch-disposable' ) ) ) {
	throw new RuntimeException( 'A marked disposable Multisite WordPress site with WP_MULTISITE=1 is required.' );
}
// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- Seed HTTP_HOST for CLI Multisite bootstrap.
$_SERVER['HTTP_HOST'] = 'localhost';
// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- Seed REQUEST_URI for CLI Multisite bootstrap.
$_SERVER['REQUEST_URI']     = '/';
$ran_wp_branch_updater_args = is_array( $argv ?? null ) ? $argv : array();
$ran_wp_branch_updater_mode = $ran_wp_branch_updater_args[1] ?? null;
require $ran_wp_branch_updater_site . '/wp-load.php';
if ( '--boot-check' === $ran_wp_branch_updater_mode ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Closed CLI probe output.
	echo function_exists( 'ran_branch_ms_crash_version' ) ? 'healthy:' . ran_branch_ms_crash_version() . "\n" : "missing\n";
	return;
}
require dirname( __DIR__ ) . '/vendor/autoload.php';
InstalledWordPressMultisiteProof::check(
	is_multisite()
		&& realpath( ABSPATH ) === realpath( $ran_wp_branch_updater_site )
		&& ! is_link( $ran_wp_branch_updater_site )
		&& realpath( WP_CONTENT_DIR ) === realpath( $ran_wp_branch_updater_site . '/wp-content' )
		&& ! is_link( WP_CONTENT_DIR )
		&& 'http://localhost' === untrailingslashit( home_url() ),
	'Proof requires an exact disposable Multisite WordPress installation at http://localhost.'
);
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/theme.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
if ( '--fatal-crash-probe' === $ran_wp_branch_updater_mode ) {
	$ran_wp_branch_updater_id      = is_string( $ran_wp_branch_updater_args[2] ?? null ) ? $ran_wp_branch_updater_args[2] : '';
	$ran_wp_branch_updater_slug    = is_string( $ran_wp_branch_updater_args[3] ?? null ) ? $ran_wp_branch_updater_args[3] : '';
	$ran_wp_branch_updater_zip     = is_string( $ran_wp_branch_updater_args[4] ?? null ) ? $ran_wp_branch_updater_args[4] : '';
	$ran_wp_branch_updater_staging = is_string( $ran_wp_branch_updater_args[5] ?? null ) ? $ran_wp_branch_updater_args[5] : '';
	$ran_wp_branch_updater_receipt = is_string( $ran_wp_branch_updater_args[6] ?? null ) ? $ran_wp_branch_updater_args[6] : '';
	add_filter(
		'upgrader_clear_destination',
		static function ( mixed $removed, string $local_destination, string $remote_destination, array $extra ) use ( $ran_wp_branch_updater_id, $ran_wp_branch_updater_receipt ): mixed {
			unset( $removed, $local_destination, $remote_destination );
			if ( ( $extra['plugin'] ?? null ) === $ran_wp_branch_updater_id ) {
				if ( '' !== $ran_wp_branch_updater_receipt ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Record crash-hook receipt immediately before controlled abrupt termination.
					file_put_contents( $ran_wp_branch_updater_receipt, 'crash_hook_reached' );
				}
				exit( 1 );
			}
			return true;
		},
		20,
		4
	);
	( new BranchDeploymentRunner() )->deploy_plugin(
		$ran_wp_branch_updater_id,
		'local-ms-fatal-crash',
		static function ( string $destination ) use ( $ran_wp_branch_updater_zip ): void {
			copy( $ran_wp_branch_updater_zip, $destination );
		},
		new BranchDeploymentOptions( staging_directory: $ran_wp_branch_updater_staging, subdirectory: $ran_wp_branch_updater_slug )
	);
	return;
}
$ran_wp_branch_updater_sites = get_sites(
	array(
		'fields'       => 'ids',
		'site__not_in' => array( get_current_blog_id() ),
		'number'       => 1,
	)
);
InstalledWordPressMultisiteProof::check( is_array( $ran_wp_branch_updater_sites ) && 1 === count( $ran_wp_branch_updater_sites ) && is_int( $ran_wp_branch_updater_sites[0] ), 'Multisite proof requires at least one subsite.' );
( new InstalledWordPressMultisiteProof( $ran_wp_branch_updater_sites[0] ) )->run();
echo "PASS 1.0 Multisite Branch plugins, themes, child themes, subsite .maintenance, cross-blog lock, switch refusal, and crash recovery proofs\n";
