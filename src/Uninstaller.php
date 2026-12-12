<?php

declare(strict_types=1);

namespace IndianOpinion\MetaWriter;

use IndianOpinion\MetaWriter\Store\WpdbCounterStore;
use IndianOpinion\MetaWriter\Store\WpdbSuggestionStore;

/**
 * Uninstall: per site, and for every site on multisite.
 */
final class Uninstaller
{
    public const OPTIONS = [
        Settings::OPTION, KillSwitch::OPTION, Log::OPTION, Runner::LAST_RUN_OPTION,
        Plugin::DB_VERSION_OPTION, Plugin::SCHEMA_OPTION, Cron::BULK_OPTION,
    ];

    /** Every transient the plugin sets starts with this. */
    public const TRANSIENT_PREFIX = 'meta_writer_';

    public static function run(): void
    {
        if (is_multisite()) {
            foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
                switch_to_blog((int) $siteId);
                self::site();
                restore_current_blog();
            }
            delete_site_option(KillSwitch::NETWORK_OPTION);

            return;
        }
        self::site();
    }

    public static function site(): void
    {
        global $wpdb;
        $settings = get_option(Settings::OPTION, []);
        $removeFallback = is_array($settings) && !empty($settings['remove_fallback_on_uninstall']);

        Cron::unschedule();
        if ($wpdb instanceof \wpdb) {
            (new WpdbSuggestionStore($wpdb))->drop();
            $wpdb->query((string) $wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like(WpdbCounterStore::PREFIX) . '%'));
            self::deleteTransients($wpdb);
        }
        foreach (self::OPTIONS as $option) {
            delete_option($option);
        }

        $keys = [Provenance::META_KEY, '_meta_writer_skip'];
        if ($removeFallback) {
            $keys[] = '_meta_writer_title';
            $keys[] = '_meta_writer_description';
        }
        foreach ($keys as $key) {
            delete_post_meta_by_key($key);
        }
    }

    /**
     * The admin screens keep short-lived per-user transients (dry-run plan,
     * notices, settings errors), all named meta_writer_*. Delete each one
     * through the transient API, so its timeout row and any object cache
     * entry go too. With a persistent object cache they never reach the
     * options table and simply expire (15 minutes at most).
     */
    private static function deleteTransients(\wpdb $wpdb): void
    {
        $prefix = '_transient_' . self::TRANSIENT_PREFIX;
        $names = $wpdb->get_col((string) $wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($prefix) . '%'));
        foreach (is_array($names) ? $names : [] as $name) {
            delete_transient(substr((string) $name, strlen('_transient_')));
        }
    }
}
