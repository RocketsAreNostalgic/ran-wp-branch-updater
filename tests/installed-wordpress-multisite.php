<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\Runtime\StandaloneWordPressHost;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;
use RuntimeException;
use WP_Error;
use ZipArchive;

/** Real Multisite WordPress proof covering plugins, themes, child themes, locking, switch refusal, and crash recovery. */
final class InstalledWordPressMultisiteProof {
	private string $staging;

	public function __construct( private int $subsite_id ) {
		$this->staging = get_temp_dir() . 'ran-branch-ms-proof-custody';
	}

	public static function check( bool $condition, string $message ): void {
		if ( ! $condition ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion identifies the failing Multisite integration boundary, not HTML output.
			throw new RuntimeException( $message );
		}
	}

	public function run(): void {
		$this->plugin_lifecycle();
		$this->theme_lifecycle();
		$this->cross_blog_locking_and_switch_refusal();
		$this->crash_recovery();
	}

	private function plugin_lifecycle(): void {
		$runner = new BranchDeploymentRunner();
		$slug   = 'ran-ms-plugin';
		$id     = $slug . '/' . $slug . '.php';
		$zips   = array_map( fn ( string $v ): string => $this->make_zip( array( "repository/{$slug}/{$slug}.php" => "<?php\n/*\nPlugin Name: Multisite Proof Plugin\nVersion: {$v}\n*/\n" ) ), array( '1.0.0', '2.0.0', '3.0.0', '4.0.0' ) );
		try {
			// 1. Fresh install & inactive update stay inactive on main site and network.
			self::check( Outcome::DEPLOYED === $runner->deploy_plugin( $slug, 'ms-p-1', $this->copy_zip( $zips[0] ), $this->opts( $slug, 'install' ) )['outcome'] && ! is_plugin_active( $id ) && ! is_plugin_active_for_network( $id ), 'Multisite plugin install must stay inactive.' );
			self::check( Outcome::DEPLOYED === $runner->deploy_plugin( $id, 'ms-p-2', $this->copy_zip( $zips[1] ), $this->opts( $slug ) )['outcome'] && '2.0.0' === get_plugin_data( WP_PLUGIN_DIR . '/' . $id, false, false )['Version'], 'Inactive Multisite plugin update must reach v2.0.0.' );

			// 2. Subsite-only-active update preserves subsite active state and non-network-active state.
			$this->on_subsite( fn () => self::check( null === activate_plugin( $id, '', false ) && is_plugin_active( $id ) && ! is_plugin_active_for_network( $id ), 'Plugin must activate on subsite only.' ) );
			self::check( ! is_plugin_active( $id ) && ! is_plugin_active_for_network( $id ), 'Subsite-only plugin must stay inactive on main site.' );
			self::check( Outcome::DEPLOYED === $runner->deploy_plugin( $id, 'ms-p-3', $this->copy_zip( $zips[2] ), $this->opts( $slug ) )['outcome'] && '3.0.0' === get_plugin_data( WP_PLUGIN_DIR . '/' . $id, false, false )['Version'], 'Subsite-only plugin update must reach v3.0.0.' );
			$this->on_subsite(
				function () use ( $id ): void {
					self::check( is_plugin_active( $id ) && ! is_plugin_active_for_network( $id ), 'Subsite-only plugin must stay active on subsite.' );
					deactivate_plugins( $id, true, false );
				}
			);

			// 3. Network-active update preserves network_active with zero loopback HTTP calls.
			self::check( null === activate_plugin( $id, '', true ) && is_plugin_active_for_network( $id ), 'Plugin must network-activate.' );
			$http  = 0;
			$block = static function () use ( &$http ): WP_Error {
				++$http;
				return new WP_Error( 'http_blocked', 'Direct upgrader must not issue loopback HTTP calls.' );
			};
			add_filter( 'pre_http_request', $block, 10, 0 );
			try {
				self::check( Outcome::DEPLOYED === $runner->deploy_plugin( $id, 'ms-p-4', $this->copy_zip( $zips[3] ), $this->opts( $slug ) )['outcome'] && 0 === $http && is_plugin_active_for_network( $id ) && '4.0.0' === get_plugin_data( WP_PLUGIN_DIR . '/' . $id, false, false )['Version'], 'Network-active plugin update must succeed with zero HTTP calls.' );
			} finally {
				remove_filter( 'pre_http_request', $block, 10 );
			}
			self::check( false === get_option( 'auto_updater.lock' ) && ! file_exists( ABSPATH . '.maintenance' ), 'Plugin updates must leave no lock or .maintenance.' );
		} finally {
			deactivate_plugins( $id, true, true );
			array_map( 'wp_delete_file', $zips );
			$this->remove_dir( WP_PLUGIN_DIR . '/' . $slug );
			wp_clean_plugins_cache( false );
		}
	}

