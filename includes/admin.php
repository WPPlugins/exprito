<?php
namespace Exprito;

defined( 'ABSPATH' ) || exit;

function register_admin_page(): void {
	$hook = add_menu_page( 'Exprito', 'Exprito', 'manage_options', 'exprito', __NAMESPACE__ . '\render_page', 'dashicons-clock' );
	add_action(
		'load-' . $hook,
		static function (): void {
			add_action(
				'admin_enqueue_scripts',
				static function (): void {
					$plugin = dirname( __DIR__ ) . '/exprito.php';
					wp_enqueue_style( 'exprito-admin', plugins_url( 'assets/admin.css', $plugin ), array(), VERSION );
					wp_enqueue_script( 'exprito-notifications', plugins_url( 'assets/notifications.js', $plugin ), array( 'wp-i18n' ), VERSION, true );
					wp_set_script_translations( 'exprito-notifications', 'exprito' );
					wp_enqueue_script( 'exprito-schedule', plugins_url( 'assets/schedule.js', $plugin ), array( 'wp-i18n' ), VERSION, true );
					wp_set_script_translations( 'exprito-schedule', 'exprito' );
				}
			);
		}
	);
}

function page_url(): string {
	return admin_url( 'admin.php?page=exprito' );
}

function require_admin_post(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to manage Exprito.', 'exprito' ), '', array( 'response' => 403 ) );
	}

	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
	if ( 'POST' !== $method ) {
		wp_die( esc_html__( 'This action requires a POST request.', 'exprito' ), '', array( 'response' => 405 ) );
	}
}

function run_manual_check(): void {
	require_admin_post();
	check_admin_referer( 'exprito_check', '_exprito_check_nonce' );

	if ( ! run_checks() ) {
		wp_die( esc_html__( 'A check is already running or could not start. Try again shortly.', 'exprito' ), '', array( 'response' => 409, 'back_link' => true ) );
	}

	wp_safe_redirect( page_url(), 303 );
	exit;
}

function save_auto_check(): void {
	require_admin_post();
	check_admin_referer( 'exprito_schedule', '_exprito_schedule_nonce' );
	$async    = isset( $_POST['exprito_async'] ) && '1' === $_POST['exprito_async'];
	$schedule = isset( $_POST['exprito_schedule'] ) ? sanitize_key( wp_unslash( $_POST['exprito_schedule'] ) ) : '';
	if ( 'off' !== $schedule && ! isset( auto_check_intervals()[ $schedule ] ) ) {
		if ( $async ) {
			wp_send_json_error( array( 'message' => __( 'Choose a valid check interval.', 'exprito' ) ), 400 );
		}
		wp_die( esc_html__( 'Choose a valid check interval.', 'exprito' ), '', array( 'response' => 400, 'back_link' => true ) );
	}

	if ( ! set_auto_check_interval( $schedule ) ) {
		if ( $async ) {
			wp_send_json_error( array( 'message' => __( 'The automatic check setting could not be saved. Try again shortly.', 'exprito' ) ), 500 );
		}
		wp_die( esc_html__( 'The automatic check setting could not be saved. Try again shortly.', 'exprito' ), '', array( 'response' => 500, 'back_link' => true ) );
	}

	if ( $async ) {
		wp_send_json_success( array( 'next_check' => next_check_message( $schedule ) ) );
	}

	wp_safe_redirect( page_url(), 303 );
	exit;
}

function toolbar_enabled( string $kind ): bool {
	$setting = get_option( 'exprito_toolbar_' . $kind, null );
	return null === $setting ? (bool) get_option( 'exprito_toolbar' ) : (bool) $setting;
}

