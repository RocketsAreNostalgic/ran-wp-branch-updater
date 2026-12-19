<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';

use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedFailureReason;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\ReasonedFailure;

$assert = static function ( bool $actual, string $message ): void {
	if ( ! $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML; preserve the actual failing fixture detail.
		throw new RuntimeException( 'FAIL: ' . $message );
	}
};

foreach ( FailureReason::cases() as $vocabulary ) {
	$assert( 1 === preg_match( '/\A[a-z][a-z0-9_]{0,47}\z/D', $vocabulary->value ), 'reason id is well formed: ' . $vocabulary->value );
}
$assert( count( FailureReason::cases() ) === count( array_unique( array_map( static fn( FailureReason $vocabulary ): string => $vocabulary->value, FailureReason::cases() ) ) ), 'reason ids are unique' );

// Safe detail is kept verbatim.
foreach ( array( 'Requires at least', 'Requires PHP', 'Version', 'Plugin Name', 'incompatible_archive', 'plugin_update_fatal_error_rollback_successful', 'http_404', 'wordpress 6.4.1', '8.4', '6.8.1', '8.4.0-RC1' ) as $safe ) {
	$assert( AdmittedFailureReason::screen_detail( $safe ) === $safe, 'safe detail is kept: ' . $safe );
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
	$assert( null === AdmittedFailureReason::screen_detail( $input ), 'unsafe detail is dropped: ' . $label );
}

// The complete input is screened before it is bounded: a secret that starts past the bound,
// or that straddles it, still drops the whole detail instead of leaving a safe-looking prefix.
$padding = str_repeat( 'a ', 30 );
$assert( null === AdmittedFailureReason::screen_detail( $padding . $digest ), 'a digest after the bound drops the detail' );
$assert( null === AdmittedFailureReason::screen_detail( substr( $padding, 0, 50 ) . $digest ), 'a digest straddling the bound drops the detail' );
$assert( null === AdmittedFailureReason::screen_detail( substr( $padding, 0, 52 ) . '/etc/passwd' ), 'a path after the bound drops the detail' );
$assert( null === AdmittedFailureReason::screen_detail( substr( $padding, 0, 50 ) . 'token=abc' ), 'a credential word after the bound drops the detail' );
$bounded = AdmittedFailureReason::screen_detail( str_repeat( 'archive failed ', 10 ) );
$assert( null !== $bounded && strlen( $bounded ) <= AdmittedFailureReason::MAXIMUM_DETAIL_LENGTH, 'a safe long detail is bounded to 64 characters' );

// The shared screener is by shape, so these are no longer dropped: the closed call-site
// literals and the call-site guard below are the real control, not the screener.
$assert( 'tokenizer_failed' === AdmittedFailureReason::screen_detail( 'tokenizer_failed' ), 'a harmless word that merely contains a credential word is kept' );
$assert( 'session_expired' === AdmittedFailureReason::screen_detail( 'session_expired' ), 'a harmless session word is kept' );
$assert( 'monkey' === AdmittedFailureReason::screen_detail( 'monkey' ), 'a word that only contains key survives' );
$assert( 'key rejected' === AdmittedFailureReason::screen_detail( 'key rejected' ), 'a bare key word is not a shape the shared screener drops' );
$assert( 'abc1234' === AdmittedFailureReason::screen_detail( 'abc1234' ), 'a short hex-looking word is below the shared hex shape' );
$assert( 'plugins..demo' === AdmittedFailureReason::screen_detail( 'plugins..demo' ), 'a dot run without a path separator is not a shape the shared screener drops' );
$assert( 'word word' === AdmittedFailureReason::screen_detail( 'word word' ), 'short repeated words are kept' );
$assert( null === AdmittedFailureReason::screen_detail( str_repeat( 'word ', 20 ) ), 'six or more four-character words in a row look like an application password and are dropped' );
// The caller allow-list also covers text past the 64 byte bound: a disallowed character there drops the whole detail.
$assert( null === AdmittedFailureReason::screen_detail( str_repeat( 'a ', 40 ) . '!' ), 'a disallowed character past the bound drops the detail' );
$assert( null === AdmittedFailureReason::screen_detail( 'plugin (beta)' ), 'a character outside the allow-list that the shared screener accepts is dropped' );
$assert( 'archive failed' === AdmittedFailureReason::screen_detail( '  archive failed  ' ), 'surrounding spaces are trimmed' );

// Every HTTP status detail the provider path can produce survives.
foreach ( range( 100, 599 ) as $http_status ) {
	$http_detail = 'http_' . $http_status;
	$assert( AdmittedFailureReason::screen_detail( $http_detail ) === $http_detail, 'http status detail survives: ' . $http_detail );
}

