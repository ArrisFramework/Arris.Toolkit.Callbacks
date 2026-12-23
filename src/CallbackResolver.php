<?php
declare(strict_types=1);

namespace Arris\Toolkit;

use Arris\Toolkit\Exceptions\CallbackException;
use Arris\Toolkit\Exceptions\CallbackInvalidException;
use Arris\Toolkit\Exceptions\CallbackNotFoundException;
use Closure;
use ReflectionMethod;
use Throwable;

/**
 * Разбор описания хендлера в PHP-callable.
 *
 * Поддерживаемые формы: Closure, имя функции, 'Class@method', 'Class@',
 * 'Class::method' (только статический метод), [Class::class, 'method'],
 * [Class::class] (лишние элементы массива-хендлера игнорируются).
 * Инстанциирование нестатических методов выполняет резолвер; реестр инстансов
 * и фабрика передаются в конструктор. Параметры вызова и исполнение — забота потребителя.
 */
final class CallbackResolver
{
    private ?InstanceRegistry $instances;

    /** @var Closure(string): mixed|null */
    private ?Closure $factory;

    private bool $remember;

    /**
     * @param InstanceRegistry|null $instances реестр предрегистрации и (при $remember) memoize
     * @param callable(string): mixed|null $factory фабрика инстансов; по умолчанию new $class().
     *        Результат проверяется на object (не-объект → instantiation_failed)
     * @param bool $remember запоминать ли созданные резолвером инстансы в реестре
     */
    public function __construct(
        ?InstanceRegistry $instances = null,
        ?callable $factory = null,
        bool $remember = false
    ) {
        $this->factory = $factory !== null ? Closure::fromCallable($factory) : null;
        $this->remember = $remember;
        $this->instances = $instances ?? ($remember ? new InstanceRegistry() : null);
    }

    /**
     * @throws CallbackException
     */
    public function resolve(mixed $handler): callable
    {
        if ($handler === null || $handler === '' || $handler === []) {
            throw new CallbackInvalidException('empty', 'Handler is empty');
        }

        if ($handler instanceof Closure) {
            return $handler;
        }

        if (is_string($handler)) {
            return $this->resolveString($handler);
        }

        if (is_array($handler)) {
            return $this->resolveArray($handler);
        }

        throw new CallbackInvalidException(
            'handler_not_supported',
            sprintf('Handler of type %s is not supported', get_debug_type($handler))
        );
    }

    private function resolveString(string $handler): callable
    {
        if (str_contains($handler, '@') && !str_starts_with($handler, '@')) {
            [$class, $method] = explode('@', $handler, 2);

            if ($method === '') {
                $method = '__invoke';
            }

            return $this->resolveClassMethod($class, $method);
        }

        if (str_contains($handler, '::') && !str_starts_with($handler, '::')) {
            [$class, $method] = explode('::', $handler, 2);

            return $this->resolveClassMethod($class, $method, staticOnly: true);
        }

        if (!function_exists($handler)) {
            throw new CallbackNotFoundException(
                'function_not_found',
                sprintf("Handler function '%s' not found", $handler),
                function: $handler
            );
        }

        return $handler;
    }

    /**
     * @param array<array-key, mixed> $handler
     */
    private function resolveArray(array $handler): callable
    {
        $class = $handler[0] ?? null;

        if (is_object($class)) {
            throw new CallbackInvalidException(
                'handler_not_supported',
                'Array handler with object instance is not supported; use class name'
            );
        }

        if (!is_string($class)) {
            throw new CallbackInvalidException(
                'handler_not_supported',
                'Array handler must be [class, method] or [class]'
            );
        }

        // Лишние элементы массива игнорируются: используются только [0] и [1].
        $method = array_key_exists(1, $handler) ? $handler[1] : '__invoke';

        if (!is_string($method)) {
            throw new CallbackInvalidException(
                'handler_not_supported',
                'Handler method must be a string',
                class: $class
            );
        }

        return $this->resolveClassMethod($class, $method);
    }

