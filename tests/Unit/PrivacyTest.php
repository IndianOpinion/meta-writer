<?php

declare(strict_types=1);

namespace IndianOpinion\MetaWriter\Tests\Unit;

use IndianOpinion\MetaWriter\Privacy;
use IndianOpinion\MetaWriter\Status;
use IndianOpinion\MetaWriter\Tests\Support\TestCase;

/** Issue #20: personal-data export and erasure for suggestion rows. */
final class PrivacyTest extends TestCase
{
    public function testExporterAndEraserAreRegisteredThroughTheCoreFilters(): void
    {
        (new Privacy($this->c))->register();
        $exporters = apply_filters('wp_privacy_personal_data_exporters', []);
        $erasers = apply_filters('wp_privacy_personal_data_erasers', []);
        $this->assertIsCallable($exporters['meta-writer']['callback'] ?? null);
        $this->assertIsCallable($erasers['meta-writer']['callback'] ?? null);
    }

    public function testExportListsTheUsersSuggestionsAndEraseAnonymisesThem(): void
    {
        $this->post(1);
        $this->post(2);
        // Suggestion a: requested by the editor, rejected by the admin.
        $a = $this->suggestFor(1, ['user_id' => self::EDITOR]);
        \WpState::$user = self::ADMIN;
        $this->c->reviewer->reject($a->id, self::ADMIN);
        // Suggestion b: requested by the admin.
        $b = $this->suggestFor(2, ['user_id' => self::ADMIN]);

        $privacy = new Privacy($this->c);
        $editor = $privacy->export('user' . self::EDITOR . '@example.test', 1);
        $this->assertTrue($editor['done']);
        $this->assertCount(1, $editor['data']);
        $this->assertSame('meta-writer-suggestion-' . $a->id, $editor['data'][0]['item_id']);
        $values = array_column($editor['data'][0]['data'], 'value', 'name');
        $this->assertSame('requested', $values['Your part']);
        $this->assertSame(Status::REJECTED, $values['Status']);
        $this->assertSame($a->title, $values['Suggested title']);

        $admin = $privacy->export('user' . self::ADMIN . '@example.test', 1);
        $this->assertCount(2, $admin['data']);
        $this->assertSame('decided', array_column($admin['data'][0]['data'], 'value', 'name')['Your part']);
        $this->assertSame('requested', array_column($admin['data'][1]['data'], 'value', 'name')['Your part']);

        $this->assertSame(['data' => [], 'done' => true], $privacy->export('nobody@example.test', 1));

        $erased = $privacy->erase('user' . self::ADMIN . '@example.test', 1);
        $this->assertTrue($erased['items_removed']);
        $this->assertFalse($erased['items_retained']);
        $this->assertTrue($erased['done']);
        $this->assertSame(self::EDITOR, $this->store->find($a->id)?->createdBy, 'another user is untouched');
        $this->assertSame(0, $this->store->find($a->id)?->decidedBy);
        $this->assertSame(0, $this->store->find($b->id)?->createdBy);
        $this->assertSame($b->title, $this->store->find($b->id)?->title, 'the suggestion text stays');
        $this->assertSame([], $privacy->export('user' . self::ADMIN . '@example.test', 1)['data']);

        $again = $privacy->erase('user' . self::ADMIN . '@example.test', 1);
        $this->assertFalse($again['items_removed']);
    }
}
