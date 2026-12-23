<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Archive;

use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RuntimeException;
use ZipArchive;

require dirname( __DIR__ ) . '/vendor/autoload.php';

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

/** @return array{reason:?FailureReason,detail:?string,facts:array{expanded:int,expected_version:string,requires_php:?string,theme_template:?string}|null} */
$inspect = static function ( string $archive_path, int $limit ) use ( $target ): array {
	$reason = null;
	$detail = null;
	$facts  = null;
	try {
		$facts = ( new ArchiveValidator() )->validate( $archive_path, $target, 10485760, $limit, '7.0' );
	} catch ( BranchFailure $error ) {
		$reason = $error->reason;
		$detail = $error->detail;
	}
	return array(
		'reason' => $reason,
		'detail' => $detail,
		'facts'  => $facts,
	);
};
$total   = strlen( $header ) + 1400000;
$exact   = $inspect( $archive_path, $total );
$assert(
	null === $exact['reason'] && array(
		'expanded'         => $total,
		'expected_version' => '1.2.3',
		'requires_php'     => null,
		'theme_template'   => null,
	) === $exact['facts'],
	'Exact aggregate boundary must preserve valid archive facts and all streamed bytes.'
);
$over = $inspect( $archive_path, 1048576 );
$assert( FailureReason::EXPANDED_TOO_LARGE === $over['reason'] && 'archive_expanded_limit' === $over['detail'], 'Cumulative rejection must carry archive_expanded_limit.' );
$one_over = $inspect( $archive_path, $total - 1 );
$assert( FailureReason::EXPANDED_TOO_LARGE === $one_over['reason'] && 'archive_expanded_limit' === $one_over['detail'], 'One byte over the aggregate cap must refuse.' );
$first_over = $inspect( $archive_path, strlen( $header ) - 1 );
$assert( FailureReason::EXPANDED_TOO_LARGE === $first_over['reason'] && 'archive_expanded_limit' === $first_over['detail'], 'An over-limit first entry must be refused.' );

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
	$assert( FailureReason::ARCHIVE_CORRUPT === $corrupt['reason'], 'Admitted corrupt entry must retain actual-length/CRC refusal: ' . $field );
	$oversized = $inspect( $corrupt_path, 1048576 );
	$assert( FailureReason::EXPANDED_TOO_LARGE === $oversized['reason'] && 'archive_expanded_limit' === $oversized['detail'], 'Declared-size refusal must precede corruption inspection of an unadmitted entry: ' . $field );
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

// Entry claiming size=0 while carrying compressed bytes must stop immediately instead of inflating to the archive ceiling.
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
	FailureReason::ARCHIVE_CORRUPT === $zero_result['reason'],
	'Entry claiming size=0 must fail closed as ARCHIVE_CORRUPT.'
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
	FailureReason::EXPANDED_TOO_LARGE === $ratio_result['reason'] && 'entry_compression_ratio' === $ratio_result['detail'],
	'High compression-ratio entry above the floor must fail with entry_compression_ratio detail.'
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
	FailureReason::EXPANDED_TOO_LARGE === $at_floor_result['reason'] && 'entry_compression_ratio' === $at_floor_result['detail'],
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

// Directory entry carrying non-zero payload bytes must be rejected.
$dir_payload_path = $root . '/dir-payload.zip';
$dir_zip          = new ZipArchive();
$assert( true === $dir_zip->open( $dir_payload_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Directory-payload fixture ZIP must open.' );
$dir_zip->addFromString( 'repo/demo.php', $header );
$dir_zip->addFromString( 'repo/sub/', 'unexpected-directory-payload' );
$dir_zip->setExternalAttributesName( 'repo/sub/', ZipArchive::OPSYS_UNIX, 0040755 << 16 );
$dir_zip->close();
$dir_result = $inspect( $dir_payload_path, 209715200 );
$assert( FailureReason::ARCHIVE_CORRUPT === $dir_result['reason'] && 'entry_directory_payload' === $dir_result['detail'], 'Directory entry carrying payload bytes must fail integrity validation with entry_directory_payload detail.' );

foreach ( array( 'valid', 'deflated', 'crc', 'size', 'compressed', 'zero-claimed', 'ratio-bomb', 'small-asset', 'below-floor', 'at-floor', 'valid-dir', 'bad-dir-crc', 'dir-payload' ) as $case ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only this proof's known synthetic ZIP paths.
	unlink( $root . '/' . $case . '.zip' );
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this proof's now-empty synthetic directory.
rmdir( $root );
echo "PASS expanded admission: 0 stream bytes read on rejected inventories; exact/over boundaries, 1-byte overshoot, corruption precedence and entry policy\n";
