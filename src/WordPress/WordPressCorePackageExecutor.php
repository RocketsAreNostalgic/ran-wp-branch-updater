<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\WordPress;

use Closure;
use InvalidArgumentException;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\RepositoryRelativePath;
use RAN\UpdaterSupport\V1\WordPressHeaders;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use Throwable;
use WP_Error;

/**
 * Give one immutable package transaction to WordPress Core.
 *
 * Provider work, persistence, locking, cleanup, and postcondition policy belong
 * to the deployment runner. This class owns only the scoped WordPress Core call.
 */
class WordPressCorePackageExecutor {
	/**
	 * The only WP_Error codes whose text is passed on as failure detail: stable, public WordPress upgrader
	 * and filesystem codes. Any other code, and every WP_Error message (which can hold local paths), is dropped.
	 */
	private const UPGRADER_ERROR_CODES = array(
		'incompatible_archive',
		'incompatible_archive_empty',
		'incompatible_archive_no_plugins',
		'incompatible_archive_theme_no_style',
		'incompatible_archive_theme_no_name',
		'incompatible_archive_theme_no_template',
		'incompatible_archive_theme_no_theme',
		'fs_unavailable',
		'fs_error',
		'fs_no_root_dir',
		'fs_no_content_dir',
		'fs_no_plugins_dir',
		'fs_no_themes_dir',
		'fs_no_folder',
		'mkdir_failed',
		'mkdir_failed_destination',
		'mkdir_failed_ziparchive',
		'mkdir_failed_pclzip',
		'mkdir_failed_copy_dir',
		'copy_failed',
		'copy_failed_to_dest',
		'copy_failed_ziparchive',
		'copy_failed_pclzip',
		'copy_failed_space',
		'disk_full_unzip_file',
		'files_not_writable',
		'remove_old_failed',
		'folder_exists',
		'bad_request',
		'no_package',
		'download_failed',
		'up_to_date',
		'plugin_not_found',
		'theme_not_found',
		'plugin_update_fatal_error',
		'plugin_update_fatal_error_rollback_successful',
		'plugin_update_fatal_error_rollback_failed',
		'temp_backup_mkdir_failed',
		'temp_backup_move_failed',
		'temp_backup_restore_failed',
		'locked',
		'unable_to_connect_to_filesystem',
		'unable_to_clear_destination',
	);
	private const CUSTODY_DETAILS      = array(
		'cleaned'  => 'archive_changed_cleaned',
		'identity' => 'archive_changed_identity',
		'digest'   => 'archive_changed_digest',
	);
	private const SOURCE_FAILURES      = array( 'source_invalid', 'subdirectory_missing', 'destination_exists', 'move_failed' );
	private const SOURCE_ERROR         = 'ran_branch_deployment_invalid_package_source';
	private const CUSTODY_ERROR        = 'ran_branch_deployment_archive_custody_changed';
	private const OFFER_NAMESPACE      = 'ran-branch-deployment';

	/** @var (Closure(string, string, string, object|null): mixed)|null */
	private ?Closure $core_operation;

	/** @param (callable(string, string, string, object|null): mixed)|null $core_operation */
	public function __construct( ?callable $core_operation = null ) {
		$this->core_operation = null === $core_operation ? null : Closure::fromCallable( $core_operation );
	}

	/**
	 * Verify artifact custody and (for themes) child-theme Template parent availability
	 * before acquiring the mutation lock or marking mutation started.
	 *
	 * @throws BranchFailure When artifact custody changed or a child theme's parent is invalid or missing.
	 */
	public function preflight( BranchTarget $target, PreparedPackageArtifact $artifact ): void {
		$this->assert_artifact_stat( $artifact );
		if ( 'theme' !== $target->package_type ) {
			return;
		}
		$parent_failure = $this->theme_parent_failure( $artifact, $target->slug, $target->subdirectory );
		if ( null !== $parent_failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed failure reason and screened parent cause; never rendered directly.
			throw new BranchFailure( 'Theme preflight failed.', FailureReason::CORE_INVALID_REQUEST, Outcome::PREFLIGHT_FAILED, $parent_failure );
		}
	}

