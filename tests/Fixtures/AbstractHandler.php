<?php
declare(strict_types=1);

namespace Arris\Toolkit\Tests\Fixtures;

abstract class AbstractHandler
{
    abstract public static function abstractStaticMethod(): string;

    abstract public function abstractInstanceMethod(): string;

    public static function concreteStaticMethod(): string
    {
        return 'concrete-static';
    }

    public function concreteInstanceMethod(): string
    {
        return 'concrete-instance';
    }
}
