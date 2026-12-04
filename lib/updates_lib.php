<?php
declare(strict_types=1);

/*
 * Kept for sites updating from v1.0.0 or v1.1.0. Their updater checks that a release
 * contains lib/updates_lib.php before installing it, and refuses releases without it.
 * The updater now lives in lib/core/updates_lib.php, and nothing loads this file.
 *
 * Don't delete or move it (or the other files in the "files older updaters require"
 * check in tests/regression.php) while any site might still be on one of those versions.
 */
