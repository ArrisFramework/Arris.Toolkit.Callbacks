<?php
declare(strict_types=1);

namespace Arris\Toolkit\Tests;

use Arris\Toolkit\CallbackResolver;
use Arris\Toolkit\Exceptions\CallbackInvalidException;
use Arris\Toolkit\Exceptions\CallbackNotFoundException;
use Arris\Toolkit\InstanceRegistry;
use Arris\Toolkit\Tests\Fixtures\AbstractHandler;
use Arris\Toolkit\Tests\Fixtures\Handler;
use Arris\Toolkit\Tests\Fixtures\InterfaceHandler;
use Arris\Toolkit\Tests\Fixtures\RequiredCtor;
use Arris\Toolkit\Tests\Fixtures\TraitHandler;
use PHPUnit\Framework\TestCase;
use RuntimeException;

function toolkit_test_function(): void
{
    $GLOBALS['toolkit_test_function_called'] = true;
}

final class CallbackResolverTest extends TestCase
{
    protected function setUp(): void
    {
        Handler::reset();
        RequiredCtor::reset();
        $GLOBALS['toolkit_test_function_called'] = false;
    }

    public function testClosure(): void
    {
        $resolver = new CallbackResolver();
        $closure = static fn(): string => 'ok';

        $this->assertSame($closure, $resolver->resolve($closure));
        $this->assertSame('ok', call_user_func($closure));
    }

    public function testFunctionByName(): void
    {
        $resolver = new CallbackResolver();

        $callable = $resolver->resolve(__NAMESPACE__ . '\\toolkit_test_function');

        $this->assertSame(__NAMESPACE__ . '\\toolkit_test_function', $callable);
        call_user_func($callable);
        $this->assertTrue($GLOBALS['toolkit_test_function_called']);
    }

    public function testMissingFunction(): void
    {
        $resolver = new CallbackResolver();

        try {
            $resolver->resolve('toolkit_missing_function_xyz');
            $this->fail('Expected CallbackNotFoundException');
        } catch (CallbackNotFoundException $e) {
            $this->assertSame('function_not_found', $e->reason);
            $this->assertSame('toolkit_missing_function_xyz', $e->function);
        }
    }

    public function testClassAtMethodStaticDoesNotInstantiate(): void
    {
        $resolver = new CallbackResolver();

        $callable = $resolver->resolve(Handler::class . '@staticMethod');

        $this->assertSame([Handler::class, 'staticMethod'], $callable);
        $this->assertSame(0, Handler::$instances);
        $this->assertSame('static', call_user_func($callable));
        $this->assertSame(1, Handler::$staticCalls);
    }

    public function testClassAtMethodInstanceIsTransientByDefault(): void
    {
        $resolver = new CallbackResolver();

        $first = $resolver->resolve(Handler::class . '@instanceMethod');
        $second = $resolver->resolve(Handler::class . '@instanceMethod');

        $this->assertIsArray($first);
        $this->assertIsArray($second);
        $this->assertIsObject($first[0]);
        $this->assertIsObject($second[0]);
        $this->assertNotSame($first[0], $second[0]);
        $this->assertSame(2, Handler::$instances);
        $this->assertSame('default', call_user_func($first));
    }

    public function testClassAtInvoke(): void
    {
        $resolver = new CallbackResolver();

        $callable = $resolver->resolve(Handler::class . '@');

        $this->assertIsArray($callable);
        $this->assertSame('__invoke', $callable[1]);
        $this->assertSame('invoke:default', call_user_func($callable));
    }

    public function testClassDoubleColonStatic(): void
    {
        $resolver = new CallbackResolver();

        $callable = $resolver->resolve(Handler::class . '::staticMethod');

        $this->assertSame([Handler::class, 'staticMethod'], $callable);
        $this->assertSame(0, Handler::$instances);
    }

    public function testClassDoubleColonInstanceMethodIsInvalid(): void
    {
        $resolver = new CallbackResolver();

        try {
            $resolver->resolve(Handler::class . '::instanceMethod');
            $this->fail('Expected CallbackInvalidException for non-static method with :: form');
        } catch (CallbackInvalidException $e) {
            $this->assertSame('not_callable', $e->reason);
            $this->assertSame(Handler::class, $e->class);
            $this->assertSame('instanceMethod', $e->method);
            $this->assertStringContainsString('is not static', $e->getMessage());
            $this->assertStringContainsString('Handler@instanceMethod', $e->getMessage());
        }

        $this->assertSame(0, Handler::$instances);
    }

