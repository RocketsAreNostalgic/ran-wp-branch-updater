<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Standalone process-local variables never enter WordPress runtime; declarations remain checked.
declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/WordPressErrorStub.php';

use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Test-only stand-in for the exact foreign WordPress/Core filesystem class contract.
abstract class WP_Filesystem_Base {
	/** @var string */
	public $method = '';

	abstract public function is_dir( string $path ): bool;

	abstract public function exists( string $path ): bool;

	/**
	 * @return array<string,array<string,mixed>>|false
	 */
	abstract public function dirlist( string $path, bool $include_hidden = true, bool $recursive = false ): array|false;

	abstract public function move( string $source, string $destination, bool $overwrite = false ): bool;

	abstract public function delete( string $file, bool $recursive = false, string|false $type = false ): bool;
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This test-only chrooted filesystem double shares one standalone proof with the WordPress stub above.
final class RAN_WP_Branch_Updater_ChrootedFilesystem extends WP_Filesystem_Base {
	/**
	 * Map of normalized path => entry type ('d', 'f', 'l', or '' to simulate omitted type).
	 *
	 * @var array<string,string>
	 */
	public array $nodes = array();

	/** @var list<array{source:string,destination:string,overwrite:bool}> */
	public array $moves = array();

	public bool $case_insensitive = false;

	public bool $fail_all_moves = false;

	public int $fail_move_on_call = 0;

	/** @var array<string,bool> */
	public array $fail_dirlist_for = array();

	/** @var array<string,int> */
	public array $fail_dirlist_on_call = array();

	/** @var array<string,int> */
	private array $dirlist_calls = array();

	private int $move_calls = 0;

	/**
	 * @param array<string,string> $nodes
	 */
	public function __construct( string $method, array $nodes, bool $case_insensitive = false ) {
		$this->method           = $method;
		$this->nodes            = $nodes;
		$this->case_insensitive = $case_insensitive;
	}

	public function is_dir( string $path ): bool {
		$key = $this->resolve_key( $path );
		return null !== $key && 'd' === $this->nodes[ $key ];
	}

	public function exists( string $path ): bool {
		return null !== $this->resolve_key( $path );
	}

	/**
	 * @return array<string,array<string,mixed>>|false
	 */
	public function dirlist( string $path, bool $include_hidden = true, bool $recursive = false ): array|false {
		if ( ! $include_hidden || $recursive ) {
			return false;
		}
		$normalized                         = $this->normalize_path( $path );
		$this->dirlist_calls[ $normalized ] = ( $this->dirlist_calls[ $normalized ] ?? 0 ) + 1;
		if ( ( $this->fail_dirlist_for[ $normalized ] ?? false )
			|| ( isset( $this->fail_dirlist_on_call[ $normalized ] ) && $this->dirlist_calls[ $normalized ] === $this->fail_dirlist_on_call[ $normalized ] ) ) {
			return false;
		}
		if ( ! $this->is_dir( $normalized ) ) {
			return false;
		}
		$entries = array();
		foreach ( $this->nodes as $node_path => $type ) {
			if ( $node_path === $normalized ) {
				continue;
			}
			$parent_path = $this->parent_path( $node_path );
			if ( null === $parent_path || ! $this->paths_match( $parent_path, $normalized ) ) {
				continue;
			}
			$name  = $this->basename_of( $node_path );
			$entry = array( 'name' => $name );
			if ( '' !== $type ) {
				$entry['type'] = $type;
			}
			$entries[ $name ] = $entry;
		}
		return $entries;
	}

