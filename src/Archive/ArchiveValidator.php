<?php
declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Archive;

use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\PluginFileIdentifier;
use RAN\UpdaterSupport\V1\RuntimeVersion;
use RAN\UpdaterSupport\V1\WordPressHeaders;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\ReasonedFailure;
use RAN\WPBranchUpdater\V1\WordPress\InstalledPackageIdentifier;
use ZipArchive;

/** Inspects the exact local ZIP before WordPress receives it. */
final class ArchiveValidator {
	public const CODE_ZIP_UNAVAILABLE           = 1000;
	public const CODE_ZIP_INVALID               = 1001;
	public const CODE_ENTRY_LIMIT               = 1002;
	public const CODE_ENTRY_INVALID             = 1003;
	public const CODE_PATH_UNSAFE               = 1004;
	public const CODE_PATH_COLLISION            = 1005;
	public const CODE_LAYOUT_INVALID            = 1006;
	public const CODE_ENTRY_UNSUPPORTED         = 1007;
	public const CODE_ENTRY_ENCRYPTED           = 1008;
	public const CODE_COMPRESSED_TOO_LARGE      = 1009;
	public const CODE_ARCHIVE_INTEGRITY         = 1010;
	public const CODE_SUBDIRECTORY_MISSING      = 1011;
	public const CODE_PACKAGE_IDENTITY          = 1012;
	public const CODE_HEADER_UNREADABLE         = 1013;
	public const CODE_VERSION_INVALID           = 1014;
	public const CODE_COMPATIBILITY_INVALID     = 1015;
	public const CODE_REQUIRES_NEWER_PHP        = 1016;
	public const CODE_REQUIRES_NEWER_WP         = 1017;
	public const CODE_EXPANDED_TOO_LARGE        = 1018;
	public const CODE_PLUGIN_MISSING            = 1019;
	public const CODE_THEME_MISSING             = 1020;
	public const CODE_MULTIPLE_PLUGINS          = 1021;
	public const CODE_HEADER_MISSING            = 1022;
	public const CODE_VERSION_MISSING           = 1023;
	public const CODE_MULTIPLE_ROOTS            = 1024;
	public const CODE_PACKAGE_DIRECTORY_MISSING = 1025;
	public const CODE_THEME_IDENTITY_MISMATCH   = 1026;
	public const CODE_FILE_PARENT_COLLISION     = 1027;
	public const CODE_PACKAGE_TYPE_MISMATCH     = 1028;
	private const MAX_HEADER_VALUE_BYTES        = 500;
	/** Stable grouping of the numeric causes into the closed FailureReason set. */
	private const REASONS = array(
		self::CODE_ZIP_UNAVAILABLE           => FailureReason::ZIP_UNAVAILABLE,
		self::CODE_ZIP_INVALID               => FailureReason::ZIP_INVALID,
		self::CODE_ENTRY_LIMIT               => FailureReason::ENTRY_LIMIT,
		self::CODE_ENTRY_INVALID             => FailureReason::ENTRY_INVALID,
		self::CODE_PATH_UNSAFE               => FailureReason::PATH_UNSAFE,
		self::CODE_PATH_COLLISION            => FailureReason::PATH_COLLISION,
		self::CODE_FILE_PARENT_COLLISION     => FailureReason::PATH_COLLISION,
		self::CODE_LAYOUT_INVALID            => FailureReason::LAYOUT_INVALID,
		self::CODE_MULTIPLE_ROOTS            => FailureReason::LAYOUT_INVALID,
		self::CODE_ENTRY_UNSUPPORTED         => FailureReason::ENTRY_UNSUPPORTED,
		self::CODE_ENTRY_ENCRYPTED           => FailureReason::ENTRY_ENCRYPTED,
		self::CODE_COMPRESSED_TOO_LARGE      => FailureReason::COMPRESSED_TOO_LARGE,
		self::CODE_EXPANDED_TOO_LARGE        => FailureReason::EXPANDED_TOO_LARGE,
		self::CODE_ARCHIVE_INTEGRITY         => FailureReason::ARCHIVE_CORRUPT,
		self::CODE_SUBDIRECTORY_MISSING      => FailureReason::SUBDIRECTORY_MISSING,
		self::CODE_PACKAGE_DIRECTORY_MISSING => FailureReason::PACKAGE_DIR_MISSING,
		self::CODE_PACKAGE_IDENTITY          => FailureReason::IDENTITY_MISMATCH,
		self::CODE_THEME_IDENTITY_MISMATCH   => FailureReason::IDENTITY_MISMATCH,
		self::CODE_HEADER_MISSING            => FailureReason::HEADER_MISSING,
		self::CODE_HEADER_UNREADABLE         => FailureReason::HEADER_UNREADABLE,
		self::CODE_VERSION_MISSING           => FailureReason::VERSION_MISSING,
		self::CODE_VERSION_INVALID           => FailureReason::VERSION_INVALID,
		self::CODE_COMPATIBILITY_INVALID     => FailureReason::COMPAT_INVALID,
		self::CODE_REQUIRES_NEWER_PHP        => FailureReason::REQUIRES_NEWER_PHP,
		self::CODE_REQUIRES_NEWER_WP         => FailureReason::REQUIRES_NEWER_WP,
		self::CODE_PLUGIN_MISSING            => FailureReason::PLUGIN_MISSING,
		self::CODE_THEME_MISSING             => FailureReason::THEME_MISSING,
		self::CODE_MULTIPLE_PLUGINS          => FailureReason::MULTIPLE_PLUGINS,
		self::CODE_PACKAGE_TYPE_MISMATCH     => FailureReason::PACKAGE_TYPE_MISMATCH,
	);

