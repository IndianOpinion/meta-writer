<?php

declare(strict_types=1);

namespace IndianOpinion\MetaWriter\Tests\Unit;

use IndianOpinion\MetaWriter\Admin\Notices;
use IndianOpinion\MetaWriter\KillSwitch;
use IndianOpinion\MetaWriter\Settings;
use IndianOpinion\MetaWriter\Tests\Support\TestCase;

/** Issue #19: the "no model configured" notice can be dismissed, per user. */
final class NoticesTest extends TestCase
{
    private const SECOND_ADMIN = 4;

    private function unconfigured(): Notices
    {
        \WpState::$caps[self::SECOND_ADMIN] = \WpState::$caps[self::ADMIN];
        remove_all_filters('meta_writer_caller');
        update_option(Settings::OPTION, []);
        $this->rebuild();

        return new Notices($this->c);
    }

    private function html(Notices $notices, int $user): string
    {
        \WpState::$user = $user;
        ob_start();
        $notices->render();

        return (string) ob_get_clean();
    }

    public function testNotConfiguredNoticeHasADismissLinkAndStaysDismissedForThatUserOnly(): void
    {
        $notices = $this->unconfigured();
        $html = $this->html($notices, self::ADMIN);
        $this->assertStringContainsString('no model is configured', $html);
        $this->assertStringContainsString('action=meta_writer_dismiss_notice&amp;notice=not_configured', $html);
        $this->assertStringContainsString('_wpnonce=', $html);

        $this->assertTrue($notices->dismiss(self::ADMIN, Notices::NOT_CONFIGURED));
        $this->assertStringNotContainsString('no model is configured', $this->html($notices, self::ADMIN), 'gone for this user');
        $this->assertStringNotContainsString('no model is configured', $this->html(new Notices($this->c), self::ADMIN), 'and on the next request');
        $this->assertStringContainsString('no model is configured', $this->html($notices, self::SECOND_ADMIN), 'another admin still sees it');

        // Per site: on another site of a network the same user still sees it.
        switch_to_blog(2);
        update_option(Settings::OPTION, []);
        $this->rebuild();
        $this->assertStringContainsString('no model is configured', $this->html(new Notices($this->c), self::ADMIN));
        restore_current_blog();
    }

    public function testFaultAndStopNoticesCannotBeDismissed(): void
    {
        $this->unconfigured();
        update_option(KillSwitch::OPTION, '1');
        $this->rebuild();
        $notices = new Notices($this->c);
        $html = $this->html($notices, self::ADMIN);
        $this->assertStringContainsString('the kill switch is on', $html);
        $this->assertSame(1, substr_count($html, 'Dismiss'), 'only the not-configured notice has a link');
        $this->assertFalse($notices->dismiss(self::ADMIN, 'kill_switch'));
        $this->assertFalse($notices->dismiss(0, Notices::NOT_CONFIGURED));
        $this->assertTrue($notices->dismiss(self::ADMIN, Notices::NOT_CONFIGURED));
        $this->assertStringContainsString('the kill switch is on', $this->html($notices, self::ADMIN));
    }

    public function testADismissedNoticeComesBackWhenItsTextChanges(): void
    {
        $notices = $this->unconfigured();
        $this->assertTrue($notices->dismiss(self::ADMIN, Notices::NOT_CONFIGURED));
        // Simulate a later release that words the notice differently.
        update_user_option(self::ADMIN, Notices::DISMISSED_OPTION, [Notices::NOT_CONFIGURED => hash('sha256', 'older wording')]);
        $this->assertStringContainsString('no model is configured', $this->html($notices, self::ADMIN));
    }

    public function testNoticeIsNotShownOnceTheModelIsConfigured(): void
    {
        $this->assertStringNotContainsString('no model is configured', $this->html(new Notices($this->c), self::ADMIN));
        $this->assertFalse((new Notices($this->c))->dismiss(self::ADMIN, Notices::NOT_CONFIGURED), 'nothing to dismiss');
    }
}