	public function move( string $source, string $destination, bool $overwrite = false ): bool {
		++$this->move_calls;
		$src           = $this->normalize_path( $source );
		$dest          = $this->normalize_path( $destination );
		$this->moves[] = array(
			'source'      => $src,
			'destination' => $dest,
			'overwrite'   => $overwrite,
		);
		if ( $this->fail_all_moves || ( 0 !== $this->fail_move_on_call && $this->move_calls === $this->fail_move_on_call ) ) {
			return false;
		}
		$src_key = $this->resolve_key( $src );
		if ( null === $src_key ) {
			return false;
		}
		if ( ! $overwrite && null !== $this->resolve_key( $dest ) ) {
			return false;
		}
		$updated = array();
		$prefix  = '/' === $src_key ? '/' : $src_key . '/';
		foreach ( $this->nodes as $node_path => $type ) {
			if ( $node_path === $src_key ) {
				$updated[ $dest ] = $type;
			} elseif ( str_starts_with( $node_path, $prefix ) ) {
				$suffix               = substr( $node_path, strlen( $src_key ) );
				$new_path             = '/' === $dest ? $suffix : $dest . $suffix;
				$updated[ $new_path ] = $type;
			} else {
				$updated[ $node_path ] = $type;
			}
		}
		$this->nodes = $updated;
		return true;
	}

	public function delete( string $file, bool $recursive = false, string|false $type = false ): bool {
		$key = $this->resolve_key( $file );
		if ( null === $key || ( false !== $type && $this->nodes[ $key ] !== $type ) ) {
			return false;
		}
		unset( $this->nodes[ $key ] );
		if ( $recursive ) {
			$prefix = '/' === $key ? '/' : $key . '/';
			foreach ( array_keys( $this->nodes ) as $node_path ) {
				if ( str_starts_with( $node_path, $prefix ) ) {
					unset( $this->nodes[ $node_path ] );
				}
			}
		}
		return true;
	}

	private function normalize_path( string $path ): string {
		return '/' === $path ? '/' : rtrim( $path, '/' );
	}

	private function resolve_key( string $path ): ?string {
		$normalized = $this->normalize_path( $path );
		if ( array_key_exists( $normalized, $this->nodes ) ) {
			return $normalized;
		}
		if ( $this->case_insensitive ) {
			foreach ( array_keys( $this->nodes ) as $candidate ) {
				if ( 0 === strcasecmp( $candidate, $normalized ) ) {
					return $candidate;
				}
			}
		}
		return null;
	}

	private function paths_match( string $first, string $second ): bool {
		return $this->case_insensitive ? 0 === strcasecmp( $first, $second ) : $first === $second;
	}

	private function parent_path( string $path ): ?string {
		if ( '/' === $path ) {
			return null;
		}
		$slash = strrpos( $path, '/' );
		if ( false === $slash ) {
			return null;
		}
		return 0 === $slash ? '/' : substr( $path, 0, $slash );
	}

