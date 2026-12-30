<?php

declare(strict_types=1);

namespace CraftCms\Cms\Tests\Benchmark;

use Tally\Attribute\DataProvider;

class SiteRequestBench extends BenchCase
{
    #[DataProvider('pages')]
    public function benchPage(string $path): void
    {
        $this->request($path);
    }

    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        yield 'blog post' => ['blog/welcome-to-craft-6'];
        yield 'entry listing' => ['showcase'];
        yield 'entry with relations' => ['showcase/kitchen-sink'];
    }
}
