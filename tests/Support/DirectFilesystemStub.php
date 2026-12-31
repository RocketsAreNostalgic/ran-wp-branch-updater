<?php
/**
 * Standalone WP_Filesystem_Direct stand-in for source-selection and direct-filesystem unit tests.
 *
 * Aliased to WP_Filesystem_Direct only inside isolated standalone executor tests and child probes.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests\Support;

/**
 * Minimal direct-filesystem stand-in supporting local fixture directory renames.
 */
class DirectFilesystemStub {
	public string $method = 'direct';

	public function move( string $source, string $destination, bool $overwrite = false ): bool {
		if ( ! $overwrite && file_exists( $destination ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Local temp fixture directory rename.
		return rename( $source, $destination );
	}
}
