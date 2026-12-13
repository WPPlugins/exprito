<?php
namespace Exprito;

defined( 'ABSPATH' ) || exit;

const AUTO_CHECK_HOOK = 'exprito_auto_check';
const AUTO_CHECK_OPTION = 'exprito_auto_check_interval';
const CHECK_LOCK = 'exprito_monitor_check';
const SCHEDULE_LOCK = 'exprito_monitor_schedule';

function get_result( string $kind, array $target ): array {
	$record   = get_option( 'exprito_' . $kind . '_result', array() );
	$identity = 'domain' === $kind ? $target['host'] : $target;
	return ( $record['target'] ?? null ) === $identity ? $record : array();
}

function save_result( string $kind, array $target, array|\WP_Error $result, int $attempt ): void {
	$record            = get_result( $kind, $target );
	$record['target']  = 'domain' === $kind ? $target['host'] : $target;
	$record['attempt'] = $attempt;
	$record['error']   = '';
	if ( is_wp_error( $result ) ) {
		$record['error'] = $result->get_error_message();
	} else {
		$record['success'] = time();
		$record['data']    = $result;
	}

	update_option( 'exprito_' . $kind . '_result', $record, false );
}

function acquire_check_lock(): bool {
	// Share WordPress's database-backed locking between admin-post and cron requests.
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	return \WP_Upgrader::create_lock( CHECK_LOCK, 5 * MINUTE_IN_SECONDS );
}

function run_checks( bool $notify = false ): bool {
	if ( ! acquire_check_lock() ) {
		return false;
	}

	try {
		$target  = site_target();
		$attempt = time();
		$domain  = check_domain( $target['host'] );
		save_result( 'domain', $target, $domain, $attempt );
		$tls = check_certificate( $target );
		save_result( 'tls', $target, $tls, $attempt );

		if ( $notify && 'off' !== auto_check_interval() ) {
			queue_expiration_notifications( array( 'domain' => $domain, 'tls' => $tls ) );
		}
	} finally {
		\WP_Upgrader::release_lock( CHECK_LOCK );
	}

	return true;
}

function auto_check_intervals(): array {
	return array(
		'exprito_six_hours' => array(
			'interval' => 6 * HOUR_IN_SECONDS,
			'display'  => __( 'Every 6 hours', 'exprito' ),
		),
		'twicedaily'       => array(
			'interval' => 12 * HOUR_IN_SECONDS,
			'display'  => __( 'Every 12 hours', 'exprito' ),
		),
		'daily'            => array(
			'interval' => DAY_IN_SECONDS,
			'display'  => __( 'Daily', 'exprito' ),
		),
	);
}

function register_cron_intervals( array $schedules ): array {
	$schedules['exprito_six_hours'] = auto_check_intervals()['exprito_six_hours'];
	return $schedules;
}

function auto_check_interval(): string {
	$schedule = get_option( AUTO_CHECK_OPTION, 'off' );
	return is_string( $schedule ) && isset( auto_check_intervals()[ $schedule ] ) ? $schedule : 'off';
}

function schedule_auto_check( string $schedule ): bool {
	if ( wp_next_scheduled( AUTO_CHECK_HOOK, array( $schedule ) ) ) {
		return true;
	}

	$when = time() + auto_check_intervals()[ $schedule ]['interval'];
	return true === wp_schedule_event( $when, $schedule, AUTO_CHECK_HOOK, array( $schedule ), true );
}

function set_auto_check_interval( string $schedule ): bool {
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	if ( ! \WP_Upgrader::create_lock( SCHEDULE_LOCK, MINUTE_IN_SECONDS ) ) {
		return false;
	}

	try {
		// Keep the previous preference and event if setting up the new event fails.
		if ( 'off' !== $schedule && ! schedule_auto_check( $schedule ) ) {
			return false;
		}

		update_option( AUTO_CHECK_OPTION, $schedule, false );
		if ( auto_check_interval() !== $schedule ) {
			wp_clear_scheduled_hook( AUTO_CHECK_HOOK, array( $schedule ) );
			return false;
		}

		if ( 'off' === $schedule ) {
			wp_unschedule_hook( NOTIFICATION_HOOK );
		}

		foreach ( array_keys( auto_check_intervals() ) as $name ) {
			if ( $name !== $schedule ) {
				wp_clear_scheduled_hook( AUTO_CHECK_HOOK, array( $name ) );
			}
		}

		return true;
	} finally {
		\WP_Upgrader::release_lock( SCHEDULE_LOCK );
	}
}

function run_scheduled_check( string $schedule ): void {
	if ( auto_check_interval() !== $schedule ) {
		// A stale event must not make an outbound request.
		wp_clear_scheduled_hook( AUTO_CHECK_HOOK, array( $schedule ) );
		return;
	}

	run_checks( true );
}

function update_site_schedule( bool $active ): void {
	$schedule = auto_check_interval();
	if ( $active && 'off' !== $schedule ) {
		schedule_auto_check( $schedule );
	} elseif ( ! $active ) {
		wp_unschedule_hook( AUTO_CHECK_HOOK );
		wp_unschedule_hook( NOTIFICATION_HOOK );
	}
}

function update_plugin_schedules( bool $network_wide, bool $active ): void {
	if ( ! is_multisite() || ! $network_wide ) {
		update_site_schedule( $active );
		return;
	}

	// Each opted-in site already has its own settings and WordPress cron queue.
	$page_size = 100;
	$offset    = 0;
	do {
		$sites = get_sites(
			array(
				'network_id' => get_current_network_id(),
				'fields'     => 'ids',
				'number'     => $page_size,
				'offset'     => $offset,
			)
		);
		foreach ( $sites as $site_id ) {
			switch_to_blog( (int) $site_id );
			update_site_schedule( $active );
			restore_current_blog();
		}
		$offset += count( $sites );
	} while ( $page_size === count( $sites ) );
}

function activate_schedules( bool $network_wide ): void {
	update_plugin_schedules( $network_wide, true );
}

function deactivate_schedules( bool $network_wide ): void {
	update_plugin_schedules( $network_wide, false );
}
