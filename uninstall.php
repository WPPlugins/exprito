<?php
namespace Exprito;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

function delete_site_data(): void {
	wp_unschedule_hook( 'exprito_auto_check' );
	wp_unschedule_hook( 'exprito_dispatch_notifications' );
	delete_option( 'exprito_notifications' );
	delete_option( 'exprito_notification_queue' );
	delete_option( 'exprito_notification_history' );
	delete_option( 'exprito_auto_check_interval' );
	delete_option( 'exprito_monitor_check.lock' );
	delete_option( 'exprito_monitor_schedule.lock' );
	delete_option( 'exprito_domain_result' );
	delete_option( 'exprito_tls_result' );
	delete_option( 'exprito_toolbar' );
	delete_option( 'exprito_toolbar_domain' );
	delete_option( 'exprito_toolbar_tls' );
	delete_transient( 'exprito_rdap_services' );
}

function uninstall(): void {
	if ( ! is_multisite() ) {
		delete_site_data();
		return;
	}

	$offset         = 0;
	$sites_per_page = 100;
	do {
		$sites = get_sites(
			array(
				'fields'     => 'ids',
				'number'     => $sites_per_page,
				'offset'     => $offset,
			)
		);
		foreach ( $sites as $site_id ) {
			switch_to_blog( (int) $site_id );
			delete_site_data();
			restore_current_blog();
		}
		$offset += count( $sites );
	} while ( $sites_per_page === count( $sites ) );
}

uninstall();
