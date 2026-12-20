<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Archive;

use InvalidArgumentException;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\RegularFileStat;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use Throwable;

/**
 * Exact-byte local archive custody from provider download through WordPress handoff.
 *
 * Uses best-effort 0700/0600 permissions, exclusive creation, O(1) RegularFileStat checks,
 * and at most two SHA-256 passes on POSIX (plus a fallback hash during zero-inode cleanup).
 *
 * @phpstan-type FileStat array{dev:int,ino:int,mode:int,nlink:int,uid:int,gid:int,size:int,mtime:int,ctime:int}
 * @phpstan-type FileIdentity array{dev:int,ino:int,size:int,mode:int,nlink:int,uid?:int,gid?:int,mtime?:int,ctime?:int}
 */
final class PreparedArchive implements PreparedPackageArtifact {
	public const DEFAULT_MAXIMUM_ARTIFACT_BYTES = 52428800;

	private bool $cleaned    = false;
	private ?string $tainted = null;

	/** @param FileIdentity $identity */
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
		try {
			$path = $resolved_directory . DIRECTORY_SEPARATOR . 'ran-branch-' . bin2hex( random_bytes( 16 ) );
		} catch ( Throwable $failure ) {
			self::fail_prepare( 'Cannot create private archive file.', $failure );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusively create the private archive file without tempnam fallback.
		$handle = @fopen( $path, 'x+b' );
		if ( false === $handle ) {
			self::fail_prepare( 'Cannot create private archive file.' );
		}
		$handle_open  = true;
		$created      = null;
		$owned        = null;
		$owned_digest = null;
		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort private permissions; tolerates Windows, ACL, and setgid environments.
			@chmod( $path, 0600 );
			$fstat   = fstat( $handle );
			$created = RegularFileStat::read( $path );
			if ( ! is_array( $fstat ) || null === $created || 0 !== $created['size'] || ! self::same_handle_stat( $fstat, $created ) ) {
				$created = null;
				self::fail_prepare( 'Private archive identity is invalid.' );
			}
			$owned = $created;
			$acquire( $path, $maximum_artifact_bytes );
			$after_fstat = fstat( $handle );
			$written     = RegularFileStat::read( $path );
			if ( ! is_array( $after_fstat ) || null === $written
				|| ! self::same_handle_stat( $after_fstat, $written )
				|| $written['dev'] !== $created['dev'] || $written['ino'] !== $created['ino']
				|| ( 0 === $created['ino'] && ( $written['uid'] !== $created['uid'] || $written['gid'] !== $created['gid'] ) ) ) {
				throw new BranchFailure( 'Archive file identity is invalid.', FailureReason::ARCHIVE_CUSTODY_CHANGED, null, 'identity' );
			}
			$owned = $written;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the verified descriptor after post-acquire descriptor-to-path identity is established.
			$closed      = fclose( $handle );
			$handle_open = false;
			if ( ! $closed ) {
				self::fail_prepare( 'Cannot create private archive file.' );
			}
			if ( $written['size'] < 1 ) {
				throw new BranchFailure( 'Archive file is empty.', FailureReason::ZIP_INVALID );
			}
			if ( $written['size'] > $maximum_artifact_bytes ) {
				throw new BranchFailure( 'The archive size is invalid.', FailureReason::COMPRESSED_TOO_LARGE );
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrent removal or read failure during initial fingerprinting fails closed cleanly.
			$digest = @hash_file( 'sha256', $path );
			if ( ! is_string( $digest ) || RegularFileStat::read( $path ) !== $written ) {
				throw new BranchFailure( 'Cannot fingerprint archive.', FailureReason::ARCHIVE_CUSTODY_CHANGED, null, 'digest' );
			}
			$owned_digest = $digest;
			$wp_version   = function_exists( 'wp_get_wp_version' ) ? wp_get_wp_version() : ( is_string( $GLOBALS['wp_version'] ?? null ) ? $GLOBALS['wp_version'] : '' );
			$inspection   = ( new ArchiveValidator() )->validate( $path, $target, $maximum_artifact_bytes, $maximum_expanded_bytes, $wp_version );
			$archive      = new self(
				$path,
				$resolved_ref,
				self::identity_from_stat( $written ),
				$digest,
				$inspection['expected_version'],
				$inspection['expanded'],
				$inspection['requires_php'],
				$inspection['theme_template']
			);
			$archive->assert_stat_unchanged();
			return $archive;
		} catch ( Throwable $failure ) {
			if ( $handle_open ) {
				if ( null !== $created ) {
					$catch_fstat = fstat( $handle );
					$current     = RegularFileStat::read( $path );
					if ( is_array( $catch_fstat ) && null !== $current
						&& self::same_handle_stat( $catch_fstat, $current )
						&& $current['dev'] === $created['dev'] && $current['ino'] === $created['ino'] ) {
						$owned = $current;
					}
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the exclusively created descriptor before identity-checked cleanup.
				fclose( $handle );
			}
			if ( null !== $owned ) {
				self::cleanup_matching_file( $path, $owned, $owned_digest, $failure );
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
		$stat = RegularFileStat::read( $this->path );
		if ( null === $stat || 1 !== $stat['nlink'] || self::identity_from_stat( $stat ) !== $this->identity ) {
			$this->tainted = 'identity';
			self::fail_custody( 'identity' );
		}
	}

	/** Verify RegularFileStat identity and full SHA-256 digest before handoff. */
	public function assert_unchanged(): void {
		$this->assert_stat_unchanged();
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrent removal or read failure during custody fingerprinting fails closed as a digest mismatch.
		$current_digest = @hash_file( 'sha256', $this->path );
		if ( ! is_string( $current_digest ) || ! hash_equals( $this->digest, $current_digest ) ) {
			$this->tainted = 'digest';
			self::fail_custody( 'digest' );
		}
		if ( 0 === $this->identity['ino'] ) {
			$this->assert_stat_unchanged();
		}
	}

	/** Remove the staged archive after verifying custody; idempotent after success. */
	public function cleanup(): void {
		if ( $this->cleaned ) {
			return;
		}
		0 === $this->identity['ino'] ? $this->assert_unchanged() : $this->assert_stat_unchanged();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only the archive after verifying exact custody.
		if ( ! unlink( $this->path ) ) {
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

	/** @param FileStat $owned */
	private static function cleanup_matching_file( string $path, array $owned, ?string $digest, Throwable $cause ): void {
		$current = RegularFileStat::read( $path );
		if ( null !== $current && self::owns_file( $path, $current, $owned, $digest ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only the rejected archive whose verified identity still matches.
			if ( ! unlink( $path ) ) {
				self::fail_cleanup( 'Rejected archive could not be cleaned safely.', $cause );
			}
			return;
		}
		if ( null === $current && ! file_exists( $path ) && ! is_link( $path ) ) {
			return;
		}
		self::fail_cleanup( 'Rejected archive replacement could not be cleaned safely.', $cause );
	}

	/**
	 * @param FileStat $current
	 * @param FileStat $owned
	 */
	private static function owns_file( string $path, array $current, array $owned, ?string $digest ): bool {
		if ( 1 !== $current['nlink'] || $current['dev'] !== $owned['dev'] || $current['ino'] !== $owned['ino'] ) {
			return false;
		}
		if ( 0 !== $owned['ino'] ) {
			return true;
		}
		if ( $current !== $owned ) {
			return false;
		}
		if ( null === $digest ) {
			return true;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrent removal or read failure during zero-inode cleanup verification fails closed.
		$current_digest = @hash_file( 'sha256', $path );
		return is_string( $current_digest ) && hash_equals( $digest, $current_digest ) && RegularFileStat::read( $path ) === $current;
	}

	/**
	 * @param array<int|string,int> $fstat
	 * @param FileStat              $stat
	 */
	private static function same_handle_stat( array $fstat, array $stat ): bool {
		return ( $fstat['mode'] & 0170000 ) === 0100000
			&& 1 === $stat['nlink']
			&& $fstat['dev'] === $stat['dev']
			&& $fstat['ino'] === $stat['ino']
			&& $fstat['nlink'] === $stat['nlink']
			&& $fstat['size'] === $stat['size']
			&& ( 0 !== $stat['ino'] || ( $fstat['uid'] === $stat['uid'] && $fstat['gid'] === $stat['gid'] && $fstat['mtime'] === $stat['mtime'] ) );
	}

	/**
	 * @param FileStat $stat
	 * @return FileIdentity
	 */
	private static function identity_from_stat( array $stat ): array {
		$identity = array(
			'dev'   => $stat['dev'],
			'ino'   => $stat['ino'],
			'size'  => $stat['size'],
			'mode'  => $stat['mode'],
			'nlink' => $stat['nlink'],
		);
		if ( 0 === $stat['ino'] ) {
			$identity['uid']   = $stat['uid'];
			$identity['gid']   = $stat['gid'];
			$identity['mtime'] = $stat['mtime'];
			$identity['ctime'] = $stat['ctime'];
		}
		return $identity;
	}

	private static function fail_custody( string $cause ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal custody message with closed cause; never rendered directly.
		throw new BranchFailure( 'Prepared archive changed before use.', FailureReason::ARCHIVE_CUSTODY_CHANGED, null, $cause );
	}

	private static function fail_prepare( string $message, ?Throwable $previous = null ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal custody diagnostic; never rendered directly.
		throw new BranchFailure( $message, FailureReason::ARCHIVE_PREPARE_FAILED, null, null, false, false, $previous );
	}

	private static function fail_cleanup( string $message, ?Throwable $previous = null ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal custody diagnostic; never rendered directly.
		throw new BranchFailure( $message, FailureReason::CLEANUP_ALSO_FAILED, null, null, false, true, $previous );
	}
}