// Every allow-listed WordPress upgrader error code, custody detail, and ArchiveSafety closed detail survives.
$upgrader_codes  = ( new ReflectionClassConstant( WordPressCorePackageExecutor::class, 'UPGRADER_ERROR_CODES' ) )->getValue();
$custody_details = ( new ReflectionClassConstant( WordPressCorePackageExecutor::class, 'CUSTODY_DETAILS' ) )->getValue();
$assert( is_array( $upgrader_codes ) && count( $upgrader_codes ) >= 43, 'expanded upgrader error code allow-list is present' );
$assert( is_array( $custody_details ) && 3 === count( $custody_details ), 'closed custody detail map is present' );
foreach ( array_merge(
	$upgrader_codes,
	array_values( $custody_details ),
	ArchiveSafety::PATH_FAILURES,
	ArchiveSafety::ENTRY_TYPE_REASONS,
	ArchiveSafety::ENTRY_SIZE_FAILURES,
	array( 'archive_expanded_limit' )
) as $closed_detail ) {
	$assert( is_string( $closed_detail ) && AdmittedFailureReason::screen_detail( $closed_detail ) === $closed_detail, 'closed allow-listed detail survives: ' . (string) $closed_detail );
}

// Shared corpus: the installed rocketsarenostalgic/updater-support copy is the pinned contract (composer.lock binds the tag).
// Every hostile and strict-only entry is dropped through the record and the reasoned failure; every benign entry
// that is inside this package's charset survives as the exact bounded prefix, and every one outside it is dropped.
$corpus_path = dirname( __DIR__ ) . '/vendor/rocketsarenostalgic/updater-support/tests/fixtures/failure-text-corpus.php';
$assert( is_file( $corpus_path ), 'the shared failure-text corpus is installed with the pinned package' );
$corpus = require $corpus_path;
$assert( count( $corpus['hostile'] ) >= 200 && count( $corpus['strict_only'] ) >= 40 && count( $corpus['benign'] ) >= 40, 'the shared corpus has its expected size' );
$through_record = static fn( string $text ): ?string => ( new AdmittedFailureReason( FailureReason::REF_MISMATCH, $text ) )->detail;
$through_stage  = static fn( string $text ): ?string => ( new ReasonedFailure( 'corpus', 'ref_mismatch', $text ) )->detail;
foreach ( array( 'hostile', 'strict_only' ) as $group ) {
	foreach ( $corpus[ $group ] as $label => $text ) {
		$assert( null === AdmittedFailureReason::screen_detail( $text ), $group . ' corpus entry is dropped: ' . $label );
		$assert( null === $through_record( $text ) && null === $through_stage( $text ), $group . ' corpus entry is dropped through the record and reasoned failure: ' . $label );
	}
}
$survivors = 0;
foreach ( $corpus['benign'] as $label => $text ) {
	$inside = 1 === preg_match( '/\A[A-Za-z0-9 ._-]+\z/D', $text );
	$expect = $inside ? rtrim( substr( $text, 0, AdmittedFailureReason::MAXIMUM_DETAIL_LENGTH ) ) : null;
	$assert( AdmittedFailureReason::screen_detail( $text ) === $expect, 'benign corpus entry is kept or dropped by the allow-list: ' . $label );
	$assert( $through_record( $text ) === $expect && $through_stage( $text ) === $expect, 'benign corpus entry through the record and reasoned failure: ' . $label );
	$survivors += $inside ? 1 : 0;
}
$assert( $survivors >= 30, 'the allow-list keeps the benign corpus entries it can represent (' . $survivors . ')' );

// Reason values are validated against the closed list.
$failure = new AdmittedBranchStageFailure( 'archive_integrity_failed', 'zip_invalid', 'Requires PHP' );
$assert( 'archive_integrity_failed' === $failure->outcome_code && 'archive_integrity_failed' === $failure->getMessage(), 'stage failure keeps its outcome and message' );
$assert( 'zip_invalid' === $failure->reason && 'Requires PHP' === $failure->detail, 'stage failure carries reason and detail' );
$assert( ( new ReflectionClass( $failure ) )->isSubclassOf( RuntimeException::class ), 'stage failure remains a RuntimeException' );
$plain = new AdmittedBranchStageFailure( 'provider_failed' );
$assert( null === $plain->reason && null === $plain->detail && null === $plain->as_reason(), 'stage failure reason is optional' );
foreach ( array( 'Zip_Invalid', 'unknown_reason', 'zip-invalid', '', str_repeat( 'a', 49 ), 'wp_error:copy_failed' ) as $bad_reason ) {
	try {
		new AdmittedBranchStageFailure( 'provider_failed', $bad_reason );
		$assert( false, 'an unknown reason must be rejected: ' . $bad_reason );
	} catch ( InvalidArgumentException $expected ) {
		$assert( 'The failure reason is not in the closed list.' === $expected->getMessage(), 'unknown reason is rejected with a fixed message' );
	}
}
$leaky = new AdmittedBranchStageFailure( 'provider_failed', 'ref_mismatch', '/home/demo/.ssh/id_rsa' );
$assert( 'ref_mismatch' === $leaky->reason && null === $leaky->detail, 'an unsafe detail is dropped while the reason survives' );
$assert( 'ref_mismatch' === $leaky->as_reason()?->reason->value && null === $leaky->as_reason()->detail, 'the derived record carries no unsafe detail' );