function save_display_setting(): void {
	require_admin_post();
	$kind = isset( $_POST['exprito_kind'] ) ? sanitize_key( wp_unslash( $_POST['exprito_kind'] ) ) : '';
	if ( ! in_array( $kind, array( 'domain', 'tls' ), true ) ) {
		wp_die( esc_html__( 'Unknown toolbar item.', 'exprito' ), '', array( 'response' => 400 ) );
	}

	check_admin_referer( 'exprito_save_' . $kind, '_exprito_save_' . $kind . '_nonce' );
	$enabled = isset( $_POST['exprito_toolbar'] ) && '1' === $_POST['exprito_toolbar'];
	update_option( 'exprito_toolbar_' . $kind, $enabled ? '1' : '0', false );
	wp_safe_redirect( page_url(), 303 );
	exit;
}

function remaining_label( ?int $expires, bool $compact = false, ?int $now = null ): string {
	if ( null === $expires ) {
		return $compact ? '—' : __( 'Date unavailable', 'exprito' );
	}

	$seconds = $expires - ( $now ?? time() );
	if ( $seconds <= 0 ) {
		return $compact ? '!' : __( 'Expired', 'exprito' );
	}
	if ( $seconds >= DAY_IN_SECONDS ) {
		$days = intdiv( $seconds, DAY_IN_SECONDS );
		if ( $compact ) {
			/* translators: %s: Full days remaining. Keep the unit short in the toolbar. */
			return sprintf( _x( '%sd', 'compact days remaining', 'exprito' ), number_format_i18n( $days ) );
		}
		/* translators: %s: Number of full days until expiration. */
		return sprintf( _n( '%s day left', '%s days left', $days, 'exprito' ), number_format_i18n( $days ) );
	}
	if ( $seconds >= HOUR_IN_SECONDS ) {
		$hours = intdiv( $seconds, HOUR_IN_SECONDS );
		if ( $compact ) {
			/* translators: %s: Full hours remaining. Keep the unit short in the toolbar. */
			return sprintf( _x( '%sh', 'compact hours remaining', 'exprito' ), number_format_i18n( $hours ) );
		}
		/* translators: %s: Number of full hours until expiration. */
		return sprintf( _n( '%s hour left', '%s hours left', $hours, 'exprito' ), number_format_i18n( $hours ) );
	}
	if ( $seconds >= MINUTE_IN_SECONDS ) {
		$minutes = intdiv( $seconds, MINUTE_IN_SECONDS );
		if ( $compact ) {
			/* translators: %s: Full minutes remaining. Keep the unit short in the toolbar. */
			return sprintf( _x( '%sm', 'compact minutes remaining', 'exprito' ), number_format_i18n( $minutes ) );
		}
		/* translators: %s: Number of full minutes until expiration. */
		return sprintf( _n( '%s minute left', '%s minutes left', $minutes, 'exprito' ), number_format_i18n( $minutes ) );
	}
	if ( $compact ) {
		return _x( '<1m', 'compact less than one minute remaining', 'exprito' );
	}

	return __( 'Less than a minute left', 'exprito' );
}

function pretty_date( ?int $timestamp, bool $with_time = false ): string {
	if ( null === $timestamp ) {
		return __( 'Unavailable', 'exprito' );
	}
	$format = get_option( 'date_format' );
	if ( $with_time ) {
		$format .= ' ' . get_option( 'time_format' );
	}

	return wp_date( $format, $timestamp );
}

function render_row( string $label, string $value ): void {
	?>
	<div class="exprito-row">
		<dt><?php echo esc_html( $label ); ?></dt>
		<dd><?php echo esc_html( '' === $value ? __( 'Unavailable', 'exprito' ) : $value ); ?></dd>
	</div>
	<?php
}

