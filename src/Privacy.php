<?php

declare(strict_types=1);

namespace IndianOpinion\MetaWriter;

/**
 * Personal-data export and erasure (Tools, Export / Erase Personal Data).
 *
 * A suggestion row names the user who requested it (created_by) and the
 * user who accepted or rejected it (decided_by). Export lists those rows
 * for the user. Erasure sets both columns to 0 where they name the user:
 * the suggestion text is about the post, not the person, so the rows stay.
 */
final class Privacy
{
    public const GROUP = 'meta-writer-suggestions';
    public const PER_PAGE = 100;

    public function __construct(private readonly Container $c)
    {
    }

    public function register(): void
    {
        add_filter('wp_privacy_personal_data_exporters', [$this, 'addExporter']);
        add_filter('wp_privacy_personal_data_erasers', [$this, 'addEraser']);
    }

    /**
     * @param array<string, mixed> $exporters
     *
     * @return array<string, mixed>
     */
    public function addExporter(mixed $exporters): array
    {
        $exporters = is_array($exporters) ? $exporters : [];
        $exporters['meta-writer'] = [
            'exporter_friendly_name' => __('meta-writer suggestions', 'meta-writer'),
            'callback' => [$this, 'export'],
        ];

        return $exporters;
    }

    /**
     * @param array<string, mixed> $erasers
     *
     * @return array<string, mixed>
     */
    public function addEraser(mixed $erasers): array
    {
        $erasers = is_array($erasers) ? $erasers : [];
        $erasers['meta-writer'] = [
            'eraser_friendly_name' => __('meta-writer suggestions', 'meta-writer'),
            'callback' => [$this, 'erase'],
        ];

        return $erasers;
    }

    /**
     * @return array{data: list<array{group_id: string, group_label: string, item_id: string, data: list<array{name: string, value: string}>}>, done: bool}
     */
    public function export(string $email, int $page = 1): array
    {
        $user = $this->userId($email);
        if ($user <= 0) {
            return ['data' => [], 'done' => true];
        }
        $items = $this->c->suggestions->forUser($user, max(1, $page), self::PER_PAGE);
        $data = [];
        foreach ($items as $s) {
            $roles = [];
            if ($s->createdBy === $user) {
                $roles[] = 'requested';
            }
            if ($s->decidedBy === $user) {
                $roles[] = 'decided';
            }
            $data[] = [
                'group_id' => self::GROUP,
                'group_label' => __('meta-writer suggestions', 'meta-writer'),
                'item_id' => 'meta-writer-suggestion-' . $s->id,
                'data' => [
                    ['name' => __('Suggestion', 'meta-writer'), 'value' => (string) $s->id],
                    ['name' => __('Post', 'meta-writer'), 'value' => (string) $s->postId],
                    ['name' => __('Your part', 'meta-writer'), 'value' => implode(', ', $roles)],
                    ['name' => __('Status', 'meta-writer'), 'value' => $s->status],
                    ['name' => __('Suggested title', 'meta-writer'), 'value' => $s->title],
                    ['name' => __('Suggested description', 'meta-writer'), 'value' => $s->description],
                    ['name' => __('Created', 'meta-writer'), 'value' => gmdate('Y-m-d H:i:s', $s->createdAt) . ' UTC'],
                    ['name' => __('Decided', 'meta-writer'), 'value' => $s->decidedAt > 0 ? gmdate('Y-m-d H:i:s', $s->decidedAt) . ' UTC' : ''],
                ],
            ];
        }

        return ['data' => $data, 'done' => count($items) < self::PER_PAGE];
    }

    /**
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    public function erase(string $email, int $page = 1): array
    {
        $user = $this->userId($email);
        if ($user <= 0) {
            return ['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true];
        }
        $changed = $this->c->suggestions->anonymiseUser($user);
        $messages = $changed > 0
            ? [sprintf(__('meta-writer: the user was removed from %d suggestion record(s); the suggested text is kept because it describes the post.', 'meta-writer'), $changed)]
            : [];

        return ['items_removed' => $changed > 0, 'items_retained' => false, 'messages' => $messages, 'done' => true];
    }

    private function userId(string $email): int
    {
        $user = get_user_by('email', $email);

        return $user instanceof \WP_User ? (int) $user->ID : 0;
    }
}
