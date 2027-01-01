<?php
/**
 * Unit tests for PreparedArchive custody, staging permissions, I/O budgets, and zero-inode fallbacks.
 *
 * Verifies private construction, taint-latched cleanup, exclusive x+b staging, symlink staging
 * refusal, the 2-SHA256 / 0-rescan budget, and RegularFileStat zero-inode fallback semantics.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use ReflectionClass;
use RuntimeException;

final class PreparedArchiveFactsTest extends TestCase {
	private ?TestWorkspace $workspace = null;
	private string $root              = '';
	private string $archives          = '';
	private string $contents          = '';
	private string $source            = '';
	private string $autoload          = '';
	private BranchTarget $target;

	#[Before]
	protected function set_up(): void {
		$this->workspace = TestWorkspace::create( 'ran-branch-prepared-archive-facts' );
		$this->root      = $this->workspace->root();
		$this->archives  = $this->workspace->make_dir( 'archives' );
		$this->contents  = "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3\n*/\n" . str_repeat( 'A', 4096 );
		$this->source    = $this->workspace->make_zip( array( 'repository/demo/demo.php' => $this->contents ), 'source.zip' );
		$this->autoload  = dirname( __DIR__ ) . '/vendor/autoload.php';
		$this->target    = new BranchTarget( 'plugin', 'demo', 'install', 'demo' );
	}

	#[After]
	protected function tear_down(): void {
		$this->workspace?->cleanup();
		$this->workspace = null;
	}

	public function test_exact_target_exposes_version_requires_php_and_theme_template(): void {
		self::assertNotNull( $this->workspace );

		foreach ( array(
			'plugin' => 'custom-main.php',
			'theme'  => 'style.css',
		) as $package_type => $main ) {
			$pkg_zip       = $this->workspace->make_zip(
				array( 'repository/packages/demo/' . $main => 'plugin' === $package_type ? $this->contents : "/*\nTheme Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3\nTemplate: parent-theme\n*/" )
			);
			$exact         = new BranchTarget( $package_type, 'demo', 'install', 'packages/demo', expected_identifier: 'plugin' === $package_type ? 'demo/' . $main : 'demo' );
			$exact_archive = $this->archive_of( $exact, $pkg_zip, $this->archives );

			self::assertSame(
				array( '1.2.3', '1.2.3', '8.3', 'theme' === $package_type ? 'parent-theme' : null ),
				array( $exact_archive->version, $exact_archive->get_expected_version(), $exact_archive->requires_php, $exact_archive->theme_template ),
				$package_type
			);
			$exact_archive->cleanup();
		}
	}

	public function test_maximum_artifact_bytes_validation_and_expanded_ceiling(): void {
		self::assertNotNull( $this->workspace );
		$transport       = $this->workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/* Plugin Name: Demo\nVersion: 1.2.3 */\n" ), 'transport.zip' );
		$transport_bytes = filesize( $transport );
		$compressed      = filesize( $this->source );
		self::assertIsInt( $transport_bytes );
		self::assertGreaterThanOrEqual( 2, $transport_bytes );
		self::assertIsInt( $compressed );
		self::assertGreaterThan( 4 * $compressed, strlen( $this->contents ) );

		$limits = array();
		$bound  = static function ( string $fixture ) use ( &$limits ): Closure {
			return static function ( string $destination, int $maximum_artifact_bytes ) use ( $fixture, &$limits ): void {
				$limits[] = $maximum_artifact_bytes;
				$size     = filesize( $fixture );
				if ( false === $size || $size > $maximum_artifact_bytes || ! copy( $fixture, $destination ) ) {
					throw new RuntimeException( 'Synthetic transport reached its byte ceiling.' );
				}
			};
		};

		$bounded = PreparedArchive::download_and_validate( 'abc123', $bound( $transport ), $this->target, $this->archives, $transport_bytes );
		$bounded->cleanup();

		foreach ( array( 0, -1, intdiv( PHP_INT_MAX, 4 ) + 1 ) as $invalid_limit ) {
			TestWorkspace::assert_throws(
				fn () => PreparedArchive::download_and_validate( 'abc123', $bound( $transport ), $this->target, $this->archives, $invalid_limit ),
				InvalidArgumentException::class,
				'Invalid configured ceiling was admitted.'
			);
		}
		$expanded_err = TestWorkspace::assert_throws(
			fn () => PreparedArchive::download_and_validate( 'abc123', $bound( $this->source ), $this->target, $this->archives, $compressed ),
			BranchFailure::class,
			'Archive exceeding its expanded ceiling was admitted.'
		);
		self::assertSame(
			array( FailureReason::EXPANDED_TOO_LARGE, array( $transport_bytes, $compressed ), array() ),
			array( $expanded_err->reason, $limits, glob( $this->archives . '/*' ) )
		);
	}

	public function test_interface_contract_idempotent_cleanup_clone_isolation_and_taint_latch(): void {
		$archive_type = new ReflectionClass( PreparedArchive::class );
		$constructor  = $archive_type->getConstructor();
		self::assertNotNull( $constructor );
		self::assertTrue( $constructor->isPrivate() );
		self::assertSame( array( PreparedPackageArtifact::class ), $archive_type->getInterfaceNames() );

		$artifact = $this->archive_of( $this->target, $this->source, $this->archives );
		self::assertSame( array( strlen( $this->contents ), 'abc123', '1.2.3' ), array( $artifact->expanded_bytes, $artifact->resolved_ref, $artifact->version ) );

		$clone = clone $artifact;
		$artifact->cleanup();
		$artifact->cleanup();
		self::assertSame( array( 'abc123', '1.2.3' ), array( $artifact->resolved_ref, $artifact->version ) );

		$cleaned_err = TestWorkspace::assert_throws( static fn () => $artifact->get_path(), BranchFailure::class, 'cleaned archive must not expose a usable path' );
		self::assertSame( array( FailureReason::ARCHIVE_CUSTODY_CHANGED, 'cleaned' ), array( $cleaned_err->reason, $cleaned_err->detail ) );

		$clone_err = TestWorkspace::assert_throws( static fn () => $clone->cleanup(), BranchFailure::class, 'cloned owner must not share original cleanup state' );
		self::assertSame( array( FailureReason::ARCHIVE_CUSTODY_CHANGED, 'identity' ), array( $clone_err->reason, $clone_err->detail ) );

		$tampered = $this->archive_of( $this->target, $this->source, $this->archives );
		$path     = $tampered->get_path();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tamper with staged archive bytes.
		file_put_contents( $path, 'changed' );

		$stat_err = TestWorkspace::assert_throws( static fn () => $tampered->assert_stat_unchanged(), BranchFailure::class, 'tampered archive must fail assert_stat_unchanged()' );
		self::assertSame( array( FailureReason::ARCHIVE_CUSTODY_CHANGED, 'identity' ), array( $stat_err->reason, $stat_err->detail ) );

		$tainted_path_err = TestWorkspace::assert_throws( static fn () => $tampered->get_path(), BranchFailure::class, 'tainted archive must refuse get_path()' );
		self::assertSame( array( FailureReason::ARCHIVE_CUSTODY_CHANGED, 'identity' ), array( $tainted_path_err->reason, $tainted_path_err->detail ) );

		$tainted_clean_err = TestWorkspace::assert_throws( static fn () => $tampered->cleanup(), BranchFailure::class, 'tainted archive must not be silently removed by cleanup' );
		self::assertSame( array( FailureReason::ARCHIVE_CUSTODY_CHANGED, true ), array( $tainted_clean_err->reason, is_file( $path ) ) );
	}

	public function test_best_effort_permissions_tolerate_failed_chmod_while_catching_mode_drift(): void {
		self::assertNotNull( $this->workspace );
		$best_effort_dir = $this->workspace->make_dir( 'best-effort-perms' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Ensure non-0700 mask.
		chmod( $best_effort_dir, 0755 );

		$output = $this->run_child(
			<<<'PHP'
namespace RAN\UpdaterSupport\V1 {
	function chmod( string $filename, int $permissions ): bool {
		unset( $filename, $permissions );
		return false;
	}
}
namespace RAN\WPBranchUpdater\V1\Archive {
	function chmod( string $filename, int $permissions ): bool {
		unset( $filename, $permissions );
		return false;
	}
}
namespace {
	require $argv[1];
	$dir    = $argv[2];
	$source = $argv[3];
	$target = new \RAN\WPBranchUpdater\V1\Runtime\BranchTarget( 'plugin', 'demo', 'install', 'demo' );
	$archive = \RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate(
		'abc123',
		static function ( string $dest, int $max ) use ( $source ): void {
			unset( $max );
			copy( $source, $dest );
		},
		$target,
		$dir
	);
	$archive->assert_stat_unchanged();
	$archive->assert_unchanged();
	$staged = $archive->get_path();
	\chmod( $staged, 0600 );
	$drift = null;
	try {
		$archive->assert_stat_unchanged();
	} catch ( \RAN\WPBranchUpdater\V1\Runtime\BranchFailure $e ) {
		$drift = $e;
	}
	\unlink( $staged );
	if ( ! $drift instanceof \RAN\WPBranchUpdater\V1\Runtime\BranchFailure
		|| \RAN\WPBranchUpdater\V1\Runtime\FailureReason::ARCHIVE_CUSTODY_CHANGED !== $drift->reason
		|| 'identity' !== $drift->detail ) {
		fwrite( STDERR, 'Post-creation mode drift was not caught under best-effort custody' );
		exit( 1 );
	}
	echo 'OK';
}
PHP,
			$this->autoload,
			$best_effort_dir,
			$this->source
		);
		self::assertSame( array( 'OK', array() ), array( $output, glob( $best_effort_dir . '/*' ) ) );
	}

	public function test_symlink_staging_dir_and_exclusive_creation_collision_fail_closed(): void {
		self::assertNotNull( $this->workspace );
		$symlink_target = $this->workspace->make_dir( 'real-dir' );
		symlink( $symlink_target, $this->root . '/symlink-dir' );

		$symlink_err = TestWorkspace::assert_throws(
			fn () => $this->archive_of( $this->target, $this->source, $this->root . '/symlink-dir' ),
			BranchFailure::class,
			'symlink staging directory fails closed'
		);
		self::assertSame( FailureReason::ARCHIVE_PREPARE_FAILED, $symlink_err->reason );

		$collision_dir  = $this->workspace->make_dir( 'exclusive-collision' );
		$collision_file = $this->workspace->write_file( 'exclusive-collision/ran-branch-' . str_repeat( '00', 16 ), 'sentinel' );
		$collision_out  = $this->run_child(
			<<<'PHP'
namespace RAN\UpdaterSupport\V1 {
	function random_bytes( int $length ): string {
		return str_repeat( "\0", $length );
	}
}
namespace {
	require $argv[1];
	$acquired = false;
	$target   = new \RAN\WPBranchUpdater\V1\Runtime\BranchTarget( 'plugin', 'demo', 'install', 'demo' );
	$error    = null;
	try {
		\RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate(
			'abc123',
			static function () use ( &$acquired ): void {
				$acquired = true;
			},
			$target,
			$argv[2]
		);
	} catch ( \RAN\WPBranchUpdater\V1\Runtime\BranchFailure $e ) {
		$error = $e;
	}
	if ( ! $error instanceof \RAN\WPBranchUpdater\V1\Runtime\BranchFailure
		|| \RAN\WPBranchUpdater\V1\Runtime\FailureReason::ARCHIVE_PREPARE_FAILED !== $error->reason
		|| $acquired ) {
		fwrite( STDERR, 'Exclusive creation collision did not fail closed' );
		exit( 1 );
	}
	echo 'OK';
}
PHP,
			$this->autoload,
			$collision_dir
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Confirm sentinel untouched.
		self::assertSame( array( 'OK', 'sentinel' ), array( $collision_out, file_get_contents( $collision_file ) ) );
	}

	public function test_posix_deploy_uses_two_hashes_zero_executor_zip_checks_and_catches_in_place_digest_tamper(): void {
		self::assertNotNull( $this->workspace );
		$theme_source = $this->workspace->make_zip( array( 'repository/demo/style.css' => "/*\nTheme Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3\n*/\n" ), 'theme-source.zip' );
		$io_dir       = $this->workspace->make_dir( 'io-proof' );

		$io_proof_out = $this->run_child(
			<<<'PHP'
namespace RAN\UpdaterSupport\V1 {
	function hash_init( string $algo, int $flags = 0, string $key = '', array $options = array() ): \HashContext {
		if ( 'sha256' === $algo ) {
			$GLOBALS['ran_hash_calls'] = (int) ( $GLOBALS['ran_hash_calls'] ?? 0 ) + 1;
		}
		return \hash_init( $algo, $flags, $key, $options );
	}
}
namespace RAN\WPBranchUpdater\V1\WordPress {
	function class_exists( string $class, bool $autoload = true ): bool {
		if ( \ZipArchive::class === $class ) {
			$GLOBALS['ran_executor_zip_checks'] = (int) ( $GLOBALS['ran_executor_zip_checks'] ?? 0 ) + 1;
		}
		return \class_exists( $class, $autoload );
	}
}
namespace {
	require $argv[1];
	require_once dirname( $argv[1], 2 ) . '/tests/Support/wordpress-function-stubs.php';
	define( 'WP_PLUGIN_DIR', sys_get_temp_dir() );

	$dir = $argv[2];
	\RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState::reset( theme_root: sys_get_temp_dir() );
	foreach ( array(
		'plugin' => array( $argv[3], 'demo/demo.php' ),
		'theme'  => array( $argv[4], 'demo' ),
	) as $pkg_type => [$fixture, $installed_id] ) {
		$GLOBALS['ran_hash_calls']          = 0;
		$GLOBALS['ran_executor_zip_checks'] = 0;
		$target   = new \RAN\WPBranchUpdater\V1\Runtime\BranchTarget( $pkg_type, 'demo', 'update', 'demo', $installed_id );
		$executor = new \RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path, ?object $offer ) use ( $installed_id ): mixed {
				if ( '8.3' !== ( $offer->requires_php ?? null ) ) {
					throw new \RuntimeException( 'Offer missing pre-parsed requires_php.' );
				}
				$reply = \RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, null, array( 'type' => $type, 'action' => $action, $type => $installed_id ) );
				if ( $reply !== $archive_path ) {
					throw new \RuntimeException( 'upgrader_pre_download did not approve archive.' );
				}
				\RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState::do_action( 'upgrader_process_complete', new \stdClass(), array( 'type' => $type, 'action' => $action, $type => $installed_id ) );
				return true;
			}
		);
		$host   = new \RAN\WPBranchUpdater\V1\Tests\Support\ConfigurableBranchHost(
			static fn (): \RAN\WPBranchUpdater\V1\Archive\PreparedArchive => \RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate(
				'abc123',
				static function ( string $dest, int $max ) use ( $fixture ): void {
					unset( $max );
					copy( $fixture, $dest );
				},
				$target,
				$dir
			),
			read_target: static fn ( string $phase ): array => array(
				'identifier' => $installed_id,
				'version'    => 'installed' === $phase ? '1.2.3' : '1.0.0',
				'active'     => false,
			),
		);
		$runner  = new \RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner(
			$executor,
			$dir . '/.maintenance-absent',
			static fn (): string => $dir . '/absent-target'
		);
		$outcome = $runner->run( $target, $host );
		if ( \RAN\WPBranchUpdater\V1\Runtime\Outcome::DEPLOYED !== $outcome || 2 !== $GLOBALS['ran_hash_calls'] || 0 !== $GLOBALS['ran_executor_zip_checks'] ) {
			fwrite( STDERR, sprintf( '%s deploy used %d hash_file calls (expected 2) and %d executor ZipArchive checks (expected 0), outcome=%s', $pkg_type, $GLOBALS['ran_hash_calls'], $GLOBALS['ran_executor_zip_checks'], $outcome instanceof \RAN\WPBranchUpdater\V1\Runtime\Outcome ? $outcome->value : $outcome ) );
			exit( 1 );
		}
	}

	if ( microtime( true ) - floor( microtime( true ) ) > 0.85 ) {
		usleep( 160000 );
	}
	$tamper_target = new \RAN\WPBranchUpdater\V1\Runtime\BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php' );
	$tamper_art    = \RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate(
		'abc123',
		static function ( string $dest, int $max ) use ( $argv ): void {
			unset( $max );
			copy( $argv[3], $dest );
		},
		$tamper_target,
		$dir
	);
	$tamper_path = $tamper_art->get_path();
	$tamper_exec = new \RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path ): mixed {
			file_put_contents( $archive_path, str_repeat( 'X', (int) filesize( $archive_path ) ) );
			return \RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, null, array( 'type' => $type, 'action' => $action, 'plugin' => 'demo/demo.php' ) );
		}
	);
	$tamper_result = $tamper_exec->update_plugin( $tamper_art, 'demo', 'demo', 'demo/demo.php' );
	\unlink( $tamper_path );
	if ( \RAN\WPBranchUpdater\V1\Runtime\FailureReason::CORE_INVALID_REQUEST !== $tamper_result->get_failure()
		|| 'archive_changed_digest' !== $tamper_result->get_detail() ) {
		fwrite( STDERR, 'In-place digest tamper was not caught at upgrader_pre_download' );
		exit( 1 );
	}
	echo 'OK';
}
PHP,
			$this->autoload,
			$io_dir,
			$this->source,
			$theme_source
		);
		self::assertSame( array( 'OK', array() ), array( $io_proof_out, glob( $io_dir . '/*' ) ) );
	}

	public function test_zero_inode_custody_and_fallback_cleanup_semantics(): void {
		self::assertNotNull( $this->workspace );
		$zero_ino_dir = $this->workspace->make_dir( 'zero-inode' );

		$zero_ino_out = $this->run_child(
			<<<'PHP'
namespace RAN\UpdaterSupport\V1 {
	function lstat( string $filename ): array|false {
		$stat = \lstat( $filename );
		if ( is_array( $stat ) ) {
			$stat['ino'] = 0;
			$stat[1]     = 0;
		}
		return $stat;
	}
	function fstat( $stream ): array|false {
		$stat = \fstat( $stream );
		if ( is_array( $stat ) ) {
			$stat['ino'] = 0;
			$stat[1]     = 0;
		}
		return $stat;
	}
}
namespace RAN\WPBranchUpdater\V1\Archive {
	function lstat( string $filename ): array|false {
		$stat = \lstat( $filename );
		if ( is_array( $stat ) ) {
			$stat['ino'] = 0;
			$stat[1]     = 0;
		}
		return $stat;
	}
	function fstat( $stream ): array|false {
		$stat = \fstat( $stream );
		if ( is_array( $stat ) ) {
			$stat['ino'] = 0;
			$stat[1]     = 0;
		}
		return $stat;
	}
}
namespace {
	require $argv[1];
	$dir    = $argv[2];
	$source = $argv[3];
	$target = new \RAN\WPBranchUpdater\V1\Runtime\BranchTarget( 'plugin', 'demo', 'install', 'demo' );
	$copy   = static fn( string $from ): \Closure => static function ( string $dest, int $max ) use ( $from ): void {
		unset( $max );
		copy( $from, $dest );
	};

	$archive = \RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate( 'abc123', $copy( $source ), $target, $dir );
	$archive->assert_unchanged();
	$archive->cleanup();
	if ( array() !== ( glob( $dir . '/ran-branch-*' ) ?: array() ) ) {
		fwrite( STDERR, 'Zero-inode cleanup left staged files' );
		exit( 1 );
	}

	$drifted = \RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate( 'abc123', $copy( $source ), $target, $dir );
	$dpath   = $drifted->get_path();
	touch( $dpath, time() - 30 );
	$err = null;
	try {
		$drifted->cleanup();
	} catch ( \RAN\WPBranchUpdater\V1\Runtime\BranchFailure $e ) {
		$err = $e;
	}
	$kept = is_file( $dpath );
	if ( $kept ) {
		\unlink( $dpath );
	}
	if ( ! $err instanceof \RAN\WPBranchUpdater\V1\Runtime\BranchFailure
		|| \RAN\WPBranchUpdater\V1\Runtime\FailureReason::ARCHIVE_CUSTODY_CHANGED !== $err->reason
		|| 'identity' !== $err->detail
		|| ! $kept ) {
		fwrite( STDERR, 'Zero-inode mtime drift was not preserved on cleanup' );
		exit( 1 );
	}

	$bad_zip = $dir . '/bad.zip';
	file_put_contents( $bad_zip, 'not a zip' );
	$val_err = null;
	try {
		\RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate( 'abc123', $copy( $bad_zip ), $target, $dir );
	} catch ( \RAN\WPBranchUpdater\V1\Runtime\BranchFailure $e ) {
		$val_err = $e;
	}
	\unlink( $bad_zip );
	if ( ! $val_err instanceof \RAN\WPBranchUpdater\V1\Runtime\BranchFailure
		|| \RAN\WPBranchUpdater\V1\Runtime\FailureReason::ZIP_INVALID !== $val_err->reason
		|| array() !== ( glob( $dir . '/ran-branch-*' ) ?: array() ) ) {
		fwrite( STDERR, 'Zero-inode validation failure did not clean up cleanly' );
		exit( 1 );
	}

	$replaced_path = '';
	$replace_err   = null;
	try {
		\RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate(
			'abc123',
			static function ( string $dest, int $max ) use ( $source, &$replaced_path ): void {
				unset( $max );
				$replaced_path = $dest;
				\unlink( $dest );
				copy( $source, $dest );
			},
			$target,
			$dir
		);
	} catch ( \Throwable $e ) {
		$replace_err = $e;
	}
	$replaced_kept = '' !== $replaced_path && is_file( $replaced_path );
	if ( $replaced_kept ) {
		\unlink( $replaced_path );
	}
	$replace_found = null !== $replace_err ? \RAN\WPBranchUpdater\V1\Runtime\BranchFailure::find( $replace_err ) : null;
	if ( ! $replace_found instanceof \RAN\WPBranchUpdater\V1\Runtime\BranchFailure
		|| \RAN\WPBranchUpdater\V1\Runtime\FailureReason::ARCHIVE_CUSTODY_CHANGED !== $replace_found->reason
		|| 'identity' !== $replace_found->detail
		|| ! $replaced_kept ) {
		fwrite( STDERR, 'Zero-inode replacement during acquire was not rejected or was unlinked' );
		exit( 1 );
	}

	$empty_err = null;
	try {
		\RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate(
			'abc123',
			static function ( string $dest, int $max ): void {
				unset( $dest, $max );
			},
			$target,
			$dir
		);
	} catch ( \Throwable $e ) {
		$empty_err = $e;
	}
	if ( ! $empty_err instanceof \RAN\WPBranchUpdater\V1\Runtime\BranchFailure
		|| \RAN\WPBranchUpdater\V1\Runtime\FailureReason::ZIP_INVALID !== $empty_err->reason
		|| $empty_err->cleanup_failed
		|| array() !== ( glob( $dir . '/ran-branch-*' ) ?: array() ) ) {
		fwrite( STDERR, 'Zero-inode empty download did not throw ZIP_INVALID or did not clean up cleanly' );
		exit( 1 );
	}

	$partial_err = null;
	try {
		\RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate(
			'abc123',
			static function ( string $dest, int $max ): void {
				unset( $max );
				file_put_contents( $dest, 'partial-bytes' );
				throw new \RuntimeException( 'partial network failure' );
			},
			$target,
			$dir
		);
	} catch ( \Throwable $e ) {
		$partial_err = $e;
	}
	if ( ! $partial_err instanceof \RuntimeException
		|| $partial_err instanceof \RAN\WPBranchUpdater\V1\Runtime\BranchFailure
		|| 'partial network failure' !== $partial_err->getMessage()
		|| array() !== ( glob( $dir . '/ran-branch-*' ) ?: array() ) ) {
		fwrite( STDERR, 'Zero-inode partial write failure did not unlink cleanly without CLEANUP_ALSO_FAILED' );
		exit( 1 );
	}
	echo 'OK';
}
PHP,
			$this->autoload,
			$zero_ino_dir,
			$this->source
		);
		self::assertSame( array( 'OK', array() ), array( $zero_ino_out, glob( $zero_ino_dir . '/*' ) ) );
	}

	private function archive_of( BranchTarget $target, string $fixture, string $dir, int $limit = PreparedArchive::DEFAULT_MAXIMUM_ARTIFACT_BYTES ): PreparedArchive {
		return PreparedArchive::download_and_validate(
			'abc123',
			static function ( string $destination, int $maximum_artifact_bytes ) use ( $fixture ): void {
				$size = filesize( $fixture );
				if ( false === $size || $size < 1 || $size > $maximum_artifact_bytes || ! copy( $fixture, $destination ) ) {
					throw new RuntimeException( 'Cannot acquire prepared archive fixture.' );
				}
			},
			$target,
			$dir,
			$limit
		);
	}

	private function run_child( string $code, string ...$arguments ): string {
		$result = TestWorkspace::run_php_child( array_values( array_merge( array( '-r', $code, '--' ), $arguments ) ) );
		self::assertSame( 0, $result['exit_code'], 'isolated staging proof failed: ' . trim( $result['stderr'] . "\n" . $result['stdout'] ) );
		return $result['stdout'];
	}
}
