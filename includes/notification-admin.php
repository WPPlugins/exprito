<?php
namespace Exprito;

defined( 'ABSPATH' ) || exit;

function parse_notification_days( string $value ): ?array {
	$parts = preg_split( '/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY );
	$days  = array();
	foreach ( $parts as $part ) {
		if ( ! ctype_digit( $part ) || (int) $part < 1 || (int) $part > intdiv( PHP_INT_MAX, DAY_IN_SECONDS ) ) {
			return null;
		}
		$days[] = (int) $part;
	}
	$days = array_values( array_unique( $days ) );
	rsort( $days );
	return $days;
}

function save_notifications(): void {
	require_admin_post();
	check_admin_referer( 'exprito_notifications', '_exprito_notifications_nonce' );
	$settings = notification_settings();
	$intent   = isset( $_POST['exprito_intent'] ) ? sanitize_key( wp_unslash( $_POST['exprito_intent'] ) ) : 'save';

	if ( in_array( $intent, array( 'email', 'webhook' ), true ) ) {
		test_notification( $intent, $settings );
		wp_safe_redirect( page_url() . '#exprito-notifications', 303 );
		exit;
	}

	$settings['email']       = ! empty( $_POST['exprito_email_on'] );
	$settings['admin_email'] = ! empty( $_POST['exprito_admin_email'] );
	$settings['webhook']     = ! empty( $_POST['exprito_webhook_on'] );
	$settings['webhook_url'] = isset( $_POST['exprito_webhook_url'] ) && is_string( $_POST['exprito_webhook_url'] ) ? esc_url_raw( wp_unslash( $_POST['exprito_webhook_url'] ), array( 'https' ) ) : '';
	$ids                     = isset( $_POST['exprito_users'] ) && is_array( $_POST['exprito_users'] ) ? array_map( 'absint', wp_unslash( $_POST['exprito_users'] ) ) : array();
	$settings['user_ids']    = array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 && is_user_member_of_blog( $id ) ) ) );

	$raw_addresses = isset( $_POST['exprito_addresses'] ) ? sanitize_textarea_field( wp_unslash( $_POST['exprito_addresses'] ) ) : '';
	$addresses     = preg_split( '/[\s,;]+/', $raw_addresses, -1, PREG_SPLIT_NO_EMPTY );
	foreach ( $addresses as $address ) {
		if ( ! is_email( $address ) ) {
			wp_die( esc_html__( 'Enter valid email addresses, separated by commas or new lines.', 'exprito' ), '', array( 'response' => 400, 'back_link' => true ) );
		}
	}
	$settings['addresses'] = array_values( array_unique( array_map( 'sanitize_email', $addresses ) ) );

	$domain                  = isset( $_POST['exprito_domain_days'] ) ? sanitize_text_field( wp_unslash( $_POST['exprito_domain_days'] ) ) : '';
	$tls                     = isset( $_POST['exprito_tls_days'] ) ? sanitize_text_field( wp_unslash( $_POST['exprito_tls_days'] ) ) : '';
	$settings['domain_days'] = parse_notification_days( $domain );
	$settings['tls_days']    = parse_notification_days( $tls );
	if ( null === $settings['domain_days'] || null === $settings['tls_days'] ) {
		wp_die( esc_html__( 'Enter positive whole numbers for notification days.', 'exprito' ), '', array( 'response' => 400, 'back_link' => true ) );
	}
	if ( $settings['email'] && ! notification_emails( $settings ) ) {
		wp_die( esc_html__( 'Choose at least one email recipient.', 'exprito' ), '', array( 'response' => 400, 'back_link' => true ) );
	}
	if ( ( ! empty( $_POST['exprito_webhook_url'] ) || $settings['webhook'] ) && ! public_webhook_url( $settings['webhook_url'], $settings['webhook'] ) ) {
		wp_die( esc_html__( 'Enter a public HTTPS webhook URL.', 'exprito' ), '', array( 'response' => 400, 'back_link' => true ) );
	}

	update_option( NOTIFICATION_SETTINGS, $settings, false );
	if ( notification_settings() !== $settings ) {
		wp_die( esc_html__( 'Notification settings could not be saved. Try again shortly.', 'exprito' ), '', array( 'response' => 500, 'back_link' => true ) );
	}
	$url = add_query_arg( 'exprito_saved', wp_create_nonce( 'exprito_notifications_saved' ), page_url() );
	wp_safe_redirect( $url . '#exprito-notifications', 303 );
	exit;
}