function render_card( string $kind, string $title, array $target ): void {
	$record  = get_result( $kind, $target );
	$data    = $record['data'] ?? array();
	$expires = $data['expires'] ?? null;
	$tls     = 'tls' === $kind;
	$icon    = $tls ? 'exprito-shield-glyph' : 'exprito-globe-glyph';
	$urgent  = null !== $expires && ( $expires - time() ) <= 7 * DAY_IN_SECONDS;
	?>
	<section class="exprito-card exprito-monitor-card exprito-card--<?php echo esc_attr( $kind ); ?>" aria-labelledby="exprito-<?php echo esc_attr( $kind ); ?>-title">
		<div class="exprito-card-heading">
			<div class="exprito-card-title">
				<span class="exprito-icon exprito-glyph <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
				<h2 id="exprito-<?php echo esc_attr( $kind ); ?>-title"><?php echo esc_html( $title ); ?></h2>
			</div>
			<?php render_toolbar_switch( $kind, $title ); ?>
		</div>
		<div class="exprito-card-result<?php echo $urgent ? ' exprito-urgent' : ''; ?>">
			<p class="exprito-count"><?php echo esc_html( $record ? remaining_label( $expires ) : __( 'Not checked yet', 'exprito' ) ); ?></p>
			<?php if ( null !== $expires ) : ?>
				<p class="exprito-expiry">
					<?php
					/* translators: %s: Expiration date. */
					echo esc_html( sprintf( __( 'Expiration date: %s', 'exprito' ), pretty_date( $expires ) ) );
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php if ( ! empty( $record['error'] ) ) : ?>
			<p class="exprito-warning">
				<?php echo esc_html( $record['error'] ); ?>
				<?php if ( $data ) : ?>
					<?php esc_html_e( 'Showing the last successful result.', 'exprito' ); ?>
				<?php endif; ?>
			</p>
		<?php endif; ?>
		<dl class="exprito-data">
			<?php
			render_row( $tls ? __( 'Site hostname', 'exprito' ) : __( 'Domain', 'exprito' ), $data['name'] ?? $target['host'] );
			if ( $data ) {
				render_row( $tls ? __( 'Issuer', 'exprito' ) : __( 'Registrar', 'exprito' ), $tls ? ( $data['issuer'] ?? '' ) : ( $data['registrar'] ?? '' ) );
			}
			if ( $tls && isset( $data['starts'] ) ) {
				render_row( __( 'Valid from', 'exprito' ), pretty_date( $data['starts'] ) );
			}
			if ( ! $tls && isset( $data['created'] ) ) {
				render_row( __( 'Registered on', 'exprito' ), pretty_date( $data['created'] ) );
			}
			if ( $tls && $data ) {
				render_row( __( 'Certificate status', 'exprito' ), ! empty( $data['verified'] ) ? __( 'Certificate verified', 'exprito' ) : __( 'Certificate verification failed', 'exprito' ) );
			}
			if ( ! $tls && $data && null !== $expires ) {
				render_row( __( 'Date source', 'exprito' ), 'registrar' === ( $data['date_type'] ?? '' ) ? __( 'Registrar expiration', 'exprito' ) : __( 'Registry expiration', 'exprito' ) );
			}
			if ( ! empty( $record['error'] ) && isset( $record['success'] ) ) {
				render_row( __( 'Last successful check', 'exprito' ), pretty_date( $record['success'], true ) );
			}
			?>
		</dl>
	</section>
	<?php
}

function render_toolbar_switch( string $kind, string $label ): void {
	$enabled = toolbar_enabled( $kind );
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="exprito_save">
		<input type="hidden" name="exprito_kind" value="<?php echo esc_attr( $kind ); ?>">
		<input type="hidden" name="exprito_toolbar" value="<?php echo $enabled ? '0' : '1'; ?>">
		<?php wp_nonce_field( 'exprito_save_' . $kind, '_exprito_save_' . $kind . '_nonce' ); ?>
		<button type="submit" class="exprito-switch" role="switch" aria-checked="<?php echo $enabled ? 'true' : 'false'; ?>" aria-label="<?php
			/* translators: %s: Name of the card displayed in the toolbar. */
			echo esc_attr( sprintf( __( 'Show %s in the admin toolbar', 'exprito' ), $label ) );
		?>">
			<span class="exprito-switch-track" aria-hidden="true"><span></span></span>
			<span><?php esc_html_e( 'Show in toolbar', 'exprito' ); ?></span>
		</button>
	</form>
	<?php
}

