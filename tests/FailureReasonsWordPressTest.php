<?php
/**
 * Unit tests for WordPressCorePackageExecutor, upgrader hooks, crash recovery, and lock guards.
 *
 * Covers UPGRADER_ERROR_CODES screening, pre_download/pre_unzip digest and polyglot checks,
 * source admission, temp-backup synchronous and fatal-shutdown recovery, and direct-filesystem guards.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use Error;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\GitHubFixtureProvider;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\Tests\Support\ConfigurableBranchHost;
use RAN\WPBranchUpdater\V1\Tests\Support\DirectFilesystemStub;
use RAN\WPBranchUpdater\V1\Tests\Support\FatalUpgraderStub;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\Tests\Support\WordPressDatabaseStub;
use RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;
use ReflectionMethod;
use RuntimeException;
use stdClass;
use Throwable;
use WP_Error;
use ZipArchive;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class FailureReasonsWordPressTest extends TestCase {
	private const PLUGIN_ENTRIES = array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\n*/\n" );

	private ?TestWorkspace $workspace = null;
	private string $root              = '';

	#[Before]
	protected function set_up(): void {
		require_once __DIR__ . '/Support/wordpress-function-stubs.php';
		WordPressStubState::reset();
		WordPressUpdaterLock::clear_retained_lock();

		if ( ! class_exists( 'WP_Upgrader', false ) ) {
			class_alias( FatalUpgraderStub::class, 'WP_Upgrader' );
		}
		if ( ! class_exists( 'WP_Filesystem_Direct', false ) ) {
			class_alias( DirectFilesystemStub::class, 'WP_Filesystem_Direct' );
		}

		$this->workspace = TestWorkspace::create( 'branch-reasons-wordpress' );
		$this->root      = $this->workspace->root();
		$this->workspace->make_dir( 'wp/wp-admin/includes' );
		$this->workspace->make_dir( 'custody' );
		foreach ( array( 'file', 'plugin', 'theme' ) as $include ) {
			$this->workspace->write_file( 'wp/wp-admin/includes/' . $include . '.php', "<?php\n" );
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines ABSPATH.
		define( 'ABSPATH', $this->root . '/wp/' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_PLUGIN_DIR.
		define( 'WP_PLUGIN_DIR', $this->root . '/wp/wp-content/plugins' );
	}

	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['wp_filesystem'], $GLOBALS['wp_filter'] );
		WordPressStubState::reset();
		WordPressUpdaterLock::clear_retained_lock();
		$this->workspace?->cleanup();
		$this->workspace = null;
	}

	public function test_core_execution_results_and_upgrader_error_code_screening(): void {
		$secret = '/var/www/private/wp-content/upgrade/' . hash( 'sha256', 'x' ) . ' https://user:token@example.test';
		foreach ( array(
			'allow-listed upgrader code'     => array( new WP_Error( 'copy_failed', $secret ), FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed' ),
			'foreign upgrader code'          => array( new WP_Error( 'vendor_specific_code', $secret ), FailureReason::CORE_WORDPRESS_FAILED, null ),
			'code that looks like a secret'  => array( new WP_Error( 'api_key_rejected', $secret ), FailureReason::CORE_WORDPRESS_FAILED, null ),
			'upgrader code with a path'      => array( new WP_Error( '/var/www/copy_failed', $secret ), FailureReason::CORE_WORDPRESS_FAILED, null ),
			'own source failure'             => array( new WP_Error( 'ran_branch_deployment_invalid_package_source', '', 'move_failed' ), FailureReason::CORE_WORDPRESS_FAILED, 'move_failed' ),
			'own source filesystem refused'  => array( new WP_Error( 'ran_branch_deployment_invalid_package_source', '', 'filesystem_unsupported' ), FailureReason::FILESYSTEM_UNSUPPORTED, null ),
			'own source failure with a path' => array( new WP_Error( 'ran_branch_deployment_invalid_package_source', '', '/etc/passwd' ), FailureReason::CORE_WORDPRESS_FAILED, null ),
			'refusal'                        => array( false, FailureReason::CORE_WORDPRESS_REFUSED, null ),
			'exception'                      => array( new RuntimeException( $secret ), FailureReason::CORE_WORDPRESS_UNCERTAIN, 'exception' ),
			'fatal error'                    => array( new Error( $secret ), FailureReason::CORE_WORDPRESS_UNCERTAIN, 'php_error' ),
		) as $label => [$outcome, $expected_failure, $expected_detail] ) {
			[, $artifact] = $this->prepared( 'plugin', self::PLUGIN_ENTRIES );
			try {
				$executor = new WordPressCorePackageExecutor(
					static function () use ( $outcome ): mixed {
						if ( $outcome instanceof Throwable ) {
							throw $outcome;
						}
						return $outcome;
					}
				);
				$result   = $executor->install_plugin( $artifact, 'demo', 'demo' );
				self::assertSame( array( $expected_failure, $expected_detail ), array( $result->get_failure(), $result->get_detail() ), $label );
			} finally {
				$artifact->cleanup();
			}
		}

		[, $codes_artifact] = $this->prepared( 'plugin', self::PLUGIN_ENTRIES, 'update' );
		try {
			foreach ( array( 'copy_failed_copy_dir', 'stat_failed_ziparchive', 'extract_failed_ziparchive', 'empty_archive_ziparchive' ) as $extra_code ) {
				$code_res = ( new WordPressCorePackageExecutor( static fn (): WP_Error => new WP_Error( $extra_code, 'raw path /secret' ) ) )->install_plugin( $codes_artifact, 'demo', 'demo' );
				self::assertSame( array( FailureReason::CORE_WORDPRESS_FAILED, $extra_code ), array( $code_res->get_failure(), $code_res->get_detail() ), $extra_code );
			}
		} finally {
			$codes_artifact->cleanup();
		}

		foreach ( array(
			'null return after incompatible_archive' => array( null, 'incompatible_archive' ),
			'true return after filtered copy_failed' => array( true, 'copy_failed' ),
		) as $case_label => [$core_return, $error_code] ) {
			[, $obs_art] = $this->prepared( 'plugin', self::PLUGIN_ENTRIES, 'update' );
			try {
				$obs_exec = new WordPressCorePackageExecutor(
					static function ( string $action, string $type ) use ( $core_return, $error_code ): mixed {
						WordPressStubState::apply_filters(
							'upgrader_install_package_result',
							new WP_Error( $error_code, 'controlled failure' ),
							array(
								'type'   => $type,
								'action' => $action,
								'plugin' => 'demo/demo.php',
							)
						);
						return $core_return;
					}
				);
				$obs_res  = $obs_exec->update_plugin( $obs_art, 'demo', 'demo', 'demo/demo.php' );
				self::assertSame( array( FailureReason::CORE_WORDPRESS_FAILED, $error_code ), array( $obs_res->get_failure(), $obs_res->get_detail() ), $case_label );
			} finally {
				$obs_art->cleanup();
			}
		}
	}

	public function test_request_validation_slugs_vcs_subdirectories_identifiers_and_custody_drift(): void {
		[, $artifact] = $this->prepared( 'plugin', self::PLUGIN_ENTRIES );
		$core         = new WordPressCorePackageExecutor( static fn (): bool => true );
		$before       = WordPressStubState::$hook_calls;

		foreach ( array( 'bad/slug', '.hidden', '-demo', '_demo', 'demo.', 'con', 'NUL.txt', 'com1', '../demo', '..', 'demo space', 'demo%20', str_repeat( 'a', 192 ) ) as $invalid_slug ) {
			foreach ( array(
				$core->install_plugin( $artifact, $invalid_slug, 'demo' ),
				$core->install_theme( $artifact, $invalid_slug, 'demo' ),
				$core->update_plugin( $artifact, $invalid_slug, 'demo', 'demo/demo.php' ),
				$core->update_theme( $artifact, $invalid_slug, 'demo', 'demo' ),
			) as $result ) {
				self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'input_invalid' ), array( $result->get_failure(), $result->get_detail() ), $invalid_slug );
			}
		}
		self::assertSame( $before, WordPressStubState::$hook_calls );

		foreach ( array( '.git', 'packages/.git', 'packages/.GIT/demo', '.svn', 'a/.hg/b', 'a/.bzr' ) as $vcs_subdir ) {
			foreach ( array(
				$core->install_plugin( $artifact, 'demo', $vcs_subdir ),
				$core->install_theme( $artifact, 'demo', $vcs_subdir ),
				$core->update_plugin( $artifact, 'demo', $vcs_subdir, 'demo/demo.php' ),
				$core->update_theme( $artifact, 'demo', $vcs_subdir, 'demo' ),
			) as $result ) {
				self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'input_invalid' ), array( $result->get_failure(), $result->get_detail() ), $vcs_subdir );
			}
		}
		self::assertSame( $before, WordPressStubState::$hook_calls );

		foreach ( array( 'other/demo.php', 'Demo/demo.php' ) as $identifier ) {
			$result = $core->update_plugin( $artifact, 'demo', 'demo', $identifier );
			self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'identifier_mismatch' ), array( $result->get_failure(), $result->get_detail() ), $identifier );
		}
		$nested = $core->update_plugin( $artifact, 'demo', 'demo', 'x/demo/demo.php' );
		self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'input_invalid' ), array( $nested->get_failure(), $nested->get_detail() ) );

		foreach ( array( 'other', 'Demo', 'x/demo' ) as $identifier ) {
			$result = $core->update_theme( $artifact, 'demo', 'demo', $identifier );
			self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'identifier_mismatch' ), array( $result->get_failure(), $result->get_detail() ), $identifier );
		}
		self::assertSame( $before, WordPressStubState::$hook_calls );

		$archive_path = $artifact->get_path();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Change mode to break custody.
		chmod( $archive_path, 0644 );
		$mode_res = $core->install_plugin( $artifact, 'demo', 'demo' );
		self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'archive_changed_identity' ), array( $mode_res->get_failure(), $mode_res->get_detail() ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up tampered fixture.
		unlink( $archive_path );

		[, $cleaned_art] = $this->prepared( 'plugin', self::PLUGIN_ENTRIES );
		$cleaned_art->cleanup();
		$cleaned_res = $core->install_plugin( $cleaned_art, 'demo', 'demo' );
		self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'archive_changed_cleaned' ), array( $cleaned_res->get_failure(), $cleaned_res->get_detail() ) );
	}

	public function test_pre_download_and_pre_unzip_custody_tamper_hijack_and_polyglot_refusals(): void {
		$workspace = $this->workspace();

		foreach ( array( 'install', 'update' ) as $pre_download_action ) {
			[, $pre_download_artifact] = $this->prepared_for_same_second_tamper( $pre_download_action );
			$pre_download_path         = $pre_download_artifact->get_path();
			$active_filters            = array();
			$in_maintenance            = false;
			$hook_reply                = null;
			$pre_download_executor     = new WordPressCorePackageExecutor(
				static function ( string $action, string $type, string $archive_path ) use ( $pre_download_path, &$active_filters, &$in_maintenance, &$hook_reply ): mixed {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Rewrite bytes in place right before upgrader_pre_download runs.
					file_put_contents( $pre_download_path, str_repeat( 'y', (int) filesize( $pre_download_path ) ) );
					if ( array() === WordPressStubState::filter_callbacks( 'upgrader_pre_download' ) ) {
						throw new RuntimeException( 'Expected upgrader_pre_download filter to be registered.' );
					}
					$extra = array(
						'type'   => $type,
						'action' => $action,
					);
					if ( 'update' === $action ) {
						$extra['plugin'] = 'demo/demo.php';
					}
					$in_maintenance   = true;
					$active_filters[] = 'upgrader_pre_download';
					$hook_reply       = WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, null, $extra );
					array_pop( $active_filters );
					$in_maintenance = false;
					return $hook_reply;
				}
			);
			$pre_download_result       = 'install' === $pre_download_action
				? $pre_download_executor->install_plugin( $pre_download_artifact, 'demo', 'demo' )
				: $pre_download_executor->update_plugin( $pre_download_artifact, 'demo', 'demo', 'demo/demo.php' );

			self::assertInstanceOf( WP_Error::class, $hook_reply, $pre_download_action );
			self::assertSame(
				array( 'ran_branch_deployment_archive_custody_changed', array(), false, FailureReason::CORE_INVALID_REQUEST, 'archive_changed_digest' ),
				array( $hook_reply->get_error_code(), $active_filters, $in_maintenance, $pre_download_result->get_failure(), $pre_download_result->get_detail() ),
				$pre_download_action
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up tampered fixture archive.
			unlink( $pre_download_path );
		}

		[, $harden_art] = $this->prepared( 'plugin', self::PLUGIN_ENTRIES, 'update' );
		$harden_path    = $harden_art->get_path();
		try {
			$hijack_dl = ( new WordPressCorePackageExecutor(
				static fn ( string $action, string $type, string $archive_path ): mixed => WordPressStubState::apply_filters(
					'upgrader_pre_download',
					'/tmp/foreign.zip',
					$archive_path,
					null,
					array(
						'type'   => $type,
						'action' => $action,
						'plugin' => 'demo/demo.php',
					)
				)
			) )->update_plugin( $harden_art, 'demo', 'demo', 'demo/demo.php' );
			self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'unverified_pre_download_result' ), array( $hijack_dl->get_failure(), $hijack_dl->get_detail() ) );

			$hijack_uz = ( new WordPressCorePackageExecutor(
				static fn ( string $action, string $type, string $archive_path ): mixed => WordPressStubState::apply_filters( 'pre_unzip_file', true, $archive_path )
			) )->update_plugin( $harden_art, 'demo', 'demo', 'demo/demo.php' );
			self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'unverified_pre_unzip_result' ), array( $hijack_uz->get_failure(), $hijack_uz->get_detail() ) );

			$disable_ziparchive = static fn (): bool => false;
			add_filter( 'unzip_file_use_ziparchive', $disable_ziparchive, 10, 0 );
			try {
				$fire_bulk = static function (): void {
					WordPressStubState::do_action(
						'upgrader_process_complete',
						new stdClass(),
						array(
							'type'    => 'plugin',
							'action'  => 'update',
							'bulk'    => true,
							'plugins' => array( 'demo/demo.php' ),
						)
					);
				};
				$no_zip_dl = ( new WordPressCorePackageExecutor(
					static function ( string $action, string $type, string $archive_path ) use ( $fire_bulk ): mixed {
						unset( $action, $type );
						$err = WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, null, array( 'plugin' => 'demo/demo.php' ) );
						$fire_bulk();
						return $err;
					}
				) )->update_plugin( $harden_art, 'demo', 'demo', 'demo/demo.php' );
				self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'zip_unavailable' ), array( $no_zip_dl->get_failure(), $no_zip_dl->get_detail() ) );

				$no_zip_uz = ( new WordPressCorePackageExecutor(
					static function ( string $action, string $type, string $archive_path ) use ( $fire_bulk ): mixed {
						unset( $action, $type );
						$err = WordPressStubState::apply_filters( 'pre_unzip_file', null, $archive_path );
						$fire_bulk();
						return $err;
					}
				) )->update_plugin( $harden_art, 'demo', 'demo', 'demo/demo.php' );
				self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'zip_unavailable' ), array( $no_zip_uz->get_failure(), $no_zip_uz->get_detail() ) );
			} finally {
				remove_filter( 'unzip_file_use_ziparchive', $disable_ziparchive, 10 );
			}

			[, $uz_tamper_art] = $this->prepared_for_same_second_tamper( 'update' );
			$uz_tamper_path    = $uz_tamper_art->get_path();
			try {
				$uz_tamper_res = ( new WordPressCorePackageExecutor(
					static function ( string $action, string $type, string $archive_path ) use ( $uz_tamper_path ): mixed {
						WordPressStubState::apply_filters(
							'upgrader_pre_download',
							false,
							$archive_path,
							null,
							array(
								'type'   => $type,
								'action' => $action,
								'plugin' => 'demo/demo.php',
							)
						);
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tamper archive bytes in place between download and unzip.
						file_put_contents( $uz_tamper_path, str_repeat( 'z', (int) filesize( $uz_tamper_path ) ) );
						return WordPressStubState::apply_filters( 'pre_unzip_file', null, $archive_path );
					}
				) )->update_plugin( $uz_tamper_art, 'demo', 'demo', 'demo/demo.php' );
				self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'archive_changed_digest' ), array( $uz_tamper_res->get_failure(), $uz_tamper_res->get_detail() ) );
			} finally {
				if ( is_file( $uz_tamper_path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up tampered fixture archive.
					unlink( $uz_tamper_path );
				}
			}

			$polyglot_path       = $workspace->make_polyglot_zip( 'repository/demo/CON.php', 'repository/demo/ok1.php', "<?php\n/* Plugin Name: Demo\n * Version: 1.2.3 */\n", 'polyglot-pre-unzip.zip' );
			$polyglot_theme_path = $workspace->make_polyglot_zip( 'repository/demo/CON.1.css', 'repository/demo/style.css', "/*\nTheme Name: Demo\nVersion: 1.2.3\n*/\n", 'polyglot-theme-header.zip' );
			$polyglot_exec       = new WordPressCorePackageExecutor(
				static fn ( string $action, string $type, string $archive_path ): mixed => WordPressStubState::apply_filters( 'pre_unzip_file', null, $archive_path )
			);
			$polyglot_res        = $polyglot_exec->update_plugin( self::raw_artifact( $polyglot_path ), 'demo', 'demo', 'demo/demo.php' );
			self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'archive_inconsistent' ), array( $polyglot_res->get_failure(), $polyglot_res->get_detail() ) );

			$theme_probe = new ZipArchive();
			self::assertTrue( $theme_probe->open( $polyglot_theme_path, ZipArchive::RDONLY ) );
			self::assertSame( 'repository/demo/style.css', $theme_probe->getNameIndex( 0, ZipArchive::FL_UNCHANGED ) );
			$theme_probe->close();

			$polyglot_theme_res = $polyglot_exec->install_theme( self::raw_artifact( $polyglot_theme_path ), 'demo', 'demo' );
			self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'theme_archive_invalid' ), array( $polyglot_theme_res->get_failure(), $polyglot_theme_res->get_detail() ) );
		} finally {
			if ( is_file( $harden_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean tampered hardening fixture archive.
				unlink( $harden_path );
			}
		}
	}

	public function test_theme_template_validation_fallback_and_missing_wp_get_theme_fail_closed(): void {
		$workspace     = $this->workspace();
		$core          = new WordPressCorePackageExecutor( static fn (): bool => true );
		$dir_style_zip = $workspace->make_zip( array( 'repository/demo/style.css/' => "/*\nTheme Name: Demo\nTemplate: parent\n*/\n" ) );
		$before        = WordPressStubState::$hook_calls;

		foreach ( array(
			$core->install_theme( self::raw_artifact( $dir_style_zip ), 'demo', 'demo' ),
			$core->update_theme( self::raw_artifact( $dir_style_zip ), 'demo', 'demo', 'demo' ),
		) as $dir_style_result ) {
			self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'theme_archive_invalid' ), array( $dir_style_result->get_failure(), $dir_style_result->get_detail() ) );
		}
		self::assertSame( $before, WordPressStubState::$hook_calls );

		foreach ( array(
			'duplicate template'         => "Template: parent-a\nTemplate: parent-b\n",
			'unicode format in template' => "Template: parent\u{200B}\n",
		) as $bad_tpl_label => $bad_tpl ) {
			$bad_tpl_err = TestWorkspace::assert_throws(
				fn () => $this->prepared( 'theme', self::theme_entries( $bad_tpl ) ),
				BranchFailure::class,
				'ArchiveValidator rejects ' . $bad_tpl_label
			);
			self::assertSame( array( FailureReason::HEADER_UNREADABLE, 'Template' ), array( $bad_tpl_err->reason, $bad_tpl_err->detail ), $bad_tpl_label );

			$fallback_zip = $workspace->make_zip( self::theme_entries( $bad_tpl ) );
			$fallback_res = $core->install_theme( self::raw_artifact( $fallback_zip ), 'demo', 'demo' );
			self::assertSame( array( FailureReason::CORE_INVALID_REQUEST, 'theme_archive_invalid' ), array( $fallback_res->get_failure(), $fallback_res->get_detail() ), $bad_tpl_label );
		}

		$root = $this->root;
		foreach ( array(
			'parent is itself'               => array( "Template: demo\n", 'theme_parent_invalid' ),
			'parent is itself in other case' => array( "Template: Demo\n", 'theme_parent_invalid' ),
			'parent unknown'                 => array( "Template: parent\n", 'theme_parent_missing' ),
			'parent zero preserved'          => array( "Template:0\n", 'theme_parent_missing' ),
			'invalid parent'                 => array( "Template: bad/parent\n", 'theme_archive_invalid' ),
		) as $label => [$template, $expected_detail] ) {
			[$theme_target, $theme_art] = $this->prepared( 'theme', self::theme_entries( $template ) );
			$preflight_host             = new ConfigurableBranchHost( $theme_art, read_target: static fn (): ?array => null );
			$runner_out                 = ( new BranchDeploymentRunner( $core, $root . '/.maintenance-absent', static fn (): string => $root . '/missing-theme' ) )->run( $theme_target, $preflight_host );
			self::assertSame(
				array( Outcome::PREFLIGHT_FAILED, 0, 0, FailureReason::CORE_INVALID_REQUEST, $expected_detail ),
				array( $runner_out, $preflight_host->lock_calls, $preflight_host->fence_calls, $preflight_host->reason, $preflight_host->detail ),
				$label
			);
		}

		$parent_unknown_zip = $workspace->make_zip( self::theme_entries( "Template: parent\n" ) );
		$parent_zero_zip    = $workspace->make_zip( self::theme_entries( "Template:0\n" ) );
		$no_wp_theme_probe  = $workspace->write_file(
			'wp-get-theme-absent-probe.php',
			'<?php require $argv[1];'
			. '$core = new \RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor( static fn (): bool => true );'
			. '$runner = new \RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner( $core, $argv[2] . "/.maintenance-absent", static fn (): string => $argv[2] . "/missing-theme" );'
			. '$results = array();'
			. 'foreach ( array( $argv[3], $argv[4] ) as $zip_path ) {'
			. '  $target = new \RAN\WPBranchUpdater\V1\Runtime\BranchTarget( "theme", "demo", "install", "demo" );'
			. '  $provider = new \RAN\WPBranchUpdater\V1\GitHubFixtureProvider( $zip_path, "abc123" );'
			. '  $artifact = \RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $target, $argv[2] . "/custody" );'
			. '  $host = new \RAN\WPBranchUpdater\V1\Tests\Support\ConfigurableBranchHost( $artifact, read_target: static fn (): ?array => null );'
			. '  $out = $runner->run( $target, $host );'
			. '  $results[] = implode( ":", array( $out instanceof \RAN\WPBranchUpdater\V1\Runtime\Outcome ? $out->value : $out, $host->reason?->value ?? "-", $host->detail ?? "-", (string) $host->lock_calls, (string) $host->fence_calls ) );'
			. '}'
			. 'echo implode( "|", $results );'
		);
		$no_wp_theme_child  = TestWorkspace::run_php_child( array( $no_wp_theme_probe, dirname( __DIR__ ) . '/vendor/autoload.php', $root, $parent_unknown_zip, $parent_zero_zip ) );
		self::assertSame(
			array( 0, 'preflight_failed:core_invalid_request:theme_parent_invalid:0:0|preflight_failed:core_invalid_request:theme_parent_invalid:0:0' ),
			array( $no_wp_theme_child['exit_code'], $no_wp_theme_child['stdout'] )
		);
	}

	public function test_updater_lock_helpers_contention_core_lock_and_release_failures(): void {
		$workspace = $this->workspace();
		self::assertFalse( method_exists( WordPressUpdaterLock::class, 'try_acquire_without_reclaim' ) );

		$now = time();
		self::assertSame( $now, WordPressUpdaterLock::token_timestamp( (string) $now ) );
		self::assertSame( $now, WordPressUpdaterLock::token_timestamp( $now . '.' . str_repeat( '0', 27 ) ) );
		self::assertNull( WordPressUpdaterLock::token_timestamp( '9223372036854775808' ) );
		self::assertNull( WordPressUpdaterLock::token_timestamp( '0' . $now ) );
		self::assertTrue( WordPressUpdaterLock::is_live_token( (string) $now, $now ) );
		self::assertFalse( WordPressUpdaterLock::is_live_token( (string) ( $now - 3600 ), $now ) );

		$database = new WordPressDatabaseStub();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test fixture models WordPress $wpdb global.
		$GLOBALS['wpdb'] = $database;
		$stale           = (string) ( time() - 7200 );

		$subclass         = new class() extends WordPressUpdaterLock {
			public function exposed_read_lock_value(): ?string {
				return $this->read_lock_value();
			}
		};
		$database->stored = array( '12345.' . str_repeat( '1', 27 ) );
		self::assertSame( '12345.' . str_repeat( '1', 27 ), $subclass->exposed_read_lock_value() );

		foreach ( array(
			'live token'            => array( array( (string) time() ), array( 0 ), array(), FailureReason::LOCK_HELD ),
			'max int64 token'       => array( array( (string) PHP_INT_MAX ), array( 0 ), array(), FailureReason::LOCK_HELD ),
			'malformed token'       => array( array( 'abc' ), array( 0 ), array(), FailureReason::LOCK_TOKEN_INVALID ),
			'int64 overflow token'  => array( array( '9223372036854775808' ), array( 0 ), array(), FailureReason::LOCK_TOKEN_INVALID ),
			'stale release failed'  => array( array( $stale, $stale, $stale, $stale ), array( 0, 0, 0 ), array( 0, 0, 0 ), FailureReason::LOCK_STALE_RELEASE_FAIL ),
			'stale reinsert failed' => array( array( $stale, $stale, $stale, $stale ), array( 0, 0, 0, 0, 0, 0 ), array( 1, 1, 1 ), FailureReason::LOCK_STALE_REINSERT_FAIL ),
		) as $label => [$stored, $inserts, $deletes, $expected_reason] ) {
			$database->stored      = $stored;
			$database->core_stored = array();
			$database->inserts     = $inserts;
			$database->deletes     = $deletes;
			$failure               = TestWorkspace::assert_throws( static fn () => ( new WordPressUpdaterLock() )->acquire(), BranchFailure::class, 'contention must refuse: ' . $label );
			self::assertSame( array( false, $expected_reason, 'WordPress updater is already running.' ), array( $failure->ambiguous, $failure->reason, $failure->getMessage() ), $label );
		}

		$root = $this->root;
		foreach ( array(
			'live core lock'    => array( (string) time(), FailureReason::CORE_LOCK_HELD ),
			'corrupt core lock' => array( 'not-a-token', FailureReason::CORE_LOCK_INVALID ),
		) as $label => [ $core_value, $expected_reason ] ) {
			$database->stored      = array();
			$database->core_stored = array( $core_value );
			$database->inserts     = array();
			$database->deletes     = array();
			$direct                = TestWorkspace::assert_throws( static fn () => ( new WordPressUpdaterLock() )->acquire(), BranchFailure::class, 'core_updater.lock must refuse: ' . $label );
			self::assertSame( array( false, $expected_reason, 'WordPress updater is already running.' ), array( $direct->ambiguous, $direct->reason, $direct->getMessage() ), $label );

			$database->stored      = array();
			$database->core_stored = array( $core_value );
			$database->inserts     = array();
			$database->deletes     = array();
			$core_lock_target      = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php' );
			$core_lock_zip         = $workspace->make_zip( self::PLUGIN_ENTRIES );
			$core_lock_host        = $this->make_update_host( $core_lock_zip, $core_lock_target, false, new WordPressUpdaterLock() );
			$core_lock_out         = ( new BranchDeploymentRunner( new WordPressCorePackageExecutor( static fn (): bool => true ), $root . '/.maintenance-absent', static fn (): string => $root . '/plugins/demo' ) )->run( $core_lock_target, $core_lock_host );
			self::assertSame(
				array( Outcome::LOCK_UNAVAILABLE, Outcome::LOCK_UNAVAILABLE, $expected_reason, 0 ),
				array( $core_lock_out, $core_lock_host->outcome, $core_lock_host->reason, $core_lock_host->fence_calls ),
				$label
			);
		}
		$database->core_stored = array();

		$primary = new RuntimeException( 'Primary fixture failure.' );
		foreach ( array(
			'lost ownership'  => array( 0, FailureReason::LOCK_RELEASE ),
			'storage failure' => array( false, FailureReason::LOCK_STORAGE ),
		) as $label => [$delete_result, $expected_reason] ) {
			$database->inserts = array( 1 );
			$database->deletes = array( $delete_result );
			$failure           = TestWorkspace::assert_throws(
				static fn () => ( new WordPressUpdaterLock() )->run(
					static function () use ( $primary ): void {
						throw $primary;
					}
				),
				BranchFailure::class,
				$label . ' must escape'
			);
			self::assertSame( array( true, $expected_reason, $primary ), array( $failure->ambiguous, $failure->reason, $failure->getPrevious() ), $label );
		}
	}

	public function test_transient_scoping_install_hooks_and_source_admission_guards(): void {
		$workspace      = $this->workspace();
		[, $harden_art] = $this->prepared( 'plugin', self::PLUGIN_ENTRIES, 'update' );
		try {
			$transient_observed = false;
			$transient_detached = false;
			$translations_off   = false;
			$no_auto_hooks      = false;
			$scope_res          = ( new WordPressCorePackageExecutor(
				static function ( string $action, string $type, string $archive_path ) use ( &$transient_observed, &$transient_detached, &$translations_off, &$no_auto_hooks ): mixed {
					unset( $action, $type );
					$no_auto_hooks      = array() === WordPressStubState::filter_callbacks( 'automatic_updater_disabled' )
						&& array() === WordPressStubState::filter_callbacks( 'auto_update_plugin' )
						&& array() === WordPressStubState::filter_callbacks( 'automatic_updates_is_vcs_checkout' )
						&& array() === WordPressStubState::filter_callbacks( 'wp_doing_cron' );
					$cached             = (object) array( 'response' => array( 'other/other.php' => (object) array( 'new_version' => '9.0.0' ) ) );
					$filtered           = WordPressStubState::apply_filters( 'site_transient_update_plugins', $cached );
					$transient_observed = is_object( $filtered ) && $filtered !== $cached && isset( $filtered->response['demo/demo.php'], $filtered->response['other/other.php'] ) && ! isset( $cached->response['demo/demo.php'] );
					$translations_off   = array() !== WordPressStubState::filter_callbacks( 'async_update_translation' )
						&& false === WordPressStubState::apply_filters( 'async_update_translation', true );
					WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, null, array( 'plugin' => 'demo/demo.php' ) );
					$transient_detached = array() === WordPressStubState::filter_callbacks( 'site_transient_update_plugins' );
					WordPressStubState::do_action(
						'upgrader_process_complete',
						new stdClass(),
						array(
							'type'    => 'plugin',
							'action'  => 'update',
							'bulk'    => true,
							'plugins' => array( 'demo/demo.php' ),
						)
					);
					return true;
				}
			) )->update_plugin( $harden_art, 'demo', 'demo', 'demo/demo.php' );
			self::assertSame( array( true, true, true, true, true ), array( $scope_res->is_successful(), $transient_observed, $transient_detached, $translations_off, $no_auto_hooks ) );
		} finally {
			$harden_art->cleanup();
		}

		[, $install_hook_art] = $this->prepared( 'plugin', self::PLUGIN_ENTRIES, 'install' );
		try {
			$seen_async = null;
			$hooks_exec = new WordPressCorePackageExecutor(
				static function () use ( &$seen_async ): mixed {
					$tr         = WordPressStubState::filter_callbacks( 'async_update_translation', PHP_INT_MAX )[0] ?? null;
					$seen_async = is_callable( $tr ) ? $tr() : null;
					foreach ( array( 'upgrader_pre_download', 'pre_unzip_file', 'upgrader_install_package_result' ) as $hook_name ) {
						$callbacks = WordPressStubState::filter_callbacks( $hook_name );
						self::assertNotSame( array(), $callbacks, $hook_name );
						foreach ( $callbacks as $cb ) {
							$cb();
							$cb( false, 'not-matching', new stdClass(), 'not-an-array' );
						}
					}
					foreach ( WordPressStubState::filter_callbacks( 'upgrader_source_selection' ) as $cb ) {
						$cb();
						$cb( '/tmp/irrelevant', '/tmp', new stdClass(), 'not-an-array' );
					}
					WordPressStubState::do_action(
						'upgrader_process_complete',
						new FatalUpgraderStub(),
						array(
							'type'   => 'plugin',
							'action' => 'install',
						)
					);
					WordPressStubState::do_action( 'upgrader_process_complete', 'not-an-object', 'not-an-array' );
					return true;
				}
			);
			$hooks_res  = $hooks_exec->install_plugin( $install_hook_art, 'demo', 'demo' );
			self::assertSame(
				array( false, array(), FailureReason::CORE_OPERATION_MISMATCH ),
				array( $seen_async, WordPressStubState::filter_callbacks( 'async_update_translation' ), $hooks_res->get_failure() )
			);

			foreach ( array(
				'path swap'  => static fn (): string => '/tmp/attacker-injected/',
				'non-string' => static fn (): int => 123,
			) as $mutation_label => $hijack_hook ) {
				$mutated_source_res = ( new WordPressCorePackageExecutor(
					function ( string $action, string $type ) use ( $hijack_hook, $mutation_label ): mixed {
						$extra = array(
							'type'   => $type,
							'action' => $action,
						);
						add_filter( 'upgrader_source_selection', $hijack_hook, 20, 1 );
						try {
							$result = $this->admit_source( new FatalUpgraderStub(), $extra );
							self::assertInstanceOf( WP_Error::class, $result, $mutation_label );
							self::assertSame( array( 'ran_branch_deployment_invalid_package_source', 'source_invalid' ), array( $result->get_error_code(), $result->get_error_data() ), $mutation_label );
							return $result;
						} finally {
							remove_filter( 'upgrader_source_selection', $hijack_hook, 20 );
						}
					}
				) )->install_plugin( $install_hook_art, 'demo', 'demo' );
				self::assertSame( array( FailureReason::CORE_WORDPRESS_FAILED, 'source_invalid' ), array( $mutated_source_res->get_failure(), $mutated_source_res->get_detail() ), $mutation_label );
			}

			$root             = $this->root;
			$reset_source_res = ( new WordPressCorePackageExecutor(
				static function ( string $action, string $type ) use ( $root ): mixed {
					$extra    = array(
						'type'   => $type,
						'action' => $action,
					);
					$remote   = $root . '/slug-match-' . bin2hex( random_bytes( 4 ) );
					$slug_dir = $remote . '/demo';
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create slug-named extracted folder for same-path admission proof.
					self::assertTrue( mkdir( $slug_dir, 0700, true ) );
					$prev_fs = $GLOBALS['wp_filesystem'] ?? null;
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Temporary direct-filesystem stub for source_selection_filter() proof.
					$GLOBALS['wp_filesystem'] = new DirectFilesystemStub();
					try {
						$admitted = WordPressStubState::apply_filters( 'upgrader_source_selection', $slug_dir, $remote, new FatalUpgraderStub(), $extra );
						self::assertSame( trailingslashit( (string) realpath( $slug_dir ) ), $admitted );
						$p10      = WordPressStubState::filter_callbacks( 'upgrader_source_selection', 10 )[0] ?? null;
						$observer = WordPressStubState::filter_callbacks( 'upgrader_source_selection', PHP_INT_MAX )[0] ?? null;
						self::assertIsCallable( $p10 );
						self::assertIsCallable( $observer );
						$p10( null, $remote, new FatalUpgraderStub(), $extra );
						$replayed = $observer( $admitted, $remote, new FatalUpgraderStub(), $extra );
						self::assertInstanceOf( WP_Error::class, $replayed );
						self::assertSame( 'source_invalid', $replayed->get_error_data() );
						return $replayed;
					} finally {
						// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore isolated fixture $wp_filesystem global.
						$GLOBALS['wp_filesystem'] = $prev_fs;
					}
				}
			) )->install_plugin( $install_hook_art, 'demo', null );
			self::assertSame( array( FailureReason::CORE_WORDPRESS_FAILED, 'source_invalid' ), array( $reset_source_res->get_failure(), $reset_source_res->get_detail() ) );

			$tf_method = new ReflectionMethod( WordPressCorePackageExecutor::class, 'transient_filter' );
			$tf_cb     = $tf_method->invoke( $hooks_exec, 'plugin', (object) array( 'new_version' => '1.2.3' ), 'demo/demo.php' );
			self::assertIsCallable( $tf_cb );
			self::assertIsObject( $tf_cb() );

			$dest_exists_res = ( new WordPressCorePackageExecutor(
				static function ( string $action, string $type ) use ( $workspace ): mixed {
					$extra  = array(
						'type'   => $type,
						'action' => $action,
					);
					$remote = $workspace->make_dir( 'dest-exists-' . bin2hex( random_bytes( 4 ) ) );
					$workspace->make_dir( substr( $remote . '/repo/demo', strlen( $workspace->root() ) + 1 ) );
					$workspace->make_dir( substr( $remote . '/demo', strlen( $workspace->root() ) + 1 ) );
					$prev_fs = $GLOBALS['wp_filesystem'] ?? null;
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Temporary direct-filesystem stub for destination_exists source-admission proof.
					$GLOBALS['wp_filesystem'] = new DirectFilesystemStub();
					try {
						$result = WordPressStubState::apply_filters( 'upgrader_source_selection', $remote . '/repo', $remote, new FatalUpgraderStub(), $extra );
						self::assertInstanceOf( WP_Error::class, $result );
						self::assertSame( array( 'ran_branch_deployment_invalid_package_source', 'destination_exists' ), array( $result->get_error_code(), $result->get_error_data() ) );
						return $result;
					} finally {
						// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore isolated fixture $wp_filesystem global.
						$GLOBALS['wp_filesystem'] = $prev_fs;
					}
				}
			) )->install_plugin( $install_hook_art, 'demo', 'demo' );
			self::assertSame( array( FailureReason::CORE_WORDPRESS_FAILED, 'destination_exists' ), array( $dest_exists_res->get_failure(), $dest_exists_res->get_detail() ) );

			$bypass_source_res = ( new WordPressCorePackageExecutor(
				static function ( string $action, string $type ): mixed {
					$observer = WordPressStubState::filter_callbacks( 'upgrader_source_selection', PHP_INT_MAX )[0] ?? null;
					self::assertIsCallable( $observer );
					$result = $observer(
						'/tmp/unadmitted/',
						'/tmp',
						new FatalUpgraderStub(),
						array(
							'type'   => $type,
							'action' => $action,
						)
					);
					self::assertInstanceOf( WP_Error::class, $result );
					self::assertSame( array( 'ran_branch_deployment_invalid_package_source', 'source_invalid' ), array( $result->get_error_code(), $result->get_error_data() ) );
					return $result;
				}
			) )->install_plugin( $install_hook_art, 'demo', 'demo' );
			self::assertSame( array( FailureReason::CORE_WORDPRESS_FAILED, 'source_invalid' ), array( $bypass_source_res->get_failure(), $bypass_source_res->get_detail() ) );
		} finally {
			$install_hook_art->cleanup();
		}
	}

	public function test_synchronous_temp_backup_restore_failure_and_symlink_live_target_checks(): void {
		$workspace    = $this->workspace();
		[, $artifact] = $this->prepared( 'plugin', self::PLUGIN_ENTRIES, 'update' );
		try {
			$sync_fail_upgrader                      = new FatalUpgraderStub();
			$sync_fail_upgrader->restore_should_fail = true;
			$sync_fail_exec                          = $this->make_temp_backup_fail_executor( $sync_fail_upgrader, false );
			$sync_fail_res                           = $sync_fail_exec->update_plugin( $artifact, 'demo', 'demo', 'demo/demo.php' );
			self::assertSame(
				array( FailureReason::CORE_WORDPRESS_UNCERTAIN, 'temp_backup_restore_failed', 1, true ),
				array( $sync_fail_res->get_failure(), $sync_fail_res->get_detail(), $sync_fail_upgrader->maintenance_enables, is_file( ABSPATH . '.maintenance' ) )
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean re-created .maintenance fixture.
			unlink( ABSPATH . '.maintenance' );

			$runner_target = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php' );
			$runner_zip    = $workspace->make_zip( self::PLUGIN_ENTRIES );
			foreach ( array(
				'wp_error return' => false,
				'post-move throw' => true,
			) as $label => $throw_after_move ) {
				$db          = new WordPressDatabaseStub();
				$db->inserts = array( 1 );
				$db->deletes = array( 1 );
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test fixture models WordPress $wpdb global.
				$GLOBALS['wpdb']               = $db;
				$upgrader                      = new FatalUpgraderStub();
				$upgrader->restore_should_fail = true;
				$host                          = $this->make_update_host( $runner_zip, $runner_target, true, new WordPressUpdaterLock() );
				$runner                        = new BranchDeploymentRunner(
					$this->make_temp_backup_fail_executor( $upgrader, $throw_after_move ),
					ABSPATH . '.maintenance',
					static fn (): string => WP_PLUGIN_DIR . '/demo'
				);
				$out                           = $runner->run( $runner_target, $host );
				self::assertSame(
					array( Outcome::RESTORATION_UNCERTAIN, Outcome::RESTORATION_UNCERTAIN, FailureReason::CORE_WORDPRESS_UNCERTAIN, 'temp_backup_restore_failed', true, 0 ),
					array( $out, $host->outcome, $host->reason, $host->detail, is_file( ABSPATH . '.maintenance' ), $db->delete_query_count() ),
					$label
				);
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean re-created .maintenance fixture.
				unlink( ABSPATH . '.maintenance' );
			}

			$symlink_real_target = $workspace->make_dir( 'real-plugin-dir' );
			$symlink_live_dir    = WP_PLUGIN_DIR . '/demo-link';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create live dir for real-directory control and symlink restore proof.
			mkdir( $symlink_live_dir, 0700, true );
			$symlink_backup = array(
				array(
					'slug' => 'demo-link',
					'src'  => WP_PLUGIN_DIR,
					'dir'  => 'plugins',
				),
			);

			$real_upgrader = new FatalUpgraderStub();
			$real_res      = ( new WordPressCorePackageExecutor(
				function ( string $action, string $type, string $archive_path ) use ( $real_upgrader, $symlink_backup ): mixed {
					unset( $action, $type );
					$extra = array( 'plugin' => 'demo-link/demo.php' );
					WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, $real_upgrader, $extra );
					$this->admit_source( $real_upgrader, $extra );
					WordPressStubState::add_action( 'shutdown', array( $real_upgrader, 'restore_temp_backup' ), 10, 0 );
					$real_upgrader->seed_temp_backups( $symlink_backup );
					$real_upgrader->seed_temp_restores( $symlink_backup );
					return new WP_Error( 'copy_failed', 'simulated restore keeping real live directory' );
				}
			) )->update_plugin( $artifact, 'demo-link', 'demo', 'demo-link/demo.php' );
			self::assertSame(
				array( 1, FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed' ),
				array( $real_upgrader->restore_calls, $real_res->get_failure(), $real_res->get_detail() )
			);

			$symlink_upgrader = new FatalUpgraderStub();
			$symlink_res      = ( new WordPressCorePackageExecutor(
				function ( string $action, string $type, string $archive_path ) use ( $symlink_upgrader, $symlink_live_dir, $symlink_real_target, $symlink_backup ): mixed {
					unset( $action, $type );
					$extra = array( 'plugin' => 'demo-link/demo.php' );
					WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, $symlink_upgrader, $extra );
					$this->admit_source( $symlink_upgrader, $extra );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Replace live target dir with symlink before restore completes.
					rmdir( $symlink_live_dir );
					symlink( $symlink_real_target, $symlink_live_dir );
					WordPressStubState::add_action( 'shutdown', array( $symlink_upgrader, 'restore_temp_backup' ), 10, 0 );
					$symlink_upgrader->seed_temp_backups( $symlink_backup );
					$symlink_upgrader->seed_temp_restores( $symlink_backup );
					return new WP_Error( 'copy_failed', 'simulated restore leaving symlink at live target' );
				}
			) )->update_plugin( $artifact, 'demo-link', 'demo', 'demo-link/demo.php' );
			self::assertSame(
				array( 1, FailureReason::CORE_WORDPRESS_UNCERTAIN, 'temp_backup_restore_failed' ),
				array( $symlink_upgrader->restore_calls, $symlink_res->get_failure(), $symlink_res->get_detail() )
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove symlink fixture.
			unlink( $symlink_live_dir );
			if ( is_file( ABSPATH . '.maintenance' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean re-created .maintenance fixture.
				unlink( ABSPATH . '.maintenance' );
			}
		} finally {
			$artifact->cleanup();
		}
	}

	public function test_multisite_theme_update_toggles_maintenance_mode_around_swap(): void {
		$ms_theme_zip_path = $this->workspace()->make_zip(
			array(
				'repo/demo/style.css' => "/*\nTheme Name: Demo Theme\nVersion: 2.0.0\n*/\n",
				'repo/demo/index.php' => "<?php\n",
			),
			'ms-theme.zip'
		);
		$ms_theme_target   = new BranchTarget( 'theme', 'demo', 'update', 'demo', 'demo' );
		$ms_theme_art      = PreparedArchive::download_and_validate(
			'abc123',
			static function ( string $dest ) use ( $ms_theme_zip_path ): void {
				copy( $ms_theme_zip_path, $dest );
			},
			$ms_theme_target,
			$this->root . '/ms-theme-stage'
		);
		try {
			foreach ( array( false, true ) as $is_ms ) {
				WordPressStubState::$multisite = $is_ms;
				$ms_upgrader                   = new FatalUpgraderStub();
				$saw_maint_in_swap             = false;
				$ms_res                        = ( new WordPressCorePackageExecutor(
					function ( string $action, string $type, string $archive_path ) use ( $ms_upgrader, &$saw_maint_in_swap ): mixed {
						$extra = array(
							'type'   => $type,
							'action' => $action,
							'theme'  => 'demo',
						);
						WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, $ms_upgrader, $extra );
						$this->admit_source( $ms_upgrader, $extra );
						$saw_maint_in_swap = is_file( ABSPATH . '.maintenance' );
						WordPressStubState::do_action( 'upgrader_process_complete', $ms_upgrader, $extra );
						return true;
					}
				) )->update_theme( $ms_theme_art, 'demo', 'demo', 'demo' );
				self::assertSame(
					array( true, $is_ms, $is_ms ? 1 : 0, $is_ms ? 1 : 0, false ),
					array( $ms_res->is_successful(), $saw_maint_in_swap, $ms_upgrader->maintenance_enables, $ms_upgrader->maintenance_clears, is_file( ABSPATH . '.maintenance' ) ),
					'multisite=' . ( $is_ms ? 'true' : 'false' )
				);
			}
		} finally {
			WordPressStubState::$multisite = false;
			$ms_theme_art->cleanup();
		}
	}

	public function test_abrupt_termination_and_engine_timeout_shutdown_recovery_probes(): void {
		$workspace    = $this->workspace();
		$probe_script = __DIR__ . '/Support/wordpress-failure-child-probe.php';

		foreach ( array(
			'ok'             => array( 1, 1, 'restore>delete', false, false, 1 ),
			'timeout'        => array( 1, 1, 'restore>delete', false, false, 1 ),
			'fail'           => array( 1, 0, null, true, false, 0 ),
			'missing_target' => array( 0, 0, null, true, false, 0 ),
			'mid_finalize'   => array( 1, 0, null, true, false, 0 ),
			'mid_delete'     => array( 0, 1, null, false, false, 1 ),
		) as $mode => [$restores, $deletes, $expected_events, $maint, $artifact_exists, $lock_deletes] ) {
			$report_path = $workspace->path( 'fatal-probe-' . $mode . '.txt' );
			$child       = TestWorkspace::run_php_child( array( $probe_script, '--fatal-probe=' . $mode, $report_path ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local report written by child shutdown handler.
			$raw = is_file( $report_path ) ? file_get_contents( $report_path ) : false;
			self::assertIsString( $raw, 'Fatal probe did not write report for mode ' . $mode );
			self::assertNotSame( 0, $child['exit_code'], $mode );

			$parts = explode( ',', trim( $raw ) );
			self::assertSame(
				array( $restores, $deletes, $maint, $artifact_exists, $lock_deletes ),
				array( (int) ( $parts[0] ?? -1 ), (int) ( $parts[1] ?? -1 ), '1' === ( $parts[2] ?? '' ), '1' === ( $parts[3] ?? '' ), (int) ( $parts[4] ?? -1 ) ),
				$mode
			);
			if ( null !== $expected_events ) {
				self::assertSame( $expected_events, (string) ( $parts[5] ?? '' ), $mode );
			}
		}
	}

	public function test_output_buffer_cleanup_hook_teardown_and_completion_filtering_probes(): void {
		$workspace    = $this->workspace();
		$probe_script = __DIR__ . '/Support/wordpress-failure-child-probe.php';

		foreach ( array(
			'plugin:update'                  => 'deployed,1,0,1,0,0,0,-1,-,-',
			'plugin:update:noop'             => 'upgrader_failed,1,0,1,0,0,0,-1,core_wordpress_failed,up_to_date',
			'plugin:update:foreign_complete' => 'deployed,1,0,1,0,0,0,-1,-,-',
			'plugin:update:foreign_match'    => 'restoration_uncertain,1,0,1,0,0,0,-1,core_operation_mismatch,-',
			'plugin:update:self_mismatch'    => 'restoration_uncertain,1,0,1,0,0,0,-1,core_operation_mismatch,-',
			'theme:update'                   => 'deployed,1,0,1,0,0,0,-1,-,-',
			'theme:update:noop'              => 'upgrader_failed,1,0,1,0,0,0,-1,core_wordpress_refused,-',
			'plugin:install'                 => 'deployed,1,0,1,0,0,0,-1,-,-',
			'theme:install'                  => 'deployed,1,0,1,0,0,1,2,-,-',
		) as $ob_spec => $ob_expected ) {
			$ob_report = $workspace->path( 'ob-probe-' . str_replace( ':', '-', $ob_spec ) . '.txt' );
			$ob_child  = TestWorkspace::run_php_child( array( $probe_script, '--ob-probe=' . $ob_spec, $ob_report ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local report written by child OB probe.
			$ob_raw = is_file( $ob_report ) ? file_get_contents( $ob_report ) : false;
			self::assertSame( array( 0, $ob_expected ), array( $ob_child['exit_code'], trim( (string) $ob_raw ) ), $ob_spec );
		}
	}

	public function test_direct_filesystem_enforcement_for_method_global_and_filter_mutation(): void {
		$core                 = new WordPressCorePackageExecutor( static fn (): bool => true );
		[$fs_target, $fs_art] = $this->prepared( 'plugin', self::PLUGIN_ENTRIES );
		try {
			self::assertTrue( WordPressCorePackageExecutor::is_direct_filesystem_available( true ) );

			WordPressStubState::$filesystem_method = 'ssh2';
			self::assertFalse( WordPressCorePackageExecutor::is_direct_filesystem_available( true ) );
			$fs_preflight_err = TestWorkspace::assert_throws( static fn () => $core->preflight( $fs_target, $fs_art ), BranchFailure::class, 'preflight() refuses non-direct filesystem' );
			self::assertSame( array( Outcome::PREFLIGHT_FAILED, FailureReason::FILESYSTEM_UNSUPPORTED ), array( $fs_preflight_err->outcome, $fs_preflight_err->reason ) );

			$before_fs     = WordPressStubState::$hook_calls;
			$fs_exec_error = $core->install_plugin( $fs_art, 'demo', 'demo' );
			self::assertSame( array( FailureReason::FILESYSTEM_UNSUPPORTED, $before_fs ), array( $fs_exec_error->get_failure(), WordPressStubState::$hook_calls ) );
			WordPressStubState::$filesystem_method = 'direct';

			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test fixture models non-direct WordPress $wp_filesystem global.
			$GLOBALS['wp_filesystem'] = new stdClass();
			self::assertFalse( WordPressCorePackageExecutor::is_direct_filesystem_available( true ) );
			$source_filter_ref = new ReflectionMethod( $core, 'source_selection_filter' );
			$source_filter_cb  = $source_filter_ref->invoke( $core, 'demo', null, 'plugin', 'install', null );
			self::assertIsCallable( $source_filter_cb );
			$source_res = $source_filter_cb(
				$this->root . '/src',
				$this->root,
				new stdClass(),
				array(
					'type'   => 'plugin',
					'action' => 'install',
				)
			);
			self::assertInstanceOf( WP_Error::class, $source_res );
			self::assertSame( array( 'ran_branch_deployment_invalid_package_source', 'filesystem_unsupported' ), array( $source_res->get_error_code(), $source_res->get_error_data() ) );
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Clear isolated fixture $wp_filesystem global.
			$GLOBALS['wp_filesystem'] = null;

			$mutate_fs = static function ( string $method ): string {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Model a filesystem_method filter replacing $wp_filesystem during get_filesystem_method().
				$GLOBALS['wp_filesystem'] = new stdClass();
				return $method;
			};
			add_filter( 'filesystem_method', $mutate_fs, 10, 1 );
			try {
				self::assertFalse( WordPressCorePackageExecutor::is_direct_filesystem_available( true ) );
			} finally {
				remove_filter( 'filesystem_method', $mutate_fs, 10 );
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Clear isolated fixture $wp_filesystem global.
				$GLOBALS['wp_filesystem'] = null;
			}
		} finally {
			$fs_art->cleanup();
		}
	}

	public function test_non_direct_fs_method_constant_fails_closed(): void {
		$core       = new WordPressCorePackageExecutor( static fn (): bool => true );
		[, $fs_art] = $this->prepared( 'plugin', self::PLUGIN_ENTRIES );
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines FS_METHOD.
			define( 'FS_METHOD', 'ftpext' );
			self::assertFalse( WordPressCorePackageExecutor::is_direct_filesystem_available( true ) );
			self::assertSame( FailureReason::FILESYSTEM_UNSUPPORTED, $core->install_plugin( $fs_art, 'demo', 'demo' )->get_failure() );
		} finally {
			$fs_art->cleanup();
		}
	}

	private function workspace(): TestWorkspace {
		self::assertNotNull( $this->workspace );
		return $this->workspace;
	}

	/** @return array{0:BranchTarget,1:PreparedArchive} */
	private function prepared_for_same_second_tamper( string $operation ): array {
		if ( microtime( true ) - floor( microtime( true ) ) > 0.85 ) {
			usleep( 160000 );
		}
		return $this->prepared( 'plugin', self::PLUGIN_ENTRIES, $operation );
	}

	/**
	 * @param array<string,string|null> $entries
	 * @return array{0:BranchTarget,1:PreparedArchive}
	 */
	private function prepared( string $type, array $entries, string $operation = 'install' ): array {
		$archive_path = $this->workspace()->make_zip( $entries );
		$target       = new BranchTarget( $type, 'demo', $operation, 'demo', 'update' === $operation ? ( 'plugin' === $type ? 'demo/demo.php' : 'demo' ) : null );
		$provider     = new GitHubFixtureProvider( $archive_path, 'abc123' );
		$artifact     = PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $target, $this->root . '/custody' );
		return array( $target, $artifact );
	}

	/** @return array<string,string> */
	private static function theme_entries( string $extra = '' ): array {
		return array( 'repository/demo/style.css' => "/*\nTheme Name: Demo\nVersion: 1.2.3\n" . $extra . "*/\n" );
	}

	private static function raw_artifact( string $path ): PreparedPackageArtifact {
		return new class( $path ) implements PreparedPackageArtifact {
			public function __construct( private string $path ) {}
			public function get_path(): string {
				return $this->path;
			}
			public function get_expected_version(): string {
				return '1.2.3';
			}
			public function assert_unchanged(): void {}
		};
	}

	/** @param array<string,mixed> $extra */
	private function admit_source( object $upgrader, array $extra ): mixed {
		$workspace = $this->workspace();
		$remote    = $workspace->make_dir( 'admit-' . bin2hex( random_bytes( 4 ) ) );
		$src       = $remote . '/repo';
		$workspace->make_dir( substr( $src . '/demo', strlen( $workspace->root() ) + 1 ) );
		$prev_fs = $GLOBALS['wp_filesystem'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Temporary direct-filesystem stub for source_selection_filter() proof.
		$GLOBALS['wp_filesystem'] = new DirectFilesystemStub();
		try {
			return WordPressStubState::apply_filters( 'upgrader_source_selection', $src, $remote, $upgrader, $extra );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore isolated fixture $wp_filesystem global.
			$GLOBALS['wp_filesystem'] = $prev_fs;
		}
	}

	private function make_update_host( string $zip_path, BranchTarget $target, bool $active, WordPressUpdaterLock $lock ): ConfigurableBranchHost {
		$root = $this->root;
		return new ConfigurableBranchHost(
			static function () use ( $zip_path, $target, $root ): PreparedArchive {
				$provider = new GitHubFixtureProvider( $zip_path, 'abc123' );
				return PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $target, $root . '/custody' );
			},
			read_target: static fn (): array => array(
				'identifier' => 'demo/demo.php',
				'version'    => '1.0.0',
				'active'     => $active,
			),
			lock: $lock,
		);
	}

	private function make_temp_backup_fail_executor( FatalUpgraderStub $upgrader, bool $throw_after_move ): WordPressCorePackageExecutor {
		return new WordPressCorePackageExecutor(
			function ( string $action, string $type, string $archive_path ) use ( $upgrader, $throw_after_move ): mixed {
				unset( $action, $type );
				$extra = array( 'plugin' => 'demo/demo.php' );
				WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, $upgrader, $extra );
				$this->admit_source( $upgrader, $extra );
				if ( ! $throw_after_move ) {
					WordPressStubState::add_action( 'shutdown', array( $upgrader, 'restore_temp_backup' ), 10, 0 );
				}
				$upgrader->seed_temp_backups(
					array(
						array(
							'slug' => 'demo',
							'src'  => WP_PLUGIN_DIR,
							'dir'  => 'plugins',
						),
					)
				);
				if ( $throw_after_move ) {
					throw new RuntimeException( 'simulated plugin throw after temp backup move' );
				}
				return new WP_Error( 'copy_failed', 'simulated bulk_upgrade failure after clearing .maintenance' );
			}
		);
	}
}
