<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
/**
 * Meta-test verifying repository PHPCS naming, standards, discovery, suppression,
 * ruleset-structure, and standalone PHP compatibility enforcement.
 */

declare(strict_types=1);

$root          = dirname( __DIR__ );
$method_code   = 'RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase';
$variable_code = 'WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase';
$property_code = 'WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase';
$yoda_code     = 'WordPress.PHP.YodaConditions.NotYoda';
$json_code     = 'WordPress.WP.AlternativeFunctions.json_encode_json_encode';

/** @var list<array{0:string,1:string,2:string,3:string,4?:string}> $cases */
$cases = array(
	array( 'src/Archive/PreparedArchive.php', 'final class PreparedArchive implements PreparedPackageArtifact {', 'final class PreparedArchive implements PreparedPackageArtifact { public function silence_probe(): void { @strlen( "probe" ); }', 'WordPress.PHP.NoSilencedErrors.Discouraged' ),
	array( 'src/Archive/PreparedArchive.php', 'public function silence_probe(): void { @strlen( "probe" ); }', 'public function silence_probe(): void { @strlen( "probe" ); } public function native_operation_probe(): void { json_encode( array() ); }', $json_code ),
	array( 'src/Archive/PreparedArchive.php', 'function download_and_validate(', 'function downloadAndValidate(', $method_code, 'downloadAndValidate' ),
	array( 'src/Archive/PreparedArchive.php', 'null !== $this->tainted', '$this->tainted !== null', $yoda_code ),
	array( 'src/Archive/ArchiveValidator.php', 'final class ArchiveValidator {', 'final class ArchiveValidator { public function native_operation_probe(): void { json_encode( array() ); }', $json_code ),
	array( 'src/Archive/ArchiveValidator.php', 'function assert_package_identity(', 'function assertPackageIdentity(', $method_code, 'assertPackageIdentity' ),
	array( 'src/Runtime/BranchDeploymentRunner.php', 'final class BranchDeploymentRunner {', 'final class BranchDeploymentRunner { public function native_operation_probe(): void { json_encode( array() ); }', $json_code ),
	array( 'src/Runtime/BranchDeploymentRunner.php', '$cleanup_failure', '$cleanupFailure', $variable_code ),
	array( 'src/Runtime/BranchDeploymentRunner.php', 'null !== $target->selected_commit', '$target->selected_commit !== null', $yoda_code ),
	array( 'src/Runtime/BranchDeploymentRunner.php', '->cleanup_failed', '->cleanupFailed', $property_code ),
	array( 'src/Contract/BranchHost.php', 'function record_resolved_ref(', 'function recordResolvedRef(', $method_code, 'recordResolvedRef' ),
	array( 'src/Contract/BranchHost.php', 'function read_target(', 'function readTarget(', $method_code, 'readTarget' ),
	array( 'src/WordPress/WordPressCorePackageExecutor.php', 'function update_plugin(', 'function updatePlugin(', $method_code, 'updatePlugin' ),
	array( 'src/WordPress/WordPressCorePackageExecutor.php', 'function execute_operation(', 'function executeOperation(', $method_code, 'executeOperation' ),
	array( 'src/WordPress/WordPressCorePackageExecutor.php', 'phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase', 'external-contract WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase', $property_code ),
	array( 'src/WordPress/WordPressCorePackageExecutor.php', 'class WordPressCorePackageExecutor {', 'class WordPressCorePackageExecutor { private function unused_param_probe( string $used, string $unused ): string { return $used; }', 'Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed' ),
	array( 'src/WordPress/WordPressCorePackageExecutor.php', '$parent_path', '$parent', 'Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound' ),
	array( 'src/Runtime/BranchTarget.php', '$package_type', '$packageType', $variable_code ),
	array( 'src/Runtime/BranchFailure.php', 'function host_outcome(', 'function hostOutcome(', $method_code, 'hostOutcome' ),
	array( 'src/WordPress/CorePackageExecutionResult.php', 'function is_successful(', 'function isSuccessful(', $method_code, 'isSuccessful' ),
	array( 'src/WordPress/WordPressUpdaterLock.php', 'function contention_failure(', 'function contentionFailure(', $method_code, 'contentionFailure' ),
);

