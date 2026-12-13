<?php
namespace Exprito;

defined( 'ABSPATH' ) || exit;

const NOTIFICATION_SETTINGS = 'exprito_notifications';
const NOTIFICATION_QUEUE = 'exprito_notification_queue';
const NOTIFICATION_HISTORY = 'exprito_notification_history';
const NOTIFICATION_HOOK = 'exprito_dispatch_notifications';

function notification_settings(): array {
	return get_option( NOTIFICATION_SETTINGS, array() ) + array(
		'email'       => false,
		'admin_email' => true,
		'user_ids'    => array(),
		'addresses'   => array(),
		'webhook'     => false,
		'webhook_url' => '',
		'domain_days' => array( 30, 7, 1 ),
		'tls_days'    => array( 14, 7, 1 ),
	);
}

function notification_emails( array $settings ): array {
	$addresses = $settings['addresses'];
	if ( $settings['admin_email'] ) {
		$addresses[] = get_option( 'admin_email' );
	}
	foreach ( $settings['user_ids'] as $id ) {
		$user = get_userdata( $id );
		if ( $user && is_user_member_of_blog( $id ) ) {
			$addresses[] = $user->user_email;
		}
	}

	$unique = array();
	foreach ( $addresses as $address ) {
		if ( is_email( $address ) ) {
			$unique[ strtolower( $address ) ] = $address;
		}
	}
	return array_values( $unique );
}

function notification_targets( array $settings ): array {
	$targets = array();
	if ( $settings['email'] ) {
		foreach ( notification_emails( $settings ) as $address ) {
			$targets[ 'email:' . hash( 'sha256', strtolower( $address ) ) ] = array( 'email', $address );
		}
	}
	if ( $settings['webhook'] && $settings['webhook_url'] ) {
		$targets[ 'webhook:' . hash( 'sha256', $settings['webhook_url'] ) ] = array( 'webhook', $settings['webhook_url'] );
	}
	return $targets;
}

function public_webhook_url( string $url, bool $resolve = true ): bool {
	$parts = wp_parse_url( $url );
	$host  = strtolower( $parts['host'] ?? '' );

	if ( 'https' !== ( $parts['scheme'] ?? '' ) || ! str_contains( $host, '.' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) || 443 !== ( $parts['port'] ?? 443 ) ) {
		return false;
	}

	if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
		return (bool) filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE );
	}
	if ( ! filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) ) {
		return false;
	}
	if ( ! $resolve ) {
		return true;
	}

	$addresses = array();
	if ( function_exists( 'dns_get_record' ) ) {
		foreach ( (array) @dns_get_record( $host, DNS_A | DNS_AAAA ) as $record ) {
			$address = $record['ip'] ?? $record['ipv6'] ?? '';
			if ( '' !== $address ) {
				$addresses[] = $address;
			}
		}
	}
	if ( ! $addresses && function_exists( 'gethostbynamel' ) ) {
		$addresses = (array) gethostbynamel( $host );
	}
	foreach ( $addresses as $address ) {
		if ( ! filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE ) ) {
			return false;
		}
	}
	return (bool) $addresses;
}

function notification_threshold( int $expires, array $thresholds, int $now ): ?int {
	$seconds = $expires - $now;
	if ( $seconds <= 0 ) {
		return 0;
	}

	$eligible = array_filter( $thresholds, static fn( int $days ): bool => $seconds <= $days * DAY_IN_SECONDS );
	return $eligible ? min( $eligible ) : null;
}

function notification_payload( string $kind, array $result, int $threshold ): array {
	$expires = (int) $result['expires'];
	return array(
		'event_id'            => hash( 'sha256', home_url() . '|' . $kind . '|' . $result['name'] . '|' . $expires . '|' . $threshold ),
		'event'               => 0 === $threshold ? 'expiration.expired' : 'expiration.upcoming',
		'kind'                => 'tls' === $kind ? 'ssl' : 'domain',
		'hostname'            => $result['name'],
		'expires_at'          => gmdate( DATE_ATOM, $expires ),
		'days_left'           => max( 0, (int) ceil( ( $expires - time() ) / DAY_IN_SECONDS ) ),
		'threshold_days'      => $threshold,
	);
}

function queue_expiration_notifications( array $results ): void {
	$settings = notification_settings();
	$targets  = notification_targets( $settings );
	if ( ! $targets ) {
		return;
	}

	$queue = get_option( NOTIFICATION_QUEUE, array() );
	$now   = time();
	foreach ( $results as $kind => $result ) {
		if ( is_wp_error( $result ) || ! is_int( $result['expires'] ?? null ) || empty( $result['name'] ) ) {
			continue;
		}

		$key       = $result['name'] . '|' . $result['expires'];
		$entry     = ( $queue[ $kind ]['key'] ?? '' ) === $key ? $queue[ $kind ] : array( 'key' => $key, 'deliveries' => array() );
		$threshold = notification_threshold( $result['expires'], $settings[ $kind . '_days' ], $now );
		if ( null !== $threshold ) {
			$payload = notification_payload( $kind, $result, $threshold );
			foreach ( array_keys( $targets ) as $target ) {
				$previous = $entry['deliveries'][ $target ] ?? array();
				if ( $threshold < ( $previous['payload']['threshold_days'] ?? PHP_INT_MAX ) || 'cancelled' === ( $previous['status'] ?? '' ) ) {
					$entry['deliveries'][ $target ] = array(
						'payload'  => $payload,
						'status'   => 'pending',
						'attempts' => 0,
						'next'     => $now,
					);
				}
			}
		}
		$queue[ $kind ] = $entry;
	}

	update_option( NOTIFICATION_QUEUE, $queue, false );
	schedule_notification_dispatch( $queue );
}