    public function testArrayClassMethodIsTransientByDefault(): void
    {
        $resolver = new CallbackResolver();

        $first = $resolver->resolve([Handler::class, 'instanceMethod']);
        $second = $resolver->resolve([Handler::class, 'instanceMethod']);

        $this->assertIsObject($first[0]);
        $this->assertIsObject($second[0]);
        $this->assertNotSame($first[0], $second[0]);
        $this->assertSame(2, Handler::$instances);
    }

    public function testArrayClassOnlyInvokesInvokable(): void
    {
        $resolver = new CallbackResolver();

        $callable = $resolver->resolve([Handler::class]);

        $this->assertIsArray($callable);
        $this->assertSame('__invoke', $callable[1]);
        $this->assertSame('invoke:default', call_user_func($callable));
    }

    public function testArrayStaticMethodDoesNotInstantiate(): void
    {
        $resolver = new CallbackResolver();

        $callable = $resolver->resolve([Handler::class, 'staticMethod']);

        $this->assertSame([Handler::class, 'staticMethod'], $callable);
        $this->assertSame(0, Handler::$instances);
        $this->assertSame('static', call_user_func($callable));
    }

    public function testRememberTrueReusesInstance(): void
    {
        $registry = new InstanceRegistry();
        $resolver = new CallbackResolver($registry, remember: true);

        $first = $resolver->resolve(Handler::class . '@instanceMethod');
        $second = $resolver->resolve(Handler::class . '@instanceMethod');

        $this->assertSame($first[0], $second[0]);
        $this->assertSame(1, Handler::$instances);
        $this->assertSame($first[0], $registry->get(Handler::class));
    }

    public function testRememberFalseDoesNotWriteToRegistry(): void
    {
        $registry = new InstanceRegistry();
        $resolver = new CallbackResolver($registry, remember: false);

        $resolver->resolve(Handler::class . '@instanceMethod');

        $this->assertNull($registry->get(Handler::class));
    }

    public function testPreRegisteredInstanceWinsOverFactoryAndRemember(): void
    {
        $registry = new InstanceRegistry();
        $preRegistered = new Handler('pre');
        $registry->register(Handler::class, $preRegistered);

        $factoryCalls = 0;
        $resolver = new CallbackResolver(
            $registry,
            factory: static function (string $class) use (&$factoryCalls): Handler {
                $factoryCalls++;
                return new Handler('factory');
            },
            remember: true
        );

        $callable = $resolver->resolve(Handler::class . '@instanceMethod');

        $this->assertSame($preRegistered, $callable[0]);
        $this->assertSame(0, $factoryCalls);
        $this->assertSame(1, Handler::$instances);
    }

    public function testFactoryIsUsedForCreation(): void
    {
        $factoryCalls = 0;
        $resolver = new CallbackResolver(
            factory: static function (string $class) use (&$factoryCalls): Handler {
                $factoryCalls++;
                return new Handler('factory');
            }
        );

        $first = $resolver->resolve(Handler::class . '@instanceMethod');
        $second = $resolver->resolve(Handler::class . '@instanceMethod');

        $this->assertSame(2, $factoryCalls);
        $this->assertNotSame($first[0], $second[0]);
        $this->assertSame('factory', call_user_func($first));
    }

    public function testFactoryExceptionIsWrapped(): void
    {
        $cause = new RuntimeException('boom');
        $resolver = new CallbackResolver(
            factory: static function (string $class) use ($cause): object {
                throw $cause;
            }
        );

        try {
            $resolver->resolve(Handler::class . '@instanceMethod');
            $this->fail('Expected CallbackInvalidException');
        } catch (CallbackInvalidException $e) {
            $this->assertSame('instantiation_failed', $e->reason);
            $this->assertSame(Handler::class, $e->class);
            $this->assertSame($cause, $e->cause);
            $this->assertSame($cause, $e->getPrevious());
        }
    }