	private function basename_of( string $path ): string {
		$slash = strrpos( $path, '/' );
		return false === $slash ? $path : substr( $path, $slash + 1 );
	}
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function stub must retain its native global name and signature in this standalone proof.
function trailingslashit( string $value ): string {
	return rtrim( $value, '/' ) . '/';
}

$assert = static function ( bool $actual, string $message ): void {
	if ( ! $actual ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion diagnostics are not HTML; preserve the failing fixture detail.
		throw new RuntimeException( 'FAIL: ' . $message );
	}
};

$selection = new ReflectionMethod( WordPressCorePackageExecutor::class, 'source_selection_filter' );
$extra     = array(
	'type'   => 'plugin',
	'action' => 'install',
);

$run_filter = static function ( WP_Filesystem_Base $filesystem, string $slug, ?string $subdirectory, mixed $source, mixed $remote_source, ?array $hook_extra = null ) use ( $selection, $extra ): mixed {
	global $wp_filesystem;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone CLI fixture models the WordPress filesystem global.
	$wp_filesystem = $filesystem;
	$filter        = $selection->invoke( new WordPressCorePackageExecutor(), $slug, $subdirectory, 'plugin', 'install', null );
	return $filter( $source, $remote_source, null, $hook_extra ?? $extra );
};

$assert_error = static function ( mixed $actual, string $expected_cause, string $label ) use ( $assert ): void {
	$assert(
		$actual instanceof WP_Error
		&& 'ran_branch_deployment_invalid_package_source' === $actual->get_error_code()
		&& $expected_cause === $actual->get_error_data()
		&& '' === $actual->get_error_message(),
		$label . ': expected ' . $expected_cause
	);
};

// 1. Happy path on chrooted ftpext and ssh2 transports (no subdirectory, root rename to slug).
foreach ( array( 'ftpext', 'ftpsockets', 'ssh2' ) as $transport ) {
	$fs     = new RAN_WP_Branch_Updater_ChrootedFilesystem(
		$transport,
		array(
			'/wp-content/upgrade/work'                 => 'd',
			'/wp-content/upgrade/work/repo-main'       => 'd',
			'/wp-content/upgrade/work/repo-main/a.php' => 'f',
		)
	);
	$result = $run_filter( $fs, 'demo', null, '/wp-content/upgrade/work/repo-main/', '/wp-content/upgrade/work/' );
	$assert( '/wp-content/upgrade/work/demo/' === $result, $transport . ' happy path must rename root to slug' );
	$assert( 1 === count( $fs->moves ) && '/wp-content/upgrade/work/demo' === $fs->moves[0]['destination'] && false === $fs->moves[0]['overwrite'], $transport . ' happy path must perform one non-overwriting move' );
	$assert( isset( $fs->nodes['/wp-content/upgrade/work/demo/a.php'] ) && ! isset( $fs->nodes['/wp-content/upgrade/work/repo-main'] ), $transport . ' happy path must relocate package files' );
}

// 2. Happy path with nested subdirectory (packages/plugin).
$fs     = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ftpext',
	array(
		'/wp-content/upgrade/work'                    => 'd',
		'/wp-content/upgrade/work/repo-main'          => 'd',
		'/wp-content/upgrade/work/repo-main/packages' => 'd',
		'/wp-content/upgrade/work/repo-main/packages/plugin' => 'd',
		'/wp-content/upgrade/work/repo-main/packages/plugin/demo.php' => 'f',
	)
);
$result = $run_filter( $fs, 'demo', 'packages/plugin', '/wp-content/upgrade/work/repo-main', '/wp-content/upgrade/work' );
$assert( '/wp-content/upgrade/work/demo/' === $result, 'nested subdirectory must resolve and move to slug' );
$assert( 1 === count( $fs->moves ) && '/wp-content/upgrade/work/repo-main/packages/plugin' === $fs->moves[0]['source'], 'nested subdirectory must move exact selected directory' );
$assert( isset( $fs->nodes['/wp-content/upgrade/work/demo/demo.php'] ), 'nested subdirectory files must land in destination' );

// 3. Source already equals remote_root/slug (no move).
$fs     = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ssh2',
	array(
		'/wp-content/upgrade/work'      => 'd',
		'/wp-content/upgrade/work/demo' => 'd',
	)
);
$result = $run_filter( $fs, 'demo', null, '/wp-content/upgrade/work/demo/', '/wp-content/upgrade/work' );
$assert( '/wp-content/upgrade/work/demo/' === $result && array() === $fs->moves, 'matching source and destination must return without moving' );

// 4a. Source root collides with slug (exact match) + subdirectory -> stage aside then move cleanly.
$fs     = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ftpext',
	array(
		'/wp-content/upgrade/work'                      => 'd',
		'/wp-content/upgrade/work/demo'                 => 'd',
		'/wp-content/upgrade/work/demo/packages'        => 'd',
		'/wp-content/upgrade/work/demo/packages/plugin' => 'd',
		'/wp-content/upgrade/work/demo/packages/plugin/demo.php' => 'f',
	)
);
$result = $run_filter( $fs, 'demo', 'packages/plugin', '/wp-content/upgrade/work/demo', '/wp-content/upgrade/work' );
$assert( '/wp-content/upgrade/work/demo/' === $result, 'exact slug collision with subdirectory must stage aside and succeed' );
$assert( 2 === count( $fs->moves ), 'exact slug collision must stage source root before moving subdirectory' );
$assert( str_starts_with( $fs->moves[0]['destination'], '/wp-content/upgrade/work/ran-source-' ), 'staging path must live under remote_root' );
$assert( $fs->moves[1]['source'] === $fs->moves[0]['destination'] . '/packages/plugin' && '/wp-content/upgrade/work/demo' === $fs->moves[1]['destination'], 'second move must relocate staged subdirectory into destination' );
$assert( isset( $fs->nodes['/wp-content/upgrade/work/demo/demo.php'] ), 'staged subdirectory contents must exist at destination' );

