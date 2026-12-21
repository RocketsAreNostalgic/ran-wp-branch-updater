<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;

/** Minimal host-side observations and dispatch for the installed proof. */
final class InstalledProofExecutor {
	public function target_directory( BranchTarget $target ): string {
		return ( 'plugin' === $target->package_type ? WP_PLUGIN_DIR : get_theme_root( $target->installed_identifier ?? $target->slug ) ) . '/' . $target->slug;
	}

	public function execute_core( BranchTarget $target, PreparedArchive $archive ): CorePackageExecutionResult {
		$core = new WordPressCorePackageExecutor();
		return match ( array( $target->operation, $target->package_type ) ) {
			array( 'install', 'plugin' ) => $core->install_plugin( $archive, $target->slug, $target->subdirectory ),
			array( 'install', 'theme' )  => $core->install_theme( $archive, $target->slug, $target->subdirectory ),
			array( 'update', 'plugin' )  => $core->update_plugin( $archive, $target->slug, $target->subdirectory, $target->installed_identifier ?? $target->slug . '/' . $target->slug . '.php', $target->allow_parent_vcs_checkout ),
			array( 'update', 'theme' )   => $core->update_theme( $archive, $target->slug, $target->subdirectory, $target->installed_identifier ?? $target->slug, $target->allow_parent_vcs_checkout ),
			default                      => throw new RuntimeException( 'Unsupported fixture operation.' ),
		};
	}

	/** @return array{identifier:string,version:string,active:bool} */
	public function installed_facts( BranchTarget $target ): array {
		$identifier = $target->expected_identifier ?? $target->installed_identifier ?? ( 'plugin' === $target->package_type ? $target->slug . '/' . $target->slug . '.php' : $target->slug );
		wp_cache_delete_multiple( array( 'alloptions', 'notoptions', 'active_plugins', 'stylesheet', 'template' ), 'options' );
		if ( 'plugin' === $target->package_type ) {
			$data    = get_plugin_data( WP_PLUGIN_DIR . '/' . $identifier, false, false );
			$version = $data['Version'];
			$active  = is_plugin_active( $identifier );
		} else {
			$theme = wp_get_theme( $identifier );
			$theme->cache_delete();
			$version = $theme->get( 'Version' );
			$active  = get_stylesheet() === $identifier || get_template() === $identifier;
		}
		if ( ! is_string( $version ) || '' === $version ) {
			throw new RuntimeException( 'Missing fixture version.' );
		}
		return array(
			'identifier' => $identifier,
			'version'    => $version,
			'active'     => $active,
		);
	}
}
