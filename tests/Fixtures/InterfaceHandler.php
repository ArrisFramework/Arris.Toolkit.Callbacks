<?php
declare(strict_types=1);

namespace Arris\Toolkit\Tests\Fixtures;

interface InterfaceHandler
{
    public static function staticMethod(): string;

    public function instanceMethod(): string;
}
