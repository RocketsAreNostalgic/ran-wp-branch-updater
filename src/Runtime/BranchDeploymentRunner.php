<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Runtime;

use Closure;
use InvalidArgumentException;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\PluginFileIdentifier;
use RAN\UpdaterSupport\V1\TargetWorkingCopy;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\BranchHost;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;
use Throwable;

/**
 * Stateless-per-call synchronous runner for one branch plugin or theme deployment.
 *
 * Owns the security-sensitive sequence: pre-lock policy/baseline/acquisition/preflight/head
 * checks, locked rechecks, unconditional working-copy refusal, mutation fence, direct
 * WordPressCorePackageExecutor invocation, postcondition verification, cleanup, and finish().
 *
 * @phpstan-type TargetSnapshot array{identifier:string,version:string,active:bool}
 * @phpstan-type RunState array{artifact:?PreparedArchive,fenced:bool,cleanup_attempted:bool,cleanup_failed:bool,stage:Outcome,reason:?FailureReason,detail:?string}
 * @phpstan-type DeploymentResult array{outcome:Outcome|string,reason:?FailureReason,detail:?string,cleanup_failed:bool}
 */
final class BranchDeploymentRunner {
	private WordPressCorePackageExecutor $executor;

	/** @param (Closure(BranchTarget): string)|null $target_directory_resolver */
	public function __construct(
		?WordPressCorePackageExecutor $executor = null,
		private ?string $maintenance_path = null,
		private ?Closure $target_directory_resolver = null
	) {
		$this->executor = $executor ?? new WordPressCorePackageExecutor();
	}

	/**
	 * Run one synchronous branch deployment and settle its terminal outcome through $host->finish().
	 *
	 * @throws BranchFailure When lock storage, lock release, or durability is ambiguous ($ambiguous = true).
	 */
	public function run( BranchTarget $target, BranchHost $host ): Outcome|string {
		$state = array(
			'artifact'          => null,
			'fenced'            => false,
			'cleanup_attempted' => false,
			'cleanup_failed'    => false,
			'stage'             => Outcome::POLICY_BLOCKED,
			'reason'            => null,
			'detail'            => null,
		);
		try {
			$artifact       = $this->prepare_before_lock( $target, $host, $state );
			$state['stage'] = Outcome::LOCK_UNAVAILABLE;
			$outcome        = $host->with_lock(
				function () use ( $target, $host, $artifact, &$state ): Outcome {
					try {
						return $this->execute_locked( $target, $host, $artifact, $state );
					} catch ( Throwable $failure ) {
						$this->capture_reason( $failure, $state );
						throw $failure;
					} finally {
						$this->cleanup_artifact( $artifact, $state );
					}
				}
			);
		} catch ( Throwable $failure ) {
			$outcome = $this->handle_failure( $failure, $state );
		} finally {
			$state['artifact'] = null;
		}
		if ( $state['cleanup_failed'] && null === $state['reason'] ) {
			$state['reason'] = FailureReason::CLEANUP_ALSO_FAILED;
		}
		try {
			$host->finish( $outcome, $state['reason'], $state['detail'], $state['cleanup_failed'] );
		} catch ( Throwable $terminal_failure ) {
			$found = BranchFailure::find( $terminal_failure );
			if ( null !== $found && $found->ambiguous ) {
				throw $state['cleanup_failed'] && ! $found->cleanup_failed ? $found->with_cleanup_failed() : $found;
			}
			throw $terminal_failure;
		}
		return $outcome;
	}

	/**
	 * Deploy one plugin branch archive using the built-in WordPress host adapter.
	 *
	 * Accepts a relative `slug/file.php` identifier, an absolute file path strictly inside
	 * `WP_PLUGIN_DIR`, or (for `'install'` only) a bare plugin folder slug. Symlinked
	 * plugins resolving outside `WP_PLUGIN_DIR` should pass the relative `slug/file.php`
	 * identifier.
	 *
	 * WordPress Core's temporary backup restore and cleanup run on PHP `shutdown` after
	 * `WordPressUpdaterLock::run()` releases the lock; callers (such as long-running CLI
	 * processes) must not retry in the same PHP process after an uncertain result.
	 *
	 * @param callable(string, int): void $download
	 * @return DeploymentResult
	 * @throws InvalidArgumentException When target arguments, resolved ref, staging directory, or byte limits are invalid.
	 * @throws BranchFailure            When lock storage, lock release, or durability is ambiguous ($ambiguous = true).
	 */
	public function plugin(
		string $plugin_file,
		string $resolved_ref,
		callable $download,
		string $operation = 'update',
		?string $staging_directory = null,
		?string $subdirectory = null,
		?string $expected_identifier = null,
		?string $selected_commit = null,
		bool $allow_downgrade = false,
		int $maximum_artifact_bytes = PreparedArchive::DEFAULT_MAXIMUM_ARTIFACT_BYTES,
		?WordPressUpdaterLock $lock = null
	): array {
		if ( ! in_array( $operation, array( 'install', 'update' ), true ) ) {
			throw new InvalidArgumentException( 'Invalid deployment operation.' );
		}
		$parsed = self::normalize_plugin_file( $plugin_file, $operation, $expected_identifier );
		return $this->deploy_package(
			new BranchTarget( 'plugin', $parsed['slug'], $operation, $subdirectory, $parsed['installed_identifier'], $parsed['expected_identifier'], $selected_commit, $allow_downgrade ),
			$resolved_ref,
			$download,
			$staging_directory,
			$maximum_artifact_bytes,
			$lock
		);
	}