	public function install_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
		return $this->execute_operation( 'install', 'plugin', $artifact, $package_slug, $subdirectory, null );
	}

	public function install_theme( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
		return $this->execute_operation( 'install', 'theme', $artifact, $package_slug, $subdirectory, null );
	}

	public function update_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $plugin_file ): CorePackageExecutionResult {
		return $this->execute_operation( 'update', 'plugin', $artifact, $package_slug, $subdirectory, $plugin_file );
	}

	public function update_theme( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $stylesheet ): CorePackageExecutionResult {
		return $this->execute_operation( 'update', 'theme', $artifact, $package_slug, $subdirectory, $stylesheet );
	}

	private function execute_operation(
		string $action,
		string $type,
		PreparedPackageArtifact $artifact,
		string $package_slug,
		?string $subdirectory,
		?string $installed_identifier
	): CorePackageExecutionResult {
		$inputs = $this->validate_inputs( $artifact, $package_slug, $subdirectory, $installed_identifier ?? '' );
		if ( $inputs instanceof CorePackageExecutionResult ) {
			return $inputs;
		}
		$identifier = 'update' === $action ? $inputs['identifier'] : null;
		if ( null !== $identifier
			&& ( ( 'plugin' === $type && dirname( $identifier ) !== $inputs['slug'] ) || ( 'theme' === $type && $identifier !== $inputs['slug'] ) ) ) {
			return CorePackageExecutionResult::failed( FailureReason::CORE_INVALID_REQUEST, 'identifier_mismatch' );
		}
		try {
			$parent_failure = 'theme' === $type ? $this->theme_parent_failure( $artifact, $inputs['slug'], $inputs['subdirectory'] ) : null;
		} catch ( Throwable $failure ) {
			return self::custody_result( $failure );
		}
		if ( null !== $parent_failure ) {
			return CorePackageExecutionResult::failed( FailureReason::CORE_INVALID_REQUEST, $parent_failure );
		}
		$offer            = null;
		$transient_hook   = null;
		$transient_filter = null;
		$vcs_filter       = null;
		$cron_filter      = null;
		$core_auto_update = false;
		if ( 'update' === $action && null !== $identifier ) {
			try {
				$offer = $this->update_offer( $type, $artifact, $inputs['slug'], $identifier, $inputs['subdirectory'] );
			} catch ( Throwable $failure ) {
				return self::custody_result( $failure );
			}
			$core_auto_update = has_action( 'wp_maybe_auto_update', 'wp_maybe_auto_update' );
			if ( false !== $core_auto_update && ! remove_action( 'wp_maybe_auto_update', 'wp_maybe_auto_update', $core_auto_update ) ) {
				return CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_UNCERTAIN, 'hook_removal_failed' );
			}
			$transient_hook   = 'pre_site_transient_update_' . ( 'plugin' === $type ? 'plugins' : 'themes' );
			$transient_filter = $this->transient_filter( $type, $offer, $identifier );
			$vcs_filter       = $this->vcs_filter( $type, $identifier );
			$cron_filter      = static fn (): bool => true;
			add_filter( $transient_hook, $transient_filter, 10, 1 );
			add_filter( 'automatic_updates_is_vcs_checkout', $vcs_filter, 10, 2 );
			add_filter( 'wp_doing_cron', $cron_filter, PHP_INT_MAX, 1 );
		}
		$custody_failure = null;
		$pre_download    = $this->pre_download_filter( $type, $action, $artifact, $identifier, $custody_failure );
		$source_filter   = $this->source_selection_filter( $inputs['slug'], $inputs['subdirectory'], $type, $action, $identifier );
		$completions     = array();
		$complete        = $this->completion_collector( $completions );
		add_filter( 'upgrader_pre_download', $pre_download, 10, 4 );
		add_filter( 'upgrader_source_selection', $source_filter, 10, 4 );
		add_action( 'upgrader_process_complete', $complete, 100, 2 );
		try {
			$result = $this->run_core_operation( $action, $type, $inputs['path'], $offer );
			if ( null !== $custody_failure && array() === $completions ) {
				return self::custody_result( $custody_failure );
			}
			return $this->map_result( $result, $type, $action, $identifier, $completions );
		} catch ( Throwable $failure ) {
			if ( array() === $completions && ( null !== $custody_failure || self::is_custody_reason( $failure ) ) ) {
				return self::custody_result( $custody_failure ?? $failure );
			}
			return CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_UNCERTAIN, $failure instanceof \Error ? 'php_error' : 'exception' );
		} finally {
			remove_filter( 'upgrader_pre_download', $pre_download, 10 );
			remove_filter( 'upgrader_source_selection', $source_filter, 10 );
			remove_action( 'upgrader_process_complete', $complete, 100 );
			if ( null !== $transient_hook && null !== $transient_filter && null !== $vcs_filter && null !== $cron_filter ) {
				remove_filter( $transient_hook, $transient_filter, 10 );
				remove_filter( 'automatic_updates_is_vcs_checkout', $vcs_filter, 10 );
				remove_filter( 'wp_doing_cron', $cron_filter, PHP_INT_MAX );
			}
			if ( false !== $core_auto_update ) {
				add_action( 'wp_maybe_auto_update', 'wp_maybe_auto_update', $core_auto_update );
			}
		}
	}

	/** @return array{path:string,slug:string,subdirectory:string|null,identifier:string}|CorePackageExecutionResult */
	private function validate_inputs( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $installed_identifier = '' ): array|CorePackageExecutionResult {
		try {
			$this->assert_artifact_stat( $artifact );
			$path = $artifact->get_path();
		} catch ( Throwable $failure ) {
			return self::custody_result( $failure );
		}
		try {
			$slug = PackageDirectory::normalize_slug( $package_slug );
			if ( ! PackageDirectory::is_valid_name( $slug ) ) {
				throw new InvalidArgumentException( 'The package slug is invalid.' );
			}
			$subdirectory = PackageDirectory::normalize( $subdirectory );
			$identifier   = '' === $installed_identifier ? '' : self::normalize_identifier( $installed_identifier );
		} catch ( Throwable ) {
			return CorePackageExecutionResult::failed( FailureReason::CORE_INVALID_REQUEST, 'input_invalid' );
		}
		return array(
			'path'         => $path,
			'slug'         => $slug,
			'subdirectory' => $subdirectory,
			'identifier'   => $identifier,
		);
	}

	private function assert_artifact_stat( PreparedPackageArtifact $artifact ): void {
		$artifact instanceof PreparedArchive ? $artifact->assert_stat_unchanged() : $artifact->assert_unchanged();
	}

	private static function normalize_identifier( string $identifier ): string {
		if ( 0 !== preg_match( '/[\p{Cc}\p{Cf}]/u', $identifier ) || str_ends_with( trim( $identifier ), '/' ) ) {
			throw new InvalidArgumentException( 'The installed package identifier is invalid.' );
		}
		$normalized = RepositoryRelativePath::normalize( $identifier );
		if ( substr_count( $normalized, '/' ) > 1 ) {
			throw new InvalidArgumentException( 'The installed package identifier is invalid.' );
		}
		return $normalized;
	}

	private static function custody_result( Throwable $failure ): CorePackageExecutionResult {
		return CorePackageExecutionResult::failed( FailureReason::CORE_INVALID_REQUEST, self::custody_detail( $failure ) );
	}

	private static function custody_detail( Throwable $failure ): string {
		$found = BranchFailure::find( $failure );
		if ( null !== $found && FailureReason::ARCHIVE_CUSTODY_CHANGED === $found->reason && null !== $found->detail ) {
			return self::CUSTODY_DETAILS[ $found->detail ] ?? 'archive_changed';
		}
		return 'archive_changed';
	}

	private static function is_custody_reason( Throwable $failure ): bool {
		return FailureReason::ARCHIVE_CUSTODY_CHANGED === BranchFailure::find( $failure )?->reason;
	}

	private function update_offer( string $type, PreparedPackageArtifact $artifact, string $slug, string $identifier, ?string $subdirectory ): object {
		if ( $artifact instanceof PreparedArchive ) {
			$requires_php = $artifact->requires_php;
		} else {
			$headers      = $this->archive_header( $artifact, $subdirectory, 'theme' === $type ? 'style.css' : basename( $identifier ) );
			$parsed_php   = false === $headers ? false : $this->header_value( $headers, 'Requires PHP' );
			$requires_php = is_string( $parsed_php ) && '' !== $parsed_php ? $parsed_php : null;
		}
		$offer = array(
			'id'          => self::OFFER_NAMESPACE . '/' . $slug,
			'slug'        => $slug,
			'new_version' => $artifact->get_expected_version(),
			'package'     => $artifact->get_path(),
			'autoupdate'  => true,
		);
		if ( null !== $requires_php && '' !== $requires_php ) {
			$offer['requires_php'] = $requires_php;
		}
		$offer[ $type ] = $identifier;
		return (object) $offer;
	}

	private function transient_filter( string $type, object $offer, string $identifier ): Closure {
		return static function ( mixed $transient ) use ( $type, $offer, $identifier ): object {
			if ( ! $transient instanceof \stdClass ) {
				$fields    = is_object( $transient ) ? get_object_vars( $transient ) : array();
				$transient = new \stdClass();
				foreach ( $fields as $name => $value ) {
					$transient->{$name} = $value;
				}
				if ( isset( $transient->response ) && is_array( $transient->response ) ) {
					unset( $transient->response[ $identifier ] );
				}
			}
			if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
				$transient->response = array();
			}
			$transient->response[ $identifier ] = 'plugin' === $type ? $offer : (array) $offer;
			return $transient;
		};
	}

	/** @param ?Throwable $custody_failure */
	private function pre_download_filter( string $type, string $action, PreparedPackageArtifact $artifact, ?string $identifier, ?Throwable &$custody_failure ): Closure {
		return static function ( mixed $reply, mixed $package, mixed $upgrader, array $extra ) use ( $type, $action, $artifact, $identifier, &$custody_failure ): mixed {
			if ( false !== $reply ) {
				return $reply;
			}
			$operation_identifier = null === $identifier || ( $extra[ $type ] ?? null ) === $identifier;
			if ( ( $extra['type'] ?? null ) !== $type || ( $extra['action'] ?? null ) !== $action || ! $operation_identifier ) {
				return $reply;
			}
			try {
				$archive_path = $artifact->get_path();
			} catch ( Throwable $failure ) {
				$custody_failure = $failure;
				return new WP_Error( self::CUSTODY_ERROR, '' );
			}
			if ( is_string( $package ) && hash_equals( $archive_path, $package ) ) {
				try {
					$artifact->assert_unchanged();
				} catch ( Throwable $failure ) {
					$custody_failure = $failure;
					return new WP_Error( self::CUSTODY_ERROR, '' );
				}
				return $archive_path;
			}
			return $reply;
		};
	}

	private function vcs_filter( string $type, string $identifier ): Closure {
		$allowed_context = realpath( 'plugin' === $type ? WP_PLUGIN_DIR : get_theme_root( $identifier ) );
		if ( false === $allowed_context || ! is_dir( $allowed_context ) ) {
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Preserve the two-argument WordPress VCS filter callback signature.
			return static fn ( bool $checkout, string $context ): bool => $checkout;
		}
		return static function ( bool $checkout, string $context ) use ( $allowed_context ): bool {
			$canonical_context = realpath( $context );
			if ( false === $canonical_context ) {
				return $checkout;
			}
			if ( $allowed_context === $canonical_context ) {
				return false;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The directory may disappear after realpath; preserve the VCS decision in that case.
			$allowed_identity = @stat( $allowed_context );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The directory may disappear after realpath; preserve the VCS decision in that case.
			$context_identity = @stat( $canonical_context );
			if ( false !== $allowed_identity && false !== $context_identity
				&& 0 !== $allowed_identity['dev'] && 0 !== $allowed_identity['ino']
				&& $allowed_identity['dev'] === $context_identity['dev'] && $allowed_identity['ino'] === $context_identity['ino'] ) {
				return false;
			}
			return $checkout;
		};
	}

	private function source_selection_filter( string $slug, ?string $subdirectory, string $type, string $action, ?string $identifier ): Closure {
		return static function ( mixed $source, mixed $remote_source, mixed $upgrader, array $extra ) use ( $slug, $subdirectory, $type, $action, $identifier ): mixed {
			if ( ( $extra['type'] ?? null ) !== $type || ( $extra['action'] ?? null ) !== $action || ( null !== $identifier && ( $extra[ $type ] ?? null ) !== $identifier ) ) {
				return $source;
			}
			if ( ! is_string( $source ) || ! is_string( $remote_source ) ) {
				return self::invalid_package_source( 'source_invalid' );
			}
			global $wp_filesystem;
			if ( $wp_filesystem instanceof \WP_Filesystem_Base && is_string( $wp_filesystem->method ) && '' !== $wp_filesystem->method && 'direct' !== $wp_filesystem->method && ! self::is_local_remote_source( $source, $remote_source ) ) {
				return self::select_remote_source( $wp_filesystem, $source, $remote_source, $slug, $subdirectory );
			}
			$source_root = realpath( $source );
			$remote_root = realpath( $remote_source );
			if ( false === $source_root || false === $remote_root || ! is_dir( $source_root ) || ! is_dir( $remote_root ) || ! self::is_canonical_child( $source_root, $remote_root ) ) {
				return self::invalid_package_source( 'source_invalid' );
			}
			$selected_source = $source_root;
			if ( null !== $subdirectory ) {
				$selected_source = realpath( $source_root . DIRECTORY_SEPARATOR . $subdirectory );
				if ( false === $selected_source || ! is_dir( $selected_source ) || ! self::is_canonical_child( $selected_source, $source_root ) ) {
					return self::invalid_package_source( 'subdirectory_missing' );
				}
			}
			$destination = $remote_root . DIRECTORY_SEPARATOR . $slug;
			if ( hash_equals( $selected_source, $destination ) ) {
				return trailingslashit( $selected_source );
			}
			if ( is_link( $destination ) ) {
				return self::invalid_package_source( 'destination_exists' );
			}
			if ( file_exists( $destination ) ) {
				if ( ! self::destination_is_source_root( $source_root, $remote_root, $slug ) ) {
					return self::invalid_package_source( 'destination_exists' );
				}
				$staging = $remote_root . DIRECTORY_SEPARATOR . 'ran-source-' . bin2hex( random_bytes( 16 ) );
				if ( ! $wp_filesystem instanceof \WP_Filesystem_Base || is_link( $staging ) || ! $wp_filesystem->move( $source_root, $staging, false ) ) {
					return self::invalid_package_source( 'move_failed' );
				}
				$selected_source = $staging . substr( $selected_source, strlen( $source_root ) );
			}
			if ( ! $wp_filesystem instanceof \WP_Filesystem_Base || ! $wp_filesystem->move( $selected_source, $destination, false ) ) {
				return self::invalid_package_source( 'move_failed' );
			}
			return trailingslashit( $destination );
		};
	}

	private static function is_local_remote_source( string $source, string $remote_source ): bool {
		$normalized_remote = self::normalize_remote_path( $remote_source );
		if ( null === $normalized_remote || '/' === $normalized_remote || ! str_starts_with( $normalized_remote, '/' ) ) {
			return false;
		}
		$remote_root = realpath( $remote_source );
		if ( false === $remote_root || ! is_dir( $remote_root ) ) {
			return false;
		}
		$trimmed_source = rtrim( $source, '/\\' );
		return file_exists( $source ) || ( '' !== $trimmed_source && is_link( $trimmed_source ) );
	}

	private static function select_remote_source( \WP_Filesystem_Base $filesystem, string $source, string $remote_source, string $slug, ?string $subdirectory ): string|WP_Error {
		$remote_root = self::normalize_remote_path( $remote_source );
		$source_root = self::normalize_remote_path( $source );
		if ( null === $remote_root || null === $source_root || ! self::is_remote_child( $source_root, $remote_root ) || ! $filesystem->is_dir( $remote_root ) || ! $filesystem->is_dir( $source_root ) ) {
			return self::invalid_package_source( 'source_invalid' );
		}
		$relative_source = '/' === $remote_root ? substr( $source_root, 1 ) : substr( $source_root, strlen( $remote_root ) + 1 );
		$verified_source = self::verify_remote_directory_chain( $filesystem, $remote_root, explode( '/', $relative_source ) );
		if ( null === $verified_source || ! hash_equals( $source_root, $verified_source ) ) {
			return self::invalid_package_source( 'source_invalid' );
		}
		$selected_source = $source_root;
		if ( null !== $subdirectory ) {
			$verified_subdirectory = self::verify_remote_directory_chain( $filesystem, $source_root, explode( '/', $subdirectory ) );
			if ( null === $verified_subdirectory || ! self::is_remote_child( $verified_subdirectory, $source_root ) ) {
				return self::invalid_package_source( 'subdirectory_missing' );
			}
			$selected_source = $verified_subdirectory;
		}
		$destination = self::join_remote_path( $remote_root, $slug );
		if ( hash_equals( $selected_source, $destination ) ) {
			return trailingslashit( $selected_source );
		}
		$remote_entries = $filesystem->dirlist( $remote_root, true, false );
		if ( ! is_array( $remote_entries ) ) {
			return self::invalid_package_source( 'source_invalid' );
		}
		if ( isset( $remote_entries[ $slug ] ) && is_array( $remote_entries[ $slug ] ) && 'l' === ( $remote_entries[ $slug ]['type'] ?? null ) ) {
			return self::invalid_package_source( 'destination_exists' );
		}
		if ( isset( $remote_entries[ $slug ] ) || $filesystem->exists( $destination ) ) {
			if ( ! self::remote_destination_is_source_root( $source_root, $remote_root, $slug, $remote_entries ) ) {
				return self::invalid_package_source( 'destination_exists' );
			}
			$staging_name = 'ran-source-' . bin2hex( random_bytes( 16 ) );
			$staging      = self::join_remote_path( $remote_root, $staging_name );
			if ( isset( $remote_entries[ $staging_name ] ) || $filesystem->exists( $staging ) || ! $filesystem->move( $source_root, $staging, false ) ) {
				return self::invalid_package_source( 'move_failed' );
			}
			$selected_source = $staging . substr( $selected_source, strlen( $source_root ) );
		}
		if ( ! $filesystem->move( $selected_source, $destination, false ) ) {
			return self::invalid_package_source( 'move_failed' );
		}
		return trailingslashit( $destination );
	}

	private static function normalize_remote_path( string $path ): ?string {
		if ( '' === $path || str_contains( $path, '\\' ) || 0 !== preg_match( '/[\x00-\x1F\x7F]/', $path ) ) {
			return null;
		}
		$normalized = preg_replace( '#/+#', '/', $path );
		if ( ! is_string( $normalized ) || '' === $normalized ) {
			return null;
		}
		$is_absolute = str_starts_with( $normalized, '/' );
		if ( '/' !== $normalized ) {
			$normalized = rtrim( $normalized, '/' );
		}
		$body = $is_absolute ? substr( $normalized, 1 ) : $normalized;
		if ( '' !== $body ) {
			foreach ( explode( '/', $body ) as $segment ) {
				if ( '' === $segment || '.' === $segment || '..' === $segment ) {
					return null;
				}
			}
		}
		return $normalized;
	}

	private static function is_remote_child( string $path, string $parent_path ): bool {
		if ( $path === $parent_path || str_starts_with( $path, '/' ) !== str_starts_with( $parent_path, '/' ) ) {
			return false;
		}
		return '/' === $parent_path || str_starts_with( $path . '/', $parent_path . '/' );
	}

	private static function join_remote_path( string $base_path, string $relative_path ): string {
		return '/' === $base_path ? '/' . $relative_path : $base_path . '/' . $relative_path;
	}

	/** @param list<string> $segments */
	private static function verify_remote_directory_chain( \WP_Filesystem_Base $filesystem, string $base_path, array $segments ): ?string {
		$current = $base_path;
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment || str_contains( $segment, '\\' ) || 0 !== preg_match( '/[\x00-\x1F\x7F]/', $segment ) ) {
				return null;
			}
			$entries = $filesystem->dirlist( $current, true, false );
			if ( ! is_array( $entries ) || ! isset( $entries[ $segment ] ) || ! is_array( $entries[ $segment ] ) || 'd' !== ( $entries[ $segment ]['type'] ?? null ) ) {
				return null;
			}
			$current = self::join_remote_path( $current, $segment );
			if ( ! $filesystem->is_dir( $current ) ) {
				return null;
			}
		}
		return $current;
	}

	/** @param array<string,mixed> $remote_entries */
	private static function remote_destination_is_source_root( string $source_root, string $remote_root, string $slug, array $remote_entries ): bool {
		$slash     = strrpos( $source_root, '/' );
		$root_name = false === $slash ? $source_root : substr( $source_root, $slash + 1 );
		if ( self::join_remote_path( $remote_root, $root_name ) !== $source_root || ! PackageDirectory::names_collide( $root_name, $slug ) ) {
			return false;
		}
		return $root_name === $slug || ( isset( $remote_entries[ $root_name ] ) && ! isset( $remote_entries[ $slug ] ) );
	}

	private static function destination_is_source_root( string $source_root, string $remote_root, string $slug ): bool {
		$root_name = basename( $source_root );
		if ( dirname( $source_root ) !== $remote_root || ! PackageDirectory::names_collide( $root_name, $slug ) ) {
			return false;
		}
		if ( $root_name === $slug ) {
			return true;
		}
		$entries = scandir( $remote_root, SCANDIR_SORT_NONE );
		return false !== $entries && in_array( $root_name, $entries, true ) && ! in_array( $slug, $entries, true );
	}

	private static function invalid_package_source( string $cause = 'source_invalid' ): WP_Error {
		return new WP_Error( self::SOURCE_ERROR, '', $cause );
	}

	private function error_detail( WP_Error $error ): ?string {
		$code = $error->get_error_code();
		$data = $error->get_error_data();
		if ( self::SOURCE_ERROR === $code ) {
			return is_string( $data ) && in_array( $data, self::SOURCE_FAILURES, true ) ? $data : null;
		}
		return is_string( $code ) && in_array( $code, self::UPGRADER_ERROR_CODES, true ) ? $code : null;
	}

	private function theme_parent_failure( PreparedPackageArtifact $artifact, string $slug, ?string $subdirectory ): ?string {
		$parent = $this->theme_parent_from_archive( $artifact, $subdirectory );
		if ( false === $parent ) {
			return 'theme_archive_invalid';
		}
		if ( null === $parent ) {
			return null;
		}
		if ( PackageDirectory::names_collide( $slug, $parent ) || ! function_exists( 'wp_get_theme' ) ) {
			return 'theme_parent_invalid';
		}
		try {
			return wp_get_theme( $parent )->exists() ? null : 'theme_parent_missing';
		} catch ( Throwable ) {
			return 'theme_parent_missing';
		}
	}

	private function theme_parent_from_archive( PreparedPackageArtifact $artifact, ?string $subdirectory ): string|null|false {
		if ( $artifact instanceof PreparedArchive ) {
			$parent = $artifact->theme_template;
		} else {
			$header = $this->archive_header( $artifact, $subdirectory, 'style.css' );
			$raw    = false === $header ? false : $this->header_value( $header, 'Template' );
			if ( false === $raw ) {
				return false;
			}
			$parent = '' === $raw ? null : $raw;
		}
		if ( null === $parent ) {
			return null;
		}
		try {
			return PackageDirectory::normalize_slug( $parent );
		} catch ( InvalidArgumentException ) {
			return false;
		}
	}

	/** Compact ZipArchive header fallback for non-PreparedArchive PreparedPackageArtifact callers. */
	private function archive_header( PreparedPackageArtifact $artifact, ?string $subdirectory, string $filename ): string|false {
		if ( ! class_exists( \ZipArchive::class ) ) {
			return false;
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $artifact->get_path(), \ZipArchive::RDONLY ) ) {
			return false;
		}
		$subdirectory_segments = null === $subdirectory ? array() : explode( '/', $subdirectory );
		$candidates            = array();
		try {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive owns the numFiles property name.
			for ( $index = 0; $index < $zip->numFiles; ++$index ) {
				$name = $zip->getNameIndex( $index, \ZipArchive::FL_UNCHANGED );
				if ( ! is_string( $name ) || '' === $name || str_contains( $name, '\\' ) || str_starts_with( $name, '/' ) || str_ends_with( $name, '/' ) ) {
					continue;
				}
				$segments = explode( '/', $name );
				if ( count( $segments ) !== count( $subdirectory_segments ) + 2 || end( $segments ) !== $filename || array_slice( $segments, 1, -1 ) !== $subdirectory_segments ) {
					continue;
				}
				$candidates[] = $index;
			}
			return 1 === count( $candidates ) ? $zip->getFromIndex( $candidates[0], WordPressHeaders::MAX_BYTES, \ZipArchive::FL_UNCHANGED ) : false;
		} finally {
			$zip->close();
		}
	}

	private function header_value( string $header, string $name ): string|false {
		$parsed = WordPressHeaders::parse(
			strtr(
				substr( $header, 0, WordPressHeaders::MAX_BYTES ),
				array(
					"\v" => "\x01",
					"\f" => "\x01",
				)
			),
			array( $name => $name )
		);
		$values = $parsed[ $name ] ?? array();
		if ( 1 < count( $values ) ) {
			return false;
		}
		$value = $values[0] ?? '';
		return 0 === preg_match( '/[\p{Cc}\p{Cf}]/u', $value ) ? $value : false;
	}

	private static function is_canonical_child( string $path, string $parent_path ): bool {
		return $path !== $parent_path && str_starts_with( $path . DIRECTORY_SEPARATOR, $parent_path . DIRECTORY_SEPARATOR );
	}

	/**
	 * @param list<array<array-key,mixed>> $completions
	 * @return Closure(object,array<array-key,mixed>):void
	 */
	private function completion_collector( array &$completions ): Closure {
		return static function ( object $upgrader, array $extra ) use ( &$completions ): void {
			$completions[] = $extra;
		};
	}

	/** @param list<array<array-key,mixed>> $completions */
	private function map_result( mixed $result, string $type, string $action, ?string $identifier, array $completions ): CorePackageExecutionResult {
		$successful_installation = $this->is_canonical_installation_result( $result );
		$restored_plugin         = 'plugin' === $type && $result instanceof WP_Error && 'plugin_update_fatal_error_rollback_successful' === $result->get_error_code();
		if ( array() !== $completions || true === $result || $successful_installation || $restored_plugin ) {
			$match = 1 === count( $completions )
				&& ( $completions[0]['type'] ?? null ) === $type
				&& ( $completions[0]['action'] ?? null ) === $action
				&& ( null === $identifier || ( $completions[0][ $type ] ?? null ) === $identifier );
			if ( ! $match ) {
				return CorePackageExecutionResult::failed( FailureReason::CORE_OPERATION_MISMATCH );
			}
		}
		if ( true === $result || $successful_installation ) {
			return CorePackageExecutionResult::succeeded();
		}
		if ( false === $result ) {
			return CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_REFUSED );
		}
		if ( $restored_plugin ) {
			return CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_RESTORED );
		}
		if ( $result instanceof WP_Error ) {
			return CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED, $this->error_detail( $result ) );
		}
		return CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_UNCERTAIN );
	}

	private function is_canonical_installation_result( mixed $result ): bool {
		if ( ! is_array( $result )
			|| ! is_string( $result['source'] ?? null ) || ! is_array( $result['source_files'] ?? null ) || ! array_is_list( $result['source_files'] )
			|| ! is_string( $result['destination'] ?? null ) || ! is_string( $result['destination_name'] ?? null )
			|| ! is_string( $result['local_destination'] ?? null ) || ! is_string( $result['remote_destination'] ?? null ) || ! is_bool( $result['clear_destination'] ?? null ) ) {
			return false;
		}
		foreach ( $result['source_files'] as $source_file ) {
			if ( ! is_string( $source_file ) ) {
				return false;
			}
		}
		return true;
	}

	private function run_core_operation( string $action, string $type, string $archive_path, ?object $offer ): mixed {
		if ( null !== $this->core_operation ) {
			return ( $this->core_operation )( $action, $type, $archive_path, $offer );
		}
		if ( ! defined( 'ABSPATH' ) ) {
			throw new \RuntimeException( 'WordPress is unavailable.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';
		if ( 'install' === $action ) {
			$skin = new \Automatic_Upgrader_Skin();
			return 'plugin' === $type ? ( new \Plugin_Upgrader( $skin ) )->install( $archive_path ) : ( new \Theme_Upgrader( $skin ) )->install( $archive_path );
		}
		if ( null === $offer ) {
			throw new InvalidArgumentException( 'WordPress update requires an offer.' );
		}
		return ( new \WP_Automatic_Updater() )->update( $type, $offer );
	}
}
