<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\WordPress;

use Closure;
use InvalidArgumentException;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\RepositoryRelativePath;
use RAN\UpdaterSupport\V1\WordPressDirectFilesystem;
use RAN\UpdaterSupport\V1\WordPressHeaders;
use RAN\UpdaterSupport\V1\ZipArchiveInspector;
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
		'fs_temp_backup_mkdir',
		'fs_temp_backup_move',
		'fs_temp_backup_delete',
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
	private const SOURCE_FAILURES      = array( 'source_invalid', 'subdirectory_missing', 'destination_exists', 'move_failed', 'filesystem_unsupported' );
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
	 * Confirm that WordPress is configured for the direct filesystem method only.
	 *
	 * Fails closed whenever FS_METHOD is defined to a non-direct value, WordPress's
	 * get_filesystem_method() resolves anything other than 'direct', or an already-initialized
	 * $wp_filesystem global is not a direct WP_Filesystem_Direct instance. When $require_wordpress
	 * is true (real WordPress execution), WordPress filesystem APIs must also be available.
	 */
	public static function is_direct_filesystem_available( bool $require_wordpress = false ): bool {
		$available  = WordPressDirectFilesystem::is_available( $require_wordpress, false );
		$filesystem = $GLOBALS['wp_filesystem'] ?? null;
		return $available && ( null === $filesystem || self::is_direct_filesystem_instance( $filesystem ) );
	}

	private static function is_direct_filesystem_instance( mixed $filesystem ): bool {
		return WordPressDirectFilesystem::is_direct_instance( $filesystem );
	}

	/**
	 * Verify artifact custody, direct filesystem availability, and (for themes) child-theme
	 * Template parent availability before acquiring the mutation lock or marking mutation started.
	 *
	 * @throws BranchFailure When artifact custody changed, direct filesystem access is unavailable,
	 *                       or a child theme's parent is invalid or missing.
	 */
	public function preflight( BranchTarget $target, PreparedPackageArtifact $artifact ): void {
		$this->assert_artifact_stat( $artifact );
		if ( ! self::is_direct_filesystem_available( null === $this->core_operation ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message with closed FailureReason and Outcome; never rendered directly.
			throw new BranchFailure( 'WordPress direct filesystem access is required.', FailureReason::FILESYSTEM_UNSUPPORTED, Outcome::PREFLIGHT_FAILED );
		}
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

	/**
	 * @param 'install'|'update' $action
	 * @param 'plugin'|'theme'   $type
	 */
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
		if ( ! self::is_direct_filesystem_available( null === $this->core_operation ) ) {
			return CorePackageExecutionResult::failed( FailureReason::FILESYSTEM_UNSUPPORTED );
		}
		try {
			$parent_failure = 'theme' === $type ? $this->theme_parent_failure( $artifact, $inputs['slug'], $inputs['subdirectory'] ) : null;
		} catch ( Throwable $failure ) {
			return self::custody_result( $failure );
		}
		if ( null !== $parent_failure ) {
			return CorePackageExecutionResult::failed( FailureReason::CORE_INVALID_REQUEST, $parent_failure );
		}
		$offer              = null;
		$defer_translations = static fn (): bool => false;
		$early_complete     = null;
		$detach_transient   = static function (): void {};
		if ( 'update' === $action && null !== $identifier ) {
			try {
				$offer = $this->update_offer( $type, $artifact, $inputs['slug'], $identifier, $inputs['subdirectory'] );
			} catch ( Throwable $failure ) {
				return self::custody_result( $failure );
			}
			$transient_hook     = 'site_transient_update_' . ( 'plugin' === $type ? 'plugins' : 'themes' );
			$transient_filter   = $this->transient_filter( $type, $offer, $identifier );
			$transient_attached = true;
			$detach_transient   = static function () use ( &$transient_attached, $transient_hook, $transient_filter ): void {
				if ( $transient_attached ) {
					remove_filter( $transient_hook, $transient_filter, PHP_INT_MAX );
					$transient_attached = false;
				}
			};
			$early_complete     = static function () use ( $detach_transient ): void {
				$detach_transient();
			};
			add_filter( $transient_hook, $transient_filter, PHP_INT_MAX, 1 );
			add_action( 'upgrader_process_complete', $early_complete, PHP_INT_MIN, 0 );
		}
		$captured_upgrader      = null;
		$source_admitted        = false;
		$admitted_source        = null;
		$install_package_error  = null;
		$custody_failure        = null;
		$custody_refusal_detail = null;
		$finalization_state     = 'pending';
		$live_target_dir        = 'update' === $action ? self::live_target_directory( $type, $inputs['slug'], $identifier ) : null;
		$target_existed_before  = null !== $live_target_dir && is_dir( $live_target_dir );
		$shutdown_armed         = 'update' === $action && function_exists( 'add_action' );
		$shutdown_recover       = $this->shutdown_recovery( $shutdown_armed, $finalization_state, $captured_upgrader, $action, $source_admitted, $install_package_error, $live_target_dir, $target_existed_before );
		$pre_download           = $this->pre_download_filter( $type, $action, $artifact, $identifier, $custody_failure, $custody_refusal_detail, $captured_upgrader, $detach_transient );
		$pre_unzip              = $this->pre_unzip_filter( $action, $artifact, $custody_failure, $custody_refusal_detail, $captured_upgrader );
		$source_filter          = $this->source_selection_filter( $inputs['slug'], $inputs['subdirectory'], $type, $action, $identifier, $captured_upgrader, $admitted_source );
		$observe_source         = $this->source_observer( $type, $action, $identifier, $captured_upgrader, $source_admitted, $admitted_source );
		$observe_install        = $this->install_result_observer( $type, $action, $identifier, $captured_upgrader, $install_package_error );
		$completions            = array();
		$complete               = $this->completion_collector( $type, $action, $identifier, $completions, $captured_upgrader );
		add_filter( 'async_update_translation', $defer_translations, PHP_INT_MAX, 0 );
		add_filter( 'upgrader_pre_download', $pre_download, PHP_INT_MAX, 4 );
		add_filter( 'pre_unzip_file', $pre_unzip, PHP_INT_MAX, 2 );
		add_filter( 'upgrader_source_selection', $source_filter, 10, 4 );
		add_filter( 'upgrader_source_selection', $observe_source, PHP_INT_MAX, 4 );
		add_filter( 'upgrader_install_package_result', $observe_install, PHP_INT_MAX, 2 );
		add_action( 'upgrader_process_complete', $complete, 100, 2 );
		if ( $shutdown_armed ) {
			add_action( 'shutdown', $shutdown_recover, 9, 0 );
		}
		try {
			$result             = $this->run_core_operation( $action, $type, $inputs['path'], $offer, $identifier, $captured_upgrader );
			$finalization_state = 'running';
			$restored_ok        = $this->finalize_temp_backup( $captured_upgrader, $action, $source_admitted, $install_package_error, false, $live_target_dir, $target_existed_before, $finalization_state );
			$finalization_state = 'done';
			$shutdown_armed     = false;
			if ( ( null !== $custody_failure || null !== $custody_refusal_detail ) && ! ( true === $result || $this->is_canonical_installation_result( $result ) ) ) {
				return null !== $custody_refusal_detail
					? CorePackageExecutionResult::failed( FailureReason::CORE_INVALID_REQUEST, $custody_refusal_detail )
					: self::custody_result( $custody_failure );
			}
			if ( ! $restored_ok ) {
				return CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_UNCERTAIN, 'temp_backup_restore_failed' );
			}
			$effective_result = ( ! ( $result instanceof WP_Error ) && false !== $result && $install_package_error instanceof WP_Error )
				? $install_package_error
				: $result;
			return $this->map_result( $effective_result, $type, $action, $identifier, $completions );
		} catch ( Throwable $failure ) {
			$restored_ok = true;
			if ( 'pending' === $finalization_state ) {
				$finalization_state = 'running';
				$restored_ok        = $this->finalize_temp_backup( $captured_upgrader, $action, $source_admitted, $install_package_error, true, $live_target_dir, $target_existed_before, $finalization_state );
				$finalization_state = 'done';
			}
			$shutdown_armed = false;
			if ( ! $restored_ok ) {
				return CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_UNCERTAIN, 'temp_backup_restore_failed' );
			}
			if ( array() === $completions && ( null !== $custody_refusal_detail || null !== $custody_failure || FailureReason::ARCHIVE_CUSTODY_CHANGED === BranchFailure::find( $failure )?->reason ) ) {
				return null !== $custody_refusal_detail
					? CorePackageExecutionResult::failed( FailureReason::CORE_INVALID_REQUEST, $custody_refusal_detail )
					: self::custody_result( $custody_failure ?? $failure );
			}
			return CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_UNCERTAIN, $failure instanceof \Error ? 'php_error' : 'exception' );
		} finally {
			$shutdown_armed = false;
			if ( 'update' === $action && function_exists( 'remove_action' ) ) {
				remove_action( 'shutdown', $shutdown_recover, 9 );
			}
			remove_filter( 'async_update_translation', $defer_translations, PHP_INT_MAX );
			remove_filter( 'upgrader_pre_download', $pre_download, PHP_INT_MAX );
			remove_filter( 'pre_unzip_file', $pre_unzip, PHP_INT_MAX );
			remove_filter( 'upgrader_source_selection', $source_filter, 10 );
			remove_filter( 'upgrader_source_selection', $observe_source, PHP_INT_MAX );
			remove_filter( 'upgrader_install_package_result', $observe_install, PHP_INT_MAX );
			remove_action( 'upgrader_process_complete', $complete, 100 );
			$detach_transient();
			if ( null !== $early_complete ) {
				remove_action( 'upgrader_process_complete', $early_complete, PHP_INT_MIN );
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
			$subdirectory = BranchTarget::normalize_subdirectory( $subdirectory );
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

	/**
	 * @param 'plugin'|'theme' $type
	 * @return (object{id:string,slug:string,plugin:string,new_version:string,package:string,autoupdate:bool,requires_php?:string}&\stdClass)|(object{id:string,slug:string,theme:string,new_version:string,package:string,autoupdate:bool,requires_php?:string}&\stdClass)
	 */
	private function update_offer( string $type, PreparedPackageArtifact $artifact, string $slug, string $identifier, ?string $subdirectory ): \stdClass {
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
		return 'plugin' === $type
			? (object) ( $offer + array( 'plugin' => $identifier ) )
			: (object) ( $offer + array( 'theme' => $identifier ) );
	}

	private function transient_filter( string $type, object $offer, string $identifier ): Closure {
		return static function ( mixed $transient = null ) use ( $type, $offer, $identifier ): object {
			if ( $transient instanceof \stdClass ) {
				$copy = clone $transient;
			} else {
				$fields = is_object( $transient ) ? get_object_vars( $transient ) : array();
				$copy   = new \stdClass();
				foreach ( $fields as $name => $value ) {
					$copy->{$name} = $value;
				}
			}
			$response = isset( $copy->response ) && is_array( $copy->response ) ? $copy->response : array();
			unset( $response[ $identifier ] );
			$response[ $identifier ] = 'plugin' === $type ? $offer : (array) $offer;
			$copy->response          = $response;
			return $copy;
		};
	}

	/**
	 * @param ?Throwable      $custody_failure
	 * @param ?string         $custody_refusal_detail
	 * @param ?\WP_Upgrader   $captured_upgrader
	 * @param Closure(): void $detach_transient
	 */
	private function pre_download_filter(
		string $type,
		string $action,
		PreparedPackageArtifact $artifact,
		?string $identifier,
		?Throwable &$custody_failure,
		?string &$custody_refusal_detail,
		?\WP_Upgrader &$captured_upgrader,
		Closure $detach_transient
	): Closure {
		return static function ( mixed $reply = false, mixed $package = '', mixed $upgrader = null, mixed $extra = array() ) use ( $type, $action, $artifact, $identifier, &$custody_failure, &$custody_refusal_detail, &$captured_upgrader, $detach_transient ): mixed {
			if ( ! is_array( $extra ) || ! self::matches_operation( $extra, $type, $action, $identifier ) ) {
				return $reply;
			}
			if ( $upgrader instanceof \WP_Upgrader ) {
				$captured_upgrader = $upgrader;
			}
			if ( false !== $reply ) {
				if ( $reply instanceof WP_Error ) {
					if ( 'update' === $action && $captured_upgrader instanceof \WP_Upgrader ) {
						$captured_upgrader->result = $reply;
					}
					return $reply;
				}
				$custody_refusal_detail = 'unverified_pre_download_result';
				$error                  = new WP_Error( self::CUSTODY_ERROR, '' );
				if ( $captured_upgrader instanceof \WP_Upgrader ) {
					$captured_upgrader->result = $error;
				}
				return $error;
			}
			try {
				$archive_path = $artifact->get_path();
			} catch ( Throwable $failure ) {
				$custody_failure = $failure;
				$error           = new WP_Error( self::CUSTODY_ERROR, '' );
				if ( $captured_upgrader instanceof \WP_Upgrader ) {
					$captured_upgrader->result = $error;
				}
				return $error;
			}
			if ( ! is_string( $package ) || ! hash_equals( $archive_path, $package ) ) {
				$custody_refusal_detail = 'unverified_pre_download_result';
				$error                  = new WP_Error( self::CUSTODY_ERROR, '' );
				if ( $captured_upgrader instanceof \WP_Upgrader ) {
					$captured_upgrader->result = $error;
				}
				return $error;
			}
			try {
				$artifact->assert_unchanged();
			} catch ( Throwable $failure ) {
				$custody_failure = $failure;
				$error           = new WP_Error( self::CUSTODY_ERROR, '' );
				if ( $captured_upgrader instanceof \WP_Upgrader ) {
					$captured_upgrader->result = $error;
				}
				return $error;
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Enforce WordPress Core's ZipArchive toggle before returning the archive path so WP 6.5-6.9 PclZip cannot bypass pre_unzip_file.
			if ( function_exists( 'apply_filters' ) && ! apply_filters( 'unzip_file_use_ziparchive', true ) ) {
				$custody_refusal_detail = 'zip_unavailable';
				$error                  = new WP_Error( self::CUSTODY_ERROR, '' );
				if ( $captured_upgrader instanceof \WP_Upgrader ) {
					$captured_upgrader->result = $error;
				}
				return $error;
			}
			$detach_transient();
			return $archive_path;
		};
	}

	/**
	 * @param ?Throwable    $custody_failure
	 * @param ?string       $custody_refusal_detail
	 * @param ?\WP_Upgrader $captured_upgrader
	 */
	private function pre_unzip_filter( string $action, PreparedPackageArtifact $artifact, ?Throwable &$custody_failure, ?string &$custody_refusal_detail, ?\WP_Upgrader &$captured_upgrader ): Closure {
		return static function ( mixed $pre = null, mixed $file = '' ) use ( $action, $artifact, &$custody_failure, &$custody_refusal_detail, &$captured_upgrader ): mixed {
			$refuse = static function () use ( &$captured_upgrader ): WP_Error {
				$error = new WP_Error( self::CUSTODY_ERROR, '' );
				if ( $captured_upgrader instanceof \WP_Upgrader ) {
					$captured_upgrader->result = $error;
				}
				return $error;
			};
			try {
				$archive_path = $artifact->get_path();
			} catch ( Throwable $failure ) {
				$custody_failure = $failure;
				return $refuse();
			}
			if ( ! is_string( $file ) || ! hash_equals( $archive_path, $file ) ) {
				return $pre;
			}
			if ( null !== $pre ) {
				if ( $pre instanceof WP_Error ) {
					if ( 'update' === $action && $captured_upgrader instanceof \WP_Upgrader ) {
						$captured_upgrader->result = $pre;
					}
					return $pre;
				}
				$custody_refusal_detail = 'unverified_pre_unzip_result';
				return $refuse();
			}
			try {
				$artifact->assert_unchanged();
			} catch ( Throwable $failure ) {
				$custody_failure = $failure;
				return $refuse();
			}
			$open_failure = ZipArchiveInspector::verify_readable( $archive_path );
			if ( null !== $open_failure ) {
				$custody_refusal_detail = 'zip_unavailable' === $open_failure ? 'zip_unavailable' : 'archive_inconsistent';
				return $refuse();
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Check WordPress Core's ZipArchive toggle so PclZip fallback cannot bypass verified ZipArchive extraction.
			if ( function_exists( 'apply_filters' ) && ! apply_filters( 'unzip_file_use_ziparchive', true ) ) {
				$custody_refusal_detail = 'zip_unavailable';
				return $refuse();
			}
			return null;
		};
	}

	/**
	 * @param ?\WP_Upgrader $captured_upgrader
	 * @param ?string       $admitted_source
	 */
	private function source_selection_filter( string $slug, ?string $subdirectory, string $type, string $action, ?string $identifier, ?\WP_Upgrader &$captured_upgrader = null, ?string &$admitted_source = null ): Closure {
		return static function ( mixed $source = null, mixed $remote_source = null, mixed $upgrader = null, mixed $extra = array() ) use ( $slug, $subdirectory, $type, $action, $identifier, &$captured_upgrader, &$admitted_source ): mixed {
			if ( ! is_array( $extra ) || ! self::matches_operation( $extra, $type, $action, $identifier ) ) {
				return $source;
			}
			$admitted_source = null;
			if ( $upgrader instanceof \WP_Upgrader ) {
				$captured_upgrader = $upgrader;
			}
			if ( ! is_string( $source ) || ! is_string( $remote_source ) ) {
				return self::invalid_package_source( 'source_invalid' );
			}
			global $wp_filesystem;
			if ( ! self::is_direct_filesystem_instance( $wp_filesystem ) ) {
				return self::invalid_package_source( 'filesystem_unsupported' );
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
				$admitted_source = trailingslashit( $selected_source );
				return $admitted_source;
			}
			if ( is_link( $destination ) ) {
				return self::invalid_package_source( 'destination_exists' );
			}
			if ( file_exists( $destination ) ) {
				if ( ! self::destination_is_source_root( $source_root, $remote_root, $slug ) ) {
					return self::invalid_package_source( 'destination_exists' );
				}
				$staging = $remote_root . DIRECTORY_SEPARATOR . 'ran-source-' . bin2hex( random_bytes( 16 ) );
				if ( is_link( $staging ) || ! $wp_filesystem->move( $source_root, $staging, false ) ) {
					return self::invalid_package_source( 'move_failed' );
				}
				$selected_source = $staging . substr( $selected_source, strlen( $source_root ) );
			}
			if ( ! $wp_filesystem->move( $selected_source, $destination, false ) ) {
				return self::invalid_package_source( 'move_failed' );
			}
			$admitted_source = trailingslashit( $destination );
			return $admitted_source;
		};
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
		if ( true !== $zip->open( $artifact->get_path(), \ZipArchive::CHECKCONS | \ZipArchive::RDONLY ) ) {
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
	 * @param ?\WP_Upgrader $captured_upgrader
	 * @param ?string       $admitted_source
	 */
	private function source_observer( string $type, string $action, ?string $identifier, ?\WP_Upgrader &$captured_upgrader, bool &$source_admitted, ?string &$admitted_source ): Closure {
		return static function ( mixed $source = null, mixed $remote_source = null, mixed $upgrader = null, mixed $extra = array() ) use ( $type, $action, $identifier, &$captured_upgrader, &$source_admitted, &$admitted_source ): mixed {
			unset( $remote_source );
			if ( ! is_array( $extra ) || ! self::matches_operation( $extra, $type, $action, $identifier ) ) {
				return $source;
			}
			if ( $upgrader instanceof \WP_Upgrader ) {
				$captured_upgrader = $upgrader;
			}
			if ( $source instanceof WP_Error ) {
				return $source;
			}
			if ( null === $admitted_source || ! is_string( $source ) || ! hash_equals( $admitted_source, $source ) ) {
				return self::invalid_package_source( 'source_invalid' );
			}
			$source_admitted = true;
			return $source;
		};
	}

	/**
	 * @param ?\WP_Upgrader $captured_upgrader
	 * @param ?WP_Error     $install_package_error
	 */
	private function install_result_observer( string $type, string $action, ?string $identifier, ?\WP_Upgrader &$captured_upgrader, ?WP_Error &$install_package_error ): Closure {
		return static function ( mixed $install_result = null, mixed $extra = null ) use ( $type, $action, $identifier, &$captured_upgrader, &$install_package_error ): mixed {
			if ( $install_result instanceof WP_Error && is_array( $extra ) && self::matches_operation( $extra, $type, $action, $identifier ) ) {
				$install_package_error = $install_result;
				if ( $captured_upgrader instanceof \WP_Upgrader ) {
					$captured_upgrader->result = $install_result;
				}
			}
			return $install_result;
		};
	}

	/**
	 * @param ?\WP_Upgrader $captured_upgrader
	 * @param ?WP_Error     $install_package_error
	 * @return Closure():void
	 */
	private function shutdown_recovery(
		bool &$shutdown_armed,
		string &$finalization_state,
		?\WP_Upgrader &$captured_upgrader,
		string $action,
		bool &$source_admitted,
		?WP_Error &$install_package_error,
		?string $live_target_dir,
		bool $target_existed_before
	): Closure {
		return function () use ( &$shutdown_armed, &$finalization_state, &$captured_upgrader, $action, &$source_admitted, &$install_package_error, $live_target_dir, $target_existed_before ): void {
			if ( ! $shutdown_armed ) {
				return;
			}
			$shutdown_armed = false;
			if ( 'running' === $finalization_state ) {
				WordPressUpdaterLock::retain_lock_on_shutdown();
				self::enable_maintenance_after_failed_restore( $captured_upgrader );
				return;
			}
			if ( 'done' === $finalization_state ) {
				return;
			}
			$finalization_state = 'done';
			$restored_ok        = $this->finalize_temp_backup( $captured_upgrader, $action, $source_admitted, $install_package_error, true, $live_target_dir, $target_existed_before, $finalization_state );
			if ( ! $restored_ok ) {
				WordPressUpdaterLock::retain_lock_on_shutdown();
			}
		};
	}

	/**
	 * Disarm pre-move temp restores, run genuine post-move restore/delete synchronously under the lock
	 * (including when a hook throws or fatal shutdown fires after move_to_temp_backup_dir()), verify
	 * live target presence when it existed before mutation, clear leftover maintenance mode only when
	 * nothing moved or restoration succeeded, and re-enable maintenance mode if restoration failed.
	 *
	 * @return bool True when no restore was needed or the synchronous restore succeeded.
	 */
	private function finalize_temp_backup(
		?\WP_Upgrader $upgrader,
		string $action,
		bool $source_admitted,
		?WP_Error $install_package_error,
		bool $threw,
		?string $live_target_dir,
		bool $target_existed_before,
		string &$finalization_state
	): bool {
		if ( null === $upgrader ) {
			$ok = ! ( $target_existed_before && null !== $live_target_dir && ! self::live_target_exists( $live_target_dir ) );
			if ( $ok ) {
				$finalization_state = 'done';
			}
			return $ok;
		}
		$restore_scheduled = false !== has_action( 'shutdown', array( $upgrader, 'restore_temp_backup' ) );
		$delete_scheduled  = false !== has_action( 'shutdown', array( $upgrader, 'delete_temp_backup' ) );
		remove_action( 'shutdown', array( $upgrader, 'restore_temp_backup' ), 10 );
		remove_action( 'shutdown', array( $upgrader, 'delete_temp_backup' ), 100 );
		$error_code          = null === $install_package_error ? null : (string) $install_package_error->get_error_code();
		$backup_move_skipped = ! $source_admitted
			|| in_array( $error_code, array( 'fs_no_content_dir', 'fs_temp_backup_mkdir', 'fs_temp_backup_move' ), true );
		$restored_ok         = true;
		if ( ! $backup_move_skipped ) {
			$needs_throw_restore = false;
			if ( $threw && ! $restore_scheduled && 'update' === $action ) {
				$moved_backups = self::read_upgrader_temp_backups( $upgrader );
				if ( null === $moved_backups ) {
					$restored_ok = false;
				} elseif ( array() !== $moved_backups ) {
					$needs_throw_restore = self::populate_upgrader_temp_restores( $upgrader, $moved_backups );
					if ( ! $needs_throw_restore ) {
						$restored_ok = false;
					}
				}
			}
			if ( $restored_ok && ( $restore_scheduled || $needs_throw_restore ) ) {
				try {
					$restore_result = $upgrader->restore_temp_backup();
					$restored_ok    = true === $restore_result;
				} catch ( Throwable ) {
					$restored_ok = false;
				}
			}
			if ( $restored_ok && $target_existed_before && null !== $live_target_dir && ! self::live_target_exists( $live_target_dir ) ) {
				$restored_ok = false;
			}
			if ( $restored_ok ) {
				// Restore/live-target confirmation is settled; a crash during best-effort backup cleanup must not lock out a healthy site.
				$finalization_state = 'done';
				if ( $delete_scheduled || $needs_throw_restore ) {
					try {
						$upgrader->delete_temp_backup();
					} catch ( Throwable $cleanup_error ) {
						// Best-effort temp-backup cleanup; preserve the primary execution result.
						unset( $cleanup_error );
					}
				}
			}
		} else {
			$finalization_state = 'done';
		}
		if ( 'update' === $action && defined( 'ABSPATH' ) ) {
			if ( ! $restored_ok ) {
				self::enable_maintenance_after_failed_restore( $upgrader );
			} elseif ( is_file( ABSPATH . '.maintenance' ) ) {
				try {
					$upgrader->maintenance_mode( false );
				} catch ( Throwable $maintenance_error ) {
					// Leave any still-present .maintenance file to BranchDeploymentRunner::is_maintenance_active().
					unset( $maintenance_error );
				}
			}
		}
		return $restored_ok;
	}

	private static function live_target_directory( string $type, string $slug, ?string $identifier ): ?string {
		if ( 'plugin' === $type ) {
			return defined( 'WP_PLUGIN_DIR' ) && '' !== trim( WP_PLUGIN_DIR ) ? rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . $slug : null;
		}
		if ( ! function_exists( 'get_theme_root' ) ) {
			return null;
		}
		$root = get_theme_root( $identifier ?? $slug );
		return '' === trim( $root ) ? null : rtrim( $root, '/\\' ) . '/' . $slug;
	}

	private static function live_target_exists( string $live_target_dir ): bool {
		clearstatcache( true, $live_target_dir );
		return is_dir( $live_target_dir );
	}

	private static function enable_maintenance_after_failed_restore( ?\WP_Upgrader $upgrader ): void {
		if ( ! $upgrader instanceof \WP_Upgrader || ! defined( 'ABSPATH' ) || is_file( ABSPATH . '.maintenance' ) ) {
			return;
		}
		try {
			$upgrader->maintenance_mode( true );
		} catch ( Throwable $maintenance_error ) {
			// Best-effort maintenance re-enable on failed restoration; never mask the primary result.
			unset( $maintenance_error );
		}
	}

	/** @return array<int|string,mixed>|null Null when WordPress Core's temp_backups state cannot be read. */
	private static function read_upgrader_temp_backups( \WP_Upgrader $upgrader ): ?array {
		if ( ! property_exists( \WP_Upgrader::class, 'temp_backups' ) ) {
			return null;
		}
		try {
			$property = new \ReflectionProperty( \WP_Upgrader::class, 'temp_backups' );
			$value    = $property->getValue( $upgrader );
			return is_array( $value ) ? $value : null;
		} catch ( Throwable ) {
			return null;
		}
	}

	/** @param array<int|string,mixed> $backups */
	private static function populate_upgrader_temp_restores( \WP_Upgrader $upgrader, array $backups ): bool {
		if ( ! property_exists( \WP_Upgrader::class, 'temp_restores' ) ) {
			return false;
		}
		try {
			$property = new \ReflectionProperty( \WP_Upgrader::class, 'temp_restores' );
			$property->setValue( $upgrader, $backups );
			return true;
		} catch ( Throwable ) {
			return false;
		}
	}

	/** @param array<array-key,mixed> $extra */
	private static function matches_operation( array $extra, string $type, string $action, ?string $identifier ): bool {
		if ( 'update' === $action && 'plugin' === $type && null !== $identifier ) {
			return ( $extra['plugin'] ?? null ) === $identifier
				&& ( ! array_key_exists( 'type', $extra ) || 'plugin' === $extra['type'] )
				&& ( ! array_key_exists( 'action', $extra ) || 'update' === $extra['action'] );
		}
		return ( $extra['type'] ?? null ) === $type
			&& ( $extra['action'] ?? null ) === $action
			&& ( null === $identifier || ( $extra[ $type ] ?? null ) === $identifier );
	}

	/** @param array<array-key,mixed> $extra */
	private static function matches_completion( array $extra, string $type, string $action, ?string $identifier ): bool {
		if ( ( $extra['type'] ?? null ) !== $type || ( $extra['action'] ?? null ) !== $action ) {
			return false;
		}
		if ( null === $identifier ) {
			return true;
		}
		$plural = $type . 's';
		if ( array_key_exists( $plural, $extra ) ) {
			return array( $identifier ) === $extra[ $plural ];
		}
		return ( $extra[ $type ] ?? null ) === $identifier;
	}

	/**
	 * @param list<array<array-key,mixed>> $completions
	 * @param ?\WP_Upgrader                $captured_upgrader
	 */
	private function completion_collector( string $type, string $action, ?string $identifier, array &$completions, ?\WP_Upgrader &$captured_upgrader ): Closure {
		return static function ( mixed $upgrader = null, mixed $extra = array() ) use ( $type, $action, $identifier, &$completions, &$captured_upgrader ): void {
			if ( ! is_array( $extra ) ) {
				$completions[] = array();
				return;
			}
			if ( $upgrader instanceof \WP_Upgrader && self::matches_completion( $extra, $type, $action, $identifier ) ) {
				$captured_upgrader = $upgrader;
			}
			$completions[] = $extra;
		};
	}

	/** @param list<array<array-key,mixed>> $completions */
	private function map_result( mixed $result, string $type, string $action, ?string $identifier, array $completions ): CorePackageExecutionResult {
		$successful_installation = $this->is_canonical_installation_result( $result );
		if ( array() !== $completions || true === $result || $successful_installation ) {
			$match = 1 === count( $completions ) && self::matches_completion( $completions[0], $type, $action, $identifier );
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
		if ( $result instanceof WP_Error ) {
			if ( self::SOURCE_ERROR === $result->get_error_code() && 'filesystem_unsupported' === $result->get_error_data() ) {
				return CorePackageExecutionResult::failed( FailureReason::FILESYSTEM_UNSUPPORTED );
			}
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

	/**
	 * @param 'install'|'update'                                                                                                                                                                                                                                   $action
	 * @param 'plugin'|'theme'                                                                                                                                                                                                                                     $type
	 * @param (object{id:string,slug:string,plugin:string,new_version:string,package:string,autoupdate:bool,requires_php?:string}&\stdClass)|(object{id:string,slug:string,theme:string,new_version:string,package:string,autoupdate:bool,requires_php?:string}&\stdClass)|null $offer
	 * @param ?\WP_Upgrader                                                                                                                                                                                                                                        $captured_upgrader
	 */
	private function run_core_operation( string $action, string $type, string $archive_path, ?\stdClass $offer, ?string $identifier, ?\WP_Upgrader &$captured_upgrader ): mixed {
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
		if ( 'install' === $action ) {
			$theme_cache_args  = 'theme' === $type ? self::theme_cache_action_arguments() : null;
			$skin              = new \Automatic_Upgrader_Skin();
			$upgrader          = 'plugin' === $type ? new \Plugin_Upgrader( $skin ) : new \Theme_Upgrader( $skin );
			$captured_upgrader = $upgrader;
			$ob_level          = ob_get_level();
			ob_start();
			try {
				return $upgrader->install( $archive_path );
			} finally {
				remove_filter( 'upgrader_source_selection', array( $upgrader, 'check_package' ), 10 );
				if ( 'theme' === $type ) {
					remove_filter( 'upgrader_post_install', array( $upgrader, 'check_parent_theme_filter' ), 10 );
					self::restore_theme_cache_action( $theme_cache_args );
				}
				self::clean_output_buffers( $ob_level );
			}
		}
		if ( null === $offer || null === $identifier ) {
			throw new InvalidArgumentException( 'WordPress update requires an offer and identifier.' );
		}
		if ( 'plugin' === $type ) {
			$skin              = new class() extends \Automatic_Upgrader_Skin {
				/** @var array<string,mixed> */
				public array $plugin_info          = array();
				public bool $plugin_active         = false;
				public bool $plugin_network_active = false;
				public function bulk_header(): void {}
				public function bulk_footer(): void {}
			};
			$upgrader          = new \Plugin_Upgrader( $skin );
			$captured_upgrader = $upgrader;
			$ob_level          = ob_get_level();
			ob_start();
			try {
				$results = $upgrader->bulk_upgrade( array( $identifier ), array( 'clear_update_cache' => false ) );
				return is_array( $results ) && array( $identifier ) === array_keys( $results ) ? $results[ $identifier ] : false;
			} finally {
				remove_filter( 'upgrader_clear_destination', array( $upgrader, 'delete_old_plugin' ), 10 );
				remove_filter( 'upgrader_source_selection', array( $upgrader, 'check_package' ), 10 );
				self::clean_output_buffers( $ob_level );
			}
		}
		$theme_cache_args  = self::theme_cache_action_arguments();
		$upgrader          = new \Theme_Upgrader( new \Automatic_Upgrader_Skin() );
		$captured_upgrader = $upgrader;
		$ob_level          = ob_get_level();
		ob_start();
		try {
			return $upgrader->upgrade( $identifier, array( 'clear_update_cache' => false ) );
		} finally {
			remove_filter( 'upgrader_pre_install', array( $upgrader, 'current_before' ), 10 );
			remove_filter( 'upgrader_post_install', array( $upgrader, 'current_after' ), 10 );
			remove_filter( 'upgrader_clear_destination', array( $upgrader, 'delete_old_theme' ), 10 );
			self::restore_theme_cache_action( $theme_cache_args );
			self::clean_output_buffers( $ob_level );
		}
	}

	private static function restore_theme_cache_action( ?int $theme_cache_args ): void {
		if ( null === $theme_cache_args ) {
			remove_action( 'upgrader_process_complete', 'wp_clean_themes_cache', 9 );
		} else {
			add_action( 'upgrader_process_complete', 'wp_clean_themes_cache', 9, $theme_cache_args );
		}
	}

	private static function clean_output_buffers( int $target_level ): void {
		while ( ob_get_level() > $target_level ) {
			$status = ob_get_status();
			if ( ! is_int( $status['flags'] ?? null ) || 0 === ( $status['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) || ! ob_end_clean() ) {
				break;
			}
		}
	}

	private static function theme_cache_action_arguments(): ?int {
		$hook = $GLOBALS['wp_filter']['upgrader_process_complete'] ?? null;
		return $hook instanceof \WP_Hook ? ( $hook->callbacks[9]['wp_clean_themes_cache']['accepted_args'] ?? null ) : null;
	}
}
