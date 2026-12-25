<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';

use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;

foreach ( array( 'plugin', 'theme' ) as $package_type ) {
	$identifier = 'plugin' === $package_type ? 'MixedCase/Bootstrap.php' : 'MixedCase';
	$target     = new BranchTarget( $package_type, 'MixedCase', 'update', installed_identifier: $identifier );
	if ( 'MixedCase' !== $target->slug ) {
		throw new RuntimeException( 'Installed folder admission must preserve case.' );
	}
	new BranchTarget( $package_type, 'MixedCase', 'install', expected_identifier: $identifier );
}

$long_slug = str_repeat( 'A', 191 );
new BranchTarget( 'theme', $long_slug, 'update', installed_identifier: $long_slug );
foreach ( array( '', '.hidden', 'x/demo', 'Demo ', "Demo\n", str_repeat( 'A', 192 ) ) as $slug ) {
	try {
		new BranchTarget( 'plugin', $slug, 'install' );
		throw new LogicException( 'Invalid folder name was admitted.' );
	} catch ( InvalidArgumentException $expected ) {
		if ( 'Invalid branch target.' !== $expected->getMessage() ) {
			throw $expected;
		}
	}
}

foreach ( array( '', 'demo/../demo.php', 'demo/main.php ', '/demo/main.php', 'demo/main.PHP', 'demo/' . str_repeat( 'a', 183 ) . '.php', 'other/main.php', 'demo/nested/main.php', 'demo\\main.php' ) as $identifier ) {
	try {
		new BranchTarget( 'plugin', 'demo', 'install', expected_identifier: $identifier );
		throw new LogicException( 'Invalid exact installation identifier was admitted.' );
	} catch ( InvalidArgumentException $expected ) {
		if ( 'Invalid expected installation identifier.' !== $expected->getMessage() ) {
			throw $expected;
		}
	}
}
try {
	new BranchTarget( 'plugin', 'demo', 'update', installed_identifier: 'demo/demo.php', expected_identifier: 'demo/main.php' );
	throw new LogicException( 'An update was admitted with an initial-install identifier.' );
} catch ( InvalidArgumentException $expected ) {
	if ( 'Invalid expected installation identifier.' !== $expected->getMessage() ) {
		throw $expected;
	}
}

// Selected commit and allow_downgrade invariants.
foreach ( array( 40, 64 ) as $commit_len ) {
	$commit  = str_repeat( 'a', $commit_len );
	$allowed = new BranchTarget( 'plugin', 'demo', 'update', installed_identifier: 'demo/demo.php', selected_commit: $commit, allow_downgrade: true );
	if ( $commit !== $allowed->selected_commit || ! $allowed->allow_downgrade ) {
		throw new RuntimeException( 'Valid commit pin and explicit allow_downgrade must be preserved.' );
	}
}
try {
	new BranchTarget( 'plugin', 'demo', 'update', installed_identifier: 'demo/demo.php', allow_downgrade: true );
	throw new LogicException( 'allow_downgrade without selected_commit was admitted.' );
} catch ( InvalidArgumentException $expected ) {
	if ( 'Downgrade requires an explicit selected commit.' !== $expected->getMessage() ) {
		throw $expected;
	}
}
foreach ( array( 'abc123', str_repeat( 'A', 40 ), str_repeat( 'a', 41 ), ' ' . str_repeat( 'a', 40 ) ) as $bad_commit ) {
	try {
		new BranchTarget( 'plugin', 'demo', 'install', selected_commit: $bad_commit );
		throw new LogicException( 'Invalid selected commit was admitted.' );
	} catch ( InvalidArgumentException $expected ) {
		if ( 'Invalid selected commit.' !== $expected->getMessage() ) {
			throw $expected;
		}
	}
}

