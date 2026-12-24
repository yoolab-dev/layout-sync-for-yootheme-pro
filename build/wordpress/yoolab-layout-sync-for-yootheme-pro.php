<?php
/**
 * Plugin Name: Yoolab Layout Sync for YOOtheme Pro
 * Plugin URI: https://github.com/yoolab-dev/yoolab-layout-sync-for-yootheme-pro
 * Description: Version history, restore and a concurrent-save guard for YOOtheme Pro settings, templates, library and page layouts. Not affiliated with YOOtheme GmbH.
 * Version: {{VERSION}}
 * Author: Lucas C.S.
 * Author URI: https://github.com/lucascouts
 * License: MIT
 * License URI: https://opensource.org/license/mit
 * Text Domain: yoolab-layout-sync-for-yootheme-pro
 * Requires at least: 6.4
 * Requires PHP: 8.3
 */

defined('ABSPATH') || exit();

use LayoutSync\Wordpress\Cli;
use LayoutSync\Wordpress\OlderCopy;
use YOOtheme\Application;

use function YOOtheme\app;

// Up to 0.3.0 the plugin lived in the folder "layout-sync", so WordPress lists both. This copy waits until
// the older one is deactivated, and keeps the history and settings when that one is deleted.
require_once __DIR__ . '/modules/layoutsync-wordpress/src/OlderCopy.php';

add_action('pre_uninstall_plugin', [OlderCopy::class, 'beforeUninstall']);

if (OlderCopy::isActive()) {
    add_action('admin_notices', [OlderCopy::class, 'notice']);
    add_action('network_admin_notices', [OlderCopy::class, 'notice']);

    return;
}

register_deactivation_hook(__FILE__, static function (): void {
    wp_clear_scheduled_hook('layoutsync_prune');
});

// Based on the YOOtheme Starter Plugin entry file (MIT, see NOTICE).
add_action('after_setup_theme', static function (): void {
    // YOOtheme Pro is not the active theme: stay inert, tell administrators why.
    if (!class_exists(Application::class, false)) {
        add_action('admin_notices', static function (): void {
            if (current_user_can('activate_plugins')) {
                printf(
                    '<div class="notice notice-warning"><p>%s</p></div>',
                    esc_html__('Yoolab Layout Sync for YOOtheme Pro does nothing: YOOtheme Pro is not the active theme.', 'yoolab-layout-sync-for-yootheme-pro'),
                );
            }
        });

        return;
    }

    require __DIR__ . '/vendor/autoload.php';

    Application::getInstance()->load(__DIR__ . '/modules/*/bootstrap.php');

    if (defined('WP_CLI') && WP_CLI) {
        WP_CLI::add_command('layoutsync', app(Cli::class));
    }
}, 20);
