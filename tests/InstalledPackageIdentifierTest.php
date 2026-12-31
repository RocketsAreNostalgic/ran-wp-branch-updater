<?php
/**
 * Unit tests for BranchTarget and BranchDeploymentOptions identifier validation.
 *
 * Verifies slug case preservation, identifier constraints, commit pins, downgrade opt-in,
 * and subdirectory VCS-marker normalization and refusal.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;

final class InstalledPackageIdentifierTest extends TestCase {

	#[DataProvider( 'case_preserving_targets' )]
	public function test_installed_folder_admission_preserves_case( string $package_type, string $identifier ): void {
		$update_target  = new BranchTarget( $package_type, 'MixedCase', 'update', installed_identifier: $identifier );
		$install_target = new BranchTarget( $package_type, 'MixedCase', 'install', expected_identifier: $identifier );

		self::assertSame( 'MixedCase', $update_target->slug );
		self::assertSame( $identifier, $update_target->installed_identifier );
		self::assertSame( 'MixedCase', $install_target->slug );
		self::assertSame( $identifier, $install_target->expected_identifier );
	}

	/** @return array<string,array{0:string,1:string}> */
	public static function case_preserving_targets(): array {
		return array(
			'plugin' => array( 'plugin', 'MixedCase/Bootstrap.php' ),
			'theme'  => array( 'theme', 'MixedCase' ),
		);
	}

	public function test_maximum_length_slug_and_valid_commit_pins_are_admitted(): void {
		$long_slug = str_repeat( 'A', 191 );
		self::assertSame( $long_slug, ( new BranchTarget( 'theme', $long_slug, 'update', installed_identifier: $long_slug ) )->slug );

		foreach ( array( 40, 64 ) as $commit_len ) {
			$commit  = str_repeat( 'a', $commit_len );
			$allowed = new BranchTarget( 'plugin', 'demo', 'update', installed_identifier: 'demo/demo.php', selected_commit: $commit, allow_downgrade: true );
			self::assertSame( $commit, $allowed->selected_commit );
			self::assertTrue( $allowed->allow_downgrade );
		}
	}

	#[DataProvider( 'invalid_slugs' )]
	public function test_rejects_invalid_slug( string $slug ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid branch target.' );
		new BranchTarget( 'plugin', $slug, 'install' );
	}

	/** @return list<array{0:string}> */
	public static function invalid_slugs(): array {
		return self::wrap_values( array( '', '.hidden', 'x/demo', 'Demo ', "Demo\n", str_repeat( 'A', 192 ) ) );
	}

	#[DataProvider( 'invalid_expected_identifiers' )]
	public function test_rejects_invalid_expected_identifier( string $identifier ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid expected installation identifier.' );
		new BranchTarget( 'plugin', 'demo', 'install', expected_identifier: $identifier );
	}

	/** @return list<array{0:string}> */
	public static function invalid_expected_identifiers(): array {
		return self::wrap_values( array( '', 'demo/../demo.php', 'demo/main.php ', '/demo/main.php', 'demo/main.PHP', 'demo/' . str_repeat( 'a', 183 ) . '.php', 'other/main.php', 'demo/nested/main.php', 'demo\\main.php' ) );
	}

	public function test_rejects_expected_identifier_on_update_and_unpinned_downgrade(): void {
		$this->assert_invalid_argument(
			static fn (): BranchTarget => new BranchTarget( 'plugin', 'demo', 'update', installed_identifier: 'demo/demo.php', expected_identifier: 'demo/main.php' ),
			'Invalid expected installation identifier.'
		);
		$this->assert_invalid_argument(
			static fn (): BranchTarget => new BranchTarget( 'plugin', 'demo', 'update', installed_identifier: 'demo/demo.php', allow_downgrade: true ),
			'Downgrade requires an explicit selected commit.'
		);
		foreach ( array( 'plugin', 'theme' ) as $package_type ) {
			$this->assert_invalid_argument(
				static fn (): BranchTarget => new BranchTarget( $package_type, 'demo', 'update', installed_identifier: null ),
				'Update requires an installed package identifier.'
			);
		}
	}

	#[DataProvider( 'invalid_selected_commits' )]
	public function test_rejects_invalid_selected_commit( string $commit ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid selected commit.' );
		new BranchTarget( 'plugin', 'demo', 'install', selected_commit: $commit );
	}

	/** @return list<array{0:string}> */
	public static function invalid_selected_commits(): array {
		return self::wrap_values( array( 'abc123', str_repeat( 'A', 40 ), str_repeat( 'a', 41 ), ' ' . str_repeat( 'a', 40 ) ) );
	}

	public function test_normalizes_and_allows_non_vcs_subdirectories(): void {
		self::assertSame( 'packages/demo', ( new BranchTarget( 'plugin', 'demo', 'update', subdirectory: '  packages/demo/  ', installed_identifier: 'demo/demo.php' ) )->subdirectory );
		self::assertNull( ( new BranchTarget( 'plugin', 'demo', 'update', subdirectory: '   ', installed_identifier: 'demo/demo.php' ) )->subdirectory );

		foreach ( array( '.github/demo', 'packages/.wordpress-org/demo' ) as $allowed_dot_subdir ) {
			self::assertSame( $allowed_dot_subdir, ( new BranchTarget( 'plugin', 'demo', 'update', subdirectory: $allowed_dot_subdir, installed_identifier: 'demo/demo.php' ) )->subdirectory );
			self::assertSame( $allowed_dot_subdir, ( new BranchDeploymentOptions( subdirectory: $allowed_dot_subdir ) )->subdirectory );
		}
	}

	#[DataProvider( 'invalid_subdirectories' )]
	public function test_target_and_options_reject_invalid_subdirectory( string $subdirectory ): void {
		$this->assert_invalid_argument( static fn (): BranchTarget => new BranchTarget( 'plugin', 'demo', 'update', subdirectory: $subdirectory, installed_identifier: 'demo/demo.php' ) );
		$this->assert_invalid_argument( static fn (): BranchDeploymentOptions => new BranchDeploymentOptions( subdirectory: $subdirectory ) );
	}

	/** @return list<array{0:string}> */
	public static function invalid_subdirectories(): array {
		return self::wrap_values( array( '../escape', '/demo', 'demo\\sub', 'packages//demo', "demo\n", 'packages/%2e%2e/demo', '.git', '  .GIT/  ', 'packages/.git', 'packages/.git/demo', '.svn', 'a/.SVN/b', '.hg/demo', 'a/.bzr' ) );
	}

	#[DataProvider( 'invalid_installed_identifiers' )]
	public function test_rejects_invalid_or_mismatched_installed_identifier( string $package_type, string $operation, string $identifier ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid installed package identifier.' );
		new BranchTarget( $package_type, 'demo', $operation, installed_identifier: $identifier );
	}

	/** @return list<array{0:string,1:string,2:string}> */
	public static function invalid_installed_identifiers(): array {
		$cases = array();
		foreach ( array( 'update', 'install' ) as $operation ) {
			foreach ( array( 'other/other.php', 'Demo/demo.php', 'MixedCase/Bootstrap.php' ) as $id ) {
				$cases[] = array( 'plugin', $operation, $id );
			}
			foreach ( array( 'other', 'Demo', 'MixedCase' ) as $id ) {
				$cases[] = array( 'theme', $operation, $id );
			}
		}
		foreach ( array( '', 'demo', 'demo/demo.php ', ' demo/demo.php', 'other/demo/demo.php', 'demo/demo.txt', 'demo/demo.PHP', '../demo.php', 'con/demo.php', "demo/\0demo.php", 'demo//demo.php', 'demo/demo.php/', 'demo/' . str_repeat( 'a', 183 ) . '.php' ) as $id ) {
			$cases[] = array( 'plugin', 'update', $id );
		}
		foreach ( array( '', 'demo/style.css', '../demo', 'demo ', ' demo', 'con', 'demo.', str_repeat( 'a', 192 ), "demo\n" ) as $id ) {
			$cases[] = array( 'theme', 'update', $id );
		}
		return $cases;
	}

	/**
	 * @param list<string> $values
	 * @return list<array{0:string}>
	 */
	private static function wrap_values( array $values ): array {
		return array_map( static fn ( string $value ): array => array( $value ), $values );
	}

	/** @param callable(): mixed $operation */
	private function assert_invalid_argument( callable $operation, ?string $expected_message = null ): void {
		try {
			$operation();
			self::fail( 'Expected InvalidArgumentException was not thrown.' );
		} catch ( InvalidArgumentException $caught ) {
			if ( null !== $expected_message ) {
				self::assertSame( $expected_message, $caught->getMessage() );
			} else {
				$this->addToAssertionCount( 1 );
			}
		}
	}
}