	/** @return array{expanded:int,expected_version:string} */
	public function validate( string $path, BranchDeploymentDeclaration $d, ?string $installed, int $compressed_limit, int $expanded_limit, string $wordpress_version, string $php_version = PHP_VERSION ): array {
		if ( ! class_exists( ZipArchive::class ) ) {
			$this->fail( self::CODE_ZIP_UNAVAILABLE, 'The ZIP extension is unavailable.' );
		}
		clearstatcache( true, $path );
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			$this->fail( self::CODE_ZIP_INVALID, 'The archive is not a readable ZIP file.' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrent removal or unreadable path fails closed as an invalid ZIP rather than compressed-size overflow.
		$compressed_size = @filesize( $path );
		if ( false === $compressed_size || $compressed_size < 1 ) {
			$this->fail( self::CODE_ZIP_INVALID, 'The archive is not a readable ZIP file.' );
		}
		if ( $compressed_size > $compressed_limit ) {
			$this->fail( self::CODE_COMPRESSED_TOO_LARGE, 'The archive size is invalid.' );
		}
		$this->assert_installed_identity_admission( $d, $installed );
		$subdirectory = PackageDirectory::normalize( $d->subdirectory );
		$zip          = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::RDONLY ) ) {
			$this->fail( self::CODE_ZIP_INVALID, 'The archive is not a readable ZIP file.' );
		}
		try {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive::$numFiles is an externally imposed extension property.
			$this->assert_entry_count( $zip->numFiles );
			$entries           = array();
			$seen_keys         = array();
			$collision_entries = array();
			$root              = null;
			$expanded          = 0;
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive::$numFiles is an externally imposed extension property.
			for ( $index = 0; $index < $zip->numFiles; ++$index ) {
				$stat = $zip->statIndex( $index, ZipArchive::FL_UNCHANGED );
				if ( false === $stat || ! is_string( $stat['name'] ?? null ) || ! is_int( $stat['size'] ?? null ) || $stat['size'] < 0 || ! is_int( $stat['comp_size'] ?? null ) || $stat['comp_size'] < 0 || ! is_int( $stat['crc'] ?? null ) ) {
					$this->fail( self::CODE_ENTRY_INVALID, 'The archive contains invalid entry metadata.' );
				}
				$name          = $stat['name'];
				$is_directory  = str_ends_with( $name, '/' );
				$normalized    = $this->validate_entry_name( $name );
				$collision_key = self::collision_key( $normalized );
				if ( null === $collision_key ) {
					$this->fail( self::CODE_PATH_UNSAFE, 'The archive contains an unsafe path.', 'path_unsafe_character' );
				}
				if ( isset( $entries[ $normalized ] ) || isset( $seen_keys[ $collision_key ] ) ) {
					$this->fail( self::CODE_PATH_COLLISION, 'The archive contains duplicate paths.' );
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
					$this->fail( self::CODE_MULTIPLE_ROOTS, 'The archive must contain one package root.' );
				}
				$this->assert_safe_entry_type( $zip, $index, $stat, $is_directory );
				$this->assert_compression_ratio( $stat['size'], $stat['comp_size'], $is_directory );
				$expanded = $this->add_expanded_bytes( $expanded, $stat['size'], $expanded_limit );
				$this->verify_entry_contents( $zip, $index, $stat['size'], $stat['crc'], $expanded_limit );
			}
			if ( null === $root ) {
				$this->fail( self::CODE_LAYOUT_INVALID, 'The archive does not contain a package.' );
			}
			$this->assert_no_path_collisions( $collision_entries );
			return array(
				'expanded'         => $expanded,
				'expected_version' => $this->assert_package_identity( $zip, $d, $entries, $root, $subdirectory, $installed, $wordpress_version, $php_version ),
			);
		} finally {
			$zip->close();
		}
	}

	private function assert_installed_identity( BranchDeploymentDeclaration $d, ?string $installed ): void {
		if ( null === $installed ) {
			return;
		}
		// Exact on purpose: the slug is the installed folder, so its case is authoritative and nothing is folded.
		if ( 'theme' === $d->package_type && ! hash_equals( $d->slug, $installed ) ) {
			$this->fail( self::CODE_THEME_IDENTITY_MISMATCH, 'The installed theme identity does not match the deployment.' );
		}
		if ( 'plugin' === $d->package_type && ( 1 !== substr_count( $installed, '/' ) || ! hash_equals( $d->slug, dirname( $installed ) ) ) ) {
			$this->fail( self::CODE_PACKAGE_IDENTITY, 'The installed plugin identity does not match the deployment.' );
		}
	}

	private function assert_installed_identity_admission( BranchDeploymentDeclaration $d, ?string $installed ): void {
		if ( null === $installed && 'update' === $d->operation ) {
			$this->fail( self::CODE_PACKAGE_IDENTITY, 'An update requires the installed package identity.' );
		}
		if ( null === $installed ) {
			return;
		}
		try {
			if ( trim( $installed ) !== $installed ) {
				throw new \InvalidArgumentException( 'The installed package identifier is invalid.' );
			}
			InstalledPackageIdentifier::normalize( $installed );
		} catch ( \InvalidArgumentException ) {
			$this->fail( self::CODE_PACKAGE_IDENTITY, 'The installed package identity is unsafe.' );
		}
		if ( 'plugin' === $d->package_type && ( 1 !== substr_count( $installed, '/' ) || ! PluginFileIdentifier::is_valid( $installed ) ) ) {
			$this->fail( self::CODE_PACKAGE_IDENTITY, 'A plugin update requires a directory-backed installed identity.' );
		}
	}
	private function assert_entry_count( int $entries ): void {
		if ( 0 === $entries ) {
			$this->fail( self::CODE_LAYOUT_INVALID, 'The archive does not contain a package.' );
		}
		if ( null !== ArchiveSafety::entry_count_failure( $entries ) ) {
			$this->fail( self::CODE_ENTRY_LIMIT, 'The archive exceeds the entry limit.' );
		}
	}
	private function validate_entry_name( string $name ): string {
		$path = ArchiveSafety::normalize_path( $name, true );
		if ( null === $path ) {
			$detail = $this->closed_safety_detail( ArchiveSafety::path_failure( $name, true ), ArchiveSafety::PATH_FAILURES );
			$this->fail( self::CODE_PATH_UNSAFE, 'The archive contains an unsafe path.', $detail );
		}
		return $path['path'];
	}
	/** @param list<array{path:string,directory:bool}> $collision_entries */
	private function assert_no_path_collisions( array $collision_entries ): void {
		$this->reject_collision_failure( ArchiveSafety::collision_failure( $collision_entries ) );
	}
	/**
	 * Fold an archive path to a case- and canonical-normalization-insensitive collision key.
	 *
	 * Preserves the ASCII fast path while failing closed when non-ASCII paths cannot be
	 * safely case-folded or canonically normalized for destination filesystem collision checks.
	 */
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
			// Without ext-intl, fail closed on combining marks, Hangul Jamo, CJK Compatibility
			// Ideographs, canonical singletons / composition exclusions, and Kirat Rai compositions
			// whose NFC/NFD equivalence cannot be normalized safely without \Normalizer.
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
	private function reject_collision_failure( ?string $failure ): void {
		if ( null === $failure ) {
			return;
		}
		if ( 'path_duplicate' === $failure ) {
			$this->fail( self::CODE_PATH_COLLISION, 'The archive contains duplicate paths.' );
		}
		if ( 'file_parent_collision' === $failure ) {
			$this->fail( self::CODE_FILE_PARENT_COLLISION, 'The archive contains a file-parent collision.' );
		}
		$this->fail( self::CODE_PATH_COLLISION, 'The archive contains conflicting paths.' );
	}
	/** @param array<string,mixed> $stat */
	private function assert_safe_entry_type( ZipArchive $zip, int $index, array $stat, bool $named_directory ): void {
		if ( ! is_int( $stat['encryption_method'] ?? null ) || $stat['encryption_method'] < 0 ) {
			$this->fail( self::CODE_ENTRY_INVALID, 'The archive contains invalid entry metadata.' );
		}
		if ( ZipArchive::EM_NONE !== $stat['encryption_method'] ) {
			$this->fail( self::CODE_ENTRY_ENCRYPTED, 'Encrypted archive entries are unsupported.' );
		}
		$operations = 0;
		$attributes = 0;
		$available  = $zip->getExternalAttributesIndex( $index, $operations, $attributes, ZipArchive::FL_UNCHANGED );
		$this->reject_entry_type_failure( ArchiveSafety::entry_type_reason( $available ? $operations : null, $available ? $attributes : null, $named_directory ) );
	}
	private function reject_entry_type_failure( ?string $failure ): void {
		if ( null === $failure ) {
			return;
		}
		$detail = $this->closed_safety_detail( $failure, ArchiveSafety::ENTRY_TYPE_REASONS );
		if ( 'entry_metadata_unavailable' === $failure || 'entry_type_mismatch' === $failure || 'entry_metadata_invalid' === $failure ) {
			$this->fail( self::CODE_ENTRY_INVALID, 'The archive contains invalid entry metadata.', $detail );
		}
		if ( 'entry_type_special' === $failure || 'entry_type_unsupported' === $failure ) {
			$this->fail( self::CODE_ENTRY_UNSUPPORTED, 'The archive contains a link or device entry.', $detail );
		}
		$this->fail( self::CODE_ENTRY_UNSUPPORTED, 'The archive contains an unsupported entry.', $detail );
	}
	private function assert_compression_ratio( int $size, int $compressed_size, bool $is_directory = false ): void {
		$failure = ArchiveSafety::entry_size_failure( $size, $compressed_size, $is_directory );
		if ( null === $failure ) {
			return;
		}
		$detail = $this->closed_safety_detail( $failure, ArchiveSafety::ENTRY_SIZE_FAILURES );
		if ( 'entry_size_invalid' === $failure ) {
			$this->fail( self::CODE_ENTRY_INVALID, 'The archive contains invalid entry metadata.', $detail );
		}
		if ( 'entry_directory_payload' === $failure ) {
			$this->fail( self::CODE_ARCHIVE_INTEGRITY, 'The archive contains unreadable entry data.', $detail );
		}
		$this->fail( self::CODE_EXPANDED_TOO_LARGE, 'The archive exceeds the expanded-size limit.', $detail );
	}
	private function verify_entry_contents( ZipArchive $zip, int $index, int $expected_size, int $expected_crc, int $expanded_limit ): void {
		$stream = $zip->getStreamIndex( $index, ZipArchive::FL_UNCHANGED );
		if ( false === $stream ) {
			$this->fail( self::CODE_ARCHIVE_INTEGRITY, 'The archive contains unreadable entry data.' );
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
					$this->fail( self::CODE_ARCHIVE_INTEGRITY, 'The archive contains unreadable entry data.' );
				}
				if ( '' === $chunk ) {
					break;
				}
				$read = $this->add_expanded_bytes( $read, strlen( $chunk ), $expanded_limit );
				if ( $read > $expected_size ) {
					$this->fail( self::CODE_ARCHIVE_INTEGRITY, 'The archive contains unreadable entry data.' );
				}
				hash_update( $hash, $chunk );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the exact ZipArchive entry stream in the validation finally block.
			fclose( $stream );
		}
		if ( $read !== $expected_size || ! hash_equals( sprintf( '%08x', $expected_crc ), hash_final( $hash ) ) ) {
			$this->fail( self::CODE_ARCHIVE_INTEGRITY, 'The archive contains unreadable entry data.' );
		}
	}
	private function add_expanded_bytes( int $current, int $entry, int $limit ): int {
		if ( $current < 0 || $entry < 0 || $current > $limit - $entry ) {
			$this->fail( self::CODE_EXPANDED_TOO_LARGE, 'The archive exceeds the expanded-size limit.', 'archive_expanded_limit' );
		}
		return $current + $entry;
	}
	/** @param array<string,array{index:int,directory:bool}> $entries */
	private function assert_package_identity( ZipArchive $zip, BranchDeploymentDeclaration $d, array $entries, string $root, ?string $subdirectory, ?string $installed, string $wordpress_version, string $php_version ): string {
		$this->assert_installed_identity( $d, $installed );
		$prefix = null !== $subdirectory ? $root . '/' . $subdirectory : $root;
		$files  = array_filter( $entries, static fn( array $entry, string $name ): bool => ! $entry['directory'] && str_starts_with( $name, $prefix . '/' ), ARRAY_FILTER_USE_BOTH );
		if ( array() === $files ) {
			$this->fail( null !== $subdirectory ? self::CODE_SUBDIRECTORY_MISSING : self::CODE_PACKAGE_DIRECTORY_MISSING, 'The configured package directory is absent from the archive.' );
		}
		if ( 'theme' === $d->package_type ) {
			$style = $files[ $prefix . '/style.css' ] ?? null;
			if ( null === $style ) {
				if ( $this->has_plugin_header( $zip, $files, $prefix ) ) {
					$this->fail( self::CODE_PACKAGE_TYPE_MISMATCH, 'The archive contains a plugin instead of the expected theme.' );
				}
				$this->fail( self::CODE_THEME_MISSING, 'The archive does not contain the expected theme.' );
			}
			$headers = $this->read_headers( $zip, $style['index'], 'Theme Name' );
			if ( null === $headers ) {
				if ( $this->has_plugin_header( $zip, $files, $prefix ) ) {
					$this->fail( self::CODE_PACKAGE_TYPE_MISMATCH, 'The archive contains a plugin instead of the expected theme.' );
				}
				$this->fail( self::CODE_HEADER_MISSING, 'The package header is missing.', 'Theme Name' );
			}
			$this->assert_compatibility( $headers, $wordpress_version, $php_version );
			return $this->version( $headers );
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
			if ( $this->has_theme_header( $zip, $files, $prefix ) ) {
				$this->fail( self::CODE_PACKAGE_TYPE_MISMATCH, 'The archive contains a theme instead of the expected plugin.' );
			}
			$this->fail( self::CODE_PLUGIN_MISSING, 'The archive does not contain the expected plugin.' );
		}
		if ( 1 < count( $candidates ) ) {
			$this->fail( self::CODE_MULTIPLE_PLUGINS, 'The archive contains multiple top-level plugins.' );
		}
		$identifier = $d->expected_identifier ?? $installed;
		$main       = null === $identifier ? null : basename( $identifier );
		if ( null !== $main && ! isset( $candidates[ $main ] ) ) {
			$this->fail( self::CODE_PACKAGE_IDENTITY, 'The archive does not contain the required plugin main file.' );
		}
		$headers = reset( $candidates );
		$this->assert_compatibility( $headers, $wordpress_version, $php_version );
		return $this->version( $headers );
	}
	/** @param array<string,array{index:int,directory:bool}> $files */
	private function has_theme_header( ZipArchive $zip, array $files, string $prefix ): bool {
		$style = $files[ $prefix . '/style.css' ] ?? null;
		return null !== $style && $this->has_named_header( $zip, $style['index'], 'Theme Name' );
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
		$contents = $zip->getFromIndex( $index, WordPressHeaders::MAX_BYTES, ZipArchive::FL_UNCHANGED );
		if ( false === $contents ) {
			return false;
		}
		$parsed = WordPressHeaders::parse(
			strtr(
				$contents,
				array(
					"\v" => "\x01",
					"\f" => "\x01",
				)
			),
			array( $header => $header )
		);
		$values = $parsed[ $header ] ?? array();
		if ( 1 !== count( $values ) ) {
			return false;
		}
		$value = $values[0];
		return '' !== $value && strlen( $value ) <= self::MAX_HEADER_VALUE_BYTES && 0 === preg_match( '/[\p{Cc}\p{Cf}]/u', $value );
	}
	/** @return array<string,string>|null */
	private function read_headers( ZipArchive $zip, int $index, string $required ): ?array {
		$contents = $zip->getFromIndex( $index, WordPressHeaders::MAX_BYTES, ZipArchive::FL_UNCHANGED );
		if ( false === $contents ) {
			$this->fail( self::CODE_HEADER_UNREADABLE, 'The package header cannot be read.', $required );
		}
		$labels  = array(
			$required           => $required,
			'Version'           => 'Version',
			'Requires at least' => 'Requires at least',
			'Requires PHP'      => 'Requires PHP',
		);
		$parsed  = WordPressHeaders::parse(
			strtr(
				$contents,
				array(
					"\v" => "\x01",
					"\f" => "\x01",
				)
			),
			$labels
		);
		$headers = array();
		foreach ( $labels as $header ) {
			$values = $parsed[ $header ] ?? array();
			$code   = 'Version' === $header ? self::CODE_VERSION_INVALID : ( $required === $header ? self::CODE_HEADER_UNREADABLE : self::CODE_COMPATIBILITY_INVALID );
			if ( 1 < count( $values ) ) {
				$this->fail( $code, 'The package header is invalid.', $header );
			}
			$value = $values[0] ?? '';
			if ( strlen( $value ) > self::MAX_HEADER_VALUE_BYTES || 0 !== preg_match( '/[\p{Cc}\p{Cf}]/u', $value ) ) {
				$this->fail( $code, 'The package header is invalid.', $header );
			}
			$headers[ $header ] = $value;
			if ( $required === $header && '' === $value ) {
				return null;
			}
		}
		return $headers;
	}
	/** @param array<string,string> $headers */
	private function version( array $headers ): string {
		$version = $headers['Version'] ?? '';
		if ( '' === $version ) {
			$this->fail( self::CODE_VERSION_MISSING, 'The package version is missing.', 'Version' );
		}
		if ( preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $version ) !== 1 ) {
			$this->fail( self::CODE_VERSION_INVALID, 'The package version is invalid.', 'Version' );
		}
		return $version;
	}
	/** @param array<string,string> $headers */
	private function assert_compatibility( array $headers, string $wordpress_version, string $php_version = PHP_VERSION ): void {
		foreach ( array( 'Requires PHP', 'Requires at least' ) as $name ) {
			$version = $headers[ $name ];
			if ( '' !== $version && preg_match( '/^[0-9]+(?:\.[0-9]+){0,3}(?:[-._][A-Za-z0-9.-]+)?$/D', $version ) !== 1 ) {
				$this->fail( self::CODE_COMPATIBILITY_INVALID, 'The package compatibility header is invalid.', $name );
			}
		}
		if ( '' !== $headers['Requires PHP'] ) {
			$runtime_php  = RuntimeVersion::php( trim( $php_version ) );
			$required_php = self::normalize_comparable_version( $headers['Requires PHP'] );
			if ( null === $runtime_php ) {
				$this->fail( self::CODE_COMPATIBILITY_INVALID, 'The runtime PHP version cannot be verified.', 'Requires PHP' );
			}
			if ( version_compare( self::normalize_comparable_version( $runtime_php ), $required_php, '<' ) ) {
				$this->fail( self::CODE_REQUIRES_NEWER_PHP, 'The package requires a newer PHP version.', $headers['Requires PHP'] );
			}
		}
		if ( '' !== $headers['Requires at least'] ) {
			$runtime_wp  = RuntimeVersion::wordpress( trim( $wordpress_version ) );
			$required_wp = self::normalize_comparable_version( $headers['Requires at least'] );
			if ( null === $runtime_wp ) {
				$this->fail( self::CODE_COMPATIBILITY_INVALID, 'The runtime WordPress version cannot be verified.', 'Requires at least' );
			}
			if ( version_compare( self::normalize_comparable_version( explode( '-', $runtime_wp, 2 )[0] ), $required_wp, '<' ) ) {
				$this->fail( self::CODE_REQUIRES_NEWER_WP, 'The package requires a newer WordPress version.', $headers['Requires at least'] );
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
	private function closed_safety_detail( ?string $detail, array $allowed ): ?string {
		return null !== $detail && in_array( $detail, $allowed, true ) ? $detail : null;
	}
	/** @return never */
	private function fail( int $code, string $message, ?string $detail = null ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the bounded internal validation message and numeric error code; neither is rendered output.
		throw new ReasonedFailure( $message, self::REASONS[ $code ]->value, $detail, $code );
	}
}
