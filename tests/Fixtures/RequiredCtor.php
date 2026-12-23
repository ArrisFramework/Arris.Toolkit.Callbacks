<?php
declare(strict_types=1);

namespace Arris\Toolkit\Tests\Fixtures;

class RequiredCtor
{
    public static int $calls = 0;

    public function __construct(string $required)
    {
    }

    public static function reset(): void
    {
        self::$calls = 0;
    }

    public static function staticMethod(): string
    {
        self::$calls++;
        return 'static-required';
    }

    public function instanceMethod(): string
    {
        self::$calls++;
        return 'instance-required';
    }
}
