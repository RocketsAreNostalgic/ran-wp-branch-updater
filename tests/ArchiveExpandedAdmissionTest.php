<?php
/**
 * Unit tests for metadata-first expanded admission and 0-stream-byte zip-bomb caps.
 *
 * Uses the bootstrap-loaded RAN\UpdaterSupport\V1\fread() spy to verify rejected ZIP
 * inventories stream zero bytes while exact boundaries and corruption checks remain enforced.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use Closure;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\WPBranchUpdater\V1\Archive\ArchiveValidator;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use ZipArchive;

final class ArchiveExpandedAdmissionTest extends TestCase {
	private const PLUGIN_HEADER = "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\n*/\n";

	private ?TestWorkspace $workspace = null;
	private BranchTarget $target;

	#[Before]
	protected function set_up(): void {
		$this->workspace = TestWorkspace::create( 'ran-branch-expanded-admission' );
		$this->target    = new BranchTarget( 'plugin', 'demo', 'install' );
	}

	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['ran_wp_branch_updater_bytes_read'] );
		$this->workspace?->cleanup();
		$this->workspace = null;
	}

	public function test_aggregate_expanded_size_boundaries_and_zero_byte_rejection(): void {
		$archive_path = $this->make_plugin_zip(
			array(
				'repo/a.txt' => str_repeat( 'a', 700000 ),
				'repo/b.txt' => str_repeat( 'b', 700000 ),
			),
			'valid.zip',
			static function ( ZipArchive $zip ): void {
				$zip->setCompressionName( 'repo/a.txt', ZipArchive::CM_STORE );
				$zip->setCompressionName( 'repo/b.txt', ZipArchive::CM_STORE );
			}
		);
		$total        = strlen( self::PLUGIN_HEADER ) + 1400000;

		$exact = $this->inspect( $archive_path, $total );
		self::assertSame( array( null, $total ), array( $exact['reason'], $exact['bytes'] ) );
		self::assertSame(
			array(
				'expanded'         => $total,
				'expected_version' => '1.2.3',
				'requires_php'     => null,
				'theme_template'   => null,
			),
			$exact['facts']
		);

		foreach ( array(
			'cumulative cap' => 1048576,
			'one byte over'  => $total - 1,
			'first over cap' => strlen( self::PLUGIN_HEADER ) - 1,
		) as $label => $limit ) {
			$rejected = $this->inspect( $archive_path, $limit );
			self::assertSame( array( FailureReason::EXPANDED_TOO_LARGE, 'archive_expanded_limit', 0 ), array( $rejected['reason'], $rejected['detail'], $rejected['bytes'] ), $label );
		}
	}

	public function test_corrupt_deflated_entries_preserve_corruption_refusal_oversized_precedence_and_stream_overshoot(): void {
		$incompressible = '';
		for ( $block = 0; $block < 21875; ++$block ) {
			$incompressible .= hash( 'sha256', 'ran-expanded-admission-' . $block, true );
		}
		$deflated_path = $this->make_plugin_zip(
			array(
				'repo/a.txt' => str_repeat( 'a', 700000 ),
				'repo/b.txt' => $incompressible,
			),
			'deflated.zip',
			static function ( ZipArchive $zip ): void {
				$zip->setCompressionName( 'repo/a.txt', ZipArchive::CM_STORE );
				$zip->setCompressionName( 'repo/b.txt', ZipArchive::CM_DEFLATE );
			}
		);
		$total         = strlen( self::PLUGIN_HEADER ) + 1400000;

		foreach ( array(
			'crc'        => array( 16, 14, 1 ),
			'size'       => array( 24, 22, -1 ),
			'compressed' => array( 20, 18, -1 ),
		) as $field => [$central_offset, $local_offset, $delta] ) {
			$corrupt_path = $this->patch_zip_u32( $deflated_path, $field . '.zip', true, $central_offset, $local_offset, static fn ( int $current ): int => $current + $delta );
			$corrupt      = $this->inspect( $corrupt_path, $total );
			self::assertSame( FailureReason::ARCHIVE_CORRUPT, $corrupt['reason'], $field );
			self::assertGreaterThan( 0, $corrupt['bytes'], $field );

			$oversized = $this->inspect( $corrupt_path, 1048576 );
			self::assertSame( array( FailureReason::EXPANDED_TOO_LARGE, 'archive_expanded_limit', 0 ), array( $oversized['reason'], $oversized['detail'], $oversized['bytes'] ), $field );

			if ( 'size' === $field ) {
				$at_budget = $this->inspect( $corrupt_path, $total - 1 );
				self::assertSame( array( FailureReason::EXPANDED_TOO_LARGE, 'archive_expanded_limit', $total ), array( $at_budget['reason'], $at_budget['detail'], $at_budget['bytes'] ) );
			}
		}
	}

	#[DataProvider( 'entry_policy_cases' )]
	public function test_entry_policy_boundaries( int $size, int $comp, int $remaining, ?string $expected_detail ): void {
		self::assertSame(
			$expected_detail,
			ArchiveSafety::entry_policy_failure(
				array(
					'size'              => $size,
					'comp_size'         => $comp,
					'encryption_method' => ZipArchive::EM_NONE,
				),
				false,
				$remaining
			)
		);
	}

	/** @return array<string,array{0:int,1:int,2:int,3:?string}> */
	public static function entry_policy_cases(): array {
		return array(
			'below ratio floor'        => array( 131071, 1, 200000, null ),
			'at floor safe ratio'      => array( 131072, 1311, 200000, null ),
			'exact 100x ceiling'       => array( 131100, 1311, 200000, null ),
			'exact single byte budget' => array( 1, 1, 1, null ),
			'zero compressed at floor' => array( 131072, 0, 200000, 'entry_compression_ratio' ),
			'one byte over 100x ratio' => array( 131101, 1311, 200000, 'entry_compression_ratio' ),
			'at floor over 100x ratio' => array( 131072, 1310, 200000, 'entry_compression_ratio' ),
			'exceeds remaining budget' => array( 10, 10, 9, 'archive_expanded_limit' ),
		);
	}

	public function test_zero_claimed_size_entry_fails_closed_after_one_byte_overshoot(): void {
		$raw_path    = $this->make_plugin_zip(
			array( 'repo/boom.txt' => str_repeat( 'z', 200000 ) ),
			'zero-claimed-raw.zip',
			static function ( ZipArchive $zip ): void {
				$zip->setCompressionName( 'repo/boom.txt', ZipArchive::CM_DEFLATE );
			}
		);
		$zero_result = $this->inspect( $this->patch_zip_u32( $raw_path, 'zero-claimed.zip', true, 24, 22, static fn (): int => 0 ), 209715200 );
		self::assertSame( array( FailureReason::ARCHIVE_CORRUPT, strlen( self::PLUGIN_HEADER ) + 1 ), array( $zero_result['reason'], $zero_result['bytes'] ) );
	}

	public function test_compression_ratio_floor_and_threshold_enforcement(): void {
		$ratio_bomb = $this->inspect( $this->make_plugin_zip( array( 'repo/dense.txt' => str_repeat( 'A', 262144 ) ), 'ratio-bomb.zip' ), 209715200 );
		self::assertSame( array( FailureReason::EXPANDED_TOO_LARGE, 'entry_compression_ratio', 0 ), array( $ratio_bomb['reason'], $ratio_bomb['detail'], $ratio_bomb['bytes'] ) );

		self::assertNull( $this->inspect( $this->make_plugin_zip( array( 'repo/icon.svg' => '<svg>' . str_repeat( ' ', 32768 ) . '</svg>' ), 'small-asset.zip' ), 209715200 )['reason'] );
		self::assertNull( $this->inspect( $this->make_plugin_zip( array( 'repo/below-floor.txt' => str_repeat( 'A', 131071 ) ), 'below-floor.zip' ), 209715200 )['reason'] );

		$at_floor = $this->inspect( $this->make_plugin_zip( array( 'repo/at-floor.txt' => str_repeat( 'A', 131072 ) ), 'at-floor.zip' ), 209715200 );
		self::assertSame( array( FailureReason::EXPANDED_TOO_LARGE, 'entry_compression_ratio', 0 ), array( $at_floor['reason'], $at_floor['detail'], $at_floor['bytes'] ) );
	}

	public function test_directory_entries_validate_crc_and_reject_payload_before_streaming(): void {
		$valid_dir_path = $this->make_plugin_zip( array( 'repo/sub' => null ), 'valid-dir.zip' );
		self::assertNull( $this->inspect( $valid_dir_path, 209715200 )['reason'] );
		self::assertSame( FailureReason::ARCHIVE_CORRUPT, $this->inspect( $this->patch_zip_u32( $valid_dir_path, 'bad-dir-crc.zip', true, 16, 14, static fn (): int => 0x12345678 ), 209715200 )['reason'] );

		$dir_payload = $this->inspect(
			$this->make_plugin_zip(
				array( 'repo/sub/' => 'unexpected-directory-payload' ),
				'dir-payload.zip',
				static function ( ZipArchive $zip ): void {
					$zip->setExternalAttributesName( 'repo/sub/', ZipArchive::OPSYS_UNIX, 0040755 << 16 );
				}
			),
			209715200
		);
		self::assertSame( array( FailureReason::ARCHIVE_CORRUPT, 'entry_directory_payload', 0 ), array( $dir_payload['reason'], $dir_payload['detail'], $dir_payload['bytes'] ) );
	}

	public function test_metadata_first_inventory_precedence_rejects_with_zero_stream_bytes(): void {
		$loose_only = $this->inspect( $this->workspace()->make_zip( array( 'demo.php' => self::PLUGIN_HEADER ), 'loose-only.zip' ), 209715200 );
		self::assertSame( array( FailureReason::LAYOUT_INVALID, 0 ), array( $loose_only['reason'], $loose_only['bytes'] ) );

		$root_collision = $this->inspect( $this->make_plugin_zip( array( 'repo' => 'loose-root-file' ), 'root-file-collision.zip' ), 209715200 );
		self::assertSame( array( FailureReason::LAYOUT_INVALID, 0 ), array( $root_collision['reason'], $root_collision['bytes'] ) );

		$encrypted_symlink = $this->inspect(
			$this->make_plugin_zip(
				array( 'repo/link' => 'demo.php' ),
				'encrypted-symlink.zip',
				static function ( ZipArchive $zip ): void {
					$zip->setExternalAttributesName( 'repo/link', ZipArchive::OPSYS_UNIX, 0120777 << 16 );
					$zip->setEncryptionName( 'repo/link', ZipArchive::EM_AES_256, 'secret' );
				}
			),
			209715200
		);
		self::assertSame( array( FailureReason::ENTRY_UNSUPPORTED, 'entry_type_special', 0 ), array( $encrypted_symlink['reason'], $encrypted_symlink['detail'], $encrypted_symlink['bytes'] ) );

		$crc_then_symlink_raw = $this->make_plugin_zip(
			array( 'repo/link' => 'demo.php' ),
			'crc-then-symlink-raw.zip',
			static function ( ZipArchive $zip ): void {
				$zip->setCompressionName( 'repo/demo.php', ZipArchive::CM_DEFLATE );
				$zip->setExternalAttributesName( 'repo/link', ZipArchive::OPSYS_UNIX, 0120777 << 16 );
			}
		);
		$crc_then_symlink     = $this->inspect( $this->patch_zip_u32( $crc_then_symlink_raw, 'crc-then-symlink.zip', false, 16, 14, static fn ( int $current ): int => $current ^ 1 ), 209715200 );
		self::assertSame( array( FailureReason::ENTRY_UNSUPPORTED, 'entry_type_special', 0 ), array( $crc_then_symlink['reason'], $crc_then_symlink['detail'], $crc_then_symlink['bytes'] ) );
	}

	/**
	 * @param array<string,string|null>        $extra_entries
	 * @param (Closure(ZipArchive): void)|null $configure
	 */
	private function make_plugin_zip( array $extra_entries, string $filename, ?Closure $configure = null ): string {
		return $this->workspace()->make_zip( array( 'repo/demo.php' => self::PLUGIN_HEADER ) + $extra_entries, $filename, $configure );
	}

	/** @return array{reason:?FailureReason,detail:?string,bytes:int,facts:array{expanded:int,expected_version:string,requires_php:?string,theme_template:?string}|null} */
	private function inspect( string $archive_path, int $limit ): array {
		$GLOBALS['ran_wp_branch_updater_bytes_read'] = 0;
		$reason                                      = null;
		$detail                                      = null;
		$facts                                       = null;
		try {
			$facts = ( new ArchiveValidator() )->validate( $archive_path, $this->target, 10485760, $limit, '7.0' );
		} catch ( BranchFailure $error ) {
			$reason = $error->reason;
			$detail = $error->detail;
		} finally {
			$bytes = self::read_stream_bytes();
			unset( $GLOBALS['ran_wp_branch_updater_bytes_read'] );
		}
		return array(
			'reason' => $reason,
			'detail' => $detail,
			'bytes'  => $bytes,
			'facts'  => $facts,
		);
	}

	/** @phpstan-impure */
	private static function read_stream_bytes(): int {
		$read = $GLOBALS['ran_wp_branch_updater_bytes_read'] ?? 0;
		self::assertIsInt( $read );
		return $read;
	}

	/** @param Closure(int): int $compute_value */
	private function patch_zip_u32( string $source_path, string $output_name, bool $last_entry, int $central_offset, int $local_offset, Closure $compute_value ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Patch only synthetic ZIP bytes in this isolated fixture directory.
		$bytes   = (string) file_get_contents( $source_path );
		$central = $last_entry ? strrpos( $bytes, "PK\x01\x02" ) : strpos( $bytes, "PK\x01\x02" );
		self::assertIsInt( $central );

		$local = unpack( 'Voffset', substr( $bytes, $central + 42, 4 ) );
		$value = unpack( 'Vvalue', substr( $bytes, $central + $central_offset, 4 ) );
		self::assertIsArray( $local );
		self::assertIsInt( $local['offset'] ?? null );
		self::assertIsArray( $value );
		self::assertIsInt( $value['value'] ?? null );

		$patched = pack( 'V', $compute_value( $value['value'] ) );
		$bytes   = substr_replace( $bytes, $patched, $central + $central_offset, 4 );
		$bytes   = substr_replace( $bytes, $patched, $local['offset'] + $local_offset, 4 );
		return $this->workspace()->write_file( $output_name, $bytes );
	}

	private function workspace(): TestWorkspace {
		self::assertNotNull( $this->workspace );
		return $this->workspace;
	}
}
