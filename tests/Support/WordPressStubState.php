<?php
/**
 * Explicit, priority-aware WordPress hook, policy, plugin, and theme stub state for standalone CLI proofs.
 *
 * Every method follows a strict one-way boundary: values in, results out, with explicit reset()
 * management and zero by-reference parameters, caller-behavior flags, or global variable writes.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests\Support;

use WP_Theme;

/**
 * Shared state holder backing tests/Support/wordpress-function-stubs.php across standalone CLI suites.
 */
final class WordPressStubState {
	/** @var array<string,array<int,list<array{callback:callable,accepted_args:int}>>> */
	public static array $filters = array();

	/** @var array<string,array<int,list<array{callback:callable,accepted_args:int}>>> */
	public static array $actions = array();

	public static int $hook_calls = 0;

	/** @var array<string,array<string,string>> */
	public static array $cached_plugins = array();

	/** @var array<string,array<string,string>> */
	public static array $disk_plugins = array();

	/** @var list<string> */
	public static array $active_plugins = array();

	/** @var list<string> */
	public static array $network_active_plugins = array();

	/** @var array<string,string> */
	public static array $disk_themes = array();

	/** @var array<string,string> */
	public static array $theme_roots = array();

	public static string $stylesheet        = 'default-theme';
	public static string $template          = 'default-theme';
	public static string $theme_root        = '';
	public static string $temp_dir          = '';
	public static string $filesystem_method = 'direct';
	public static bool $multisite           = false;
	public static bool $switched            = false;
	public static ?bool $file_mods_allowed  = null;
	public static ?string $file_mod_context = null;
	public static int $plugin_cache_clears  = 0;
	public static int $theme_cache_clears   = 0;

	/**
	 * Reset all hook registrations, policy flags, and plugin/theme stub registries to defaults.
	 *
	 * @param array<string,string> $theme_roots Optional per-slug theme root map.
	 */
	public static function reset( string $theme_root = '', string $temp_dir = '', array $theme_roots = array() ): void {
		self::$filters                = array();
		self::$actions                = array();
		self::$hook_calls             = 0;
		self::$cached_plugins         = array();
		self::$disk_plugins           = array();
		self::$active_plugins         = array();
		self::$network_active_plugins = array();
		self::$disk_themes            = array();
		self::$theme_roots            = $theme_roots;
		self::$stylesheet             = 'default-theme';
		self::$template               = 'default-theme';
		self::$theme_root             = $theme_root;
		self::$temp_dir               = $temp_dir;
		self::$filesystem_method      = 'direct';
		self::$multisite              = false;
		self::$switched               = false;
		self::$file_mods_allowed      = null;
		self::$file_mod_context       = null;
		self::$plugin_cache_clears    = 0;
		self::$theme_cache_clears     = 0;
		WP_Theme::$themes             = array();
		WP_Theme::$network_allowed    = array();
	}

