<?php
// History is kept on uninstall unless the setting "Delete the history when the plugin is uninstalled"
// is on (or wp-config.php sets LAYOUTSYNC_DELETE_HISTORY_ON_UNINSTALL to true): the history may be
// the only copy of a deleted template or library item. Theme data is untouched.
// Multisite: each site has its own tables, options and setting, so each one is handled on its own.

defined('WP_UNINSTALL_PLUGIN') || exit();

$layoutsync_uninstall_site = static function (): void {
    global $wpdb;

    wp_clear_scheduled_hook('layoutsync_prune');
    delete_option('layoutsync_last_config_save');

    $settings = get_option('layoutsync_settings', []);
    $delete = (is_array($settings) && filter_var($settings['delete_on_uninstall'] ?? false, FILTER_VALIDATE_BOOLEAN))
        || (defined('LAYOUTSYNC_DELETE_HISTORY_ON_UNINSTALL') && LAYOUTSYNC_DELETE_HISTORY_ON_UNINSTALL === true);
    delete_option('layoutsync_settings');

    if ($delete) {
        $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'layoutsync_events');
        $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'layoutsync_blobs');
        delete_option('layoutsync_db_version');
    }
};

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $layoutsync_site) {
        switch_to_blog((int) $layoutsync_site);
        $layoutsync_uninstall_site();
        restore_current_blog();
    }
} else {
    $layoutsync_uninstall_site();
}
