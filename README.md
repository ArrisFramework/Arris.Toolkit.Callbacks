# Arris.Toolkit.Callbacks

Разбор описания хендлера (коллбэка) в PHP-callable.

Пакет превращает описание хендлера — `Closure`, имя функции, `'Class@method'`,
`'Class::method'`, `[Class::class, 'method']`, `[Class::class]` — в готовый `callable`.
Инстанцированием нестатических методов, реестром предрегистрированных инстансов и фабрикой
управляет `CallbackResolver`. Параметры вызова и само исполнение остаются за потребителем.

- PHP `^8.2` (проверено на 8.2 и 8.4)
- рантайм-зависимостей нет
- namespace `Arris\Toolkit\`

## Установка

```sh
composer require karelwintersky/arris.toolkit.callbacks
```

## Быстрый старт

```php
use Arris\Toolkit\CallbackResolver;

$resolver = new CallbackResolver();

$callable = $resolver->resolve('App\Handlers\OrderHandler@handle');
$result = call_user_func_array($callable, ['order_id' => 42]);
```

## Поддерживаемые формы

| Форма | Поведение |
|---|---|
| `Closure` (в т.ч. first-class callable `strlen(...)`) | возвращается как есть |
| `'my_function'`, `'Vendor\\fn'` | `function_exists()` → имя функции |
| `'Class@method'` | `class_exists()` + `method_exists()` + Reflection: static → `[Class::class, 'method']` без создания инстанса; иначе → `[объект, 'method']` |
| `'Class@'` | то же, метод `__invoke` |
| `'Class::method'` | только static → `[Class::class, 'method']` без создания инстанса; нестатический метод → `not_callable` (используйте `'Class@method'`) |
| `[Class::class, 'method']` | то же, что `'Class@method'` |
| `[Class::class]` | `[объект, '__invoke']` |

Лишние элементы массива-хендлера игнорируются: используются только `[0]` и `[1]`.
`[Class::class, null]` или нестроковый метод — `handler_not_supported`.

Строка без разделителей всегда трактуется как имя функции: `'Class'` не означает
`__invoke`, для этого используйте `[Class::class]` или `'Class@'`.

### Не поддерживается

- `[object, 'method']` и invokable-объект напрямую — передайте имя класса или `Closure`;
- `[handler, params]` — форма адаптера Cache (`params` разбирает адаптер до вызова резолвера);
- интерфейс или трейт в качестве имени класса — `handler_not_supported`
  (интерфейс нельзя инстанцировать, его методы абстрактны; вызов статических методов трейта
  deprecated с PHP 8.2 — передайте реализующий класс);
- абстрактные, приватные и защищённые методы — `not_callable`.

### Правила разбора

- `class_exists()`/`function_exists()` вызываются с автозагрузкой; имена хендлеров должны
  приходить из конфигурации, а не из пользовательского ввода;
- ведущий `\` в имени класса игнорируется: `'\Foo\Bar@m'` эквивалентен `'Foo\Bar@m'`
  (в реестре, исключениях и возвращаемом `[Class, method]` — без ведущего `\`);
- `'Class::method'` — синтаксис статического вызова: нестатический метод отвергается
  (`not_callable`), для инстанс-методов используйте `'Class@method'` или `[Class::class, 'method']`;
- при создании инстанса ошибка `new`/фабрики (например, обязательный конструктор или
  абстрактный класс) оборачивается в `CallbackInvalidException` с `reason: instantiation_failed`;
- если класса нет в реестре, инстанс создаётся через фабрику или `new $class()`.

## Фабрика и DI

```php
$resolver = new CallbackResolver(
    factory: static fn(string $class): object => $container->get($class)
);
```

Фабрика вызывается только для нестатических методов, когда класса нет в реестре.
Если фабрика выбросит исключение, вернёт не объект или объект другого класса —
`CallbackInvalidException` (`instantiation_failed`), исходное исключение доступно
в `$e->cause` и `$e->getPrevious()`.

## InstanceRegistry

Реестр инстансов — два независимых набора: предрегистрация и memo:

```php
use Arris\Toolkit\InstanceRegistry;

