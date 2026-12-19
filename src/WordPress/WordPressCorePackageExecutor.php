<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\WordPress;

use Closure;
use InvalidArgumentException;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\WordPressHeaders;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionFailure;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\ReasonedFailure;
use Throwable;
use WP_Error;

/**
 * Give one immutable package transaction to WordPress core.
 *
 * Provider work, persistence, locking, cleanup and postcondition policy belong
 * to the deployment runner. This class owns only the scoped WordPress call.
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
	/** Closed causes carried by PreparedArchive::assert_unchanged() custody failures. */
	private const CUSTODY_DETAILS = array(
		'cleaned'  => 'archive_changed_cleaned',
		'identity' => 'archive_changed_identity',
		'digest'   => 'archive_changed_digest',
	);
	/** Closed causes carried as the data of this package's own source-selection WP_Error. */
	private const SOURCE_FAILURES = array( 'source_invalid', 'subdirectory_missing', 'destination_exists', 'move_failed' );
	private const SOURCE_ERROR    = 'ran_branch_deployment_invalid_package_source';
	private const CUSTODY_ERROR   = 'ran_branch_deployment_archive_custody_changed';
	/** @var Closure(string, string, string, object|null): mixed|null */
	private ?Closure $core_operation;
	private string $offer_namespace;

	/** @param callable(string, string, string, object|null): mixed|null $core_operation */
	public function __construct( ?callable $core_operation = null, string $offer_namespace = 'ran-branch-deployment' ) {
		$this->core_operation  = null === $core_operation ? null : Closure::fromCallable( $core_operation );
		$this->offer_namespace = $offer_namespace;
	}

	/**
	 * Verify artifact custody and (for themes) child-theme Template parent availability
	 * before acquiring the mutation lock or marking mutation started.
	 *
	 * @throws ReasonedFailure            When artifact custody changed (`archive_custody_changed`).
	 * @throws AdmittedBranchStageFailure When a child theme's archive or Template parent is invalid or missing (`preflight_failed` / `core_invalid_request`).
	 */
	public function preflight( BranchDeploymentDeclaration $deployment, PreparedPackageArtifact $artifact ): void {
		$artifact->assert_unchanged();
		if ( 'theme' !== $deployment->package_type ) {
			return;
		}
		$parent_failure = $this->theme_parent_failure( $artifact, $deployment->slug, $deployment->subdirectory );
		if ( null !== $parent_failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed failure reason and screened parent cause; never rendered directly.
			throw new AdmittedBranchStageFailure( 'preflight_failed', FailureReason::CORE_INVALID_REQUEST->value, $parent_failure );
		}
	}

	public function install_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
		return $this->execute_install( 'plugin', $artifact, $package_slug, $subdirectory );
	}
	public function install_theme( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
		return $this->execute_install( 'theme', $artifact, $package_slug, $subdirectory );
	}
	public function update_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $plugin_file ): CorePackageExecutionResult {
		return $this->execute_update( 'plugin', $artifact, $package_slug, $subdirectory, $plugin_file );
	}
	public function update_theme( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $stylesheet ): CorePackageExecutionResult {
		return $this->execute_update( 'theme', $artifact, $package_slug, $subdirectory, $stylesheet );
	}

	private function execute_install( string $type, PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
		$inputs = $this->validate_inputs( $artifact, $package_slug, $subdirectory );
		if ( $inputs instanceof CorePackageExecutionResult ) {
			return $inputs;
		}
		try {
			$parent_failure = 'theme' === $type ? $this->theme_parent_failure( $artifact, $inputs['slug'], $inputs['subdirectory'] ) : null;
		} catch ( Throwable $failure ) {
			return self::custody_result( $failure );
		}
		if ( null !== $parent_failure ) {
			return CorePackageExecutionResult::failed( CorePackageExecutionFailure::INVALID_REQUEST, $parent_failure );
		}
		$custody_failure = null;
		$pre_download    = $this->pre_download_filter( $type, 'install', $artifact, null, $custody_failure );
		$source_filter   = $this->source_selection_filter( $inputs['slug'], $inputs['subdirectory'], $type, 'install', null );
		$completions     = array();
		$complete        = $this->completion_collector( $completions );
		add_filter( 'upgrader_pre_download', $pre_download, 10, 4 );
		add_filter( 'upgrader_source_selection', $source_filter, 10, 4 );
		add_action( 'upgrader_process_complete', $complete, 100, 2 );
		try {
			$result = $this->run_core_operation( 'install', $type, $inputs['path'], null );
			if ( null !== $custody_failure && array() === $completions ) {
				return self::custody_result( $custody_failure );
			}
			return $this->map_result( $result, $type, 'install', null, $completions );
		} catch ( Throwable $failure ) {
			if ( array() === $completions && ( null !== $custody_failure || self::is_custody_reason( $failure ) ) ) {
				return self::custody_result( $custody_failure ?? $failure );
			}
			return CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_UNCERTAIN, $failure instanceof \Error ? 'php_error' : 'exception' );
		} finally {
			remove_filter( 'upgrader_pre_download', $pre_download, 10 );
			remove_filter( 'upgrader_source_selection', $source_filter, 10 );
			remove_action( 'upgrader_process_complete', $complete, 100 );
		}
	}

	private function execute_update( string $type, PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $installed_identifier ): CorePackageExecutionResult {
		$inputs = $this->validate_inputs( $artifact, $package_slug, $subdirectory, $installed_identifier );
		if ( $inputs instanceof CorePackageExecutionResult ) {
			return $inputs;
		}
		// Exact on purpose: the slug is the installed folder, so its case is authoritative and nothing is folded.
		if ( ( 'plugin' === $type && dirname( $inputs['identifier'] ) !== $inputs['slug'] ) || ( 'theme' === $type && $inputs['identifier'] !== $inputs['slug'] ) ) {
			return CorePackageExecutionResult::failed( CorePackageExecutionFailure::INVALID_REQUEST, 'identifier_mismatch' );
		}
		try {
			$parent_failure = 'theme' === $type ? $this->theme_parent_failure( $artifact, $inputs['slug'], $inputs['subdirectory'] ) : null;
		} catch ( Throwable $failure ) {
			return self::custody_result( $failure );
		}
		if ( null !== $parent_failure ) {
			return CorePackageExecutionResult::failed( CorePackageExecutionFailure::INVALID_REQUEST, $parent_failure );
		}
		try {
			$offer = $this->update_offer( $type, $artifact, $inputs['slug'], $inputs['identifier'], $inputs['subdirectory'] );
		} catch ( Throwable $failure ) {
			return self::custody_result( $failure );
		}
		$transient_hook   = 'pre_site_transient_update_' . ( 'plugin' === $type ? 'plugins' : 'themes' );
		$transient_filter = $this->transient_filter( $type, $offer, $inputs['identifier'] );
		$custody_failure  = null;
		$pre_download     = $this->pre_download_filter( $type, 'update', $artifact, $inputs['identifier'], $custody_failure );
		$source_filter    = $this->source_selection_filter( $inputs['slug'], $inputs['subdirectory'], $type, 'update', $inputs['identifier'] );
		$vcs_filter       = $this->vcs_filter( $type, $inputs['identifier'] );
		$core_auto_update = has_action( 'wp_maybe_auto_update', 'wp_maybe_auto_update' );
		$cron_filter      = static fn (): bool => true;
		$completions      = array();
		$complete         = $this->completion_collector( $completions );
		if ( false !== $core_auto_update && ! remove_action( 'wp_maybe_auto_update', 'wp_maybe_auto_update', $core_auto_update ) ) {
			return CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_UNCERTAIN, 'hook_removal_failed' );
		}
		add_filter( $transient_hook, $transient_filter, 10, 1 );
		add_filter( 'upgrader_pre_download', $pre_download, 10, 4 );
		add_filter( 'upgrader_source_selection', $source_filter, 10, 4 );
		add_filter( 'automatic_updates_is_vcs_checkout', $vcs_filter, 10, 2 );
		add_filter( 'wp_doing_cron', $cron_filter, PHP_INT_MAX, 1 );
		add_action( 'upgrader_process_complete', $complete, 100, 2 );
		try {
			$result = $this->run_core_operation( 'update', $type, $inputs['path'], $offer );
			if ( null !== $custody_failure && array() === $completions ) {
				return self::custody_result( $custody_failure );
			}
			return $this->map_result( $result, $type, 'update', $inputs['identifier'], $completions );
		} catch ( Throwable $failure ) {
			if ( array() === $completions && ( null !== $custody_failure || self::is_custody_reason( $failure ) ) ) {
				return self::custody_result( $custody_failure ?? $failure );
			}
			return CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_UNCERTAIN, $failure instanceof \Error ? 'php_error' : 'exception' );
		} finally {
			remove_filter( $transient_hook, $transient_filter, 10 );
			remove_filter( 'upgrader_pre_download', $pre_download, 10 );
			remove_filter( 'upgrader_source_selection', $source_filter, 10 );
			remove_filter( 'automatic_updates_is_vcs_checkout', $vcs_filter, 10 );
			remove_filter( 'wp_doing_cron', $cron_filter, PHP_INT_MAX );
			remove_action( 'upgrader_process_complete', $complete, 100 );
			if ( false !== $core_auto_update ) {
				add_action( 'wp_maybe_auto_update', 'wp_maybe_auto_update', $core_auto_update );
			}
		}
	}

	/** @return array{path:string,slug:string,subdirectory:string|null,identifier:string}|CorePackageExecutionResult */
	private function validate_inputs( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $installed_identifier = '' ): array|CorePackageExecutionResult {
		try {
			$artifact->assert_unchanged();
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
			$identifier   = '' === $installed_identifier ? '' : InstalledPackageIdentifier::normalize( $installed_identifier );
		} catch ( Throwable ) {
			return CorePackageExecutionResult::failed( CorePackageExecutionFailure::INVALID_REQUEST, 'input_invalid' );
		}
		return array(
			'path'         => $path,
			'slug'         => $slug,
			'subdirectory' => $subdirectory,
			'identifier'   => $identifier,
		);
	}

	private static function custody_result( Throwable $failure ): CorePackageExecutionResult {
		return CorePackageExecutionResult::failed( CorePackageExecutionFailure::INVALID_REQUEST, self::custody_detail( $failure ) );
	}

	private static function custody_detail( Throwable $failure ): string {
		$reasoned = ReasonedFailure::find( $failure );
		if ( null !== $reasoned && FailureReason::ARCHIVE_CUSTODY_CHANGED->value === $reasoned->reason && null !== $reasoned->detail ) {
			return self::CUSTODY_DETAILS[ $reasoned->detail ] ?? 'archive_changed';
		}
		return 'archive_changed';
	}

	private static function is_custody_reason( Throwable $failure ): bool {
		return FailureReason::ARCHIVE_CUSTODY_CHANGED->value === ReasonedFailure::find( $failure )?->reason;
	}

	private function update_offer( string $type, PreparedPackageArtifact $artifact, string $slug, string $identifier, ?string $subdirectory ): object {
		$headers = $this->archive_header( $artifact, $subdirectory, 'theme' === $type ? 'style.css' : basename( $identifier ) );
		$offer   = array(
			'id'          => $this->offer_namespace . '/' . $slug,
			'slug'        => $slug,
			'new_version' => $artifact->get_expected_version(),
			'package'     => $artifact->get_path(),
			'autoupdate'  => true,
		);
		if ( false !== $headers ) {
			$requires_php = $this->header_value( $headers, 'Requires PHP' );
			if ( is_string( $requires_php ) && '' !== $requires_php ) {
				$offer['requires_php'] = $requires_php;
			}
		}
		$offer[ $type ] = $identifier;
		return (object) $offer;
	}

	private function transient_filter( string $type, object $offer, string $identifier ): Closure {
		return static function ( mixed $transient ) use ( $type, $offer, $identifier ): object {
			if ( ! $transient instanceof \stdClass ) {
				// Native update transients are public value bags, not arbitrary mutable objects.
				$fields    = is_object( $transient ) ? get_object_vars( $transient ) : array();
				$transient = new \stdClass();
				foreach ( $fields as $name => $value ) {
					$transient->{$name} = $value;
				}
				if ( isset( $transient->response ) && is_array( $transient->response ) ) {
					// Replacing an offer must not write through a foreign array-element reference.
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

	/**
	 * Verify custody on our scoped package without throwing across WordPress hook dispatch.
	 *
	 * @param ?Throwable $custody_failure
	 */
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
			// realpath() can retain the caller's spelling on a case-insensitive filesystem.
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
				// Move the extracted root aside inside Core's working directory before moving the selected package into its place.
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

	/**
	 * Keep unjailed non-direct transports (such as unjailed ssh2 or FTP) on the
	 * local realpath()/is_link() path whenever the working directory and source
	 * exist on the local filesystem.
	 */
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
			// Move the extracted root aside inside Core's working directory before moving the selected package into its place.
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
		if ( '/' === $parent_path ) {
			return true;
		}
		return str_starts_with( $path . '/', $parent_path . '/' );
	}

	private static function join_remote_path( string $base_path, string $relative_path ): string {
		return '/' === $base_path ? '/' . $relative_path : $base_path . '/' . $relative_path;
	}

	/**
	 * Walk each remote directory segment through dirlist() so files, missing
	 * entries, transports that omit entry types, and symlinks reported as
	 * type 'l' (ftpext/ftpsockets) all fail closed. WordPress Core's
	 * WP_Filesystem_SSH2::dirlist() follows symlinks via is_dir() and only
	 * emits 'd'/'f'; unjailed ssh2 sites remain on the local realpath()/is_link()
	 * path via is_local_remote_source().
	 *
	 * @param list<string> $segments
	 */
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
		if ( $root_name === $slug ) {
			return true;
		}
		return isset( $remote_entries[ $root_name ] ) && ! isset( $remote_entries[ $slug ] );
	}

	private static function destination_is_source_root( string $source_root, string $remote_root, string $slug ): bool {
		$root_name = basename( $source_root );
		if ( dirname( $source_root ) !== $remote_root || ! PackageDirectory::names_collide( $root_name, $slug ) ) {
			return false;
		}
		if ( $root_name === $slug ) {
			return true;
		}
		// On case-insensitive filesystems realpath() can preserve the requested spelling.
		$entries = scandir( $remote_root, SCANDIR_SORT_NONE );
		return false !== $entries && in_array( $root_name, $entries, true ) && ! in_array( $slug, $entries, true );
	}

	private static function invalid_package_source( string $cause = 'source_invalid' ): WP_Error {
		return new WP_Error( self::SOURCE_ERROR, '', $cause );
	}

	/** Only an allow-listed code, or this package's own closed cause, becomes detail; the message never does. */
	private function error_detail( WP_Error $error ): ?string {
		$code = $error->get_error_code();
		$data = $error->get_error_data();
		if ( self::SOURCE_ERROR === $code ) {
			return is_string( $data ) && in_array( $data, self::SOURCE_FAILURES, true ) ? $data : null;
		}
		return is_string( $code ) && in_array( $code, self::UPGRADER_ERROR_CODES, true ) ? $code : null;
	}

	/** Null when the theme has no missing parent; otherwise a closed cause. */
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
		$header = $this->archive_header( $artifact, $subdirectory, 'style.css' );
		if ( false === $header ) {
			return false;
		}
		$parent = $this->header_value( $header, 'Template' );
		if ( false === $parent ) {
			return false;
		}
		if ( '' === $parent ) {
			return null;
		}
		try {
			return PackageDirectory::normalize_slug( $parent );
		} catch ( InvalidArgumentException ) {
			return false;
		}
	}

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
			if ( 1 !== count( $candidates ) ) {
				return false;
			}
			return $zip->getFromIndex( $candidates[0], WordPressHeaders::MAX_BYTES, \ZipArchive::FL_UNCHANGED );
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
		if ( 0 !== preg_match( '/[\p{Cc}\p{Cf}]/u', $value ) ) {
			return false;
		}
		return $value;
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
	/**
	 * @param list<array<array-key,mixed>> $completions
	 */
	private function map_result( mixed $result, string $type, string $action, ?string $identifier, array $completions ): CorePackageExecutionResult {
		$successful_installation = $this->is_canonical_installation_result( $result );
		$requires_completion     = true === $result || $successful_installation || $this->is_restored_plugin_failure( $type, $result );
		if ( array() !== $completions || $requires_completion ) {
			if ( 1 !== count( $completions ) || ! $this->completion_matches( $completions[0], $type, $action, $identifier ) ) {
				return CorePackageExecutionResult::failed( CorePackageExecutionFailure::OPERATION_MISMATCH );
			}
		}
		if ( true === $result || $successful_installation ) {
			return CorePackageExecutionResult::succeeded();
		}
		if ( false === $result ) {
			return CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_REFUSED );
		}
		if ( $this->is_restored_plugin_failure( $type, $result ) ) {
			return CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_RESTORED );
		}
		if ( $result instanceof WP_Error ) {
			return CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, $this->error_detail( $result ) );
		}
		return CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_UNCERTAIN );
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
	/**
	 * @param array<array-key,mixed> $completion
	 */
	private function completion_matches( array $completion, string $type, string $action, ?string $identifier ): bool {
		if ( ( $completion['type'] ?? null ) !== $type || ( $completion['action'] ?? null ) !== $action ) {
			return false;
		}
		return null === $identifier || ( $completion[ $type ] ?? null ) === $identifier;
	}
	private function is_restored_plugin_failure( string $type, mixed $result ): bool {
		return 'plugin' === $type && $result instanceof WP_Error && 'plugin_update_fatal_error_rollback_successful' === $result->get_error_code();
	}
	private function run_core_operation( string $action, string $type, string $archive_path, ?object $offer ): mixed {
		if ( null !== $this->core_operation ) {
			return ( $this->core_operation )( $action, $type, $archive_path, $offer );
		}
		$this->load_word_press_upgraders();
		if ( 'install' === $action ) {
			$skin = new \Automatic_Upgrader_Skin();
			return 'plugin' === $type ? ( new \Plugin_Upgrader( $skin ) )->install( $archive_path ) : ( new \Theme_Upgrader( $skin ) )->install( $archive_path );
		}
		if ( null === $offer ) {
			throw new InvalidArgumentException( 'WordPress update requires an offer.' );
		}
		return ( new \WP_Automatic_Updater() )->update( $type, $offer );
	}
	private function load_word_press_upgraders(): void {
		if ( ! defined( 'ABSPATH' ) ) {
			throw new \RuntimeException( 'WordPress is unavailable.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';
	}
}
