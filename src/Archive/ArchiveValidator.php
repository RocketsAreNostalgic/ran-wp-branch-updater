<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Archive;

use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\RuntimeVersion;
use RAN\UpdaterSupport\V1\WordPressHeaders;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use ZipArchive;

/** Inspects the exact local ZIP archive before WordPress receives it. */
final class ArchiveValidator {
	private const MAX_HEADER_VALUE_BYTES = 500;

	/**
	 * Validate archive structure, safety caps, package identity, headers, and compatibility in one pass.
	 *
	 * @return array{expanded:int,expected_version:string,requires_php:?string,theme_template:?string}
	 * @throws BranchFailure When the archive fails any safety, identity, header, or compatibility check.
	 */
	public function validate(
		string $path,
		BranchTarget $target,
		int $compressed_limit,
		int $expanded_limit,
		string $wordpress_version,
		string $php_version = PHP_VERSION
	): array {
		if ( ! class_exists( ZipArchive::class ) ) {
			$this->fail( FailureReason::ZIP_UNAVAILABLE, 'The ZIP extension is unavailable.' );
		}
		clearstatcache( true, $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrent removal or unreadable path fails closed as an invalid ZIP rather than compressed-size overflow.
		$compressed_size = is_file( $path ) && is_readable( $path ) ? @filesize( $path ) : false;
		if ( false === $compressed_size || $compressed_size < 1 ) {
			$this->fail( FailureReason::ZIP_INVALID, 'The archive is not a readable ZIP file.' );
		}
		if ( $compressed_size > $compressed_limit ) {
			$this->fail( FailureReason::COMPRESSED_TOO_LARGE, 'The archive size is invalid.' );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::RDONLY ) ) {
			$this->fail( FailureReason::ZIP_INVALID, 'The archive is not a readable ZIP file.' );
		}
		try {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive::$numFiles is an externally imposed extension property.
			$count_failure = ArchiveSafety::entry_count_failure( $zip->numFiles );
			if ( null !== $count_failure ) {
				$this->fail( 'archive_empty' === $count_failure ? FailureReason::LAYOUT_INVALID : FailureReason::ENTRY_LIMIT, 'archive_empty' === $count_failure ? 'The archive does not contain a package.' : 'The archive exceeds the entry limit.' );
			}
			$entries           = array();
			$seen_keys         = array();
			$collision_entries = array();
			$root              = null;
			$expanded          = 0;
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive::$numFiles is an externally imposed extension property.
			for ( $index = 0; $index < $zip->numFiles; ++$index ) {
				$stat = $zip->statIndex( $index, ZipArchive::FL_UNCHANGED );
				if ( false === $stat || ! is_string( $stat['name'] ?? null ) || ! is_int( $stat['size'] ?? null ) || $stat['size'] < 0
					|| ! is_int( $stat['comp_size'] ?? null ) || $stat['comp_size'] < 0 || ! is_int( $stat['crc'] ?? null )
					|| ! is_int( $stat['encryption_method'] ?? null ) || $stat['encryption_method'] < 0 ) {
					$this->fail( FailureReason::ENTRY_INVALID, 'The archive contains invalid entry metadata.' );
				}
				$inspected = ArchiveSafety::inspect_path( $stat['name'], true );
				if ( null === $inspected['entry'] ) {
					$this->fail( FailureReason::PATH_UNSAFE, 'The archive contains an unsafe path.', $this->closed_detail( $inspected['failure'], ArchiveSafety::PATH_FAILURES ) );
				}
				$normalized    = $inspected['entry']['path'];
				$is_directory  = $inspected['entry']['directory'];
				$collision_key = self::collision_key( $normalized );
				if ( null === $collision_key ) {
					$this->fail( FailureReason::PATH_UNSAFE, 'The archive contains an unsafe path.', 'path_unsafe_character' );
				}
				if ( isset( $entries[ $normalized ] ) || isset( $seen_keys[ $collision_key ] ) ) {
					$this->fail( FailureReason::PATH_COLLISION, 'The archive contains duplicate paths.' );
				}
				$seen_keys[ $collision_key ] = true;
				$entries[ $normalized ]      = array(
					'index'     => $index,
					'directory' => $is_directory,
				);
				$collision_entries[]         = array(
					'path'      => $collision_key,
					'directory' => $is_directory,
				);
				$entry_root                  = explode( '/', $normalized, 2 )[0];
				$root                      ??= $entry_root;
				if ( ! hash_equals( $root, $entry_root ) ) {
					$this->fail( FailureReason::LAYOUT_INVALID, 'The archive must contain one package root.' );
				}
				$this->assert_safe_entry_type( $zip, $index, $stat['encryption_method'], $is_directory );
				$this->assert_entry_policy( $stat, $is_directory, $expanded_limit - $expanded );
				$expanded += $stat['size'];
				$this->verify_entry_contents( $zip, $index, $stat['size'], $stat['crc'], $expanded_limit );
			}
			if ( null === $root ) {
				$this->fail( FailureReason::LAYOUT_INVALID, 'The archive does not contain a package.' );
			}
			if ( null !== ArchiveSafety::collision_failure( $collision_entries ) ) {
				$this->fail( FailureReason::PATH_COLLISION, 'The archive contains conflicting paths.' );
			}
			return array( 'expanded' => $expanded ) + $this->assert_package_identity( $zip, $target, $entries, $root, $wordpress_version, $php_version );
		} finally {
			$zip->close();
		}
	}

