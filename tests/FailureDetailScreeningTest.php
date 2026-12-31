<?php
/**
 * Unit tests for failure-detail screening, corpus redaction, allow-lists, and doc parity.
 *
 * Verifies FailureText::strict() raw-before-truncation screening, closed UPGRADER_ERROR_CODES
 * and ArchiveSafety detail allow-lists, source call-site origins, and docs/failure-reasons.md parity.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClassConstant;
use RuntimeException;
use SplFileInfo;

final class FailureDetailScreeningTest extends TestCase {
	private const SAMPLE_SHA1 = 'da39a3ee5e6b4b0d3255bfef95601890afd80709';

	public function test_failure_reason_and_outcome_enums_are_well_formed(): void {
		$reason_values = array_map( static fn ( FailureReason $vocabulary ): string => $vocabulary->value, FailureReason::cases() );
		foreach ( $reason_values as $value ) {
			self::assertMatchesRegularExpression( '/\A[a-z][a-z0-9_]{0,47}\z/D', $value );
		}
		self::assertSame( count( $reason_values ), count( array_unique( $reason_values ) ) );
		self::assertNull( FailureReason::tryFrom( 'journal_uncertain' ) );

		self::assertCount( 16, Outcome::cases() );
		foreach ( Outcome::cases() as $outcome_case ) {
			self::assertMatchesRegularExpression( '/\A[a-z][a-z0-9_]{0,63}\z/D', $outcome_case->value );
		}
	}

	public function test_safe_and_http_details_survive_screening(): void {
		foreach ( array( 'Requires at least', 'Requires PHP', 'Version', 'Plugin Name', 'Template', 'incompatible_archive', 'plugin_update_fatal_error_rollback_successful', 'http_404', 'wordpress 6.4.1', '8.4', '6.8.1', '8.4.0-RC1' ) as $safe ) {
			self::assertSame( $safe, BranchFailure::screen_detail( $safe ) );
		}
		foreach ( range( 100, 599 ) as $http_status ) {
			self::assertSame( 'http_' . $http_status, BranchFailure::screen_detail( 'http_' . $http_status ) );
		}
	}

	#[DataProvider( 'unsafe_details' )]
	public function test_unsafe_detail_is_dropped_whole( string $input ): void {
		self::assertNull( BranchFailure::screen_detail( $input ) );
	}

	/** @return array<string,array{0:string}> */
	public static function unsafe_details(): array {
		$digest = self::SAMPLE_SHA1;
		return array_map(
			static fn ( string $value ): array => array( $value ),
			array(
				'absolute path'              => '/var/www/html/wp-content/plugins/demo',
				'windows path'               => 'C:\\Users\\demo\\site',
				'windows path forward slash' => 'C:/Users/demo/site',
				'home path'                  => '~/sites/demo',
				'path inside text'           => 'copy failed for /srv/demo',
				'markup'                     => '<script>alert(1)</script>',
				'entity'                     => 'fish &amp; chips',
				'url'                        => 'https://example.test/archive.zip',
				'credentialed url'           => 'https://user:hunter2@example.test/x',
				'userinfo only'              => 'user@example',
				'github token'               => 'ghp_abcdefghijklmnopqrstuvwxyz0123456789',
				'bearer word'                => 'Bearer abcdef',
				'api key word'               => 'api_key abc',
				'secret word'                => 'client secret rejected',
				'password word'              => 'password rejected',
				'jwt'                        => 'eyJhbGciOiJIUzI1NiJ9',
				'aws key'                    => 'AKIAABCDEFGHIJKLMNOP',
				'sha1 hex'                   => $digest,
				'sha1 hex separated'         => implode( '-', str_split( $digest, 8 ) ),
				'sha1 hex spaced'            => implode( ' ', str_split( $digest, 4 ) ),
				'sha256 hex'                 => hash( 'sha256', 'x' ),
				'sha512 hex'                 => hash( 'sha512', 'x' ),
				'sha384 hex'                 => hash( 'sha384', 'x' ),
				'sha224 hex'                 => hash( 'sha224', 'x' ),
				'md5 hex'                    => hash( 'md5', 'x' ),
				'digest prefix'              => 'sha256 abc',
				'digest prefix dash'         => 'sha512-abc',
				'short github token'         => 'ghp_abc',
				'short slack token'          => 'xoxb-1234',
				'short gitlab token'         => 'glpat-abc123',
				'short secret key'           => 'sk-abc',
				'partial hash'               => substr( $digest, 0, 20 ),
				'base64 32 bytes'            => 'ypeBEsobvcr6wjGzmiPcTaeG7/gUfE5yuYB3ha/uSLs',
				'base64url 48 bytes'         => 'VKWbnyKwuAiA2EJ-VIt8I6vYc0huHwNdzpzWl-hRdQM8qojm1XvDXvrgta_TFF8x',
				'base64 64 bytes'            => 'H0D8ktokFpR1CXnubPWC8tXX0o4YM13gWrxU0FYOD1MChgxlK/CNVgJSql50IQVG82n7u86MEs/HlXsmUv6adQ==',
				'control character'          => "line\nbreak",
				'null byte'                  => "a\0b",
				'zero width space'           => "a\u{200B}b",
				'right to left override'     => "a\u{202E}b",
				'non ascii'                  => 'caf' . "\u{E9}",
				'invalid utf8'               => "a\xFF",
				'empty'                      => '',
				'oversized'                  => str_repeat( 'x', 5000 ),
			)
		);
	}

	public function test_complete_input_is_screened_before_bounding_and_handles_allow_list_edges(): void {
		$padding = str_repeat( 'a ', 30 );
		foreach ( array(
			$padding . self::SAMPLE_SHA1,
			substr( $padding, 0, 50 ) . self::SAMPLE_SHA1,
			substr( $padding, 0, 52 ) . '/etc/passwd',
			substr( $padding, 0, 50 ) . 'token=abc',
			str_repeat( 'word ', 20 ),
			str_repeat( 'a ', 40 ) . '!',
			'plugin (beta)',
		) as $dropped ) {
			self::assertNull( BranchFailure::screen_detail( $dropped ) );
		}

		$bounded = BranchFailure::screen_detail( str_repeat( 'archive failed ', 10 ) );
		self::assertNotNull( $bounded );
		self::assertLessThanOrEqual( BranchFailure::MAXIMUM_DETAIL_LENGTH, strlen( $bounded ) );

		foreach ( array(
			'tokenizer_failed'   => 'tokenizer_failed',
			'session_expired'    => 'session_expired',
			'monkey'             => 'monkey',
			'key rejected'       => 'key rejected',
			'abc1234'            => 'abc1234',
			'plugins..demo'      => 'plugins..demo',
			'word word'          => 'word word',
			'  archive failed  ' => 'archive failed',
		) as $input => $expected ) {
			self::assertSame( $expected, BranchFailure::screen_detail( $input ) );
		}
	}

	public function test_closed_upgrader_custody_and_archive_details_survive_screening(): void {
		$upgrader_codes  = ( new ReflectionClassConstant( WordPressCorePackageExecutor::class, 'UPGRADER_ERROR_CODES' ) )->getValue();
		$custody_details = ( new ReflectionClassConstant( WordPressCorePackageExecutor::class, 'CUSTODY_DETAILS' ) )->getValue();

		self::assertIsArray( $upgrader_codes );
		self::assertGreaterThanOrEqual( 43, count( $upgrader_codes ) );
		self::assertIsArray( $custody_details );
		self::assertCount( 3, $custody_details );

		foreach ( array_merge( $upgrader_codes, array_values( $custody_details ), ArchiveSafety::PATH_FAILURES, ArchiveSafety::ENTRY_TYPE_REASONS, ArchiveSafety::ENTRY_SIZE_FAILURES, array( 'archive_expanded_limit' ) ) as $closed_detail ) {
			self::assertIsString( $closed_detail );
			self::assertSame( $closed_detail, BranchFailure::screen_detail( $closed_detail ) );
		}
	}

	public function test_shared_failure_text_corpus_is_screened_consistently(): void {
		$corpus_path = dirname( __DIR__ ) . '/vendor/rocketsarenostalgic/updater-support/tests/fixtures/failure-text-corpus.php';
		self::assertFileExists( $corpus_path );

		$corpus = require $corpus_path;
		self::assertIsArray( $corpus );
		self::assertIsArray( $corpus['hostile'] ?? null );
		self::assertIsArray( $corpus['strict_only'] ?? null );
		self::assertIsArray( $corpus['benign'] ?? null );
		self::assertGreaterThanOrEqual( 200, count( $corpus['hostile'] ) );
		self::assertGreaterThanOrEqual( 40, count( $corpus['strict_only'] ) );
		self::assertGreaterThanOrEqual( 40, count( $corpus['benign'] ) );

		$through_failure = static fn ( string $text ): ?string => ( new BranchFailure( 'corpus', FailureReason::REF_MISMATCH, null, $text ) )->detail;
		$through_core    = static fn ( string $text ): ?string => CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED, $text )->get_detail();

		foreach ( array( 'hostile', 'strict_only' ) as $group ) {
			foreach ( $corpus[ $group ] as $label => $text ) {
				self::assertIsString( $text );
				self::assertSame( array( null, null, null ), array( BranchFailure::screen_detail( $text ), $through_failure( $text ), $through_core( $text ) ), $group . ': ' . $label );
			}
		}

		$survivors = 0;
		foreach ( $corpus['benign'] as $label => $text ) {
			self::assertIsString( $text );
			$inside = 1 === preg_match( '/\A[A-Za-z0-9 ._-]+\z/D', $text );
			$expect = $inside ? rtrim( substr( $text, 0, BranchFailure::MAXIMUM_DETAIL_LENGTH ) ) : null;
			self::assertSame( array( $expect, $expect, $expect ), array( BranchFailure::screen_detail( $text ), $through_failure( $text ), $through_core( $text ) ), 'benign: ' . $label );
			$survivors += $inside ? 1 : 0;
		}
		self::assertGreaterThanOrEqual( 30, $survivors );
	}

	public function test_host_outcome_normalization_and_exception_chain_lookup(): void {
		$runner_outcome = BranchFailure::host_outcome( 'archive_integrity_failed', FailureReason::ZIP_INVALID, 'Requires PHP' );
		self::assertSame( array( Outcome::ARCHIVE_INTEGRITY_FAILED, FailureReason::ZIP_INVALID, 'Requires PHP' ), array( $runner_outcome->outcome, $runner_outcome->reason, $runner_outcome->detail ) );

		$host_only = BranchFailure::host_outcome( 'already_managed', null, '/home/demo/.ssh/id_rsa' );
		self::assertSame( array( 'already_managed', null, null ), array( $host_only->outcome, $host_only->reason, $host_only->detail ) );

		$inner           = new BranchFailure( 'inner', FailureReason::ZIP_INVALID );
		$reasonless_host = BranchFailure::host_outcome( 'provider_rate_limited' );
		$outer_host      = BranchFailure::host_outcome( 'outer_code', null, null, BranchFailure::host_outcome( 'inner_code' ) );
		$ambiguous       = BranchFailure::ambiguous( FailureReason::LOCK_RELEASE, 'release failed', $inner );
		$outer_ambiguous = BranchFailure::ambiguous( FailureReason::DURABILITY_UNCERTAIN, 'outer ambiguous', $ambiguous );

		self::assertSame( $inner, BranchFailure::find( new RuntimeException( 'outer', 0, new RuntimeException( 'middle', 0, $inner ) ) ) );
		self::assertNull( BranchFailure::find( new RuntimeException( 'plain' ) ) );
		self::assertSame( $inner, BranchFailure::find( new BranchFailure( 'cleanup', FailureReason::CLEANUP_ALSO_FAILED, null, null, false, true, $inner ) ) );
		self::assertSame( $reasonless_host, BranchFailure::find( $reasonless_host ) );
		self::assertSame( $reasonless_host, BranchFailure::find( new BranchFailure( 'cleanup', FailureReason::CLEANUP_ALSO_FAILED, null, null, false, true, $reasonless_host ) ) );
		self::assertSame( $outer_host, BranchFailure::find( $outer_host ) );
		self::assertSame( $ambiguous, BranchFailure::find( $ambiguous ) );
		self::assertSame( FailureReason::LOCK_RELEASE, $ambiguous->reason );
		self::assertSame( $outer_ambiguous, BranchFailure::find( $outer_ambiguous ) );
		self::assertSame( $ambiguous, BranchFailure::find( BranchFailure::host_outcome( 'provider_failed', FailureReason::ZIP_INVALID, null, $ambiguous ) ) );
		self::assertSame( $ambiguous, BranchFailure::find( BranchFailure::host_outcome( 'outer_code', null, null, $ambiguous ) ) );
		self::assertSame( $ambiguous, BranchFailure::find( new BranchFailure( 'cleanup', FailureReason::CLEANUP_ALSO_FAILED, null, null, false, true, $ambiguous ) ) );
		self::assertSame( $ambiguous, BranchFailure::find( new RuntimeException( 'outer runtime', 0, $ambiguous ) ) );

		$with_cleanup = $ambiguous->with_cleanup_failed();
		self::assertSame( array( true, true, FailureReason::LOCK_RELEASE ), array( $with_cleanup->ambiguous, $with_cleanup->cleanup_failed, $with_cleanup->reason ) );
	}

	#[DataProvider( 'invalid_host_outcomes' )]
	public function test_host_outcome_rejects_invalid_outcome_code( string $bad_outcome ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'The branch failure outcome is invalid.' );
		BranchFailure::host_outcome( $bad_outcome );
	}

	/** @return list<array{0:string}> */
	public static function invalid_host_outcomes(): array {
		return array_map( static fn ( string $value ): array => array( $value ), array( 'Already_Managed', 'bad-outcome', '123bad', '', str_repeat( 'a', 65 ), 'a/b' ) );
	}

	public function test_core_execution_result_rejects_non_core_failure_reason(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Core execution failure must use a core FailureReason.' );
		CorePackageExecutionResult::failed( FailureReason::ZIP_INVALID );
	}

	public function test_source_detail_call_sites_use_closed_or_allow_listed_origins(): void {
		$allowed_origins = array( '$header', '$detail', '$required', '$name', '$cause', '$parent_failure', '$result->get_detail()', '$this->detail', '$this->tainted', '$state[\'detail\']', '$this->error_detail( $result )', '$this->closed_detail( $inspected[\'failure\'], ArchiveSafety::PATH_FAILURES )', '$this->closed_detail( $failure, ArchiveSafety::ENTRY_POLICY_FAILURES )', 'self::custody_detail( $failure )', '$custody_refusal_detail', '$failure instanceof \Error ? \'php_error\' : \'exception\'' );
		$origin_calls    = array(
			'BranchFailure'                      => 3,
			'BranchFailure::host_outcome'        => 2,
			'CorePackageExecutionResult::failed' => 1,
			'$this->fail'                        => 2,
			'self::fail_custody'                 => 0,
			'self::invalid_package_source'       => 0,
			'$host->finish'                      => 2,
		);
		$source_failures = ( new ReflectionClassConstant( WordPressCorePackageExecutor::class, 'SOURCE_FAILURES' ) )->getValue();
		self::assertIsArray( $source_failures );

		$checked = 0;
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__ ) . '/src', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( ! $file instanceof SplFileInfo ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Scan local source for detail call sites.
			$source = (string) file_get_contents( $file->getPathname() );
			$length = strlen( $source );

			foreach ( $origin_calls as $call => $index ) {
				$pattern = 'BranchFailure' === $call
					? '/\bnew\s+(?:\\\\?(?:\w+\\\\)*BranchFailure' . ( 1 === preg_match( '/\bclass\s+BranchFailure\b/', $source ) ? '|self|static' : '' ) . ')\s*\(/'
					: '/' . preg_quote( $call, '/' ) . '\s*\(/';
				preg_match_all( $pattern, $source, $matches, PREG_OFFSET_CAPTURE );
				$offset = 0;
				foreach ( $matches[0] as [$matched, $found] ) {
					if ( $found < $offset ) {
						continue;
					}
					$start  = $found + strlen( $matched );
					$depth  = 1;
					$quote  = '';
					$cursor = $start;
					while ( $depth > 0 && $cursor < $length ) {
						$character = $source[ $cursor ];
						if ( '' !== $quote ) {
							$quote = $character === $quote ? '' : $quote;
						} elseif ( "'" === $character || '"' === $character ) {
							$quote = $character;
						} elseif ( '(' === $character ) {
							++$depth;
						} elseif ( ')' === $character ) {
							--$depth;
						}
						++$cursor;
					}
					$offset    = $cursor;
					$arguments = self::split_arguments( substr( $source, $start, $cursor - $start - 1 ) );
					$origin    = $arguments[ $index ] ?? null;
					if ( null === $origin || '' === $origin || 'null' === $origin ) {
						continue;
					}
					++$checked;
					if ( 1 === preg_match( '/\A\'([^\'\\\\]*)\'\z/', $origin, $literal ) ) {
						if ( 'self::invalid_package_source' === $call ) {
							self::assertContains( $literal[1], $source_failures );
						}
						self::assertSame( $literal[1], BranchFailure::screen_detail( $literal[1] ), $file->getFilename() . ': ' . $literal[1] );
						continue;
					}
					if ( in_array( $origin, array( '$headers[\'Requires PHP\']', '$headers[\'Requires at least\']' ), true ) ) {
						self::assertSame( 'ArchiveValidator.php', $file->getFilename() );
						self::assertSame( '$headers[\'Requires PHP\']' === $origin ? 'FailureReason::REQUIRES_NEWER_PHP' : 'FailureReason::REQUIRES_NEWER_WP', $arguments[0] );
						continue;
					}
					self::assertContains( $origin, $allowed_origins, $file->getFilename() . ': ' . $origin );
					preg_match_all( '/\'([^\']*)\'/', $origin, $literals );
					foreach ( $literals[1] as $literal_text ) {
						self::assertSame( $literal_text, BranchFailure::screen_detail( $literal_text ) );
					}
				}
			}
		}
		self::assertGreaterThanOrEqual( 30, $checked );
	}

	public function test_documentation_inventories_and_links_every_failure_reason(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local documentation to keep the vocabulary and its documentation in step.
		$inventory = (string) file_get_contents( dirname( __DIR__ ) . '/docs/failure-reasons.md' );
		foreach ( FailureReason::cases() as $vocabulary ) {
			self::assertStringContainsString( '`' . $vocabulary->value . '`', $inventory );
		}
		foreach ( array( 'README.md', 'AGENTS.md' ) as $document ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local documentation to keep the links in step.
			self::assertStringContainsString( 'docs/failure-reasons.md', (string) file_get_contents( dirname( __DIR__ ) . '/' . $document ), $document );
		}
	}

	/** @return list<string> */
	private static function split_arguments( string $arguments ): array {
		$parts   = array();
		$depth   = 0;
		$quote   = '';
		$current = '';
		foreach ( str_split( $arguments ) as $character ) {
			if ( '' !== $quote ) {
				$quote = $character === $quote ? '' : $quote;
			} elseif ( "'" === $character || '"' === $character ) {
				$quote = $character;
			} elseif ( '(' === $character || '[' === $character ) {
				++$depth;
			} elseif ( ')' === $character || ']' === $character ) {
				--$depth;
			} elseif ( ',' === $character && 0 === $depth ) {
				$parts[] = trim( $current );
				$current = '';
				continue;
			}
			$current .= $character;
		}
		$parts[] = trim( $current );
		return $parts;
	}
}
