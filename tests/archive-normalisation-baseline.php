<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';

use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WPBranchUpdater\V1\Archive\ArchiveValidator;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\GitHubFixtureProvider;
use RAN\WPBranchUpdater\V1\HeaderFormattingFixtures;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;

$assert = static function ( bool $actual, string $message ): void {
	if ( ! $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML; preserve the actual failing fixture detail.
		throw new RuntimeException( 'FAIL: ' . $message );
	}
};

$assert( null === PackageDirectory::normalize( null ), 'optional package subdirectory remains nullable' );
$assert( null === PackageDirectory::normalize( '   ' ), 'blank package subdirectory remains nullable' );
$assert( 'packages/demo' === PackageDirectory::normalize( '  packages/demo/  ' ), 'shared path primitive preserves normalization behavior' );
$assert( 'demo' === PackageDirectory::slug( 'packages/demo' ), 'package subdirectory slug remains the final path segment' );
$assert( 'demo' === PackageDirectory::normalize_slug( 'demo' ), 'single-segment slug normalization remains local' );
$assert( 'demo' === PackageDirectory::installation_slug( 'provider-name', 'packages/demo' ), 'subdirectory remains installation-slug authority when present' );
$assert( 'provider-name' === PackageDirectory::installation_slug( 'provider-name', null ), 'provider slug remains installation fallback' );
$assert( 'mixed' === PackageDirectory::deployment_slug( 'MiXeD', null ), 'deployment slug remains lowercase' );

$root = __DIR__ . '/build/archive-normalisation-' . bin2hex( random_bytes( 4 ) );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Standalone CLI proof creates or cleans only its isolated local fixture files with native filesystem semantics.
if ( ! mkdir( $root, 0700, true ) ) {
	throw new RuntimeException( 'Cannot create archive baseline fixture directory.' );
}
$sequence = 0;
$zip      = static function ( array $entries ) use ( $root, &$sequence ): string {
	$path = sprintf( '%s/fixture-%02d.zip', $root, ++$sequence );
	$zip  = new ZipArchive();
	if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		throw new RuntimeException( 'Cannot create archive baseline ZIP.' );
	}
	foreach ( $entries as $name => $contents ) {
		if ( ! $zip->addFromString( $name, $contents ) ) {
			throw new RuntimeException( 'Cannot add archive baseline ZIP entry.' );
		}
	}
	$zip->close();
	return $path;
};
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture variable does not share WordPress runtime globals.
$plugin = static fn( string $headers = "Plugin Name: Demo\nVersion: 1.2.3" ): string => "<?php\n/*\n{$headers}\n*/\n";
$target = static fn(
	string $operation = 'install',
	?string $subdirectory = 'demo',
	?string $installed_identifier = null,
	string $package_type = 'plugin'
): BranchTarget => new BranchTarget(
	$package_type,
	'demo',
	$operation,
	$subdirectory,
	$installed_identifier
);

$validator = new ArchiveValidator();
$validate  = static function ( string $path, BranchTarget $t, string $wordpress_version = '6.5', string $php_version = PHP_VERSION ) use ( $validator ): array {
	return $validator->validate( $path, $t, 10485760, 20971520, $wordpress_version, $php_version );
};
$reject    = static function ( FailureReason $reason, string $path, BranchTarget $t, ?string $detail = null, string $wordpress_version = '6.5', string $php_version = PHP_VERSION ) use ( $validate, $assert ): void {
	try {
		$validate( $path, $t, $wordpress_version, $php_version );
		$assert( false, 'archive validation unexpectedly succeeded for reason ' . $reason->value );
	} catch ( BranchFailure $expected ) {
		$got_reason = null !== $expected->reason ? $expected->reason->value : 'null';
		$assert(
			$reason === $expected->reason && ( null === $detail || $detail === $expected->detail ),
			'archive validation reason remains ' . $reason->value . ( null !== $detail ? ':' . $detail : '' ) . ', got ' . $got_reason . ':' . ( $expected->detail ?? 'null' )
		);
	}
};