/** Assert a naming meta-test invariant or throw immediately. */
function ran_wp_branch_updater_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Run the locked PHPCS binary against repository roots or explicit probe target paths.
 *
 * @param list<string> $targets
 * @param list<string> $extra
 * @return array{int,array{totals:array<string,int>,files:array<string,array{errors:int,warnings:int,messages:list<array{source:string,message:string}>}>}}
 */
function ran_wp_branch_updater_naming_report( string $root, array $targets = array(), string $standard = '.phpcs.xml', array $extra = array() ): array {
	$standard_path = str_starts_with( $standard, '/' ) ? $standard : $root . '/' . $standard;
	$command       = array_merge( array( PHP_BINARY, $root . '/vendor/bin/phpcs', '--standard=' . $standard_path, '--report=json', '-q', '--no-colors' ), $extra, $targets );
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- The standalone proof must launch the locked checker and observe its exit status.
	$process = proc_open(
		$command,
		array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		),
		$pipes,
		$root
	);
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Could not run the repository naming gate.' );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Standalone checker proof closes exact native pipe descriptors.
	fclose( $pipes[0] );
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Standalone checker proof closes exact native pipe descriptors.
	fclose( $pipes[1] );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Standalone checker proof closes exact native pipe descriptors.
	fclose( $pipes[2] );
	$exit_code = proc_close( $process );
	$report    = json_decode( false === $stdout ? '' : $stdout, true, 512, JSON_THROW_ON_ERROR );
	ran_wp_branch_updater_assert( is_array( $report ) && isset( $report['files'], $report['totals'] ), 'Invalid PHPCS report: ' . ( false === $stderr ? '' : $stderr ) );
	return array( $exit_code, $report );
}

/** Write a probe fixture inside an isolated temporary workspace and return its real path. */
function ran_wp_branch_updater_write_probe( string $workspace, string $relative_path, string $content ): string {
	$target = $workspace . '/' . $relative_path;
	$dir    = dirname( $target );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write isolated inert probe fixtures outside the repository.
	ran_wp_branch_updater_assert( ( is_dir( $dir ) || mkdir( $dir, 0700, true ) || is_dir( $dir ) ) && false !== file_put_contents( $target, $content ), 'Could not write probe fixture: ' . $relative_path );
	$resolved = realpath( $target );
	if ( false === $resolved ) {
		throw new RuntimeException( 'Could not resolve probe fixture: ' . $relative_path );
	}
	return $resolved;
}

/**
 * Resolve one file entry from a PHPCS report across rulesets with or without basepath stripping.
 *
 * @param array{totals:array<string,int>,files:array<string,array{errors:int,warnings:int,messages:list<array{source:string,message:string}>}>} $report
 * @return ?array{errors:int,warnings:int,messages:list<array{source:string,message:string}>}
 */
function ran_wp_branch_updater_report_file( array $report, string $target, string $base_dir = '' ): ?array {
	$relative = '' !== $base_dir && str_starts_with( $target, $base_dir . '/' ) ? substr( $target, strlen( $base_dir ) + 1 ) : '';
	return $report['files'][ $target ] ?? $report['files'][ ltrim( $target, '/' ) ] ?? ( '' !== $relative ? ( $report['files'][ $relative ] ?? null ) : null );
}

/**
 * Check whether a PHPCS report records a specific sniff code and optional message needle for a target file.
 *
 * @param array{totals:array<string,int>,files:array<string,array{errors:int,warnings:int,messages:list<array{source:string,message:string}>}>} $report
 */
function ran_wp_branch_updater_report_has( array $report, string $target, string $expected_code, ?string $needle = null, string $base_dir = '' ): bool {
	$file_report = ran_wp_branch_updater_report_file( $report, $target, $base_dir );
	foreach ( null !== $file_report ? $file_report['messages'] : array() as $message ) {
		if ( $message['source'] === $expected_code && ( null === $needle || str_contains( $message['message'], $needle ) ) ) {
			return true;
		}
	}
	return false;
}