function test_notification( string $channel, array $settings ): void {
	$addresses = 'email' === $channel ? notification_emails( $settings ) : array_filter( array( $settings['webhook_url'] ) );
	$summary   = array( 'ok' => false, 'code' => 0, 'test' => true, 'sent' => 0, 'total' => count( $addresses ) );
	$payload   = array( 'event_id' => wp_generate_uuid4(), 'event' => 'notification.test' );
	foreach ( $addresses as $address ) {
		$outcome         = send_notification( $channel, $address, $payload );
		$summary['code'] = $outcome['code'];
		$summary['sent'] += (int) $outcome['ok'];
	}
	$summary['ok'] = $summary['total'] > 0 && $summary['sent'] === $summary['total'];
	store_notification_history( $channel, $summary );
}

function search_notification_users(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( null, 403 );
	}
	check_ajax_referer( 'exprito_notification_users', 'nonce' );
	$query = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
	if ( strlen( $query ) < 2 ) {
		wp_send_json_success( array() );
	}

	$users = get_users(
		array(
			'search'         => '*' . $query . '*',
			'search_columns' => array( 'display_name', 'user_login', 'user_email' ),
			'orderby'        => 'display_name',
			'number'         => 15,
			'blog_id'        => get_current_blog_id(),
			'fields'         => array( 'ID', 'display_name', 'user_login' ),
		)
	);
	wp_send_json_success(
		array_map(
			static fn( object $user ): array => array(
				'id'    => (int) $user->ID,
				'label' => $user->display_name . ' (' . $user->user_login . ')',
			),
			$users
		)
	);
}

function notification_outcome_label( string $channel, array $summary ): string {
	if ( ! empty( $summary['test'] ) && 0 === $summary['total'] ) {
		return __( 'Save a recipient or webhook URL before testing.', 'exprito' );
	}
	if ( 'webhook' === $channel && $summary['code'] ) {
		/* translators: %s: HTTP status code. */
		$label = $summary['ok'] ? __( 'Accepted · HTTP %s', 'exprito' ) : __( 'Failed · HTTP %s', 'exprito' );
		return sprintf( $label, $summary['code'] ) . ( ! empty( $summary['retry'] ) ? ' ' . __( 'Retry scheduled.', 'exprito' ) : '' );
	}
	if ( 'email' === $channel && ! empty( $summary['test'] ) ) {
		return sprintf(
			/* translators: 1: Accepted messages. 2: Messages attempted. */
			__( 'WordPress accepted %1$s of %2$s test messages.', 'exprito' ),
			number_format_i18n( $summary['sent'] ),
			number_format_i18n( $summary['total'] )
		);
	}
	if ( $summary['ok'] ) {
		return __( 'WordPress accepted the message.', 'exprito' );
	}
	return ! empty( $summary['retry'] ) ? __( 'Failed. A retry is scheduled.', 'exprito' ) : __( 'Delivery failed.', 'exprito' );
}

function render_notification_history( string $channel, array $history, array $queue ): void {
	$counts = array( 'pending' => 0, 'failed' => 0 );
	foreach ( $queue as $entry ) {
		foreach ( $entry['deliveries'] as $key => $delivery ) {
			if ( str_starts_with( $key, $channel . ':' ) && isset( $counts[ $delivery['status'] ] ) ) {
				++$counts[ $delivery['status'] ];
			}
		}
	}
	?>
	<dl class="exprito-channel-history">
		<?php foreach ( array( 'test' => __( 'Last test', 'exprito' ), 'alert' => __( 'Last alert attempt', 'exprito' ) ) as $key => $label ) : ?>
			<dt><?php echo esc_html( $label ); ?></dt>
			<dd>
				<?php if ( isset( $history[ $key ] ) ) : ?>
					<?php echo esc_html( pretty_date( $history[ $key ]['time'], true ) ); ?>
					· <?php echo esc_html( notification_outcome_label( $channel, $history[ $key ] ) ); ?>
				<?php else : ?>
					<?php esc_html_e( 'No activity yet', 'exprito' ); ?>
				<?php endif; ?>
			</dd>
		<?php endforeach; ?>
		<?php if ( $counts['pending'] || $counts['failed'] ) : ?>
			<dt><?php esc_html_e( 'Delivery queue', 'exprito' ); ?></dt>
			<dd>
				<?php
				/* translators: 1: Delivery attempts pending. 2: Permanently failed deliveries. */
				echo esc_html( sprintf( __( '%1$s pending · %2$s failed', 'exprito' ), number_format_i18n( $counts['pending'] ), number_format_i18n( $counts['failed'] ) ) );
				?>
			</dd>
		<?php endif; ?>
	</dl>
	<?php
}