// The record screens every detail, whichever way it is built.
$record = new AdmittedFailureReason( FailureReason::REF_MISMATCH, '/etc/passwd', false );
$assert( null === $record->detail && ! $record->cleanup_failed, 'the record screens detail cleanly' );
$record = $record->with_cleanup();
$assert( null === $record->detail && $record->cleanup_failed, 'with_cleanup preserves the reason and detail while flagging cleanup_failed' );

// Chain lookup.
$inner = new ReasonedFailure( 'inner', 'zip_invalid' );
$outer = new RuntimeException( 'outer', 0, new RuntimeException( 'middle', 0, $inner ) );
$assert( ReasonedFailure::find( $outer ) === $inner, 'find returns the nearest reasoned failure in the chain' );
$assert( null === ReasonedFailure::find( new RuntimeException( 'plain' ) ), 'find returns null without a reasoned failure' );

// Call-site guard: every detail origin in src/ is a closed literal or an explicitly allow-listed expression.
// A new site that passes anything else (for example message text) fails here until it is reviewed.
$allowed_origins = array(
	'$header',
	'$detail',
	'$required',
	'$name',
	'$changed',
	'$parent_failure',
	'$result->get_detail()',
	'$this->detail',
	'$this->reason?->detail',
	'$this->error_detail( $result )',
	'self::custody_detail( $failure )',
	'$failure instanceof \Error ? \'php_error\' : \'exception\'',
);
// Argument index of the detail for each constructor, factory or wrapper helper. Class names match
// `new X(` however it is qualified; subclasses found in src/ and `new self(` / `new static(` inside a
// tracked class are covered too.
$origin_calls = array(
	'ReasonedFailure'                    => 2,
	'AdmittedBranchStageFailure'         => 2,
	'AdmittedFailureReason'              => 1,
	'CorePackageExecutionResult::failed' => 1,
	'$this->fail'                        => 2,
	'self::invalid_package_source'       => 0,
);
$class_calls  = array( 'ReasonedFailure', 'AdmittedBranchStageFailure', 'AdmittedFailureReason' );
$src_files    = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__ ) . '/src', FilesystemIterator::SKIP_DOTS ) ) as $source_file ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Scan local source for detail call sites.
	$src_files[ $source_file->getPathname() ] = (string) file_get_contents( $source_file->getPathname() );
}
do {
	$grew = false;
	foreach ( $src_files as $source_text ) {
		if ( 1 === preg_match( '/\bclass\s+(\w+)\s+extends\s+\\\\?(?:\w+\\\\)*(' . implode( '|', $class_calls ) . ')\b/', $source_text, $subclass ) && ! in_array( $subclass[1], $class_calls, true ) ) {
			$class_calls[]                = $subclass[1];
			$origin_calls[ $subclass[1] ] = $origin_calls[ $subclass[2] ];
			$grew                         = true;
		}
	}
} while ( $grew );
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
					$assert( in_array( $literal[1], ( new ReflectionClassConstant( WordPressCorePackageExecutor::class, 'SOURCE_FAILURES' ) )->getValue(), true ), 'invalid_package_source takes only a SOURCE_FAILURES cause: ' . $literal[1] );
				}
				$assert( AdmittedFailureReason::screen_detail( $literal[1] ) === $literal[1], $file->getFilename() . ': literal detail survives the screen: ' . $literal[1] );
				continue;
			}
			if ( in_array( $origin, array( '$headers[\'Requires PHP\']', '$headers[\'Requires at least\']' ), true ) ) {
				$expected_reason = '$headers[\'Requires PHP\']' === $origin ? 'self::CODE_REQUIRES_NEWER_PHP' : 'self::CODE_REQUIRES_NEWER_WP';
				$assert( 'ArchiveValidator.php' === $file->getFilename() && $expected_reason === $arguments[0], $file->getFilename() . ': header version detail is only allowed on incompatibility rejections: ' . $origin );
				continue;
			}
			$assert( in_array( $origin, $allowed_origins, true ), $file->getFilename() . ': detail origin is not allow-listed: ' . $origin );
			preg_match_all( '/\'([^\']*)\'/', $origin, $literals );
			foreach ( $literals[1] as $literal_text ) {
				$assert( AdmittedFailureReason::screen_detail( $literal_text ) === $literal_text, 'allow-listed literal survives the screen: ' . $literal_text );
			}
		}
	}
}
$assert( $checked >= 28, 'the call-site guard found the detail call sites (' . $checked . ')' );

// The documentation names every reason, and is linked from the README and agent guidance.
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local documentation to keep the vocabulary and its documentation in step.
$inventory = (string) file_get_contents( dirname( __DIR__ ) . '/docs/failure-reasons.md' );
foreach ( FailureReason::cases() as $vocabulary ) {
	$assert( str_contains( $inventory, '`' . $vocabulary->value . '`' ), 'the failure reasons page documents ' . $vocabulary->value );
}
foreach ( array( 'README.md', 'AGENTS.md' ) as $document ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local documentation to keep the links in step.
	$assert( str_contains( (string) file_get_contents( dirname( __DIR__ ) . '/' . $document ), 'docs/failure-reasons.md' ), $document . ' links the failure reasons page' );
}

echo "PASS failure detail screening and reason vocabulary\n";
