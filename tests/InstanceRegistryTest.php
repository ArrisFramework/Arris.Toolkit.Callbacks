<?php
declare(strict_types=1);

namespace Arris\Toolkit\Tests;

use Arris\Toolkit\InstanceRegistry;
use Arris\Toolkit\Tests\Fixtures\Handler;
use PHPUnit\Framework\TestCase;

final class InstanceRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        Handler::reset();
    }

    public function testRegisterAndGet(): void
    {
        $registry = new InstanceRegistry();
        $instance = new Handler('registered');

        $registry->register(Handler::class, $instance);

        $this->assertSame($instance, $registry->get(Handler::class));
    }

    public function testRememberCreatesOnce(): void
    {
        $registry = new InstanceRegistry();
        $created = 0;

        $first = $registry->remember(Handler::class, static function () use (&$created): Handler {
            $created++;
            return new Handler('memo');
        });
        $second = $registry->remember(Handler::class, static function () use (&$created): Handler {
            $created++;
            return new Handler('memo-2');
        });

        $this->assertSame($first, $second);
        $this->assertSame(1, $created);
        $this->assertSame('memo', $first->label);
    }

    public function testRegisterOverridesRemembered(): void
    {
        $registry = new InstanceRegistry();
        $remembered = $registry->remember(Handler::class, static fn(): Handler => new Handler('memo'));
        $registered = new Handler('registered');

        $registry->register(Handler::class, $registered);

        $this->assertSame($registered, $registry->get(Handler::class));
        $this->assertNotSame($registered, $remembered);
    }

    public function testRememberReturnsRegisteredWithoutCallingCreator(): void
    {
        $registry = new InstanceRegistry();
        $registered = new Handler('registered');
        $registry->register(Handler::class, $registered);

        $created = 0;
        $result = $registry->remember(Handler::class, static function () use (&$created): Handler {
            $created++;
            return new Handler('new');
        });

        $this->assertSame($registered, $result);
        $this->assertSame(0, $created);
    }

    public function testClearMemoKeepsRegistered(): void
    {
        $registry = new InstanceRegistry();
        $registered = new Handler('registered');
        $registry->register(Handler::class, $registered);

        $otherClass = 'SomeOtherClass';
        $registry->remember($otherClass, static fn(): Handler => new Handler('memo'));
        $this->assertNotNull($registry->get($otherClass));

        $registry->clearMemo();

        $this->assertSame($registered, $registry->get(Handler::class));
        $this->assertNull($registry->get($otherClass));
    }

    public function testClearRemovesAll(): void
    {
        $registry = new InstanceRegistry();
        $registry->register(Handler::class, new Handler('registered'));
        $registry->remember('SomeOtherClass', static fn(): Handler => new Handler('memo'));

        $registry->clear();

        $this->assertNull($registry->get(Handler::class));
        $this->assertNull($registry->get('SomeOtherClass'));
    }

    public function testLeadingBackslashIsNormalized(): void
    {
        $registry = new InstanceRegistry();
        $instance = new Handler('registered');

        $registry->register('\\' . Handler::class, $instance);

        $this->assertSame($instance, $registry->get(Handler::class));
        $this->assertSame($instance, $registry->get('\\' . Handler::class));
    }

    public function testRememberNormalizesLeadingBackslash(): void
    {
        $registry = new InstanceRegistry();
        $created = 0;

        $first = $registry->remember('\\' . Handler::class, static function () use (&$created): Handler {
            $created++;
            return new Handler('memo');
        });
        $second = $registry->remember(Handler::class, static function () use (&$created): Handler {
            $created++;
            return new Handler('memo-2');
        });

        $this->assertSame($first, $second);
        $this->assertSame(1, $created);
        $this->assertSame($first, $registry->get('\\' . Handler::class));
    }
}