/** Inspect comments only: intentional malformed PHP strings remain inert test inputs. */
function ran_wp_branch_updater_has_blanket_directive( string $source, string $relative_path = '' ): bool {
	foreach ( token_get_all( $source ) as $token ) {
		if ( ! is_array( $token ) || ! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		if ( preg_match( '/@codingStandards(?:Ignore|ChangeSetting)|@phpcs:/i', $token[1] ) ) {
			return true;
		}
		preg_match_all( '/phpcs:(ignorefile\S*|disable\S*|ignore\S*|set\S*)([^\r\n]*)/i', $token[1], $directives, PREG_SET_ORDER );
		foreach ( $directives as $directive ) {
			$operation = strtolower( $directive[1] );
			$parts     = explode( ' -- ', trim( $directive[2], " \t*/" ), 2 );
			if ( ! in_array( $operation, array( 'ignore', 'disable' ), true ) || 2 !== count( $parts ) || '' === trim( $parts[1] ) ) {
				return true;
			}
			foreach ( explode( ',', $parts[0] ) as $code ) {
				if ( ! preg_match( '/^[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z][A-Za-z0-9_]*){3}$/D', trim( $code ) ) ) {
					return true;
				}
			}
			// Only standalone process variables retain a persistent exemption.
			if ( 'disable' === $operation && ( 2 !== $token[2] || ! preg_match( '~^(?:tests|scripts)/~', $relative_path ) || 'WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound' !== trim( $parts[0] ) ) ) {
				return true;
			}
		}
	}
	return false;
}

/** Reject conditional or path-scoped rules and unreviewed checker arguments. */
function ran_wp_branch_updater_has_unreviewed_arguments( string $source, bool $standalone ): bool {
	$xml = new DOMDocument();
	if ( ! $xml->loadXML( $source, LIBXML_NONET ) ) {
		return true;
	}
	$xpath          = new DOMXPath( $xml );
	$selectors      = $xpath->query( '//include-pattern | //rule//exclude-pattern | //rule/exclude | //*[@phpcs-only or @phpcbf-only]' );
	$configurations = $xpath->query( '//config' );
	$config         = false !== $configurations && 1 === $configurations->length ? $configurations->item( 0 ) : null;
	if ( false === $selectors || 0 !== $selectors->length || ! $config instanceof DOMElement || 'testVersion' !== $config->getAttribute( 'name' ) || '8.3-' !== $config->getAttribute( 'value' ) || 2 !== $config->attributes->length ) {
		return true;
	}
	$exclusions      = array();
	$exclusion_nodes = $xpath->query( '/ruleset/exclude-pattern' );
	foreach ( false !== $exclusion_nodes ? $exclusion_nodes : array() as $node ) {
		if ( ! $node instanceof DOMElement || $node->hasAttributes() ) {
			return true;
		}
		$exclusions[] = trim( (string) $xpath->evaluate( 'string(.)', $node ) );
	}
	if ( false === $exclusion_nodes || ( $standalone ? array( '/tests/build/' ) : array( '/vendor/', '/node_modules/', '/tests/build/' ) ) !== $exclusions ) {
		return true;
	}
	$arguments      = array();
	$argument_nodes = $xpath->query( '//arg' );
	foreach ( false !== $argument_nodes ? $argument_nodes : array() as $node ) {
		if ( ! $node instanceof DOMElement ) {
			return true;
		}
		$arguments[] = array( $node->getAttribute( 'name' ), $node->getAttribute( 'value' ) );
	}
	$expected = $standalone ? array( array( 'extensions', 'php' ) ) : array( array( 'basepath', '.' ), array( 'colors', '' ), array( 'extensions', 'php' ), array( 'parallel', '4' ), array( '', 'sp' ) );
	return false === $argument_nodes || $expected !== $arguments;
}

/**
 * Discover maintained PHP independently, including untracked files and extension-case variants.
 *
 * @return non-empty-list<string>
 */
function ran_wp_branch_updater_maintained_php( string $root ): array {
	$iterator = new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
		static fn( SplFileInfo $entry ): bool => ! $entry->isDir() || ! in_array( substr( $entry->getPathname(), strlen( $root ) + 1 ), array( '.git', 'vendor', 'node_modules', 'tests/build' ), true )
	);
	$paths    = array();
	foreach ( new RecursiveIteratorIterator( $iterator ) as $entry ) {
		if ( $entry->isFile() && 0 === strcasecmp( $entry->getExtension(), 'php' ) ) {
			ran_wp_branch_updater_assert( 'php' === $entry->getExtension(), 'Unsupported maintained PHP extension must not evade standards.' );
			$paths[] = substr( $entry->getPathname(), strlen( $root ) + 1 );
		}
	}
	if ( array() === $paths ) {
		throw new RuntimeException( 'Maintained PHP discovery found no files.' );
	}
	return $paths;
}

