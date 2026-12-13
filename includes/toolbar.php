<?php
namespace Exprito;

defined( 'ABSPATH' ) || exit;

function toolbar_available(): bool {
	return is_admin() && ! is_network_admin() && current_user_can( 'manage_options' );
}

function enqueue_toolbar_assets(): void {
	if ( ! toolbar_available() || ! is_admin_bar_showing() || ( ! toolbar_enabled( 'domain' ) && ! toolbar_enabled( 'tls' ) ) ) {
		return;
	}

	$plugin = dirname( __DIR__ ) . '/exprito.php';
	wp_enqueue_style( 'exprito-toolbar', plugins_url( 'assets/toolbar.css', $plugin ), array(), '1.0.0' );
	wp_enqueue_script( 'exprito-toolbar', plugins_url( 'assets/toolbar.js', $plugin ), array(), '0.1.4', true );
}

function add_toolbar_items( \WP_Admin_Bar $bar ): void {
	if ( ! toolbar_available() ) {
		return;
	}

	$target = site_target();
	$now    = time();
	$items  = array(
		'domain' => array( __( 'Domain', 'exprito' ), 'exprito-globe-glyph' ),
		'tls'    => array( __( 'SSL certificate', 'exprito' ), 'exprito-shield-glyph' ),
	);
	foreach ( $items as $kind => list( $label, $icon ) ) {
		if ( ! toolbar_enabled( $kind ) ) {
			continue;
		}

		$data       = get_result( $kind, $target )['data'] ?? array();
		$expires    = $data['expires'] ?? null;
		$unverified = 'tls' === $kind && ! empty( $data ) && empty( $data['verified'] ) && $expires > $now;
		$full       = $unverified ? __( 'Unverified', 'exprito' ) : remaining_label( $expires, false, $now );
		$compact    = $unverified ? '!' : remaining_label( $expires, true, $now );
		/* translators: 1: Toolbar item name. 2: Full expiration status. */
		$description = sprintf( __( '%1$s: %2$s', 'exprito' ), $label, $full );

		$bar->add_node(
			array(
				'id'    => 'exprito-' . $kind,
				'title' => sprintf(
					'<span class="exprito-toolbar-icon exprito-glyph %1$s" aria-hidden="true"></span><span class="exprito-toolbar-count" aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span><span class="exprito-toolbar-tooltip" aria-hidden="true">%3$s</span>',
					esc_attr( $icon ),
					esc_html( $compact ),
					esc_html( $description )
				),
				'href'  => page_url(),
				'meta'  => array( 'class' => 'exprito-toolbar-item' ),
			)
		);
	}
}