    private function resolveClassMethod(string $class, string $method, bool $staticOnly = false): callable
    {
        $class = ltrim($class, '\\');

        if ($class === '') {
            throw new CallbackInvalidException('handler_not_supported', 'Handler class is empty');
        }

        if ($method === '') {
            throw new CallbackInvalidException(
                'handler_not_supported',
                'Handler method is empty',
                class: $class
            );
        }

        if (!class_exists($class)) {
            if (interface_exists($class)) {
                throw new CallbackInvalidException(
                    'handler_not_supported',
                    sprintf("Interface '%s' cannot be used as a handler; pass an implementing class", $class),
                    class: $class,
                    method: $method
                );
            }

            if (trait_exists($class)) {
                throw new CallbackInvalidException(
                    'handler_not_supported',
                    sprintf("Trait '%s' cannot be used as a handler; pass a class using the trait", $class),
                    class: $class,
                    method: $method
                );
            }

            throw new CallbackNotFoundException(
                'class_not_found',
                sprintf("Class '%s' not defined", $class),
                class: $class,
                method: $method
            );
        }

        if (!method_exists($class, $method)) {
            throw new CallbackNotFoundException(
                'method_not_found',
                sprintf("Method '%s' not defined at class '%s'", $method, $class),
                class: $class,
                method: $method
            );
        }

        try {
            $reflection = new ReflectionMethod($class, $method);
        } catch (Throwable $e) {
            throw new CallbackInvalidException(
                'not_callable',
                sprintf("Cannot reflect method '%s::%s'", $class, $method),
                class: $class,
                method: $method,
                cause: $e
            );
        }

        if (!$reflection->isPublic()) {
            throw new CallbackInvalidException(
                'not_callable',
                sprintf("Method '%s::%s' is not public", $class, $method),
                class: $class,
                method: $method
            );
        }

        if ($reflection->isAbstract()) {
            throw new CallbackInvalidException(
                'not_callable',
                sprintf("Method '%s::%s' is abstract", $class, $method),
                class: $class,
                method: $method
            );
        }

        if ($staticOnly && !$reflection->isStatic()) {
            throw new CallbackInvalidException(
                'not_callable',
                sprintf(
                    "Method '%s::%s' is not static; use '%s@%s' for instance methods",
                    $class,
                    $method,
                    $class,
                    $method
                ),
                class: $class,
                method: $method
            );
        }

        if ($reflection->isStatic()) {
            return [$class, $method];
        }

        $instance = $this->resolveInstance($class);

        return [$instance, $method];
    }

    private function resolveInstance(string $class): object
    {
        if ($this->instances !== null) {
            $instance = $this->instances->get($class);

            if ($instance !== null) {
                if (!is_object($instance)) {
                    throw new CallbackInvalidException(
                        'not_callable',
                        sprintf("Registered handler for class '%s' is not an object", $class),
                        class: $class
                    );
                }

                if (!$instance instanceof $class) {
                    throw new CallbackInvalidException(
                        'not_callable',
                        sprintf(
                            "Registered handler for class '%s' is an instance of '%s'",
                            $class,
                            get_debug_type($instance)
                        ),
                        class: $class
                    );
                }

                return $instance;
            }
        }

        $instance = $this->createInstance($class);

        if ($this->remember && $this->instances !== null) {
            $this->instances->remember($class, static fn() => $instance);
        }

        return $instance;
    }

    private function createInstance(string $class): object
    {
        try {
            if ($this->factory !== null) {
                $instance = ($this->factory)($class);
            } else {
                $instance = new $class();
            }
        } catch (Throwable $e) {
            throw new CallbackInvalidException(
                'instantiation_failed',
                sprintf("Failed to instantiate class '%s': %s", $class, $e->getMessage()),
                class: $class,
                cause: $e
            );
        }

        if (!is_object($instance)) {
            throw new CallbackInvalidException(
                'instantiation_failed',
                sprintf("Factory for class '%s' did not return an object", $class),
                class: $class
            );
        }

        if (!$instance instanceof $class) {
            throw new CallbackInvalidException(
                'instantiation_failed',
                sprintf(
                    "Factory for class '%s' returned object of class '%s'",
                    $class,
                    get_debug_type($instance)
                ),
                class: $class
            );
        }

        return $instance;
    }
}
