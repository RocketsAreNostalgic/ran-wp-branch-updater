<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
/**
 * Standalone proofs for secondary, nested-aliased, and duplicate-slug theme-root containment.
 *
 * Verifies deploy_theme() root resolution against $wp_theme_directories and get_theme_root().
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/wordpress-function-stubs.php';

use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\Tests\Support\RecordingUpdaterLock;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;

$workspace = TestWorkspace::create( 'ran-branch-entrypoints-theme-roots' );
$root      = $workspace->root();
foreach ( array( 'tmp', 'themes/dup', 'themes/nested/deep', 'secondary/alt', 'secondary/dup', 'secondary-sibling/alt', 'outside' ) as $dir ) {
	$workspace->make_dir( $dir );
}
foreach ( array(
	'themes/dup/style.css'         => "/* Theme Name: Dup Primary */\n",
	'themes/nested/deep/style.css' => "/* Theme Name: Deep */\n",
	'secondary/alt/style.css'      => "/* Theme Name: Alt */\n",
	'secondary/dup/style.css'      => "/* Theme Name: Dup Secondary */\n",
	'outside/style.css'            => "/* Theme Name: Outside */\n",
) as $rel_file => $contents ) {
	$workspace->write_file( $rel_file, $contents );
}
$long_alias = $root . '/very-long-symlink-alias-to-primary-themes-root';
symlink( $root . '/themes', $long_alias );
symlink( $root . '/outside', $root . '/secondary/linked' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_CONTENT_DIR.
define( 'WP_CONTENT_DIR', $root );

$make_zip = static fn ( string $slug ): string => $workspace->make_zip(
	array( 'repository/' . $slug . '/style.css' => "/*\nTheme Name: " . $slug . "\nVersion: 2.0.0\n*/\n" ),
	$slug . '.zip'
);
$copy_zip = static function ( string $source ): Closure {
	return static function ( string $dest, int $max ) use ( $source ): void {
		unset( $max );
		copy( $source, $dest );
	};
};

$alt_zip  = $make_zip( 'alt' );
$deep_zip = $make_zip( 'deep' );
$runner   = new BranchDeploymentRunner(
	new WordPressCorePackageExecutor(
		static function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
			unset( $offer );
			$slug  = (string) array_key_first( WordPressStubState::$disk_themes );
			$extra = array(
				'type'   => $type,
				'action' => $action,
				'theme'  => $slug,
			);
			WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, null, $extra );
			WordPressStubState::$disk_themes[ $slug ] = '2.0.0';
			WordPressStubState::do_action( 'upgrader_process_complete', new stdClass(), $extra );
			return true;
		}
	),
	$root . '/.maintenance'
);

// Register primary, longer symlink-aliased primary, secondary, and nested theme roots (plus non-string/blank noise).
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models WordPress $wp_theme_directories global.
$GLOBALS['wp_theme_directories'] = array( $long_alias, $root . '/themes', $root . '/secondary', $root . '/themes/nested', '', 123 );
$root_map                        = array(
	'alt'  => $root . '/secondary',
	'deep' => $root . '/themes/nested',
	'dup'  => $root . '/themes',
);
$noop                            = static function (): void {};

// 1. Secondary-root update succeeds when get_theme_root( $slug ) resolves to that secondary root.
WordPressStubState::reset( $root . '/themes', $root . '/tmp', $root_map );
WordPressStubState::$disk_themes['alt'] = '1.0.0';
TestWorkspace::assert_that( Outcome::DEPLOYED === $runner->deploy_theme( $root . '/secondary/alt/style.css', 'ref-sec', $copy_zip( $alt_zip ), new BranchDeploymentOptions( subdirectory: 'alt', lock: new RecordingUpdaterLock() ) )['outcome'], 'secondary root update succeeds when get_theme_root($slug) matches' );

// 2. Nested theme root under a longer symlink-aliased parent root matches cleanly via both canonical and aliased paths.
foreach ( array( $root . '/themes/nested/deep/style.css', $long_alias . '/nested/deep/style.css' ) as $nested_style ) {
	WordPressStubState::reset( $root . '/themes', $root . '/tmp', $root_map );
	WordPressStubState::$disk_themes['deep'] = '1.0.0';
	TestWorkspace::assert_that( Outcome::DEPLOYED === $runner->deploy_theme( $nested_style, 'ref-nested', $copy_zip( $deep_zip ), new BranchDeploymentOptions( subdirectory: 'deep', lock: new RecordingUpdaterLock() ) )['outcome'], 'nested theme root matches under longer symlink-aliased parent: ' . basename( dirname( dirname( $nested_style ) ) ) );
}

// 3. Duplicate-slug update targeting secondary root when primary root wins in get_theme_root( $slug ) is refused.
WordPressStubState::reset( $root . '/themes', $root . '/tmp', $root_map );
WordPressStubState::$disk_themes['dup'] = '1.0.0';
TestWorkspace::assert_throws( static fn () => $runner->deploy_theme( $root . '/secondary/dup/style.css', 'ref-dup', $noop, new BranchDeploymentOptions( subdirectory: 'dup' ) ), InvalidArgumentException::class, 'expected InvalidArgumentException: duplicate-slug update targeting shadowed secondary root' );

// 4. Secondary-root absolute path on install is refused (Core always installs into default get_theme_root()).
WordPressStubState::reset( $root . '/themes', $root . '/tmp', $root_map );
TestWorkspace::assert_throws( static fn () => $runner->deploy_theme( $root . '/secondary/alt/style.css', 'ref-inst', $noop, new BranchDeploymentOptions( operation: 'install', subdirectory: 'alt' ) ), InvalidArgumentException::class, 'expected InvalidArgumentException: secondary-root path on install' );
TestWorkspace::assert_throws( static fn () => $runner->deploy_theme( $root . '/themes/nested/deep/style.css', 'ref-inst', $noop, new BranchDeploymentOptions( operation: 'install', subdirectory: 'deep' ) ), InvalidArgumentException::class, 'expected InvalidArgumentException: nested secondary-root path on install' );

// 5. Sibling prefix and symlink escape against secondary root are refused.
TestWorkspace::assert_throws( static fn () => $runner->deploy_theme( $root . '/secondary-sibling/alt/style.css', 'ref', $noop ), InvalidArgumentException::class, 'expected InvalidArgumentException: secondary root sibling prefix' );
TestWorkspace::assert_throws( static fn () => $runner->deploy_theme( $root . '/secondary/linked/style.css', 'ref', $noop ), InvalidArgumentException::class, 'expected InvalidArgumentException: secondary root symlink escape' );
unset( $GLOBALS['wp_theme_directories'] );

echo "PASS 1.0 runner deploy_theme() secondary, nested-aliased, duplicate-slug, and install root verification proofs\n";