	/** Fold an archive path to a case- and canonical-normalization-insensitive collision key. */
	private static function collision_key( string $path ): ?string {
		if ( 0 === preg_match( '/[^\x00-\x7f]/', $path ) ) {
			return strtolower( $path );
		}
		$has_normalizer = class_exists( \Normalizer::class );
		if ( $has_normalizer ) {
			$normalized = \Normalizer::normalize( $path, \Normalizer::FORM_D );
			if ( ! is_string( $normalized ) ) {
				return null;
			}
		} else {
			if ( 0 !== preg_match( '/[\p{M}\x{0374}\x{037E}\x{0387}\x{0958}-\x{095F}\x{09DC}-\x{09DF}\x{0A33}\x{0A36}\x{0A59}-\x{0A5B}\x{0A5E}\x{0B5C}\x{0B5D}\x{0F43}\x{0F4D}\x{0F52}\x{0F57}\x{0F5C}\x{0F69}\x{1100}-\x{11FF}\x{1F71}\x{1F73}\x{1F75}\x{1F77}\x{1F79}\x{1F7B}\x{1F7D}\x{1FBB}\x{1FBE}\x{1FC9}\x{1FCB}\x{1FD3}\x{1FDB}\x{1FE3}\x{1FEB}\x{1FEE}\x{1FEF}\x{1FF9}\x{1FFB}\x{1FFD}\x{2000}\x{2001}\x{2126}\x{212A}\x{212B}\x{2329}\x{232A}\x{2ADC}\x{F900}-\x{FAFF}\x{FB1D}-\x{FB4E}\x{16D63}\x{16D67}-\x{16D6A}\x{1D15E}-\x{1D164}\x{1D1BB}-\x{1D1C0}\x{2F800}-\x{2FA1F}]/u', $path ) ) {
				return null;
			}
			$normalized = $path;
		}
		if ( ! function_exists( 'mb_convert_case' ) ) {
			return null;
		}
		$folded = mb_convert_case( $normalized, MB_CASE_FOLD, 'UTF-8' );
		if ( $has_normalizer ) {
			$folded = \Normalizer::normalize( $folded, \Normalizer::FORM_C );
			if ( ! is_string( $folded ) ) {
				return null;
			}
		}
		return substr_count( $folded, '/' ) === substr_count( $path, '/' ) ? $folded : null;
	}

	private function assert_safe_entry_type( ZipArchive $zip, int $index, int $encryption_method, bool $named_directory ): void {
		if ( ZipArchive::EM_NONE !== $encryption_method ) {
			$this->fail( FailureReason::ENTRY_ENCRYPTED, 'Encrypted archive entries are unsupported.' );
		}
		$operations = 0;
		$attributes = 0;
		$available  = $zip->getExternalAttributesIndex( $index, $operations, $attributes, ZipArchive::FL_UNCHANGED );
		$failure    = ArchiveSafety::entry_type_reason( $available ? $operations : null, $available ? $attributes : null, $named_directory );
		if ( null === $failure ) {
			return;
		}
		$detail = $this->closed_detail( $failure, ArchiveSafety::ENTRY_TYPE_REASONS );
		if ( 'entry_metadata_unavailable' === $failure || 'entry_type_mismatch' === $failure ) {
			$this->fail( FailureReason::ENTRY_INVALID, 'The archive contains invalid entry metadata.', $detail );
		}
		$this->fail( FailureReason::ENTRY_UNSUPPORTED, 'The archive contains a link or device entry.', $detail );
	}

