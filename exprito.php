<?php
/**
 * Plugin Name: Exprito
 * Description: See domain registration and TLS certificate expiration dates in WordPress.
 * Version: 1.0.5
 * Requires at least: 6.8
 * Requires PHP: 8.2
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: exprito
 */

namespace Exprito;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.0.5';

require_once __DIR__ . '/includes/checks.php';
require_once __DIR__ . '/includes/monitor.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/toolbar.php';
require_once __DIR__ . '/includes/notifications.php';
require_once __DIR__ . '/includes/notification-admin.php';

register_activation_hook( __FILE__, __NAMESPACE__ . '\activate_schedules' );
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\deactivate_schedules' );
add_filter( 'cron_schedules', __NAMESPACE__ . '\register_cron_intervals' );
add_action( AUTO_CHECK_HOOK, __NAMESPACE__ . '\run_scheduled_check' );
add_action( 'admin_post_exprito_set_schedule', __NAMESPACE__ . '\save_auto_check' );

add_action( 'admin_menu', __NAMESPACE__ . '\register_admin_page' );
add_action( 'admin_post_exprito_check', __NAMESPACE__ . '\run_manual_check' );
add_action( 'admin_post_exprito_save', __NAMESPACE__ . '\save_display_setting' );
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\enqueue_toolbar_assets' );
add_action( 'admin_bar_menu', __NAMESPACE__ . '\add_toolbar_items', 85 );

add_action( NOTIFICATION_HOOK, __NAMESPACE__ . '\dispatch_notifications' );
add_action( 'admin_post_exprito_notifications', __NAMESPACE__ . '\save_notifications' );
add_action( 'wp_ajax_exprito_notification_users', __NAMESPACE__ . '\search_notification_users' );
