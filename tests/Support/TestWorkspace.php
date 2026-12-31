<?php
/**
 * Isolated temporary workspace, ZIP fixture, subprocess, and assertion helpers for CLI proofs.
 *
 * Every method follows a strict one-way boundary: values in, results out, with automatic
 * workspace cleanup on destruction and no by-reference caller mutations or global writes.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests\Support;

use Closure;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;
use ZipArchive;

/**
 * Isolated temporary workspace with ZIP packing, polyglot bytes, PHP child-process runner, and assertions.
 */
final class TestWorkspace {
	private int $zip_sequence = 0;

	private function __construct( private readonly string $root ) {}

	/**
	 * Create a unique private temporary workspace directory.
	 */
	public static function create( string $prefix, ?string $base_directory = null ): self {
		if ( null === $base_directory ) {
			$tmp            = realpath( sys_get_temp_dir() );
			$base_directory = is_string( $tmp ) ? $tmp : sys_get_temp_dir();
		}
		$root = rtrim( $base_directory, '/\\' ) . '/' . $prefix . '-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated CLI test workspace directory.
		if ( ! mkdir( $root, 0700, true ) ) {
			throw new RuntimeException( 'FAIL: Cannot create isolated test workspace directory.' );
		}
		return new self( $root );
	}

	public function __destruct() {
		$this->cleanup();
	}

	public function root(): string {
		return $this->root;
	}

	public function path( string $relative = '' ): string {
		if ( '' === $relative ) {
			return $this->root;
		}
		return $this->root . '/' . ltrim( $relative, '/' );
	}

