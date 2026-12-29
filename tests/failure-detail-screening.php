<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
/**
 * Standalone failure-detail screening, corpus redaction, allow-list, and doc-parity proofs.
 *
 * Verifies FailureText::strict() raw-before-truncation screening, closed UPGRADER_ERROR_CODES
 * and ArchiveSafety detail allow-lists, source call-site origins, and docs/failure-reasons.md parity.
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';

use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;

foreach ( FailureReason::cases() as $vocabulary ) {
	TestWorkspace::assert_that( 1 === preg_match( '/\A[a-z][a-z0-9_]{0,47}\z/D', $vocabulary->value ), 'reason id is well formed: ' . $vocabulary->value );
}
TestWorkspace::assert_that( count( FailureReason::cases() ) === count( array_unique( array_map( static fn( FailureReason $vocabulary ): string => $vocabulary->value, FailureReason::cases() ) ) ), 'reason ids are unique' );
TestWorkspace::assert_that( null === FailureReason::tryFrom( 'journal_uncertain' ), 'dead journal_uncertain reason is removed' );
TestWorkspace::assert_that( 16 === count( Outcome::cases() ), 'Outcome enum defines all 16 runner-owned outcomes' );
foreach ( Outcome::cases() as $outcome_case ) {
	TestWorkspace::assert_that( 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $outcome_case->value ), 'outcome id is well formed: ' . $outcome_case->value );
}

// Safe detail is kept verbatim.
foreach ( array( 'Requires at least', 'Requires PHP', 'Version', 'Plugin Name', 'Template', 'incompatible_archive', 'plugin_update_fatal_error_rollback_successful', 'http_404', 'wordpress 6.4.1', '8.4', '6.8.1', '8.4.0-RC1' ) as $safe ) {
	TestWorkspace::assert_that( BranchFailure::screen_detail( $safe ) === $safe, 'safe detail is kept: ' . $safe );
}

// Unsafe detail is dropped whole, never redacted or partly kept.
$digest = 'da39a3ee5e6b4b0d3255bfef95601890afd80709';
$unsafe = array(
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
);
foreach ( $unsafe as $label => $input ) {
	TestWorkspace::assert_that( null === BranchFailure::screen_detail( $input ), 'unsafe detail is dropped: ' . $label );
}

// The complete input is screened before it is bounded.
$padding = str_repeat( 'a ', 30 );
TestWorkspace::assert_that( null === BranchFailure::screen_detail( $padding . $digest ), 'a digest after the bound drops the detail' );
TestWorkspace::assert_that( null === BranchFailure::screen_detail( substr( $padding, 0, 50 ) . $digest ), 'a digest straddling the bound drops the detail' );
TestWorkspace::assert_that( null === BranchFailure::screen_detail( substr( $padding, 0, 52 ) . '/etc/passwd' ), 'a path after the bound drops the detail' );
TestWorkspace::assert_that( null === BranchFailure::screen_detail( substr( $padding, 0, 50 ) . 'token=abc' ), 'a credential word after the bound drops the detail' );
$bounded = BranchFailure::screen_detail( str_repeat( 'archive failed ', 10 ) );
TestWorkspace::assert_that( null !== $bounded && strlen( $bounded ) <= BranchFailure::MAXIMUM_DETAIL_LENGTH, 'a safe long detail is bounded to 64 characters' );

TestWorkspace::assert_that( 'tokenizer_failed' === BranchFailure::screen_detail( 'tokenizer_failed' ), 'a harmless word that merely contains a credential word is kept' );
TestWorkspace::assert_that( 'session_expired' === BranchFailure::screen_detail( 'session_expired' ), 'a harmless session word is kept' );
TestWorkspace::assert_that( 'monkey' === BranchFailure::screen_detail( 'monkey' ), 'a word that only contains key survives' );
TestWorkspace::assert_that( 'key rejected' === BranchFailure::screen_detail( 'key rejected' ), 'a bare key word is not a shape the shared screener drops' );
TestWorkspace::assert_that( 'abc1234' === BranchFailure::screen_detail( 'abc1234' ), 'a short hex-looking word is below the shared hex shape' );
TestWorkspace::assert_that( 'plugins..demo' === BranchFailure::screen_detail( 'plugins..demo' ), 'a dot run without a path separator is not a shape the shared screener drops' );
TestWorkspace::assert_that( 'word word' === BranchFailure::screen_detail( 'word word' ), 'short repeated words are kept' );
TestWorkspace::assert_that( null === BranchFailure::screen_detail( str_repeat( 'word ', 20 ) ), 'six or more four-character words in a row look like an application password and are dropped' );
TestWorkspace::assert_that( null === BranchFailure::screen_detail( str_repeat( 'a ', 40 ) . '!' ), 'a disallowed character past the bound drops the detail' );
TestWorkspace::assert_that( null === BranchFailure::screen_detail( 'plugin (beta)' ), 'a character outside the allow-list that the shared screener accepts is dropped' );
TestWorkspace::assert_that( 'archive failed' === BranchFailure::screen_detail( '  archive failed  ' ), 'surrounding spaces are trimmed' );

foreach ( range( 100, 599 ) as $http_status ) {
	$http_detail = 'http_' . $http_status;
	TestWorkspace::assert_that( BranchFailure::screen_detail( $http_detail ) === $http_detail, 'http status detail survives: ' . $http_detail );
}

$upgrader_codes  = ( new ReflectionClassConstant( WordPressCorePackageExecutor::class, 'UPGRADER_ERROR_CODES' ) )->getValue();
$custody_details = ( new ReflectionClassConstant( WordPressCorePackageExecutor::class, 'CUSTODY_DETAILS' ) )->getValue();
TestWorkspace::assert_that( is_array( $upgrader_codes ) && count( $upgrader_codes ) >= 43, 'expanded upgrader error code allow-list is present' );
TestWorkspace::assert_that( is_array( $custody_details ) && 3 === count( $custody_details ), 'closed custody detail map is present' );
foreach ( array_merge(
	$upgrader_codes,
	array_values( $custody_details ),
	ArchiveSafety::PATH_FAILURES,
	ArchiveSafety::ENTRY_TYPE_REASONS,
	ArchiveSafety::ENTRY_SIZE_FAILURES,
	array( 'archive_expanded_limit' )
) as $closed_detail ) {
	TestWorkspace::assert_that( is_string( $closed_detail ) && BranchFailure::screen_detail( $closed_detail ) === $closed_detail, 'closed allow-listed detail survives: ' . (string) $closed_detail );
}

// Shared failure-text corpus from pinned rocketsarenostalgic/updater-support.
$corpus_path = dirname( __DIR__ ) . '/vendor/rocketsarenostalgic/updater-support/tests/fixtures/failure-text-corpus.php';
TestWorkspace::assert_that( is_file( $corpus_path ), 'the shared failure-text corpus is installed with the pinned package' );
$corpus = require $corpus_path;
TestWorkspace::assert_that( count( $corpus['hostile'] ) >= 200 && count( $corpus['strict_only'] ) >= 40 && count( $corpus['benign'] ) >= 40, 'the shared corpus has its expected size' );
$through_failure = static fn( string $text ): ?string => ( new BranchFailure( 'corpus', FailureReason::REF_MISMATCH, null, $text ) )->detail;
$through_core    = static fn( string $text ): ?string => CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED, $text )->get_detail();
foreach ( array( 'hostile', 'strict_only' ) as $group ) {
	foreach ( $corpus[ $group ] as $label => $text ) {
		TestWorkspace::assert_that( null === BranchFailure::screen_detail( $text ), $group . ' corpus entry is dropped: ' . $label );
		TestWorkspace::assert_that( null === $through_failure( $text ) && null === $through_core( $text ), $group . ' corpus entry is dropped through BranchFailure and CorePackageExecutionResult: ' . $label );
	}
}
$survivors = 0;
foreach ( $corpus['benign'] as $label => $text ) {
	$inside = 1 === preg_match( '/\A[A-Za-z0-9 ._-]+\z/D', $text );
	$expect = $inside ? rtrim( substr( $text, 0, BranchFailure::MAXIMUM_DETAIL_LENGTH ) ) : null;
	TestWorkspace::assert_that( BranchFailure::screen_detail( $text ) === $expect, 'benign corpus entry is kept or dropped by the allow-list: ' . $label );
	TestWorkspace::assert_that( $through_failure( $text ) === $expect && $through_core( $text ) === $expect, 'benign corpus entry through BranchFailure and CorePackageExecutionResult: ' . $label );
	$survivors += $inside ? 1 : 0;
}
TestWorkspace::assert_that( $survivors >= 30, 'the allow-list keeps the benign corpus entries it can represent (' . $survivors . ')' );

// BranchFailure outcome validation, host_outcome pass-through, ambiguous preservation, and chain lookup.
$runner_outcome = BranchFailure::host_outcome( 'archive_integrity_failed', FailureReason::ZIP_INVALID, 'Requires PHP' );
TestWorkspace::assert_that( Outcome::ARCHIVE_INTEGRITY_FAILED === $runner_outcome->outcome && FailureReason::ZIP_INVALID === $runner_outcome->reason && 'Requires PHP' === $runner_outcome->detail, 'runner-owned code normalizes to Outcome enum' );
$host_only = BranchFailure::host_outcome( 'already_managed', null, '/home/demo/.ssh/id_rsa' );
TestWorkspace::assert_that( 'already_managed' === $host_only->outcome && null === $host_only->reason && null === $host_only->detail, 'host outcome stays string while unsafe detail is dropped' );
foreach ( array( 'Already_Managed', 'bad-outcome', '123bad', '', str_repeat( 'a', 65 ), 'a/b' ) as $bad_outcome ) {
	$expected = TestWorkspace::assert_throws( static fn () => BranchFailure::host_outcome( $bad_outcome ), InvalidArgumentException::class, 'invalid host outcome must be rejected: ' . $bad_outcome );
	TestWorkspace::assert_that( 'The branch failure outcome is invalid.' === $expected->getMessage(), 'invalid host outcome throws fixed InvalidArgumentException' );
}
$non_core = TestWorkspace::assert_throws( static fn () => CorePackageExecutionResult::failed( FailureReason::ZIP_INVALID ), InvalidArgumentException::class, 'non-core FailureReason must be rejected by CorePackageExecutionResult::failed()' );
TestWorkspace::assert_that( 'Core execution failure must use a core FailureReason.' === $non_core->getMessage(), 'CorePackageExecutionResult rejects non-core FailureReason' );

$inner = new BranchFailure( 'inner', FailureReason::ZIP_INVALID );
$outer = new RuntimeException( 'outer', 0, new RuntimeException( 'middle', 0, $inner ) );
TestWorkspace::assert_that( BranchFailure::find( $outer ) === $inner, 'find returns the nearest BranchFailure in the chain' );
TestWorkspace::assert_that( null === BranchFailure::find( new RuntimeException( 'plain' ) ), 'find returns null without a BranchFailure' );
$cleanup_wrapper = new BranchFailure( 'cleanup', FailureReason::CLEANUP_ALSO_FAILED, null, null, false, true, $inner );
TestWorkspace::assert_that( BranchFailure::find( $cleanup_wrapper ) === $inner, 'non-ambiguous find walks past CLEANUP_ALSO_FAILED to primary cause' );
$reasonless_host = BranchFailure::host_outcome( 'provider_rate_limited' );
TestWorkspace::assert_that( BranchFailure::find( $reasonless_host ) === $reasonless_host, 'find treats reason-less host_outcome as primary failure' );
$cleanup_wrapping_host = new BranchFailure( 'cleanup', FailureReason::CLEANUP_ALSO_FAILED, null, null, false, true, $reasonless_host );
TestWorkspace::assert_that( BranchFailure::find( $cleanup_wrapping_host ) === $reasonless_host, 'non-ambiguous find walks past CLEANUP_ALSO_FAILED to reason-less host_outcome' );
$outer_host = BranchFailure::host_outcome( 'outer_code', null, null, BranchFailure::host_outcome( 'inner_code' ) );
TestWorkspace::assert_that( BranchFailure::find( $outer_host ) === $outer_host, 'outer non-ambiguous host_outcome takes precedence over inner host_outcome' );
$ambiguous = BranchFailure::ambiguous( FailureReason::LOCK_RELEASE, 'release failed', $inner );
TestWorkspace::assert_that( BranchFailure::find( $ambiguous ) === $ambiguous && FailureReason::LOCK_RELEASE === $ambiguous->reason, 'ambiguous failure preserves its own reason over previous' );
$outer_ambiguous = BranchFailure::ambiguous( FailureReason::DURABILITY_UNCERTAIN, 'outer ambiguous', $ambiguous );
TestWorkspace::assert_that( BranchFailure::find( $outer_ambiguous ) === $outer_ambiguous, 'outer ambiguous failure takes precedence over inner ambiguous failure' );
$host_wrapping_ambig = BranchFailure::host_outcome( 'provider_failed', FailureReason::ZIP_INVALID, null, $ambiguous );
TestWorkspace::assert_that( BranchFailure::find( $host_wrapping_ambig ) === $ambiguous, 'ambiguous failure takes precedence over non-ambiguous outer host_outcome wrapper' );
$reasonless_host_wrapping_ambig = BranchFailure::host_outcome( 'outer_code', null, null, $ambiguous );
TestWorkspace::assert_that( BranchFailure::find( $reasonless_host_wrapping_ambig ) === $ambiguous, 'ambiguous failure takes precedence over reason-less outer host_outcome wrapper' );
$cleanup_wrapping_ambig = new BranchFailure( 'cleanup', FailureReason::CLEANUP_ALSO_FAILED, null, null, false, true, $ambiguous );
TestWorkspace::assert_that( BranchFailure::find( $cleanup_wrapping_ambig ) === $ambiguous, 'ambiguous failure takes precedence over outer CLEANUP_ALSO_FAILED wrapper' );
$runtime_wrapping_ambig = new RuntimeException( 'outer runtime', 0, $ambiguous );
TestWorkspace::assert_that( BranchFailure::find( $runtime_wrapping_ambig ) === $ambiguous, 'ambiguous failure is found through plain RuntimeException wrapper' );
$with_cleanup = $ambiguous->with_cleanup_failed();
TestWorkspace::assert_that( $with_cleanup->ambiguous && $with_cleanup->cleanup_failed && FailureReason::LOCK_RELEASE === $with_cleanup->reason, 'with_cleanup_failed preserves ambiguity and reason' );

// Call-site guard: every detail origin in src/ is a closed literal or an explicitly allow-listed expression.
$allowed_origins = array(
	'$header',
	'$detail',
	'$required',
	'$name',
	'$cause',
	'$parent_failure',
	'$result->get_detail()',
	'$this->detail',
	'$this->tainted',
	'$state[\'detail\']',
	'$this->error_detail( $result )',
	'$this->closed_detail( $inspected[\'failure\'], ArchiveSafety::PATH_FAILURES )',
	'$this->closed_detail( $failure, ArchiveSafety::ENTRY_POLICY_FAILURES )',
	'self::custody_detail( $failure )',
	'$custody_refusal_detail',
	'$failure instanceof \Error ? \'php_error\' : \'exception\'',
);
$origin_calls    = array(
	'BranchFailure'                      => 3,
	'BranchFailure::host_outcome'        => 2,
	'CorePackageExecutionResult::failed' => 1,
	'$this->fail'                        => 2,
	'self::fail_custody'                 => 0,
	'self::invalid_package_source'       => 0,
	'$host->finish'                      => 2,
);
$class_calls     = array( 'BranchFailure' );
$src_files       = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__ ) . '/src', FilesystemIterator::SKIP_DOTS ) ) as $source_file ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Scan local source for detail call sites.
	$src_files[ $source_file->getPathname() ] = (string) file_get_contents( $source_file->getPathname() );
}
$split   = static function ( string $arguments ): array {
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
};
$checked = 0;
foreach ( $src_files as $source_path => $source ) {
	$file = new SplFileInfo( $source_path );
	foreach ( $origin_calls as $call => $index ) {
		$length = strlen( $source );
		if ( in_array( $call, $class_calls, true ) ) {
			$pattern = '/\bnew\s+(?:\\\\?(?:\w+\\\\)*' . preg_quote( $call, '/' ) . ( 1 === preg_match( '/\bclass\s+' . preg_quote( $call, '/' ) . '\b/', $source ) ? '|self|static' : '' ) . ')\s*\(/';
		} else {
			$pattern = '/' . preg_quote( $call, '/' ) . '\s*\(/';
		}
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
			$arguments = $split( substr( $source, $start, $cursor - $start - 1 ) );
			$origin    = $arguments[ $index ] ?? null;
			if ( null === $origin || '' === $origin || 'null' === $origin ) {
				continue;
			}
			++$checked;
			if ( 1 === preg_match( '/\A\'([^\'\\\\]*)\'\z/', $origin, $literal ) ) {
				if ( 'self::invalid_package_source' === $call ) {
					TestWorkspace::assert_that( in_array( $literal[1], ( new ReflectionClassConstant( WordPressCorePackageExecutor::class, 'SOURCE_FAILURES' ) )->getValue(), true ), 'invalid_package_source takes only a SOURCE_FAILURES cause: ' . $literal[1] );
				}
				TestWorkspace::assert_that( BranchFailure::screen_detail( $literal[1] ) === $literal[1], $file->getFilename() . ': literal detail survives the screen: ' . $literal[1] );
				continue;
			}
			if ( in_array( $origin, array( '$headers[\'Requires PHP\']', '$headers[\'Requires at least\']' ), true ) ) {
				$expected_reason = '$headers[\'Requires PHP\']' === $origin ? 'FailureReason::REQUIRES_NEWER_PHP' : 'FailureReason::REQUIRES_NEWER_WP';
				TestWorkspace::assert_that( 'ArchiveValidator.php' === $file->getFilename() && $expected_reason === $arguments[0], $file->getFilename() . ': header version detail is only allowed on incompatibility rejections: ' . $origin );
				continue;
			}
			TestWorkspace::assert_that( in_array( $origin, $allowed_origins, true ), $file->getFilename() . ': detail origin is not allow-listed: ' . $origin );
			preg_match_all( '/\'([^\']*)\'/', $origin, $literals );
			foreach ( $literals[1] as $literal_text ) {
				TestWorkspace::assert_that( BranchFailure::screen_detail( $literal_text ) === $literal_text, 'allow-listed literal survives the screen: ' . $literal_text );
			}
		}
	}
}
TestWorkspace::assert_that( $checked >= 30, 'the call-site guard found the detail call sites (' . $checked . ')' );

// The documentation names every reason, and is linked from the README and agent guidance.
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local documentation to keep the vocabulary and its documentation in step.
$inventory = (string) file_get_contents( dirname( __DIR__ ) . '/docs/failure-reasons.md' );
foreach ( FailureReason::cases() as $vocabulary ) {
	TestWorkspace::assert_that( str_contains( $inventory, '`' . $vocabulary->value . '`' ), 'the failure reasons page documents ' . $vocabulary->value );
}
foreach ( array( 'README.md', 'AGENTS.md' ) as $document ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local documentation to keep the links in step.
	TestWorkspace::assert_that( str_contains( (string) file_get_contents( dirname( __DIR__ ) . '/' . $document ), 'docs/failure-reasons.md' ), $document . ' links the failure reasons page' );
}

echo "PASS failure detail screening and reason vocabulary\n";
