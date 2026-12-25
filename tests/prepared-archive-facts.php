<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';

use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;

$assert = static function ( bool $actual, string $message ): void {
	if ( ! $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML; preserve the actual failing fixture detail.
		throw new RuntimeException( 'FAIL: ' . $message );
	}
};

$tmp  = realpath( sys_get_temp_dir() );
$root = ( is_string( $tmp ) ? $tmp : sys_get_temp_dir() ) . '/ran-branch-prepared-archive-facts-' . bin2hex( random_bytes( 4 ) );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Standalone CLI proof creates or cleans only its isolated local fixture files with native filesystem semantics.
if ( ! mkdir( $root . '/archives', 0700, true ) ) {
	throw new RuntimeException( 'Cannot create prepared archive fixture directory.' );
}

$contents = "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3\n*/\n" . str_repeat( 'A', 4096 );
$source   = $root . '/source.zip';
$zip      = new ZipArchive();
if ( true !== $zip->open( $source, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
	throw new RuntimeException( 'Cannot create prepared archive fixture ZIP.' );
}
$zip->addFromString( 'repository/demo/demo.php', $contents );
$zip->close();

$target     = new BranchTarget( 'plugin', 'demo', 'install', 'demo' );
$copy_from  = static function ( string $fixture ): Closure {
	return static function ( string $destination, int $maximum_artifact_bytes ) use ( $fixture ): void {
		$size = filesize( $fixture );
		if ( false === $size || $size < 1 || $size > $maximum_artifact_bytes || ! copy( $fixture, $destination ) ) {
			throw new RuntimeException( 'Cannot acquire prepared archive fixture.' );
		}
	};
};
$archive_of = static fn( BranchTarget $t, string $fixture, string $dir, int $limit = PreparedArchive::DEFAULT_MAXIMUM_ARTIFACT_BYTES ): PreparedArchive => PreparedArchive::download_and_validate( 'abc123', $copy_from( $fixture ), $t, $dir, $limit );

// 1. Exact target plugin and theme (exposing requires_php and theme_template).
foreach ( array(
	'plugin' => 'custom-main.php',
	'theme'  => 'style.css',
) as $package_type => $main ) {
	$zip->open( $source, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	$zip->addFromString( 'repository/packages/demo/' . $main, 'plugin' === $package_type ? $contents : "/*\nTheme Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3\nTemplate: parent-theme\n*/" );
	$zip->close();
	$exact         = new BranchTarget( $package_type, 'demo', 'install', 'packages/demo', expected_identifier: 'plugin' === $package_type ? 'demo/' . $main : 'demo' );
	$exact_archive = $archive_of( $exact, $source, $root . '/archives' );
	$assert( '1.2.3' === $exact_archive->version && '1.2.3' === $exact_archive->get_expected_version() && '8.3' === $exact_archive->requires_php, 'exact target exposes version and requires_php' );
	$assert( ( 'theme' === $package_type ? 'parent-theme' : null ) === $exact_archive->theme_template, 'theme_template is exposed on PreparedArchive for themes' );
	$exact_archive->cleanup();
}
$zip->open( $source, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( 'repository/demo/demo.php', $contents );
$zip->close();

// 2. Typed int $maximum_artifact_bytes and expanded-size ceiling.
$transport = $root . '/transport.zip';
$assert( true === $zip->open( $transport, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'transport-limit fixture ZIP opens' );
$zip->addFromString( 'repository/demo/demo.php', "<?php\n/* Plugin Name: Demo\nVersion: 1.2.3 */\n" );
$zip->close();
$transport_bytes = filesize( $transport );
$compressed      = filesize( $source );
if ( false === $transport_bytes || $transport_bytes < 2 || false === $compressed || $compressed < 1 || strlen( $contents ) <= 4 * $compressed ) {
	throw new RuntimeException( 'Archive fixture sizes do not exercise their admission limits.' );
}
$limit_state = new class() {
	/** @var list<int> */
	public array $limits = array();
};
$bound       = static function ( string $fixture ) use ( $limit_state ): Closure {
	return static function ( string $destination, int $maximum_artifact_bytes ) use ( $fixture, $limit_state ): void {
		$limit_state->limits[] = $maximum_artifact_bytes;
		$size                  = filesize( $fixture );
		if ( false === $size || $size > $maximum_artifact_bytes || ! copy( $fixture, $destination ) ) {
			throw new RuntimeException( 'Synthetic transport reached its byte ceiling.' );
		}
	};
};
$bounded     = PreparedArchive::download_and_validate( 'abc123', $bound( $transport ), $target, $root . '/archives', $transport_bytes );
$bounded->cleanup();
foreach ( array( 0, -1, intdiv( PHP_INT_MAX, 4 ) + 1 ) as $invalid_limit ) {
	try {
		PreparedArchive::download_and_validate( 'abc123', $bound( $transport ), $target, $root . '/archives', $invalid_limit );
		throw new LogicException( 'Invalid configured ceiling was admitted.' );
	} catch ( InvalidArgumentException ) {
		$rejected_limit = true;
	}
}
try {
	PreparedArchive::download_and_validate( 'abc123', $bound( $source ), $target, $root . '/archives', $compressed );
	throw new LogicException( 'Archive exceeding its expanded ceiling was admitted.' );
} catch ( BranchFailure $expected ) {
	$assert( FailureReason::EXPANDED_TOO_LARGE === $expected->reason, 'configured compressed ceiling also binds expanded size' );
}
$assert( array( $transport_bytes, $compressed ) === $limit_state->limits && array() === glob( $root . '/archives/*' ), 'invalid ceilings never reach acquisition and rejected archives leave no staged files' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove transport fixture archive.
unlink( $transport );

// 3. Interface contract, O(1) get_path(), taint latch, and idempotent cleanup.
$archive_type = new ReflectionClass( PreparedArchive::class );
$constructor  = $archive_type->getConstructor();
$assert( null !== $constructor && $constructor->isPrivate(), 'PreparedArchive constructor is private' );
$assert( array( PreparedPackageArtifact::class ) === $archive_type->getInterfaceNames(), 'PreparedArchive implements only PreparedPackageArtifact' );
$artifact = $archive_of( $target, $source, $root . '/archives' );
$assert( strlen( $contents ) === $artifact->expanded_bytes && 'abc123' === $artifact->resolved_ref && '1.2.3' === $artifact->version, 'PreparedArchive exposes immutable metadata properties' );
$clone = clone $artifact;
$artifact->cleanup();
$artifact->cleanup();
$assert( 'abc123' === $artifact->resolved_ref && '1.2.3' === $artifact->version, 'immutable metadata survives idempotent cleanup' );
try {
	$artifact->get_path();
	$assert( false, 'cleaned archive must not expose a usable path' );
} catch ( BranchFailure $expected ) {
	$assert( FailureReason::ARCHIVE_CUSTODY_CHANGED === $expected->reason && 'cleaned' === $expected->detail, 'get_path refuses cleaned archive with detail cleaned' );
}
try {
	$clone->cleanup();
	$assert( false, 'cloned owner must not share original cleanup state' );
} catch ( BranchFailure $expected ) {
	$assert( FailureReason::ARCHIVE_CUSTODY_CHANGED === $expected->reason && 'identity' === $expected->detail, 'clone detects removed file as identity custody change' );
}

// Taint latch: once custody drift is detected, subsequent get_path() and cleanup() fail closed and never unlink the tampered file.
$tampered = $archive_of( $target, $source, $root . '/archives' );
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture variable does not share WordPress runtime globals.
$path = $tampered->get_path();
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tamper with staged archive bytes.
file_put_contents( $path, 'changed' );
try {
	$tampered->assert_stat_unchanged();
	$assert( false, 'tampered archive must fail assert_stat_unchanged()' );
} catch ( BranchFailure $expected ) {
	$assert( FailureReason::ARCHIVE_CUSTODY_CHANGED === $expected->reason && 'identity' === $expected->detail, 'size drift fails assert_stat_unchanged as identity' );
}
try {
	$tampered->get_path();
	$assert( false, 'tainted archive must refuse get_path()' );
} catch ( BranchFailure $expected ) {
	$assert( FailureReason::ARCHIVE_CUSTODY_CHANGED === $expected->reason && 'identity' === $expected->detail, 'taint latch blocks subsequent get_path()' );
}
try {
	$tampered->cleanup();
	$assert( false, 'tainted archive must not be silently removed by cleanup' );
} catch ( BranchFailure $expected ) {
	$assert( FailureReason::ARCHIVE_CUSTODY_CHANGED === $expected->reason && is_file( $path ), 'cleanup preserves tampered archive' );
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up tampered fixture file.
unlink( $path );

// 4. Non-directory staging path refusal and isolated subprocess proofs.
$run_child = static function ( string $code, string ...$arguments ) use ( $assert ): string {
	$descriptors = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Run isolated PHP process to instrument namespace-scoped filesystem functions.
	$process = proc_open( array_values( array_merge( array( PHP_BINARY, '-r', $code, '--' ), $arguments ) ), $descriptors, $pipes );
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'FAIL: isolated staging proof subprocess must start' );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close unused child stdin pipe.
	fclose( $pipes[0] );
	$stdout = (string) stream_get_contents( $pipes[1] );
	$stderr = (string) stream_get_contents( $pipes[2] );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child output pipe.
	fclose( $pipes[1] );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child error pipe.
	fclose( $pipes[2] );
	$exit_code = proc_close( $process );
	$assert( 0 === $exit_code, 'isolated staging proof failed: ' . trim( $stderr . "\n" . $stdout ) );
	return trim( $stdout );
};
$autoload  = dirname( __DIR__ ) . '/vendor/autoload.php';

// 5. Best-effort 0700/0600 custody proof: tolerates failed chmod and non-exact masks (Windows / setgid / ACL) while enforcing symlink refusal, exclusive x+b, and RegularFileStat identity.
$best_effort_dir = $root . '/best-effort-perms';
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create 0755 staging directory for best-effort permission proof.
mkdir( $best_effort_dir, 0755, true );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Ensure non-0700 mask.
chmod( $best_effort_dir, 0755 );
$best_effort_out = $run_child(
	<<<'PHP'
namespace RAN\WPBranchUpdater\V1\Archive {
	function chmod( string $filename, int $permissions ): bool {
		// Simulate Windows / ACL / setgid environment where chmod(0700) and chmod(0600) are no-ops or return false.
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
	// Subsequent permission drift MUST still be detected by RegularFileStat identity!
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
	$autoload,
	$best_effort_dir,
	$source
);
$assert( 'OK' === $best_effort_out && array() === glob( $best_effort_dir . '/*' ), 'best-effort 0700/0600 custody tolerates non-exact masks while still catching post-creation identity drift' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove best-effort fixture directory.
rmdir( $best_effort_dir );

// 6. Symlink staging directory and exclusive creation collision (EEXIST) still fail closed.
$symlink_target = $root . '/real-dir';
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real symlink target directory.
mkdir( $symlink_target, 0700, true );
symlink( $symlink_target, $root . '/symlink-dir' );
$symlink_err = null;
try {
	$archive_of( $target, $source, $root . '/symlink-dir' );
} catch ( BranchFailure $expected ) {
	$symlink_err = $expected;
}
$assert( $symlink_err instanceof BranchFailure && FailureReason::ARCHIVE_PREPARE_FAILED === $symlink_err->reason, 'symlink staging directory fails closed with ARCHIVE_PREPARE_FAILED' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove symlink fixture.
unlink( $root . '/symlink-dir' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove symlink target fixture directory.
rmdir( $symlink_target );

$collision_dir = $root . '/exclusive-collision';
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create collision fixture directory.
mkdir( $collision_dir, 0700, true );
$collision_file = $collision_dir . '/ran-branch-' . str_repeat( '00', 16 );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create colliding file sentinel.
file_put_contents( $collision_file, 'sentinel' );
$collision_out = $run_child(
	<<<'PHP'
namespace RAN\WPBranchUpdater\V1\Archive {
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
	$autoload,
	$collision_dir
);
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Confirm sentinel untouched.
$assert( 'OK' === $collision_out && 'sentinel' === file_get_contents( $collision_file ), 'exclusive x+b creation collision fails closed without touching sentinel' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove colliding sentinel.
unlink( $collision_file );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove collision directory.
rmdir( $collision_dir );

// 7. 2-hash & 1-scan POSIX proof + in-place digest tamper caught at upgrader_pre_download.
$theme_source = $root . '/theme-source.zip';
$zip->open( $theme_source, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( 'repository/demo/style.css', "/*\nTheme Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3\n*/\n" );
$zip->close();
$io_dir = $root . '/io-proof';
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated directory for 2-hash/1-scan proof.
mkdir( $io_dir, 0700, true );
$io_proof_out = $run_child(
	<<<'PHP'
namespace RAN\WPBranchUpdater\V1\Archive {
	function hash_file( string $algo, string $filename, bool $binary = false ): string|false {
		$GLOBALS['ran_hash_calls'] = (int) ( $GLOBALS['ran_hash_calls'] ?? 0 ) + 1;
		return \hash_file( $algo, $filename, $binary );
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
	require_once dirname( $argv[1], 2 ) . '/tests/Support/WordPressErrorStub.php';

	$GLOBALS['ran_filters'] = array();
	$GLOBALS['ran_actions'] = array();
	function add_filter( string $hook, callable $cb, int $p = 10, int $args = 1 ): bool {
		unset( $p, $args );
		$GLOBALS['ran_filters'][ $hook ] = $cb;
		return true;
	}
	function remove_filter( string $hook, callable $cb, int $p = 10 ): bool {
		unset( $cb, $p );
		unset( $GLOBALS['ran_filters'][ $hook ] );
		return true;
	}
	function add_action( string $hook, callable $cb, int $p = 10, int $args = 1 ): bool {
		unset( $p, $args );
		$GLOBALS['ran_actions'][ $hook ] = $cb;
		return true;
	}
	function remove_action( string $hook, callable $cb, int $p = 10 ): bool {
		unset( $cb, $p );
		unset( $GLOBALS['ran_actions'][ $hook ] );
		return true;
	}
	function has_action( string $hook, mixed $cb = false ): int|false {
		unset( $hook, $cb );
		return false;
	}
	function get_theme_root( string $stylesheet = '' ): string {
		unset( $stylesheet );
		return sys_get_temp_dir();
	}
	define( 'WP_PLUGIN_DIR', sys_get_temp_dir() );

	$dir = $argv[2];
	foreach ( array(
		'plugin' => array( $argv[3], 'demo/demo.php' ),
		'theme'  => array( $argv[4], 'demo' ),
	) as $pkg_type => [$fixture, $installed_id] ) {
		$GLOBALS['ran_hash_calls']          = 0;
		$GLOBALS['ran_executor_zip_checks'] = 0;
		$target                    = new \RAN\WPBranchUpdater\V1\Runtime\BranchTarget( $pkg_type, 'demo', 'update', 'demo', $installed_id );
		$executor                  = new \RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path, ?object $offer ) use ( $installed_id ): mixed {
				if ( '8.3' !== ( $offer->requires_php ?? null ) ) {
					throw new \RuntimeException( 'Offer missing pre-parsed requires_php.' );
				}
				$pre = $GLOBALS['ran_filters']['upgrader_pre_download'] ?? null;
				if ( ! is_callable( $pre ) ) {
					throw new \RuntimeException( 'Missing upgrader_pre_download filter.' );
				}
				$reply = $pre( false, $archive_path, null, array( 'type' => $type, 'action' => $action, $type => $installed_id ) );
				if ( $reply !== $archive_path ) {
					throw new \RuntimeException( 'upgrader_pre_download did not approve archive.' );
				}
				$complete = $GLOBALS['ran_actions']['upgrader_process_complete'] ?? null;
				if ( is_callable( $complete ) ) {
					$complete( new \stdClass(), array( 'type' => $type, 'action' => $action, $type => $installed_id ) );
				}
				return true;
			}
		);
		$host = new class( $fixture, $target, $dir, $installed_id ) implements \RAN\WPBranchUpdater\V1\Contract\BranchHost {
			public ?\RAN\WPBranchUpdater\V1\Runtime\Outcome $finished = null;
			public function __construct( private string $fixture, private \RAN\WPBranchUpdater\V1\Runtime\BranchTarget $target, private string $dir, private string $id ) {}
			public function acquire_archive(): \RAN\WPBranchUpdater\V1\Archive\PreparedArchive {
				$f = $this->fixture;
				return \RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate(
					'abc123',
					static function ( string $dest, int $max ) use ( $f ): void {
						unset( $max );
						copy( $f, $dest );
					},
					$this->target,
					$this->dir
				);
			}
			public function verify_current_head(): void {}
			public function read_target( string $phase ): ?array {
				return array( 'identifier' => $this->id, 'version' => 'installed' === $phase ? '1.2.3' : '1.0.0', 'active' => false );
			}
			public function assert_mutation_allowed(): void {}
			public function adopt_managed( string $identifier ): bool { unset( $identifier ); return true; }
			public function with_lock( callable $operation ): mixed { return $operation(); }
			public function record_resolved_ref( string $ref ): void { unset( $ref ); }
			public function mark_mutation_started(): void {}
			public function finish( \RAN\WPBranchUpdater\V1\Runtime\Outcome|string $outcome, ?\RAN\WPBranchUpdater\V1\Runtime\FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
				unset( $reason, $detail, $cleanup_failed );
				if ( $outcome instanceof \RAN\WPBranchUpdater\V1\Runtime\Outcome ) {
					$this->finished = $outcome;
				}
			}
		};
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

	// Prove in-place digest tamper (preserving size, inode, and mode) is STILL caught at upgrader_pre_download.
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
			$len = (int) filesize( $archive_path );
			file_put_contents( $archive_path, str_repeat( 'X', $len ) );
			$pre = $GLOBALS['ran_filters']['upgrader_pre_download'];
			return $pre( false, $archive_path, null, array( 'type' => $type, 'action' => $action, 'plugin' => 'demo/demo.php' ) );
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
	$autoload,
	$io_dir,
	$source,
	$theme_source
);
$assert( 'OK' === $io_proof_out && array() === glob( $io_dir . '/*' ), 'POSIX Branch plugin and theme deploys run exactly 2 SHA-256 hashes and catch in-place digest tamper at upgrader_pre_download' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove theme fixture archive.
unlink( $theme_source );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove io-proof directory.
rmdir( $io_dir );

// 8. Zero-inode (ino === 0) custody and cleanup fallback semantics.
$zero_ino_dir = $root . '/zero-inode';
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create zero-inode fixture directory.
mkdir( $zero_ino_dir, 0700, true );
$zero_ino_out = $run_child(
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

	// Clean download, custody check, and zero-inode fallback cleanup succeed.
	$archive = \RAN\WPBranchUpdater\V1\Archive\PreparedArchive::download_and_validate( 'abc123', $copy( $source ), $target, $dir );
	$archive->assert_unchanged();
	$archive->cleanup();
	if ( array() !== ( glob( $dir . '/ran-branch-*' ) ?: array() ) ) {
		fwrite( STDERR, 'Zero-inode cleanup left staged files' );
		exit( 1 );
	}

	// Metadata drift (mtime change) fails custody as identity drift and cleanup preserves the file.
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

	// Validation failure on zero-inode cleans up cleanly.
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

	// Zero-inode file replacement during $acquire is rejected as identity custody failure and NOT unlinked.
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

	// Zero-inode empty download throws ZIP_INVALID and cleans up cleanly without CLEANUP_ALSO_FAILED.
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

	// Zero-inode partial write throwing during $acquire cleanly unlinks without CLEANUP_ALSO_FAILED.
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
	$autoload,
	$zero_ino_dir,
	$source
);
$assert( 'OK' === $zero_ino_out && array() === glob( $zero_ino_dir . '/*' ), 'zero-inode custody and fallback cleanup semantics hold' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove zero-inode fixture directory.
rmdir( $zero_ino_dir );

// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up fixture source ZIP.
unlink( $source );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up fixture archives directory.
rmdir( $root . '/archives' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up fixture root directory.
rmdir( $root );

echo "PASS prepared archive custody, best-effort permissions, 2-hash/1-scan proof, and zero-inode fallback\n";