// 4b. Case-insensitive alias collision (with and without subdirectory) -> stages aside cleanly.
foreach ( array( null, 'packages/plugin' ) as $case_subdir ) {
	$fs     = new RAN_WP_Branch_Updater_ChrootedFilesystem(
		'ftpext',
		array(
			'/wp-content/upgrade/work'               => 'd',
			'/wp-content/upgrade/work/Demo'          => 'd',
			'/wp-content/upgrade/work/Demo/packages' => 'd',
			'/wp-content/upgrade/work/Demo/packages/plugin' => 'd',
			'/wp-content/upgrade/work/Demo/packages/plugin/demo.php' => 'f',
		),
		true
	);
	$result = $run_filter( $fs, 'demo', $case_subdir, '/wp-content/upgrade/work/Demo', '/wp-content/upgrade/work' );
	$assert( '/wp-content/upgrade/work/demo/' === $result && 2 === count( $fs->moves ), 'case-insensitive alias collision must stage aside and succeed' );
	$assert( isset( $fs->nodes['/wp-content/upgrade/work/demo'] ), 'case-insensitive alias must end up with exact slug casing' );
}

// 4c. Case-sensitive remote FS where both Demo (source) and demo (unrelated existing destination) exist -> destination_exists.
$fs     = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ssh2',
	array(
		'/wp-content/upgrade/work'      => 'd',
		'/wp-content/upgrade/work/Demo' => 'd',
		'/wp-content/upgrade/work/demo' => 'd',
	)
);
$result = $run_filter( $fs, 'demo', null, '/wp-content/upgrade/work/Demo', '/wp-content/upgrade/work' );
$assert_error( $result, 'destination_exists', 'distinct case-variant existing destination must be refused' );
$assert( array() === $fs->moves, 'refused case-variant destination must not move' );

// 5. Reject path traversal, dot segments, backslashes, control chars, leading-slash mismatch, and prefix siblings.
$traversal_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ftpext',
	array(
		'/wp-content/upgrade/work'            => 'd',
		'/wp-content/upgrade/work/repo'       => 'd',
		'/wp-content/upgrade/work-other'      => 'd',
		'/wp-content/upgrade/work-other/repo' => 'd',
		'/wp-content/upgrade/escape'          => 'd',
	)
);
foreach ( array(
	'source traversal'       => array( '/wp-content/upgrade/work/../escape', '/wp-content/upgrade/work' ),
	'remote traversal'       => array( '/wp-content/upgrade/work/repo', '/wp-content/upgrade/../upgrade/work' ),
	'source dot segment'     => array( '/wp-content/upgrade/work/./repo', '/wp-content/upgrade/work' ),
	'source backslash'       => array( '/wp-content/upgrade/work\\repo', '/wp-content/upgrade/work' ),
	'source null byte'       => array( "/wp-content/upgrade/work/repo\0", '/wp-content/upgrade/work' ),
	'source control char'    => array( "/wp-content/upgrade/work/repo\n", '/wp-content/upgrade/work' ),
	'empty source'           => array( '', '/wp-content/upgrade/work' ),
	'empty remote'           => array( '/wp-content/upgrade/work/repo', '' ),
	'leading slash mismatch' => array( 'wp-content/upgrade/work/repo', '/wp-content/upgrade/work' ),
	'prefix sibling escape'  => array( '/wp-content/upgrade/work-other/repo', '/wp-content/upgrade/work' ),
	'equal source remote'    => array( '/wp-content/upgrade/work', '/wp-content/upgrade/work' ),
) as $label => [$bad_source, $bad_remote] ) {
	$assert_error( $run_filter( $traversal_fs, 'demo', null, $bad_source, $bad_remote ), 'source_invalid', $label );
}
foreach ( array( '../escape', 'packages/../escape', 'packages/./plugin', 'packages\\plugin', '/packages/plugin', "packages\0/plugin", '' ) as $bad_subdir ) {
	$assert_error( $run_filter( $traversal_fs, 'demo', $bad_subdir, '/wp-content/upgrade/work/repo', '/wp-content/upgrade/work' ), 'subdirectory_missing', 'bad subdirectory: ' . $bad_subdir );
}

