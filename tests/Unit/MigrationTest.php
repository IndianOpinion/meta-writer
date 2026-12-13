<?php

declare(strict_types=1);

namespace IndianOpinion\MetaWriter\Tests\Unit;

use IndianOpinion\MetaWriter\Plugin;
use IndianOpinion\MetaWriter\Tests\Support\TestCase;

/** Issue #35: a failed or partial migration is retried on a later load. */
final class MigrationTest extends TestCase
{
    public function testVersionIsStampedOnlyAfterEveryColumnExists(): void
    {
        update_option(Plugin::DB_VERSION_OPTION, '0');
        $this->store->missing = ['flags'];

        Plugin::init();
        $this->assertSame('0', get_option(Plugin::DB_VERSION_OPTION), 'a failed migration keeps the old version');
        $this->assertSame(['flags'], get_option(Plugin::SCHEMA_OPTION));
        $this->assertSame(1, $this->store->installs);

        // DDL works again: the next load re-runs the migration and only then stamps.
        $this->store->missing = [];
        Plugin::init();
        $this->assertSame(2, $this->store->installs);
        $this->assertSame(Plugin::DB_VERSION, get_option(Plugin::DB_VERSION_OPTION));
        $this->assertFalse(get_option(Plugin::SCHEMA_OPTION));

        // Current version: no migration on later loads.
        Plugin::init();
        $this->assertSame(2, $this->store->installs);
    }
}
