<?php

declare(strict_types=1);

namespace IndianOpinion\MetaWriter\Tests\Unit;

use IndianOpinion\MetaWriter\Cli\Command;
use IndianOpinion\MetaWriter\Status;
use IndianOpinion\MetaWriter\Tests\Support\TestCase;

final class CliTest extends TestCase
{
    /** T33, case 39 */
    public function testAcceptAllPendingWithoutYesPrintsThePlanAndWritesNothing(): void
    {
        $this->post(1);
        $this->post(2);
        $a = $this->suggestFor(1);
        $this->suggestFor(2);
        $cmd = new Command($this->c);
        $writes = \WpState::$metaWrites;
        $cmd->accept([], ['all-pending' => '']);
        $this->assertSame($writes, \WpState::$metaWrites);
        $this->assertSame(Status::PENDING, $this->store->find($a->id)?->status);
        $out = implode("\n", \WP_CLI::$lines);
        $this->assertStringContainsString('would write #' . $a->id . ' post 1 title', $out);
        $this->assertStringContainsString('Nothing written', $out);

        $cmd->accept([], ['all-pending' => '', 'yes' => '']);
        $this->assertSame(Status::ACCEPTED, $this->store->find($a->id)?->status);
    }

    public function testAcceptNeedsAUser(): void
    {
        \WpState::$user = 0;
        $this->expectException(\WpCliHalt::class);
        (new Command($this->c))->accept(['1'], ['yes' => '']);
    }

    /** T37 from the CLI: dry by default; exit code 2 when capped. */
    public function testGenerateIsDryByDefaultAndExitsTwoWhenCapped(): void
    {
        $this->post(1);
        $this->post(2);
        \WpState::$user = self::ADMIN;
        $cmd = new Command($this->c);
        $cmd->generate([], []);
        $this->assertCount(0, $this->caller->calls);
        $this->assertStringContainsString('Add --run', implode("\n", \WP_CLI::$lines));

        $this->settings(['daily_cap' => 1]);
        $cmd = new Command($this->c);
        try {
            $cmd->generate([], ['run' => '']);
            $this->fail('expected exit code 2');
        } catch (\WpCliHalt $e) {
            $this->assertSame(2, $e->getCode());
        }
        $this->assertCount(1, $this->caller->calls);
    }

    public function testKillAndStatus(): void
    {
        \WpState::$user = self::ADMIN;
        $cmd = new Command($this->c);
        $cmd->kill(['on'], []);
        $this->assertTrue($this->c->kill->isOn());
        $cmd->status([], []);
        $this->assertStringContainsString('kill_switch  on (option)', implode("\n", \WP_CLI::$lines));
        $cmd->kill(['off'], []);
        $this->assertFalse($this->c->kill->isOn());
    }

    /**
     * Issue #24: with --user, every command that changes state checks that
     * user's capability; without --user it is trusted like the shell.
     */
    public function testNamedUserWithoutTheCapabilityIsRefusedAndNothingChanges(): void
    {
        $this->post(1);
        $s = $this->suggestFor(1);
        \WpState::$caps[9] = ['read'];
        \WpState::$user = 9;
        $cmd = new Command($this->c);
        $writes = \WpState::$metaWrites;

        $calls = [
            'kill on' => static fn () => $cmd->kill(['on'], []),
            'accept' => static fn () => $cmd->accept([(string) $s->id], ['yes' => '']),
            'reject' => static fn () => $cmd->reject([(string) $s->id], ['yes' => '']),
            'revert' => static fn () => $cmd->revert(['1'], ['field' => 'title', 'yes' => '']),
            'generate ids' => static fn () => $cmd->generate(['1'], ['run' => '']),
            'generate all' => static fn () => $cmd->generate([], ['run' => '']),
            'migrate-target' => static fn () => $cmd->migrateTarget([], ['to' => 'yoast', 'yes' => '']),
            'purge' => static fn () => $cmd->purge([], ['yes' => '']),
        ];
        foreach ($calls as $name => $call) {
            try {
                $call();
                $this->fail($name . ' should be refused');
            } catch (\WpCliHalt $e) {
                $this->assertSame(1, $e->getCode(), $name);
            }
        }
        $this->assertFalse($this->c->kill->isOn());
        $this->assertSame(Status::PENDING, $this->store->find($s->id)?->status);
        $this->assertSame($writes, \WpState::$metaWrites);
        $this->assertCount(1, $this->caller->calls, 'only the suggestion made in setup called the model');

        // An author may generate for a post they can edit, not for one they cannot.
        \WpState::$user = self::AUTHOR;
        $this->settings(['allow_authors' => true]);
        $cmd = new Command($this->c);
        try {
            $cmd->generate(['1'], []);
            $this->fail('author without edit_post on post 1 should be refused');
        } catch (\WpCliHalt $e) {
            $this->assertStringContainsString('may not edit post(s) 1', $e->getMessage());
        }
        \WpState::$editable[self::AUTHOR] = [1];
        $cmd->generate(['1'], []);

        // No --user: shell trust, unchanged.
        \WpState::$user = 0;
        $cmd = new Command($this->c);
        $cmd->kill(['on'], []);
        $this->assertTrue($this->c->kill->isOn());
    }

    /** Issue #21: purge --older-than takes the same values the settings screen does. */
    public function testPurgeRejectsAnOlderThanThatIsNotAWholeNumberInRange(): void
    {
        \WpState::$user = 0;
        $cmd = new Command($this->c);
        foreach (['abc', '0', '-5', '1.5', '', '3651', '7days'] as $bad) {
            \WP_CLI::reset();
            try {
                $cmd->purge([], ['older-than' => $bad, 'yes' => '']);
                $this->fail('expected an error for --older-than=' . $bad);
            } catch (\WpCliHalt $e) {
                $this->assertSame(1, $e->getCode());
                $this->assertStringContainsString('--older-than must be a whole number from 1 to 3650', $e->getMessage());
            }
            $this->assertNotContains('Success', array_map(static fn (string $l): string => substr($l, 0, 7), \WP_CLI::$lines));
        }
        \WP_CLI::reset();
        $cmd->purge([], ['older-than' => '30']);
        $this->assertStringContainsString('older than 30 days', implode("\n", \WP_CLI::$lines));
    }

    /** Issue #21, same seam: a mistyped --limit no longer means "no limit". */
    public function testGenerateRejectsANonNumericLimitOrTime(): void
    {
        \WpState::$user = 0;
        $cmd = new Command($this->c);
        foreach ([['limit' => 'ten'], ['limit' => '-1'], ['time' => 'soon']] as $assoc) {
            try {
                $cmd->generate([], $assoc + ['run' => '']);
                $this->fail('expected an error for ' . (string) json_encode($assoc));
            } catch (\WpCliHalt $e) {
                $this->assertSame(1, $e->getCode());
            }
        }
        $this->assertCount(0, $this->caller->calls);
    }

    /** Issue #21: status takes no options, so an unknown flag is an error, not ignored. */
    public function testStatusRejectsUnknownArguments(): void
    {
        $cmd = new Command($this->c);
        try {
            $cmd->status([], ['bogus' => '1']);
            $this->fail('expected an error');
        } catch (\WpCliHalt $e) {
            $this->assertStringContainsString('--bogus', $e->getMessage());
        }
        \WP_CLI::reset();
        $cmd->status([], []);
        $this->assertStringContainsString('kill_switch', implode("\n", \WP_CLI::$lines));
    }
}
