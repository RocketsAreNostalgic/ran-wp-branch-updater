<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Runtime;

use Closure;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\BranchHost;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;

/**
 * Built-in WordPress host adapter backing BranchDeploymentRunner::deploy_plugin() and deploy_theme().
 *
 * @internal
 */
final class StandaloneWordPressHost implements BranchHost {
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
		$is_multisite = function_exists( 'is_multisite' ) && is_multisite();
		if ( 'plugin' === $this->target->package_type ) {
			if ( ( ! function_exists( 'get_plugins' ) || ! function_exists( 'is_plugin_active' ) || ! function_exists( 'is_plugin_active_for_network' ) || ! function_exists( 'wp_clean_plugins_cache' ) )
				&& defined( 'ABSPATH' ) && '' !== trim( ABSPATH ) && is_file( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			if ( function_exists( 'wp_clean_plugins_cache' ) ) {
				wp_clean_plugins_cache( false );
			}
			if ( ! function_exists( 'get_plugins' ) || ! function_exists( 'is_plugin_active' ) || ( $is_multisite && ! function_exists( 'is_plugin_active_for_network' ) ) ) {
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
				'identifier'     => $file,
				'version'        => is_string( $header['Version'] ?? null ) ? $header['Version'] : '',
				'active'         => is_plugin_active( $file ),
				'network_active' => $is_multisite && is_plugin_active_for_network( $file ),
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
			'identifier'     => $this->target->slug,
			'version'        => is_string( $version ) ? $version : '',
			'active'         => get_stylesheet() === $this->target->slug || get_template() === $this->target->slug,
			'network_active' => $is_multisite && self::is_theme_network_allowed( $this->target->slug, $theme ),
		);
	}

	/** @internal Check whether a theme stylesheet is currently network-enabled on Multisite without poisoning WP_Theme's static cache. */
	public static function is_theme_network_allowed( string $slug, ?\WP_Theme $theme = null ): bool {
		if ( function_exists( 'get_site_option' ) ) {
			$allowed = get_site_option( 'allowedthemes' );
			$allowed = is_array( $allowed ) ? $allowed : array();
			if ( function_exists( 'apply_filters' ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Honor WordPress Core's allowed_themes filter without WP_Theme::get_allowed_on_network()'s stale static cache.
				$allowed = apply_filters( 'allowed_themes', $allowed );
			}
			return is_array( $allowed ) && ! empty( $allowed[ $slug ] );
		}
		if ( null !== $theme ) {
			return $theme->is_allowed( 'network' );
		}
		return class_exists( \WP_Theme::class ) && ! empty( \WP_Theme::get_allowed_on_network()[ $slug ] );
	}

	public function assert_mutation_allowed(): void {
		$file_mods_allowed = function_exists( 'wp_is_file_mod_allowed' )
			? wp_is_file_mod_allowed( 'ran_branch_updater' )
			: ! ( defined( 'DISALLOW_FILE_MODS' ) && (bool) constant( 'DISALLOW_FILE_MODS' ) );
		if ( ( function_exists( 'ms_is_switched' ) && ms_is_switched() ) || ! $file_mods_allowed ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message with closed Outcome; never rendered directly.
			throw new BranchFailure( 'WordPress file modifications are not allowed.', null, Outcome::POLICY_BLOCKED );
		}
		if ( ! WordPressCorePackageExecutor::is_direct_filesystem_available( true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal message with closed FailureReason and Outcome; never rendered directly.
			throw new BranchFailure( 'WordPress direct filesystem access is required.', FailureReason::FILESYSTEM_UNSUPPORTED, Outcome::PREFLIGHT_FAILED );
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
}
