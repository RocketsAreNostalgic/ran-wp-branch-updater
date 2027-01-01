<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Archive;

use InvalidArgumentException;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\RuntimeVersion;
use RAN\UpdaterSupport\V1\TemporaryArchive;
use RAN\UpdaterSupport\V1\TemporaryArchiveException;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use Throwable;

/**
 * Exact-byte local archive custody from provider download through WordPress handoff.
 *
 * Uses best-effort 0700/0600 permissions, shared exclusive TemporaryArchive staging, O(1) stat
 * verification, and at most two SHA-256 passes on POSIX (plus fallback hashes on zero-inode).
 *
 * @phpstan-type FileStat array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}
 */
final class PreparedArchive implements PreparedPackageArtifact {
	public const DEFAULT_MAXIMUM_ARTIFACT_BYTES = 52428800;

	private bool $cleaned    = false;
	private ?string $tainted = null;

	/** @param FileStat $identity */
	private function __construct(
		private string $path,
		public readonly string $resolved_ref,
		private array $identity,
		private string $digest,
		public readonly string $version,
		public readonly int $expanded_bytes,
		public readonly ?string $requires_php,
		public readonly ?string $theme_template
	) {}

	/**
	 * Acquire, fingerprint, and validate a local branch archive inside a private staging directory.
	 *
	 * @param callable(string, int): void $acquire
	 * @throws InvalidArgumentException When $resolved_ref or $maximum_artifact_bytes is invalid or overflows expanded limits.
	 * @throws BranchFailure            When staging, custody, size, or archive validation fails.
	 */
	public static function download_and_validate(
		string $resolved_ref,
		callable $acquire,
		BranchTarget $target,
		string $directory,
		int $maximum_artifact_bytes = self::DEFAULT_MAXIMUM_ARTIFACT_BYTES
	): self {
		if ( '' === trim( $resolved_ref ) || 0 !== preg_match( '/[\x00-\x1F\x7F]/', $resolved_ref ) ) {
			throw new InvalidArgumentException( 'Invalid resolved reference.' );
		}
		$maximum_expanded_bytes = ArchiveSafety::maximum_expanded_bytes( $maximum_artifact_bytes );
		$resolved_directory     = self::prepare_directory( $directory );
		/** @var ?string $staged_path */
		$staged_path = null;
		try {
			$staged = TemporaryArchive::stage_exclusive(
				$resolved_directory,
				'ran-branch-',
				static function ( string $path, int $limit ) use ( $acquire, &$staged_path ): void {
					$staged_path = $path;
					$acquire( $path, $limit );
				},
				$maximum_artifact_bytes
			);
		} catch ( Throwable $failure ) {
			$mapped = $failure instanceof TemporaryArchiveException ? self::map_stage_failure( $failure ) : $failure;
			if ( null !== $staged_path && ! TemporaryArchive::is_absent( $staged_path ) ) {
				self::fail_cleanup( 'Rejected archive could not be cleaned safely.', $mapped );
			}
			throw $mapped;
		}

		$path   = $staged['path'];
		$stat   = $staged['stat'];
		$digest = $staged['sha256'];
		try {
			$wp_version = RuntimeVersion::raw_wordpress();
			$inspection = ( new ArchiveValidator() )->validate( $path, $target, $maximum_artifact_bytes, $maximum_expanded_bytes, $wp_version );
			$archive    = new self(
				$path,
				$resolved_ref,
				$stat,
				$digest,
				$inspection['expected_version'],
				$inspection['expanded'],
				$inspection['requires_php'],
				$inspection['theme_template']
			);
			$archive->assert_stat_unchanged();
			return $archive;
		} catch ( Throwable $failure ) {
			if ( ! TemporaryArchive::delete_owned( $path, $stat, 0 === $stat['ino'] ? $digest : null ) ) {
				self::fail_cleanup( 'Rejected archive could not be cleaned safely.', $failure );
			}
			throw $failure;
		}
	}

	/** Return the local archive path in O(1), refusing cleaned or tainted custody. */
	public function get_path(): string {
		$this->assert_usable();
		return $this->path;
	}

	public function get_expected_version(): string {
		return $this->version;
	}

	/** Verify O(1) RegularFileStat identity without re-hashing the archive bytes. */
	public function assert_stat_unchanged(): void {
		$this->assert_usable();
		if ( null === TemporaryArchive::verify_stat( $this->path, $this->identity ) ) {
			$this->tainted = 'identity';
			self::fail_custody( 'identity' );
		}
	}

	/** Verify RegularFileStat identity and full SHA-256 digest before handoff. */
	public function assert_unchanged(): void {
		$this->assert_stat_unchanged();
		try {
			TemporaryArchive::fingerprint( $this->path, $this->identity['size'], $this->digest, $this->identity['size'], $this->identity );
		} catch ( TemporaryArchiveException $failure ) {
			$cause         = 'archive_identity_changed' === $failure->reason() ? 'identity' : 'digest';
			$this->tainted = $cause;
			self::fail_custody( $cause );
		}
	}

