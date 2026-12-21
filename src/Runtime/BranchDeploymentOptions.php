<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Runtime;

use InvalidArgumentException;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;

/** Immutable validated options for BranchDeploymentRunner::deploy_plugin() and deploy_theme(). */
final readonly class BranchDeploymentOptions {
	public ?string $subdirectory;

	/**
	 * @throws InvalidArgumentException When any deployment option is invalid.
	 */
	public function __construct(
		public string $operation = 'update',
		public ?string $staging_directory = null,
		?string $subdirectory = null,
		public ?string $expected_identifier = null,
		public ?string $selected_commit = null,
		public bool $allow_downgrade = false,
		public bool $allow_parent_vcs_checkout = false,
		public int $maximum_artifact_bytes = PreparedArchive::DEFAULT_MAXIMUM_ARTIFACT_BYTES,
		public ?WordPressUpdaterLock $lock = null
	) {
		if ( ! in_array( $operation, array( 'install', 'update' ), true ) ) {
			throw new InvalidArgumentException( 'Invalid deployment operation.' );
		}
		if ( null !== $staging_directory && ( '' === trim( $staging_directory ) || 0 !== preg_match( '/[\x00-\x1F\x7F]/', $staging_directory ) ) ) {
			throw new InvalidArgumentException( 'Invalid staging directory.' );
		}
		$this->subdirectory = PackageDirectory::normalize( $subdirectory );
		if ( null !== $selected_commit && 1 !== preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $selected_commit ) ) {
			throw new InvalidArgumentException( 'Invalid selected commit.' );
		}
		if ( $allow_downgrade && null === $selected_commit ) {
			throw new InvalidArgumentException( 'Downgrade requires an explicit selected commit.' );
		}
		if ( null !== $expected_identifier && 'install' !== $operation ) {
			throw new InvalidArgumentException( 'Invalid expected installation identifier.' );
		}
		ArchiveSafety::maximum_expanded_bytes( $maximum_artifact_bytes );
	}
}