	/**
	 * Ensure a subdirectory exists under the workspace root and return its path.
	 */
	public function make_dir( string $relative = '' ): string {
		$directory = $this->path( $relative );
		if ( ! is_dir( $directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated subdirectory inside CLI test workspace.
			if ( ! mkdir( $directory, 0700, true ) ) {
				throw new RuntimeException( 'FAIL: Cannot create workspace subdirectory.' );
			}
		}
		return $directory;
	}

	/**
	 * Write a file under the workspace root, creating parent directories if needed, and return its path.
	 */
	public function write_file( string $relative, string $contents ): string {
		$target = $this->path( $relative );
		$parent = dirname( $target );
		if ( ! is_dir( $parent ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create parent directory for workspace fixture file.
			if ( ! mkdir( $parent, 0700, true ) ) {
				throw new RuntimeException( 'FAIL: Cannot create parent directory for workspace file.' );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated CLI fixture bytes.
		if ( false === file_put_contents( $target, $contents ) ) {
			throw new RuntimeException( 'FAIL: Cannot write workspace fixture file.' );
		}
		return $target;
	}

	/**
	 * Create a ZIP archive under the workspace and return its path.
	 *
	 * Pass null as an entry value to add an empty directory; pass a string to add file bytes.
	 *
	 * @param array<int|string,string|null>    $entries
	 * @param (Closure(ZipArchive): void)|null $configure
	 */
	public function make_zip( array $entries, ?string $filename = null, ?Closure $configure = null ): string {
		$name = $filename ?? sprintf( 'fixture-%03d.zip', ++$this->zip_sequence );
		return self::write_zip( $this->path( $name ), $entries, $configure );
	}

	/**
	 * Write a ZIP archive to an exact path and return that path.
	 *
	 * @param array<int|string,string|null>    $entries
	 * @param (Closure(ZipArchive): void)|null $configure
	 */
	public static function write_zip( string $archive_path, array $entries, ?Closure $configure = null ): string {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( 'FAIL: Cannot create fixture ZIP archive.' );
		}
		foreach ( $entries as $entry => $contents ) {
			$added = null === $contents
				? $zip->addEmptyDir( (string) $entry )
				: $zip->addFromString( (string) $entry, $contents );
			if ( ! $added ) {
				$zip->close();
				throw new RuntimeException( 'FAIL: Cannot add entry to fixture ZIP archive.' );
			}
		}
		if ( null !== $configure ) {
			$configure( $zip );
		}
		$zip->close();
		return $archive_path;
	}

	/**
	 * Build raw bytes for a single-entry two-view ZIP whose local and central filenames diverge.
	 */
	public static function polyglot_zip_bytes( string $local_name, string $central_name, string $payload ): string {
		$crc  = crc32( $payload );
		$len  = strlen( $payload );
		$lfh  = pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $len, $len, strlen( $local_name ), 0 ) . $local_name . $payload;
		$cdh  = pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 0x0314, 20, 0, 0, 0, 0, $crc, $len, $len, strlen( $central_name ), 0, 0, 0, 0, 0100644 << 16, 0 ) . $central_name;
		$eocd = pack( 'VvvvvVVv', 0x06054b50, 0, 0, 1, 1, strlen( $cdh ), strlen( $lfh ), 0 );
		return $lfh . $cdh . $eocd;
	}

	/**
	 * Create a two-view polyglot ZIP archive under the workspace and return its path.
	 */
	public function make_polyglot_zip( string $local_name, string $central_name, string $payload, ?string $filename = null ): string {
		$name = $filename ?? sprintf( 'polyglot-%03d.zip', ++$this->zip_sequence );
		return $this->write_file( $name, self::polyglot_zip_bytes( $local_name, $central_name, $payload ) );
	}

	/**
	 * Run a child PHP CLI process to completion and return its exit code, stdout, and stderr.
	 *
	 * @param list<string> $arguments Arguments passed after PHP_BINARY.
	 * @return array{exit_code:int,stdout:string,stderr:string}
	 */
	public static function run_php_child( array $arguments ): array {
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolated CLI proofs spawn a fresh PHP child process and observe its exit status and output streams.
		$process = proc_open( array_values( array_merge( array( PHP_BINARY ), $arguments ) ), $descriptors, $pipes );
		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'FAIL: Cannot start child PHP process.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close unused child stdin pipe.
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdout pipe.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stderr pipe.
		fclose( $pipes[2] );
		return array(
			'exit_code' => proc_close( $process ),
			'stdout'    => is_string( $stdout ) ? trim( $stdout ) : '',
			'stderr'    => is_string( $stderr ) ? trim( $stderr ) : '',
		);
	}

	/**
	 * Assert that a CLI test condition holds, throwing RuntimeException with the failing context otherwise.
	 *
	 * @throws RuntimeException When $condition is false.
	 */
	public static function assert_that( bool $condition, string $message ): void {
		if ( ! $condition ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML; preserve the failing fixture detail.
			throw new RuntimeException( 'FAIL: ' . $message );
		}
	}

	/**
	 * Assert that invoking $operation throws an instance of $exception_class and return the caught throwable.
	 *
	 * @template T of Throwable
	 * @param callable(): mixed $operation
	 * @param class-string<T>   $exception_class
	 * @return T
	 * @throws RuntimeException When $operation returns normally or throws a different type.
	 */
	public static function assert_throws( callable $operation, string $exception_class, string $message ): Throwable {
		try {
			$operation();
		} catch ( Throwable $caught ) {
			if ( $caught instanceof $exception_class ) {
				return $caught;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML; preserve the failing fixture detail.
			throw new RuntimeException( 'FAIL: ' . $message . ' (caught ' . $caught::class . ': ' . $caught->getMessage() . ')', 0, $caught );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML; preserve the failing fixture detail.
		throw new RuntimeException( 'FAIL: ' . $message );
	}

	/**
	 * Remove the workspace directory tree idempotently.
	 */
	public function cleanup(): void {
		self::remove_tree( $this->root );
	}

	/**
	 * Recursively delete a disposable directory tree without following symlinks.
	 */
	public static function remove_tree( string $directory ): void {
		if ( ! is_dir( $directory ) || is_link( $directory ) ) {
			return;
		}
		$entries = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $entries as $entry ) {
			if ( ! $entry instanceof SplFileInfo ) {
				continue;
			}
			if ( $entry->isLink() || ! $entry->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated CLI fixture file or symlink.
				unlink( $entry->getPathname() );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated CLI fixture subdirectory.
				rmdir( $entry->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated CLI fixture root directory.
		rmdir( $directory );
	}
}