function schedule_notification_dispatch( array $queue, int $delay = 1 ): void {
	$times = array();
	foreach ( $queue as $entry ) {
		foreach ( $entry['deliveries'] as $delivery ) {
			if ( 'pending' === $delivery['status'] ) {
				$times[] = $delivery['next'];
			}
		}
	}
	if ( ! $times || 'off' === auto_check_interval() ) {
		return;
	}

	$when = max( time() + $delay, min( $times ) );
	$next = wp_next_scheduled( NOTIFICATION_HOOK );
	if ( $next && $next <= $when ) {
		return;
	}
	if ( $next ) {
		wp_unschedule_event( $next, NOTIFICATION_HOOK );
	}
	if ( ! wp_schedule_single_event( $when, NOTIFICATION_HOOK ) && $next ) {
		wp_schedule_single_event( $next, NOTIFICATION_HOOK );
	}
}

function send_notification( string $channel, string $address, array $payload ): array {
	if ( 'webhook' === $channel ) {
		if ( ! public_webhook_url( $address ) ) {
			return array( 'ok' => false, 'code' => 0 );
		}
		$response = wp_safe_remote_post(
			$address,
			array(
				'headers'             => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'                => wp_json_encode( $payload ),
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 1024,
			)
		);
		$code = (int) wp_remote_retrieve_response_code( $response );
		return array( 'ok' => $code >= 200 && $code < 300, 'code' => $code );
	}

	if ( 'notification.test' === $payload['event'] ) {
		$subject = __( '[Exprito] Test notification', 'exprito' );
		$message = __( 'Exprito sent a test using your WordPress mail configuration.', 'exprito' );
	} else {
		$type = 'ssl' === $payload['kind'] ? __( 'SSL certificate', 'exprito' ) : __( 'Domain', 'exprito' );
		/* translators: 1: Domain or SSL certificate. 2: Hostname. */
		$subject = sprintf( __( '[Exprito] %1$s expiry: %2$s', 'exprito' ), $type, $payload['hostname'] );
		$expires = strtotime( $payload['expires_at'] );
		/* translators: 1: Domain or SSL certificate. 2: Hostname. 3: Remaining time. 4: Expiration date. 5: Exprito settings URL. */
		$message = sprintf( __( "%1\$s: %2\$s\nStatus: %3\$s\nExpiration: %4\$s\n\n%5\$s", 'exprito' ), $type, $payload['hostname'], remaining_label( $expires ), pretty_date( $expires, true ), page_url() );
	}

	return array( 'ok' => wp_mail( $address, $subject, $message ), 'code' => 0 );
}

function store_notification_history( string $channel, array $summary ): void {
	$history             = get_option( NOTIFICATION_HISTORY, array() );
	$kind                = $summary['test'] ? 'test' : 'alert';
	$history[ $channel ][ $kind ] = $summary + array( 'time' => time() );
	update_option( NOTIFICATION_HISTORY, $history, false );
}

function dispatch_notifications(): void {
	if ( 'off' === auto_check_interval() ) {
		return;
	}
	if ( ! acquire_check_lock() ) {
		schedule_notification_dispatch( get_option( NOTIFICATION_QUEUE, array() ), MINUTE_IN_SECONDS );
		return;
	}

	try {
		dispatch_pending_notifications();
	} finally {
		\WP_Upgrader::release_lock( CHECK_LOCK );
	}
}

function dispatch_pending_notifications(): void {
	$queue   = get_option( NOTIFICATION_QUEUE, array() );
	$settings = notification_settings();
	$targets  = notification_targets( $settings );
	$site     = site_target();
	$budget  = 5;
	foreach ( $queue as $kind => &$entry ) {
		$result = get_result( $kind, $site )['data'] ?? array();
		if ( $entry['key'] !== ( $result['name'] ?? '' ) . '|' . ( $result['expires'] ?? '' ) ) {
			unset( $queue[ $kind ] );
			continue;
		}

		foreach ( $entry['deliveries'] as $key => &$delivery ) {
			if ( 'pending' !== $delivery['status'] || $delivery['next'] > time() ) {
				continue;
			}
			$threshold = notification_threshold( $result['expires'], $settings[ $kind . '_days' ], time() );
			if ( ! isset( $targets[ $key ] ) || $threshold !== $delivery['payload']['threshold_days'] ) {
				// A new automatic check will queue the current threshold once it verifies the date.
				$delivery['status'] = 'cancelled';
				continue;
			}
			if ( 0 === $budget ) {
				break 2;
			}
			--$budget;

			list( $channel, $address ) = $targets[ $key ];
			++$delivery['attempts'];
			$delivery['status'] = $delivery['attempts'] >= 3 ? 'failed' : 'pending';
			$delivery['next']   = time() + ( 1 === $delivery['attempts'] ? 15 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS );
			// Save the attempt before delivery so an interrupted request respects the retry limit.
			update_option( NOTIFICATION_QUEUE, $queue, false );

			$outcome = send_notification( $channel, $address, $delivery['payload'] );
			if ( $outcome['ok'] ) {
				$delivery['status'] = 'sent';
			}
			store_notification_history( $channel, $outcome + array( 'test' => false, 'retry' => 'pending' === $delivery['status'] ) );
			update_option( NOTIFICATION_QUEUE, $queue, false );
		}
		unset( $delivery );
	}
	unset( $entry, $delivery );

	update_option( NOTIFICATION_QUEUE, $queue, false );
	schedule_notification_dispatch( $queue );
}
