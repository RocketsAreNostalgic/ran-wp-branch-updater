<?php
/**
 * Standalone WordPress multisite and object-cache function stubs for lock-scope unit tests.
 *
 * Delegates to LockScopeState and reuses the shared is_multisite() stub from
 * wordpress-function-stubs.php without defining wp_cache_switch_to_blog().
 */

declare(strict_types=1);

require_once __DIR__ . '/wordpress-function-stubs.php';

use RAN\WPBranchUpdater\V1\Tests\Support\LockScopeState;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress multisite stub delegating to LockScopeState.
function get_current_blog_id(): int {
	return LockScopeState::$blog_id;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress multisite stub delegating to LockScopeState.
function get_main_network_id(): int {
	if ( null !== LockScopeState::$network_failure ) {
		throw LockScopeState::$network_failure;
	}
	return LockScopeState::$main_network;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress multisite stub delegating to LockScopeState.
function get_main_site_id( ?int $network_id = null ): int {
	return LockScopeState::$main_sites[ $network_id ?? 0 ] ?? 0;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress multisite stub delegating to LockScopeState.
function switch_to_blog( int $blog_id ): bool {
	LockScopeState::$previous_blog_id = LockScopeState::$blog_id;
	LockScopeState::$blog_id          = $blog_id;
	LockScopeState::$cache_blog_id    = $blog_id;
	return true;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress multisite stub delegating to LockScopeState.
function restore_current_blog(): bool {
	LockScopeState::$blog_id       = LockScopeState::$previous_blog_id;
	LockScopeState::$cache_blog_id = LockScopeState::$previous_blog_id;
	return true;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Standalone WordPress object-cache stub delegating to LockScopeState.
function wp_cache_delete( string $key, string $group ): bool {
	if ( null !== LockScopeState::$cache_failure ) {
		throw LockScopeState::$cache_failure;
	}
	LockScopeState::$deleted[] = LockScopeState::$cache_blog_id . ':' . $group . ':' . $key;
	return true;
}