// 6. Reject symlinks (type => 'l' on ftpext/ftpsockets) and files (type => 'f') on source, intermediate source, intermediate/leaf subdirectory, and destination.
foreach ( array( 'ftpext', 'ftpsockets' ) as $ftp_transport ) {
	$symlink_source_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
		$ftp_transport,
		array(
			'/work'      => 'd',
			'/work/repo' => 'l',
		)
	);
	$assert_error( $run_filter( $symlink_source_fs, 'demo', null, '/work/repo', '/work' ), 'source_invalid', $ftp_transport . ' symlink source' );

	$symlink_mid_source_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
		$ftp_transport,
		array(
			'/work'             => 'd',
			'/work/nested'      => 'l',
			'/work/nested/repo' => 'd',
		)
	);
	$assert_error( $run_filter( $symlink_mid_source_fs, 'demo', null, '/work/nested/repo', '/work' ), 'source_invalid', $ftp_transport . ' symlink intermediate source segment' );

	$symlink_mid_subdir_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
		$ftp_transport,
		array(
			'/work'                      => 'd',
			'/work/repo'                 => 'd',
			'/work/repo/packages'        => 'l',
			'/work/repo/packages/plugin' => 'd',
		)
	);
	$assert_error( $run_filter( $symlink_mid_subdir_fs, 'demo', 'packages/plugin', '/work/repo', '/work' ), 'subdirectory_missing', $ftp_transport . ' symlink intermediate subdirectory' );

	$symlink_leaf_subdir_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
		$ftp_transport,
		array(
			'/work'                      => 'd',
			'/work/repo'                 => 'd',
			'/work/repo/packages'        => 'd',
			'/work/repo/packages/plugin' => 'l',
		)
	);
	$assert_error( $run_filter( $symlink_leaf_subdir_fs, 'demo', 'packages/plugin', '/work/repo', '/work' ), 'subdirectory_missing', $ftp_transport . ' symlink leaf subdirectory' );

	$symlink_dest_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
		$ftp_transport,
		array(
			'/work'      => 'd',
			'/work/repo' => 'd',
			'/work/demo' => 'l',
		)
	);
	$assert_error( $run_filter( $symlink_dest_fs, 'demo', null, '/work/repo', '/work' ), 'destination_exists', $ftp_transport . ' symlink destination' );
}

$file_source_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ssh2',
	array(
		'/work'      => 'd',
		'/work/repo' => 'f',
	)
);
$assert_error( $run_filter( $file_source_fs, 'demo', null, '/work/repo', '/work' ), 'source_invalid', 'ssh2 file source' );

foreach ( array( 'ftpext', 'ssh2' ) as $file_transport ) {
	$file_leaf_subdir_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
		$file_transport,
		array(
			'/work'                      => 'd',
			'/work/repo'                 => 'd',
			'/work/repo/packages'        => 'd',
			'/work/repo/packages/plugin' => 'f',
		)
	);
	$assert_error( $run_filter( $file_leaf_subdir_fs, 'demo', 'packages/plugin', '/work/repo', '/work' ), 'subdirectory_missing', $file_transport . ' file leaf subdirectory' );
}

// 7. Reject unrelated existing destination (directory, file, or nested source root sharing slug name).
$existing_dest_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ftpext',
	array(
		'/work'      => 'd',
		'/work/repo' => 'd',
		'/work/demo' => 'd',
	)
);
$assert_error( $run_filter( $existing_dest_fs, 'demo', null, '/work/repo', '/work' ), 'destination_exists', 'unrelated existing destination directory' );

$nested_same_name_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ftpext',
	array(
		'/work'             => 'd',
		'/work/nested'      => 'd',
		'/work/nested/demo' => 'd',
		'/work/demo'        => 'd',
	)
);
$assert_error( $run_filter( $nested_same_name_fs, 'demo', null, '/work/nested/demo', '/work' ), 'destination_exists', 'nested source root must not overwrite sibling destination' );