	private function theme_lifecycle(): void {
		$runner = new BranchDeploymentRunner();
		$parent = 'ran-ms-parent-theme';
		$child  = 'ran-ms-child-theme';
		$stale  = 'ran-ms-stale-theme';
		$zips   = array(
			$this->make_zip(
				array(
					"repository/{$parent}/style.css" => "/*\nTheme Name: Multisite Parent\nVersion: 1.0.0\n*/\n",
					"repository/{$parent}/index.php" => '<?php // p1.',
				)
			),
			$this->make_zip(
				array(
					"repository/{$parent}/style.css" => "/*\nTheme Name: Multisite Parent\nVersion: 2.0.0\n*/\n",
					"repository/{$parent}/index.php" => '<?php // p2.',
				)
			),
			$this->make_zip(
				array(
					"repository/{$parent}/style.css" => "/*\nTheme Name: Multisite Parent\nVersion: 3.0.0\n*/\n",
					"repository/{$parent}/index.php" => '<?php // p3.',
				)
			),
			$this->make_zip(
				array(
					"repository/{$child}/style.css" => "/*\nTheme Name: Multisite Child\nTemplate: {$parent}\nVersion: 1.0.0\n*/\n",
					"repository/{$child}/index.php" => '<?php // c1.',
				)
			),
			$this->make_zip(
				array(
					"repository/{$child}/style.css" => "/*\nTheme Name: Multisite Child\nTemplate: {$parent}\nVersion: 2.0.0\n*/\n",
					"repository/{$child}/index.php" => '<?php // c2.',
				)
			),
			$this->make_zip(
				array(
					"repository/{$stale}/style.css" => "/*\nTheme Name: Stale Allowed\nVersion: 1.0.0\n*/\n",
					"repository/{$stale}/index.php" => '<?php // s1.',
				)
			),
		);
		try {
			// 1. Missing parent refused pre-lock; parent + child install cleanly and activate on subsite only.
			$missing = $runner->deploy_theme( $child, 'ms-c-0', $this->copy_zip( $zips[3] ), $this->opts( $child, 'install' ) );
			self::check( Outcome::PREFLIGHT_FAILED === $missing['outcome'] && 'theme_parent_missing' === $missing['detail'], 'Child theme with missing parent must refuse pre-lock.' );
			self::check( Outcome::DEPLOYED === $runner->deploy_theme( $parent, 'ms-p-1', $this->copy_zip( $zips[0] ), $this->opts( $parent, 'install' ) )['outcome'], 'Parent theme must install.' );
			self::check( Outcome::DEPLOYED === $runner->deploy_theme( $child, 'ms-c-1', $this->copy_zip( $zips[3] ), $this->opts( $child, 'install' ) )['outcome'], 'Child theme must install once parent exists.' );
			\WP_Theme::network_enable_theme( array( $parent, $child ) );
			$this->on_subsite(
				static function () use ( $child, $parent ): void {
					switch_theme( $child );
					self::check( get_stylesheet() === $child && get_template() === $parent, 'Subsite must activate child theme.' );
				}
			);
			self::check( get_stylesheet() !== $child && get_stylesheet() !== $parent, 'Main site must not use subsite themes.' );

			// 2. Updating subsite-active child and parent activates .maintenance during swap and preserves allowedthemes.
			foreach ( array( array( $child, $zips[4] ), array( $parent, $zips[1] ) ) as [$slug, $zip] ) {
				$maint = false;
				$obs   = static function ( mixed $removed, string $l, string $r, array $extra ) use ( $slug, &$maint ): mixed {
					unset( $l, $r );
					if ( ( $extra['theme'] ?? null ) === $slug ) {
						$maint = is_file( ABSPATH . '.maintenance' );
					}
					return $removed;
				};
				add_filter( 'upgrader_clear_destination', $obs, 5, 4 );
				try {
					$res = $runner->deploy_theme( $slug, 'ms-t-2', $this->copy_zip( $zip ), $this->opts( $slug ) );
				} finally {
					remove_filter( 'upgrader_clear_destination', $obs, 5 );
				}
				wp_clean_themes_cache( false );
				$allowed = get_site_option( 'allowedthemes' );
				self::check( Outcome::DEPLOYED === $res['outcome'] && $maint && ! file_exists( ABSPATH . '.maintenance' ) && '2.0.0' === wp_get_theme( $slug )->get( 'Version' ) && is_array( $allowed ) && ! empty( $allowed[ $slug ] ), 'Theme update must protect swap and preserve allowedthemes for ' . $slug );
			}

			// 3. Prime WP_Theme::get_allowed_on_network() static cache, drop allowedthemes mid-update -> fresh read catches ACTIVATION_STATE_CHANGED; also pin allowed_themes filter.
			\WP_Theme::get_allowed_on_network();
			$drop_cb = static function ( mixed $res, array $extra ) use ( $parent ): mixed {
				if ( ( $extra['theme'] ?? null ) === $parent ) {
					\WP_Theme::network_disable_theme( $parent );
				}
				return $res;
			};
			add_filter( 'upgrader_post_install', $drop_cb, 10, 2 );
			try {
				$dropped = $runner->deploy_theme( $parent, 'ms-p-drop', $this->copy_zip( $zips[2] ), $this->opts( $parent ) );
			} finally {
				remove_filter( 'upgrader_post_install', $drop_cb, 10 );
			}
			self::check( Outcome::ACTIVATION_STATE_CHANGED === $dropped['outcome'], 'Mid-update allowedthemes change must be detected despite WP_Theme static cache.' );
			$filter_cb = static fn ( array $themes ): array => array_merge( $themes, array( $parent => true ) );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Verify Core allowed_themes filter parity.
			add_filter( 'allowed_themes', $filter_cb, 10, 1 );
			try {
				self::check( StandaloneWordPressHost::is_theme_network_allowed( $parent ), 'allowed_themes filter must be honored by is_theme_network_allowed().' );
			} finally {
				remove_filter( 'allowed_themes', $filter_cb, 10 );
			}

			// 4. Pre-existing stale allowedthemes entry on fresh install must return DEPLOYED.
			$before           = get_site_option( 'allowedthemes' );
			$before           = is_array( $before ) ? $before : array();
			$before[ $stale ] = true;
			update_site_option( 'allowedthemes', $before );
			self::check( Outcome::DEPLOYED === $runner->deploy_theme( $stale, 'ms-stale-1', $this->copy_zip( $zips[5] ), $this->opts( $stale, 'install' ) )['outcome'], 'Fresh theme install with pre-existing allowedthemes must return DEPLOYED.' );
		} finally {
			\WP_Theme::network_disable_theme( array( $parent, $child, $stale ) );
			array_map( 'wp_delete_file', $zips );
			foreach ( array( $child, $parent, $stale ) as $slug ) {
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
			self::check( get_option( 'auto_updater.lock' ) === $token, 'Main site must see acquired auto_updater.lock.' );
			$this->on_subsite(
				function () use ( $lock2, $token ): void {
					self::check( ms_is_switched(), 'Subsite context must report ms_is_switched().' );
					$contended = false;
					try {
						$lock2->acquire();
					} catch ( BranchFailure $err ) {
						$contended = ! $err->ambiguous && FailureReason::LOCK_HELD === $err->reason;
					}
					self::check( $contended && $lock2->current_token() === $token, 'Subsite must contend against main-site auto_updater.lock.' );
					$dl  = false;
					$res = ( new BranchDeploymentRunner() )->deploy_plugin(
						'ran-ms-switched',
						'ms-sw',
						static function () use ( &$dl ): void {
							$dl = true;
						},
						$this->opts( null, 'install' )
					);
					self::check( Outcome::POLICY_BLOCKED === $res['outcome'] && ! $dl, 'deploy_plugin() under switch_to_blog() must refuse pre-lock.' );
				}
			);
		} finally {
			self::check( $lock1->release( $token ), 'Main-site owner must release its exact lock token.' );
		}
		self::check( false === get_option( 'auto_updater.lock' ) && null === $lock2->current_token(), 'Release must invalidate main-site options cache.' );
		$this->on_subsite( static fn () => self::check( $lock2->release( $lock2->acquire() ), 'Subsite acquire/release must succeed on main-site row.' ) );
		self::check( false === get_option( 'auto_updater.lock' ), 'Main-site options cache must stay clean after subsite release.' );
	}

	private function crash_recovery(): void {
		$runner     = new BranchDeploymentRunner();
		$slug       = 'ran-ms-crash-plugin';
		$id         = $slug . '/' . $slug . '.php';
		$zips       = array_map( fn ( string $v ): string => $this->make_zip( array( "repository/{$slug}/{$slug}.php" => "<?php\n/*\nPlugin Name: Multisite Crash Proof\nVersion: {$v}\n*/\nfunction ran_branch_ms_crash_version(): string { return '{$v}'; }\n" ) ), array( '1.0.0', '2.0.0', '3.0.0' ) );
		$backup_dir = WP_CONTENT_DIR . '/upgrade-temp-backup/plugins/' . $slug;
		try {
			self::check( Outcome::DEPLOYED === $runner->deploy_plugin( $slug, 'ms-c-1', $this->copy_zip( $zips[0] ), $this->opts( $slug, 'install' ) )['outcome'] && null === activate_plugin( $id, '', true ) && 'healthy:1.0.0' === self::run_child( array( '--boot-check' ) ), 'Crash fixture v1.0.0 must install, network-activate, and boot.' );

			$fail = static fn ( mixed $r, array $e ): mixed => ( $e['plugin'] ?? null ) === $id ? new WP_Error( 'copy_failed', 'controlled failure' ) : $r;
			add_filter( 'upgrader_install_package_result', $fail, 10, 2 );
			try {
				$post = $runner->deploy_plugin( $id, 'ms-c-2', $this->copy_zip( $zips[1] ), $this->opts( $slug ) );
			} finally {
				remove_filter( 'upgrader_install_package_result', $fail, 10 );
			}
			self::check( Outcome::UPGRADER_FAILED === $post['outcome'] && 'copy_failed' === $post['detail'] && ! is_dir( $backup_dir ) && false === get_option( 'auto_updater.lock' ) && ! file_exists( ABSPATH . '.maintenance' ) && is_plugin_active_for_network( $id ) && 'healthy:1.0.0' === self::run_child( array( '--boot-check' ) ), 'Sync post-move rollback must restore v1.0.0 and clean lock/.maintenance.' );

			self::check( Outcome::DEPLOYED === $runner->deploy_plugin( $id, 'ms-c-2-ok', $this->copy_zip( $zips[1] ), $this->opts( $slug ) )['outcome'] && 'healthy:2.0.0' === self::run_child( array( '--boot-check' ) ), 'Plugin must upgrade cleanly to v2.0.0.' );

			$receipt = get_temp_dir() . 'ran-branch-ms-crash-' . wp_generate_uuid4() . '.txt';
			$status  = 0;
			try {
				self::run_child( array( '--fatal-crash-probe', $id, $slug, $zips[2], $this->staging, $receipt ), true, $status );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local crash-hook receipt written before controlled exit.
				self::check( 1 === $status && is_file( $receipt ) && 'crash_hook_reached' === trim( (string) file_get_contents( $receipt ) ), 'Fatal crash probe must exit 1 after upgrader_clear_destination.' );
				wp_clean_plugins_cache( false );
				self::check( false === get_option( 'auto_updater.lock' ) && ! file_exists( ABSPATH . '.maintenance' ) && ! is_dir( $backup_dir ) && array() === glob( $this->staging . '/*' ) && is_plugin_active_for_network( $id ) && 'healthy:2.0.0' === self::run_child( array( '--boot-check' ) ), 'Shutdown recovery must restore v2.0.0, clear .maintenance/lock/staging, and boot healthy.' );
			} finally {
				if ( is_file( $receipt ) ) {
					wp_delete_file( $receipt );
				}
			}
		} finally {
			deactivate_plugins( $id, true, true );
			array_map( 'wp_delete_file', $zips );
			$this->remove_dir( WP_PLUGIN_DIR . '/' . $slug );
			wp_clean_plugins_cache( false );
		}
	}

	private function opts( ?string $subdir = null, string $op = 'update' ): BranchDeploymentOptions {
		return new BranchDeploymentOptions( operation: $op, staging_directory: $this->staging, subdirectory: $subdir );
	}

	private function on_subsite( callable $callback ): void {
		switch_to_blog( $this->subsite_id );
		try {
			$callback();
		} finally {
			restore_current_blog();
		}
	}

	/** @param array<string,string> $entries */
	private function make_zip( array $entries ): string {
		$source = wp_tempnam( 'branch-ms.zip' );
		$zip    = new ZipArchive();
		self::check( true === $zip->open( $source, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Fixture ZIP must open.' );
		foreach ( $entries as $path => $body ) {
			$zip->addFromString( $path, $body );
		}
		$zip->close();
		return $source;
	}

	/** @return \Closure(string, int): void */
	private function copy_zip( string $source ): \Closure {
		return static fn ( string $dest, int $max ) => self::check( filesize( $source ) <= $max && copy( $source, $dest ), 'Copy Multisite fixture into custody.' );
	}

	private function remove_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST ) as $e ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean disposable Multisite fixture tree.
			( $e->isLink() || ! $e->isDir() ) ? unlink( $e->getPathname() ) : rmdir( $e->getPathname() );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean disposable Multisite fixture directory.
		rmdir( $dir );
	}

	/**
	 * @param list<string> $arguments
	 * @param-out int      $exit_status
	 */
	private static function run_child( array $arguments, bool $allow_nonzero = false, ?int &$exit_status = null ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Fresh child PHP process proves Multisite boot and mid-update crash recovery.
		$proc = proc_open( array_merge( array( PHP_BINARY, __FILE__ ), $arguments ), array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'pipe', 'w' ) ), $pipes );
		if ( ! is_resource( $proc ) ) {
			throw new RuntimeException( 'Cannot start child Multisite probe.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close stdin pipe.
		fclose( $pipes[0] );
		$out = stream_get_contents( $pipes[1] );
		$err = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close stdout/stderr pipes.
		fclose( $pipes[1] ) && fclose( $pipes[2] );
		$exit_status = proc_close( $proc );
		if ( ! $allow_nonzero && 0 !== $exit_status ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI proof diagnostics only.
			throw new RuntimeException( 'Child Multisite probe failed with exit ' . $exit_status . ': ' . ( is_string( $err ) ? trim( $err ) : '' ) );
		}
		return is_string( $out ) ? trim( $out ) : '';
	}
}

$ran_wp_branch_updater_site = getenv( 'RAN_BRANCH_WORDPRESS_PATH' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local disposable-site marker before loading WordPress.
if ( ! is_string( $ran_wp_branch_updater_site ) || '1' !== getenv( 'RAN_BRANCH_DISPOSABLE' ) || '1' !== getenv( 'WP_MULTISITE' ) || ! is_file( $ran_wp_branch_updater_site . '/.ran-branch-disposable' ) || 'RAN Branch disposable site' !== trim( (string) file_get_contents( $ran_wp_branch_updater_site . '/.ran-branch-disposable' ) ) ) {
	throw new RuntimeException( 'A marked disposable Multisite WordPress site with WP_MULTISITE=1 is required.' );
}
// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- Seed HTTP_HOST/REQUEST_URI for CLI Multisite bootstrap.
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
InstalledWordPressMultisiteProof::check( is_multisite() && realpath( ABSPATH ) === realpath( $ran_wp_branch_updater_site ) && ! is_link( $ran_wp_branch_updater_site ) && realpath( WP_CONTENT_DIR ) === realpath( $ran_wp_branch_updater_site . '/wp-content' ) && ! is_link( WP_CONTENT_DIR ) && 'http://localhost' === untrailingslashit( home_url() ), 'Proof requires an exact disposable Multisite site at http://localhost.' );
foreach ( array( 'file.php', 'plugin.php', 'theme.php', 'class-wp-upgrader.php' ) as $ran_wp_branch_updater_inc ) {
	require_once ABSPATH . 'wp-admin/includes/' . $ran_wp_branch_updater_inc;
}
if ( '--fatal-crash-probe' === $ran_wp_branch_updater_mode ) {
	list( , , $ran_wp_branch_updater_id, $ran_wp_branch_updater_slug, $ran_wp_branch_updater_zip, $ran_wp_branch_updater_staging, $ran_wp_branch_updater_receipt ) = $ran_wp_branch_updater_args;
	add_filter(
		'upgrader_clear_destination',
		static function ( mixed $r, string $l, string $rm, array $extra ) use ( $ran_wp_branch_updater_id, $ran_wp_branch_updater_receipt ): mixed {
			unset( $r, $l, $rm );
			if ( ( $extra['plugin'] ?? null ) === $ran_wp_branch_updater_id ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Record crash-hook receipt immediately before controlled abrupt termination.
				file_put_contents( (string) $ran_wp_branch_updater_receipt, 'crash_hook_reached' );
				exit( 1 );
			}
			return true;
		},
		20,
		4
	);
	( new BranchDeploymentRunner() )->deploy_plugin(
		(string) $ran_wp_branch_updater_id,
		'local-ms-fatal-crash',
		static function ( string $d ) use ( $ran_wp_branch_updater_zip ): void {
			copy( (string) $ran_wp_branch_updater_zip, $d );
		},
		new BranchDeploymentOptions( staging_directory: (string) $ran_wp_branch_updater_staging, subdirectory: (string) $ran_wp_branch_updater_slug )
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
