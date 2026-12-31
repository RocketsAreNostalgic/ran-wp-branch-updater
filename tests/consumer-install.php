<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.

declare(strict_types=1);

use RAN\WPBranchUpdater\V1\Archive\ArchiveValidator;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\BranchHost;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentOptions;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;

$consumer = getenv( 'BRANCH_UPDATER_CONSUMER_ROOT' );
if ( ! is_string( $consumer ) || '' === $consumer || ! is_file( $consumer . '/vendor/autoload.php' ) ) {
	throw new RuntimeException( 'Consumer installation is incomplete.' );
}
$consumer = realpath( $consumer );
if ( false === $consumer ) {
	throw new RuntimeException( 'Consumer root cannot be resolved.' );
}
require $consumer . '/vendor/autoload.php';

foreach ( array(
	BranchDeploymentOptions::class,
	BranchDeploymentRunner::class,
	BranchTarget::class,
	BranchFailure::class,
	Outcome::class,
	FailureReason::class,
	CorePackageExecutionResult::class,
	RAN\UpdaterSupport\V1\ArchiveSafety::class,
	RAN\UpdaterSupport\V1\TargetWorkingCopy::class,
	RAN\UpdaterSupport\V1\PackageDirectory::class,
	RAN\UpdaterSupport\V1\WordPressHeaders::class,
	RAN\UpdaterSupport\V1\RuntimeVersion::class,
	RAN\UpdaterSupport\V1\PluginFileIdentifier::class,
	RAN\UpdaterSupport\V1\RegularFileStat::class,
	RAN\UpdaterSupport\V1\RepositoryRelativePath::class,
) as $class ) {
	$file = ( new ReflectionClass( $class ) )->getFileName();
	if ( ! is_string( $file ) || ! str_starts_with( $file, $consumer . '/vendor/' ) || is_link( $file ) ) {
		throw new RuntimeException( 'Composer did not load an installed regular package file.' );
	}
}
foreach ( array(
	'Archive\\ArchiveOffer',
	'Contract\\AdmittedArchiveSource',
	'Contract\\AdmittedAttemptJournal',
	'Contract\\AdmittedAttemptReasonJournal',
	'Contract\\AdmittedBranchArtifact',
	'Contract\\AdmittedPackageExecutor',
	'Contract\\AdmittedTargetFacts',
	'Contract\\MutationLock',
	'Persistence\\BranchDeploymentJournalFailure',
	'Runtime\\AdmittedBranchDurabilityFailure',
	'Runtime\\AdmittedBranchRunner',
	'Runtime\\AdmittedBranchStageFailure',
	'Runtime\\AdmittedFailureReason',
	'Runtime\\BranchDeployment',
	'Runtime\\BranchDeploymentDeclaration',
	'Runtime\\BranchDeploymentLockReleaseFailure',
	'Runtime\\BranchDeploymentLockStorageFailure',
	'Runtime\\BranchUpdater',
	'Runtime\\CorePackageExecutionFailure',
	'Runtime\\CorePackageExecutionResult',
	'Runtime\\ReasonedFailure',
	'WordPress\\InstalledPackageIdentifier',
	'GitHubFixtureProvider',
	'HeaderFormattingFixtures',
) as $retired ) {
	$name = 'RAN\\WPBranchUpdater\\V1\\' . $retired;
	if ( class_exists( $name ) || interface_exists( $name ) || enum_exists( $name ) ) {
		throw new RuntimeException( 'Installed package contains a retired or development-only declaration.' );
	}
}
if ( is_file( $consumer . '/vendor/rocketsarenostalgic/wp-branch-updater/bootstrap.php' ) || class_exists( 'PHPUnit\\Framework\\TestCase' ) ) {
	throw new RuntimeException( 'Installed package contains retired or development-only code.' );
}
foreach ( array( 'phpcompatibility/php-compatibility', 'phpcompatibility/phpcompatibility-paragonie', 'phpcompatibility/phpcompatibility-wp', 'phpstan/phpstan', 'phpunit/phpunit', 'rocketsarenostalgic/coding-standards', 'szepeviktor/phpstan-wordpress' ) as $dev_package ) {
	if ( Composer\InstalledVersions::isInstalled( $dev_package ) ) {
		throw new RuntimeException( 'Consumer installation includes a development dependency.' );
	}
}
$archive_contract = new ReflectionClass( PreparedArchive::class );
if ( array( PreparedPackageArtifact::class ) !== $archive_contract->getInterfaceNames() ) {
	throw new RuntimeException( 'Installed prepared archive must implement only PreparedPackageArtifact.' );
}

