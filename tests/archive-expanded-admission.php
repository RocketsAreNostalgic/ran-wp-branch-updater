<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Shadow fread() inside updater-support's ZipArchiveInspector::stream_entry() to measure actual streamed bytes.
namespace RAN\UpdaterSupport\V1;

use RAN\WPBranchUpdater\V1\Archive\ArchiveValidator;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RuntimeException;
use ZipArchive;

require dirname( __DIR__ ) . '/vendor/autoload.php';

/**
 * @param resource   $stream
 * @param int<1,max> $length
 */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Namespace-local fread() shadow measures bytes read by ZipArchiveInspector::stream_entry().
function fread( $stream, int $length ): string|false {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Delegate the real native stream read and observe only its returned byte count.
	$bytes = \fread( $stream, $length );
	if ( is_string( $bytes ) ) {
		$GLOBALS['ran_wp_branch_updater_bytes_read'] = ran_wp_branch_updater_stream_bytes() + strlen( $bytes );
	}
	return $bytes;
}

/** @phpstan-impure */
function ran_wp_branch_updater_stream_bytes(): int {
	$read = $GLOBALS['ran_wp_branch_updater_bytes_read'] ?? 0;
	if ( ! is_int( $read ) ) {
		throw new RuntimeException( 'Stream telemetry must remain an integer.' );
	}
	return $read;
}

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone assertion diagnostics identify the synthetic fixture, never rendered HTML.
		throw new RuntimeException( $message );
	}
};
$root   = __DIR__ . '/build/expanded-admission-' . bin2hex( random_bytes( 4 ) );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only this synthetic proof's private directory.
$assert( mkdir( $root, 0700, true ), 'Fixture directory must be created.' );
$archive_path = $root . '/valid.zip';
$zip          = new ZipArchive();
$assert( true === $zip->open( $archive_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Fixture ZIP must open.' );
$header = "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\n*/\n";
$zip->addFromString( 'repo/demo.php', $header );
$zip->addFromString( 'repo/a.txt', str_repeat( 'a', 700000 ) );
$zip->setCompressionName( 'repo/a.txt', ZipArchive::CM_STORE );
$zip->addFromString( 'repo/b.txt', str_repeat( 'b', 700000 ) );
$zip->setCompressionName( 'repo/b.txt', ZipArchive::CM_STORE );
$zip->close();
$target = new BranchTarget( 'plugin', 'demo', 'install' );

/** @return array{reason:?FailureReason,detail:?string,bytes:int,facts:array{expanded:int,expected_version:string,requires_php:?string,theme_template:?string}|null} */
$inspect = static function ( string $archive_path, int $limit ) use ( $target ): array {
	$GLOBALS['ran_wp_branch_updater_bytes_read'] = 0;
	$reason                                      = null;
	$detail                                      = null;
	$facts                                       = null;
	try {
		$facts = ( new ArchiveValidator() )->validate( $archive_path, $target, 10485760, $limit, '7.0' );
	} catch ( BranchFailure $error ) {
		$reason = $error->reason;
		$detail = $error->detail;
	}
	return array(
		'reason' => $reason,
		'detail' => $detail,
		'bytes'  => ran_wp_branch_updater_stream_bytes(),
		'facts'  => $facts,
	);
};
$total   = strlen( $header ) + 1400000;
$exact   = $inspect( $archive_path, $total );
$assert(
	null === $exact['reason'] && $total === $exact['bytes'] && array(
		'expanded'         => $total,
		'expected_version' => '1.2.3',
		'requires_php'     => null,
		'theme_template'   => null,
	) === $exact['facts'],
	'Exact aggregate boundary must preserve valid archive facts and stream all bytes.'
);
$over = $inspect( $archive_path, 1048576 );
$assert( FailureReason::EXPANDED_TOO_LARGE === $over['reason'] && 'archive_expanded_limit' === $over['detail'] && 0 === $over['bytes'], 'Cumulative rejection must carry archive_expanded_limit and read 0 stream bytes.' );
$one_over = $inspect( $archive_path, $total - 1 );
$assert( FailureReason::EXPANDED_TOO_LARGE === $one_over['reason'] && 'archive_expanded_limit' === $one_over['detail'] && 0 === $one_over['bytes'], 'One byte over the aggregate cap must refuse before streaming.' );
$first_over = $inspect( $archive_path, strlen( $header ) - 1 );
$assert( FailureReason::EXPANDED_TOO_LARGE === $first_over['reason'] && 'archive_expanded_limit' === $first_over['detail'] && 0 === $first_over['bytes'], 'An over-limit first entry must be refused before streaming.' );

// Modify the final classic deflated ZIP member's matching local/central fields, retaining a CHECKCONS-readable ZIP directory.
$deflated_path = $root . '/deflated.zip';
$deflated_zip  = new ZipArchive();
$assert( true === $deflated_zip->open( $deflated_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Deflated fixture ZIP must open.' );
$deflated_zip->addFromString( 'repo/demo.php', $header );
$deflated_zip->addFromString( 'repo/a.txt', str_repeat( 'a', 700000 ) );
$deflated_zip->setCompressionName( 'repo/a.txt', ZipArchive::CM_STORE );
// Deterministic low-compressibility payload keeps the deflated ratio well below 100:1.
$incompressible = '';
for ( $block = 0; $block < 21875; ++$block ) {
	$incompressible .= hash( 'sha256', 'ran-expanded-admission-' . $block, true );
}
$deflated_zip->addFromString( 'repo/b.txt', $incompressible );
$deflated_zip->setCompressionName( 'repo/b.txt', ZipArchive::CM_DEFLATE );
$deflated_zip->close();
foreach ( array(
	'crc'        => array( 16, 14, 1 ),
	'size'       => array( 24, 22, -1 ),
	'compressed' => array( 20, 18, -1 ),
) as $field => [$central_offset, $local_offset, $delta] ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Patch only synthetic ZIP bytes in this isolated fixture directory.
	$bytes   = (string) file_get_contents( $deflated_path );
	$central = strrpos( $bytes, "PK\x01\x02" );
	if ( false === $central ) {
		throw new RuntimeException( 'Missing fixture central entry.' );
	}
	$local = unpack( 'Voffset', substr( $bytes, $central + 42, 4 ) );
	$value = unpack( 'Vvalue', substr( $bytes, $central + $central_offset, 4 ) );
	if ( ! is_array( $local ) || ! is_int( $local['offset'] ) || ! is_array( $value ) || ! is_int( $value['value'] ) ) {
		throw new RuntimeException( 'Invalid synthetic ZIP patch offset.' );
	}
	$bytes        = substr_replace( $bytes, pack( 'V', $value['value'] + $delta ), $central + $central_offset, 4 );
	$bytes        = substr_replace( $bytes, pack( 'V', $value['value'] + $delta ), $local['offset'] + $local_offset, 4 );
	$corrupt_path = $root . '/' . $field . '.zip';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write only this proof's synthetic corrupt ZIP.
	file_put_contents( $corrupt_path, $bytes );
	$corrupt = $inspect( $corrupt_path, $total );
	$assert( FailureReason::ARCHIVE_CORRUPT === $corrupt['reason'] && $corrupt['bytes'] > 0, 'Admitted corrupt entry must retain actual-length/CRC refusal: ' . $field );
	$oversized = $inspect( $corrupt_path, 1048576 );
	$assert( FailureReason::EXPANDED_TOO_LARGE === $oversized['reason'] && 'archive_expanded_limit' === $oversized['detail'] && 0 === $oversized['bytes'], 'Declared-size refusal must precede corruption inspection and read 0 bytes: ' . $field );
	if ( 'size' === $field ) {
		// When an entry's declared size equals its exact remaining budget and its actual stream exceeds that budget, map stream_entry() archive_expanded_limit to EXPANDED_TOO_LARGE.
		$at_budget = $inspect( $corrupt_path, $total - 1 );
		$assert( FailureReason::EXPANDED_TOO_LARGE === $at_budget['reason'] && 'archive_expanded_limit' === $at_budget['detail'] && $total === $at_budget['bytes'], 'Stream overshoot past exact remaining-budget boundary must fail as EXPANDED_TOO_LARGE / archive_expanded_limit.' );
	}
}

// Entry policy checks via ArchiveSafety::entry_policy_failure().
foreach ( array(
	array( 131071, 1, 200000 ),
	array( 131072, 1311, 200000 ),
	array( 131100, 1311, 200000 ),
	array( 1, 1, 1 ),
) as [$size, $comp, $remaining] ) {
	$assert(
		null === ArchiveSafety::entry_policy_failure(
			array(
				'size'              => $size,
				'comp_size'         => $comp,
				'encryption_method' => ZipArchive::EM_NONE,
			),
			false,
			$remaining
		),
		'Admissible entry policy case must pass.'
	);
}
foreach ( array(
	array( 131072, 0, 200000, 'entry_compression_ratio' ),
	array( 131101, 1311, 200000, 'entry_compression_ratio' ),
	array( 131072, 1310, 200000, 'entry_compression_ratio' ),
	array( 10, 10, 9, 'archive_expanded_limit' ),
) as [$size, $comp, $remaining, $expected_detail] ) {
	$policy_failure = ArchiveSafety::entry_policy_failure(
		array(
			'size'              => $size,
			'comp_size'         => $comp,
			'encryption_method' => ZipArchive::EM_NONE,
		),
		false,
		$remaining
	);
	$assert(
		$expected_detail === $policy_failure,
		'Entry policy violation must emit ' . $expected_detail
	);
}

// Entry claiming size=0 while carrying compressed bytes must stop at 1-byte overshoot instead of inflating to the archive ceiling.
$zero_claimed_path = $root . '/zero-claimed.zip';
$zero_zip          = new ZipArchive();
$assert( true === $zero_zip->open( $zero_claimed_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Zero-claimed fixture ZIP must open.' );
$zero_zip->addFromString( 'repo/demo.php', $header );
$zero_zip->addFromString( 'repo/boom.txt', str_repeat( 'z', 200000 ) );
$zero_zip->setCompressionName( 'repo/boom.txt', ZipArchive::CM_DEFLATE );
$zero_zip->close();
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Patch synthetic ZIP central and local size to 0.
$zero_bytes   = (string) file_get_contents( $zero_claimed_path );
$zero_central = strrpos( $zero_bytes, "PK\x01\x02" );
if ( false === $zero_central ) {
	throw new RuntimeException( 'Missing central entry for zero-claimed fixture.' );
}
$zero_local = unpack( 'Voffset', substr( $zero_bytes, $zero_central + 42, 4 ) );
if ( ! is_array( $zero_local ) || ! is_int( $zero_local['offset'] ) ) {
	throw new RuntimeException( 'Invalid local offset for zero-claimed fixture.' );
}
$zero_bytes = substr_replace( $zero_bytes, pack( 'V', 0 ), $zero_central + 24, 4 );
$zero_bytes = substr_replace( $zero_bytes, pack( 'V', 0 ), $zero_local['offset'] + 22, 4 );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write synthetic zero-claimed ZIP fixture.
file_put_contents( $zero_claimed_path, $zero_bytes );
$zero_result = $inspect( $zero_claimed_path, 209715200 );
$assert(
	FailureReason::ARCHIVE_CORRUPT === $zero_result['reason'] && strlen( $header ) + 1 === $zero_result['bytes'],
	'Entry claiming size=0 must fail closed as ARCHIVE_CORRUPT after 1-byte overshoot.'
);

// High compression-ratio archive above the minimum decompressed floor must be rejected before streaming.
$ratio_bomb_path = $root . '/ratio-bomb.zip';
$ratio_zip       = new ZipArchive();
$assert( true === $ratio_zip->open( $ratio_bomb_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Ratio-bomb fixture ZIP must open.' );
$ratio_zip->addFromString( 'repo/demo.php', $header );
$ratio_zip->addFromString( 'repo/dense.txt', str_repeat( 'A', 262144 ) );
$ratio_zip->close();
$ratio_result = $inspect( $ratio_bomb_path, 209715200 );
$assert(
	FailureReason::EXPANDED_TOO_LARGE === $ratio_result['reason'] && 'entry_compression_ratio' === $ratio_result['detail'] && 0 === $ratio_result['bytes'],
	'High compression-ratio entry above the floor must fail with entry_compression_ratio detail and 0 streamed bytes.'
);

$small_asset_path = $root . '/small-asset.zip';
$small_zip        = new ZipArchive();
$assert( true === $small_zip->open( $small_asset_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Small-asset fixture ZIP must open.' );
$small_zip->addFromString( 'repo/demo.php', $header );
$small_zip->addFromString( 'repo/icon.svg', '<svg>' . str_repeat( ' ', 32768 ) . '</svg>' );
$small_zip->close();
$small_result = $inspect( $small_asset_path, 209715200 );
$assert( null === $small_result['reason'], 'Small compressible asset below the ratio floor must remain admissible.' );

$below_floor_path = $root . '/below-floor.zip';
$below_floor_zip  = new ZipArchive();
$assert( true === $below_floor_zip->open( $below_floor_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Below-floor fixture ZIP must open.' );
$below_floor_zip->addFromString( 'repo/demo.php', $header );
$below_floor_zip->addFromString( 'repo/below-floor.txt', str_repeat( 'A', 131071 ) );
$below_floor_zip->close();
$below_floor_result = $inspect( $below_floor_path, 209715200 );
$assert( null === $below_floor_result['reason'], 'Entry at 131071 bytes (below 128 KiB floor) must remain admissible.' );

$at_floor_path = $root . '/at-floor.zip';
$at_floor_zip  = new ZipArchive();
$assert( true === $at_floor_zip->open( $at_floor_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'At-floor fixture ZIP must open.' );
$at_floor_zip->addFromString( 'repo/demo.php', $header );
$at_floor_zip->addFromString( 'repo/at-floor.txt', str_repeat( 'A', 131072 ) );
$at_floor_zip->close();
$at_floor_result = $inspect( $at_floor_path, 209715200 );
$assert(
	FailureReason::EXPANDED_TOO_LARGE === $at_floor_result['reason'] && 'entry_compression_ratio' === $at_floor_result['detail'] && 0 === $at_floor_result['bytes'],
	'Entry at exactly 131072 bytes with ratio > 100:1 must fail before streaming.'
);

// Valid empty directory passes; empty directory with inconsistent CRC metadata fails integrity validation.
$valid_dir_path = $root . '/valid-dir.zip';
$valid_dir_zip  = new ZipArchive();
$assert( true === $valid_dir_zip->open( $valid_dir_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Valid-directory fixture ZIP must open.' );
$valid_dir_zip->addFromString( 'repo/demo.php', $header );
$valid_dir_zip->addEmptyDir( 'repo/sub' );
$valid_dir_zip->close();
$valid_dir_result = $inspect( $valid_dir_path, 209715200 );
$assert( null === $valid_dir_result['reason'], 'Valid empty directory entry must pass validation.' );

$bad_dir_crc_path = $root . '/bad-dir-crc.zip';
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Patch synthetic directory entry CRC in central and local headers.
$bad_dir_bytes   = (string) file_get_contents( $valid_dir_path );
$bad_dir_central = strrpos( $bad_dir_bytes, "PK\x01\x02" );
if ( false === $bad_dir_central ) {
	throw new RuntimeException( 'Missing central directory entry for bad-dir-crc fixture.' );
}
$bad_dir_local = unpack( 'Voffset', substr( $bad_dir_bytes, $bad_dir_central + 42, 4 ) );
if ( ! is_array( $bad_dir_local ) || ! is_int( $bad_dir_local['offset'] ) ) {
	throw new RuntimeException( 'Invalid local offset for bad-dir-crc fixture.' );
}
$bad_dir_bytes = substr_replace( $bad_dir_bytes, pack( 'V', 0x12345678 ), $bad_dir_central + 16, 4 );
$bad_dir_bytes = substr_replace( $bad_dir_bytes, pack( 'V', 0x12345678 ), $bad_dir_local['offset'] + 14, 4 );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write synthetic directory CRC mismatch ZIP fixture.
file_put_contents( $bad_dir_crc_path, $bad_dir_bytes );
$bad_dir_crc_result = $inspect( $bad_dir_crc_path, 209715200 );
$assert( FailureReason::ARCHIVE_CORRUPT === $bad_dir_crc_result['reason'], 'Empty directory with inconsistent CRC metadata must fail integrity validation.' );

// Directory entry carrying non-zero payload bytes must be rejected before streaming.
$dir_payload_path = $root . '/dir-payload.zip';
$dir_zip          = new ZipArchive();
$assert( true === $dir_zip->open( $dir_payload_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Directory-payload fixture ZIP must open.' );
$dir_zip->addFromString( 'repo/demo.php', $header );
$dir_zip->addFromString( 'repo/sub/', 'unexpected-directory-payload' );
$dir_zip->setExternalAttributesName( 'repo/sub/', ZipArchive::OPSYS_UNIX, 0040755 << 16 );
$dir_zip->close();
$dir_result = $inspect( $dir_payload_path, 209715200 );
$assert( FailureReason::ARCHIVE_CORRUPT === $dir_result['reason'] && 'entry_directory_payload' === $dir_result['detail'] && 0 === $dir_result['bytes'], 'Directory entry carrying payload bytes must fail before streaming with entry_directory_payload detail.' );

// Metadata-first inventory scan precedence: loose root files fail as LAYOUT_INVALID, and entry-type checks run before encryption and streaming.
$loose_only_path = $root . '/loose-only.zip';
$loose_only_zip  = new ZipArchive();
$assert( true === $loose_only_zip->open( $loose_only_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Loose-only fixture ZIP must open.' );
$loose_only_zip->addFromString( 'demo.php', $header );
$loose_only_zip->close();
$loose_only_result = $inspect( $loose_only_path, 209715200 );
$assert( FailureReason::LAYOUT_INVALID === $loose_only_result['reason'] && 0 === $loose_only_result['bytes'], 'A loose top-level file alone must fail as LAYOUT_INVALID before streaming.' );

$root_file_collision_path = $root . '/root-file-collision.zip';
$root_file_collision_zip  = new ZipArchive();
$assert( true === $root_file_collision_zip->open( $root_file_collision_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Root-file-collision fixture ZIP must open.' );
$root_file_collision_zip->addFromString( 'repo', 'loose-root-file' );
$root_file_collision_zip->addFromString( 'repo/demo.php', $header );
$root_file_collision_zip->close();
$root_file_collision_result = $inspect( $root_file_collision_path, 209715200 );
$assert( FailureReason::LAYOUT_INVALID === $root_file_collision_result['reason'] && 0 === $root_file_collision_result['bytes'], 'A loose root file alongside a directory with the same name must fail as LAYOUT_INVALID before streaming.' );

$encrypted_symlink_path = $root . '/encrypted-symlink.zip';
$encrypted_symlink_zip  = new ZipArchive();
$assert( true === $encrypted_symlink_zip->open( $encrypted_symlink_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Encrypted-symlink fixture ZIP must open.' );
$encrypted_symlink_zip->addFromString( 'repo/demo.php', $header );
$encrypted_symlink_zip->addFromString( 'repo/link', 'demo.php' );
$encrypted_symlink_zip->setExternalAttributesName( 'repo/link', ZipArchive::OPSYS_UNIX, 0120777 << 16 );
$encrypted_symlink_zip->setEncryptionName( 'repo/link', ZipArchive::EM_AES_256, 'secret' );
$encrypted_symlink_zip->close();
$encrypted_symlink_result = $inspect( $encrypted_symlink_path, 209715200 );
$assert( FailureReason::ENTRY_UNSUPPORTED === $encrypted_symlink_result['reason'] && 'entry_type_special' === $encrypted_symlink_result['detail'] && 0 === $encrypted_symlink_result['bytes'], 'An encrypted symlink must fail as ENTRY_UNSUPPORTED (entry_type_special) before encryption or streaming checks.' );

$crc_then_symlink_path = $root . '/crc-then-symlink.zip';
$crc_then_symlink_zip  = new ZipArchive();
$assert( true === $crc_then_symlink_zip->open( $crc_then_symlink_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'CRC-then-symlink fixture ZIP must open.' );
$crc_then_symlink_zip->addFromString( 'repo/demo.php', $header );
$crc_then_symlink_zip->setCompressionName( 'repo/demo.php', ZipArchive::CM_DEFLATE );
$crc_then_symlink_zip->addFromString( 'repo/link', 'demo.php' );
$crc_then_symlink_zip->setExternalAttributesName( 'repo/link', ZipArchive::OPSYS_UNIX, 0120777 << 16 );
$crc_then_symlink_zip->close();
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Patch the first entry CRC so corruption precedes the later symlink.
$crc_then_symlink_bytes   = (string) file_get_contents( $crc_then_symlink_path );
$crc_then_symlink_central = strpos( $crc_then_symlink_bytes, "PK\x01\x02" );
if ( false === $crc_then_symlink_central ) {
	throw new RuntimeException( 'Missing first central entry for crc-then-symlink fixture.' );
}
$crc_then_symlink_local = unpack( 'Voffset', substr( $crc_then_symlink_bytes, $crc_then_symlink_central + 42, 4 ) );
$crc_then_symlink_crc   = unpack( 'Vvalue', substr( $crc_then_symlink_bytes, $crc_then_symlink_central + 16, 4 ) );
if ( ! is_array( $crc_then_symlink_local ) || ! is_int( $crc_then_symlink_local['offset'] ) || ! is_array( $crc_then_symlink_crc ) || ! is_int( $crc_then_symlink_crc['value'] ) ) {
	throw new RuntimeException( 'Invalid offsets for crc-then-symlink fixture.' );
}
$crc_then_symlink_bytes = substr_replace( $crc_then_symlink_bytes, pack( 'V', $crc_then_symlink_crc['value'] ^ 1 ), $crc_then_symlink_central + 16, 4 );
$crc_then_symlink_bytes = substr_replace( $crc_then_symlink_bytes, pack( 'V', $crc_then_symlink_crc['value'] ^ 1 ), $crc_then_symlink_local['offset'] + 14, 4 );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write synthetic bad-CRC-then-symlink fixture ZIP.
file_put_contents( $crc_then_symlink_path, $crc_then_symlink_bytes );
$crc_then_symlink_result = $inspect( $crc_then_symlink_path, 209715200 );
$assert( FailureReason::ENTRY_UNSUPPORTED === $crc_then_symlink_result['reason'] && 'entry_type_special' === $crc_then_symlink_result['detail'] && 0 === $crc_then_symlink_result['bytes'], 'A later symlink must reject in the metadata scan before streaming an earlier corrupt entry.' );

foreach ( array( 'valid', 'deflated', 'crc', 'size', 'compressed', 'zero-claimed', 'ratio-bomb', 'small-asset', 'below-floor', 'at-floor', 'valid-dir', 'bad-dir-crc', 'dir-payload', 'loose-only', 'root-file-collision', 'encrypted-symlink', 'crc-then-symlink' ) as $case ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only this proof's known synthetic ZIP paths.
	unlink( $root . '/' . $case . '.zip' );
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this proof's now-empty synthetic directory.
rmdir( $root );
echo "PASS expanded admission: 0 stream bytes read on rejected inventories; exact/over boundaries, 1-byte overshoot, corruption precedence and entry policy\n";