	/** @param array<string,mixed> $stat */
	private function assert_entry_policy( array $stat, bool $is_directory, int $remaining_expanded_bytes ): void {
		$failure = ArchiveSafety::entry_policy_failure( $stat, $is_directory, max( 0, $remaining_expanded_bytes ) );
		if ( null === $failure ) {
			return;
		}
		match ( $failure ) {
			'entry_policy_metadata_invalid' => $this->fail( FailureReason::ENTRY_INVALID, 'The archive contains invalid entry metadata.' ),
			'entry_encrypted'               => $this->fail( FailureReason::ENTRY_ENCRYPTED, 'Encrypted archive entries are unsupported.' ),
			'entry_size_invalid'            => $this->fail( FailureReason::ENTRY_INVALID, 'The archive contains invalid entry metadata.', 'entry_size_invalid' ),
			'entry_directory_payload'       => $this->fail( FailureReason::ARCHIVE_CORRUPT, 'The archive contains unreadable entry data.', 'entry_directory_payload' ),
			default                         => $this->fail( FailureReason::EXPANDED_TOO_LARGE, 'The archive exceeds the expanded-size limit.', $this->closed_detail( $failure, ArchiveSafety::ENTRY_POLICY_FAILURES ) ),
		};
	}

	private function verify_entry_contents( ZipArchive $zip, int $index, int $expected_size, int $expected_crc, int $expanded_limit ): void {
		$stream = $zip->getStreamIndex( $index, ZipArchive::FL_UNCHANGED );
		if ( false === $stream ) {
			$this->fail( FailureReason::ARCHIVE_CORRUPT, 'The archive contains unreadable entry data.' );
		}
		$read = 0;
		$hash = hash_init( 'crc32b' );
		try {
			while ( ! feof( $stream ) ) {
				$remaining = $expected_size - $read;
				$to_read   = $remaining >= 65536 ? 65536 : max( 1, $remaining + 1 );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded ZIP-entry stream reads preserve expanded-byte and CRC verification.
				$chunk = fread( $stream, $to_read );
				if ( false === $chunk || ( '' === $chunk && ! feof( $stream ) ) ) {
					$this->fail( FailureReason::ARCHIVE_CORRUPT, 'The archive contains unreadable entry data.' );
				}
				if ( '' === $chunk ) {
					break;
				}
				$chunk_len = strlen( $chunk );
				if ( $read > $expanded_limit - $chunk_len ) {
					$this->fail( FailureReason::EXPANDED_TOO_LARGE, 'The archive exceeds the expanded-size limit.', 'archive_expanded_limit' );
				}
				$read += $chunk_len;
				if ( $read > $expected_size ) {
					$this->fail( FailureReason::ARCHIVE_CORRUPT, 'The archive contains unreadable entry data.' );
				}
				hash_update( $hash, $chunk );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the exact ZipArchive entry stream in the validation finally block.
			fclose( $stream );
		}
		if ( $read !== $expected_size || ! hash_equals( sprintf( '%08x', $expected_crc ), hash_final( $hash ) ) ) {
			$this->fail( FailureReason::ARCHIVE_CORRUPT, 'The archive contains unreadable entry data.' );
		}
	}

	/**
	 * @param array<string,array{index:int,directory:bool}> $entries
	 * @return array{expected_version:string,requires_php:?string,theme_template:?string}
	 */
	private function assert_package_identity(
		ZipArchive $zip,
		BranchTarget $target,
		array $entries,
		string $root,
		string $wordpress_version,
		string $php_version
	): array {
		$prefix = null !== $target->subdirectory ? $root . '/' . $target->subdirectory : $root;
		$files  = array_filter( $entries, static fn( array $entry, string $name ): bool => ! $entry['directory'] && str_starts_with( $name, $prefix . '/' ), ARRAY_FILTER_USE_BOTH );
		if ( array() === $files ) {
			$this->fail( null !== $target->subdirectory ? FailureReason::SUBDIRECTORY_MISSING : FailureReason::PACKAGE_DIR_MISSING, 'The configured package directory is absent from the archive.' );
		}
		if ( 'theme' === $target->package_type ) {
			$style = $files[ $prefix . '/style.css' ] ?? null;
			if ( null === $style ) {
				if ( $this->has_plugin_header( $zip, $files, $prefix ) ) {
					$this->fail( FailureReason::PACKAGE_TYPE_MISMATCH, 'The archive contains a plugin instead of the expected theme.' );
				}
				$this->fail( FailureReason::THEME_MISSING, 'The archive does not contain the expected theme.' );
			}
			$headers = $this->read_headers( $zip, $style['index'], 'Theme Name', true );
			if ( null === $headers ) {
				if ( $this->has_plugin_header( $zip, $files, $prefix ) ) {
					$this->fail( FailureReason::PACKAGE_TYPE_MISMATCH, 'The archive contains a plugin instead of the expected theme.' );
				}
				$this->fail( FailureReason::HEADER_MISSING, 'The package header is missing.', 'Theme Name' );
			}
			$this->assert_compatibility( $headers, $wordpress_version, $php_version );
			return array(
				'expected_version' => $this->version( $headers ),
				'requires_php'     => '' !== $headers['Requires PHP'] ? $headers['Requires PHP'] : null,
				'theme_template'   => '' !== $headers['Template'] ? $headers['Template'] : null,
			);
		}
		$candidates = array();
		foreach ( $files as $name => $entry ) {
			$relative = substr( $name, strlen( $prefix ) + 1 );
			if ( ! str_contains( $relative, '/' ) && str_ends_with( $relative, '.php' ) ) {
				$headers = $this->read_headers( $zip, $entry['index'], 'Plugin Name' );
				if ( null !== $headers ) {
					$candidates[ $relative ] = $headers;
				}
			}
		}
		if ( 0 === count( $candidates ) ) {
			$style = $files[ $prefix . '/style.css' ] ?? null;
			if ( null !== $style && $this->has_named_header( $zip, $style['index'], 'Theme Name' ) ) {
				$this->fail( FailureReason::PACKAGE_TYPE_MISMATCH, 'The archive contains a theme instead of the expected plugin.' );
			}
			$this->fail( FailureReason::PLUGIN_MISSING, 'The archive does not contain the expected plugin.' );
		}
		if ( 1 < count( $candidates ) ) {
			$this->fail( FailureReason::MULTIPLE_PLUGINS, 'The archive contains multiple top-level plugins.' );
		}
		$identifier = $target->expected_identifier ?? ( 'update' === $target->operation ? $target->installed_identifier : null );
		$main       = null === $identifier ? null : basename( $identifier );
		if ( null !== $main && ! isset( $candidates[ $main ] ) ) {
			$this->fail( FailureReason::IDENTITY_MISMATCH, 'The archive does not contain the required plugin main file.' );
		}
		$headers = reset( $candidates );
		$this->assert_compatibility( $headers, $wordpress_version, $php_version );
		return array(
			'expected_version' => $this->version( $headers ),
			'requires_php'     => '' !== $headers['Requires PHP'] ? $headers['Requires PHP'] : null,
			'theme_template'   => null,
		);
	}

	/** @param array<string,array{index:int,directory:bool}> $files */
	private function has_plugin_header( ZipArchive $zip, array $files, string $prefix ): bool {
		foreach ( $files as $name => $entry ) {
			$relative = substr( $name, strlen( $prefix ) + 1 );
			if ( ! str_contains( $relative, '/' ) && str_ends_with( $relative, '.php' ) && $this->has_named_header( $zip, $entry['index'], 'Plugin Name' ) ) {
				return true;
			}
		}
		return false;
	}

	private function has_named_header( ZipArchive $zip, int $index, string $header ): bool {
		$parsed = $this->parse_entry_headers( $zip, $index, array( $header => $header ) );
		if ( null === $parsed ) {
			return false;
		}
		$values = $parsed[ $header ] ?? array();
		if ( 1 !== count( $values ) ) {
			return false;
		}
		return '' !== $values[0] && strlen( $values[0] ) <= self::MAX_HEADER_VALUE_BYTES && 0 === preg_match( '/[\p{Cc}\p{Cf}]/u', $values[0] );
	}

	/** @return array<string,string>|null */
	private function read_headers( ZipArchive $zip, int $index, string $required, bool $include_template = false ): ?array {
		$labels = array(
			$required           => $required,
			'Version'           => 'Version',
			'Requires at least' => 'Requires at least',
			'Requires PHP'      => 'Requires PHP',
		);
		if ( $include_template ) {
			$labels['Template'] = 'Template';
		}
		$parsed = $this->parse_entry_headers( $zip, $index, $labels );
		if ( null === $parsed ) {
			$this->fail( FailureReason::HEADER_UNREADABLE, 'The package header cannot be read.', $required );
		}
		$headers = array();
		foreach ( $labels as $header ) {
			$values = $parsed[ $header ] ?? array();
			$reason = match ( $header ) {
				'Version'             => FailureReason::VERSION_INVALID,
				$required, 'Template' => FailureReason::HEADER_UNREADABLE,
				default               => FailureReason::COMPAT_INVALID,
			};
			if ( 1 < count( $values ) ) {
				$this->fail( $reason, 'The package header is invalid.', $header );
			}
			$value = $values[0] ?? '';
			if ( strlen( $value ) > self::MAX_HEADER_VALUE_BYTES || 0 !== preg_match( '/[\p{Cc}\p{Cf}]/u', $value ) ) {
				$this->fail( $reason, 'The package header is invalid.', $header );
			}
			$headers[ $header ] = $value;
			if ( $required === $header && '' === $value ) {
				return null;
			}
		}
		return $headers;
	}

	/**
	 * @param array<string,string> $labels
	 * @return array<string,list<string>>|null
	 */
	private function parse_entry_headers( ZipArchive $zip, int $index, array $labels ): ?array {
		$contents = $zip->getFromIndex( $index, WordPressHeaders::MAX_BYTES, ZipArchive::FL_UNCHANGED );
		if ( false === $contents ) {
			return null;
		}
		return WordPressHeaders::parse(
			strtr(
				$contents,
				array(
					"\v" => "\x01",
					"\f" => "\x01",
				)
			),
			$labels
		);
	}

	/** @param array<string,string> $headers */
	private function version( array $headers ): string {
		$version = $headers['Version'] ?? '';
		if ( '' === $version ) {
			$this->fail( FailureReason::VERSION_MISSING, 'The package version is missing.', 'Version' );
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $version ) ) {
			$this->fail( FailureReason::VERSION_INVALID, 'The package version is invalid.', 'Version' );
		}
		return $version;
	}