    public function testRequiredConstructorWithoutFactoryIsWrapped(): void
    {
        $resolver = new CallbackResolver();

        try {
            $resolver->resolve(RequiredCtor::class . '@instanceMethod');
            $this->fail('Expected CallbackInvalidException');
        } catch (CallbackInvalidException $e) {
            $this->assertSame('instantiation_failed', $e->reason);
            $this->assertInstanceOf(\ArgumentCountError::class, $e->cause);
        }
    }

    public function testFactorySatisfiesRequiredConstructor(): void
    {
        $resolver = new CallbackResolver(
            factory: static fn(string $class): RequiredCtor => new RequiredCtor('arg')
        );

        $callable = $resolver->resolve(RequiredCtor::class . '@instanceMethod');

        $this->assertSame('instance-required', call_user_func($callable));
    }

    public function testPrivateMethodIsInvalid(): void
    {
        $resolver = new CallbackResolver();

        try {
            $resolver->resolve(Handler::class . '@privateMethod');
            $this->fail('Expected CallbackInvalidException');
        } catch (CallbackInvalidException $e) {
            $this->assertSame('not_callable', $e->reason);
            $this->assertSame(Handler::class, $e->class);
            $this->assertSame('privateMethod', $e->method);
        }
    }

    public function testAbstractStaticMethodIsInvalid(): void
    {
        $resolver = new CallbackResolver();

        $handlers = [
            AbstractHandler::class . '@abstractStaticMethod',
            AbstractHandler::class . '::abstractStaticMethod',
            [AbstractHandler::class, 'abstractStaticMethod'],
        ];

        foreach ($handlers as $handler) {
            try {
                $resolver->resolve($handler);
                $this->fail('Expected CallbackInvalidException for abstract static method');
            } catch (CallbackInvalidException $e) {
                $this->assertSame('not_callable', $e->reason);
                $this->assertSame(AbstractHandler::class, $e->class);
                $this->assertSame('abstractStaticMethod', $e->method);
                $this->assertStringContainsString('is abstract', $e->getMessage());
            }
        }
    }

    public function testAbstractInstanceMethodIsInvalid(): void
    {
        $resolver = new CallbackResolver();

        try {
            $resolver->resolve(AbstractHandler::class . '@abstractInstanceMethod');
            $this->fail('Expected CallbackInvalidException for abstract instance method');
        } catch (CallbackInvalidException $e) {
            $this->assertSame('not_callable', $e->reason);
            $this->assertSame(AbstractHandler::class, $e->class);
            $this->assertSame('abstractInstanceMethod', $e->method);
            $this->assertStringContainsString('is abstract', $e->getMessage());
        }
    }

    public function testAbstractClassConcreteInstanceMethodCannotBeInstantiated(): void
    {
        $resolver = new CallbackResolver();

        try {
            $resolver->resolve(AbstractHandler::class . '@concreteInstanceMethod');
            $this->fail('Expected CallbackInvalidException for abstract class instantiation');
        } catch (CallbackInvalidException $e) {
            $this->assertSame('instantiation_failed', $e->reason);
            $this->assertSame(AbstractHandler::class, $e->class);
            $this->assertInstanceOf(\Error::class, $e->cause);
            $this->assertStringContainsString('Cannot instantiate abstract class', $e->getMessage());
        }
    }

    public function testAbstractClassConcreteStaticMethodWorks(): void
    {
        $resolver = new CallbackResolver();

        $callable = $resolver->resolve(AbstractHandler::class . '@concreteStaticMethod');

        $this->assertSame([AbstractHandler::class, 'concreteStaticMethod'], $callable);
        $this->assertSame('concrete-static', call_user_func($callable));
    }

    public function testInterfaceIsRejected(): void
    {
        $resolver = new CallbackResolver();

        $handlers = [
            InterfaceHandler::class . '@staticMethod',
            [InterfaceHandler::class, 'instanceMethod'],
        ];

        foreach ($handlers as $handler) {
            try {
                $resolver->resolve($handler);
                $this->fail('Expected CallbackInvalidException for interface handler');
            } catch (CallbackInvalidException $e) {
                $this->assertSame('handler_not_supported', $e->reason);
                $this->assertSame(InterfaceHandler::class, $e->class);
                $this->assertStringContainsString("Interface '" . InterfaceHandler::class . "'", $e->getMessage());
                $this->assertStringContainsString('implementing class', $e->getMessage());
            }
        }
    }