	/**
	 * Register a filter callback at an explicit priority and accepted-argument count.
	 */
	public static function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		++self::$hook_calls;
		self::$filters[ $hook_name ][ $priority ][] = array(
			'callback'      => $callback,
			'accepted_args' => $accepted_args,
		);
		return true;
	}

	/**
	 * Remove a previously registered filter callback at the given priority.
	 */
	public static function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
		++self::$hook_calls;
		self::$filters = self::without_callback( self::$filters, $hook_name, $callback, $priority );
		return true;
	}

	/**
	 * Dispatch all registered callbacks for a filter hook in ascending numeric priority order.
	 */
	public static function apply_filters( string $hook_name, mixed $value, mixed ...$args ): mixed {
		$priorities = array_keys( self::$filters[ $hook_name ] ?? array() );
		sort( $priorities );
		$tail = array_values( $args );
		foreach ( $priorities as $priority ) {
			foreach ( self::$filters[ $hook_name ][ $priority ] ?? array() as $entry ) {
				$call_args = array_slice( array_merge( array( $value ), $tail ), 0, max( 0, $entry['accepted_args'] ) );
				$value     = ( $entry['callback'] )( ...$call_args );
			}
		}
		return $value;
	}

	/**
	 * Register an action callback at an explicit priority and accepted-argument count.
	 */
	public static function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		++self::$hook_calls;
		self::$actions[ $hook_name ][ $priority ][] = array(
			'callback'      => $callback,
			'accepted_args' => $accepted_args,
		);
		return true;
	}

	/**
	 * Remove a previously registered action callback at the given priority.
	 */
	public static function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
		++self::$hook_calls;
		self::$actions = self::without_callback( self::$actions, $hook_name, $callback, $priority );
		return true;
	}

	/**
	 * Dispatch all registered callbacks for an action hook in ascending numeric priority order.
	 */
	public static function do_action( string $hook_name, mixed ...$args ): void {
		$priorities = array_keys( self::$actions[ $hook_name ] ?? array() );
		sort( $priorities );
		$all_args = array_values( $args );
		foreach ( $priorities as $priority ) {
			foreach ( self::$actions[ $hook_name ][ $priority ] ?? array() as $entry ) {
				$call_args = array_slice( $all_args, 0, max( 0, $entry['accepted_args'] ) );
				( $entry['callback'] )( ...$call_args );
			}
		}
	}

	/**
	 * Check whether an action hook (or a specific callback on it) is registered and return its priority.
	 *
	 * @param callable|string|array<int,mixed>|false $callback
	 */
	public static function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
		++self::$hook_calls;
		$priorities = array_keys( self::$actions[ $hook_name ] ?? array() );
		sort( $priorities );
		foreach ( $priorities as $priority ) {
			$entries = self::$actions[ $hook_name ][ $priority ] ?? array();
			if ( false === $callback ) {
				if ( array() !== $entries ) {
					return $priority;
				}
				continue;
			}
			foreach ( $entries as $entry ) {
				if ( $entry['callback'] === $callback ) {
					return $priority;
				}
			}
		}
		return false;
	}

	/**
	 * Return registered filter callbacks for a hook, optionally scoped to one priority.
	 *
	 * @return list<callable>
	 */
	public static function filter_callbacks( string $hook_name, ?int $priority = null ): array {
		$callbacks = array();
		if ( null !== $priority ) {
			foreach ( self::$filters[ $hook_name ][ $priority ] ?? array() as $entry ) {
				$callbacks[] = $entry['callback'];
			}
			return $callbacks;
		}
		$priorities = array_keys( self::$filters[ $hook_name ] ?? array() );
		sort( $priorities );
		foreach ( $priorities as $current_priority ) {
			foreach ( self::$filters[ $hook_name ][ $current_priority ] ?? array() as $entry ) {
				$callbacks[] = $entry['callback'];
			}
		}
		return $callbacks;
	}

	/**
	 * Return the recorded accepted-argument count for a specific action callback at a priority.
	 *
	 * @param callable|string|array<int,mixed> $callback
	 */
	public static function action_accepted_args( string $hook_name, callable|string|array $callback, int $priority ): ?int {
		foreach ( self::$actions[ $hook_name ][ $priority ] ?? array() as $entry ) {
			if ( $entry['callback'] === $callback ) {
				return $entry['accepted_args'];
			}
		}
		return null;
	}

	/**
	 * Resolve the configured theme root for a stylesheet/template slug or fall back to the default root.
	 */
	public static function theme_root( string $stylesheet_or_template = '' ): string {
		if ( '' !== $stylesheet_or_template && isset( self::$theme_roots[ $stylesheet_or_template ] ) ) {
			return self::$theme_roots[ $stylesheet_or_template ];
		}
		return self::$theme_root;
	}

	/**
	 * Refresh the cached plugin map from disk state when $clear_update_cache is false.
	 */
	public static function clean_plugins_cache( bool $clear_update_cache = true ): void {
		if ( ! $clear_update_cache ) {
			++self::$plugin_cache_clears;
			self::$cached_plugins = self::$disk_plugins;
		}
	}

	/**
	 * Return the recorded on-disk Version header for a stubbed plugin file, or null when absent.
	 */
	public static function plugin_version( string $plugin_file ): ?string {
		return self::$disk_plugins[ $plugin_file ]['Version'] ?? null;
	}

	/**
	 * Return the recorded on-disk Version header for a stubbed theme slug, or null when absent.
	 */
	public static function theme_version( string $stylesheet ): ?string {
		return self::$disk_themes[ $stylesheet ] ?? null;
	}

	/**
	 * Refresh WP_Theme::$themes from disk state when $clear_update_cache is false.
	 */
	public static function clean_themes_cache( bool $clear_update_cache = true ): void {
		if ( ! $clear_update_cache ) {
			++self::$theme_cache_clears;
			WP_Theme::$themes = self::$disk_themes;
		}
	}

	/**
	 * Return a copy of a hook registry with matching callback entries removed at the given priority.
	 *
	 * @param array<string,array<int,list<array{callback:callable,accepted_args:int}>>> $registry
	 * @return array<string,array<int,list<array{callback:callable,accepted_args:int}>>>
	 */
	private static function without_callback( array $registry, string $hook_name, callable $callback, int $priority ): array {
		if ( ! isset( $registry[ $hook_name ][ $priority ] ) ) {
			return $registry;
		}
		$remaining = array_values(
			array_filter(
				$registry[ $hook_name ][ $priority ],
				static fn ( array $entry ): bool => $entry['callback'] !== $callback
			)
		);
		if ( array() === $remaining ) {
			unset( $registry[ $hook_name ][ $priority ] );
		} else {
			$registry[ $hook_name ][ $priority ] = $remaining;
		}
		if ( array() === $registry[ $hook_name ] ) {
			unset( $registry[ $hook_name ] );
		}
		return $registry;
	}
}