$registry = new InstanceRegistry();

$registry->register(MyHandler::class, new MyHandler($dependency)); // предрегистрация

$instance = $registry->get(MyHandler::class);   // object|callable|null
$registry->clearMemo();                          // сбросить только memo
$registry->clear();                              // сбросить всё
```

- `register()` перекрывает memo;
- `remember(string $class, callable $create)` — вернуть существующий инстанс или создать
  через `$create` и запомнить;
- ключи реестра нормализуются: ведущий `\` отбрасывается, `\Foo\Bar` ≡ `Foo\Bar`.

```php
use Arris\Toolkit\CallbackResolver;
use Arris\Toolkit\InstanceRegistry;

$registry = new InstanceRegistry();
$resolver = new CallbackResolver($registry, remember: true);

// первый resolve создаст инстанс и запомнит его,
// последующие resolve для того же класса вернут тот же объект
$handler = $resolver->resolve(MyHandler::class . '@handle');
```

## CallbackResolver

```php
final class CallbackResolver
{
    public function __construct(
        ?InstanceRegistry $instances = null,
        ?callable $factory = null,   // callable(string $class): object
        bool $remember = false,      // запоминать созданные инстансы в реестре
    );

    /** @throws CallbackException */
    public function resolve(mixed $handler): callable;
}
```

- `$instances` — реестр предрегистрации (и memo при `$remember = true`). Если не передан и
  `$remember = true`, резолвер создаёт внутренний реестр;
- `$remember = false` (по умолчанию) — каждый `resolve()` нестатического метода создаёт
  новый инстанс; `$remember = true` — один инстанс на класс;
- реестр передаётся объектом, поэтому изменения видны владельцу (например, `AppRouter`
  держит два реестра: `addHandler()` — без memo, `addHandlerMiddleware()` — с memo).

## Исключения

```
Arris\Toolkit\Exceptions\CallbackException extends RuntimeException
├── CallbackInvalidException
└── CallbackNotFoundException
```

Оба наследника содержат машиночитаемые поля:

```php
$e->reason;    // string
$e->class;     // ?string
$e->method;    // ?string
$e->function;  // ?string
$e->cause;     // ?Throwable (дублируется в getPrevious())
```

| `reason` | Когда |
|---|---|
| `empty` | хендлер `null`, `''` или `[]` |
| `handler_not_supported` | неподдерживаемый тип/форма: число, объект, `[object, ...]`, интерфейс, трейт, пустой класс/метод, нестроковый метод |
| `class_not_found` | класс не существует |
| `method_not_found` | метод не существует |
| `function_not_found` | функция не существует |
| `not_callable` | метод не публичный, абстрактный, нестатический в форме `Class::method`, либо в реестре зарегистрирован не объект/объект другого класса |
| `instantiation_failed` | не удалось создать инстанс (конструктор/фабрика/абстрактный класс/фабрика вернула не объект или объект другого класса) |

Пример обработки:

```php
use Arris\Toolkit\Exceptions\CallbackInvalidException;
use Arris\Toolkit\Exceptions\CallbackNotFoundException;

try {
    $callable = $resolver->resolve($handler);
} catch (CallbackNotFoundException $e) {
    // нет класса/метода/функции: $e->reason, $e->class, $e->method, $e->function
} catch (CallbackInvalidException $e) {
    // неверная форма, непубличный/абстрактный метод, ошибка инстанцирования
}
```

Адаптеры (например, `Arris\AppRouter`) ловят `CallbackException` и оборачивают в своё
исключение с контекстом; `CacheCallbackException` в Cache остаётся самостоятельным классом.

## Тесты

```sh
make test
# или
vendor/bin/phpunit
```

## Лицензия

MIT