function next_check_message( string $schedule ): string {
	if ( 'off' === $schedule ) {
		return '';
	}

	$next = wp_next_scheduled( AUTO_CHECK_HOOK, array( $schedule ) );
	if ( ! $next ) {
		return __( 'No automatic check scheduled. Choose an interval again.', 'exprito' );
	}

	/* translators: %s: Local date and time of the next scheduled check. */
	return sprintf( __( 'Next check: %s', 'exprito' ), pretty_date( $next, true ) );
}

function render_schedule_select( string $schedule, bool $repair ): void {
	?>
	<form class="exprito-schedule" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="exprito_set_schedule">
		<?php wp_nonce_field( 'exprito_schedule', '_exprito_schedule_nonce' ); ?>
		<label for="exprito-schedule"><?php esc_html_e( 'Auto-check', 'exprito' ); ?></label>
		<select id="exprito-schedule" name="exprito_schedule" aria-describedby="exprito-lookup-note">
			<option value="off" <?php selected( $schedule, 'off' ); ?>><?php esc_html_e( 'Off', 'exprito' ); ?></option>
			<?php foreach ( auto_check_intervals() as $key => $interval ) : ?>
				<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $schedule, $key ); ?>><?php echo esc_html( $interval['display'] ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php if ( $repair ) : ?>
			<button type="submit" class="button exprito-save-schedule"><?php esc_html_e( 'Reschedule', 'exprito' ); ?></button>
		<?php else : ?>
			<noscript><button type="submit" class="button"><?php esc_html_e( 'Save interval', 'exprito' ); ?></button></noscript>
		<?php endif; ?>
	</form>
	<?php
}

function render_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$target     = site_target();
	$attempt    = max( get_result( 'domain', $target )['attempt'] ?? 0, get_result( 'tls', $target )['attempt'] ?? 0 );
	$schedule   = auto_check_interval();
	$next_check = next_check_message( $schedule );
	$repair     = 'off' !== $schedule && ! wp_next_scheduled( AUTO_CHECK_HOOK, array( $schedule ) );
	?>
	<div class="wrap exprito">
		<header class="exprito-heading">
			<div class="exprito-heading-brand">
				<span class="exprito-mark exprito-glyph exprito-clock-glyph" aria-hidden="true"></span>
				<div>
					<h1>Exprito</h1>
					<p>
						<?php
						/* translators: %s: Installed Exprito version. */
						echo esc_html( sprintf( __( 'Version %s', 'exprito' ), VERSION ) );
						?>
					</p>
				</div>
			</div>
			<div class="exprito-check-controls">
				<div class="exprito-check-actions">
					<?php render_schedule_select( $schedule, $repair ); ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="exprito_check">
						<?php wp_nonce_field( 'exprito_check', '_exprito_check_nonce' ); ?>
						<button type="submit" class="button button-primary exprito-check-button" aria-describedby="exprito-lookup-note"><span class="exprito-glyph exprito-refresh-glyph" aria-hidden="true"></span><?php esc_html_e( 'Check now', 'exprito' ); ?></button>
					</form>
				</div>
				<div class="exprito-check-times">
					<?php if ( $attempt ) : ?>
						<p>
							<?php
							/* translators: %s: Local date and time of the most recent attempt. */
							echo esc_html( sprintf( __( 'Last attempt: %s', 'exprito' ), pretty_date( $attempt, true ) ) );
							?>
						</p>
					<?php endif; ?>
					<p id="exprito-next-check"<?php echo '' === $next_check ? ' hidden' : ''; ?>><?php echo esc_html( $next_check ); ?></p>
				</div>
				<p class="exprito-schedule-status" role="status"></p>
			</div>
		</header>
		<p id="exprito-lookup-note" class="exprito-lookup-note"><?php esc_html_e( 'Checks query the registered domain through its public RDAP service and read the certificate from your public HTTPS address.', 'exprito' ); ?></p>

		<div class="exprito-cards">
			<?php
			render_card( 'domain', __( 'Domain', 'exprito' ), $target );
			render_card( 'tls', __( 'SSL certificate', 'exprito' ), $target );
			?>
		</div>

		<?php render_notifications( $schedule ); ?>
	</div>
	<?php
}