function render_email_recipients( array $settings ): void {
	?>
	<div class="exprito-recipients" data-endpoint="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'exprito_notification_users' ) ); ?>">
		<label class="exprito-field-label" for="exprito-user-query"><?php esc_html_e( 'WordPress users', 'exprito' ); ?></label>
		<input type="search" id="exprito-user-query" autocomplete="off" placeholder="<?php esc_attr_e( 'Search by name or email', 'exprito' ); ?>">
		<ul class="exprito-user-results"></ul>
		<p class="screen-reader-text exprito-user-status" aria-live="polite"></p>
		<ul class="exprito-user-selected">
			<?php foreach ( $settings['user_ids'] as $id ) : ?>
				<?php
				$user = get_userdata( $id );
				if ( ! $user || ! is_user_member_of_blog( $id ) ) {
					continue;
				}
				?>
				<li>
					<input type="hidden" name="exprito_users[]" value="<?php echo esc_attr( $id ); ?>">
					<span><?php echo esc_html( $user->display_name . ' (' . $user->user_login . ')' ); ?></span>
					<button type="button" class="button-link exprito-remove-user"><?php esc_html_e( 'Remove', 'exprito' ); ?></button>
				</li>
			<?php endforeach; ?>
		</ul>
	</div>
	<?php
}

function render_notification_channel_summary( string $name, string $icon, bool $enabled ): void {
	?>
	<summary class="exprito-channel-summary">
		<span class="exprito-card-title">
			<span class="exprito-icon exprito-glyph <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
			<span class="exprito-channel-name"><?php echo esc_html( $name ); ?></span>
		</span>
		<span class="exprito-channel-tail">
			<span class="exprito-channel-status<?php echo $enabled ? ' exprito-channel-status--on' : ''; ?>">
				<?php echo $enabled ? esc_html__( 'On', 'exprito' ) : esc_html__( 'Off', 'exprito' ); ?>
			</span>
			<span class="exprito-chevron exprito-glyph exprito-down-glyph" aria-hidden="true"></span>
		</span>
	</summary>
	<?php
}