	/** Remove the staged archive after verifying custody; idempotent after success. */
	public function cleanup(): void {
		if ( $this->cleaned ) {
			return;
		}
		if ( 0 === $this->identity['ino'] ) {
			$this->assert_unchanged();
		} else {
			$this->assert_stat_unchanged();
		}
		if ( ! TemporaryArchive::delete_owned( $this->path, $this->identity, 0 === $this->identity['ino'] ? $this->digest : null ) ) {
			self::fail_cleanup( 'Cannot safely remove archive.' );
		}
		$this->cleaned = true;
	}

	private function assert_usable(): void {
		if ( $this->cleaned ) {
			self::fail_custody( 'cleaned' );
		}
		if ( null !== $this->tainted ) {
			self::fail_custody( $this->tainted );
		}
	}

	private static function prepare_directory( string $directory ): string {
		clearstatcache( true, $directory );
		if ( ! is_link( $directory ) && ! file_exists( $directory ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the private staging directory; concurrent creation is rechecked via lstat below.
			@mkdir( $directory, 0700, true );
			clearstatcache( true, $directory );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Verify directory type and ownership before best-effort chmod.
		$pre_stat = @lstat( $directory );
		if ( ! is_array( $pre_stat ) || ( $pre_stat['mode'] & 0170000 ) !== 0040000 ) {
			self::fail_prepare( 'Archive directory is unsafe.' );
		}
		if ( function_exists( 'posix_geteuid' ) && posix_geteuid() !== (int) $pre_stat['uid'] ) {
			self::fail_prepare( 'Archive directory ownership is invalid.' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort private permissions; tolerates Windows, ACL, and setgid environments.
		@chmod( $directory, 0700 );
		clearstatcache( true, $directory );
		$resolved = realpath( $directory );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Verify native staging directory writability before exclusive archive creation.
		if ( false === $resolved || is_link( $directory ) || ! is_dir( $resolved ) || ! is_writable( $resolved ) ) {
			self::fail_prepare( 'Archive directory is not writable.' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Re-verify directory identity and ownership after best-effort chmod.
		$post_stat = @lstat( $resolved );
		if ( ! is_array( $post_stat ) || ( $post_stat['mode'] & 0170000 ) !== 0040000
			|| (int) $post_stat['dev'] !== (int) $pre_stat['dev'] || (int) $post_stat['ino'] !== (int) $pre_stat['ino']
			|| ( 0 === (int) $pre_stat['ino'] && ( (int) $post_stat['uid'] !== (int) $pre_stat['uid'] || (int) $post_stat['gid'] !== (int) $pre_stat['gid'] ) )
			|| ( function_exists( 'posix_geteuid' ) && posix_geteuid() !== (int) $post_stat['uid'] ) ) {
			self::fail_prepare( 'Archive directory ownership is invalid.' );
		}
		return $resolved;
	}

	private static function map_stage_failure( TemporaryArchiveException $failure ): BranchFailure {
		return match ( $failure->reason() ) {
			'archive_identity_changed' => new BranchFailure( 'Archive file identity is invalid.', FailureReason::ARCHIVE_CUSTODY_CHANGED, null, 'identity', false, false, $failure ),
			'archive_empty'            => new BranchFailure( 'Archive file is empty.', FailureReason::ZIP_INVALID, null, null, false, false, $failure ),
			'archive_size_exceeded'    => new BranchFailure( 'The archive size is invalid.', FailureReason::COMPRESSED_TOO_LARGE, null, null, false, false, $failure ),
			'read_failed'              => new BranchFailure( 'Cannot fingerprint archive.', FailureReason::ARCHIVE_CUSTODY_CHANGED, null, 'digest', false, false, $failure ),
			'cleanup_failed'           => new BranchFailure( 'Rejected archive could not be cleaned safely.', FailureReason::CLEANUP_ALSO_FAILED, null, null, false, true, $failure ),
			default                    => new BranchFailure( 'Cannot create private archive file.', FailureReason::ARCHIVE_PREPARE_FAILED, null, null, false, false, $failure ),
		};
	}

	private static function fail_custody( string $cause ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal custody message with closed cause; never rendered directly.
		throw new BranchFailure( 'Prepared archive changed before use.', FailureReason::ARCHIVE_CUSTODY_CHANGED, null, $cause );
	}

	private static function fail_prepare( string $message ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal custody diagnostic; never rendered directly.
		throw new BranchFailure( $message, FailureReason::ARCHIVE_PREPARE_FAILED );
	}

	private static function fail_cleanup( string $message, ?Throwable $previous = null ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal custody diagnostic; never rendered directly.
		throw new BranchFailure( $message, FailureReason::CLEANUP_ALSO_FAILED, null, null, false, true, $previous );
	}
}