// 8. Fail closed when dirlist() returns false or omits entry type.
$dirlist_false_fs                   = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ftpext',
	array(
		'/work'      => 'd',
		'/work/repo' => 'd',
	)
);
$dirlist_false_fs->fail_dirlist_for = array( '/work' => true );
$assert_error( $run_filter( $dirlist_false_fs, 'demo', null, '/work/repo', '/work' ), 'source_invalid', 'dirlist false on remote_root' );

$dirlist_second_false_fs                       = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ftpext',
	array(
		'/work'      => 'd',
		'/work/repo' => 'd',
	)
);
$dirlist_second_false_fs->fail_dirlist_on_call = array( '/work' => 2 );
$assert_error( $run_filter( $dirlist_second_false_fs, 'demo', null, '/work/repo', '/work' ), 'source_invalid', 'dirlist false on destination inspection' );

$dirlist_no_type_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ssh2',
	array(
		'/work'      => 'd',
		'/work/repo' => '',
	)
);
$assert_error( $run_filter( $dirlist_no_type_fs, 'demo', null, '/work/repo', '/work' ), 'source_invalid', 'dirlist entry omitting type' );

$dirlist_subdir_false_fs                   = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ftpext',
	array(
		'/work'               => 'd',
		'/work/repo'          => 'd',
		'/work/repo/packages' => 'd',
	)
);
$dirlist_subdir_false_fs->fail_dirlist_for = array( '/work/repo' => true );
$assert_error( $run_filter( $dirlist_subdir_false_fs, 'demo', 'packages', '/work/repo', '/work' ), 'subdirectory_missing', 'dirlist false on subdirectory' );

// 9. Chroot root '/' joins cleanly without '//'.
$root_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ftpext',
	array(
		'/'                => 'd',
		'/repo-main'       => 'd',
		'/repo-main/a.php' => 'f',
	)
);
$result  = $run_filter( $root_fs, 'demo', null, '//repo-main/', '/' );
$assert( '/demo/' === $result, 'chroot root join must not produce double slashes' );
$assert( 1 === count( $root_fs->moves ) && '/repo-main' === $root_fs->moves[0]['source'] && '/demo' === $root_fs->moves[0]['destination'], 'chroot root move paths must be canonical single-slash paths' );
$assert( isset( $root_fs->nodes['/demo/a.php'] ), 'chroot root files must move to /demo' );

$root_collision_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ftpext',
	array(
		'/'                         => 'd',
		'/demo'                     => 'd',
		'/demo/packages'            => 'd',
		'/demo/packages/plugin'     => 'd',
		'/demo/packages/plugin/a.p' => 'f',
	)
);
$result            = $run_filter( $root_collision_fs, 'demo', 'packages/plugin', '/demo/', '/' );
$assert( '/demo/' === $result && 2 === count( $root_collision_fs->moves ), 'chroot root collision with subdirectory must stage cleanly' );
$assert( str_starts_with( $root_collision_fs->moves[0]['destination'], '/ran-source-' ) && ! str_starts_with( $root_collision_fs->moves[0]['destination'], '//' ), 'chroot root staging path must not have leading double slash' );

$root_same_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ssh2',
	array(
		'/'     => 'd',
		'/demo' => 'd',
	)
);
$result       = $run_filter( $root_same_fs, 'demo', null, '/demo/', '/' );
$assert( '/demo/' === $result && array() === $root_same_fs->moves, 'chroot root matching slug must return /demo/ without moving' );

// 10. Move failures return move_failed (both direct move and staging move).
$move_fail_fs                 = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ftpext',
	array(
		'/work'      => 'd',
		'/work/repo' => 'd',
	)
);
$move_fail_fs->fail_all_moves = true;
$assert_error( $run_filter( $move_fail_fs, 'demo', null, '/work/repo', '/work' ), 'move_failed', 'failed final move' );

$stage_fail_fs                    = new RAN_WP_Branch_Updater_ChrootedFilesystem(
	'ftpext',
	array(
		'/work'            => 'd',
		'/work/demo'       => 'd',
		'/work/demo/inner' => 'd',
	)
);
$stage_fail_fs->fail_move_on_call = 1;
$assert_error( $run_filter( $stage_fail_fs, 'demo', 'inner', '/work/demo', '/work' ), 'move_failed', 'failed staging move' );

