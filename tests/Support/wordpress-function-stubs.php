<?php
/**
 * Shared standalone WordPress function stubs delegating to WordPressStubState.
 *
 * Loaded only by standalone CLI tests that run without WordPress Core. Installed WordPress
 * proofs never require this file because real WordPress already defines these functions.
 */

declare(strict_types=1);

require_once __DIR__ . '/WordPressErrorStub.php';
require_once __DIR__ . '/WordPressThemeStub.php';
require_once __DIR__ . '/WordPressStubState.php';

use RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress hook stub delegating to WordPressStubState.
function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return WordPressStubState::add_filter( $hook_name, $callback, $priority, $accepted_args );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress hook stub delegating to WordPressStubState.
function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
	return WordPressStubState::remove_filter( $hook_name, $callback, $priority );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress hook stub delegating to WordPressStubState.
function apply_filters( string $hook_name, mixed $value, mixed ...$args ): mixed {
	return WordPressStubState::apply_filters( $hook_name, $value, ...$args );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress hook stub delegating to WordPressStubState.
function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return WordPressStubState::add_action( $hook_name, $callback, $priority, $accepted_args );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress hook stub delegating to WordPressStubState.
function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	return WordPressStubState::remove_action( $hook_name, $callback, $priority );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress hook stub delegating to WordPressStubState.
function do_action( string $hook_name, mixed ...$args ): void {
	WordPressStubState::do_action( $hook_name, ...$args );
}

/** @param callable|string|array<int,mixed>|false $callback */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress hook stub delegating to WordPressStubState.
function has_action( string $hook_name, callable|string|array|false $callback = false ): int|false {
	return WordPressStubState::has_action( $hook_name, $callback );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress multisite stub delegating to WordPressStubState.
function is_multisite(): bool {
	return WordPressStubState::$multisite;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress multisite stub delegating to WordPressStubState.
function ms_is_switched(): bool {
	return WordPressStubState::$switched;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress file-mod policy stub delegating to WordPressStubState.
function wp_is_file_mod_allowed( string $context ): bool {
	WordPressStubState::$file_mod_context = $context;
	if ( null !== WordPressStubState::$file_mods_allowed ) {
		return WordPressStubState::$file_mods_allowed;
	}
	return ! ( defined( 'DISALLOW_FILE_MODS' ) && (bool) constant( 'DISALLOW_FILE_MODS' ) );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress filesystem method stub delegating to WordPressStubState.
function get_filesystem_method(): string {
	$method = WordPressStubState::apply_filters( 'filesystem_method', WordPressStubState::$filesystem_method );
	return is_string( $method ) ? $method : WordPressStubState::$filesystem_method;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress temporary-directory stub delegating to WordPressStubState.
function get_temp_dir(): string {
	return '' !== WordPressStubState::$temp_dir ? WordPressStubState::$temp_dir : sys_get_temp_dir();
}

/** @return array<string,array<string,string>> */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress plugin registry stub delegating to WordPressStubState.
function get_plugins( string $plugin_folder = '' ): array {
	unset( $plugin_folder );
	return WordPressStubState::$cached_plugins;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress active-plugin stub delegating to WordPressStubState.
function is_plugin_active( string $plugin ): bool {
	return in_array( $plugin, WordPressStubState::$active_plugins, true )
		|| is_plugin_active_for_network( $plugin );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress network-active-plugin stub delegating to WordPressStubState.
function is_plugin_active_for_network( string $plugin ): bool {
	return WordPressStubState::$multisite
		&& in_array( $plugin, WordPressStubState::$network_active_plugins, true );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress plugin cache stub delegating to WordPressStubState.
function wp_clean_plugins_cache( bool $clear_update_cache = true ): void {
	WordPressStubState::clean_plugins_cache( $clear_update_cache );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress theme lookup stub returning WP_Theme.
function wp_get_theme( string $stylesheet = '' ): WP_Theme {
	return new WP_Theme( $stylesheet );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress stylesheet stub delegating to WordPressStubState.
function get_stylesheet(): string {
	return WordPressStubState::$stylesheet;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress template stub delegating to WordPressStubState.
function get_template(): string {
	return WordPressStubState::$template;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress theme-root stub delegating to WordPressStubState.
function get_theme_root( string $stylesheet_or_template = '' ): string {
	return WordPressStubState::theme_root( $stylesheet_or_template );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress theme cache stub delegating to WordPressStubState.
function wp_clean_themes_cache( bool $clear_update_cache = true ): void {
	WordPressStubState::clean_themes_cache( $clear_update_cache );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress path helper stub.
function trailingslashit( string $value ): string {
	return rtrim( $value, '/\\' ) . '/';
}
