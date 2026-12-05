<?php

declare(strict_types=1);

namespace IndianOpinion\MetaWriter\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The README promises that examples/fit-and-measure.php runs offline from a
 * clone. This runs it in a separate PHP process from a copy of the tree with
 * no vendor/ directory, the state of a fresh clone before composer install.
 */
final class ExampleTest extends TestCase
{
    private string $copy = '';

    protected function tearDown(): void
    {
        if ($this->copy !== '' && is_dir($this->copy)) {
            self::remove($this->copy);
        }
    }

    public function testFitAndMeasureRunsWithoutVendor(): void
    {
        $root = dirname(__DIR__, 2);
        $this->copy = sys_get_temp_dir() . '/meta-writer-example-' . bin2hex(random_bytes(6));
        self::copyTree($root, $this->copy, ['.git', 'vendor', 'node_modules', '.phpunit.cache']);
        $this->assertDirectoryDoesNotExist($this->copy . '/vendor');

        [$code, $out, $err] = self::runPhp([PHP_BINARY, 'examples/fit-and-measure.php'], $this->copy);

        $this->assertSame('', $err, 'the example wrote to stderr');
        $this->assertSame(0, $code, 'the example exited non-zero: ' . $out);
        $this->assertStringContainsString('title: 86 bytes, 86 characters in', $out);
        $this->assertStringContainsString('Expected script for hi-IN: Devanagari', $out);
    }

    /**
     * @param list<string> $command
     *
     * @return array{int, string, string}
     */
    private static function runPhp(array $command, string $cwd): array
    {
        $pipes = [];
        $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $out, $err];
    }

    /** @param list<string> $skip top-level names to leave out */
    private static function copyTree(string $from, string $to, array $skip): void
    {
        mkdir($to, 0700, true);
        foreach (new \DirectoryIterator($from) as $item) {
            $name = $item->getFilename();
            if ($item->isDot() || in_array($name, $skip, true)) {
                continue;
            }
            if ($item->isDir()) {
                self::copyTree($item->getPathname(), $to . '/' . $name, []);
            } else {
                copy($item->getPathname(), $to . '/' . $name);
            }
        }
    }

    private static function remove(string $dir): void
    {
        foreach (new \DirectoryIterator($dir) as $item) {
            if ($item->isDot()) {
                continue;
            }
            $item->isDir() && !$item->isLink() ? self::remove($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
