<?php
declare(strict_types=1);

namespace Arris\Toolkit\Tests\Fixtures;

class Handler
{
    public static int $instances = 0;
    public static int $calls = 0;
    public static int $staticCalls = 0;

    public string $label;

    public function __construct(string $label = 'default')
    {
        self::$instances++;
        $this->label = $label;
    }

    public static function reset(): void
    {
        self::$instances = 0;
        self::$calls = 0;
        self::$staticCalls = 0;
    }

    public function instanceMethod(): string
    {
        self::$calls++;
        return $this->label;
    }

    public static function staticMethod(): string
    {
        self::$staticCalls++;
        return 'static';
    }

    private function privateMethod(): void
    {
    }

    public function __invoke(): string
    {
        self::$calls++;
        return 'invoke:' . $this->label;
    }
}