$relative_keys = static fn( array $files ): array => array_map( static fn( string $file ): string => str_replace( $root . '/', '', $file ), array_keys( $files ) );
$tracked       = ran_wp_branch_updater_maintained_php( $root );
foreach ( $tracked as $tracked_path ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect maintained source comments without executing fixture bytes.
	$source = file_get_contents( $root . '/' . $tracked_path );
	ran_wp_branch_updater_assert( false !== $source && ! ran_wp_branch_updater_has_blanket_directive( $source, $tracked_path ), 'Cannot read maintained PHP or found a broad or unexplained suppression: ' . $tracked_path );
}

// Run the clean .phpcs.xml baseline once alongside positive root-file and uppercase-extension discovery controls.
$probe_path = 'standards-discovery-' . bin2hex( random_bytes( 8 ) ) . '.php';
$case_probe = 'tests/standards-case-' . bin2hex( random_bytes( 8 ) ) . '.PHP';
try {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary discovery probes verify real PHPCS root and extension selection.
	ran_wp_branch_updater_assert( false !== file_put_contents( $root . '/' . $probe_path, "<?php\n\ndeclare(strict_types=1);\n" ) && false !== file_put_contents( $root . '/' . $case_probe, "<?php\n" ), 'Could not create discovery probes.' );
	[$baseline_status, $discovery] = ran_wp_branch_updater_naming_report( $root );
	ran_wp_branch_updater_assert( 0 === $baseline_status && 0 === $discovery['totals']['errors'] && 0 === $discovery['totals']['warnings'], 'Unchanged repository source did not pass the clean .phpcs.xml baseline.' );
	ran_wp_branch_updater_assert( array() === array_diff( array_merge( $tracked, array( $probe_path ) ), $relative_keys( $discovery['files'] ) ) && null === ran_wp_branch_updater_report_file( $discovery, $root . '/' . $case_probe, $root ), 'Actual PHPCS discovery failed its positive root-file or uppercase-extension control.' );
	$caught_case = false;
	try {
		ran_wp_branch_updater_maintained_php( $root );
	} catch ( RuntimeException $exception ) {
		$caught_case = 'Unsupported maintained PHP extension must not evade standards.' === $exception->getMessage();
	}
	ran_wp_branch_updater_assert( $caught_case, 'Uppercase development PHP escaped independent discovery.' );
	[, $excluded_discovery] = ran_wp_branch_updater_naming_report( $root, array(), '.phpcs.xml', array( '--ignore=' . $probe_path ) );
	ran_wp_branch_updater_assert( array( $probe_path ) === array_values( array_diff( array_merge( $tracked, array( $probe_path ) ), $relative_keys( $excluded_discovery['files'] ) ) ), 'Actual PHPCS discovery failed its excluded-root control.' );
} finally {
	foreach ( array( $probe_path, $case_probe ) as $temporary_file ) {
		if ( is_file( $root . '/' . $temporary_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the uniquely named discovery fixtures created above.
			unlink( $root . '/' . $temporary_file );
		}
	}
}

$workspace = sys_get_temp_dir() . '/ran-branch-naming-' . bin2hex( random_bytes( 8 ) );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an isolated temporary workspace for batched negative PHPCS probes.
ran_wp_branch_updater_assert( mkdir( $workspace, 0700, true ), 'Could not create temporary naming workspace.' );
$resolved_workspace = realpath( $workspace );
if ( false === $resolved_workspace ) {
	throw new RuntimeException( 'Could not resolve temporary naming workspace.' );
}
$workspace = $resolved_workspace;

try {
	// Batch all 21 non-overlapping negative mutations across 9 shipped files plus new-path, PHP 8.3 floor, and WP-polyfill probes.
	$mutated_sources  = array();
	$expected_by_file = array();
	foreach ( $cases as $case ) {
		$relative_path = $case[0];
		if ( ! isset( $mutated_sources[ $relative_path ] ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local checked source bytes; no WordPress runtime is loaded.
			$loaded = file_get_contents( $root . '/' . $relative_path );
			ran_wp_branch_updater_assert( false !== $loaded, 'Cannot read naming fixture: ' . $relative_path );
			$mutated_sources[ $relative_path ] = (string) $loaded;
		}
		ran_wp_branch_updater_assert( str_contains( $mutated_sources[ $relative_path ], $case[1] ), 'Naming fixture anchor missing: ' . $relative_path );
		$mutated_sources[ $relative_path ]    = str_replace( $case[1], $case[2], $mutated_sources[ $relative_path ] );
		$expected_by_file[ $relative_path ][] = array( $case[3], $case[4] ?? null );
	}
	$mutated_targets = array();
	foreach ( $mutated_sources as $relative_path => $mutated_source ) {
		$mutated_targets[ $relative_path ] = ran_wp_branch_updater_write_probe( $workspace, $relative_path, $mutated_source );
	}
	$path_probe           = '<?php json_encode( array() );';
	$unreviewed_probe     = ran_wp_branch_updater_write_probe( $workspace, 'src/unreviewed-future.php', $path_probe );
	$adjacent_probe       = ran_wp_branch_updater_write_probe( $workspace, 'src/adjacent-future.php', $path_probe );
	$floor_probe          = ran_wp_branch_updater_write_probe( $workspace, 'tests/FloorProbe.php', '<?php mb_trim( "x" );' );
	$compat_targets       = array(
		ran_wp_branch_updater_write_probe( $workspace, 'tests/compatibility-probe.php', "<?php\narray_find( array(), static fn() => true );\n" ),
		ran_wp_branch_updater_write_probe( $workspace, 'scripts/compatibility-probe.php', "<?php\narray_find( array(), static fn() => true );\n" ),
	);
	[$mut_status, $batch] = ran_wp_branch_updater_naming_report( $root, array_merge( array_values( $mutated_targets ), array( $unreviewed_probe, $floor_probe ), $compat_targets ) );
	ran_wp_branch_updater_assert( 0 !== $mut_status, 'Batched negative naming probes unexpectedly passed.' );
	foreach ( $expected_by_file as $relative_path => $expectations ) {
		foreach ( $expectations as [$expected_code, $needle] ) {
			ran_wp_branch_updater_assert( ran_wp_branch_updater_report_has( $batch, $mutated_targets[ $relative_path ], $expected_code, $needle ), 'Naming regression escaped its expected check: ' . $relative_path . ' (' . $expected_code . ')' );
		}
	}
	ran_wp_branch_updater_assert( ran_wp_branch_updater_report_has( $batch, $unreviewed_probe, $json_code ) && ran_wp_branch_updater_report_has( $batch, $floor_probe, 'PHPCompatibility.FunctionUse.NewFunctions.mb_trimFound' ), 'New-path JSON diagnostic or .phpcs.xml PHP 8.3 floor probe failed.' );
	foreach ( $compat_targets as $compat_file ) {
		ran_wp_branch_updater_assert( ! ran_wp_branch_updater_report_has( $batch, $compat_file, 'PHPCompatibility.FunctionUse.NewFunctions.array_findFound' ), 'WordPress-polyfilled array_find should remain allowed under .phpcs.xml.' );
	}
	echo 'PASS naming and standards enforcement: ' . count( $cases ) . " negative probes against clean baseline, including inherited owned methods\n";

	foreach ( array( 'phpcs:disable', 'phpcs:ignore -- blanket', 'phpcs:ignoreFile', 'PHPCS:IGNOREfileXYZ', 'phpcs:ignore WordPress -- Too broad', 'phpcs:disable WordPress.WP.AlternativeFunctions -- Too broad', 'phpcs:ignore WordPress.PHP.YodaConditions.NotYoda', 'phpcs:set WordPress.PHP.YodaConditions check true', '@codingStandardsIgnoreStart', '@codingStandardsChangeSetting WordPress.NamingConventions.PrefixAllGlobals prefixes rogue', '@CODINGSTANDARDSCHANGESETTING WordPress.NamingConventions.PrefixAllGlobals prefixes rogue' ) as $directive ) {
		ran_wp_branch_updater_assert( ran_wp_branch_updater_has_blanket_directive( "<?php /**\n * " . $directive . "\n * Reason\n */" ) && ran_wp_branch_updater_has_blanket_directive( "<?php\n// " . $directive . "\n" ) && ran_wp_branch_updater_has_blanket_directive( '<?php /* ' . $directive . ' */' ) && ran_wp_branch_updater_has_blanket_directive( '<?php /** ' . $directive . "\n */" ) && ! ran_wp_branch_updater_has_blanket_directive( "<?php\n\$literal = '" . $directive . "';\n" ), 'Blanket-directive comment/string discrimination failed.' );
	}

	// The legacy setting directive must not replace the reviewed global prefixes.
	$legacy_prefix = "<?php\n// @codingStandardsChangeSetting WordPress.NamingConventions.PrefixAllGlobals prefixes rogue\nfunction rogue_function() {}\n";
	$legacy_file   = ran_wp_branch_updater_write_probe( $workspace, 'tests/LegacyPrefix.php', $legacy_prefix );
	$outside_file  = ran_wp_branch_updater_write_probe( $workspace, 'tests/OutsidePrefix.php', "<?php\nfunction rogue_function() {}\n" );
	// Scan $outside_file before $legacy_file so the legacy setting directive cannot bleed into $outside_file under serial execution.
	[, $prefix_report] = ran_wp_branch_updater_naming_report( $root, array( $outside_file, $legacy_file ), '.phpcs.xml', array( '--sniffs=WordPress.NamingConventions.PrefixAllGlobals' ) );
	ran_wp_branch_updater_assert( 0 === ( ran_wp_branch_updater_report_file( $prefix_report, $legacy_file )['errors'] ?? -1 ) && 1 === ( ran_wp_branch_updater_report_file( $prefix_report, $outside_file )['errors'] ?? -1 ) && ran_wp_branch_updater_has_blanket_directive( $legacy_prefix, 'tests/LegacyPrefix.php' ), 'Legacy prefix setting bypass escaped its independent guard.' );

	// Prove the locked checker honours each suppression bypass that the independent guard rejects, while preserving exact local annotations.
	$inline_bypasses = array( 'PHPCS:DISABLE', 'phpcs:disable RANOwnedMethods.NamingConventions -- Broad category', 'phpcs:disable RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Persistent waiver', 'phpcs:ignore RANOwnedMethods -- Broad standard', 'phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName -- Broad sniff', 'phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase' );
	$inline_source   = "<?php\n";
	foreach ( array_merge( array( 'PHPCS:IGNOREfileXYZ' ), $inline_bypasses ) as $index => $directive ) {
		ran_wp_branch_updater_assert( ran_wp_branch_updater_has_blanket_directive( "<?php\n// " . $directive . "\nclass NamingProbe { public function hiddenBadName() {} }\n", 'tests/Probe.php' ), 'Suppression bypass escaped the independent blanket-directive guard.' );
		if ( $index > 0 ) {
			$inline_source .= '// ' . $directive . "\nclass BypassProbe" . $index . ' { public function badName' . $index . "() {} }\n" . ( str_contains( strtolower( $directive ), 'disable' ) ? "// phpcs:enable\n" : '' );
		}
	}
	$exact_annotation = "// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Synthetic external signature.\nclass NamingProbe { public function hiddenBadName() {} }\nclass OtherNamingProbe { public function visibleBadName() {} }\n";
	ran_wp_branch_updater_assert( ! ran_wp_branch_updater_has_blanket_directive( "<?php\n" . $exact_annotation, 'tests/Probe.php' ), 'Exact local annotation was falsely flagged as a blanket directive.' );
	$ignore_file_probe   = ran_wp_branch_updater_write_probe( $workspace, 'tests/IgnoreFileProbe.php', "<?php\n// PHPCS:IGNOREfileXYZ\nclass IgnoreFileProbe { public function hiddenFileBadName() {} }\n" );
	$inline_probe        = ran_wp_branch_updater_write_probe( $workspace, 'tests/InlineSuppressProbe.php', $inline_source . $exact_annotation );
	[, $suppress_report] = ran_wp_branch_updater_naming_report( $root, array( $ignore_file_probe, $inline_probe ), '.phpcs.xml', array( '--sniffs=RANOwnedMethods.NamingConventions.ValidMethodName' ) );
	ran_wp_branch_updater_assert( 0 === ( ran_wp_branch_updater_report_file( $suppress_report, $ignore_file_probe )['errors'] ?? 0 ) && 1 === $suppress_report['totals']['errors'] && 1 === ( ran_wp_branch_updater_report_file( $suppress_report, $inline_probe )['errors'] ?? -1 ) && ran_wp_branch_updater_report_has( $suppress_report, $inline_probe, $method_code, 'visibleBadName' ), 'Real suppression bypass or exact local annotation contract failed.' );

	// Process-variable exemption at line 2 must never cover future function declarations.
	$future_targets = array();
	foreach ( array( 'tests/consumer-install.php', 'tests/naming-enforcement.php' ) as $fixture_path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect the existing fixture in memory without executing or editing it.
		$fixture_source = file_get_contents( $root . '/' . $fixture_path );
		ran_wp_branch_updater_assert( false !== $fixture_source, 'Cannot read the naming fixture.' );
		$future_targets[] = ran_wp_branch_updater_write_probe( $workspace, $fixture_path, $fixture_source . "\nfunction unprefixed_future_declaration() {}\n" );
	}
	[, $future_report] = ran_wp_branch_updater_naming_report( $root, $future_targets, '.phpcs.xml', array( '--sniffs=WordPress.NamingConventions.PrefixAllGlobals' ) );
	foreach ( $future_targets as $target_file ) {
		ran_wp_branch_updater_assert( 1 === ( ran_wp_branch_updater_report_file( $future_report, $target_file )['errors'] ?? -1 ), 'Process-variable exemption must not cover future declarations.' );
	}

	// Validate ruleset structure and PHP 8.3 compatibility target invariants across both profiles.
	$profiles = array();
	foreach ( array(
		'.phpcs.xml'            => false,
		'.phpcs-cli-compat.xml' => true,
	) as $ruleset => $is_standalone ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect the reviewed local ruleset command arguments without executing it.
		$profile = file_get_contents( $root . '/' . $ruleset );
		ran_wp_branch_updater_assert( false !== $profile && ! ran_wp_branch_updater_has_unreviewed_arguments( $profile, $is_standalone ), 'Review PHPCS conditional rules, path selectors and command arguments before certifying standards.' );
		$profiles[ $ruleset ] = (string) $profile;
		foreach ( array( '8.4-', '', '8.3-" phpcs-only="true' ) as $target ) {
			ran_wp_branch_updater_assert( ran_wp_branch_updater_has_unreviewed_arguments( str_replace( 'value="8.3-"', 'value="' . $target . '"', (string) $profile ), $is_standalone ), 'Changed compatibility target escaped the profile guard.' );
		}
		ran_wp_branch_updater_assert( ran_wp_branch_updater_has_unreviewed_arguments( str_replace( '</ruleset>', '<config name="testVersion" value="8.4-"/></ruleset>', (string) $profile ), $is_standalone ), 'Duplicate compatibility target escaped the profile guard.' );
	}
	[, $raised_report] = ran_wp_branch_updater_naming_report( $root, array( $floor_probe ), '.phpcs.xml', array( '--sniffs=PHPCompatibility.FunctionUse.NewFunctions', '--runtime-set', 'testVersion', '8.4-' ) );
	ran_wp_branch_updater_assert( 0 === $raised_report['totals']['errors'], 'PHP 8.4 mb_trim control must pass when testVersion is raised to 8.4-.' );

	// Prove command-argument and diagnostic-hiding selector mutants hide real diagnostics and are rejected structurally.
	$argument_probe_file = ran_wp_branch_updater_write_probe( $workspace, 'tests/ArgumentProbe.php', '<?php class Probe { public function badName() {} }' );
	foreach ( array( '<arg name="exclude" value="RANOwnedMethods.NamingConventions.ValidMethodName"/>', '<arg name="sniffs" value="WordPress.PHP.YodaConditions"/>' ) as $argument ) {
		$xml        = '<ruleset><rule ref="RANOwnedMethods"/>' . $argument . '</ruleset>';
		[, $report] = ran_wp_branch_updater_naming_report( $root, array( $argument_probe_file ), ran_wp_branch_updater_write_probe( $workspace, 'standards-argument.xml', $xml ) );
		ran_wp_branch_updater_assert( 0 === $report['totals']['errors'] && ran_wp_branch_updater_has_unreviewed_arguments( $xml, false ) && ran_wp_branch_updater_has_unreviewed_arguments( $xml, true ), 'Ruleset argument bypass escaped its independent guard.' );
	}
	foreach ( array(
		'<exclude-pattern>*/src/unreviewed-future.php</exclude-pattern>',
		'<rule ref="WordPress.WP.AlternativeFunctions.json_encode_json_encode"><include-pattern>^(?!*unreviewed-future[.]php)</include-pattern></rule>',
		'<rule ref="WordPress.WP.AlternativeFunctions.json_encode_json_encode"><exclude-pattern>*/src/unreviewed-future.php</exclude-pattern></rule>',
		'<rule ref="RANWordPressLibrary" phpcbf-only="true"/>',
	) as $selector ) {
		$is_phpcbf_only = str_contains( $selector, 'phpcbf-only' );
		$xml            = $is_phpcbf_only ? str_replace( '<rule ref="RANWordPressLibrary"/>', $selector, $profiles['.phpcs.xml'] ) : str_replace( '</ruleset>', $selector . '</ruleset>', $profiles['.phpcs.xml'] );
		[, $mutant]     = ran_wp_branch_updater_naming_report( $root, $is_phpcbf_only ? array( $unreviewed_probe ) : array( $unreviewed_probe, $adjacent_probe ), ran_wp_branch_updater_write_probe( $workspace, 'standards-selector.xml', $xml ) );
		ran_wp_branch_updater_assert( ! ran_wp_branch_updater_report_has( $mutant, $unreviewed_probe, $json_code, null, $workspace ) && ran_wp_branch_updater_has_unreviewed_arguments( $xml, false ) && ran_wp_branch_updater_has_unreviewed_arguments( str_replace( '</ruleset>', $selector . '</ruleset>', $profiles['.phpcs-cli-compat.xml'] ), true ), 'A diagnostic-hiding selector escaped the structural profile guard. ' . $selector );
		ran_wp_branch_updater_assert( $is_phpcbf_only || ran_wp_branch_updater_report_has( $mutant, $adjacent_probe, $json_code, null, $workspace ), 'The targeted selector control must leave the adjacent path checked.' );
	}

	// Standalone CLI compatibility discovery, PHP 8.3 floor, and WordPress-polyfill rejection controls.
	$standalone = array_values( array_filter( $tracked, static fn( string $relative_path ): bool => str_starts_with( $relative_path, 'tests/' ) || str_starts_with( $relative_path, 'scripts/' ) ) );
	foreach ( array( false, true ) as $exclude_scripts ) {
		[, $discovery] = ran_wp_branch_updater_naming_report( $root, array(), '.phpcs-cli-compat.xml', $exclude_scripts ? array( '--ignore=*/scripts/*' ) : array() );
		$selected      = $relative_keys( $discovery['files'] );
		$expected      = $exclude_scripts ? array_filter( $standalone, static fn( string $relative_path ): bool => ! str_starts_with( $relative_path, 'scripts/' ) ) : $standalone;
		ran_wp_branch_updater_assert( array() === array_diff( $expected, $selected ) && array() === array_diff( $selected, $expected ) && ( ! $exclude_scripts || count( $selected ) !== count( $standalone ) ), 'Standalone file discovery failed its positive or omitted-root control.' );
	}
	[, $compat_report] = ran_wp_branch_updater_naming_report( $root, array_merge( array( $floor_probe ), $compat_targets ), '.phpcs-cli-compat.xml' );
	ran_wp_branch_updater_assert( ran_wp_branch_updater_report_has( $compat_report, $floor_probe, 'PHPCompatibility.FunctionUse.NewFunctions.mb_trimFound' ), 'PHP 8.4 mb_trim must remain incompatible with the supported PHP 8.3 floor in .phpcs-cli-compat.xml.' );
	foreach ( $compat_targets as $compat_file ) {
		ran_wp_branch_updater_assert( ran_wp_branch_updater_report_has( $compat_report, $compat_file, 'PHPCompatibility.FunctionUse.NewFunctions.array_findFound' ), 'Standalone compatibility must reject a WordPress-polyfilled future function.' );
	}
} finally {
	if ( is_dir( $workspace ) ) {
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $workspace, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the isolated temporary probe workspace created above.
			$entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the isolated temporary probe workspace created above.
		rmdir( $workspace );
	}
}

echo "PASS maintained PHP discovery, excluded-root control, comment-only suppression checks and standalone compatibility\n";
