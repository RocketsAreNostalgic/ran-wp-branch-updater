<?php
/**
 * Namespace-local fread() spy for RAN\UpdaterSupport\V1 stream-read proofs.
 *
 * Delegates directly to \fread() and increments $GLOBALS['ran_wp_branch_updater_bytes_read']
 * only while a test explicitly initializes that integer counter.
 */

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Shadow fread() inside updater-support's ZipArchiveInspector::stream_entry() to measure actual streamed bytes.
namespace RAN\UpdaterSupport\V1;

/**
 * @param resource   $stream
 * @param int<1,max> $length
 */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Namespace-local fread() shadow measures bytes read by ZipArchiveInspector::stream_entry().
function fread( $stream, int $length ): string|false {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Delegate the real native stream read and observe only its returned byte count.
	$bytes = \fread( $stream, $length );
	$read  = $GLOBALS['ran_wp_branch_updater_bytes_read'] ?? null;
	if ( is_string( $bytes ) && is_int( $read ) ) {
		$GLOBALS['ran_wp_branch_updater_bytes_read'] = $read + strlen( $bytes );
	}
	return $bytes;
}