	/**
	 * Deploy one theme branch archive using the built-in WordPress host adapter.
	 *
	 * Accepts a bare stylesheet slug or an absolute `style.css` path strictly inside a
	 * registered WordPress theme root.
	 *
	 * WordPress Core's temporary backup restore and cleanup run on PHP `shutdown` after
	 * `WordPressUpdaterLock::run()` releases the lock; callers (such as long-running CLI
	 * processes) must not retry in the same PHP process after an uncertain result.
	 *
	 * @param callable(string, int): void $download
	 * @return DeploymentResult
	 * @throws InvalidArgumentException When target arguments, resolved ref, staging directory, or byte limits are invalid.
	 * @throws BranchFailure            When lock storage, lock release, or durability is ambiguous ($ambiguous = true).
	 */
	public function theme(
		string $stylesheet,
		string $resolved_ref,
		callable $download,
		string $operation = 'update',
		?string $staging_directory = null,
		?string $subdirectory = null,
		?string $expected_identifier = null,
		?string $selected_commit = null,
		bool $allow_downgrade = false,
		int $maximum_artifact_bytes = PreparedArchive::DEFAULT_MAXIMUM_ARTIFACT_BYTES,
		?WordPressUpdaterLock $lock = null
	): array {
		if ( ! in_array( $operation, array( 'install', 'update' ), true ) ) {
			throw new InvalidArgumentException( 'Invalid deployment operation.' );
		}
		$slug = self::normalize_stylesheet( $stylesheet, $operation );
		return $this->deploy_package(
			new BranchTarget( 'theme', $slug, $operation, $subdirectory, 'update' === $operation ? $slug : null, 'install' === $operation ? ( $expected_identifier ?? $slug ) : $expected_identifier, $selected_commit, $allow_downgrade ),
			$resolved_ref,
			$download,
			$staging_directory,
			$maximum_artifact_bytes,
			$lock
		);
	}

