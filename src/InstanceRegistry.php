<?php
declare(strict_types=1);

namespace Arris\Toolkit;

/**
 * Реестр инстансов:
 * - register() — предрегистрация (addHandler/addHandlerMiddleware), перекрывает memo;
 * - remember() — найти в реестре или создать и запомнить (memoize);
 * - clearMemo() — сбросить только memo, сохранив предрегистрацию;
 * - clear() — сбросить всё.
 */
final class InstanceRegistry
{
    /** @var array<string, object|callable> */
    private array $registered = [];

    /** @var array<string, object|callable> */
    private array $remembered = [];

    public function register(string $class, object|callable $instance): void
    {
        $this->registered[$this->normalize($class)] = $instance;
    }

    public function get(string $class): object|callable|null
    {
        $class = $this->normalize($class);

        if (array_key_exists($class, $this->registered)) {
            return $this->registered[$class];
        }

        return $this->remembered[$class] ?? null;
    }

    /**
     * Найти в реестре (предрегистрация или memo) или создать через $create и запомнить.
     *
     * @param callable(): object|callable $create
     * @return object|callable
     */
    public function remember(string $class, callable $create): object|callable
    {
        $class = $this->normalize($class);

        $existing = $this->get($class);
        if ($existing !== null) {
            return $existing;
        }

        $instance = $create();
        $this->remembered[$class] = $instance;

        return $instance;
    }

    /** Ключи реестра нормализуются: ведущий "\" отбрасывается (\Foo\Bar ≡ Foo\Bar). */
    private function normalize(string $class): string
    {
        return ltrim($class, '\\');
    }

    /** Сбросить memo, не трогая предрегистрацию. */
    public function clearMemo(): void
    {
        $this->remembered = [];
    }

    /** Сбросить и предрегистрацию, и memo. */
    public function clear(): void
    {
        $this->registered = [];
        $this->remembered = [];
    }
}
