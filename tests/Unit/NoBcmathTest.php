<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** The production image has no bcmath: nothing under app/ may call a bc* function. */
class NoBcmathTest extends TestCase
{
    public function test_no_file_under_app_calls_a_bcmath_function(): void
    {
        $hits = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app'));
        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'php'
                && preg_match('/(?<![\w>:$])bc(add|sub|mul|div|comp|pow|mod|sqrt|scale|powmod)\s*\(/', file_get_contents($file->getPathname()))) {
                $hits[] = $file->getPathname();
            }
        }
        $this->assertSame([], $hits, 'bcmath is not installed in the production image; use Brick\Math\BigDecimal.');
    }
}