function render_notifications( string $schedule ): void {
	$settings  = notification_settings();
	$history   = get_option( NOTIFICATION_HISTORY, array() );
	$queue     = get_option( NOTIFICATION_QUEUE, array() );
	$saved     = isset( $_GET['exprito_saved'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['exprito_saved'] ) ), 'exprito_notifications_saved' );
	?>
	<section id="exprito-notifications" class="exprito-card exprito-notifications" aria-labelledby="exprito-notifications-title">
		<header class="exprito-notification-heading">
			<div class="exprito-card-title">
				<span class="exprito-icon exprito-glyph exprito-bell-glyph" aria-hidden="true"></span>
				<div>
					<h2 id="exprito-notifications-title"><?php esc_html_e( 'Notifications', 'exprito' ); ?></h2>
					<p class="exprito-attempt"><?php esc_html_e( 'Automatic checks send alerts before expiry and when it occurs.', 'exprito' ); ?></p>
				</div>
			</div>
			<?php if ( $saved ) : ?>
				<p class="exprito-saved" role="status"><span class="exprito-glyph exprito-tick-glyph" aria-hidden="true"></span><?php esc_html_e( 'Settings saved', 'exprito' ); ?></p>
			<?php endif; ?>
		</header>
		<?php if ( $settings['email'] || $settings['webhook'] ) : ?>
			<p id="exprito-alerts-paused" class="exprito-warning"<?php echo 'off' === $schedule ? '' : ' hidden'; ?>>
				<?php esc_html_e( 'Alerts are paused while Auto-check is off.', 'exprito' ); ?>
				<a href="#exprito-schedule"><?php esc_html_e( 'Set an interval', 'exprito' ); ?></a>
			</p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="exprito_notifications">
			<?php wp_nonce_field( 'exprito_notifications', '_exprito_notifications_nonce' ); ?>
			<div class="exprito-notification-grid">
				<details class="exprito-channel" <?php echo ( $settings['email'] || ! empty( $history['email'] ) ) ? 'open' : ''; ?>>
					<?php render_notification_channel_summary( __( 'Email', 'exprito' ), 'exprito-mail-glyph', $settings['email'] ); ?>
					<div class="exprito-channel-body">
						<label class="exprito-check-option"><input type="checkbox" name="exprito_email_on" value="1" <?php checked( $settings['email'] ); ?>> <?php esc_html_e( 'Enable email alerts', 'exprito' ); ?></label>
						<label class="exprito-check-option"><input type="checkbox" name="exprito_admin_email" value="1" <?php checked( $settings['admin_email'] ); ?>>
							<?php
							/* translators: %s: Site administration email. */
							echo esc_html( sprintf( __( 'Site admin email (%s)', 'exprito' ), get_option( 'admin_email' ) ) );
							?>
						</label>
						<?php render_email_recipients( $settings ); ?>
						<label class="exprito-field-label" for="exprito-addresses"><?php esc_html_e( 'Additional email addresses', 'exprito' ); ?></label>
						<textarea id="exprito-addresses" name="exprito_addresses" rows="2" placeholder="name@example.com"><?php echo esc_textarea( implode( "
", $settings['addresses'] ) ); ?></textarea>
						<div class="exprito-channel-footer">
							<button type="submit" class="button" name="exprito_intent" value="email" formnovalidate><?php esc_html_e( 'Test saved email settings', 'exprito' ); ?></button>
							<?php render_notification_history( 'email', $history['email'] ?? array(), $queue ); ?>
						</div>
					</div>
				</details>
				<details class="exprito-channel" <?php echo ( $settings['webhook'] || ! empty( $history['webhook'] ) ) ? 'open' : ''; ?>>
					<?php render_notification_channel_summary( __( 'Webhook', 'exprito' ), 'exprito-webhook-glyph', $settings['webhook'] ); ?>
					<div class="exprito-channel-body">
						<label class="exprito-check-option"><input type="checkbox" name="exprito_webhook_on" value="1" <?php checked( $settings['webhook'] ); ?>> <?php esc_html_e( 'Enable webhook alerts', 'exprito' ); ?></label>
						<label class="exprito-field-label" for="exprito-webhook-url"><?php esc_html_e( 'HTTPS webhook URL', 'exprito' ); ?></label>
						<input type="url" id="exprito-webhook-url" name="exprito_webhook_url" autocomplete="off" value="<?php echo esc_attr( $settings['webhook_url'] ); ?>" placeholder="https://">
						<div class="exprito-channel-footer">
							<button type="submit" class="button" name="exprito_intent" value="webhook" formnovalidate><?php esc_html_e( 'Test saved webhook', 'exprito' ); ?></button>
							<?php render_notification_history( 'webhook', $history['webhook'] ?? array(), $queue ); ?>
						</div>
					</div>
				</details>
			</div>

			<div class="exprito-timing">
				<div class="exprito-timing-copy">
					<h3><?php esc_html_e( 'Alert timing', 'exprito' ); ?></h3>
					<p id="exprito-timing-help"><?php esc_html_e( 'Days before expiry, separated by commas. An empty field sends alerts only at expiry.', 'exprito' ); ?></p>
				</div>
				<div class="exprito-alert-days">
					<div>
						<label class="exprito-field-label" for="exprito-domain-days"><?php esc_html_e( 'Domain days before expiry', 'exprito' ); ?></label>
						<input type="text" id="exprito-domain-days" name="exprito_domain_days" aria-describedby="exprito-timing-help" value="<?php echo esc_attr( implode( ', ', $settings['domain_days'] ) ); ?>">
					</div>
					<div>
						<label class="exprito-field-label" for="exprito-tls-days"><?php esc_html_e( 'SSL days before expiry', 'exprito' ); ?></label>
						<input type="text" id="exprito-tls-days" name="exprito_tls_days" aria-describedby="exprito-timing-help" value="<?php echo esc_attr( implode( ', ', $settings['tls_days'] ) ); ?>">
					</div>
				</div>
			</div>
			<div class="exprito-notification-actions">
				<button type="submit" class="button button-primary" name="exprito_intent" value="save"><?php esc_html_e( 'Save notifications', 'exprito' ); ?></button>
			</div>
		</form>
	</section>
	<?php
}
