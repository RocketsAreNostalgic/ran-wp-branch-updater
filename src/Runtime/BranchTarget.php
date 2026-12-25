<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Runtime;

use InvalidArgumentException;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\PluginFileIdentifier;

/** Immutable validated target specification for one synchronous branch deployment. */
final readonly class BranchTarget {
	public ?string $subdirectory;

	/**
	 * @throws InvalidArgumentException When any target field or invariant is invalid.
	 */
	public function __construct(
		public string $package_type,
		public string $slug,
		public string $operation = 'update',
		?string $subdirectory = null,
		public ?string $installed_identifier = null,
		public ?string $expected_identifier = null,
		public ?string $selected_commit = null,
		public bool $allow_downgrade = false,
		public bool $allow_parent_vcs_checkout = false
	) {
		if ( ! in_array( $package_type, array( 'plugin', 'theme' ), true )
			|| ! PackageDirectory::is_valid_name( $slug )
			|| ! in_array( $operation, array( 'install', 'update' ), true ) ) {
			throw new InvalidArgumentException( 'Invalid branch target.' );
		}
		if ( null !== $selected_commit && 1 !== preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $selected_commit ) ) {
			throw new InvalidArgumentException( 'Invalid selected commit.' );
		}
		if ( $allow_downgrade && null === $selected_commit ) {
			throw new InvalidArgumentException( 'Downgrade requires an explicit selected commit.' );
		}
		$this->subdirectory = self::normalize_subdirectory( $subdirectory );
		if ( null !== $expected_identifier && ( 'install' !== $operation || ! self::is_valid_identifier( $package_type, $slug, $expected_identifier ) ) ) {
			throw new InvalidArgumentException( 'Invalid expected installation identifier.' );
		}
		if ( 'update' === $operation && null === $installed_identifier ) {
			throw new InvalidArgumentException( 'Update requires an installed package identifier.' );
		}
		if ( null !== $installed_identifier && ! self::is_valid_identifier( $package_type, $slug, $installed_identifier ) ) {
			throw new InvalidArgumentException( 'Invalid installed package identifier.' );
		}
	}

	/**
	 * Normalize an optional repository subdirectory, rejecting VCS-marker segments.
	 *
	 * @internal
	 * @throws InvalidArgumentException When the subdirectory is malformed or contains a VCS-marker segment.
	 */
	public static function normalize_subdirectory( ?string $subdirectory ): ?string {
		$normalized = PackageDirectory::normalize( $subdirectory );
		if ( null === $normalized ) {
			return null;
		}
		foreach ( explode( '/', $normalized ) as $segment ) {
			if ( ArchiveSafety::is_vcs_marker( $segment ) ) {
				throw new InvalidArgumentException( 'The package subdirectory must not contain a version-control marker segment.' );
			}
		}
		return $normalized;
	}

	private static function is_valid_identifier( string $package_type, string $slug, string $identifier ): bool {
		if ( strlen( $identifier ) > 191 || trim( $identifier ) !== $identifier ) {
			return false;
		}
		if ( 'theme' === $package_type ) {
			return PackageDirectory::is_valid_name( $identifier ) && hash_equals( $slug, $identifier );
		}
		return 1 === substr_count( $identifier, '/' )
			&& str_ends_with( $identifier, '.php' )
			&& PluginFileIdentifier::is_valid( $identifier )
			&& hash_equals( $slug, dirname( $identifier ) );
	}
}
