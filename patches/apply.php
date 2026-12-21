<?php
/**
 * Applies the vendor patches in this folder after composer install or update.
 *
 * Each patch fixes a bundled library ahead of an upstream release. It runs from
 * composer.json (post-install-cmd and post-update-cmd), so the development vendor and
 * the production vendor sync-to-svn.ps1 builds are patched the same way.
 *
 * A patch that is already applied is skipped. A patch that neither applies nor is
 * already applied stops the install with an error: it usually means upstream shipped
 * the fix (or changed the code), and the patch should be reviewed and removed.
 *
 * Requires git on the PATH (git apply works outside a repository).
 *
 * Run: php patches/apply.php
 */

// Patch file => package directory it applies to, relative to the project root.
$ewpa_patches = array(
	// wp-media/mcp-oauth#69 (issue #68): hash the OAuth state in the transient name.
	// Remove once a mcp-oauth release includes it, and bump composer.json.
	'mcp-oauth-69-hash-state-key.patch' => 'vendor/wp-media/mcp-oauth',
);

$ewpa_root = dirname( __DIR__ );

/**
 * Runs git apply with the given flags and reports whether it succeeded.
 *
 * @param string $root    Project root, used as the working directory.
 * @param string $flags   Extra git apply flags.
 * @param string $dir     Package directory the patch paths are relative to.
 * @param string $patch   Absolute patch path.
 * @return bool
 */
function ewpa_git_apply( string $root, string $flags, string $dir, string $patch ): bool {
	$command = sprintf(
		'git apply %s --directory=%s %s 2>&1',
		$flags,
		escapeshellarg( $dir ),
		escapeshellarg( $patch )
	);

	$cwd = getcwd();
	chdir( $root );
	exec( $command, $output, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- build-time script, never shipped.
	chdir( $cwd );

	return 0 === $code;
}

exec( 'git --version 2>&1', $ewpa_git_output, $ewpa_git_code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- build-time script, never shipped.

if ( 0 !== $ewpa_git_code ) {
	fwrite( STDERR, "patches: git is not on the PATH; it is needed to apply the vendor patches\n" );
	exit( 1 );
}

$ewpa_failed = false;

foreach ( $ewpa_patches as $ewpa_file => $ewpa_dir ) {
	$ewpa_patch = __DIR__ . '/' . $ewpa_file;

	if ( ! is_dir( $ewpa_root . '/' . $ewpa_dir ) ) {
		fwrite( STDERR, "patches: $ewpa_dir is not installed, cannot apply $ewpa_file\n" );
		$ewpa_failed = true;
		continue;
	}

	if ( ewpa_git_apply( $ewpa_root, '--reverse --check', $ewpa_dir, $ewpa_patch ) ) {
		echo "patches: $ewpa_file already applied\n";
		continue;
	}

	if ( ewpa_git_apply( $ewpa_root, '', $ewpa_dir, $ewpa_patch ) ) {
		echo "patches: applied $ewpa_file\n";
		continue;
	}

	fwrite( STDERR, "patches: $ewpa_file does not apply to $ewpa_dir; review it (upstream may have shipped the fix)\n" );
	$ewpa_failed = true;
}

exit( $ewpa_failed ? 1 : 0 );