// 11. 'direct' and empty '' methods continue to use the unchanged local realpath() / is_link() path.
foreach ( array( 'direct', '' ) as $local_method ) {
	$direct_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
		$local_method,
		array(
			'/nonexistent-chroot-remote'      => 'd',
			'/nonexistent-chroot-remote/repo' => 'd',
		)
	);
	$assert_error( $run_filter( $direct_fs, 'demo', null, '/nonexistent-chroot-remote/repo', '/nonexistent-chroot-remote' ), 'source_invalid', 'local method "' . $local_method . '" must keep realpath() enforcement' );
}

// Verify local 'direct' path still enforces real local is_link() at destination.
$temp_root = rtrim( sys_get_temp_dir(), '/\\' ) . '/branch-direct-proof-' . bin2hex( random_bytes( 8 ) );
try {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- This standalone fixture owns its isolated temporary directory.
	mkdir( $temp_root . '/remote/repo', 0700, true );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- This standalone fixture owns its isolated temporary directory.
	mkdir( $temp_root . '/outside', 0700, true );
	symlink( $temp_root . '/outside', $temp_root . '/remote/demo' );
	$direct_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem( 'direct', array() );
	$assert_error( $run_filter( $direct_fs, 'demo', null, $temp_root . '/remote/repo', $temp_root . '/remote' ), 'destination_exists', 'direct method must still reject local symlink destination' );
} finally {
	if ( is_link( $temp_root . '/remote/demo' ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this fixture's temporary symlink.
		unlink( $temp_root . '/remote/demo' );
	}
	foreach ( array( '/remote/repo', '/remote', '/outside', '' ) as $subpath ) {
		if ( is_dir( $temp_root . $subpath ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this fixture's empty temporary directories.
			rmdir( $temp_root . $subpath );
		}
	}
}

// 12. Unjailed ssh2 (where remote_source and source exist locally) retains local realpath()/is_link() symlink guards
// even though Core's WP_Filesystem_SSH2::dirlist() follows symlinks and reports them as type 'd'.
$unjailed_root = rtrim( sys_get_temp_dir(), '/\\' ) . '/branch-unjailed-ssh2-' . bin2hex( random_bytes( 8 ) );
try {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- This standalone fixture owns its isolated temporary directory.
	mkdir( $unjailed_root . '/remote/repo/packages', 0700, true );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- This standalone fixture owns its isolated temporary directory.
	mkdir( $unjailed_root . '/outside', 0700, true );
	symlink( $unjailed_root . '/outside', $unjailed_root . '/remote/evil-source' );
	symlink( $unjailed_root . '/nonexistent-target', $unjailed_root . '/remote/dangling-source' );
	symlink( $unjailed_root . '/outside', $unjailed_root . '/remote/repo/packages/evil-sub' );
	symlink( $unjailed_root . '/outside', $unjailed_root . '/remote/demo' );

	$canonical_remote = realpath( $unjailed_root . '/remote' );
	if ( ! is_string( $canonical_remote ) || is_numeric( $canonical_remote ) ) {
		throw new RuntimeException( 'FAIL: unjailed ssh2 fixture remote directory must resolve locally' );
	}

	// Model Core's WP_Filesystem_SSH2::dirlist() which reports symlinks as 'd' via is_dir().
	$ssh2_nodes = array(
		$unjailed_root . '/remote'                        => 'd',
		$unjailed_root . '/remote/repo'                   => 'd',
		$unjailed_root . '/remote/repo/packages'          => 'd',
		$unjailed_root . '/remote/repo/packages/evil-sub' => 'd',
		$unjailed_root . '/remote/evil-source'            => 'd',
		$unjailed_root . '/remote/dangling-source'        => 'd',
		$unjailed_root . '/remote/demo'                   => 'd',
		$unjailed_root . '/remote/chroot-only-repo'       => 'd',
		$canonical_remote                                 => 'd',
		$canonical_remote . '/repo'                       => 'd',
		$canonical_remote . '/repo/packages'              => 'd',
		$canonical_remote . '/repo/packages/evil-sub'     => 'd',
		$canonical_remote . '/evil-source'                => 'd',
		$canonical_remote . '/dangling-source'            => 'd',
		$canonical_remote . '/demo'                       => 'd',
		$canonical_remote . '/chroot-only-repo'           => 'd',
	);

	$unjailed_ssh2 = new RAN_WP_Branch_Updater_ChrootedFilesystem( 'ssh2', $ssh2_nodes );
	$assert_error( $run_filter( $unjailed_ssh2, 'fresh', null, $unjailed_root . '/remote/evil-source/', $unjailed_root . '/remote' ), 'source_invalid', 'unjailed ssh2 must reject escaping symlink source via local realpath()' );
	$assert_error( $run_filter( $unjailed_ssh2, 'fresh', null, $unjailed_root . '/remote/dangling-source/', $unjailed_root . '/remote' ), 'source_invalid', 'unjailed ssh2 must reject dangling symlink source via local realpath()' );
	$assert_error( $run_filter( $unjailed_ssh2, 'fresh', 'packages/evil-sub', $unjailed_root . '/remote/repo', $unjailed_root . '/remote' ), 'subdirectory_missing', 'unjailed ssh2 must reject escaping symlink subdirectory via local realpath()' );
	$assert_error( $run_filter( $unjailed_ssh2, 'demo', null, $unjailed_root . '/remote/repo', $unjailed_root . '/remote' ), 'destination_exists', 'unjailed ssh2 must reject local symlink destination via local is_link()' );
	$assert( array() === $unjailed_ssh2->moves, 'rejected unjailed ssh2 symlink cases must not move' );

	// Unjailed ssh2 happy path executes on the local path and calls move() with canonical local paths.
	$result = $run_filter( $unjailed_ssh2, 'clean-target', null, $unjailed_root . '/remote/repo', $unjailed_root . '/remote' );
	$assert( $canonical_remote . '/clean-target/' === $result && 1 === count( $unjailed_ssh2->moves ) && $canonical_remote . '/repo' === $unjailed_ssh2->moves[0]['source'] && $canonical_remote . '/clean-target' === $unjailed_ssh2->moves[0]['destination'], 'unjailed ssh2 happy path must stay on canonical local path' );

	// When remote_source coincidentally exists locally but source exists only inside the chroot, select_remote_source() runs cleanly.
	$chroot_overlap_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem(
		'ssh2',
		array(
			$unjailed_root . '/remote'                  => 'd',
			$unjailed_root . '/remote/chroot-only-repo' => 'd',
		)
	);
	$result            = $run_filter( $chroot_overlap_fs, 'remote-target', null, $unjailed_root . '/remote/chroot-only-repo/', $unjailed_root . '/remote' );
	$assert( $unjailed_root . '/remote/remote-target/' === $result && 1 === count( $chroot_overlap_fs->moves ), 'chrooted ssh2 with coincidental local parent must still use remote path' );
} finally {
	foreach ( array( '/remote/evil-source', '/remote/dangling-source', '/remote/repo/packages/evil-sub', '/remote/demo' ) as $link_subpath ) {
		if ( is_link( $unjailed_root . $link_subpath ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this fixture's temporary symlinks.
			unlink( $unjailed_root . $link_subpath );
		}
	}
	foreach ( array( '/remote/repo/packages', '/remote/repo', '/remote', '/outside', '' ) as $dir_subpath ) {
		if ( is_dir( $unjailed_root . $dir_subpath ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this fixture's empty temporary directories.
			rmdir( $unjailed_root . $dir_subpath );
		}
	}
}

// Non-matching hook metadata passes through untouched even on chrooted transports.
$passthrough_fs = new RAN_WP_Branch_Updater_ChrootedFilesystem( 'ftpext', array() );
$passthrough    = $run_filter(
	$passthrough_fs,
	'demo',
	null,
	'/unrelated/source',
	'/unrelated',
	array(
		'type'   => 'theme',
		'action' => 'install',
	)
);
$assert( '/unrelated/source' === $passthrough, 'unrelated upgrader hook invocation must pass through untouched' );

echo "PASS chrooted WP_Filesystem source selection\n";
