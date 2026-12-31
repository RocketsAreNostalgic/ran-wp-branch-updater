<?php
/**
 * Unit tests for secondary, nested-aliased, and duplicate-slug theme-root containment.
 *
 * Verifies deploy_theme() root resolution against $wp_theme_directories and get_theme_root().
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\Tests\Support\RecordingUpdaterLock;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use stdClass;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class RunnerEntrypointsThemeRootsTest extends TestCase {
	private ?TestWorkspace $workspace = null;
	private string $root              = '';
	private string $long_alias        = '';

	/** @var array<string,string> */
	private array $root_map = array();

	#[Before]
	protected function set_up(): void {
		require_once __DIR__ . '/Support/wordpress-function-stubs.php';

		$this->workspace = TestWorkspace::create( 'ran-branch-entrypoints-theme-roots' );
		$this->root      = $this->workspace->root();
		foreach ( array( 'tmp', 'themes/dup', 'themes/nested/deep', 'secondary/alt', 'secondary/dup', 'secondary-sibling/alt', 'outside' ) as $dir ) {
			$this->workspace->make_dir( $dir );
		}
		foreach ( array(
			'themes/dup/style.css'         => "/* Theme Name: Dup Primary */\n",
			'themes/nested/deep/style.css' => "/* Theme Name: Deep */\n",
			'secondary/alt/style.css'      => "/* Theme Name: Alt */\n",
			'secondary/dup/style.css'      => "/* Theme Name: Dup Secondary */\n",
			'outside/style.css'            => "/* Theme Name: Outside */\n",
		) as $rel_file => $contents ) {
			$this->workspace->write_file( $rel_file, $contents );
		}
		$this->long_alias = $this->root . '/very-long-symlink-alias-to-primary-themes-root';
		symlink( $this->root . '/themes', $this->long_alias );
		symlink( $this->root . '/outside', $this->root . '/secondary/linked' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress defines WP_CONTENT_DIR.
		define( 'WP_CONTENT_DIR', $this->root );

		// Register primary, longer symlink-aliased primary, secondary, and nested theme roots (plus non-string/blank noise).
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test fixture models WordPress $wp_theme_directories global.
		$GLOBALS['wp_theme_directories'] = array( $this->long_alias, $this->root . '/themes', $this->root . '/secondary', $this->root . '/themes/nested', '', 123 );
		$this->root_map                  = array(
			'alt'  => $this->root . '/secondary',
			'deep' => $this->root . '/themes/nested',
			'dup'  => $this->root . '/themes',
		);
		WordPressStubState::reset( $this->root . '/themes', $this->root . '/tmp', $this->root_map );
	}

	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['wp_theme_directories'] );
		WordPressStubState::reset();
		$this->workspace?->cleanup();
		$this->workspace = null;
	}

	public function test_secondary_root_update_succeeds_when_get_theme_root_matches(): void {
		WordPressStubState::$disk_themes['alt'] = '1.0.0';
		$result                                 = $this->make_runner()->deploy_theme( $this->root . '/secondary/alt/style.css', 'ref-sec', $this->copy_theme_zip( 'alt' ), new BranchDeploymentOptions( subdirectory: 'alt', lock: new RecordingUpdaterLock() ) );

		self::assertSame( Outcome::DEPLOYED, $result['outcome'] );
	}

	public function test_nested_theme_root_matches_canonical_and_longer_symlink_aliased_parent(): void {
		$copy   = $this->copy_theme_zip( 'deep' );
		$runner = $this->make_runner();

		foreach ( array( $this->root . '/themes/nested/deep/style.css', $this->long_alias . '/nested/deep/style.css' ) as $nested_style ) {
			WordPressStubState::reset( $this->root . '/themes', $this->root . '/tmp', $this->root_map );
			WordPressStubState::$disk_themes['deep'] = '1.0.0';
			$result                                  = $runner->deploy_theme( $nested_style, 'ref-nested', $copy, new BranchDeploymentOptions( subdirectory: 'deep', lock: new RecordingUpdaterLock() ) );
			self::assertSame( Outcome::DEPLOYED, $result['outcome'], 'nested theme root failed for ' . basename( dirname( dirname( $nested_style ) ) ) );
		}
	}

	#[DataProvider( 'refused_theme_deployments' )]
	public function test_refuses_shadowed_secondary_install_sibling_and_symlink_escapes( string $relative_style, string $operation, ?string $subdirectory, ?string $installed_slug ): void {
		if ( null !== $installed_slug ) {
			WordPressStubState::$disk_themes[ $installed_slug ] = '1.0.0';
		}
		$this->expectException( InvalidArgumentException::class );

		$this->make_runner()->deploy_theme(
			$this->root . '/' . $relative_style,
			'ref-refused',
			static function (): void {},
			new BranchDeploymentOptions( operation: $operation, subdirectory: $subdirectory )
		);
	}

	/** @return array<string,array{0:string,1:string,2:?string,3:?string}> */
	public static function refused_theme_deployments(): array {
		return array(
			'duplicate slug shadowed secondary' => array( 'secondary/dup/style.css', 'update', 'dup', 'dup' ),
			'secondary root on install'         => array( 'secondary/alt/style.css', 'install', 'alt', null ),
			'nested root on install'            => array( 'themes/nested/deep/style.css', 'install', 'deep', null ),
			'secondary root sibling prefix'     => array( 'secondary-sibling/alt/style.css', 'update', null, null ),
			'secondary root symlink escape'     => array( 'secondary/linked/style.css', 'update', null, null ),
		);
	}

	/** @return Closure(string, int): void */
	private function copy_theme_zip( string $slug ): Closure {
		self::assertNotNull( $this->workspace );
		$source = $this->workspace->make_zip( array( 'repository/' . $slug . '/style.css' => "/*\nTheme Name: " . $slug . "\nVersion: 2.0.0\n*/\n" ), $slug . '.zip' );
		return static function ( string $dest, int $max ) use ( $source ): void {
			unset( $max );
			copy( $source, $dest );
		};
	}

	private function make_runner(): BranchDeploymentRunner {
		return new BranchDeploymentRunner(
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
			$this->root . '/.maintenance'
		);
	}
}
