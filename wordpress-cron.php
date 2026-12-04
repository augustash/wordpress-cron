<?php
/**
 * Plugin Name:       WordPress Cron
 * Plugin URI:        https://github.com/augustash/wordpress-cron
 * Description:       Runs WP-Cron from an outside scheduler. GET /cron-runner/{key} returns at once and starts `wp cron event run --due-now` as a detached process, so no PHP worker is held.
 * Version:           1.0.0
 * Requires at least: 5.5
 * Requires PHP:      7.4
 * Author:            August Ash
 * Author URI:        https://augustash.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Pantheon runs cron hourly, only on live, and kills a long run without a
 * trace. A detached CLI process holds no worker and isn't the platform
 * runner's child, so a scheduler like cron-job.org can run it as often as
 * the site needs. Long jobs should still work in slices; this sets the pace.
 *
 * The key is the `cron_runner_key` Pantheon secret, else the
 * CRON_RUNNER_KEY constant, filterable through `cron_runner_key`.
 *
 * @package Augustash\WordpressCron
 */

namespace Augustash\WordpressCron;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const LOCK = 'cron_runner_lock';
const TTL  = 10 * 60;

/** The configured key, or '' when none is set (the URL then always 404s). */
function key(): string {
	$key = function_exists( 'pantheon_get_secret' ) ? (string) pantheon_get_secret( 'cron_runner_key' ) : '';
	if ( $key === '' && defined( 'CRON_RUNNER_KEY' ) ) {
		$key = (string) CRON_RUNNER_KEY;
	}
	return (string) apply_filters( 'cron_runner_key', $key );
}

/** WP-CLI's path; a PHP worker's PATH may not include it. */
function wp_cli(): string {
	$found = trim( (string) shell_exec( 'command -v wp 2>/dev/null' ) );
	foreach ( [ $found, '/usr/local/bin/wp', '/opt/pantheon/wpcli/wp' ] as $p ) {
		if ( $p !== '' && is_executable( $p ) ) {
			return $p;
		}
	}
	return '';
}

/** Answer /cron-runner/{key} and stop; any other request passes through untouched. */
function handle(): void {
	$path = parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
	if ( ! is_string( $path ) || ! preg_match( '#^/cron-runner/([^/]+)/?$#', $path, $m ) ) {
		return;
	}
	nocache_headers();
	header( 'Cache-Control: no-store' );
	header( 'Content-Type: text/plain' );
	$key = key();
	if ( $key === '' || ! hash_equals( $key, $m[1] ) ) {
		status_header( 404 );
		exit;
	}
	// One run at a time; the run clears the lock when it ends, the TTL covers one that dies.
	if ( (int) get_option( LOCK, 0 ) > time() ) {
		status_header( 202 );
		exit( "running\n" );
	}
	update_option( LOCK, time() + TTL, false );
	$wp = wp_cli();
	if ( $wp === '' ) {
		delete_option( LOCK );
		status_header( 500 );
		exit( "no wp-cli\n" );
	}
	$dir = WP_CONTENT_DIR . '/uploads/private';
	wp_mkdir_p( $dir );
	$cli = escapeshellarg( $wp ) . ' --path=' . escapeshellarg( ABSPATH );
	// The last run's output, to see what ran and whether it finished.
	$run = sprintf( 'echo "start $(date -u +%%FT%%TZ)"; %1$s cron event run --due-now; echo "exit $? $(date -u +%%FT%%TZ)"; %1$s option delete %2$s >/dev/null', $cli, LOCK );
	exec( 'setsid bash -c ' . escapeshellarg( $run ) . ' </dev/null >' . escapeshellarg( "$dir/cron-runner.log" ) . ' 2>&1 &' );
	status_header( 202 );
	exit( "started\n" );
}

// At load, before the remaining plugins and the theme: the request needs neither.
handle();
