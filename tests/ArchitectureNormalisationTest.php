<?php
/**
 * Unit tests for BranchDeploymentRunner lifecycle sequence, stateless reuse, downgrade/SemVer
 * policy, maintenance handling, and postcondition verification.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use Closure;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\Tests\Support\ConfigurableBranchHost;
use RAN\WPBranchUpdater\V1\Tests\Support\TestWorkspace;
use RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use stdClass;
use Throwable;

final class ArchitectureNormalisationTest extends TestCase {
	private ?TestWorkspace $workspace = null;
	private string $custody           = '';
	private string $plugins_dir       = '';
	private string $source_zip        = '';

	#[Before]
	protected function set_up(): void {
		require_once __DIR__ . '/Support/wordpress-function-stubs.php';
		WordPressStubState::reset();

		$this->workspace   = TestWorkspace::create( 'ran-branch-arch-runner' );
		$this->custody     = $this->workspace->make_dir( 'custody' );
		$this->plugins_dir = $this->workspace->make_dir( 'plugins' );
		$this->source_zip  = $this->workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: 1.2.3\n*/\n" ), 'plugin.zip' );
	}

	#[After]
	protected function tear_down(): void {
		WordPressStubState::reset();
		$this->workspace?->cleanup();
		$this->workspace = null;
	}

	public function test_successful_update_follows_exact_lifecycle_ordering_and_cleans_custody(): void {
		$target = $this->update_target();
		$host   = $this->make_host( $target );

		self::assertSame( Outcome::DEPLOYED, $this->make_runner()->run( $target, $host ) );
		self::assertSame( Outcome::DEPLOYED, $host->outcome );
		self::assertSame(
			array(
				'host.policy.initial',
				'host.read:pre_lock',
				'host.acquire',
				'host.resolved:abc123',
				'host.verify_head',
				'host.lock.enter',
				'host.read:locked',
				'host.policy.locked',
				'host.fence',
				'host.read:installed',
				'host.lock.exit',
				'host.finish:deployed',
			),
			$host->events
		);
		self::assertSame( array(), glob( $this->custody . '/*' ) );
	}

	public function test_stateless_runner_executes_second_deployment_and_adopts_managed_identifier(): void {
		$runner        = $this->make_runner();
		$update_target = $this->update_target();
		self::assertSame( Outcome::DEPLOYED, $runner->run( $update_target, $this->make_host( $update_target ) ) );

		$install_target = new BranchTarget( 'plugin', 'demo', 'install', 'demo', expected_identifier: 'demo/demo.php' );
		$install_host   = $this->make_host( $install_target, pre_lock: null, installed: self::snapshot( '1.2.3', false ) );
		self::assertSame( Outcome::DEPLOYED, $runner->run( $install_target, $install_host ) );
		self::assertContains( 'host.adopt:demo/demo.php', $install_host->events );
	}

	public function test_downgrade_requires_allow_downgrade_and_matching_selected_commit(): void {
		$runner = $this->make_runner();
		$newer  = self::snapshot( '2.0.0' );
		foreach ( array( 40, 64 ) as $len ) {
			$commit       = str_repeat( 'a', $len );
			$no_downgrade = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php', selected_commit: $commit, allow_downgrade: false );
			self::assertSame( Outcome::DOWNGRADE_BLOCKED, $runner->run( $no_downgrade, $this->make_host( $no_downgrade, ref: $commit, pre_lock: $newer ) ) );

			$allow_target = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php', selected_commit: $commit, allow_downgrade: true );
			self::assertSame( Outcome::DEPLOYED, $runner->run( $allow_target, $this->make_host( $allow_target, ref: $commit, pre_lock: $newer ) ) );

			$mismatch_host = $this->make_host( $allow_target, ref: str_repeat( 'b', $len ), pre_lock: $newer );
			self::assertSame( Outcome::PROVIDER_FAILED, $runner->run( $allow_target, $mismatch_host ) );
			self::assertSame( FailureReason::REF_MISMATCH, $mismatch_host->reason );
		}
	}

	#[DataProvider( 'semver_downgrade_cases' )]
	public function test_semver_downgrade_policy( string $candidate_version, string $installed_version, Outcome $expected_outcome ): void {
		$target = $this->update_target();
		$host   = $this->make_host( $target, version: $candidate_version, pre_lock: self::snapshot( $installed_version ), installed: self::snapshot( $candidate_version ) );
		self::assertSame( $expected_outcome, $this->make_runner()->run( $target, $host ) );
	}

	/** @return list<array{0:string,1:string,2:Outcome}> */
	public static function semver_downgrade_cases(): array {
		return array(
			array( '1.0.0-pre.1', '1.0.0', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0.0-preview.1', '1.0.0', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0.0-1', '1.0.0', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0.0-0', '1.0.0', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0.0-pre..1', '1.0.0', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0.0_pre.1', '1.0.0', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0.0-alpha.1', '1.0.0-BETA.2', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0.0-ALPHA.2', '1.0.0-beta.1', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0.0-alpha.2', '1.0.0-alpha.10', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0.0-1', '1.0.0-alpha', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0.0-alpha', '1.0.0-alpha.1', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.2.0-pre.1', '1.2', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0.0-pre.1', '1.0.0+build.42', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0.0-BETA.2', '1.0.0-alpha.1', Outcome::DEPLOYED ),
			array( '1.0.0-alpha.10', '1.0.0-alpha.2', Outcome::DEPLOYED ),
			array( '1.0.0', '1.0.0-pre.1', Outcome::DEPLOYED ),
			array( '1.2', '1.2.0', Outcome::DEPLOYED ),
			array( '1.2.0', '1.2', Outcome::DEPLOYED ),
			array( '1.0.0', '1.0.0+build.42', Outcome::DEPLOYED ),
			array( '1.0.0', '1.0.0+20130313-sha.1', Outcome::DEPLOYED ),
			array( '1.0.0-alpha.1', '1.0.0-alpha.1+build.9', Outcome::DEPLOYED ),
			array( '1.0.0-beta10', '1.0.0-beta9', Outcome::DEPLOYED ),
			array( '1.0.0-beta9', '1.0.0-beta10', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0-RC10', '1.0-RC9', Outcome::DEPLOYED ),
			array( '1.0-RC9', '1.0-RC10', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0beta10', '1.0beta2', Outcome::DEPLOYED ),
			array( '1.0beta2', '1.0beta10', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0-beta.2', '1.0-beta1', Outcome::DEPLOYED ),
			array( '1.0-beta-10', '1.0-beta-2', Outcome::DEPLOYED ),
			array( '1.0-alpha', '1.0-dev', Outcome::DEPLOYED ),
			array( '1.0-dev', '1.0-alpha', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0-beta1', '1.0-nightly', Outcome::DEPLOYED ),
			array( 'v1.0.0-pre.1', 'v1.0.0', Outcome::DOWNGRADE_BLOCKED ),
			array( 'v2.0.0', '1.0.0', Outcome::DEPLOYED ),
			array( '1.0.0-99999999999999999999999', '1.0.0-100000000000000000000000', Outcome::DOWNGRADE_BLOCKED ),
			array( '1.0.0-100000000000000000000000', '1.0.0-99999999999999999999999', Outcome::DEPLOYED ),
			array( '0.0.1', '', Outcome::DEPLOYED ),
		);
	}

	public function test_allow_downgrade_with_selected_commit_permits_prerelease_over_stable(): void {
		$commit = str_repeat( 'c', 40 );
		$target = new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php', selected_commit: $commit, allow_downgrade: true );
		$host   = $this->make_host( $target, ref: $commit, version: '1.0.0-pre.1', installed: self::snapshot( '1.0.0-pre.1' ) );
		self::assertSame( Outcome::DEPLOYED, $this->make_runner()->run( $target, $host ) );
	}

	public function test_pre_and_post_mutation_maintenance_handling(): void {
		self::assertNotNull( $this->workspace );
		$maint_file = $this->workspace->write_file( '.maintenance', '<?php $upgrading = time();' );
		$target     = $this->update_target();
		$maint_host = $this->make_host( $target );

		self::assertSame( Outcome::DEPLOYMENT_MAINTENANCE_ACTIVE, $this->make_runner()->run( $target, $maint_host ) );
		self::assertSame( FailureReason::PREFLIGHT_MAINTENANCE_ACTIVE, $maint_host->reason );
		self::assertNotContains( 'host.fence', $maint_host->events );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove pre-mutation maintenance marker before lingering-marker proof.
		unlink( $maint_file );

		$workspace    = $this->workspace;
		$core_success = $this->core_success();
		$post_runner  = $this->make_runner(
			static function ( string $action, string $type, string $archive_path, ?object $offer ) use ( $workspace, $core_success ): mixed {
				$result = $core_success( $action, $type, $archive_path, $offer );
				$workspace->write_file( '.maintenance', '<?php $upgrading = time();' );
				return $result;
			}
		);
		self::assertSame( Outcome::MAINTENANCE_REMAINING, $post_runner->run( $target, $this->make_host( $target ) ) );
	}

	public function test_postcondition_and_host_failure_outcomes(): void {
		$runner = $this->make_runner();
		$target = $this->update_target();

		self::assertSame( Outcome::POLICY_BLOCKED, $runner->run( $target, $this->make_host( $target, policy_failure: new RuntimeException( 'blocked' ) ) ) );
		self::assertSame( Outcome::PROVIDER_FAILED, $runner->run( $target, $this->make_host( $target, head_failure: new RuntimeException( 'head moved' ) ) ) );
		self::assertSame( Outcome::INSTALLED_VERSION_MISMATCH, $runner->run( $target, $this->make_host( $target, installed: self::snapshot( '9.9.9' ) ) ) );
		self::assertSame( Outcome::ACTIVATION_STATE_CHANGED, $runner->run( $target, $this->make_host( $target, installed: self::snapshot( '1.2.3', false ) ) ) );

		$install_target  = new BranchTarget( 'plugin', 'demo', 'install', 'demo', expected_identifier: 'demo/demo.php' );
		$adopt_fail_host = $this->make_host( $install_target, pre_lock: null, installed: self::snapshot( '1.2.3', false ), adopt: false );
		self::assertSame( Outcome::PERSISTENCE_UNCERTAIN, $runner->run( $install_target, $adopt_fail_host ) );
		self::assertSame( FailureReason::ADOPT_FAILED, $adopt_fail_host->reason );
	}

	/** @return array{identifier:string,version:string,active:bool} */
	private static function snapshot( string $version, bool $active = true ): array {
		return array(
			'identifier' => 'demo/demo.php',
			'version'    => $version,
			'active'     => $active,
		);
	}

	private function update_target(): BranchTarget {
		return new BranchTarget( 'plugin', 'demo', 'update', 'demo', 'demo/demo.php' );
	}

	/**
	 * @param array{identifier:string,version:string,active:bool}|false|null $pre_lock
	 * @param array{identifier:string,version:string,active:bool}|null       $installed
	 */
	private function make_host(
		BranchTarget $target,
		string $ref = 'abc123',
		?string $version = null,
		array|false|null $pre_lock = false,
		?array $installed = null,
		bool $adopt = true,
		?Throwable $policy_failure = null,
		?Throwable $head_failure = null,
	): ConfigurableBranchHost {
		$base = false === $pre_lock ? self::snapshot( '1.0.0' ) : $pre_lock;
		return new ConfigurableBranchHost(
			fn (): PreparedArchive => $this->make_archive( $target, $ref, $version ),
			pre_lock: $base,
			locked: $base,
			installed: $installed ?? self::snapshot( '1.2.3' ),
			restored: self::snapshot( '1.0.0' ),
			adopt: $adopt,
			head_failure: $head_failure,
			policy_failure: $policy_failure,
		);
	}

	private function make_archive( BranchTarget $target, string $ref = 'abc123', ?string $version = null ): PreparedArchive {
		self::assertNotNull( $this->workspace );
		$path = null === $version
			? $this->source_zip
			: $this->workspace->make_zip( array( 'repository/demo/demo.php' => "<?php\n/*\nPlugin Name: Demo\nVersion: " . $version . "\n*/\n" ) );
		return PreparedArchive::download_and_validate(
			$ref,
			static function ( string $dest, int $max ) use ( $path ): void {
				unset( $max );
				copy( $path, $dest );
			},
			$target,
			$this->custody
		);
	}

	/** @return Closure(string, string, string, ?object): mixed */
	private function core_success(): Closure {
		return static function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
			unset( $offer );
			$extra = array(
				'type'   => $type,
				'action' => $action,
			);
			if ( 'update' === $action ) {
				$extra[ $type ] = 'plugin' === $type ? 'demo/demo.php' : 'demo';
			}
			$reply = WordPressStubState::apply_filters( 'upgrader_pre_download', false, $archive_path, null, $extra );
			if ( $reply !== $archive_path ) {
				return $reply;
			}
			WordPressStubState::do_action( 'upgrader_process_complete', new stdClass(), $extra );
			return true;
		};
	}

	/** @param (Closure(string, string, string, ?object): mixed)|null $core_op */
	private function make_runner( ?Closure $core_op = null ): BranchDeploymentRunner {
		self::assertNotNull( $this->workspace );
		$plugins_dir = $this->plugins_dir;
		return new BranchDeploymentRunner(
			new WordPressCorePackageExecutor( $core_op ?? $this->core_success() ),
			$this->workspace->path( '.maintenance' ),
			static fn ( BranchTarget $target ): string => $plugins_dir . '/' . $target->slug
		);
	}
}