    public function testTraitIsRejected(): void
    {
        $resolver = new CallbackResolver();

        try {
            $resolver->resolve(TraitHandler::class . '@staticMethod');
            $this->fail('Expected CallbackInvalidException for trait handler');
        } catch (CallbackInvalidException $e) {
            $this->assertSame('handler_not_supported', $e->reason);
            $this->assertSame(TraitHandler::class, $e->class);
            $this->assertStringContainsString("Trait '" . TraitHandler::class . "'", $e->getMessage());
            $this->assertStringContainsString('using the trait', $e->getMessage());
        }
    }

    public function testMissingClass(): void
    {
        $resolver = new CallbackResolver();

        try {
            $resolver->resolve('Arris\\Toolkit\\Tests\\MissingClass@method');
            $this->fail('Expected CallbackNotFoundException');
        } catch (CallbackNotFoundException $e) {
            $this->assertSame('class_not_found', $e->reason);
            $this->assertSame('Arris\\Toolkit\\Tests\\MissingClass', $e->class);
            $this->assertSame('method', $e->method);
        }
    }

    public function testMissingMethod(): void
    {
        $resolver = new CallbackResolver();

        try {
            $resolver->resolve(Handler::class . '@missingMethod');
            $this->fail('Expected CallbackNotFoundException');
        } catch (CallbackNotFoundException $e) {
            $this->assertSame('method_not_found', $e->reason);
            $this->assertSame(Handler::class, $e->class);
            $this->assertSame('missingMethod', $e->method);
        }
    }

    public function testArrayHandlerIgnoresExtraElements(): void
    {
        $resolver = new CallbackResolver();

        $instance = $resolver->resolve([Handler::class, 'instanceMethod', 'ignored']);
        $this->assertIsArray($instance);
        $this->assertSame('instanceMethod', $instance[1]);
        $this->assertSame('default', call_user_func($instance));

        $static = $resolver->resolve([Handler::class, 'staticMethod', 'ignored', 'more']);
        $this->assertSame([Handler::class, 'staticMethod'], $static);
        $this->assertSame(Handler::$instances, 1);
    }

    public function testArrayHandlerWithNullMethodIsInvalid(): void
    {
        $resolver = new CallbackResolver();

        try {
            $resolver->resolve([Handler::class, null]);
            $this->fail('Expected CallbackInvalidException for null method');
        } catch (CallbackInvalidException $e) {
            $this->assertSame('handler_not_supported', $e->reason);
            $this->assertSame(Handler::class, $e->class);
            $this->assertStringContainsString('Handler method must be a string', $e->getMessage());
        }
    }

    public function testEmptyMethodNameIsInvalid(): void
    {
        $resolver = new CallbackResolver();

        foreach ([Handler::class . '::', [Handler::class, '']] as $handler) {
            try {
                $resolver->resolve($handler);
                $this->fail('Expected CallbackInvalidException for empty method');
            } catch (CallbackInvalidException $e) {
                $this->assertSame('handler_not_supported', $e->reason);
                $this->assertSame(Handler::class, $e->class);
                $this->assertStringContainsString('Handler method is empty', $e->getMessage());
            }
        }
    }

    public function testLeadingDelimiterStringsAreTreatedAsFunctions(): void
    {
        $resolver = new CallbackResolver();

        foreach (['@strtoupper', '::strtoupper'] as $handler) {
            try {
                $resolver->resolve($handler);
                $this->fail('Expected CallbackNotFoundException for leading-delimiter string');
            } catch (CallbackNotFoundException $e) {
                $this->assertSame('function_not_found', $e->reason);
                $this->assertSame($handler, $e->function);
            }
        }
    }

    public function testFactoryReturningNonObjectIsWrapped(): void
    {
        $resolver = new CallbackResolver(
            factory: static fn(string $class): mixed => 'not-an-object'
        );

        try {
            $resolver->resolve(Handler::class . '@instanceMethod');
            $this->fail('Expected CallbackInvalidException for non-object factory result');
        } catch (CallbackInvalidException $e) {
            $this->assertSame('instantiation_failed', $e->reason);
            $this->assertSame(Handler::class, $e->class);
            $this->assertStringContainsString('did not return an object', $e->getMessage());
        }
    }

