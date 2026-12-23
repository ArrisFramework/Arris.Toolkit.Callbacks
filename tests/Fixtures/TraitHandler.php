<?php
declare(strict_types=1);

namespace Arris\Toolkit\Tests\Fixtures;

trait TraitHandler
{
    public static function staticMethod(): string
    {
        return 'trait-static';
    }
}