$valid      = $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3" ) ) );
$inspection = $validate( $valid, $target() );
$assert( '1.2.3' === $inspection['expected_version'] && '8.3' === $inspection['requires_php'] && null === $inspection['theme_template'], 'valid plugin exposes version and requires_php' );

// Formatting matches WordPress extraction; Template and Requires PHP are captured in the single pass.
$parent_method = new ReflectionMethod( WordPressCorePackageExecutor::class, 'theme_parent_from_archive' );
foreach ( array(
	'plugin' => 'Plugin Name',
	'theme'  => 'Theme Name',
) as $package_type => $name ) {
	foreach ( HeaderFormattingFixtures::variants( $name ) as $format => $contents ) {
		$file        = 'plugin' === $package_type ? 'demo.php' : 'style.css';
		$header_path = $zip( array( 'repository/demo/' . $file => $contents ) );
		$t           = new BranchTarget( $package_type, 'demo', 'install', 'demo' );
		$parsed      = $validate( $header_path, $t );
		$assert( '1.2.3' === $parsed['expected_version'], $package_type . ' accepts ' . $format );
		if ( 'theme' === $package_type ) {
			$assert( 'parent' === $parsed['theme_template'], 'ArchiveValidator extracts Template for ' . $format );
			$parent_path = $zip( array( 'repository/demo/style.css' => str_replace( 'Requires at least: 6.5', 'Requires at least:', $contents ) ) );
			$provider    = new GitHubFixtureProvider( $parent_path, 'abc123' );
			$artifact    = PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $t, $root . '/custody' );
			try {
				$assert( 'parent' === $artifact->theme_template && 'parent' === $parent_method->invoke( new WordPressCorePackageExecutor(), $artifact, 'demo' ), 'Template is carried on PreparedArchive for ' . $format );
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
	$contents    = "/* Theme Name: Demo */\nVersion: 1.2.3\n" . $template;
	$header_path = $zip( array( 'repository/demo/style.css' => $contents ) );
	$t           = new BranchTarget( 'theme', 'demo', 'install', 'demo' );
	$provider    = new GitHubFixtureProvider( $header_path, 'abc123' );
	$artifact    = PreparedArchive::download_and_validate( $provider->resolved_ref(), $provider->acquire(), $t, $root . '/custody' );
	try {
		$assert( ( 'invalid' === $case ? false : null ) === $parent_method->invoke( new WordPressCorePackageExecutor(), $artifact, 'demo' ), 'Template retains ' . $case . ' boundary' );
	} finally {
		$artifact->cleanup();
	}
}

// ArchiveValidator validates Template: in the single 8 KiB header pass (duplicate, control/format char, >500 bytes).
foreach ( array(
	'duplicate template' => "/*\nTheme Name: Demo\nVersion: 1.2.3\nTemplate: parent-a\nTemplate: parent-b\n*/\n",
	'trailing nul'       => "/*\nTheme Name: Demo\nVersion: 1.2.3\nTemplate: parent\x00\n*/\n",
	'trailing ffeed'     => "/*\nTheme Name: Demo\nVersion: 1.2.3\nTemplate: parent\x0C\n*/\n",
	'embedded vtab'      => "/*\nTheme Name: Demo\nVersion: 1.2.3\nTemplate: par\x0Bent\n*/\n",
	'unicode format'     => "/*\nTheme Name: Demo\nVersion: 1.2.3\nTemplate: parent\u{200B}\n*/\n",
	'overlong template'  => "/*\nTheme Name: Demo\nVersion: 1.2.3\nTemplate: " . str_repeat( 'a', 501 ) . "\n*/\n",
) as $template_label => $template_css ) {
	$bad_template_theme = $zip( array( 'repository/demo/style.css' => $template_css ) );
	$reject( FailureReason::HEADER_UNREADABLE, $bad_template_theme, $target( 'install', 'demo', null, 'theme' ), 'Template' );
}

$reject( FailureReason::PLUGIN_MISSING, $zip( array( 'repository/demo/demo.php' => str_repeat( ' ', 8192 ) . $plugin() ) ), $target() );
$reject( FailureReason::VERSION_MISSING, $zip( array( 'repository/demo/demo.php' => "/* Plugin Name: Demo */\n/* Version: */\nRequires PHP: 8.3" ) ), $target(), 'Version' );
$reject( FailureReason::COMPAT_INVALID, $zip( array( 'repository/demo/demo.php' => "<?php /* Plugin Name: Demo */\rVersion: 1.2.3 ?>\rRequires PHP: future */" ) ), $target(), 'Requires PHP' );
$assert( '1.2.3' === $validate( $zip( array( 'repository/demo/demo.php' => '<?php /* Plugin Name: ' . str_repeat( 'A', 500 ) . " */\n/* Version: 1.2.3 ?>\n" ) ), $target() )['expected_version'], '500-byte plugin header value is accepted' );
$reject( FailureReason::HEADER_UNREADABLE, $zip( array( 'repository/demo/demo.php' => $plugin( 'Plugin Name: ' . str_repeat( 'A', 501 ) . " */\nVersion: 1.2.3" ) ) ), $target(), 'Plugin Name' );
$reject( FailureReason::HEADER_UNREADABLE, $zip( array( 'repository/demo/style.css' => '/* Theme Name: ' . str_repeat( 'T', 501 ) . " */\nVersion: 1.2.3\n" ) ), $target( 'install', 'demo', null, 'theme' ), 'Theme Name' );
$reject( FailureReason::VERSION_INVALID, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: " . str_repeat( '1', 501 ) ) ) ), $target(), 'Version' );
$reject( FailureReason::COMPAT_INVALID, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3-" . str_repeat( 'a', 497 ) ) ) ), $target(), 'Requires PHP' );

$reject(
	FailureReason::PATH_UNSAFE,
	$zip(
		array(
			'repository/demo/demo.php' => $plugin(),
			'repository/../escape.php' => '<?php',
		)
	),
	$target(),
	'path_dot_segment'
);
$reject(
	FailureReason::PATH_COLLISION,
	$zip(
		array(
			'repository/demo'          => 'not a directory',
			'repository/demo/demo.php' => $plugin(),
		)
	),
	$target()
);
$reject(
	FailureReason::LAYOUT_INVALID,
	$zip(
		array(
			'repository/demo/demo.php' => $plugin(),
			'other/readme.txt'         => 'second root',
		)
	),
	$target()
);
$reject( FailureReason::SUBDIRECTORY_MISSING, $zip( array( 'repository/demo/demo.php' => $plugin() ) ), $target( 'install', 'plugin' ) );
// Case-variant and Unicode-folded subdirectory entries must reject as PATH_COLLISION instead of bypassing MULTIPLE_PLUGINS.
$reject(
	FailureReason::PATH_COLLISION,
	$zip(
		array(
			'repository/demo/demo.php'   => $plugin(),
			'repository/Demo/second.php' => $plugin( "Plugin Name: Second\nVersion: 1.2.3" ),
		)
	),
	$target()
);
$reject(
	FailureReason::PATH_COLLISION,
	$zip(
		array(
			'repository/packages/demo/demo.php'   => $plugin(),
			'repository/Packages/demo/second.php' => $plugin( "Plugin Name: Second\nVersion: 1.2.3" ),
		)
	),
	$target( 'install', 'packages/demo' )
);
$reject(
	FailureReason::PATH_COLLISION,
	$zip( array( 'repository/Demo/demo.php' => $plugin() ) ),
	$target()
);
$dir_case_zip = sprintf( '%s/fixture-%02d.zip', $root, ++$sequence );
$dir_case_arc = new ZipArchive();
if ( true !== $dir_case_arc->open( $dir_case_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
	throw new RuntimeException( 'Cannot create case-variant directory fixture ZIP.' );
}
$dir_case_arc->addFromString( 'repository/demo/demo.php', $plugin() );
$dir_case_arc->addEmptyDir( 'repository/Demo' );
$dir_case_arc->close();
$reject( FailureReason::PATH_COLLISION, $dir_case_zip, $target() );
// All-digit top-level directory entries remain valid strings despite PHP integer array keys.
foreach ( array(
	array( '123/demo/demo.php', $target() ),
	array( '123/demo.php', $target( 'install', null ) ),
) as [$numeric_entry, $numeric_target] ) {
	$num_zip = sprintf( '%s/fixture-%02d.zip', $root, ++$sequence );
	$num_arc = new ZipArchive();
	if ( true !== $num_arc->open( $num_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		throw new RuntimeException( 'Cannot create numeric-root fixture ZIP.' );
	}
	$num_arc->addEmptyDir( '123' );
	$num_arc->addFromString( $numeric_entry, $plugin() );
	$num_arc->close();
	$assert( '1.2.3' === $validate( $num_zip, $numeric_target )['expected_version'], 'numeric top-level directory entry passes validation: ' . $numeric_entry );
}
$assert(
	'1.2.3' === $validate(
		$zip(
			array(
				'repository/demo/demo.php'         => $plugin(),
				'repository/demo-other/second.php' => $plugin( "Plugin Name: Sibling\nVersion: 1.2.3" ),
			)
		),
		$target()
	)['expected_version'],
	'sibling directory sharing a prefix name does not false-positive as a subdirectory collision'
);
// VCS markers directly under a configured subdirectory root must fail closed with path_root_vcs_marker.
foreach ( array( '.git', '.GIT', '.svn', '.hg', '.bzr' ) as $vcs_marker ) {
	$reject(
		FailureReason::PATH_UNSAFE,
		$zip(
			array(
				'repository/demo/demo.php' => $plugin(),
				'repository/demo/' . $vcs_marker . '/state' => 'marker',
			)
		),
		$target(),
		'path_root_vcs_marker'
	);
	$reject(
		FailureReason::PATH_UNSAFE,
		$zip(
			array(
				'repository/packages/demo/demo.php'       => $plugin(),
				'repository/packages/demo/' . $vcs_marker => 'gitdir: ../fake',
			)
		),
		$target( 'install', 'packages/demo' ),
		'path_root_vcs_marker'
	);
}
$vcs_dir_zip = sprintf( '%s/fixture-%02d.zip', $root, ++$sequence );
$vcs_dir_arc = new ZipArchive();
if ( true !== $vcs_dir_arc->open( $vcs_dir_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
	throw new RuntimeException( 'Cannot create VCS directory fixture ZIP.' );
}
$vcs_dir_arc->addFromString( 'repository/demo/demo.php', $plugin() );
$vcs_dir_arc->addEmptyDir( 'repository/demo/.git' );
$vcs_dir_arc->close();
$reject( FailureReason::PATH_UNSAFE, $vcs_dir_zip, $target(), 'path_root_vcs_marker' );
$assert(
	'1.2.3' === $validate(
		$zip(
			array(
				'repository/packages/demo/demo.php' => $plugin(),
				'repository/packages/demo/vendor/pkg/.git/config' => '[core]',
				'repository/packages/.git/config'   => '[core]',
			)
		),
		$target( 'install', 'packages/demo' )
	)['expected_version'],
	'nested VCS markers and outside-subdirectory VCS markers do not false-positive'
);
$reject(
	FailureReason::MULTIPLE_PLUGINS,
	$zip(
		array(
			'repository/demo/demo.php'   => $plugin(),
			'repository/demo/second.php' => $plugin( "Plugin Name: Second\nVersion: 1.2.3" ),
		)
	),
	$target()
);
$reject( FailureReason::VERSION_MISSING, $zip( array( 'repository/demo/demo.php' => $plugin( 'Plugin Name: Demo' ) ) ), $target(), 'Version' );
$reject( FailureReason::VERSION_INVALID, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3 beta!" ) ) ), $target(), 'Version' );
$reject( FailureReason::REQUIRES_NEWER_PHP, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 999.0" ) ) ), $target(), '999.0' );
$reject( FailureReason::REQUIRES_NEWER_WP, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: 999.0" ) ) ), $target(), '999.0', '6.5' );
$reject( FailureReason::IDENTITY_MISMATCH, $zip( array( 'repository/demo/demo.php' => $plugin() ) ), $target( 'update', 'demo', 'demo/missing.php' ) );

// Cross-type detection.
$theme_style = "/*\nTheme Name: Demo Theme\nVersion: 1.2.3\n*/\n";
$plain_css   = "body {\n\tcolor: #111;\n}\n";
$plain_php   = "<?php\n// Plain helper without a plugin header.\n";
$theme_zip   = $zip(
	array(
		'repository/demo/style.css'     => $theme_style,
		'repository/demo/functions.php' => $plain_php,
	)
);
$plugin_zip  = $zip( array( 'repository/demo/demo.php' => $plugin() ) );
$plug_css    = $zip(
	array(
		'repository/demo/demo.php'  => $plugin(),
		'repository/demo/style.css' => $plain_css,
	)
);
$reject( FailureReason::PACKAGE_TYPE_MISMATCH, $theme_zip, $target() );
$reject( FailureReason::PACKAGE_TYPE_MISMATCH, $plugin_zip, $target( 'install', 'demo', null, 'theme' ) );
$reject( FailureReason::PACKAGE_TYPE_MISMATCH, $plug_css, $target( 'install', 'demo', null, 'theme' ) );
$assert( '1.2.3' === $validate( $plug_css, $target() )['expected_version'], 'valid plugin carrying a plain style.css passes' );
$assert( '1.2.3' === $validate( $theme_zip, $target( 'install', 'demo', null, 'theme' ) )['expected_version'], 'valid theme carrying a plain functions.php passes' );
$reject(
	FailureReason::PLUGIN_MISSING,
	$zip(
		array(
			'repository/demo/style.css' => $plain_css,
			'repository/demo/demo.php'  => $plain_php,
		)
	),
	$target()
);
$reject( FailureReason::THEME_MISSING, $zip( array( 'repository/demo/demo.php' => $plain_php ) ), $target( 'install', 'demo', null, 'theme' ) );
$reject(
	FailureReason::HEADER_MISSING,
	$zip(
		array(
			'repository/demo/style.css' => $plain_css,
			'repository/demo/index.php' => $plain_php,
		)
	),
	$target( 'install', 'demo', null, 'theme' ),
	'Theme Name'
);

// Runtime WP/PHP version compatibility normalization and +build rejection.
$compat_php = $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3.0" ) ) );
foreach ( array( '8.3.0-ubuntu1', '8.3.15-1+ubuntu22.04.1+deb.sury.org+1', '8.3.20-1~deb12u1', '8.3.0+build1', '8.3.0-alpine1' ) as $distro_php ) {
	$assert( '1.2.3' === $validate( $compat_php, $target(), '6.8', $distro_php )['expected_version'], 'distro-suffixed PHP satisfies Requires PHP: ' . $distro_php );
}
$reject( FailureReason::REQUIRES_NEWER_PHP, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3.1" ) ) ), $target(), '8.3.1', '6.8', '8.3.0-ubuntu1' );
$reject( FailureReason::REQUIRES_NEWER_PHP, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.4.0" ) ) ), $target(), '8.4.0', '6.8', '8.4.0~rc1-1+ubuntu22.04.1+deb.sury.org+1' );
$assert( '1.2.3' === $validate( $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.4.0-beta1" ) ) ), $target(), '6.8', '8.4.0~rc1-1+ubuntu22.04.1+deb.sury.org+1' )['expected_version'], 'tilde-separated PHP RC satisfies lower prerelease' );
foreach ( array( '6.8-RC1', '6.8-beta1-59800', '6.8-src' ) as $runtime_wp ) {
	$assert( '1.2.3' === $validate( $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: 6.8" ) ) ), $target(), $runtime_wp )['expected_version'], 'WP prerelease satisfies 6.8: ' . $runtime_wp );
}
foreach ( array( '6.7-RC1', '6.7-beta1', '6.7-src' ) as $runtime_wp_67 ) {
	$assert( '1.2.3' === $validate( $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: 6.7" ) ) ), $target(), $runtime_wp_67 )['expected_version'], 'WP prerelease satisfies Requires at least: 6.7 (matching Core is_wp_version_compatible): ' . $runtime_wp_67 );
}
$reject( FailureReason::REQUIRES_NEWER_WP, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: 6.7.1" ) ) ), $target(), '6.7.1', '6.7-RC1' );
$reject( FailureReason::REQUIRES_NEWER_WP, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3\nRequires at least: 6.8.1" ) ) ), $target(), '6.8.1', '6.8-RC1' );
$assert( '1.2.3+build1' === $validate( $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3+build1" ) ) ), $target() )['expected_version'], 'SemVer +build metadata is admitted in Version header' );
$assert( '1.2.3-beta.1+sha.abc_1' === $validate( $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3-beta.1+sha.abc_1" ) ) ), $target() )['expected_version'], 'prerelease with +build metadata is admitted in Version header' );
foreach ( array( '1.2.3+', '1.2.3+a+b', '+1.2.3' ) as $bad_build_version ) {
	$reject( FailureReason::VERSION_INVALID, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: " . $bad_build_version ) ) ), $target(), 'Version' );
}

// '0' header preservation and Unicode/control header rejections.
$assert( '0' === $validate( $zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name:0\nVersion:0\n*/\n" ) ), $target() )['expected_version'], 'Plugin Name:0 and Version:0 are preserved' );
$zero_theme = $zip( array( 'repository/demo/style.css' => "/*\nTheme Name:0\nVersion:0\nTemplate:0\n*/\n" ) );
$zero_facts = $validate( $zero_theme, $target( 'install', 'demo', null, 'theme' ) );
$assert( '0' === $zero_facts['expected_version'] && '0' === $zero_facts['theme_template'], 'Theme Name:0, Version:0, and Template:0 are preserved' );

foreach ( array( "\x00", "\x0C", "\u{0085}", "\u{200B}", "\u{202E}", "\u{FEFF}", "\xFF" ) as $bad_char ) {
	$reject( FailureReason::HEADER_UNREADABLE, $zip( array( 'repository/demo/demo.php' => $plugin( 'Plugin Name: Demo' . $bad_char . "\nVersion: 1.2.3" ) ) ), $target(), 'Plugin Name' );
	$reject( FailureReason::VERSION_INVALID, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3" . $bad_char ) ) ), $target(), 'Version' );
	$reject( FailureReason::COMPAT_INVALID, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.3" . $bad_char ) ) ), $target(), 'Requires PHP' );
}
$reject( FailureReason::HEADER_UNREADABLE, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: De\x0Bmo\nVersion: 1.2.3" ) ) ), $target(), 'Plugin Name' );
$reject( FailureReason::VERSION_INVALID, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2\x0B.3" ) ) ), $target(), 'Version' );
$reject( FailureReason::COMPAT_INVALID, $zip( array( 'repository/demo/demo.php' => $plugin( "Plugin Name: Demo\nVersion: 1.2.3\nRequires PHP: 8.\x0B3" ) ) ), $target(), 'Requires PHP' );
$reject( FailureReason::PLUGIN_MISSING, $zip( array( 'repository/demo/demo.PHP' => $plugin() ) ), $target() );

// Missing/unreadable/0-byte ZIP vs compressed limit, UTF-8 admission, NFC/NFD & Unicode case collisions, and OS origins.
$empty_archive = $root . '/empty.zip';
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create a zero-byte fixture to prove ZIP_INVALID vs COMPRESSED_TOO_LARGE.
file_put_contents( $empty_archive, '' );
$reject( FailureReason::ZIP_INVALID, $root . '/does-not-exist.zip', $target() );
$reject( FailureReason::ZIP_INVALID, $root, $target() );
$reject( FailureReason::ZIP_INVALID, $empty_archive, $target() );
try {
	$validator->validate( $valid, $target(), 1, 20971520, '6.5' );
	$assert( false, 'direct validate() over compressed limit must fail' );
} catch ( BranchFailure $expected ) {
	$assert( FailureReason::COMPRESSED_TOO_LARGE === $expected->reason && null === $expected->detail, 'direct validate() over compressed limit emits COMPRESSED_TOO_LARGE' );
}

$utf8_zip = $zip(
	array(
		'repository/demo/demo.php'        => $plugin(),
		"repository/demo/caf\u{00E9}.txt" => 'utf8 content',
		'repository/demo/日本語/readme.txt'  => 'utf8 dir content',
	)
);
$assert( '1.2.3' === $validate( $utf8_zip, $target() )['expected_version'], 'valid non-ASCII UTF-8 archive paths are admitted' );

$nfc_nfd_duplicate = $zip(
	array(
		'repository/demo/demo.php'         => $plugin(),
		"repository/demo/caf\u{00E9}.txt"  => 'nfc',
		"repository/demo/cafe\u{0301}.txt" => 'nfd',
	)
);
if ( class_exists( \Normalizer::class ) && function_exists( 'mb_convert_case' ) ) {
	$reject( FailureReason::PATH_COLLISION, $nfc_nfd_duplicate, $target() );
	$reject(
		FailureReason::PATH_COLLISION,
		$zip(
			array(
				"repository/caf\u{00E9}/demo.php"    => $plugin(),
				"repository/cafe\u{0301}/second.php" => $plugin( "Plugin Name: Second\nVersion: 1.2.3" ),
			)
		),
		$target( 'install', "caf\u{00E9}" )
	);
} else {
	$expected_utf8_detail = ! function_exists( 'mb_convert_case' ) ? 'utf8_mbstring_unavailable' : 'utf8_intl_unavailable';
	$reject( FailureReason::PATH_UNSAFE, $nfc_nfd_duplicate, $target(), $expected_utf8_detail );
}

$origin_zip = static function ( int $origin_os, int $dir_attr, int $file_attr, ?int $extra_attr = null ) use ( $root, &$sequence, $plugin ): string {
	$path = sprintf( '%s/fixture-%02d.zip', $root, ++$sequence );
	$arch = new ZipArchive();
	if ( true !== $arch->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		throw new RuntimeException( 'Cannot create origin fixture ZIP.' );
	}
	$arch->addEmptyDir( 'repository/demo' );
	$arch->setExternalAttributesIndex( 0, $origin_os, $dir_attr );
	$arch->addFromString( 'repository/demo/demo.php', $plugin() );
	$arch->setExternalAttributesIndex( 1, $origin_os, $file_attr );
	if ( null !== $extra_attr ) {
		$arch->addFromString( 'repository/demo/special', 'target' );
		$arch->setExternalAttributesIndex( 2, $origin_os, $extra_attr );
	}
	$arch->close();
	return $path;
};
$assert( '1.2.3' === $validate( $origin_zip( ZipArchive::OPSYS_OS_X, ( 0040755 << 16 ) | 0x10, 0100644 << 16 ), $target() )['expected_version'], 'macOS / OS X regular files and directories are accepted' );
$reject( FailureReason::ENTRY_UNSUPPORTED, $origin_zip( ZipArchive::OPSYS_OS_X, ( 0040755 << 16 ) | 0x10, 0100644 << 16, 0120777 << 16 ), $target(), 'entry_type_special' );
$assert( '1.2.3' === $validate( $origin_zip( ZipArchive::OPSYS_WINDOWS_NTFS, 0x2010, 0x2020 ), $target() )['expected_version'], 'Windows NTFS regular files and directories are accepted' );
foreach ( array( 0x0420, 0x0040 ) as $ntfs_special_attr ) {
	$reject( FailureReason::ENTRY_UNSUPPORTED, $origin_zip( ZipArchive::OPSYS_WINDOWS_NTFS, 0x2010, 0x2020, $ntfs_special_attr ), $target(), 'entry_type_special' );
}

// Inconsistent local/central ZIP headers (two-view archive) fail closed under ZipArchive::CHECKCONS.
$polyglot_zip = $root . '/polyglot.zip';
$poly_payload = $plugin();
$poly_local   = 'repository/demo/CON.php';
$poly_central = 'repository/demo/ok1.php';
$poly_crc     = crc32( $poly_payload );
$poly_len     = strlen( $poly_payload );
$poly_lfh     = pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $poly_crc, $poly_len, $poly_len, strlen( $poly_local ), 0 ) . $poly_local . $poly_payload;
$poly_cdh     = pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 0x0314, 20, 0, 0, 0, 0, $poly_crc, $poly_len, $poly_len, strlen( $poly_central ), 0, 0, 0, 0, 0100644 << 16, 0 ) . $poly_central;
$poly_eocd    = pack( 'VvvvvVVv', 0x06054b50, 0, 0, 1, 1, strlen( $poly_cdh ), strlen( $poly_lfh ), 0 );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated synthetic polyglot ZIP fixture.
file_put_contents( $polyglot_zip, $poly_lfh . $poly_cdh . $poly_eocd );
$poly_probe = new ZipArchive();
$assert( true === $poly_probe->open( $polyglot_zip, ZipArchive::RDONLY ), 'inconsistent ZIP fixture opens without CHECKCONS' );
$poly_probe->close();
$reject( FailureReason::ZIP_INVALID, $polyglot_zip, $target() );

// Encrypted entry fails with ENTRY_ENCRYPTED and null detail.
$encrypted_zip = $root . '/encrypted.zip';
$enc_arch      = new ZipArchive();
$assert( true === $enc_arch->open( $encrypted_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'Encrypted fixture ZIP opens' );
$enc_arch->addFromString( 'repository/demo/demo.php', $plugin() );
$enc_arch->setEncryptionName( 'repository/demo/demo.php', ZipArchive::EM_AES_256, 'secret' );
$enc_arch->close();
try {
	$validate( $encrypted_zip, $target() );
	$assert( false, 'encrypted entry must be refused' );
} catch ( BranchFailure $expected ) {
	$assert( FailureReason::ENTRY_ENCRYPTED === $expected->reason && null === $expected->detail, 'encrypted entry fails with ENTRY_ENCRYPTED and null detail' );
}

// phpcs:ignore Universal.Operators.DisallowShortTernary.Found,WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture variable does not share WordPress runtime globals.
foreach ( glob( $root . '/*.zip' ) ?: array() as $path ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Standalone CLI proof cleans only its isolated local fixture files.
	unlink( $path );
}
if ( is_dir( $root . '/custody' ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the empty synthetic custody directory.
	rmdir( $root . '/custody' );
}
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Standalone CLI proof cleans only its isolated local fixture directory.
rmdir( $root );

echo "PASS archive safety, shared package-subdirectory policy, identity, header, Template, and compatibility baseline\n";