    public function testFactoryReturningWrongClassIsWrapped(): void
    {
        $resolver = new CallbackResolver(
            factory: static fn(string $class): object => new \stdClass()
        );

        try {
            $resolver->resolve(Handler::class . '@instanceMethod');
            $this->fail('Expected CallbackInvalidException for wrong factory class');
        } catch (CallbackInvalidException $e) {
            $this->assertSame('instantiation_failed', $e->reason);
            $this->assertSame(Handler::class, $e->class);
            $this->assertStringContainsString("returned object of class 'stdClass'", $e->getMessage());
        }
    }

    public function testRegisteredCallableIsRejected(): void
    {
        $registry = new InstanceRegistry();
        $registry->register(Handler::class, 'strtoupper');
        $resolver = new CallbackResolver($registry);

        try {
            $resolver->resolve(Handler::class . '@instanceMethod');
            $this->fail('Expected CallbackInvalidException for registered callable');
        } catch (CallbackInvalidException $e) {
            $this->assertSame('not_callable', $e->reason);
            $this->assertSame(Handler::class, $e->class);
            $this->assertStringContainsString('is not an object', $e->getMessage());
        }
    }

    public function testRegisteredObjectOfWrongClassIsRejected(): void
    {
        $registry = new InstanceRegistry();
        $registry->register(Handler::class, new \stdClass());
        $resolver = new CallbackResolver($registry);

        try {
            $resolver->resolve(Handler::class . '@instanceMethod');
            $this->fail('Expected CallbackInvalidException for registered wrong class');
        } catch (CallbackInvalidException $e) {
            $this->assertSame('not_callable', $e->reason);
            $this->assertSame(Handler::class, $e->class);
            $this->assertStringContainsString("is an instance of 'stdClass'", $e->getMessage());
        }
    }

    public function testEmptyHandlers(): void
    {
        $resolver = new CallbackResolver();

        foreach ([null, '', []] as $empty) {
            try {
                $resolver->resolve($empty);
                $this->fail('Expected CallbackInvalidException for empty handler');
            } catch (CallbackInvalidException $e) {
                $this->assertSame('empty', $e->reason);
            }
        }
    }

    public function testUnsupportedHandlerTypes(): void
    {
        $resolver = new CallbackResolver();

        foreach ([42, new \stdClass(), [new Handler(), 'instanceMethod']] as $handler) {
            try {
                $resolver->resolve($handler);
                $this->fail('Expected CallbackInvalidException for unsupported handler');
            } catch (CallbackInvalidException $e) {
                $this->assertSame('handler_not_supported', $e->reason);
            }
        }
    }

    public function testInternalRegistryWhenRememberTrueWithoutRegistry(): void
    {
        $resolver = new CallbackResolver(remember: true);

        $first = $resolver->resolve(Handler::class . '@instanceMethod');
        $second = $resolver->resolve(Handler::class . '@instanceMethod');

        $this->assertSame($first[0], $second[0]);
        $this->assertSame(1, Handler::$instances);
    }

    public function testLeadingBackslashClassMatchesRegisteredInstance(): void
    {
        $registry = new InstanceRegistry();
        $instance = new Handler('registered');
        $registry->register('\\' . Handler::class, $instance);
        $resolver = new CallbackResolver($registry);

        $fromSlash = $resolver->resolve('\\' . Handler::class . '@instanceMethod');
        $fromPlain = $resolver->resolve(Handler::class . '@instanceMethod');

        $this->assertSame($instance, $fromSlash[0]);
        $this->assertSame($instance, $fromPlain[0]);
        $this->assertSame('registered', call_user_func($fromSlash));
    }

    public function testLeadingBackslashStaticClassIsNormalizedInResult(): void
    {
        $resolver = new CallbackResolver();

        $callable = $resolver->resolve('\\' . Handler::class . '::staticMethod');

        $this->assertSame([Handler::class, 'staticMethod'], $callable);
        $this->assertSame(0, Handler::$instances);
        $this->assertSame('static', call_user_func($callable));
    }

    public function testRememberStoresNormalizedKey(): void
    {
        $registry = new InstanceRegistry();
        $resolver = new CallbackResolver($registry, remember: true);

        $resolver->resolve('\\' . Handler::class . '@instanceMethod');

        $this->assertNotNull($registry->get(Handler::class));
        $this->assertSame($registry->get(Handler::class), $registry->get('\\' . Handler::class));
    }
}