	/** @param array<string,string> $headers */
	private function assert_compatibility( array $headers, string $wordpress_version, string $php_version = PHP_VERSION ): void {
		foreach ( array( 'Requires PHP', 'Requires at least' ) as $name ) {
			$version = $headers[ $name ];
			if ( '' !== $version && 1 !== preg_match( '/^[0-9]+(?:\.[0-9]+){0,3}(?:[-._][A-Za-z0-9.-]+)?$/D', $version ) ) {
				$this->fail( FailureReason::COMPAT_INVALID, 'The package compatibility header is invalid.', $name );
			}
		}
		if ( '' !== $headers['Requires PHP'] ) {
			$runtime_php = RuntimeVersion::php( trim( $php_version ) );
			if ( null === $runtime_php ) {
				$this->fail( FailureReason::COMPAT_INVALID, 'The runtime PHP version cannot be verified.', 'Requires PHP' );
			}
			if ( version_compare( self::normalize_comparable_version( $runtime_php ), self::normalize_comparable_version( $headers['Requires PHP'] ), '<' ) ) {
				$this->fail( FailureReason::REQUIRES_NEWER_PHP, 'The package requires a newer PHP version.', $headers['Requires PHP'] );
			}
		}
		if ( '' !== $headers['Requires at least'] ) {
			$runtime_wp = RuntimeVersion::wordpress( trim( $wordpress_version ) );
			if ( null === $runtime_wp ) {
				$this->fail( FailureReason::COMPAT_INVALID, 'The runtime WordPress version cannot be verified.', 'Requires at least' );
			}
			if ( version_compare( self::normalize_comparable_version( explode( '-', $runtime_wp, 2 )[0] ), self::normalize_comparable_version( $headers['Requires at least'] ), '<' ) ) {
				$this->fail( FailureReason::REQUIRES_NEWER_WP, 'The package requires a newer WordPress version.', $headers['Requires at least'] );
			}
		}
	}

	private static function normalize_comparable_version( string $version ): string {
		if ( 1 !== preg_match( '/^([0-9]+(?:\.[0-9]+){0,3})(.*)$/D', $version, $match ) ) {
			return $version;
		}
		return implode( '.', array_pad( explode( '.', $match[1] ), 4, '0' ) ) . strtolower( $match[2] );
	}

	/** @param list<string> $allowed */
	private function closed_detail( ?string $detail, array $allowed ): ?string {
		return null !== $detail && in_array( $detail, $allowed, true ) ? $detail : null;
	}

	/** @return never */
	private function fail( FailureReason $reason, string $message, ?string $detail = null ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal validation message and closed FailureReason; never rendered directly.
		throw new BranchFailure( $message, $reason, null, $detail );
	}
}
