<?php
/**
 * Unit tests for archive validation, path safety, header formatting, and runtime compatibility.
 *
 * Covers dot segments, root VCS markers, Unicode NFC/NFD & case collisions, polyglot CHECKCONS,
 * OS origin attributes, encrypted entries, and runtime WP/PHP header compatibility.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use Closure;
use Normalizer;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WPBranchUpdater\V1\Archive\ArchiveValidator;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\GitHubFixtureProvider;
use RAN\WPBranchUpdater\V1\HeaderFormattingFixtures;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use ReflectionMethod;
use ZipArchive;

final class ArchiveNormalisationTest extends TestCase {
	private ?TestWorkspace $workspace = null;
	private string $custody           = '';
	private ArchiveValidator $validator;

	#[Before]
	protected function set_up(): void {
		$this->workspace = TestWorkspace::create( 'ran-branch-archive-normalisation' );
		$this->custody   = $this->workspace->path( 'custody' );
		$this->validator = new ArchiveValidator();
	}

	#[After]
	protected function tear_down(): void {
		$this->workspace?->cleanup();
		$this->workspace = null;
	}

	public function test_package_directory_normalization_and_slug_helpers(): void {
		self::assertSame(
			array( null, null, 'packages/demo', 'demo', 'demo', 'demo', 'provider-name', 'mixed' ),
			array(
				PackageDirectory::normalize( null ),
				PackageDirectory::normalize( '   ' ),
				PackageDirectory::normalize( '  packages/demo/  ' ),
				PackageDirectory::slug( 'packages/demo' ),
				PackageDirectory::normalize_slug( 'demo' ),
				PackageDirectory::installation_slug( 'provider-name', 'packages/demo' ),
				PackageDirectory::installation_slug( 'provider-name', null ),
				PackageDirectory::deployment_slug( 'MiXeD', null ),
			)
		);
	}

	public function test_valid_plugin_exposes_version_and_requires_php(): void {
		$inspection = $this->validate_zip( $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3" ), self::target() );
		self::assertSame( array( '1.2.3', '8.3', null ), array( $inspection['expected_version'], $inspection['requires_php'], $inspection['theme_template'] ) );
	}

	public function test_header_formatting_variants_and_theme_template_extraction(): void {
		$parent_method = new ReflectionMethod( WordPressCorePackageExecutor::class, 'theme_parent_from_archive' );

		foreach ( array(
			'plugin' => 'Plugin Name',
			'theme'  => 'Theme Name',
		) as $package_type => $name ) {
			foreach ( HeaderFormattingFixtures::variants( $name ) as $format => $contents ) {
				$file        = 'plugin' === $package_type ? 'demo.php' : 'style.css';
				$header_path = $this->make_zip( array( 'repository/demo/' . $file => $contents ) );
				$target      = new BranchTarget( $package_type, 'demo', 'install', 'demo' );
				$parsed      = $this->validate_zip( $header_path, $target );
				self::assertSame( '1.2.3', $parsed['expected_version'], $package_type . ' ' . $format );

				if ( 'theme' === $package_type ) {
					self::assertSame( 'parent', $parsed['theme_template'], $format );
					$parent_path = $this->make_zip( array( 'repository/demo/style.css' => str_replace( 'Requires at least: 6.5', 'Requires at least:', $contents ) ) );
					$provider    = new GitHubFixtureProvider( $parent_path, 'abc123' );
					$artifact    = PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $target, $this->custody );
					try {
						self::assertSame( array( 'parent', 'parent' ), array( $artifact->theme_template, $parent_method->invoke( new WordPressCorePackageExecutor(), $artifact, 'demo' ) ), $format );
					} finally {
						$artifact->cleanup();
					}
				}
			}
		}

		foreach ( array(
			'missing' => '',
			'empty'   => 'Template: */',
			'late'    => str_repeat( ' ', 8192 ) . 'Template: parent',
			'invalid' => 'Template: ../parent */',
		) as $case => $template ) {
			$header_path = $this->make_zip( array( 'repository/demo/style.css' => "/* Theme Name: Demo */\nVersion: 1.2.3\n" . $template ) );
			$provider    = new GitHubFixtureProvider( $header_path, 'abc123' );
			$artifact    = PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), self::target( 'install', 'demo', null, 'theme' ), $this->custody );
			try {
				self::assertSame( 'invalid' === $case ? false : null, $parent_method->invoke( new WordPressCorePackageExecutor(), $artifact, 'demo' ), $case );
			} finally {
				$artifact->cleanup();
			}
		}
	}

	#[DataProvider( 'invalid_template_headers' )]
	public function test_rejects_invalid_theme_template_headers( string $template_css ): void {
		$this->assert_rejected( FailureReason::HEADER_UNREADABLE, $this->make_zip( array( 'repository/demo/style.css' => $template_css ) ), self::target( 'install', 'demo', null, 'theme' ), 'Template' );
	}

	/** @return array<string,array{0:string}> */
	public static function invalid_template_headers(): array {
		return array(
			'duplicate template' => array( "/*\nTheme Name: Demo\nVersion: 1.2.3\nTemplate: parent-a\nTemplate: parent-b\n*/\n" ),
			'trailing nul'       => array( "/*\nTheme Name: Demo\nVersion: 1.2.3\nTemplate: parent\x00\n*/\n" ),
			'trailing ffeed'     => array( "/*\nTheme Name: Demo\nVersion: 1.2.3\nTemplate: parent\x0C\n*/\n" ),
			'embedded vtab'      => array( "/*\nTheme Name: Demo\nVersion: 1.2.3\nTemplate: par\x0Bent\n*/\n" ),
			'unicode format'     => array( "/*\nTheme Name: Demo\nVersion: 1.2.3\nTemplate: parent\u{200B}\n*/\n" ),
			'overlong template'  => array( "/*\nTheme Name: Demo\nVersion: 1.2.3\nTemplate: " . str_repeat( 'a', 501 ) . "\n*/\n" ),
		);
	}

	public function test_header_length_window_compatibility_and_identity_boundaries(): void {
		self::assertSame( '1.2.3', $this->validate_zip( $this->make_zip( array( 'repository/demo/demo.php' => '<?php /* Plugin Name: ' . str_repeat( 'A', 500 ) . " */\n/* Version: 1.2.3 ?>\n" ) ), self::target() )['expected_version'] );

		foreach ( array(
			array( FailureReason::PLUGIN_MISSING, $this->make_zip( array( 'repository/demo/demo.php' => str_repeat( ' ', 8192 ) . self::plugin_source() ) ), self::target(), null ),
			array( FailureReason::VERSION_MISSING, $this->make_zip( array( 'repository/demo/demo.php' => "/* Plugin Name: Demo */\n/* Version: */\nRequires PHP: 8.3" ) ), self::target(), 'Version' ),
			array( FailureReason::COMPAT_INVALID, $this->make_zip( array( 'repository/demo/demo.php' => "<?php /* Plugin Name: Demo */\rVersion: 1.2.3 ?>\rRequires PHP: future */" ) ), self::target(), 'Requires PHP' ),
			array( FailureReason::HEADER_UNREADABLE, $this->plugin_zip( 'Plugin Name: ' . str_repeat( 'A', 501 ) . " */\nVersion: 1.2.3" ), self::target(), 'Plugin Name' ),
			array( FailureReason::HEADER_UNREADABLE, $this->make_zip( array( 'repository/demo/style.css' => '/* Theme Name: ' . str_repeat( 'T', 501 ) . " */\nVersion: 1.2.3\n" ) ), self::target( 'install', 'demo', null, 'theme' ), 'Theme Name' ),
			array( FailureReason::VERSION_INVALID, $this->plugin_zip( "Plugin Name: Demo\nVersion: " . str_repeat( '1', 501 ) ), self::target(), 'Version' ),
			array( FailureReason::COMPAT_INVALID, $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3-" . str_repeat( 'a', 497 ) ), self::target(), 'Requires PHP' ),
			array( FailureReason::VERSION_MISSING, $this->plugin_zip( 'Plugin Name: Demo' ), self::target(), 'Version' ),
			array( FailureReason::VERSION_INVALID, $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3 beta!" ), self::target(), 'Version' ),
			array( FailureReason::REQUIRES_NEWER_PHP, $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 999.0" ), self::target(), '999.0' ),
			array( FailureReason::REQUIRES_NEWER_WP, $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: 999.0" ), self::target(), '999.0' ),
			array( FailureReason::IDENTITY_MISMATCH, $this->plugin_zip(), self::target( 'update', 'demo', 'demo/missing.php' ), null ),
			array( FailureReason::PLUGIN_MISSING, $this->make_zip( array( 'repository/demo/demo.PHP' => self::plugin_source() ) ), self::target(), null ),
		) as [$reason, $path, $target, $detail] ) {
			$this->assert_rejected( $reason, $path, $target, $detail );
		}
	}

	public function test_path_safety_layout_collisions_numeric_roots_and_vcs_markers(): void {
		$second = self::plugin_source( "Plugin Name: Second\nVersion: 1.2.3" );
		foreach ( array(
			array(
				FailureReason::PATH_UNSAFE,
				array(
					'repository/demo/demo.php' => self::plugin_source(),
					'repository/../escape.php' => '<?php',
				),
				self::target(),
				'path_dot_segment',
			),
			array(
				FailureReason::PATH_COLLISION,
				array(
					'repository/demo'          => 'not a directory',
					'repository/demo/demo.php' => self::plugin_source(),
				),
				self::target(),
				null,
			),
			array(
				FailureReason::LAYOUT_INVALID,
				array(
					'repository/demo/demo.php' => self::plugin_source(),
					'other/readme.txt'         => 'second root',
				),
				self::target(),
				null,
			),
			array( FailureReason::SUBDIRECTORY_MISSING, array( 'repository/demo/demo.php' => self::plugin_source() ), self::target( 'install', 'plugin' ), null ),
			array(
				FailureReason::PATH_COLLISION,
				array(
					'repository/demo/demo.php'   => self::plugin_source(),
					'repository/Demo/second.php' => $second,
				),
				self::target(),
				null,
			),
			array(
				FailureReason::PATH_COLLISION,
				array(
					'repository/packages/demo/demo.php'   => self::plugin_source(),
					'repository/Packages/demo/second.php' => $second,
				),
				self::target( 'install', 'packages/demo' ),
				null,
			),
			array( FailureReason::PATH_COLLISION, array( 'repository/Demo/demo.php' => self::plugin_source() ), self::target(), null ),
			array(
				FailureReason::PATH_COLLISION,
				array(
					'repository/demo/demo.php' => self::plugin_source(),
					'repository/Demo'          => null,
				),
				self::target(),
				null,
			),
			array(
				FailureReason::PATH_UNSAFE,
				array(
					'repository/demo/demo.php' => self::plugin_source(),
					'repository/demo/.git'     => null,
				),
				self::target(),
				'path_root_vcs_marker',
			),
			array(
				FailureReason::MULTIPLE_PLUGINS,
				array(
					'repository/demo/demo.php'   => self::plugin_source(),
					'repository/demo/second.php' => $second,
				),
				self::target(),
				null,
			),
		) as [$reason, $entries, $target, $detail] ) {
			$this->assert_rejected( $reason, $this->make_zip( $entries ), $target, $detail );
		}

		foreach ( array(
			array( '123/demo/demo.php', self::target() ),
			array( '123/demo.php', self::target( 'install', null ) ),
		) as [$numeric_entry, $numeric_target] ) {
			$num_zip = $this->make_zip(
				array(
					'123'          => null,
					$numeric_entry => self::plugin_source(),
				)
			);
			self::assertSame( '1.2.3', $this->validate_zip( $num_zip, $numeric_target )['expected_version'], $numeric_entry );
		}

		self::assertSame(
			'1.2.3',
			$this->validate_zip(
				$this->make_zip(
					array(
						'repository/demo/demo.php'         => self::plugin_source(),
						'repository/demo-other/second.php' => self::plugin_source( "Plugin Name: Sibling\nVersion: 1.2.3" ),
					)
				),
				self::target()
			)['expected_version']
		);

		foreach ( array( '.git', '.GIT', '.svn', '.hg', '.bzr' ) as $vcs_marker ) {
			$this->assert_rejected(
				FailureReason::PATH_UNSAFE,
				$this->make_zip(
					array(
						'repository/demo/demo.php' => self::plugin_source(),
						'repository/demo/' . $vcs_marker . '/state' => 'marker',
					)
				),
				self::target(),
				'path_root_vcs_marker'
			);
			$this->assert_rejected(
				FailureReason::PATH_UNSAFE,
				$this->make_zip(
					array(
						'repository/packages/demo/demo.php' => self::plugin_source(),
						'repository/packages/demo/' . $vcs_marker => 'gitdir: ../fake',
					)
				),
				self::target( 'install', 'packages/demo' ),
				'path_root_vcs_marker'
			);
		}
		self::assertSame(
			'1.2.3',
			$this->validate_zip(
				$this->make_zip(
					array(
						'repository/packages/demo/demo.php' => self::plugin_source(),
						'repository/packages/demo/vendor/pkg/.git/config' => '[core]',
						'repository/packages/.git/config' => '[core]',
					)
				),
				self::target( 'install', 'packages/demo' )
			)['expected_version']
		);
	}

	public function test_cross_type_package_detection(): void {
		$plain_css  = "body {\n\tcolor: #111;\n}\n";
		$plain_php  = "<?php\n// Plain helper without a plugin header.\n";
		$theme_zip  = $this->make_zip(
			array(
				'repository/demo/style.css'     => "/*\nTheme Name: Demo Theme\nVersion: 1.2.3\n*/\n",
				'repository/demo/functions.php' => $plain_php,
			)
		);
		$plugin_zip = $this->plugin_zip();
		$plug_css   = $this->make_zip(
			array(
				'repository/demo/demo.php'  => self::plugin_source(),
				'repository/demo/style.css' => $plain_css,
			)
		);
		$theme_tgt  = self::target( 'install', 'demo', null, 'theme' );

		$this->assert_rejected( FailureReason::PACKAGE_TYPE_MISMATCH, $theme_zip, self::target() );
		$this->assert_rejected( FailureReason::PACKAGE_TYPE_MISMATCH, $plugin_zip, $theme_tgt );
		$this->assert_rejected( FailureReason::PACKAGE_TYPE_MISMATCH, $plug_css, $theme_tgt );
		self::assertSame( '1.2.3', $this->validate_zip( $plug_css, self::target() )['expected_version'] );
		self::assertSame( '1.2.3', $this->validate_zip( $theme_zip, $theme_tgt )['expected_version'] );
		$this->assert_rejected(
			FailureReason::PLUGIN_MISSING,
			$this->make_zip(
				array(
					'repository/demo/style.css' => $plain_css,
					'repository/demo/demo.php'  => $plain_php,
				)
			),
			self::target()
		);
		$this->assert_rejected( FailureReason::THEME_MISSING, $this->make_zip( array( 'repository/demo/demo.php' => $plain_php ) ), $theme_tgt );
		$this->assert_rejected(
			FailureReason::HEADER_MISSING,
			$this->make_zip(
				array(
					'repository/demo/style.css' => $plain_css,
					'repository/demo/index.php' => $plain_php,
				)
			),
			$theme_tgt,
			'Theme Name'
		);
	}

	public function test_runtime_php_and_wordpress_version_compatibility_and_semver_build_metadata(): void {
		$compat_php = $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3.0" );
		foreach ( array( '8.3.0-ubuntu1', '8.3.15-1+ubuntu22.04.1+deb.sury.org+1', '8.3.20-1~deb12u1', '8.3.0+build1', '8.3.0-alpine1' ) as $distro_php ) {
			self::assertSame( '1.2.3', $this->validate_zip( $compat_php, self::target(), '6.8', $distro_php )['expected_version'], $distro_php );
		}
		$this->assert_rejected( FailureReason::REQUIRES_NEWER_PHP, $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3.1" ), self::target(), '8.3.1', '6.8', '8.3.0-ubuntu1' );
		$this->assert_rejected( FailureReason::REQUIRES_NEWER_PHP, $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.4.0" ), self::target(), '8.4.0', '6.8', '8.4.0~rc1-1+ubuntu22.04.1+deb.sury.org+1' );
		self::assertSame( '1.2.3', $this->validate_zip( $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.4.0-beta1" ), self::target(), '6.8', '8.4.0~rc1-1+ubuntu22.04.1+deb.sury.org+1' )['expected_version'] );

		foreach ( array(
			'6.8' => array( '6.8-RC1', '6.8-beta1-59800', '6.8-src' ),
			'6.7' => array( '6.7-RC1', '6.7-beta1', '6.7-src' ),
		) as $required_wp => $runtimes ) {
			$wp_zip = $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: " . $required_wp );
			foreach ( $runtimes as $runtime_wp ) {
				self::assertSame( '1.2.3', $this->validate_zip( $wp_zip, self::target(), $runtime_wp )['expected_version'], $runtime_wp );
			}
		}
		$this->assert_rejected( FailureReason::REQUIRES_NEWER_WP, $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: 6.7.1" ), self::target(), '6.7.1', '6.7-RC1' );
		$this->assert_rejected( FailureReason::REQUIRES_NEWER_WP, $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: 6.8.1" ), self::target(), '6.8.1', '6.8-RC1' );

		foreach ( array( '1.2.3+build1', '1.2.3-beta.1+sha.abc_1' ) as $valid_build ) {
			self::assertSame( $valid_build, $this->validate_zip( $this->plugin_zip( "Plugin Name: Demo\nVersion: " . $valid_build ), self::target() )['expected_version'] );
		}
		foreach ( array( '1.2.3+', '1.2.3+a+b', '+1.2.3' ) as $bad_build_version ) {
			$this->assert_rejected( FailureReason::VERSION_INVALID, $this->plugin_zip( "Plugin Name: Demo\nVersion: " . $bad_build_version ), self::target(), 'Version' );
		}
	}

	public function test_zero_header_preservation_and_control_or_unicode_format_char_rejections(): void {
		self::assertSame( '0', $this->validate_zip( $this->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name:0\nVersion:0\n*/\n" ) ), self::target() )['expected_version'] );

		$zero_facts = $this->validate_zip( $this->make_zip( array( 'repository/demo/style.css' => "/*\nTheme Name:0\nVersion:0\nTemplate:0\n*/\n" ) ), self::target( 'install', 'demo', null, 'theme' ) );
		self::assertSame( array( '0', '0' ), array( $zero_facts['expected_version'], $zero_facts['theme_template'] ) );

		foreach ( array( "\x00", "\x0C", "\u{0085}", "\u{200B}", "\u{202E}", "\u{FEFF}", "\xFF" ) as $bad_char ) {
			$this->assert_rejected( FailureReason::HEADER_UNREADABLE, $this->plugin_zip( 'Plugin Name: Demo' . $bad_char . "\nVersion: 1.2.3" ), self::target(), 'Plugin Name' );
			$this->assert_rejected( FailureReason::VERSION_INVALID, $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3" . $bad_char ), self::target(), 'Version' );
			$this->assert_rejected( FailureReason::COMPAT_INVALID, $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3" . $bad_char ), self::target(), 'Requires PHP' );
		}
		$this->assert_rejected( FailureReason::HEADER_UNREADABLE, $this->plugin_zip( "Plugin Name: De\x0Bmo\nVersion: 1.2.3" ), self::target(), 'Plugin Name' );
		$this->assert_rejected( FailureReason::VERSION_INVALID, $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2\x0B.3" ), self::target(), 'Version' );
		$this->assert_rejected( FailureReason::COMPAT_INVALID, $this->plugin_zip( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.\x0B3" ), self::target(), 'Requires PHP' );
	}

	public function test_missing_empty_oversized_utf8_nfc_nfd_os_origins_polyglot_and_encrypted_archives(): void {
		self::assertNotNull( $this->workspace );
		$workspace     = $this->workspace;
		$valid         = $this->plugin_zip();
		$empty_archive = $workspace->write_file( 'empty.zip', '' );

		foreach ( array( $workspace->path( 'does-not-exist.zip' ), $workspace->root(), $empty_archive ) as $invalid_path ) {
			$this->assert_rejected( FailureReason::ZIP_INVALID, $invalid_path, self::target() );
		}

		$over_limit = TestWorkspace::assert_throws( fn () => $this->validator->validate( $valid, self::target(), 1, 20971520, '6.5' ), BranchFailure::class, 'direct validate() over compressed limit' );
		self::assertSame( array( FailureReason::COMPRESSED_TOO_LARGE, null ), array( $over_limit->reason, $over_limit->detail ) );

		$utf8_zip = $this->make_zip(
			array(
				'repository/demo/demo.php'        => self::plugin_source(),
				"repository/demo/caf\u{00E9}.txt" => 'utf8 content',
				'repository/demo/日本語/readme.txt'  => 'utf8 dir content',
			)
		);
		self::assertSame( '1.2.3', $this->validate_zip( $utf8_zip, self::target() )['expected_version'] );

		$nfc_nfd_duplicate = $this->make_zip(
			array(
				'repository/demo/demo.php'         => self::plugin_source(),
				"repository/demo/caf\u{00E9}.txt"  => 'nfc',
				"repository/demo/cafe\u{0301}.txt" => 'nfd',
			)
		);
		if ( class_exists( Normalizer::class ) && function_exists( 'mb_convert_case' ) ) {
			$this->assert_rejected( FailureReason::PATH_COLLISION, $nfc_nfd_duplicate, self::target() );
			$this->assert_rejected(
				FailureReason::PATH_COLLISION,
				$this->make_zip(
					array(
						"repository/caf\u{00E9}/demo.php" => self::plugin_source(),
						"repository/cafe\u{0301}/second.php" => self::plugin_source( "Plugin Name: Second\nVersion: 1.2.3" ),
					)
				),
				self::target( 'install', "caf\u{00E9}" )
			);
		} else {
			$this->assert_rejected( FailureReason::PATH_UNSAFE, $nfc_nfd_duplicate, self::target(), ! function_exists( 'mb_convert_case' ) ? 'utf8_mbstring_unavailable' : 'utf8_intl_unavailable' );
		}

		self::assertSame( '1.2.3', $this->validate_zip( $this->make_origin_zip( ZipArchive::OPSYS_OS_X, ( 0040755 << 16 ) | 0x10, 0100644 << 16 ), self::target() )['expected_version'] );
		$this->assert_rejected( FailureReason::ENTRY_UNSUPPORTED, $this->make_origin_zip( ZipArchive::OPSYS_OS_X, ( 0040755 << 16 ) | 0x10, 0100644 << 16, 0120777 << 16 ), self::target(), 'entry_type_special' );
		self::assertSame( '1.2.3', $this->validate_zip( $this->make_origin_zip( ZipArchive::OPSYS_WINDOWS_NTFS, 0x2010, 0x2020 ), self::target() )['expected_version'] );
		foreach ( array( 0x0420, 0x0040 ) as $ntfs_special_attr ) {
			$this->assert_rejected( FailureReason::ENTRY_UNSUPPORTED, $this->make_origin_zip( ZipArchive::OPSYS_WINDOWS_NTFS, 0x2010, 0x2020, $ntfs_special_attr ), self::target(), 'entry_type_special' );
		}

		$polyglot_zip = $workspace->make_polyglot_zip( 'repository/demo/CON.php', 'repository/demo/ok1.php', self::plugin_source(), 'polyglot.zip' );
		$poly_probe   = new ZipArchive();
		self::assertTrue( $poly_probe->open( $polyglot_zip, ZipArchive::RDONLY ) );
		$poly_probe->close();
		$this->assert_rejected( FailureReason::ZIP_INVALID, $polyglot_zip, self::target() );

		$encrypted_zip = $this->make_zip(
			array( 'repository/demo/demo.php' => self::plugin_source() ),
			static function ( ZipArchive $enc_arch ): void {
				$enc_arch->setEncryptionName( 'repository/demo/demo.php', ZipArchive::EM_AES_256, 'secret' );
			}
		);
		$enc_err       = TestWorkspace::assert_throws( fn () => $this->validate_zip( $encrypted_zip, self::target() ), BranchFailure::class, 'encrypted entry must be refused' );
		self::assertSame( array( FailureReason::ENTRY_ENCRYPTED, null ), array( $enc_err->reason, $enc_err->detail ) );
	}

	private static function plugin_source( string $headers = "Plugin Name: Demo\nVersion: 1.2.3" ): string {
		return "<?php\n/*\n{$headers}\n*/\n";
	}

	private static function target( string $operation = 'install', ?string $subdirectory = 'demo', ?string $installed_identifier = null, string $package_type = 'plugin' ): BranchTarget {
		return new BranchTarget( $package_type, 'demo', $operation, $subdirectory, $installed_identifier );
	}

	private function plugin_zip( string $headers = "Plugin Name: Demo\nVersion: 1.2.3" ): string {
		return $this->make_zip( array( 'repository/demo/demo.php' => self::plugin_source( $headers ) ) );
	}

	/**
	 * @param array<int|string,string|null>    $entries
	 * @param (Closure(ZipArchive): void)|null $configure
	 */
	private function make_zip( array $entries, ?Closure $configure = null ): string {
		self::assertNotNull( $this->workspace );
		return $this->workspace->make_zip( $entries, null, $configure );
	}

	private function make_origin_zip( int $origin_os, int $dir_attr, int $file_attr, ?int $extra_attr = null ): string {
		$entries = array(
			'repository/demo'          => null,
			'repository/demo/demo.php' => self::plugin_source(),
		);
		if ( null !== $extra_attr ) {
			$entries['repository/demo/special'] = 'target';
		}
		return $this->make_zip(
			$entries,
			static function ( ZipArchive $arch ) use ( $origin_os, $dir_attr, $file_attr, $extra_attr ): void {
				$arch->setExternalAttributesIndex( 0, $origin_os, $dir_attr );
				$arch->setExternalAttributesIndex( 1, $origin_os, $file_attr );
				if ( null !== $extra_attr ) {
					$arch->setExternalAttributesIndex( 2, $origin_os, $extra_attr );
				}
			}
		);
	}

	/** @return array{expanded:int,expected_version:string,requires_php:?string,theme_template:?string} */
	private function validate_zip( string $path, BranchTarget $target, string $wordpress_version = '6.5', string $php_version = PHP_VERSION ): array {
		return $this->validator->validate( $path, $target, 10485760, 20971520, $wordpress_version, $php_version );
	}

	private function assert_rejected( FailureReason $reason, string $path, BranchTarget $target, ?string $detail = null, string $wordpress_version = '6.5', string $php_version = PHP_VERSION ): void {
		$caught = TestWorkspace::assert_throws( fn () => $this->validate_zip( $path, $target, $wordpress_version, $php_version ), BranchFailure::class, 'expected ' . $reason->value );
		self::assertSame( $reason, $caught->reason );
		if ( null !== $detail ) {
			self::assertSame( $detail, $caught->detail );
		}
	}
}