$padded_subdir = new BranchTarget( 'plugin', 'demo', 'update', subdirectory: '  packages/demo/  ', installed_identifier: 'demo/demo.php' );
if ( 'packages/demo' !== $padded_subdir->subdirectory ) {
	throw new RuntimeException( 'Valid subdirectory must be normalized on target construction.' );
}
$blank_subdir = new BranchTarget( 'plugin', 'demo', 'update', subdirectory: '   ', installed_identifier: 'demo/demo.php' );
if ( null !== $blank_subdir->subdirectory ) {
	throw new RuntimeException( 'Blank subdirectory must normalize to null on target construction.' );
}
foreach ( array( '../escape', '/demo', 'demo\\sub', 'packages//demo', "demo\n", 'packages/%2e%2e/demo', '.git', '  .GIT/  ', 'packages/.git', 'packages/.git/demo', '.svn', 'a/.SVN/b', '.hg/demo', 'a/.bzr' ) as $invalid_subdir ) {
	try {
		new BranchTarget( 'plugin', 'demo', 'update', subdirectory: $invalid_subdir, installed_identifier: 'demo/demo.php' );
		throw new LogicException( 'Invalid subdirectory was admitted on target construction: ' . $invalid_subdir );
	} catch ( InvalidArgumentException ) {
		// Expected rejection.
		$rejected = true;
	}
	try {
		new BranchDeploymentOptions( subdirectory: $invalid_subdir );
		throw new LogicException( 'Invalid subdirectory was admitted on options construction: ' . $invalid_subdir );
	} catch ( InvalidArgumentException ) {
		// Expected rejection.
		$rejected = true;
	}
}
foreach ( array( '.github/demo', 'packages/.wordpress-org/demo' ) as $allowed_dot_subdir ) {
	$dot_target  = new BranchTarget( 'plugin', 'demo', 'update', subdirectory: $allowed_dot_subdir, installed_identifier: 'demo/demo.php' );
	$dot_options = new BranchDeploymentOptions( subdirectory: $allowed_dot_subdir );
	if ( $allowed_dot_subdir !== $dot_target->subdirectory || $allowed_dot_subdir !== $dot_options->subdirectory ) {
		throw new RuntimeException( 'Non-VCS dot-prefixed subdirectory must remain allowed: ' . $allowed_dot_subdir );
	}
}
foreach ( array( 'plugin', 'theme' ) as $package_type ) {
	try {
		new BranchTarget( $package_type, 'demo', 'update', installed_identifier: null );
		throw new LogicException( 'Update target without installed_identifier was admitted for ' . $package_type );
	} catch ( InvalidArgumentException $expected ) {
		if ( 'Update requires an installed package identifier.' !== $expected->getMessage() ) {
			throw $expected;
		}
	}
}
foreach ( array( 'update', 'install' ) as $operation ) {
	foreach ( array( 'other/other.php', 'Demo/demo.php', 'MixedCase/Bootstrap.php' ) as $mismatched_plugin_id ) {
		try {
			new BranchTarget( 'plugin', 'demo', $operation, installed_identifier: $mismatched_plugin_id );
			throw new LogicException( 'Mismatched plugin installed identifier was admitted: ' . $mismatched_plugin_id );
		} catch ( InvalidArgumentException $expected ) {
			if ( 'Invalid installed package identifier.' !== $expected->getMessage() ) {
				throw $expected;
			}
		}
	}
	foreach ( array( 'other', 'Demo', 'MixedCase' ) as $mismatched_theme_id ) {
		try {
			new BranchTarget( 'theme', 'demo', $operation, installed_identifier: $mismatched_theme_id );
			throw new LogicException( 'Mismatched theme installed identifier was admitted: ' . $mismatched_theme_id );
		} catch ( InvalidArgumentException $expected ) {
			if ( 'Invalid installed package identifier.' !== $expected->getMessage() ) {
				throw $expected;
			}
		}
	}
}
foreach ( array( '', 'demo', 'demo/demo.php ', ' demo/demo.php', 'other/demo/demo.php', 'demo/demo.txt', 'demo/demo.PHP', '../demo.php', 'con/demo.php', "demo/\0demo.php", 'demo//demo.php', 'demo/demo.php/', 'demo/' . str_repeat( 'a', 183 ) . '.php' ) as $invalid_plugin_id ) {
	try {
		new BranchTarget( 'plugin', 'demo', 'update', installed_identifier: $invalid_plugin_id );
		throw new LogicException( 'Invalid plugin installed identifier was admitted: ' . $invalid_plugin_id );
	} catch ( InvalidArgumentException $expected ) {
		if ( 'Invalid installed package identifier.' !== $expected->getMessage() ) {
			throw $expected;
		}
	}
}
foreach ( array( '', 'demo/style.css', '../demo', 'demo ', ' demo', 'con', 'demo.', str_repeat( 'a', 192 ), "demo\n" ) as $invalid_theme_id ) {
	try {
		new BranchTarget( 'theme', 'demo', 'update', installed_identifier: $invalid_theme_id );
		throw new LogicException( 'Invalid theme installed identifier was admitted: ' . $invalid_theme_id );
	} catch ( InvalidArgumentException $expected ) {
		if ( 'Invalid installed package identifier.' !== $expected->getMessage() ) {
			throw $expected;
		}
	}
}

echo "PASS branch target and installed package identifier policy\n";
