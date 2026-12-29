<?php
/**
 * Installed single-site WordPress integration proofs for BranchDeploymentRunner and adapters.
 *
 * Verifies real WordPress database locking, multi-process lock contention, header compatibility,
 * plugin/theme install and update lifecycles, hook restoration, and active-plugin crash recovery.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use InvalidArgumentException;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WPBranchUpdater\V1\Archive\ArchiveValidator;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\GitHubFixtureProvider;
use RAN\WPBranchUpdater\V1\HeaderFormattingFixtures;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\Tests\Support\ConfigurableBranchHost;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;
use ReflectionMethod;
use RuntimeException;
use WP_Error;
use ZipArchive;

/** Real adapters in a disposable, installed single-site WordPress database. */
final class InstalledWordPressProof {

	public function run(): void {
		$this->lock();
		$this->lock_race();
		$this->reclaim_interleavings();
		$this->core_lock_interoperability();
		$this->adapter_boundaries();
		$this->header_compatibility();
		$this->case_alias_installation();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$this->package( $type );
			$this->package( $type, true );
			$this->initial_identity( $type, false );
			$this->initial_identity( $type, true );
			$this->runner_entrypoint( $type );
		}
		$this->active_plugin_crash_recovery();
	}

	private function header_compatibility(): void {
		$parent_slug = 'ran-header-parent-' . wp_generate_uuid4();
		$parent_root = get_theme_root() . '/' . $parent_slug;
		TestWorkspace::assert_that( ! file_exists( $parent_root ) && wp_mkdir_p( $parent_root ), 'Synthetic parent directory must be new.' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create only the synthetic parent under the verified disposable site's theme root.
		file_put_contents( $parent_root . '/style.css', "/* Theme Name: Header parent */\nVersion: 1.0.0" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create only the synthetic parent under the verified disposable site's theme root.
		file_put_contents( $parent_root . '/index.php', '<?php // Synthetic parent.' );
		wp_clean_themes_cache();
		$read_headers = new ReflectionMethod( ArchiveValidator::class, 'read_headers' );
		$read_parent  = new ReflectionMethod( WordPressCorePackageExecutor::class, 'theme_parent_from_archive' );
		$eligibility  = new ReflectionMethod( WordPressCorePackageExecutor::class, 'theme_parent_failure' );
		$executor     = new WordPressCorePackageExecutor();
		try {
			foreach ( array(
				'plugin' => 'Plugin Name',
				'theme'  => 'Theme Name',
			) as $type => $name ) {
				foreach ( HeaderFormattingFixtures::variants( $name ) as $format => $contents ) {
					$contents = str_replace( 'Template: parent', 'Template: ' . $parent_slug, $contents );
					$source   = wp_tempnam( 'branch-header.txt' );
					$archive  = wp_tempnam( 'branch-header.zip' );
					$zip      = new ZipArchive();
					$artifact = null;
					try {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Differential proof writes only its synthetic temporary header file.
						file_put_contents( $source, $contents );
						$fields = array(
							$name               => $name,
							'Version'           => 'Version',
							'Requires at least' => 'Requires at least',
							'Requires PHP'      => 'Requires PHP',
						);
						if ( 'theme' === $type ) {
							$fields['Template'] = 'Template';
						}
						$native = get_file_data( $source, $fields );
						TestWorkspace::assert_that( 'Demo' === $native[ $name ] && '1.2.3' === $native['Version'], 'WordPress must read the synthetic formatting control.' );
						TestWorkspace::write_zip( $archive, array( 'repository/demo/' . ( 'plugin' === $type ? 'demo.php' : 'style.css' ) => $contents ) );
						TestWorkspace::assert_that( true === $zip->open( $archive, ZipArchive::RDONLY ), 'Reopen the committed header bytes for unchanged-entry reads.' );
						TestWorkspace::assert_that( $native === $read_headers->invoke( new ArchiveValidator(), $zip, 0, $name, 'theme' === $type ), 'Archive fields must match actual get_file_data for ' . $type . '/' . $format );
						$zip->close();
						if ( 'theme' === $type ) {
							$target   = new BranchTarget( 'theme', 'demo', 'install', 'demo' );
							$provider = new GitHubFixtureProvider( $archive, 'abc123' );
							$artifact = PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $target, get_temp_dir() . 'ran-branch-proof-custody' );
							$template = get_file_data( $source, array( 'Template' => 'Template' ) )['Template'];
							TestWorkspace::assert_that( $parent_slug === $template && $template === $artifact->theme_template && $template === $read_parent->invoke( $executor, $artifact, 'demo' ), 'Template must match actual get_file_data for ' . $format );
							TestWorkspace::assert_that( null === $eligibility->invoke( $executor, $artifact, 'demo', 'demo' ), 'Existing synthetic parent must remain eligible.' );
							TestWorkspace::assert_that( 'theme_parent_invalid' === $eligibility->invoke( $executor, $artifact, $parent_slug, 'demo' ), 'A theme must not use itself as parent.' );
							if ( 'lf' === $format ) {
								$parent_theme = wp_get_theme( $parent_slug );
								wp_delete_file( $parent_root . '/index.php' );
								wp_delete_file( $parent_root . '/style.css' );
								// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove synthetic parent to test missing parent theme.
								rmdir( $parent_root );
								clearstatcache();
								$parent_theme->cache_delete();
								wp_clean_themes_cache();
								TestWorkspace::assert_that( 'theme_parent_missing' === $eligibility->invoke( $executor, $artifact, 'demo', 'demo' ), 'Unavailable synthetic parent must remain ineligible.' );
								$update = $executor->update_theme( $artifact, 'demo', 'demo', 'demo' );
								TestWorkspace::assert_that( FailureReason::CORE_INVALID_REQUEST === $update->get_failure() && 'theme_parent_missing' === $update->get_detail(), 'Native theme update must refuse missing parent before calling Core.' );

								// Direct runner pre-lock child-theme preflight proof (no host adapter forwarding needed).
								$preflight_art  = PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $target, get_temp_dir() . 'ran-branch-proof-custody' );
								$preflight_host = new ConfigurableBranchHost( $preflight_art, read_target: static fn (): ?array => null );
								$preflight_out  = ( new BranchDeploymentRunner( $executor ) )->run( $target, $preflight_host );
								TestWorkspace::assert_that(
									Outcome::PREFLIGHT_FAILED === $preflight_out
										&& Outcome::PREFLIGHT_FAILED === $preflight_host->outcome
										&& 0 === $preflight_host->lock_calls
										&& 0 === $preflight_host->fence_calls
										&& FailureReason::CORE_INVALID_REQUEST === $preflight_host->reason
										&& 'theme_parent_missing' === $preflight_host->detail,
									'Missing child-theme parent must fail in pre-lock preflight before acquiring lock or marking mutation started.'
								);
								TestWorkspace::assert_that( wp_mkdir_p( $parent_root ), 'Restore only the synthetic parent for remaining formatting controls.' );
								// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Restore synthetic parent.
								file_put_contents( $parent_root . '/style.css', "/* Theme Name: Header parent */\nVersion: 1.0.0" );
								// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Restore synthetic parent.
								file_put_contents( $parent_root . '/index.php', '<?php // Synthetic parent.' );
								wp_clean_themes_cache();
							}
						}
					} finally {
						$artifact?->cleanup();
						wp_delete_file( $source );
						wp_delete_file( $archive );
					}
				}
			}
		} finally {
			wp_delete_file( $parent_root . '/index.php' );
			wp_delete_file( $parent_root . '/style.css' );
			if ( is_dir( $parent_root ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove empty synthetic parent.
				rmdir( $parent_root );
			}
			wp_clean_themes_cache();
		}
	}

	private function adapter_boundaries(): void {
		$executor = new WordPressCorePackageExecutor();
		$method   = new ReflectionMethod( $executor, 'transient_filter' );
		$offer    = (object) array( 'new_version' => '2.0.0' );
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$filter            = $method->invoke( $executor, $type, $offer, 'target' );
			$foreign           = new class() {
				public string $last_checked = 'preserved';
				/** @var array<string,string> */
				public array $response = array();
			};
			$previous          = 'previous';
			$response          = array(
				'other'  => 'preserved',
				'target' => &$previous,
			);
			$foreign->response =& $response;
			$foreign_before    = array(
				'last_checked' => 'preserved',
				'response'     => array(
					'other'  => 'preserved',
					'target' => 'previous',
				),
			);
			$native            = (object) array( 'response' => array( 'other' => 'preserved' ) );
			foreach ( array( false, (object) array( 'response' => false ), $foreign, $native ) as $input ) {
				$result = $filter( $input );
				TestWorkspace::assert_that( $result instanceof \stdClass && is_array( $result->response ), 'Update transient must be a native value bag with an array response.' );
				TestWorkspace::assert_that( ( 'plugin' === $type ? $offer : (array) $offer ) === $result->response['target'], 'Offer must retain native plugin/theme representation.' );
				if ( $input === $foreign || $input === $native ) {
					TestWorkspace::assert_that( 'preserved' === $result->response['other'], 'Unrelated offers must survive normalization.' );
				}
				if ( $input === $foreign ) {
					TestWorkspace::assert_that( 'preserved' === $result->last_checked && get_object_vars( $foreign ) === $foreign_before, 'Foreign public fields survive without mutating even a referenced response.' );
				}
				if ( $input === $native ) {
					TestWorkspace::assert_that( $result !== $native && ! isset( $native->response['target'] ) && 'preserved' === $native->response['other'], 'Cached native transient object must be cloned without in-place mutation.' );
				}
			}
		}
		$method   = new ReflectionMethod( $executor, 'run_core_operation' );
		$failed   = false;
		$captured = null;
		try {
			$method->invokeArgs( $executor, array( 'update', 'plugin', '', null, null, &$captured ) );
		} catch ( InvalidArgumentException $error ) {
			$failed = 'WordPress update requires an offer and identifier.' === $error->getMessage();
		}
		TestWorkspace::assert_that( $failed, 'Missing update offer must be rejected before the direct upgrader call.' );

		global $wp_filesystem;
		WP_Filesystem();
		$filesystem = $wp_filesystem;
		if ( ! $filesystem instanceof \WP_Filesystem_Direct ) {
			throw new RuntimeException( 'Installed proof requires the direct native filesystem.' );
		}
		TestWorkspace::assert_that( WordPressCorePackageExecutor::is_direct_filesystem_available( true ), 'Installed site with WP_Filesystem_Direct must pass direct filesystem check.' );
		$remote = get_temp_dir() . 'ran-branch-source-' . wp_generate_uuid4();
		$source = $remote . '/repository';
		TestWorkspace::assert_that( wp_mkdir_p( $source ), 'Source boundary fixture must exist.' );
		$method = new ReflectionMethod( $executor, 'source_selection_filter' );
		$filter = $method->invoke( $executor, 'target', null, 'plugin', 'install', null );
		try {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Inject invalid native filesystem only for this boundary proof.
			$wp_filesystem = new \stdClass();
			TestWorkspace::assert_that( ! WordPressCorePackageExecutor::is_direct_filesystem_available( true ), 'Non-direct filesystem object must fail direct filesystem check.' );
			$result = $filter(
				$source,
				$remote,
				new \stdClass(),
				array(
					'type'   => 'plugin',
					'action' => 'install',
				)
			);
			TestWorkspace::assert_that( $result instanceof WP_Error && 'ran_branch_deployment_invalid_package_source' === $result->get_error_code() && 'filesystem_unsupported' === $result->get_error_data(), 'Invalid filesystem object must return the filesystem_unsupported package-source failure.' );
			TestWorkspace::assert_that( is_dir( $source ) && ! file_exists( $remote . '/target' ), 'Invalid filesystem must not move package bytes.' );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore native filesystem.
			$wp_filesystem = $filesystem;
			$filesystem->delete( $remote, true );
		}
	}

	private function lock(): void {
		global $wpdb;
		$name = 'auto_updater.lock';
		TestWorkspace::assert_that( false === get_option( $name ), 'Disposable site must start without an updater lock.' );
		$owner = new WordPressUpdaterLock();
		$other = new WordPressUpdaterLock();
		get_option( $name );
		$token = $owner->acquire();
		TestWorkspace::assert_that( $other->current_token() === $token && get_option( $name ) === $token, 'Insertion must be visible through SQL and the options cache.' );
		TestWorkspace::assert_that( 'off' === $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $wpdb->options, $name ) ), 'Native lock must use WordPress non-autoload encoding.' );
		$contended = false;
		try {
			$other->acquire();
		} catch ( BranchFailure $error ) {
			$contended = ! $error->ambiguous && FailureReason::LOCK_HELD === $error->reason && 'WordPress updater is already running.' === $error->getMessage();
		}
		TestWorkspace::assert_that( $contended && $owner->current_token() === $token, 'Contender must preserve the current owner.' );
		TestWorkspace::assert_that( ! $other->release( 'wrong-token' ) && get_option( $name ) === $token, 'Wrong-token release must preserve the row and cached owner.' );
		TestWorkspace::assert_that( $owner->release( $token ) && false === get_option( $name ) && null === $other->current_token(), 'Exact release must invalidate positive option cache.' );
		TestWorkspace::assert_that( ! $owner->release( $token ), 'Repeated release must report lost ownership.' );

		for ( $attempt = 0; $attempt < 4; ++$attempt ) {
			$first = $owner->acquire();
			TestWorkspace::assert_that( $owner->release( $first ), 'First owner must release its token.' );
			$next = $other->acquire();
			try {
				$first_second = explode( '.', $first )[0];
				$next_second  = explode( '.', $next )[0];
				if ( $first_second === $next_second ) {
					TestWorkspace::assert_that( $first !== $next && ! $owner->release( $first ) && ! $owner->release( $next . ' ' ) && $next === $other->current_token(), 'A same-second successor must survive old tokens and non-exact byte matches.' );
					break;
				}
			} finally {
				TestWorkspace::assert_that( $other->release( $next ), 'Second owner must release its exact token.' );
			}
		}
		TestWorkspace::assert_that( $attempt < 4, 'The proof must exercise two acquisitions in the same second.' );

		$legacy = (string) time();
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, $legacy, 'no' ) );
		TestWorkspace::assert_that( $legacy === $other->current_token() && $owner->release( $legacy ), 'Legacy timestamp rows remain readable and exactly releasable.' );

		$stale = (string) ( time() - 7200 );
		update_option( $name, $stale, false );
		TestWorkspace::assert_that( get_option( $name ) === $stale && null === $other->current_token(), 'Expired database token must not be current.' );
		$replacement = $other->acquire();
		TestWorkspace::assert_that( $replacement !== $stale && get_option( $name ) === $replacement, 'Stale takeover must invalidate the cached old token.' );
		TestWorkspace::assert_that( ! $owner->release( $stale ) && $other->current_token() === $replacement, 'Expired owner must not delete replacement ownership.' );
		TestWorkspace::assert_that( $other->release( $replacement ), 'Replacement owner must release its own token.' );

		update_option( $name, 'malformed-token', false );
		$contended = false;
		try {
			$owner->acquire();
		} catch ( BranchFailure $error ) {
			$contended = FailureReason::LOCK_TOKEN_INVALID === $error->reason;
		}
		TestWorkspace::assert_that( $contended && 'malformed-token' === get_option( $name ), 'Malformed token must fail closed without stealing the row.' );
		delete_option( $name );
		TestWorkspace::assert_that( 42 === $owner->run( static fn (): int => 42 ) && false === get_option( $name ), 'run must return the operation result and release.' );

		$original_options     = $wpdb->options;
		$previous_suppression = $wpdb->suppress_errors( true );
		try {
			$wpdb->options = $original_options . '_missing_branch_proof';
			foreach ( array( static fn () => $owner->acquire(), static fn () => $owner->current_token(), static fn () => $owner->release( '1' ) ) as $operation ) {
				$failed = false;
				try {
					$operation();
				} catch ( BranchFailure $err ) {
					$failed = $err->ambiguous && FailureReason::LOCK_STORAGE === $err->reason;
				}
				TestWorkspace::assert_that( $failed, 'Real SQL failure must become ambiguous BranchFailure(LOCK_STORAGE).' );
			}
		} finally {
			$wpdb->options = $original_options;
			$wpdb->suppress_errors( $previous_suppression );
		}
	}

	private function reclaim_interleavings(): void {
		$owner     = new WordPressUpdaterLock();
		$contender = new WordPressUpdaterLock();
		$held      = $owner->acquire();
		$released  = false;
		$barrier   = static function ( string $query ) use ( $owner, $held, &$released ): string {
			if ( ! $released && str_starts_with( $query, 'SELECT option_value FROM' ) && str_contains( $query, 'auto_updater.lock' ) ) {
				$released = $owner->release( $held );
			}
			return $query;
		};
		add_filter( 'query', $barrier );
		try {
			$acquired = $contender->acquire();
			TestWorkspace::assert_that( $released && $held !== $acquired && $contender->release( $acquired ), 'A release between INSERT and SELECT must allow acquisition.' );
		} finally {
			remove_filter( 'query', $barrier );
		}

		$stale       = (string) ( time() - 7200 );
		$replacement = null;
		$intercepted = false;
		update_option( 'auto_updater.lock', $stale, false );
		$barrier = static function ( string $query ) use ( $owner, $stale, &$replacement, &$intercepted ): string {
			if ( ! $intercepted && str_starts_with( $query, 'DELETE FROM' ) && str_contains( $query, 'auto_updater.lock' ) ) {
				$intercepted = true;
				TestWorkspace::assert_that( $owner->release( $stale ), 'Competing owner must remove the original expired row.' );
				$replacement = $owner->acquire();
			}
			return $query;
		};
		add_filter( 'query', $barrier );
		try {
			$contender->acquire();
			throw new RuntimeException( 'A stale reclaim must not take over a concurrent owner.' );
		} catch ( BranchFailure $failure ) {
			TestWorkspace::assert_that( FailureReason::LOCK_HELD === $failure->reason && null !== $replacement && $replacement === $contender->current_token(), 'A late exact-token release must preserve the winning owner and report LOCK_HELD.' );
		} finally {
			remove_filter( 'query', $barrier );
			if ( null !== $replacement ) {
				TestWorkspace::assert_that( $owner->release( $replacement ), 'Winning owner must release its exact token.' );
			}
		}
	}

	private function core_lock_interoperability(): void {
		$name = 'auto_updater.lock';
		$lock = new WordPressUpdaterLock();
		$held = $lock->acquire();
		try {
			TestWorkspace::assert_that( ! \WP_Upgrader::create_lock( 'auto_updater' ) && $held === $lock->current_token(), 'Core must respect a live adapter token.' );
		} finally {
			TestWorkspace::assert_that( $lock->release( $held ), 'The adapter must still own its token.' );
		}

		TestWorkspace::assert_that( \WP_Upgrader::create_lock( 'auto_updater' ), 'Core must acquire an unoccupied lock.' );
		try {
			$core_token = $lock->current_token();
			TestWorkspace::assert_that( null !== $core_token && ctype_digit( $core_token ), 'The adapter must read the live Core timestamp.' );
			try {
				$lock->acquire();
				throw new RuntimeException( 'The adapter must respect the live Core timestamp.' );
			} catch ( BranchFailure $failure ) {
				TestWorkspace::assert_that( FailureReason::LOCK_HELD === $failure->reason && $core_token === $lock->current_token(), 'A live Core owner must retain its token.' );
			}
		} finally {
			TestWorkspace::assert_that( \WP_Upgrader::release_lock( 'auto_updater' ), 'Core must release its lock.' );
		}
	}

	/** @param resource $output */
	private static function child_line( $output ): string {
		$read   = array( $output );
		$write  = null;
		$except = null;
		TestWorkspace::assert_that( 1 === stream_select( $read, $write, $except, 15 ), 'Lock contender must respond within the bounded proof deadline.' );
		$line = fgets( $output );
		if ( ! is_string( $line ) ) {
			throw new RuntimeException( 'Lock contender must provide a result.' );
		}
		return trim( $line );
	}

	/** Independent PHP processes load WordPress and contend through separate DB connections. */
	private function lock_race(): void {
		global $wpdb;
		$name = 'auto_updater.lock';
		TestWorkspace::assert_that( false === get_option( $name ), 'Race requires an absent updater lock.' );
		$workers = array();
		$tokens  = array();
		try {
			for ( $index = 0; $index < 2; ++$index ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Independent CLI processes prove real database contention.
				$process = proc_open(
					array( PHP_BINARY, __FILE__, '--lock-contender' ),
					array(
						0 => array( 'pipe', 'r' ),
						1 => array( 'pipe', 'w' ),
						2 => array( 'pipe', 'w' ),
					),
					$pipes
				);
				if ( ! is_resource( $process ) ) {
					throw new RuntimeException( 'Cannot start independent WordPress lock contender.' );
				}
				$workers[] = array( $process, $pipes );
				TestWorkspace::assert_that( 'ready' === self::child_line( $pipes[1] ), 'Contender must load WordPress before racing.' );
			}
			foreach ( $workers as $worker ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Send bounded command through proof pipe.
				fwrite( $worker[1][0], "acquire\n" );
			}
			foreach ( $workers as $worker ) {
				$line = self::child_line( $worker[1][1] );
				TestWorkspace::assert_that( 'occupied' === $line || 1 === preg_match( '/^owned:[0-9]+\.[0-9]+$/D', $line ), 'Contender must report explicit ownership or occupancy.' );
				if ( str_starts_with( $line, 'owned:' ) ) {
					$tokens[] = substr( $line, 6 );
				}
			}
			TestWorkspace::assert_that( 1 === count( $tokens ), 'Exactly one independent process may own the atomic INSERT.' );
			TestWorkspace::assert_that( $tokens[0] === $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) ), 'Winning row must remain while both contenders report.' );
			foreach ( $workers as $worker ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Send bounded release command.
				fwrite( $worker[1][0], "release\n" );
				TestWorkspace::assert_that( 'done' === self::child_line( $worker[1][1] ), 'Each contender must complete exact-owner cleanup.' );
			}
		} finally {
			foreach ( $workers as $worker ) {
				foreach ( $worker[1] as $pipe ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close proof pipe.
					fclose( $pipe );
				}
				proc_terminate( $worker[0] );
				proc_close( $worker[0] );
			}
			foreach ( $tokens as $token ) {
				( new WordPressUpdaterLock() )->release( $token );
			}
		}
		TestWorkspace::assert_that( null === $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) ), 'Race must leave no durable lock.' );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	public static function lock_contender(): void {
		$lock = new WordPressUpdaterLock();
		echo "ready\n";
		TestWorkspace::assert_that( "acquire\n" === fgets( STDIN ), 'Contender requires explicit parent acquisition signal.' );
		$token = null;
		try {
			$token = $lock->acquire();
		} catch ( BranchFailure ) {
			$token = null;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Closed CLI protocol transmits only adapter-generated decimal lock token.
		echo null === $token ? "occupied\n" : 'owned:' . $token . "\n";
		TestWorkspace::assert_that( "release\n" === fgets( STDIN ), 'Contender retains ownership until explicit parent release signal.' );
		if ( null !== $token ) {
			TestWorkspace::assert_that( $lock->release( $token ), 'Winner must release exactly its token.' );
		}
		echo "done\n";
	}

	private function initial_identity( string $type, bool $mismatch ): void {
		$slug       = 'ran-identity-' . $type . ( $mismatch ? '-refused' : '-accepted' );
		$identifier = 'plugin' === $type ? $slug . '/Bootstrap.php' : $slug;
		$target     = new BranchTarget( $type, $slug, 'install', 'packages/target', null, $identifier );
		$path       = 'plugin' === $type ? WP_PLUGIN_DIR . '/' . $slug : get_theme_root() . '/' . $slug;
		TestWorkspace::assert_that( ! file_exists( $path ), 'Identity proof requires an absent destination.' );
		TestWorkspace::assert_that( ( new InstalledProofExecutor() )->target_directory( $target ) === $path, 'Target fact must match the actual WordPress destination.' );
		TestWorkspace::assert_that( array() === glob( get_temp_dir() . 'ran-branch-proof-custody/*' ), 'Identity proof requires empty archive custody.' );

		$acquire = fn (): PreparedArchive => $this->artifact( $target, '1.0.0', $mismatch ? 'Wrong.php' : 'Bootstrap.php', $mismatch && 'theme' === $type );
		$lock    = new WordPressUpdaterLock();
		$host    = new ConfigurableBranchHost(
			$acquire,
			read_target: static fn ( string $phase ): ?array => ( 'pre_lock' === $phase || 'locked' === $phase )
				? null
				: ( new InstalledProofExecutor() )->installed_facts( $target ),
			lock: $lock,
		);
		$outcome = ( new BranchDeploymentRunner() )->run( $target, $host );
		TestWorkspace::assert_that( $host->outcome === $outcome, 'The outcome must be finished through BranchHost.' );
		if ( $mismatch ) {
			TestWorkspace::assert_that( Outcome::ARCHIVE_DOWNLOAD_FAILED === $outcome && 0 === $host->fence_calls && 0 === $host->adopt_calls, 'Mismatched archive must refuse before mutation or adoption.' );
			TestWorkspace::assert_that( ! file_exists( $path ), 'Refused identity must leave destination absent.' );
		} else {
			TestWorkspace::assert_that( Outcome::DEPLOYED === $outcome && 1 === $host->fence_calls && 1 === $host->adopt_calls && $target->expected_identifier === $host->adopted_identifier, 'Exact identity must install and adopt once with requested identity.' );
			$facts = ( new InstalledProofExecutor() )->installed_facts( $target );
			TestWorkspace::assert_that( $identifier === $facts['identifier'] && '1.0.0' === $facts['version'] && ! $facts['active'], 'WordPress must report the exact inactive identity and version.' );
			if ( 'plugin' === $type ) {
				$this->plugin_activation( $target, $identifier );
			}
			TestWorkspace::assert_that( is_file( $path . '/proof.txt' ) && ! file_exists( $path . '/outside.txt' ), 'Only the selected repository subdirectory may be installed.' );
		}
		TestWorkspace::assert_that( false === get_option( 'auto_updater.lock' ) && ! file_exists( ABSPATH . '.maintenance' ), 'Identity proof must release native lock and maintenance scope.' );
		TestWorkspace::assert_that( array() === glob( get_temp_dir() . 'ran-branch-proof-custody/*' ), 'Accepted and rejected archives must leave no custody files.' );
	}

	private function plugin_activation( BranchTarget $target, string $identifier ): void {
		global $wpdb;
		$active = (array) get_option( 'active_plugins', array() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bypass in-process option cache to simulate a separate activation request.
		$changed = $wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( array_merge( $active, array( $identifier ) ) ) ), array( 'option_name' => 'active_plugins' ) );
		try {
			TestWorkspace::assert_that( 1 === $changed && ! is_plugin_active( $identifier ), 'The database must change while the WordPress activation cache stays primed.' );
			TestWorkspace::assert_that( ( new InstalledProofExecutor() )->installed_facts( $target )['active'], 'Installed facts must use refreshed plugin activation state.' );
		} finally {
			wp_cache_delete_multiple( array( 'alloptions', 'notoptions', 'active_plugins' ), 'options' );
			update_option( 'active_plugins', $active );
		}
	}

	private function package( string $type, bool $mixed_case = false ): void {
		$source_slug  = ( $mixed_case ? 'Ran-Mixed-Proof-' : 'Ran-Branch-Proof-' ) . $type;
		$subdirectory = 'packages/' . $source_slug;
		$slug         = $mixed_case ? $source_slug : PackageDirectory::deployment_slug( '', $subdirectory );
		TestWorkspace::assert_that( $mixed_case || 'ran-branch-proof-' . $type === $slug, 'New installs from capitalized subdirectories must use the lower-case folder.' );
		$executor = new InstalledProofExecutor();
		foreach ( array( 'install', 'update' ) as $operation ) {
			$version             = 'install' === $operation ? '1.0.0' : '2.0.0';
			$target              = new BranchTarget( $type, $slug, $operation, $subdirectory, 'update' === $operation ? ( 'plugin' === $type ? $slug . '/' . $slug . '.php' : $slug ) : null );
			$requires_php        = 'update' === $operation ? '8.3' : '';
			$archive_root        = $mixed_case ? strtolower( $slug ) : $slug;
			$artifact            = $this->artifact( $target, $version, archive_root: $archive_root, extra_headers: '' === $requires_php ? '' : "Requires PHP: $requires_php\n" );
			$before              = $this->hooks();
			$observed            = false;
			$observer            = static function ( mixed $pre, mixed $file ) use ( &$observed, $artifact ): mixed {
				if ( is_string( $file ) && $file === $artifact->get_path() ) {
					$observed = hash_file( 'sha256', $file ) === hash_file( 'sha256', $artifact->get_path() );
				}
				return $pre;
			};
			$offered_php         = null;
			$pre_auto_fired      = 0;
			$transient_key       = 'update_' . ( 'plugin' === $type ? 'plugins' : 'themes' );
			$observe_offer       = static function ( mixed $reply ) use ( $type, $transient_key, $target, &$offered_php ): mixed {
				$current = get_site_transient( $transient_key );
				$id      = $target->installed_identifier;
				if ( is_string( $id ) && is_object( $current ) && is_array( $current->response ?? null ) && isset( $current->response[ $id ] ) ) {
					$entry       = $current->response[ $id ];
					$offered_php = 'plugin' === $type
						? ( is_object( $entry ) ? ( $entry->requires_php ?? null ) : null )
						: ( is_array( $entry ) ? ( $entry['requires_php'] ?? null ) : null );
				}
				return $reply;
			};
			$count_pre_auto      = static function () use ( &$pre_auto_fired ): void {
				++$pre_auto_fired;
			};
			$unrelated_key       = 'plugin' === $type ? 'unrelated/unrelated.php' : 'unrelated-theme';
			$unrelated_preserved = true;
			$synthetic_detached  = true;
			$previous_transient  = get_site_transient( $transient_key );
			$observe_transient   = static function () use ( $transient_key, $unrelated_key, $target, &$unrelated_preserved, &$synthetic_detached ): void {
				$current             = get_site_transient( $transient_key );
				$unrelated_preserved = is_object( $current ) && is_array( $current->response ?? null ) && isset( $current->response[ $unrelated_key ] );
				$synthetic_detached  = ! is_object( $current ) || ! is_array( $current->response ?? null ) || ! isset( $current->response[ $target->installed_identifier ] );
			};
			if ( 'update' === $operation ) {
				set_site_transient(
					$transient_key,
					(object) array(
						'last_checked' => time(),
						'response'     => array( $unrelated_key => (object) array( 'new_version' => '9.9.9' ) ),
					)
				);
				add_action( 'upgrader_process_complete', $observe_transient, 10, 0 );
			}
			add_filter( 'pre_unzip_file', $observer, 10, 2 );
			add_filter( 'upgrader_pre_download', $observe_offer, 10, 1 );
			add_action( 'pre_auto_update', $count_pre_auto, 10, 0 );
			try {
				if ( $mixed_case && 'update' === $operation ) {
					$this->deploy_update( $target, $artifact, Outcome::DEPLOYED );
				} else {
					$result = $executor->execute_core( $target, $artifact );
					TestWorkspace::assert_that( $result->is_successful(), $type . ' ' . $operation . ' must succeed through the native adapter.' );
				}
				$facts = $executor->installed_facts( $target );
				TestWorkspace::assert_that( $version === $facts['version'] && false === $facts['active'], 'Installed bytes/version and inactive state must match.' );
				$path    = 'plugin' === $type ? WP_PLUGIN_DIR . '/' . $slug : get_theme_root() . '/' . $slug;
				$entries = scandir( dirname( $path ) );
				TestWorkspace::assert_that( is_array( $entries ) && in_array( $slug, $entries, true ), 'Actual installed directory case must match the admitted destination.' );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local installed fixture bytes.
				TestWorkspace::assert_that( file_get_contents( $path . '/proof.txt' ) === $version, 'Selected nested source must replace the installed payload.' );
				TestWorkspace::assert_that( ! file_exists( $path . '/outside.txt' ), 'Repository siblings must not enter the installed package.' );
				TestWorkspace::assert_that( ! file_exists( ABSPATH . '.maintenance' ) && ! wp_doing_cron(), 'Maintenance and cron scope must be restored.' );
				TestWorkspace::assert_that( $observed, 'Real upgrader must consume the exact local archive through the scoped hook.' );
				TestWorkspace::assert_that( 0 === $pre_auto_fired, 'Direct upgrader execution must never fire pre_auto_update.' );
				TestWorkspace::assert_that( 'install' === $operation || $offered_php === $requires_php, 'Native update must receive the package Requires PHP header.' );
				TestWorkspace::assert_that( 'install' === $operation || ( $unrelated_preserved && $synthetic_detached ), 'Update transient must preserve unrelated entries and detach the synthetic offer before upgrader_process_complete.' );
			} finally {
				remove_filter( 'pre_unzip_file', $observer, 10 );
				remove_filter( 'upgrader_pre_download', $observe_offer, 10 );
				remove_action( 'pre_auto_update', $count_pre_auto, 10 );
				if ( 'update' === $operation ) {
					remove_action( 'upgrader_process_complete', $observe_transient, 10 );
					if ( false === $previous_transient ) {
						delete_site_transient( $transient_key );
					} else {
						set_site_transient( $transient_key, $previous_transient );
					}
				}
				$artifact->cleanup();
			}
			TestWorkspace::assert_that( $before === $this->hooks(), 'Executor hooks must be restored after success.' );
		}
		if ( $mixed_case ) {
			return;
		}
		$this->refused_update( $type, $slug );
		$this->admitted_updates( $type, $slug );
		$this->failures( $type );
	}

	private function case_alias_installation(): void {
		$slug     = 'ran-root-alias-proof';
		$target   = new BranchTarget( 'plugin', $slug, 'install' );
		$artifact = $this->artifact( $target, '1.0.0', archive_root: strtoupper( $slug ) );
		$filtered = false;
		$reorder  = static function ( mixed $result ) use ( &$filtered ): mixed {
			if ( is_array( $result ) ) {
				$filtered = true;
				return array_reverse( $result, true ) + array( 'fixture_extension' => true );
			}
			return $result;
		};
		$executor = new WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive ): mixed {
				TestWorkspace::assert_that( 'install' === $action && 'plugin' === $type, 'Core must receive the plugin installation.' );
				$skin   = new \Automatic_Upgrader_Skin();
				$result = ( new \Plugin_Upgrader( $skin ) )->install( $archive );
				return true === $result ? $skin->result : $result;
			}
		);
		add_filter( 'upgrader_install_package_result', $reorder );
		try {
			$result = $executor->install_plugin( $artifact, $slug, null );
			TestWorkspace::assert_that( $filtered && $result->is_successful(), 'A case-differing ZIP root and reordered Core result with an extra field must succeed.' );
			TestWorkspace::assert_that( isset( get_plugins()[ $slug . '/' . $slug . '.php' ] ), 'The plugin must be installed in the exact case of the requested slug.' );
		} finally {
			remove_filter( 'upgrader_install_package_result', $reorder );
			$artifact->cleanup();
		}
	}

	private function refused_update( string $type, string $slug ): void {
		$target   = new BranchTarget( $type, $slug, 'update', 'packages/target', 'plugin' === $type ? $slug . '/' . $slug . '.php' : $slug );
		$artifact = $this->artifact( $target, '2.0.1' );
		$executor = new InstalledProofExecutor();
		// Explicit branch deploy uses direct upgraders: background auto-update switches and automatic_updater file-mod blocks never interfere, pre_auto_update never fires, and zero HTTP requests occur.
		$disable_bg      = static fn (): bool => true;
		$refuse_auto     = static fn (): bool => false;
		$block_auto_mods = static fn ( bool $allowed, string $context ): bool => 'automatic_updater' === $context ? false : $allowed;
		$pre_auto_calls  = 0;
		$http_calls      = 0;
		$count_pre_auto  = static function () use ( &$pre_auto_calls ): void {
			++$pre_auto_calls;
		};
		$block_http      = static function () use ( &$http_calls ): WP_Error {
			++$http_calls;
			return new WP_Error( 'http_blocked', 'Direct upgrader must not issue HTTP requests.' );
		};
		add_filter( 'automatic_updater_disabled', $disable_bg );
		add_filter( 'auto_update_' . $type, $refuse_auto );
		add_filter( 'file_mod_allowed', $block_auto_mods, 10, 2 );
		add_action( 'pre_auto_update', $count_pre_auto, 10, 0 );
		add_filter( 'pre_http_request', $block_http, 10, 0 );
		$before = $this->hooks();
		try {
			$result = $executor->execute_core( $target, $artifact );
			TestWorkspace::assert_that( $result->is_successful() && 0 === $pre_auto_calls && 0 === $http_calls, 'Direct upgrader update must proceed when background auto-updates are disabled without firing pre_auto_update or HTTP requests.' );
			TestWorkspace::assert_that( '2.0.1' === $executor->installed_facts( $target )['version'], 'Direct explicit update must install version 2.0.1.' );
			TestWorkspace::assert_that( $before === $this->hooks() && ! wp_doing_cron() && ! file_exists( ABSPATH . '.maintenance' ), 'Direct explicit update must restore all hooks and maintenance scope.' );
		} finally {
			remove_filter( 'automatic_updater_disabled', $disable_bg );
			remove_filter( 'auto_update_' . $type, $refuse_auto );
			remove_filter( 'file_mod_allowed', $block_auto_mods, 10 );
			remove_action( 'pre_auto_update', $count_pre_auto, 10 );
			remove_filter( 'pre_http_request', $block_http, 10 );
			$artifact->cleanup();
		}

		// Disabling ZipArchive via unzip_file_use_ziparchive=false must fail closed with zip_unavailable before PclZip can run.
		$no_zip_artifact = $this->artifact( $target, '3.0.0' );
		$disable_zip     = static fn (): bool => false;
		add_filter( 'unzip_file_use_ziparchive', $disable_zip, 10, 0 );
		$before          = $this->hooks();
		try {
			$result = $executor->execute_core( $target, $no_zip_artifact );
			TestWorkspace::assert_that( FailureReason::CORE_INVALID_REQUEST === $result->get_failure() && 'zip_unavailable' === $result->get_detail(), 'unzip_file_use_ziparchive=false must fail closed with CORE_INVALID_REQUEST/zip_unavailable.' );
			TestWorkspace::assert_that( '2.0.1' === $executor->installed_facts( $target )['version'], 'Refused ZipArchive toggle must retain installed version.' );
			TestWorkspace::assert_that( $before === $this->hooks() && ! wp_doing_cron() && ! file_exists( ABSPATH . '.maintenance' ), 'Failed ZipArchive toggle must restore all hooks and maintenance scope.' );
		} finally {
			remove_filter( 'unzip_file_use_ziparchive', $disable_zip, 10 );
			$no_zip_artifact->cleanup();
		}

		// Foreign upgrader_pre_download and pre_unzip_file bypass attempts must be refused at PHP_INT_MAX.
		$hijack_artifact = $this->artifact( $target, '3.0.0' );
		$hijack_download = static fn (): string => $hijack_artifact->get_path();
		add_filter( 'upgrader_pre_download', $hijack_download, 10, 0 );
		$before          = $this->hooks();
		try {
			$result = $executor->execute_core( $target, $hijack_artifact );
			TestWorkspace::assert_that( FailureReason::CORE_INVALID_REQUEST === $result->get_failure() && 'unverified_pre_download_result' === $result->get_detail(), 'Foreign non-false upgrader_pre_download reply must be refused.' );
			TestWorkspace::assert_that( '2.0.1' === $executor->installed_facts( $target )['version'] && $before === $this->hooks(), 'Foreign pre_download refusal must preserve installed package and hooks.' );
		} finally {
			remove_filter( 'upgrader_pre_download', $hijack_download, 10 );
		}

		$hijack_unzip = static fn (): bool => true;
		add_filter( 'pre_unzip_file', $hijack_unzip, 10, 0 );
		$before       = $this->hooks();
		try {
			$result = $executor->execute_core( $target, $hijack_artifact );
			TestWorkspace::assert_that( FailureReason::CORE_INVALID_REQUEST === $result->get_failure() && 'unverified_pre_unzip_result' === $result->get_detail(), 'Foreign non-null pre_unzip_file bypass must be refused.' );
			TestWorkspace::assert_that( '2.0.1' === $executor->installed_facts( $target )['version'] && $before === $this->hooks(), 'Foreign pre_unzip refusal must preserve installed package and hooks.' );
		} finally {
			remove_filter( 'pre_unzip_file', $hijack_unzip, 10 );
			$hijack_artifact->cleanup();
		}
	}

	private function admitted_updates( string $type, string $slug ): void {
		$wordpress = new InstalledProofExecutor();
		$id        = 'plugin' === $type ? $slug . '/' . $slug . '.php' : $slug;
		$base      = new BranchTarget( $type, $slug, 'update', 'packages/target', $id );
		$directory = $wordpress->target_directory( $base );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create controlled VCS marker to prove unconditional refusal.
		file_put_contents( $directory . '/.git', 'controlled marker' );
		$wc_artifact = $this->artifact( $base, '3.0.0' );
		$wc_reason   = $this->deploy_update( $base, $wc_artifact, Outcome::POLICY_BLOCKED );
		TestWorkspace::assert_that( FailureReason::TARGET_IS_WORKING_COPY === $wc_reason && is_file( $directory . '/.git' ), 'Unconditional working-copy refusal must retain marker and typed reason.' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove VCS marker before testing upgrade & rollback.
		unlink( $directory . '/.git' );

		// Parent-directory VCS checkout is refused by default and allowed only with allow_parent_vcs_checkout: true.
		$parent_git = dirname( $directory ) . '/.git';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create controlled parent VCS marker to prove O-B2.
		file_put_contents( $parent_git, 'controlled parent marker' );
		try {
			$parent_refused_reason = $this->deploy_update( $base, $this->artifact( $base, '2.1.0' ), Outcome::POLICY_BLOCKED );
			TestWorkspace::assert_that( FailureReason::PARENT_VCS_CHECKOUT === $parent_refused_reason, 'Parent VCS checkout must be refused by default with PARENT_VCS_CHECKOUT.' );
			$opt_in_target = new BranchTarget( $type, $slug, 'update', 'packages/target', $id, allow_parent_vcs_checkout: true );
			$this->deploy_update( $opt_in_target, $this->artifact( $opt_in_target, '2.1.0' ), Outcome::DEPLOYED );
			TestWorkspace::assert_that( '2.1.0' === $wordpress->installed_facts( $opt_in_target )['version'], 'Parent VCS opt-in must allow updating to 2.1.0.' );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove parent VCS marker before rollback proofs.
			unlink( $parent_git );
		}

		$commit = str_repeat( 'a', 40 );
		foreach ( array(
			'upgrade'           => array( '3.0.0', '2.1.0', null, false, Outcome::DEPLOYED ),
			'branch-head-older' => array( '1.0.0', '3.0.0', null, false, Outcome::DOWNGRADE_BLOCKED ),
			'commit-rollback'   => array( '1.0.0', '3.0.0', $commit, true, Outcome::DEPLOYED ),
		) as $attempt => [$version, $initial_version, $selected, $allow_downgrade, $expected] ) {
			$target   = new BranchTarget( $type, $slug, 'update', 'packages/target', $id, null, $selected, $allow_downgrade );
			$artifact = $this->artifact( $target, $version );
			$this->deploy_update( $target, $artifact, $expected );
			$installed_version = Outcome::DEPLOYED === $expected ? $version : $initial_version;
			TestWorkspace::assert_that( $installed_version === $wordpress->installed_facts( $target )['version'], 'Update must preserve or replace installed version for ' . $attempt );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Confirm installed payload version.
			TestWorkspace::assert_that( file_get_contents( $directory . '/proof.txt' ) === $installed_version, 'Installed fixture payload must match admitted version for ' . $attempt );
		}
	}

	private function deploy_update( BranchTarget $target, PreparedArchive $artifact, Outcome $expected ): ?FailureReason {
		$wordpress = new InstalledProofExecutor();
		$lock      = new WordPressUpdaterLock();
		$host      = new ConfigurableBranchHost(
			$artifact,
			read_target: static fn (): array => $wordpress->installed_facts( $target ),
			lock: $lock,
		);
		$outcome   = ( new BranchDeploymentRunner() )->run( $target, $host );
		TestWorkspace::assert_that( $expected === $outcome && $host->outcome === $outcome, 'Update must finish with expected Outcome.' );
		TestWorkspace::assert_that( ( Outcome::DEPLOYED === $expected ? 1 : 0 ) === $host->fence_calls, 'Update must fence only when mutating.' );
		TestWorkspace::assert_that( false === get_option( 'auto_updater.lock' ) && ! file_exists( ABSPATH . '.maintenance' ) && array() === glob( get_temp_dir() . 'ran-branch-proof-custody/*' ), 'Updates must release lock, maintenance, and custody.' );
		return $host->reason;
	}

	private function runner_entrypoint( string $type ): void {
		$slug         = 'ran-entrypoint-' . $type;
		$identifier   = 'plugin' === $type ? $slug . '/' . $slug . '.php' : $slug;
		$staging      = get_temp_dir() . 'ran-branch-proof-custody';
		$runner       = new BranchDeploymentRunner();
		$zip_for      = static fn ( string $version ): string => TestWorkspace::write_zip(
			wp_tempnam( 'branch-entrypoint.zip' ),
			'plugin' === $type
				? array( 'repository/packages/target/' . $slug . '.php' => "<?php\n/*\nPlugin Name: Entrypoint proof\nVersion: " . $version . "\n*/\n" )
				: array(
					'repository/packages/target/style.css' => "/*\nTheme Name: Entrypoint proof\nVersion: " . $version . "\n*/\n",
					'repository/packages/target/index.php' => '<?php // Entrypoint fixture.',
				)
		);
		$download_for = static function ( string $source ): \Closure {
			return static function ( string $destination, int $maximum_bytes ) use ( $source ): void {
				TestWorkspace::assert_that( filesize( $source ) <= $maximum_bytes && copy( $source, $destination ), 'Copy entrypoint fixture into production custody.' );
			};
		};

		foreach ( array(
			'install' => array( '1.0.0', 'install', $slug, $identifier ),
			'update'  => array( '2.0.0', 'update', 'plugin' === $type ? WP_PLUGIN_DIR . '/' . $identifier : get_theme_root() . '/' . $slug . '/style.css', null ),
		) as $phase => [$version, $operation, $entry, $expected_id] ) {
			$source  = $zip_for( $version );
			$options = new BranchDeploymentOptions(
				operation: $operation,
				staging_directory: $staging,
				subdirectory: 'packages/target',
				expected_identifier: $expected_id
			);
			try {
				$result = 'plugin' === $type
					? $runner->deploy_plugin( $entry, 'local-' . $phase, $download_for( $source ), $options )
					: $runner->deploy_theme( $entry, 'local-' . $phase, $download_for( $source ), $options );
				TestWorkspace::assert_that(
					Outcome::DEPLOYED === $result['outcome'] && null === $result['reason'] && null === $result['detail'] && ! $result['cleanup_failed'],
					'Runner deploy_' . $type . '() ' . $phase . ' must deploy cleanly on WordPress.'
				);
			} finally {
				wp_delete_file( $source );
			}
			$facts = ( new InstalledProofExecutor() )->installed_facts( new BranchTarget( $type, $slug, 'update', 'packages/target', $identifier ) );
			TestWorkspace::assert_that( $identifier === $facts['identifier'] && $version === $facts['version'] && ! $facts['active'], 'Runner deploy_' . $type . '() ' . $phase . ' must leave exact inactive version ' . $version );
		}

		// Re-installing over an already-installed package or an existing non-package folder must fail pre-lock with POLICY_BLOCKED before download.
		$existing_dl  = false;
		$install_opts = new BranchDeploymentOptions( operation: 'install' );
		$reinstall    = 'plugin' === $type
			? $runner->deploy_plugin(
				$slug,
				'local-reinstall',
				static function () use ( &$existing_dl ): void {
					$existing_dl = true;
				},
				$install_opts
			)
			: $runner->deploy_theme(
				$slug,
				'local-reinstall',
				static function () use ( &$existing_dl ): void {
					$existing_dl = true;
				},
				$install_opts
			);
		TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $reinstall['outcome'] && null === $reinstall['reason'] && ! $existing_dl, 'Runner deploy_' . $type . '() install over already-installed package must fail pre-lock with POLICY_BLOCKED.' );

		$non_pkg_slug = 'ran-existing-folder-' . $type;
		$non_pkg_dir  = ( 'plugin' === $type ? WP_PLUGIN_DIR : get_theme_root() ) . '/' . $non_pkg_slug;
		TestWorkspace::assert_that( ! file_exists( $non_pkg_dir ) && wp_mkdir_p( $non_pkg_dir ), 'Existing-folder proof requires a fresh non-package directory.' );
		try {
			$folder_dl     = false;
			$folder_result = 'plugin' === $type
				? $runner->deploy_plugin(
					$non_pkg_slug,
					'local-folder',
					static function () use ( &$folder_dl ): void {
						$folder_dl = true;
					},
					$install_opts
				)
				: $runner->deploy_theme(
					$non_pkg_slug,
					'local-folder',
					static function () use ( &$folder_dl ): void {
						$folder_dl = true;
					},
					$install_opts
				);
			TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $folder_result['outcome'] && null === $folder_result['reason'] && ! $folder_dl, 'Runner deploy_' . $type . '() install over existing non-package folder must fail pre-lock with POLICY_BLOCKED.' );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean synthetic non-package folder.
			rmdir( $non_pkg_dir );
		}

		$downloaded   = false;
		$staging_opts = new BranchDeploymentOptions( staging_directory: $staging );
		$block_mods   = static fn ( bool $allowed, string $context ): bool => 'ran_branch_updater' === $context ? false : $allowed;
		add_filter( 'file_mod_allowed', $block_mods, 10, 2 );
		try {
			$blocked = 'plugin' === $type
				? $runner->deploy_plugin(
					$identifier,
					'local-blocked',
					static function () use ( &$downloaded ): void {
						$downloaded = true;
					},
					$staging_opts
				)
				: $runner->deploy_theme(
					$slug,
					'local-blocked',
					static function () use ( &$downloaded ): void {
						$downloaded = true;
					},
					$staging_opts
				);
			TestWorkspace::assert_that( Outcome::POLICY_BLOCKED === $blocked['outcome'] && ! $downloaded, 'Runner deploy_' . $type . '() must enforce wp_is_file_mod_allowed(ran_branch_updater).' );
		} finally {
			remove_filter( 'file_mod_allowed', $block_mods, 10 );
		}
		TestWorkspace::assert_that( false === get_option( 'auto_updater.lock' ) && ! file_exists( ABSPATH . '.maintenance' ) && array() === glob( $staging . '/*' ), 'Runner deploy_' . $type . '() must release lock, maintenance, and custody.' );
	}

	private function failures( string $type ): void {
		$slug     = 'ran-branch-failure-' . $type;
		$target   = new BranchTarget( $type, $slug, 'install', 'packages/target' );
		$artifact = $this->artifact( $target, '1.0.0' );
		$executor = new InstalledProofExecutor();
		$veto     = static fn (): WP_Error => new WP_Error( 'controlled_local_veto' );
		add_filter( 'upgrader_pre_download', $veto, 5 );
		$before   = $this->hooks();
		try {
			$result = $executor->execute_core( $target, $artifact );
			TestWorkspace::assert_that( FailureReason::CORE_WORDPRESS_UNCERTAIN === $result->get_failure(), 'Native install returns null on early download veto; adapter must fail closed.' );
			TestWorkspace::assert_that( $before === $this->hooks(), 'Executor must retain pre-existing hooks and remove its hooks after failure.' );
		} finally {
			remove_filter( 'upgrader_pre_download', $veto, 5 );
		}
		$path = 'plugin' === $type ? WP_PLUGIN_DIR . '/' . $slug : get_theme_root() . '/' . $slug;
		TestWorkspace::assert_that( ! file_exists( $path ), 'Veto must prevent installation.' );

		$noise = static function ( mixed $response ): mixed {
			do_action(
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Inject a foreign native completion to prove result validation.
				'upgrader_process_complete',
				new \stdClass(),
				array(
					'type'   => 'unrelated',
					'action' => 'install',
				)
			);
			return $response;
		};
		add_filter( 'upgrader_pre_install', $noise );
		$before = $this->hooks();
		try {
			$result = $executor->execute_core( $target, $artifact );
			TestWorkspace::assert_that( FailureReason::CORE_OPERATION_MISMATCH === $result->get_failure(), 'Foreign completion must prevent a success claim.' );
			TestWorkspace::assert_that( is_file( $path . '/proof.txt' ), 'Mismatch proof must still exercise actual installed bytes.' );
			TestWorkspace::assert_that( $before === $this->hooks(), 'Mismatch must restore executor hook scope.' );
		} finally {
			remove_filter( 'upgrader_pre_install', $noise );
			$artifact->cleanup();
		}
	}

	private function artifact( BranchTarget $target, string $version, ?string $main_file = null, bool $omit_style = false, string $archive_root = 'repository', string $extra_headers = '' ): PreparedArchive {
		$prefix  = $archive_root . '/' . ( null === $target->subdirectory ? '' : $target->subdirectory . '/' );
		$entries = array();
		if ( 'plugin' === $target->package_type ) {
			$entries[ $prefix . ( $main_file ?? $target->slug . '.php' ) ] = "<?php\n/*\nPlugin Name: Branch proof\nVersion: " . $version . "\n" . $extra_headers . "*/\n";
			if ( 'Bootstrap.php' === $main_file ) {
				$entries[ $prefix . 'fixtures/nested.php' ] = "<?php\n/*\nPlugin Name: Nested fixture\nVersion: 1.0.0\n*/\n";
			}
		} else {
			$entries[ $prefix . ( $omit_style ? 'missing-style.css' : 'style.css' ) ] = "/*\nTheme Name: Branch proof\nVersion: " . $version . "\n" . $extra_headers . "*/\n";
			$entries[ $prefix . 'index.php' ] = '<?php // Local fixture.';
		}
		$entries[ $prefix . 'proof.txt' ] = $version;
		if ( null !== $target->subdirectory ) {
			$entries[ $archive_root . '/outside.txt' ] = 'excluded';
		}
		$source  = TestWorkspace::write_zip( wp_tempnam( 'branch-proof.zip' ), $entries );
		$acquire = static function ( string $destination, int $maximum_artifact_bytes ) use ( $source ): void {
			TestWorkspace::assert_that( filesize( $source ) <= $maximum_artifact_bytes && copy( $source, $destination ), 'Copy controlled fixture into production custody.' );
		};
		try {
			return PreparedArchive::download_and_validate( $target->selected_commit ?? 'local', $acquire, $target, get_temp_dir() . 'ran-branch-proof-custody' );
		} finally {
			wp_delete_file( $source );
		}
	}

	/**
	 * Prove pre-move temp_restores disarm, synchronous post-move rollback under the lock,
	 * zero-HTTP-loopback active-plugin update, and mid-update PHP crash shutdown recovery.
	 */
	private function active_plugin_crash_recovery(): void {
		$slug       = 'ran-crash-recovery-plugin';
		$identifier = $slug . '/' . $slug . '.php';
		$staging    = get_temp_dir() . 'ran-branch-proof-custody';
		$runner     = new BranchDeploymentRunner();
		$make_zip   = static fn ( string $body ): string => TestWorkspace::write_zip(
			wp_tempnam( 'branch-crash-proof.zip' ),
			array( 'repository/' . $slug . '/' . $slug . '.php' => $body )
		);
		$download   = static function ( string $source ): \Closure {
			return static function ( string $destination, int $maximum_bytes ) use ( $source ): void {
				TestWorkspace::assert_that( filesize( $source ) <= $maximum_bytes && copy( $source, $destination ), 'Copy crash-recovery fixture into custody.' );
			};
		};
		$good_v1    = "<?php\n/*\nPlugin Name: Crash Recovery Proof\nVersion: 1.0.0\n*/\nfunction ran_branch_crash_proof_version(): string {\n\treturn '1.0.0';\n}\n";
		$v1_zip     = $make_zip( $good_v1 );
		try {
			$installed = $runner->deploy_plugin(
				$slug,
				'local-v1',
				$download( $v1_zip ),
				new BranchDeploymentOptions( operation: 'install', staging_directory: $staging, subdirectory: $slug )
			);
			TestWorkspace::assert_that( Outcome::DEPLOYED === $installed['outcome'], 'Crash-recovery v1.0.0 must install cleanly.' );
			$activated = activate_plugin( $identifier );
			TestWorkspace::assert_that( null === $activated && is_plugin_active( $identifier ), 'Crash-recovery v1.0.0 must activate cleanly.' );
			TestWorkspace::assert_that( 'healthy:1.0.0' === self::boot_check(), 'Fresh WordPress boot must load active v1.0.0 cleanly.' );

			// 1. Pre-move source_selection failure must disarm WP_Upgrader::$temp_restores and leave a decoy temp backup untouched.
			$decoy_dir = WP_CONTENT_DIR . '/upgrade-temp-backup/plugins/' . $slug;
			TestWorkspace::assert_that( wp_mkdir_p( $decoy_dir ), 'Decoy temp-backup directory must be created.' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create decoy backup to prove pre-move failure does not restore it.
			file_put_contents( $decoy_dir . '/' . $slug . '.php', "<?php\n/*\nPlugin Name: Crash Recovery Proof\nVersion: 0.0.1\n*/\n" );
			$v2_good_zip    = $make_zip( "<?php\n/*\nPlugin Name: Crash Recovery Proof\nVersion: 2.0.0\n*/\n" );
			$reject_source  = static fn (): WP_Error => new WP_Error( 'incompatible_archive', 'controlled source failure' );
			$shutdown_count = $this->shutdown_upgrader_callback_count();
			add_filter( 'upgrader_source_selection', $reject_source, 20 );
			try {
				$pre_move         = $runner->deploy_plugin(
					$identifier,
					'local-pre-move',
					$download( $v2_good_zip ),
					new BranchDeploymentOptions( staging_directory: $staging, subdirectory: $slug )
				);
				$pre_move_outcome = $pre_move['outcome'] instanceof Outcome ? $pre_move['outcome']->value : $pre_move['outcome'];
				$pre_move_reason  = null === $pre_move['reason'] ? 'null' : $pre_move['reason']->value;
				TestWorkspace::assert_that(
					Outcome::UPGRADER_FAILED === $pre_move['outcome']
						&& FailureReason::CORE_WORDPRESS_FAILED === $pre_move['reason']
						&& 'incompatible_archive' === $pre_move['detail'],
					'Pre-move source failure must return UPGRADER_FAILED with incompatible_archive (got ' . $pre_move_outcome . '/' . $pre_move_reason . '/' . ( $pre_move['detail'] ?? 'null' ) . ').'
				);
				TestWorkspace::assert_that( $shutdown_count === $this->shutdown_upgrader_callback_count(), 'Pre-move failure must leave no WP_Upgrader shutdown restore/delete callbacks.' );
				TestWorkspace::assert_that( is_file( $decoy_dir . '/' . $slug . '.php' ), 'Pre-move failure must not restore or delete a pre-existing decoy temp backup.' );
				TestWorkspace::assert_that( 'healthy:1.0.0' === self::boot_check(), 'Active v1.0.0 must remain intact and boot healthy after pre-move failure.' );
			} finally {
				remove_filter( 'upgrader_source_selection', $reject_source, 20 );
				wp_delete_file( $v2_good_zip );
				wp_delete_file( $decoy_dir . '/' . $slug . '.php' );
				if ( is_dir( $decoy_dir ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove decoy temp-backup directory.
					rmdir( $decoy_dir );
				}
			}

			// 2. Post-move install failure must run restore_temp_backup() and delete_temp_backup() synchronously under the lock.
			$v2_post_zip   = $make_zip( "<?php\n/*\nPlugin Name: Crash Recovery Proof\nVersion: 2.0.0\n*/\n" );
			$fail_postmove = static function ( mixed $result, array $extra ) use ( $identifier ): mixed {
				if ( ( $extra['plugin'] ?? null ) === $identifier ) {
					return new WP_Error( 'copy_failed', 'controlled post-move failure' );
				}
				return $result;
			};
			add_filter( 'upgrader_install_package_result', $fail_postmove, 10, 2 );
			try {
				$post_move         = $runner->deploy_plugin(
					$identifier,
					'local-post-move',
					$download( $v2_post_zip ),
					new BranchDeploymentOptions( staging_directory: $staging, subdirectory: $slug )
				);
				$post_move_outcome = $post_move['outcome'] instanceof Outcome ? $post_move['outcome']->value : $post_move['outcome'];
				$post_move_reason  = null === $post_move['reason'] ? 'null' : $post_move['reason']->value;
				TestWorkspace::assert_that(
					Outcome::UPGRADER_FAILED === $post_move['outcome']
						&& FailureReason::CORE_WORDPRESS_FAILED === $post_move['reason']
						&& 'copy_failed' === $post_move['detail'],
					'Post-move failure must restore synchronously under the lock and return UPGRADER_FAILED (got ' . $post_move_outcome . '/' . $post_move_reason . '/' . ( $post_move['detail'] ?? 'null' ) . ').'
				);
				TestWorkspace::assert_that( $shutdown_count === $this->shutdown_upgrader_callback_count(), 'Post-move failure must remove WP_Upgrader shutdown hooks after synchronous rollback.' );
				TestWorkspace::assert_that( ! is_dir( $decoy_dir ), 'Post-move synchronous rollback must clean up upgrade-temp-backup under the lock.' );
				TestWorkspace::assert_that( false === get_option( 'auto_updater.lock' ) && ! file_exists( ABSPATH . '.maintenance' ), 'Lock and maintenance must be cleared after post-move rollback.' );
				$facts = ( new InstalledProofExecutor() )->installed_facts( new BranchTarget( 'plugin', $slug, 'update', $slug, $identifier ) );
				TestWorkspace::assert_that( '1.0.0' === $facts['version'] && true === $facts['active'], 'Post-move rollback must preserve v1.0.0 and active state.' );
				TestWorkspace::assert_that( 'healthy:1.0.0' === self::boot_check(), 'Next request must boot healthy at v1.0.0 after synchronous post-move rollback.' );
			} finally {
				remove_filter( 'upgrader_install_package_result', $fail_postmove, 10 );
				wp_delete_file( $v2_post_zip );
			}

			// 2b. Foreign pre_unzip_file refusal must propagate WP_Error and leave any decoy temp backup untouched.
			TestWorkspace::assert_that( wp_mkdir_p( $decoy_dir ), 'Decoy temp-backup directory must be created for pre_unzip refusal proof.' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create decoy backup to prove custody refusal never restores it.
			file_put_contents( $decoy_dir . '/' . $slug . '.php', "<?php\n/*\nPlugin Name: Crash Recovery Proof\nVersion: 0.0.1\n*/\n" );
			$v2_unzip_zip    = $make_zip( "<?php\n/*\nPlugin Name: Crash Recovery Proof\nVersion: 2.0.0\n*/\n" );
			$hijack_preunzip = static fn (): bool => true;
			add_filter( 'pre_unzip_file', $hijack_preunzip, 10 );
			try {
				$refused         = $runner->deploy_plugin(
					$identifier,
					'local-pre-unzip',
					$download( $v2_unzip_zip ),
					new BranchDeploymentOptions( staging_directory: $staging, subdirectory: $slug )
				);
				$refused_outcome = $refused['outcome'] instanceof Outcome ? $refused['outcome']->value : $refused['outcome'];
				$refused_reason  = null === $refused['reason'] ? 'null' : $refused['reason']->value;
				TestWorkspace::assert_that(
					Outcome::UPGRADER_FAILED === $refused['outcome']
						&& FailureReason::CORE_INVALID_REQUEST === $refused['reason']
						&& 'unverified_pre_unzip_result' === $refused['detail'],
					'Foreign pre_unzip_file refusal must return UPGRADER_FAILED with unverified_pre_unzip_result (got ' . $refused_outcome . '/' . $refused_reason . '/' . ( $refused['detail'] ?? 'null' ) . ').'
				);
				TestWorkspace::assert_that( $shutdown_count === $this->shutdown_upgrader_callback_count(), 'Custody refusal must leave no WP_Upgrader shutdown callbacks.' );
				TestWorkspace::assert_that( is_file( $decoy_dir . '/' . $slug . '.php' ), 'Custody refusal must not restore or delete a pre-existing decoy temp backup.' );
				TestWorkspace::assert_that( false === get_option( 'auto_updater.lock' ) && ! file_exists( ABSPATH . '.maintenance' ), 'Lock and maintenance must be cleared after custody refusal.' );
				TestWorkspace::assert_that( 'healthy:1.0.0' === self::boot_check(), 'Active v1.0.0 must stay intact after pre_unzip custody refusal.' );
			} finally {
				remove_filter( 'pre_unzip_file', $hijack_preunzip, 10 );
				wp_delete_file( $v2_unzip_zip );
				wp_delete_file( $decoy_dir . '/' . $slug . '.php' );
				if ( is_dir( $decoy_dir ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove decoy temp-backup directory.
					rmdir( $decoy_dir );
				}
			}

			// 2c. A hook throwing after move_to_temp_backup_dir() must still restore v1.0.0 synchronously before clearing maintenance.
			$v2_throw_zip = $make_zip( "<?php\n/*\nPlugin Name: Crash Recovery Proof\nVersion: 2.0.0\n*/\n" );
			$throw_clear  = static function ( mixed $removed, string $local_destination, string $remote_destination, array $extra ) use ( $identifier ): mixed {
				unset( $removed, $local_destination, $remote_destination );
				if ( ( $extra['plugin'] ?? null ) === $identifier ) {
					throw new RuntimeException( 'controlled clear_destination exception' );
				}
				return true;
			};
			add_filter( 'upgrader_clear_destination', $throw_clear, 20, 4 );
			try {
				$thrown         = $runner->deploy_plugin(
					$identifier,
					'local-throw-clear',
					$download( $v2_throw_zip ),
					new BranchDeploymentOptions( staging_directory: $staging, subdirectory: $slug )
				);
				$thrown_outcome = $thrown['outcome'] instanceof Outcome ? $thrown['outcome']->value : $thrown['outcome'];
				$thrown_reason  = null === $thrown['reason'] ? 'null' : $thrown['reason']->value;
				TestWorkspace::assert_that(
					Outcome::RESTORATION_UNCERTAIN === $thrown['outcome']
						&& FailureReason::CORE_WORDPRESS_UNCERTAIN === $thrown['reason']
						&& 'exception' === $thrown['detail'],
					'Throwing clear_destination hook must return RESTORATION_UNCERTAIN/exception (got ' . $thrown_outcome . '/' . $thrown_reason . '/' . ( $thrown['detail'] ?? 'null' ) . ').'
				);
				TestWorkspace::assert_that( $shutdown_count === $this->shutdown_upgrader_callback_count(), 'Post-backup throw must leave no WP_Upgrader shutdown callbacks.' );
				TestWorkspace::assert_that( ! is_dir( $decoy_dir ), 'Post-backup throw must clean up upgrade-temp-backup after synchronous restore.' );
				TestWorkspace::assert_that( false === get_option( 'auto_updater.lock' ) && ! file_exists( ABSPATH . '.maintenance' ), 'Lock and maintenance must be cleared after confirmed post-backup restore.' );
				$facts = ( new InstalledProofExecutor() )->installed_facts( new BranchTarget( 'plugin', $slug, 'update', $slug, $identifier ) );
				TestWorkspace::assert_that( '1.0.0' === $facts['version'] && true === $facts['active'], 'Post-backup throw must restore active v1.0.0.' );
				TestWorkspace::assert_that( 'healthy:1.0.0' === self::boot_check(), 'Next request must boot healthy at v1.0.0 after post-backup throw recovery.' );
			} finally {
				remove_filter( 'upgrader_clear_destination', $throw_clear, 20 );
				wp_delete_file( $v2_throw_zip );
			}

			// 3a. Prove active-plugin direct bulk_upgrade() issues zero loopback HTTP requests.
			$v2_clean_zip = $make_zip( "<?php\n/*\nPlugin Name: Crash Recovery Proof\nVersion: 2.0.0\n*/\nfunction ran_branch_crash_proof_version(): string { return '2.0.0'; }\n" );
			$http_calls   = 0;
			$block_http   = static function () use ( &$http_calls ): WP_Error {
				++$http_calls;
				return new WP_Error( 'http_blocked', 'Direct upgrader must not issue loopback HTTP scrapes.' );
			};
			add_filter( 'pre_http_request', $block_http, 10, 0 );
			try {
				$upgraded = $runner->deploy_plugin(
					$identifier,
					'local-clean-v2',
					$download( $v2_clean_zip ),
					new BranchDeploymentOptions( staging_directory: $staging, subdirectory: $slug )
				);
				TestWorkspace::assert_that( Outcome::DEPLOYED === $upgraded['outcome'] && 0 === $http_calls, 'Active-plugin update via direct bulk_upgrade() must succeed with zero HTTP loopback calls.' );
				TestWorkspace::assert_that( 'healthy:2.0.0' === self::boot_check(), 'Next request after clean active-plugin update must boot healthy at v2.0.0.' );
			} finally {
				remove_filter( 'pre_http_request', $block_http, 10 );
				wp_delete_file( $v2_clean_zip );
			}

			// 3b. Child-process abrupt termination mid-update after move_to_temp_backup_dir() must restore v2.0.0, clear .maintenance, unlink staged archive, and release auto_updater.lock.
			$fatal_crash_zip = $make_zip( "<?php\n/*\nPlugin Name: Crash Recovery Proof\nVersion: 3.0.0\n*/\nfunction ran_branch_crash_proof_version(): string { return '3.0.0'; }\n" );
			$crash_receipt   = get_temp_dir() . 'ran-branch-crash-receipt-' . wp_generate_uuid4() . '.txt';
			try {
				$crash_result = TestWorkspace::run_php_child( array( __FILE__, '--fatal-crash-probe', $identifier, $slug, $fatal_crash_zip, $staging, $crash_receipt ) );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local crash-hook receipt written immediately before child termination.
				$receipt_body = is_file( $crash_receipt ) ? trim( (string) file_get_contents( $crash_receipt ) ) : '';
				TestWorkspace::assert_that( 1 === $crash_result['exit_code'] && 'crash_hook_reached' === $receipt_body, 'Fatal crash probe must reach upgrader_clear_destination and terminate with exit status 1.' );
				TestWorkspace::assert_that( false === get_option( 'auto_updater.lock' ) && ! file_exists( ABSPATH . '.maintenance' ), 'Fatal mid-update crash must clear .maintenance and release auto_updater.lock at shutdown.' );
				TestWorkspace::assert_that( ! is_dir( $decoy_dir ), 'Fatal mid-update crash must clean up upgrade-temp-backup after shutdown:9 restore.' );
				TestWorkspace::assert_that( array() === glob( $staging . '/*' ), 'Fatal mid-update crash must unlink staged archive at shutdown:PHP_INT_MAX-2.' );
				wp_clean_plugins_cache( false );
				$facts = ( new InstalledProofExecutor() )->installed_facts( new BranchTarget( 'plugin', $slug, 'update', $slug, $identifier ) );
				TestWorkspace::assert_that( '2.0.0' === $facts['version'] && true === $facts['active'], 'Fatal mid-update crash must restore active v2.0.0.' );
				TestWorkspace::assert_that( 'healthy:2.0.0' === self::boot_check(), 'Next request after fatal mid-update crash must boot healthy at v2.0.0.' );
			} finally {
				wp_delete_file( $fatal_crash_zip );
				if ( is_file( $crash_receipt ) ) {
					wp_delete_file( $crash_receipt );
				}
			}
		} finally {
			wp_delete_file( $v1_zip );
			deactivate_plugins( $identifier, true );
			$plugin_dir = WP_PLUGIN_DIR . '/' . $slug;
			if ( is_dir( $plugin_dir ) ) {
				wp_delete_file( $plugin_dir . '/' . $slug . '.php' );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove synthetic active-plugin fixture directory.
				rmdir( $plugin_dir );
			}
			wp_clean_plugins_cache( false );
		}
	}

	private static function boot_check(): string {
		$result = TestWorkspace::run_php_child( array( __FILE__, '--boot-check' ) );
		TestWorkspace::assert_that( 0 === $result['exit_code'], 'Child WordPress probe failed with exit ' . $result['exit_code'] . ': ' . $result['stderr'] );
		return $result['stdout'];
	}

	private function shutdown_upgrader_callback_count(): int {
		global $wp_filter;
		$count = 0;
		$hook  = $wp_filter['shutdown'] ?? null;
		if ( ! $hook instanceof \WP_Hook ) {
			return 0;
		}
		foreach ( $hook->callbacks as $entries ) {
			foreach ( $entries as $entry ) {
				$callback = $entry['function'] ?? null;
				if ( is_array( $callback ) && ( $callback[0] ?? null ) instanceof \WP_Upgrader && in_array( $callback[1] ?? null, array( 'restore_temp_backup', 'delete_temp_backup' ), true ) ) {
					++$count;
				}
			}
		}
		return $count;
	}

	/**
	 * @return array<string,array<int,array<string,array{function:callable,accepted_args:int}>>>
	 */
	private function hooks(): array {
		global $wp_filter;
		$result = array();
		foreach ( array( 'upgrader_pre_download', 'pre_unzip_file', 'upgrader_source_selection', 'upgrader_install_package_result', 'upgrader_process_complete', 'site_transient_update_plugins', 'site_transient_update_themes', 'async_update_translation', 'automatic_updater_disabled', 'auto_update_plugin', 'auto_update_theme', 'automatic_updates_is_vcs_checkout', 'wp_doing_cron', 'wp_maybe_auto_update' ) as $hook ) {
			$result[ $hook ] = isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : array();
		}
		return $result;
	}
}

$ran_wp_branch_updater_site = getenv( 'RAN_BRANCH_WORDPRESS_PATH' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local disposable-site marker before loading WordPress.
if ( ! is_string( $ran_wp_branch_updater_site ) || '1' !== getenv( 'RAN_BRANCH_DISPOSABLE' ) || ! is_file( $ran_wp_branch_updater_site . '/.ran-branch-disposable' ) || 'RAN Branch disposable site' !== trim( (string) file_get_contents( $ran_wp_branch_updater_site . '/.ran-branch-disposable' ) ) ) {
	throw new RuntimeException( 'A marked disposable WordPress site is required.' );
}
$ran_wp_branch_updater_args = is_array( $argv ?? null ) ? $argv : array();
$ran_wp_branch_updater_mode = $ran_wp_branch_updater_args[1] ?? null;
require $ran_wp_branch_updater_site . '/wp-load.php';
if ( '--boot-check' === $ran_wp_branch_updater_mode ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Closed CLI probe output.
	echo function_exists( 'ran_branch_crash_proof_version' ) ? 'healthy:' . ran_branch_crash_proof_version() . "\n" : "missing\n";
	return;
}
require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/InstalledProofExecutor.php';
TestWorkspace::assert_that( realpath( ABSPATH ) === realpath( $ran_wp_branch_updater_site ) && ! is_link( $ran_wp_branch_updater_site ) && realpath( WP_CONTENT_DIR ) === realpath( $ran_wp_branch_updater_site . '/wp-content' ) && ! is_link( WP_CONTENT_DIR ) && 'http://localhost' === untrailingslashit( home_url() ), 'Proof requires the exact disposable site, content directory and local URL.' );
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
		'local-fatal-crash',
		static function ( string $destination ) use ( $ran_wp_branch_updater_zip ): void {
			copy( $ran_wp_branch_updater_zip, $destination );
		},
		new BranchDeploymentOptions( staging_directory: $ran_wp_branch_updater_staging, subdirectory: $ran_wp_branch_updater_slug )
	);
	return;
}
if ( in_array( '--lock-contender', $argv ?? array(), true ) ) {
	InstalledWordPressProof::lock_contender();
	return;
}
( new InstalledWordPressProof() )->run();
echo "PASS 1.0 Branch updates and rollbacks, pre-lock child-theme preflight, native executor, and database lock installed proofs\n";
