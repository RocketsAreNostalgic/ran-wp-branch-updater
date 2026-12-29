<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
/**
 * Standalone validation proofs for BranchTarget and BranchDeploymentOptions identifiers.
 *
 * Verifies slug case preservation, identifier constraints, commit pins, downgrade opt-in,
 * and subdirectory VCS-marker normalization/refusal.
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';

use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;

$reject_invalid = static function ( callable $operation, string $expected_message, string $context ): void {
	$caught = TestWorkspace::assert_throws( $operation, InvalidArgumentException::class, $context );
	TestWorkspace::assert_that( $expected_message === $caught->getMessage(), $context . ' (unexpected message: ' . $caught->getMessage() . ')' );
};

foreach ( array( 'plugin', 'theme' ) as $package_type ) {
	$identifier = 'plugin' === $package_type ? 'MixedCase/Bootstrap.php' : 'MixedCase';
	$target     = new BranchTarget( $package_type, 'MixedCase', 'update', installed_identifier: $identifier );
	TestWorkspace::assert_that( 'MixedCase' === $target->slug, 'Installed folder admission must preserve case.' );
	new BranchTarget( $package_type, 'MixedCase', 'install', expected_identifier: $identifier );
}

$long_slug = str_repeat( 'A', 191 );
new BranchTarget( 'theme', $long_slug, 'update', installed_identifier: $long_slug );
foreach ( array( '', '.hidden', 'x/demo', 'Demo ', "Demo\n", str_repeat( 'A', 192 ) ) as $slug ) {
	$reject_invalid( static fn () => new BranchTarget( 'plugin', $slug, 'install' ), 'Invalid branch target.', 'Invalid folder name was admitted.' );
}

foreach ( array( '', 'demo/../demo.php', 'demo/main.php ', '/demo/main.php', 'demo/main.PHP', 'demo/' . str_repeat( 'a', 183 ) . '.php', 'other/main.php', 'demo/nested/main.php', 'demo\\main.php' ) as $identifier ) {
	$reject_invalid( static fn () => new BranchTarget( 'plugin', 'demo', 'install', expected_identifier: $identifier ), 'Invalid expected installation identifier.', 'Invalid exact installation identifier was admitted.' );
}
$reject_invalid( static fn () => new BranchTarget( 'plugin', 'demo', 'update', installed_identifier: 'demo/demo.php', expected_identifier: 'demo/main.php' ), 'Invalid expected installation identifier.', 'An update was admitted with an initial-install identifier.' );

// Selected commit and allow_downgrade invariants.
foreach ( array( 40, 64 ) as $commit_len ) {
	$commit  = str_repeat( 'a', $commit_len );
	$allowed = new BranchTarget( 'plugin', 'demo', 'update', installed_identifier: 'demo/demo.php', selected_commit: $commit, allow_downgrade: true );
	TestWorkspace::assert_that( $commit === $allowed->selected_commit && $allowed->allow_downgrade, 'Valid commit pin and explicit allow_downgrade must be preserved.' );
}
$reject_invalid( static fn () => new BranchTarget( 'plugin', 'demo', 'update', installed_identifier: 'demo/demo.php', allow_downgrade: true ), 'Downgrade requires an explicit selected commit.', 'allow_downgrade without selected_commit was admitted.' );
foreach ( array( 'abc123', str_repeat( 'A', 40 ), str_repeat( 'a', 41 ), ' ' . str_repeat( 'a', 40 ) ) as $bad_commit ) {
	$reject_invalid( static fn () => new BranchTarget( 'plugin', 'demo', 'install', selected_commit: $bad_commit ), 'Invalid selected commit.', 'Invalid selected commit was admitted.' );
}

$padded_subdir = new BranchTarget( 'plugin', 'demo', 'update', subdirectory: '  packages/demo/  ', installed_identifier: 'demo/demo.php' );
TestWorkspace::assert_that( 'packages/demo' === $padded_subdir->subdirectory, 'Valid subdirectory must be normalized on target construction.' );
$blank_subdir = new BranchTarget( 'plugin', 'demo', 'update', subdirectory: '   ', installed_identifier: 'demo/demo.php' );
TestWorkspace::assert_that( null === $blank_subdir->subdirectory, 'Blank subdirectory must normalize to null on target construction.' );
foreach ( array( '../escape', '/demo', 'demo\\sub', 'packages//demo', "demo\n", 'packages/%2e%2e/demo', '.git', '  .GIT/  ', 'packages/.git', 'packages/.git/demo', '.svn', 'a/.SVN/b', '.hg/demo', 'a/.bzr' ) as $invalid_subdir ) {
	TestWorkspace::assert_throws( static fn () => new BranchTarget( 'plugin', 'demo', 'update', subdirectory: $invalid_subdir, installed_identifier: 'demo/demo.php' ), InvalidArgumentException::class, 'Invalid subdirectory was admitted on target construction: ' . $invalid_subdir );
	TestWorkspace::assert_throws( static fn () => new BranchDeploymentOptions( subdirectory: $invalid_subdir ), InvalidArgumentException::class, 'Invalid subdirectory was admitted on options construction: ' . $invalid_subdir );
}
foreach ( array( '.github/demo', 'packages/.wordpress-org/demo' ) as $allowed_dot_subdir ) {
	$dot_target  = new BranchTarget( 'plugin', 'demo', 'update', subdirectory: $allowed_dot_subdir, installed_identifier: 'demo/demo.php' );
	$dot_options = new BranchDeploymentOptions( subdirectory: $allowed_dot_subdir );
	TestWorkspace::assert_that( $allowed_dot_subdir === $dot_target->subdirectory && $allowed_dot_subdir === $dot_options->subdirectory, 'Non-VCS dot-prefixed subdirectory must remain allowed: ' . $allowed_dot_subdir );
}
foreach ( array( 'plugin', 'theme' ) as $package_type ) {
	$reject_invalid( static fn () => new BranchTarget( $package_type, 'demo', 'update', installed_identifier: null ), 'Update requires an installed package identifier.', 'Update target without installed_identifier was admitted for ' . $package_type );
}
foreach ( array( 'update', 'install' ) as $operation ) {
	foreach ( array( 'other/other.php', 'Demo/demo.php', 'MixedCase/Bootstrap.php' ) as $mismatched_plugin_id ) {
		$reject_invalid( static fn () => new BranchTarget( 'plugin', 'demo', $operation, installed_identifier: $mismatched_plugin_id ), 'Invalid installed package identifier.', 'Mismatched plugin installed identifier was admitted: ' . $mismatched_plugin_id );
	}
	foreach ( array( 'other', 'Demo', 'MixedCase' ) as $mismatched_theme_id ) {
		$reject_invalid( static fn () => new BranchTarget( 'theme', 'demo', $operation, installed_identifier: $mismatched_theme_id ), 'Invalid installed package identifier.', 'Mismatched theme installed identifier was admitted: ' . $mismatched_theme_id );
	}
}
foreach ( array( '', 'demo', 'demo/demo.php ', ' demo/demo.php', 'other/demo/demo.php', 'demo/demo.txt', 'demo/demo.PHP', '../demo.php', 'con/demo.php', "demo/\0demo.php", 'demo//demo.php', 'demo/demo.php/', 'demo/' . str_repeat( 'a', 183 ) . '.php' ) as $invalid_plugin_id ) {
	$reject_invalid( static fn () => new BranchTarget( 'plugin', 'demo', 'update', installed_identifier: $invalid_plugin_id ), 'Invalid installed package identifier.', 'Invalid plugin installed identifier was admitted: ' . $invalid_plugin_id );
}
foreach ( array( '', 'demo/style.css', '../demo', 'demo ', ' demo', 'con', 'demo.', str_repeat( 'a', 192 ), "demo\n" ) as $invalid_theme_id ) {
	$reject_invalid( static fn () => new BranchTarget( 'theme', 'demo', 'update', installed_identifier: $invalid_theme_id ), 'Invalid installed package identifier.', 'Invalid theme installed identifier was admitted: ' . $invalid_theme_id );
}

echo "PASS branch target and installed package identifier policy\n";
