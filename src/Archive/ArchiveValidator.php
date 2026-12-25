<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Archive;

use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\RuntimeVersion;
use RAN\UpdaterSupport\V1\WordPressHeaders;
use RAN\UpdaterSupport\V1\ZipArchiveInspector;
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
		$open_failure = null;
		$zip          = ZipArchiveInspector::open_checked( $path, $open_failure );
		if ( null === $zip ) {
			$this->fail(
				'zip_unavailable' === $open_failure ? FailureReason::ZIP_UNAVAILABLE : FailureReason::ZIP_INVALID,
				'zip_unavailable' === $open_failure ? 'The ZIP extension is unavailable.' : 'The archive is not a readable ZIP file.'
			);
		}
		try {
			$scan = ZipArchiveInspector::scan_inventory( $zip, max( 1, $expanded_limit ), allow_utf8: true );
			if ( ! $scan['ok'] ) {
				$this->fail_scan( $scan['code'], $scan['detail'] );
			}
			$entries   = array();
			$remaining = $expanded_limit;
			foreach ( $scan['entries'] as $entry ) {
				$stream = ZipArchiveInspector::stream_entry( $zip, $entry['index'], $entry['size'], $entry['crc'], $remaining );
				if ( ! $stream['ok'] ) {
					if ( 'archive_expanded_limit' === $stream['reason'] ) {
						$this->fail( FailureReason::EXPANDED_TOO_LARGE, 'The archive exceeds the expanded-size limit.', 'archive_expanded_limit' );
					}
					$this->fail( FailureReason::ARCHIVE_CORRUPT, 'The archive contains unreadable entry data.' );
				}
				$remaining                -= $stream['size'];
				$entries[ $entry['path'] ] = array(
					'index'     => $entry['index'],
					'directory' => $entry['directory'],
				);
			}
			return array( 'expanded' => $scan['expanded'] ) + $this->assert_package_identity( $zip, $target, $entries, $scan['root'], $wordpress_version, $php_version );
		} finally {
			$zip->close();
		}
	}

	/** @return never */
	private function fail_scan( string $code, string $raw_detail ): never {
		if ( 'path_unsafe' === $code ) {
			$detail = $this->closed_detail( $raw_detail, array_merge( ArchiveSafety::PATH_FAILURES, ArchiveSafety::COLLISION_KEY_FAILURES ) ) ?? 'path_unsafe_character';
			$this->fail( FailureReason::PATH_UNSAFE, 'The archive contains an unsafe path.', $detail );
		}
		if ( 'expanded_limit' === $code ) {
			$detail = $this->closed_detail( $raw_detail, ArchiveSafety::ENTRY_POLICY_FAILURES );
			$this->fail( FailureReason::EXPANDED_TOO_LARGE, 'The archive exceeds the expanded-size limit.', $detail );
		}
		if ( 'entry_type' === $code ) {
			$detail = $this->closed_detail( $raw_detail, ArchiveSafety::ENTRY_TYPE_REASONS );
			if ( 'entry_metadata_unavailable' === $raw_detail || 'entry_type_mismatch' === $raw_detail ) {
				$this->fail( FailureReason::ENTRY_INVALID, 'The archive contains invalid entry metadata.', $detail );
			}
			$this->fail( FailureReason::ENTRY_UNSUPPORTED, 'The archive contains a link or device entry.', $detail );
		}
		if ( 'entry_invalid' === $code ) {
			$detail = 'entry_size_invalid' === $raw_detail ? 'entry_size_invalid' : null;
			$this->fail( FailureReason::ENTRY_INVALID, 'The archive contains invalid entry metadata.', $detail );
		}
		match ( $code ) {
			'archive_empty'       => $this->fail( FailureReason::LAYOUT_INVALID, 'The archive does not contain a package.' ),
			'archive_entry_limit' => $this->fail( FailureReason::ENTRY_LIMIT, 'The archive exceeds the entry limit.' ),
			'path_collision'      => $this->fail( FailureReason::PATH_COLLISION, 'The archive contains conflicting paths.' ),
			'archive_root'        => $this->fail( FailureReason::LAYOUT_INVALID, 'The archive must contain one package root.' ),
			'entry_encrypted'     => $this->fail( FailureReason::ENTRY_ENCRYPTED, 'Encrypted archive entries are unsupported.' ),
			'entry_size'          => $this->fail( FailureReason::ARCHIVE_CORRUPT, 'The archive contains unreadable entry data.', 'entry_directory_payload' ),
			default               => $this->fail( FailureReason::ENTRY_INVALID, 'The archive contains invalid entry metadata.' ),
		};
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
		$prefix        = null !== $target->subdirectory ? $root . '/' . $target->subdirectory : $root;
		$key_reason    = null;
		$folded_prefix = ArchiveSafety::collision_key( $prefix, $key_reason );
		if ( null === $folded_prefix ) {
			$detail = $this->closed_detail( $key_reason, ArchiveSafety::COLLISION_KEY_FAILURES ) ?? 'path_unsafe_character';
			$this->fail( FailureReason::PATH_UNSAFE, 'The archive contains an unsafe path.', $detail );
		}
		$exact_match  = $prefix . '/';
		$folded_match = $folded_prefix . '/';
		$files        = array();
		foreach ( $entries as $name => $entry ) {
			$name        = (string) $name;
			$key_reason  = null;
			$folded_name = ArchiveSafety::collision_key( $name, $key_reason );
			if ( null === $folded_name ) {
				$detail = $this->closed_detail( $key_reason, ArchiveSafety::COLLISION_KEY_FAILURES ) ?? 'path_unsafe_character';
				$this->fail( FailureReason::PATH_UNSAFE, 'The archive contains an unsafe path.', $detail );
			}
			if ( $folded_name === $folded_prefix && $name !== $prefix ) {
				$this->fail( FailureReason::PATH_COLLISION, 'The archive contains conflicting paths.' );
			}
			if ( ! str_starts_with( $folded_name, $folded_match ) ) {
				continue;
			}
			if ( ! str_starts_with( $name, $exact_match ) ) {
				$this->fail( FailureReason::PATH_COLLISION, 'The archive contains conflicting paths.' );
			}
			if ( ArchiveSafety::is_vcs_marker( explode( '/', substr( $name, strlen( $exact_match ) ), 2 )[0] ) ) {
				$this->fail( FailureReason::PATH_UNSAFE, 'The archive contains an unsafe path.', 'path_root_vcs_marker' );
			}
			if ( ! $entry['directory'] ) {
				$files[ $name ] = $entry;
			}
		}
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
		return WordPressHeaders::parse( $contents, $labels );
	}

	/** @param array<string,string> $headers */
	private function version( array $headers ): string {
		$version = $headers['Version'] ?? '';
		if ( '' === $version ) {
			$this->fail( FailureReason::VERSION_MISSING, 'The package version is missing.', 'Version' );
		}
		if ( 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]*(?:\+[A-Za-z0-9._-]+)?\z/D', $version ) ) {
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
