<?php

declare(strict_types=1);

namespace IndianOpinion\MetaWriter\Admin;

use IndianOpinion\MetaWriter\Container;
use IndianOpinion\MetaWriter\Exception\TargetUnavailableException;
use IndianOpinion\MetaWriter\Plugin;

/**
 * Admin notices (PRD section 11), shown to users who can manage settings,
 * on the dashboard, the plugins screen and the plugin's own screens.
 *
 * Notices about a state someone may choose on purpose (no model configured,
 * an experimental target) carry a key and a Dismiss link. Dismissal is per
 * user and per site, kept in a user option, and holds until the notice text
 * changes. Notices about a fault or a stop (kill switch, cap, missing
 * library or columns, no target) cannot be dismissed.
 */
final class Notices
{
    public const DISMISSED_OPTION = 'meta_writer_dismissed_notices';
    public const DISMISS_ACTION = 'meta_writer_dismiss_notice';
    public const NOT_CONFIGURED = 'not_configured';
    public const EXPERIMENTAL_TARGET = 'experimental_target';
    private const DISMISSIBLE = [self::NOT_CONFIGURED, self::EXPERIMENTAL_TARGET];

    public function __construct(private readonly Container $c)
    {
    }

    public function register(): void
    {
        add_action('admin_notices', [$this, 'render']);
        add_action('admin_post_' . self::DISMISS_ACTION, [$this, 'handleDismiss']);
    }

    /** @return list<array{0: string, 1: string, 2?: string}> level, text and, when dismissible, a key */
    public function collect(): array
    {
        $out = [];
        if ($this->c->kill->isOn()) {
            $source = $this->c->kill->source();
            $out[] = ['warning', $source === 'constant'
                ? 'meta-writer: generation is off because META_WRITER_DISABLED is set in code. The settings screen cannot turn it back on.'
                : ($source === 'network' ? 'meta-writer: generation is off for the whole network.' : 'meta-writer: the kill switch is on. No model calls are made; review still works.')];
        }
        if ($this->c->cap->remaining() <= 0) {
            $out[] = ['warning', sprintf('meta-writer: today\'s cap of %d calls is used up. It resets at midnight, site time.', $this->c->cap->cap())];
        }
        try {
            $adapter = $this->c->adapters->resolve($this->c->settings->string('target'));
            if ($adapter->isExperimental()) {
                $out[] = ['info', sprintf('meta-writer: the %s target is experimental. It writes post meta only and the value may not appear on the page.', $adapter->label()), self::EXPERIMENTAL_TARGET];
            }
        } catch (TargetUnavailableException $e) {
            $out[] = ['error', 'meta-writer: ' . $e->getMessage() . ' Generation and accept are blocked until a target is chosen.'];
        }
        if (Plugin::libraryMissing()) {
            $out[] = ['error', 'meta-writer: the model library (indianopinion/llm-json-php) is missing. Generation is off; review, accept and revert still work.'];
        } elseif (!$this->c->canGenerate()) {
            $out[] = ['warning', 'meta-writer: no model is configured (provider, model and key), so generation is off. Review, accept and revert still work.', self::NOT_CONFIGURED];
        }
        $missing = get_option(Plugin::SCHEMA_OPTION);
        if (is_array($missing) && $missing !== []) {
            $out[] = ['error', 'meta-writer: the suggestions table is missing columns: ' . implode(', ', array_map('strval', $missing)) . '. Deactivate and activate the plugin, then check the database user can ALTER tables.'];
        }

        return $out;
    }

    public function render(): void
    {
        if (!current_user_can($this->c->caps->capability('settings'))) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen !== null && !str_contains((string) $screen->id, 'meta-writer') && !in_array($screen->base, ['dashboard', 'plugins'], true)) {
            return;
        }
        foreach ($this->visible(get_current_user_id()) as $notice) {
            [$level, $text] = $notice;
            $key = $notice[2] ?? '';
            if ($key === '') {
                printf('<div class="notice notice-%s"><p>%s</p></div>', esc_attr($level), esc_html($text));
                continue;
            }
            $url = wp_nonce_url(admin_url('admin-post.php?action=' . self::DISMISS_ACTION . '&notice=' . rawurlencode($key)), self::DISMISS_ACTION . '_' . $key);
            printf(
                '<div class="notice notice-%s"><p>%s <a href="%s">%s</a></p></div>',
                esc_attr($level),
                esc_html($text),
                esc_url($url),
                esc_html__('Dismiss', 'meta-writer'),
            );
        }
    }

    /**
     * The notices this user has not dismissed.
     *
     * @return list<array{0: string, 1: string, 2?: string}>
     */
    public function visible(int $userId): array
    {
        $dismissed = $this->dismissed($userId);

        return array_values(array_filter($this->collect(), static function (array $notice) use ($dismissed): bool {
            $key = $notice[2] ?? '';

            return $key === '' || !isset($dismissed[$key]) || !hash_equals($dismissed[$key], self::fingerprint($notice[1]));
        }));
    }

    /** Hide the notice with this key for this user until its text changes. False for an unknown or absent notice. */
    public function dismiss(int $userId, string $key): bool
    {
        if ($userId <= 0 || !in_array($key, self::DISMISSIBLE, true)) {
            return false;
        }
        foreach ($this->collect() as $notice) {
            if (($notice[2] ?? '') === $key) {
                $dismissed = $this->dismissed($userId);
                $dismissed[$key] = self::fingerprint($notice[1]);
                update_user_option($userId, self::DISMISSED_OPTION, $dismissed);

                return true;
            }
        }

        return false;
    }

    /** admin-post.php?action=meta_writer_dismiss_notice&notice=<key> */
    public function handleDismiss(): void
    {
        $key = isset($_GET['notice']) ? sanitize_key((string) wp_unslash($_GET['notice'])) : '';
        check_admin_referer(self::DISMISS_ACTION . '_' . $key);
        if (!current_user_can($this->c->caps->capability('settings'))) {
            wp_die(esc_html__('You may not change meta-writer notices.', 'meta-writer'), 403);
        }
        $this->dismiss(get_current_user_id(), $key);
        $back = wp_get_referer();
        wp_safe_redirect(is_string($back) && $back !== '' ? $back : admin_url());
        exit;
    }

    /** @return array<string, string> key => fingerprint of the text dismissed */
    private function dismissed(int $userId): array
    {
        $stored = $userId > 0 ? get_user_option(self::DISMISSED_OPTION, $userId) : false;
        $out = [];
        foreach (is_array($stored) ? $stored : [] as $key => $hash) {
            if (is_string($key) && is_string($hash)) {
                $out[$key] = $hash;
            }
        }

        return $out;
    }

    private static function fingerprint(string $text): string
    {
        return hash('sha256', $text);
    }
}