// Parse the installed package's headers without WordPress or its development stubs.
foreach ( array( 'plugin', 'theme' ) as $package_type ) {
	$header_path = $consumer . '/headers-' . $package_type . '.zip';
	$zip         = new ZipArchive();
	if ( true !== $zip->open( $header_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		throw new RuntimeException( 'Installed header fixture ZIP could not open.' );
	}
	$label = 'plugin' === $package_type ? 'Plugin Name' : 'Theme Name';
	$zip->addFromString( 'repository/demo/' . ( 'plugin' === $package_type ? 'demo.php' : 'style.css' ), '<?php /* ' . $label . ": Demo */\r/* Version: 1.2.3 ?> ignored" );
	$zip->close();
	try {
		$target     = new BranchTarget( $package_type, 'demo', 'install', 'demo' );
		$inspection = ( new ArchiveValidator() )->validate( $header_path, $target, 1048576, 4194304, '6.5' );
		if ( '1.2.3' !== $inspection['expected_version'] ) {
			throw new RuntimeException( 'Installed package did not apply WordPress header formatting.' );
		}
	} finally {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only the synthetic ZIP created in this separate consumer fixture.
		unlink( $header_path );
	}
}

$host    = new class() implements BranchHost {
	public int $policy_checks       = 0;
	public Outcome|string|null $out = null;
	public function acquire_archive(): PreparedArchive {
		throw new RuntimeException( 'Unexpected archive access.' );
	}
	public function verify_current_head(): void {
		throw new RuntimeException( 'Unexpected head access.' );
	}
	public function read_target( string $phase ): ?array {
		unset( $phase );
		throw new RuntimeException( 'Unexpected target access.' );
	}
	public function assert_mutation_allowed(): void {
		++$this->policy_checks;
		throw new RuntimeException( 'Synthetic policy rejection.' );
	}
	public function adopt_managed( string $identifier ): bool {
		unset( $identifier );
		throw new RuntimeException( 'Unexpected adopt access.' );
	}
	public function with_lock( callable $operation ): mixed {
		unset( $operation );
		throw new RuntimeException( 'Unexpected lock access.' );
	}
	public function record_resolved_ref( string $ref ): void {
		unset( $ref );
		throw new RuntimeException( 'Unexpected ref access.' );
	}
	public function mark_mutation_started(): void {
		throw new RuntimeException( 'Unexpected fence access.' );
	}
	public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
		unset( $reason, $detail, $cleanup_failed );
		$this->out = $outcome;
	}
};
$target  = new BranchTarget( 'plugin', 'demo', 'update', installed_identifier: 'demo/demo.php' );
$outcome = ( new BranchDeploymentRunner() )->run( $target, $host );
if ( Outcome::POLICY_BLOCKED !== $outcome || Outcome::POLICY_BLOCKED !== $host->out || 1 !== $host->policy_checks ) {
	throw new RuntimeException( 'Installed 1.0 API did not journal its terminal policy outcome.' );
}
$options    = new BranchDeploymentOptions( staging_directory: $consumer . '/staging' );
$plugin_res = ( new BranchDeploymentRunner() )->deploy_plugin( 'demo/demo.php', 'local', static function (): void {}, $options );
$theme_res  = ( new BranchDeploymentRunner() )->deploy_theme( 'demo', 'local', static function (): void {}, $options );
if ( Outcome::PREFLIGHT_FAILED !== $plugin_res['outcome'] || FailureReason::FILESYSTEM_UNSUPPORTED !== $plugin_res['reason']
	|| Outcome::PREFLIGHT_FAILED !== $theme_res['outcome'] || FailureReason::FILESYSTEM_UNSUPPORTED !== $theme_res['reason'] ) {
	throw new RuntimeException( 'Installed deploy_plugin()/deploy_theme() entrypoints must fail closed when WordPress APIs are absent.' );
}
echo "PASS installed Composer consumer 1.0 API and header parsing\n";