	/**
	 * @param callable(string, int): void $download
	 * @return DeploymentResult
	 * @throws InvalidArgumentException When resolved ref, staging directory, or artifact byte limits are invalid.
	 * @throws BranchFailure            When lock storage, lock release, or durability is ambiguous ($ambiguous = true).
	 */
	private function deploy_package(
		BranchTarget $target,
		string $resolved_ref,
		callable $download,
		?string $staging_directory,
		int $maximum_artifact_bytes,
		?WordPressUpdaterLock $lock
	): array {
		if ( '' === trim( $resolved_ref ) || 0 !== preg_match( '/[\x00-\x1F\x7F]/', $resolved_ref ) ) {
			throw new InvalidArgumentException( 'Invalid resolved reference.' );
		}
		ArchiveSafety::maximum_expanded_bytes( $maximum_artifact_bytes );
		$owned_dir = null;
		if ( null === $staging_directory ) {
			try {
				$staging_directory = rtrim( function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'ran-branch-updater-' . bin2hex( random_bytes( 16 ) );
			} catch ( Throwable ) {
				return array(
					'outcome'        => Outcome::ARCHIVE_DOWNLOAD_FAILED,
					'reason'         => FailureReason::ARCHIVE_PREPARE_FAILED,
					'detail'         => null,
					'cleanup_failed' => false,
				);
			}
			$owned_dir = $staging_directory;
		} elseif ( '' === trim( $staging_directory ) || 0 !== preg_match( '/[\x00-\x1F\x7F]/', $staging_directory ) ) {
			throw new InvalidArgumentException( 'Invalid staging directory.' );
		}
		$acquire = static fn (): PreparedArchive => PreparedArchive::download_and_validate( $resolved_ref, $download, $target, $staging_directory, $maximum_artifact_bytes );
		$host    = new class( $target, $acquire, $lock ?? new WordPressUpdaterLock() ) implements BranchHost {
			/** @var array{outcome:Outcome|string,reason:?FailureReason,detail:?string,cleanup_failed:bool} */
			public array $result = array(
				'outcome'        => Outcome::POLICY_BLOCKED,
				'reason'         => null,
				'detail'         => null,
				'cleanup_failed' => false,
			);

			/** @param Closure(): PreparedArchive $acquire */
			public function __construct(
				private readonly BranchTarget $target,
				private readonly Closure $acquire,
				private readonly WordPressUpdaterLock $lock
			) {}

			public function acquire_archive(): PreparedArchive {
				return ( $this->acquire )();
			}

			public function verify_current_head(): void {}

			public function read_target( string $phase ): ?array {
				if ( 'plugin' === $this->target->package_type ) {
					if ( ( ! function_exists( 'get_plugins' ) || ! function_exists( 'is_plugin_active' ) || ! function_exists( 'wp_clean_plugins_cache' ) )
						&& defined( 'ABSPATH' ) && '' !== trim( ABSPATH ) && is_file( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
						require_once ABSPATH . 'wp-admin/includes/plugin.php';
					}
					if ( function_exists( 'wp_clean_plugins_cache' ) ) {
						wp_clean_plugins_cache( false );
					}
					if ( ! function_exists( 'get_plugins' ) || ! function_exists( 'is_plugin_active' ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message with closed FailureReason; never rendered directly.
						throw new BranchFailure( 'WordPress plugin APIs are unavailable.', FailureReason::BASELINE_UNREADABLE );
					}
					$plugins = get_plugins();
					if ( null !== $this->target->installed_identifier ) {
						$file   = $this->target->installed_identifier;
						$header = $plugins[ $file ] ?? null;
						if ( ! is_array( $header ) ) {
							if ( 'update' === $this->target->operation && in_array( $phase, array( 'pre_lock', 'locked' ), true ) ) {
								// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message with closed FailureReason and Outcome; never rendered directly.
								throw new BranchFailure( 'Installed package was not found.', FailureReason::BASELINE_UNREADABLE, Outcome::POLICY_BLOCKED );
							}
							return null;
						}
					} else {
						$matches = array();
						foreach ( $plugins as $candidate => $data ) {
							if ( is_string( $candidate ) && 1 === substr_count( $candidate, '/' ) && dirname( $candidate ) === $this->target->slug && is_array( $data ) ) {
								$matches[ $candidate ] = $data;
							}
						}
						if ( array() === $matches ) {
							return null;
						}
						if ( 1 < count( $matches ) ) {
							// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message with closed FailureReason and Outcome; never rendered directly.
							throw new BranchFailure( 'Multiple plugin files exist in the target directory.', FailureReason::MULTIPLE_PLUGINS, Outcome::POLICY_BLOCKED );
						}
						$file   = (string) array_key_first( $matches );
						$header = $matches[ $file ];
					}
					return array(
						'identifier' => $file,
						'version'    => is_string( $header['Version'] ?? null ) ? $header['Version'] : '',
						'active'     => is_plugin_active( $file ),
					);
				}
				if ( function_exists( 'wp_clean_themes_cache' ) ) {
					wp_clean_themes_cache( false );
				}
				if ( ! function_exists( 'wp_get_theme' ) || ! function_exists( 'get_stylesheet' ) || ! function_exists( 'get_template' ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message with closed FailureReason; never rendered directly.
					throw new BranchFailure( 'WordPress theme APIs are unavailable.', FailureReason::BASELINE_UNREADABLE );
				}
				$theme = wp_get_theme( $this->target->slug );
				if ( ! $theme->exists() ) {
					if ( 'update' === $this->target->operation && in_array( $phase, array( 'pre_lock', 'locked' ), true ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message with closed FailureReason and Outcome; never rendered directly.
						throw new BranchFailure( 'Installed package was not found.', FailureReason::BASELINE_UNREADABLE, Outcome::POLICY_BLOCKED );
					}
					return null;
				}
				$version = $theme->get( 'Version' );
				return array(
					'identifier' => $this->target->slug,
					'version'    => is_string( $version ) ? $version : '',
					'active'     => get_stylesheet() === $this->target->slug || get_template() === $this->target->slug,
				);
			}

			public function assert_mutation_allowed(): void {
				if ( ( function_exists( 'is_multisite' ) && is_multisite() )
					|| ( defined( 'DISALLOW_FILE_MODS' ) && (bool) constant( 'DISALLOW_FILE_MODS' ) )
					|| ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'ran_branch_updater' ) ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message with closed Outcome; never rendered directly.
					throw new BranchFailure( 'WordPress file modifications are not allowed.', null, Outcome::POLICY_BLOCKED );
				}
			}

			public function adopt_managed( string $identifier ): bool {
				unset( $identifier );
				return true;
			}

			public function with_lock( callable $operation ): mixed {
				return $this->lock->run( $operation );
			}

			public function record_resolved_ref( string $ref ): void {
				unset( $ref );
			}

			public function mark_mutation_started(): void {}

			public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
				$this->result = array(
					'outcome'        => $outcome,
					'reason'         => $reason,
					'detail'         => $detail,
					'cleanup_failed' => $cleanup_failed,
				);
			}
		};
		try {
			$this->run( $target, $host );
		} catch ( BranchFailure $failure ) {
			$dir_failed = self::remove_owned_staging_directory( $owned_dir );
			$owned_dir  = null;
			throw $dir_failed && ! $failure->cleanup_failed ? $failure->with_cleanup_failed() : $failure;
		} finally {
			if ( self::remove_owned_staging_directory( $owned_dir ) ) {
				$host->result['cleanup_failed'] = true;
				$host->result['reason']       ??= FailureReason::CLEANUP_ALSO_FAILED;
			}
		}
		return $host->result;
	}

	/** Attempt to remove a runner-owned default staging directory; returns true when it still exists afterward. */
	private static function remove_owned_staging_directory( ?string $directory ): bool {
		if ( null === $directory ) {
			return false;
		}
		clearstatcache( true, $directory );
		if ( ! is_dir( $directory ) || is_link( $directory ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the per-run default staging directory after archive cleanup; failure is surfaced through cleanup_failed.
		@rmdir( $directory );
		clearstatcache( true, $directory );
		return is_dir( $directory );
	}

	/** @return array{slug:string,installed_identifier:?string,expected_identifier:?string} */
	private static function normalize_plugin_file( string $plugin_file, string $operation, ?string $expected_identifier ): array {
		if ( '' === $plugin_file || trim( $plugin_file ) !== $plugin_file || 0 !== preg_match( '/[\x00-\x1F\x7F]/', $plugin_file ) ) {
			throw new InvalidArgumentException( 'Invalid plugin file identifier.' );
		}
		if ( self::is_absolute_path( $plugin_file ) ) {
			if ( ! defined( 'WP_PLUGIN_DIR' ) || '' === trim( WP_PLUGIN_DIR ) ) {
				throw new InvalidArgumentException( 'WordPress plugin directory is unavailable.' );
			}
			$relative = self::strip_contained_root( $plugin_file, WP_PLUGIN_DIR );
			if ( ! self::is_valid_plugin_identifier( $relative ) ) {
				throw new InvalidArgumentException( 'Invalid plugin file identifier.' );
			}
			return array(
				'slug'                 => dirname( $relative ),
				'installed_identifier' => 'update' === $operation ? $relative : null,
				'expected_identifier'  => 'install' === $operation ? ( $expected_identifier ?? $relative ) : $expected_identifier,
			);
		}
		if ( str_contains( $plugin_file, '\\' ) || 1 === preg_match( '~(?:^|/)\.\.(?:$|/)~', $plugin_file ) ) {
			throw new InvalidArgumentException( 'Invalid plugin file identifier.' );
		}
		if ( 'install' === $operation && ! str_contains( $plugin_file, '/' ) ) {
			if ( ! PackageDirectory::is_valid_name( $plugin_file ) ) {
				throw new InvalidArgumentException( 'Invalid plugin slug.' );
			}
			return array(
				'slug'                 => $plugin_file,
				'installed_identifier' => null,
				'expected_identifier'  => $expected_identifier,
			);
		}
		if ( ! self::is_valid_plugin_identifier( $plugin_file ) ) {
			throw new InvalidArgumentException( 'Invalid plugin file identifier.' );
		}
		return array(
			'slug'                 => dirname( $plugin_file ),
			'installed_identifier' => 'update' === $operation ? $plugin_file : null,
			'expected_identifier'  => 'install' === $operation ? ( $expected_identifier ?? $plugin_file ) : $expected_identifier,
		);
	}

	private static function normalize_stylesheet( string $stylesheet, string $operation ): string {
		if ( '' === $stylesheet || trim( $stylesheet ) !== $stylesheet || 0 !== preg_match( '/[\x00-\x1F\x7F]/', $stylesheet ) ) {
			throw new InvalidArgumentException( 'Invalid theme stylesheet.' );
		}
		if ( self::is_absolute_path( $stylesheet ) || str_contains( $stylesheet, '/' ) || str_contains( $stylesheet, '\\' ) ) {
			if ( ! self::is_absolute_path( $stylesheet ) ) {
				throw new InvalidArgumentException( 'Invalid theme stylesheet.' );
			}
			$roots = self::registered_theme_roots();
			if ( array() === $roots ) {
				throw new InvalidArgumentException( 'WordPress theme root is unavailable.' );
			}
			$relative     = null;
			$matched_root = null;
			foreach ( $roots as $theme_root ) {
				try {
					$candidate = self::strip_contained_root( $stylesheet, $theme_root );
				} catch ( InvalidArgumentException ) {
					continue;
				}
				if ( 1 === substr_count( $candidate, '/' ) && 'style.css' === basename( $candidate ) ) {
					$relative     = $candidate;
					$matched_root = $theme_root;
					break;
				}
			}
			if ( null === $relative || null === $matched_root ) {
				throw new InvalidArgumentException( 'Invalid theme stylesheet.' );
			}
			$slug = dirname( $relative );
			if ( ! PackageDirectory::is_valid_name( $slug ) ) {
				throw new InvalidArgumentException( 'Invalid theme stylesheet.' );
			}
			$expected_root = function_exists( 'get_theme_root' ) ? ( 'install' === $operation ? get_theme_root() : get_theme_root( $slug ) ) : '';
			if ( '' === trim( $expected_root ) && defined( 'WP_CONTENT_DIR' ) && '' !== trim( WP_CONTENT_DIR ) ) {
				$expected_root = rtrim( WP_CONTENT_DIR, '/\\' ) . '/themes';
			}
			if ( '' === trim( $expected_root ) || self::canonical_path( $matched_root ) !== self::canonical_path( $expected_root ) ) {
				throw new InvalidArgumentException( 'Package path is outside its WordPress root.' );
			}
			return $slug;
		}
		if ( ! PackageDirectory::is_valid_name( $stylesheet ) ) {
			throw new InvalidArgumentException( 'Invalid theme stylesheet.' );
		}
		return $stylesheet;
	}

	private static function canonical_path( string $path ): string {
		$real = realpath( $path );
		return rtrim( str_replace( '\\', '/', false !== $real ? $real : $path ), '/' );
	}

	/** @return list<string> */
	private static function registered_theme_roots(): array {
		$roots = array();
		if ( function_exists( 'get_theme_root' ) ) {
			$default_root = get_theme_root();
			if ( '' !== trim( $default_root ) ) {
				$roots[] = rtrim( $default_root, '/\\' );
			}
		}
		$directories = $GLOBALS['wp_theme_directories'] ?? null;
		if ( is_array( $directories ) ) {
			foreach ( $directories as $directory ) {
				if ( is_string( $directory ) && '' !== trim( $directory ) ) {
					$roots[] = rtrim( $directory, '/\\' );
				}
			}
		}
		if ( defined( 'WP_CONTENT_DIR' ) && '' !== trim( WP_CONTENT_DIR ) ) {
			$roots[] = rtrim( WP_CONTENT_DIR, '/\\' ) . '/themes';
		}
		$roots = array_values( array_unique( array_filter( $roots, static fn ( string $root ): bool => '' !== $root ) ) );
		usort( $roots, static fn ( string $left, string $right ): int => strlen( $right ) <=> strlen( $left ) );
		return $roots;
	}

	private static function is_absolute_path( string $path ): bool {
		return str_starts_with( $path, '/' ) || str_starts_with( $path, '\\' ) || 1 === preg_match( '/\A[A-Za-z]:[\/\\\\]/', $path );
	}

	private static function is_valid_plugin_identifier( string $identifier ): bool {
		return strlen( $identifier ) <= 191
			&& 1 === substr_count( $identifier, '/' )
			&& str_ends_with( $identifier, '.php' )
			&& PluginFileIdentifier::is_valid( $identifier )
			&& PackageDirectory::is_valid_name( dirname( $identifier ) );
	}

	private static function strip_contained_root( string $path, string $root ): string {
		if ( '' === trim( $root ) || 0 !== preg_match( '/[\x00-\x1F\x7F]/', $root ) || 1 === preg_match( '~(?:^|[\\\\/])\.\.(?:$|[\\\\/])~', $path ) ) {
			throw new InvalidArgumentException( 'Invalid package path.' );
		}
		$norm_path  = str_replace( '\\', '/', $path );
		$norm_root  = rtrim( str_replace( '\\', '/', $root ), '/' );
		$real_root  = realpath( $root );
		$canon_root = false === $real_root ? '' : rtrim( str_replace( '\\', '/', $real_root ), '/' );
		$real_path  = realpath( $path );
		$candidates = array_values( array_unique( array_filter( array( $norm_root, $canon_root ), static fn ( string $prefix ): bool => '' !== $prefix ) ) );
		foreach ( $candidates as $prefix ) {
			if ( str_starts_with( $norm_path, $prefix . '/' ) ) {
				if ( '' !== $canon_root ) {
					$real_check = false !== $real_path ? $real_path : realpath( dirname( $path ) );
					if ( false !== $real_check && ! str_starts_with( str_replace( '\\', '/', $real_check ), $canon_root . '/' ) ) {
						throw new InvalidArgumentException( 'Package path is outside its WordPress root.' );
					}
				}
				return substr( $norm_path, strlen( $prefix ) + 1 );
			}
		}
		if ( '' !== $canon_root && false !== $real_path ) {
			$canon_path = str_replace( '\\', '/', $real_path );
			if ( str_starts_with( $canon_path, $canon_root . '/' ) ) {
				return substr( $canon_path, strlen( $canon_root ) + 1 );
			}
		}
		throw new InvalidArgumentException( 'Package path is outside its WordPress root.' );
	}

	/** @param RunState $state */
	private function prepare_before_lock( BranchTarget $target, BranchHost $host, array &$state ): PreparedArchive {
		$host->assert_mutation_allowed();
		$baseline = $host->read_target( 'pre_lock' );
		$this->assert_install_target_absent( $target, $baseline );
		$state['stage']    = Outcome::ARCHIVE_DOWNLOAD_FAILED;
		$artifact          = $host->acquire_archive();
		$state['artifact'] = $artifact;
		$state['stage']    = Outcome::PREFLIGHT_FAILED;
		if ( null !== $target->selected_commit && ! hash_equals( $target->selected_commit, $artifact->resolved_ref ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message with closed FailureReason and Outcome; never rendered directly.
			throw new BranchFailure( 'Resolved reference does not match selected commit.', FailureReason::REF_MISMATCH, Outcome::PROVIDER_FAILED );
		}
		$this->assert_not_downgrade( $target, $baseline, $artifact );
		$this->executor->preflight( $target, $artifact );
		$host->record_resolved_ref( $artifact->resolved_ref );
		$state['stage'] = Outcome::PROVIDER_FAILED;
		$host->verify_current_head();
		return $artifact;
	}

	/** @param RunState $state */
	private function execute_locked( BranchTarget $target, BranchHost $host, PreparedArchive $artifact, array &$state ): Outcome {
		$state['stage'] = Outcome::POLICY_BLOCKED;
		$baseline       = $host->read_target( 'locked' );
		$this->assert_install_target_absent( $target, $baseline );
		$this->assert_not_downgrade( $target, $baseline, $artifact );
		$state['stage'] = Outcome::ARCHIVE_INTEGRITY_FAILED;
		$artifact->assert_stat_unchanged();
		$state['stage'] = Outcome::POLICY_BLOCKED;
		if ( $this->is_maintenance_active() ) {
			$state['reason'] = FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE;
			return Outcome::DEPLOYMENT_MAINTENANCE_ACTIVE;
		}
		$host->assert_mutation_allowed();
		$this->executor->preflight( $target, $artifact );
		$target_directory = $this->resolve_target_directory( $target );
		if ( null === $target_directory ) {
			return Outcome::POLICY_BLOCKED;
		}
		if ( TargetWorkingCopy::is_working_copy( $target_directory ) ) {
			$state['reason'] = FailureReason::TARGET_IS_WORKING_COPY;
			return Outcome::POLICY_BLOCKED;
		}
		$host->mark_mutation_started();
		$state['fenced'] = true;
		$result          = match ( array( $target->operation, $target->package_type ) ) {
			array( 'install', 'plugin' ) => $this->executor->install_plugin( $artifact, $target->slug, $target->subdirectory ),
			array( 'install', 'theme' )  => $this->executor->install_theme( $artifact, $target->slug, $target->subdirectory ),
			array( 'update', 'plugin' )  => $this->executor->update_plugin( $artifact, $target->slug, $target->subdirectory, (string) $target->installed_identifier ),
			default                      => $this->executor->update_theme( $artifact, $target->slug, $target->subdirectory, (string) $target->installed_identifier ),
		};
		if ( $this->is_maintenance_active() ) {
			return Outcome::MAINTENANCE_REMAINING;
		}
		if ( $result->is_successful() ) {
			return $this->verify_installed_postconditions( $target, $host, $baseline, $artifact, $state );
		}
		$failure_reason  = $result->get_failure();
		$state['reason'] = $failure_reason;
		$state['detail'] = $result->get_detail();
		return $this->classify_execution_failure( $target, $host, $baseline, $failure_reason, $target_directory, $state );
	}

	/** @param TargetSnapshot|null $baseline */
	private function assert_install_target_absent( BranchTarget $target, ?array $baseline ): void {
		if ( 'install' !== $target->operation ) {
			return;
		}
		$target_directory = $this->resolve_target_directory( $target );
		$present          = null !== $target_directory && true === self::inspect_target_presence( $target_directory );
		if ( null === $baseline && ! $present ) {
			return;
		}
		$reason = null !== $target_directory && TargetWorkingCopy::is_working_copy( $target_directory )
			? FailureReason::TARGET_IS_WORKING_COPY
			: null;
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message with closed FailureReason and Outcome; never rendered directly.
		throw new BranchFailure( 'Install target already exists.', $reason, Outcome::POLICY_BLOCKED );
	}

	/** @param TargetSnapshot|null $baseline */
	private function assert_not_downgrade( BranchTarget $target, ?array $baseline, PreparedArchive $artifact ): void {
		if ( ! $target->allow_downgrade && null !== $baseline && version_compare( $artifact->version, $baseline['version'], '<' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message with closed Outcome; never rendered directly.
			throw new BranchFailure( 'Downgrade blocked.', null, Outcome::DOWNGRADE_BLOCKED );
		}
	}

	/**
	 * @param TargetSnapshot|null $baseline
	 * @param RunState            $state
	 */
	private function verify_installed_postconditions( BranchTarget $target, BranchHost $host, ?array $baseline, PreparedArchive $artifact, array &$state ): Outcome {
		$installed = $host->read_target( 'installed' );
		if ( null === $installed ) {
			$state['reason'] = FailureReason::BASELINE_UNREADABLE;
			return Outcome::PERSISTENCE_UNCERTAIN;
		}
		if ( null !== $target->expected_identifier && ! hash_equals( $target->expected_identifier, $installed['identifier'] ) ) {
			$state['reason'] = FailureReason::IDENTIFIER_MISMATCH;
			return Outcome::PERSISTENCE_UNCERTAIN;
		}
		if ( ! hash_equals( $artifact->version, $installed['version'] ) ) {
			return Outcome::INSTALLED_VERSION_MISMATCH;
		}
		if ( ( null !== $baseline && $baseline['active'] !== $installed['active'] ) || ( 'install' === $target->operation && $installed['active'] ) ) {
			return Outcome::ACTIVATION_STATE_CHANGED;
		}
		if ( 'install' === $target->operation && ! $host->adopt_managed( $installed['identifier'] ) ) {
			$state['reason'] = FailureReason::ADOPT_FAILED;
			return Outcome::PERSISTENCE_UNCERTAIN;
		}
		return Outcome::DEPLOYED;
	}

	/**
	 * @param TargetSnapshot|null $baseline
	 * @param RunState            $state
	 */
	private function classify_execution_failure(
		BranchTarget $target,
		BranchHost $host,
		?array $baseline,
		FailureReason $failure,
		string $target_directory,
		array &$state
	): Outcome {
		if ( null === $baseline ) {
			if ( 'install' !== $target->operation
				|| ! in_array( $failure, array( FailureReason::CORE_INVALID_REQUEST, FailureReason::CORE_WORDPRESS_REFUSED, FailureReason::CORE_WORDPRESS_FAILED ), true ) ) {
				return Outcome::RESTORATION_UNCERTAIN;
			}
			return false === self::inspect_target_presence( $target_directory ) ? Outcome::UPGRADER_FAILED : Outcome::RESTORATION_UNCERTAIN;
		}
		try {
			$current = $host->read_target( 'restored' );
		} catch ( Throwable $read_failure ) {
			$found = BranchFailure::find( $read_failure );
			if ( null !== $found && $found->ambiguous ) {
				throw $found;
			}
			$current = null;
		}
		if ( null === $current
			|| $current['identifier'] !== $baseline['identifier']
			|| $current['version'] !== $baseline['version']
			|| $current['active'] !== $baseline['active'] ) {
			$state['reason'] = null === $current ? FailureReason::BASELINE_UNREADABLE : FailureReason::BASELINE_CHANGED;
			return Outcome::RESTORATION_UNCERTAIN;
		}
		return match ( $failure ) {
			FailureReason::CORE_INVALID_REQUEST,
			FailureReason::CORE_WORDPRESS_RESTORED,
			FailureReason::CORE_WORDPRESS_REFUSED,
			FailureReason::CORE_WORDPRESS_FAILED => Outcome::UPGRADER_FAILED,
			default                              => Outcome::RESTORATION_UNCERTAIN,
		};
	}

	/** @phpstan-impure */
	private function is_maintenance_active(): bool {
		$path = $this->maintenance_path;
		if ( null === $path ) {
			if ( ! defined( 'ABSPATH' ) || '' === trim( ABSPATH ) ) {
				return true;
			}
			$path = rtrim( ABSPATH, '/\\' ) . '/.maintenance';
		}
		clearstatcache( true, $path );
		return file_exists( $path ) || is_link( $path );
	}

	private function resolve_target_directory( BranchTarget $target ): ?string {
		if ( null !== $this->target_directory_resolver ) {
			$resolved = ( $this->target_directory_resolver )( $target );
			return '' === trim( $resolved ) ? null : $resolved;
		}
		if ( 'plugin' === $target->package_type ) {
			return defined( 'WP_PLUGIN_DIR' ) && '' !== trim( WP_PLUGIN_DIR ) ? rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . $target->slug : null;
		}
		if ( ! function_exists( 'get_theme_root' ) ) {
			return null;
		}
		$root = get_theme_root( $target->installed_identifier ?? $target->slug );
		return '' === trim( $root ) ? null : rtrim( $root, '/\\' ) . '/' . $target->slug;
	}

	/**
	 * Inspect whether an install target exists on disk.
	 *
	 * @return bool|null True when present or colliding, false when positively absent, null when parent is missing or unreadable.
	 */
	private static function inspect_target_presence( string $raw_target_directory ): ?bool {
		$target_directory = rtrim( $raw_target_directory, '/\\' );
		if ( '' === trim( $raw_target_directory ) || '' === $target_directory ) {
			return null;
		}
		$parent_directory = dirname( $target_directory );
		$target_name      = basename( $target_directory );
		if ( '' === $parent_directory || $parent_directory === $target_directory || '' === $target_name || '.' === $target_name || '..' === $target_name ) {
			return null;
		}
		clearstatcache( true, $target_directory );
		if ( file_exists( $target_directory ) || is_link( $target_directory ) ) {
			return true;
		}
		clearstatcache( true, $parent_directory );
		$resolved_parent = realpath( $parent_directory );
		if ( false === $resolved_parent || ! is_dir( $resolved_parent ) || ( '/' === DIRECTORY_SEPARATOR && ! is_executable( $resolved_parent ) ) ) {
			return null;
		}
		$canonical_target = $resolved_parent . DIRECTORY_SEPARATOR . $target_name;
		clearstatcache( true, $canonical_target );
		if ( file_exists( $canonical_target ) || is_link( $canonical_target ) ) {
			return true;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable install parents return null so pre-install cannot misclassify and post-failure fails closed.
		$entries = @scandir( $resolved_parent, SCANDIR_SORT_NONE );
		if ( ! is_array( $entries ) ) {
			return null;
		}
		foreach ( $entries as $entry ) {
			if ( '.' !== $entry && '..' !== $entry && ( $entry === $target_name || PackageDirectory::names_collide( $entry, $target_name ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param RunState $state */
	private function cleanup_artifact( PreparedArchive $artifact, array &$state ): void {
		$state['cleanup_attempted'] = true;
		try {
			$artifact->cleanup();
		} catch ( Throwable $cleanup_failure ) {
			$state['cleanup_failed'] = true;
			$this->capture_reason( $cleanup_failure, $state );
		}
	}

	/** @param RunState $state */
	private function handle_failure( Throwable $failure, array &$state ): Outcome|string {
		$this->capture_reason( $failure, $state );
		if ( self::has_cleanup_failure( $failure ) ) {
			$state['cleanup_failed'] = true;
		}
		if ( null !== $state['artifact'] && ! $state['cleanup_attempted'] ) {
			$this->cleanup_artifact( $state['artifact'], $state );
		}
		$found = BranchFailure::find( $failure );
		if ( null !== $found && $found->ambiguous ) {
			throw $state['cleanup_failed'] && ! $found->cleanup_failed ? $found->with_cleanup_failed() : $found;
		}
		if ( $state['fenced'] ) {
			return Outcome::INTERRUPTED;
		}
		if ( null !== $found && null !== $found->outcome ) {
			return $found->outcome;
		}
		if ( FailureReason::ARCHIVE_CUSTODY_CHANGED === $found?->reason ) {
			return Outcome::ARCHIVE_INTEGRITY_FAILED;
		}
		return $state['stage'];
	}

	/** @param RunState $state */
	private function capture_reason( Throwable $failure, array &$state ): void {
		if ( null !== $state['reason'] ) {
			return;
		}
		$first = BranchFailure::find( $failure );
		if ( null === $first ) {
			return;
		}
		$found = $first;
		for ( $steps = 0; $steps < 8 && null === $found->reason; ++$steps ) {
			$previous = $found->getPrevious();
			if ( null === $previous ) {
				break;
			}
			$next = BranchFailure::find( $previous );
			if ( null === $next || FailureReason::CLEANUP_ALSO_FAILED === $next->reason ) {
				break;
			}
			$found = $next;
		}
		if ( null === $found->reason ) {
			$found = $first;
		}
		$state['reason'] = $found->reason;
		$state['detail'] = $found->detail;
	}

	private static function has_cleanup_failure( Throwable $failure ): bool {
		for ( $depth = 0; null !== $failure && $depth < 8; ++$depth, $failure = $failure->getPrevious() ) {
			if ( $failure instanceof BranchFailure && ( $failure->cleanup_failed || FailureReason::CLEANUP_ALSO_FAILED === $failure->reason ) ) {
				return true;
			}
		}
		return false;
	}
}
