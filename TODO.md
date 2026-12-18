# TODO: Arris.Toolkit.Callbacks — общий пакет разбора коллбэков

Статус: пакет v1 реализован (2026-12-15); Router 2.6.0 переведён на CallbackResolver; интеграция в Cache — TODO.
Версия документа: rev 4, 2026-12-15 (rev 3 — 2026-12-15, rev 2 — 2026-12-11, rev 1 — 2026-11-08).
Сверено с кодом: `arris.cache` **1.3.0** (`CacheHelper::compileCallbackHandler()`,
`Cache::addRule()`), `arris.router` **2.5.6** (`AppRouter::compileHandler()`,
`compileHandlerMiddleware()`, `addRoute*()`, `dispatch()`, `init()`).
Характеризующие тесты Router: `tests/RouterHandlersTest.php` (20 тестов, добавлены 2026-12-15).
Номера строк в документе не фиксируются: Router активно правится, привязка — к методам.
Связанные пакеты: `karelwintersky/arris.cache`, `karelwintersky/arris.router`.

## 1. Контекст

Одна и та же задача — «превратить описание хендлера в callable» — решается в двух пакетах
двумя разными способами, и реализации уже разошлись.

Ключевое различие уровней:

- **Cache** принимает `action` — это **команда Cache**: для коллбэк-правила это
  `handler` + `params` (конверт `[handler, params]`), либо SQL-строка, либо RAW-данные.
  Cache сам разбирает конверт, сохраняет `params` и вызывает `call_user_func_array($callable, $params)`.
- **Router** принимает **только `handler`**; params приходят из матчинга маршрута
  (`$routeInfo[2]`) как именованные аргументы.

| | Cache | Router |
|---|---|---|
| Точка входа | `CacheHelper::compileCallbackHandler($actor, $logger)` | `AppRouter::compileHandler()` / `compileHandlerMiddleware()` |
| Что на входе | `action`: конверт `[handler, params]` или handler | handler как есть |
| Результат | всегда `[callable, array $params]` | `callable` (`array`/`Closure`/`string`) |
| Params | часть описания правила | из `$routeInfo[2]` в момент вызова |
| Инстансы | создаются на каждый вызов | создаются на каждый `dispatch()` |
| Предрегистрация | нет | `addHandler()` / `addHandlerMiddleware()` |
| Кеш инстансов | нет | memoize **только** в middleware-ветке |
| Reflection | нет (эвристики по `@`/`::`) | да, для `Class@method` / `Class@` |
| Пустой handler | исключение | `null`/`[]`: исключение на регистрации или no-op по `OPTION_ALLOW_EMPTY_HANDLERS` |
| Namespace-префикс | нет | да, только для строковых хендлеров |
| Исключение | `CacheCallbackException` | `AppRouterHandlerError` (+ контекст роута) |
| Логгер | обязательный параметр | статический логгер роутера |

### 1.1. Важные уточнения

1. **`self::$instances` — реестр предрегистрации, а не кеш компиляции.**
   Заполняется только `addHandler()`. `compileHandler()` его читает и никогда не пишет:
   если класса нет, создаётся новый инстанс и не сохраняется. Non-static `Class@method`
   тоже создаёт новый инстанс на каждый `dispatch()`. Memoize есть только у middleware
   (`$instances_middlewares[$class] = new $class()`) и у `addHandlerMiddleware()`.
2. **`$is_middleware` в `compileHandler()` не используется** — он есть только в сигнатуре;
   `dispatch()` передаёт третий аргумент `'default'`, который молча игнорируется. В новый
   API это не тащить.
3. **Сброс реестров.** `init()` с 2.5.0 полностью сбрасывает `$rules`, `$route_names`,
   `$routeInfo`, `$instances`, `$instances_middlewares`, namespace/prefix, алиасы,
   исключения и все опции.
4. **`[object, 'method']` Router не поддерживает.** На 2.5.6 это падает ещё на регистрации:
   `getInternalRuleKey()` конкатенирует объект в строку →
   `Error: Object of class ... could not be converted to string`
   (зафиксировано в `RouterHandlersTest::testArrayWithObjectHandlerThrowsAtRegistration`).
5. **PHP-констрейнт расходится:** Router объявляет `"php": "8.*"`, Cache — `^8.2`,
   новый пакет в заготовке — `^8.2`. Решить, поднимать ли минимум Router до 8.2 в миноре
   или делать 3.0.0 (см. §6.3, §9).
6. **Конверт Cache `[handler, params]` — не форма хендлера.** `handler` внутри может быть
   `Closure`, строкой (`'function'`, `'Class@method'`, `'Class::method'`). Params — массив,
   который Cache формирует при объявлении правила (например,
   `[ "\AJUR\Toolkit\Currency::loadFile", [ getenv('STORAGE.CURRENCY') ] ]` — `getenv()`
   вычисляется сразу, при описании правила). Резолвер получает **только `handler`** и про
   params ничего не знает.
7. **Пустой handler в Router 2.5.6** (`null`, `[]`, `''` — `empty($handler)`) регулируется
   `OPTION_ALLOW_EMPTY_HANDLERS`:
   - `false` (default) → `AppRouterHandlerError` на **этапе регистрации** (`assertHandlerAllowed()`),
     правило и имя не создаются;
   - `true` → правило и имя регистрируются, `dispatch()` хендлер не вызывает, middleware
     выполняются.
   `$route` типизирован `string`: `null`/не-строка → `TypeError` на регистрации.
8. **`addHandler()` и строковая форма `'Class@method'`.** В 2.5.6 предрегистрация
   применяется только к массивной форме `[Class, method]`; `'Class@method'` всегда создаёт
   новый инстанс (зафиксировано в `RouterHandlersTest::testPreRegisteredInstanceIsIgnoredByStringClassHandlerFormCurrentBehavior`).
   Миграция по контракту §5.4 должна это исправить.
9. **`InstanceRegistry` передаётся объектом, не по ссылке.** В PHP объект передаётся по
   handle: `register()`/`remember()` внутри резолвера видны снаружи. Сырой массив инстансов
   передавать не надо (иначе понадобился бы `&` или возврат значения).
10. **Инстанциирование — на стороне резолвера (вариант A).** Резолвер получает
    `InstanceRegistry` + `factory`, сам решает static/instance и возвращает native callable
    (`Closure` / строка-функция / `[Class, method]` / `[object, method]`). DTO с
    `class/method/isStatic` не нужен: потребители всё равно вызывают `call_user_func_array()`,
    а метаданные нужны только в исключениях (`class`, `method`, `function`, `cause`).
    Альтернатива (резолвер возвращает DTO, инстанциируют адаптеры) отклонена: она
    дублирует политики жизненного цикла в Cache и Router.
11. **`$remember` управляет только записью созданных инстансов.** Предрегистрация
    (`addHandler*`) читается всегда. `remember: false` — каждый `resolve()` создаёт новый
    объект (если нет предрегистрации); `remember: true` — созданный объект сохраняется в
    `InstanceRegistry` и переиспользуется. Default — `false`.
12. **Middleware и предрегистрация.** `addHandlerMiddleware(AuthMiddleware::class, $instance)`
    кладёт готовый инстанс (с аргументами конструктора) в middleware-реестр; и `before`,
    и `after` с тем же классом получают один и тот же инстанс (ключ — класс, как и в
    текущем `$instances_middlewares`). Класс без обязательного конструктора может быть
    создан резолвером; при `remember: true` он мемоизируется. Handler- и middleware-реестры
    разные (`addHandler` vs `addHandlerMiddleware`) — как и сейчас.
13. **Middleware и статика.** В 2.5.6 `compileHandlerMiddleware()` не использует Reflection и
    создаёт инстанс даже для строкового `'Class@staticMethod'`. Новый резолвер применит
    Reflection и к middleware: static → `[Class, method]` без инстанса. В реальных
    приложениях middleware-статические не встречаются (посредники — динамические методы,
    обычно без конструктора), так что это безопасный bugfix.

## 2. Решение

Вынести **разбор и резолв хендлера** в отдельный пакет **`karelwintersky/arris.toolkit.callbacks`**
(namespace `Arris\Toolkit`). Пакет v1 — только `resolve(handler): callable`:

- не знает про params, SQL/RAW, правила Cache;
- не знает про namespace-префикс, пустые хендлеры, логгер, контекст роута и исключения адаптеров;
- не выполняет вызов (исполнение остаётся у Cache и Router);
- не имеет `compile()`, `resolveMiddleware()` и режимов `arrayForm`:
  - конверт `[handler, params]` разбирает сам Cache;
  - «запоминать ли инстанс» задаётся флагом `$remember` при инициализации резолвера.

Адаптеры:
- **Cache**: `splitAction()` → `[handler, params]`, валидация params/пустого handler с прежними
  текстами, `CallbackResolver::resolve(handler)`, возврат `[callable, params]`.
- **Router**: два резолвера — handler (`remember: false`) и middleware (`remember: true`),
  каждый со своим `InstanceRegistry`; маппинг `CallbackException` → `AppRouterHandlerError`
  с контекстом.

Имя пакета и namespace зафиксированы заготовкой `composer.json` в этом репозитории:

```
karelwintersky/arris.toolkit.callbacks
"Arris\\Toolkit\\": "src/"
```

## 3. Поддерживаемые сейчас формы (as-is, контракт совместимости)

### 3.1. Cache

Вход: `Cache::addRule($rule_name, ...)` с `source` = `RULE_SOURCE_CALLBACK` /
`RULE_SOURCE_UNDEFINED`; `action` — конверт Cache. Компиляция:
`CacheHelper::compileCallbackHandler($action, $logger)` → `[$callable, $params]`.
Вызов: `call_user_func_array($callable, $params)`.

| # | Форма `action` | Что делает | Кто разбирает |
|---|---|---|---|
| C1 | `Closure` | — | resolver |
| C2 | `'my_function'`, `'Vendor\\fn'` | `function_exists` | resolver |
| C3 | `'Class@method'` | `class_exists`, `method_exists`, `new Class` (без Reflection) | resolver |
| C4 | `'Class::method'` | `class_exists`, `method_exists`, `[Class, method]` (для нестатического ломается) | resolver |
| C5 | `[handler]`, handler — `Closure` или строка C2–C4, params = `[]` | разбор конверта | **Cache adapter** |
| C6 | `[handler, params]`, `params` — массив | params из описания | **Cache adapter** |

Ограничения и особенности (BC):

- пустой **внутри конверта** handler (`[]`, `['']`, `[null]`) → `CacheCallbackException("Callback handler is empty")`;
- `params` не массив → `"Second argument of callback array MUST be an array of params"`
  (поэтому `[Class, 'method']` для Cache — невалидный конверт, не форма хендлера);
- handler не `Closure` и не строка (например `[42]`) → `"First argument of callback array is NOT a string"`;
- `$action` целиком не `Closure`/строка/массив (`null`, объект, `42`) → `"Callback handler MUST be a Closure, a string or an array"`;
  порядок проверок важен: `params` проверяется раньше типа handler (`[42, 'x']` → ошибка params);
- строка нормализуется в `[строка]`, поэтому `['Class@method']` и `['function']` работают;
- `@` распознаётся при `strpos($handler, '@') > 0`;
- `Class::method` для нестатического метода проходит `method_exists` и падает позже
  `TypeError: non-static method ... cannot be called statically` (исправляется в §5.1);
- `Class@method` для статического метода всё равно создаёт инстанс;
- `new $class` без аргументов: обязательный конструктор → `ArgumentCountError` мимо
  `CacheCallbackException`;
- видимость не проверяется: `private`/`protected` проходят `method_exists` и падают на вызове;
- `[Class, 'method']`, `[object, 'method']`, invokable object, `'Class'` → `__invoke`
  **не поддерживаются**;
- кеша инстансов нет, DI нет, логгер обязателен.

Фактическое использование в `/home/arris/_PHP/www` (2026-12-15): `Closure` — 64,
`[Class::method, params]` — 23, SQL-строки — 13, переменная — 1. В части проектов
встречается старый config-array вызов `Cache::addRule('name', ['source'=>..., ...])`,
который не соответствует текущей сигнатуре `addRule()` — вероятно, там зафиксирована
старая версия Cache; для контракта резолвера важна форма `action`, а не способ вызова.

### 3.2. Router 2.5.6

Вход: `AppRouter::get/post/put/patch/delete/head/options/any(string $route, $handler, $name)`,
`addRoute($httpMethod, string $route, $handler, $name)`.
При `dispatch()` строковый handler с непустым namespace роута получает префикс
`"{$namespace}\\{$handler}"`; массивы и `Closure` — без префикса.
Компиляция: `compileHandler($handler)`; middleware — `compileHandlerMiddleware($handler)`.
Вызов: handler — `call_user_func_array($actor, $routeInfo[2])` (именованные аргументы);
middleware — `call_user_func_array($mw, [self::$uri, self::$routeInfo])`.

| # | Форма | Что делает | Результат |
|---|---|---|---|
| R1 | `Closure` | — | `Closure` |
| R2 | `'my_function'`, `'Vendor\\fn'` | `function_exists` (+namespace-префикс) | строка |
| R3 | `'Class@method'` | `class_exists`, `method_exists`, `ReflectionMethod::isStatic()` | static → `['Class','method']`; иначе → `[new Class,'method']` |
| R4 | `'Class@'` | метод по умолчанию `__invoke`, далее как R3 | `[new Class,'__invoke']` или `['Class','__invoke']` |
| R5 | `[Class::class, 'method']` | `class_exists`, `method_exists`; инстанс из `$instances`, если класс предрегистрирован; иначе `new Class` | `[instance|class, 'method']` |
| R6 | `[Class::class]` (или массив не из 2 элементов) | метод `__invoke` | `[instance, '__invoke']` |
| R7 | `[Class::class, 'staticMethod']` | статичность **не** проверяется | `[new Class, 'staticMethod']` (создаёт инстанс) |
| R8 | `null`, `[]`, `''` | пустой handler | `OPTION_ALLOW_EMPTY_HANDLERS=false` → `AppRouterHandlerError` на регистрации; `true` → правило+имя, dispatch no-op, middleware выполняются |
| R9 | `addHandler($class, $instance)` | предрегистрация инстанса | `$instances[$class]`; в 2.5.6 работает только для R5/R6, **не** для R3 |
| R10 | `addHandlerMiddleware($class, $instance)` | предрегистрация + memoize | `$instances_middlewares[$class]` |
| R11 | middleware (before/after) | формы R1–R8; созданный инстанс **мемоизируется**; получает `($uri, $routeInfo)` | `callable` |

Не поддерживаются: `'Class::method'` (уходит в `function_exists` → `AppRouterHandlerError`),
`[object, 'method']` (`Error` на регистрации), `[handler, params]`, invokable object,
`'Class'` строкой → `__invoke`.

Фактическое использование в `/home/arris/_PHP/www` (16 приложений, 342 регистрации):
`[Class::class, 'method']` — 278, `'Class@method'` — 34, `Closure` — 14,
`[__CLASS__, 'method']` — 8, переменная-callable — 8; `'Class::method'` как реальный
handler — 0 (только комментарий и строки лога), `'Class@'` — 0 (только стенд).
Middleware (36 group-вызовов): 15 × массив, 1 × `'Class@method'`, 3 × переменная, 2 × `[]`.
`addHandler()` — 1 реальное приложение (`dch_spb_breakfast`), `addHandlerMiddleware()` —
только стенд. Примечание: часть проектов написана под старые версии API
(`group([...])`, старый формат `addAlias([['name'=>...]])`).

### 3.3. Сводная матрица

| Возможность | Cache | Router |
|---|---|---|
| `Closure` / first-class callable | + | + |
| `'function'` | + | + |
| `'Class@method'` | + (без Reflection) | + (Reflection) |
| `'Class::method'` | + (для static) | − |
| `[Class, method]` | − (конверт Cache) | + |
| `[object, method]` | − | − |
| `[Class]` → `__invoke` | − | + |
| `[handler, params]` | + (конверт Cache) | − |
| invokable object / `'Class'` | − | − |
| namespace-префикс для строк | − | + (только строки) |
| предрегистрация инстансов | − | + |
| memoize инстансов | − | только middleware |
| пустой handler | исключение | регистрация: исключение / no-op по опции |

## 4. API пакета (v1)

Два класса, три исключения, ноль рантайм-зависимостей (логгер не нужен: логируют адаптеры).
Синтаксис — обычный PHP 8.2 без constructor property promotion (явные свойства и
присваивание в конструкторе — читаемость важнее краткости).

```php
namespace Arris\Toolkit;

final class CallbackResolver
{
    private ?InstanceRegistry $instances;

    /** @var \Closure(string): object|null */
    private ?\Closure $factory;

    private bool $remember;

    /**
     * @param InstanceRegistry|null $instances реестр предрегистрации и (при $remember) memoize
     * @param callable(string): object|null $factory фабрика инстансов; по умолчанию new $class()
     * @param bool $remember запоминать ли созданные резолвером инстансы в реестре
     */
    public function __construct(
        ?InstanceRegistry $instances = null,
        ?callable $factory = null,
        bool $remember = false
    ) {
        $this->instances = $instances;
        $this->factory = $factory !== null ? \Closure::fromCallable($factory) : null;
        $this->remember = $remember;
    }

    /** Разбор handler -> callable. Пустой/невалидный -> CallbackException. */
    public function resolve(mixed $handler): callable;
}
```

Пояснения:

- **`$instances`** — объект `InstanceRegistry`. Предрегистрация (`register()`) читается
  всегда; созданный инстанс пишется в реестр (`remember()`) только при `$remember = true`.
  Передаётся как объект (по handle), поэтому изменения видны владельцу реестра — `&` не нужен.
  Если `$instances === null` и `$remember = true`, резолвер создаёт внутренний реестр.
- **`$factory`** — `?callable(string $class): object`; роль: создание инстанса, когда класса
  нет в предрегистрации. Нужен для DI-контейнера (`fn($class) => $container->get($class)`),
  классов с аргументами конструктора (`fn($class) => new $class($arg)`), тестовых подмен.
  По умолчанию — `new $class()`. Для статических методов и предрегистрированных классов
  фабрика не вызывается. `ArgumentCountError`/исключение фабрики заворачиваются в
  `CallbackInvalidException(reason: instantiation_failed, cause: ...)`.
  Свойство типизировано `?\Closure`, потому что `callable` нельзя использовать как тип
  свойства; параметр конструктора — `?callable`.
- **`$remember`** — ровно одно поведение: сохранять ли созданный инстанс в реестре.
  Default `false`. Router: handler-резолвер `remember: false`, middleware-резолвер
  `remember: true`; Cache — без реестра.

```php
final class InstanceRegistry
{
    /** Предрегистрация (addHandler/addHandlerMiddleware). Перекрывает memo. */
    public function register(string $class, object|callable $instance): void;

    public function get(string $class): object|callable|null;

    /** Найти или создать через $create и запомнить (memoize). */
    public function remember(string $class, callable $create): object|callable;

    /** Сбросить memo, не трогая предрегистрацию. */
    public function clearMemo(): void;

    public function clear(): void;
}
```

Router владеет двумя реестрами и двумя резолверами:

```php
$handlerRegistry    = new InstanceRegistry(); // addHandler()
$middlewareRegistry = new InstanceRegistry(); // addHandlerMiddleware()

$handlerResolver    = new CallbackResolver($handlerRegistry,    remember: false);
$middlewareResolver = new CallbackResolver($middlewareRegistry, remember: true);
```

`init()` вызывает `clear()` на обоих реестрах (сбрасывает и предрегистрацию, и memo).

Исключения:

- `CallbackException extends RuntimeException` — базовое;
- `CallbackNotFoundException extends CallbackException` — класс/метод/функция не найдены;
- `CallbackInvalidException extends CallbackException` — форма/видимость/инстанцирование/пустой handler.

`CallbackInvalidException`/`CallbackNotFoundException` несут машиночитаемые поля:

```php
public readonly string $reason;    // empty|handler_not_supported|class_not_found|
                                   // method_not_found|function_not_found|not_callable|
                                   // instantiation_failed
public readonly ?string $class;
public readonly ?string $method;
public readonly ?string $function;
public readonly ?Throwable $cause; // ArgumentCountError, ReflectionException и т.п.
```

Сознательно **не входят** в пакет: `compile()`, `resolveMiddleware()`, `arrayForm`,
`allowEmpty`, `forms`/whitelist, `use_reflection`, кеш методов, `invoke()`,
VO `CallbackDefinition`, логгер, namespace-префикс.

### 4.1. Соответствие текущему поведению

| Требование | Как выполняется |
|---|---|
| Cache: разбор `[handler, params]` | `Cache::splitAction()` в адаптере, **до** резолвера |
| Cache: `params` — обязательно массив | адаптер, до резолвера |
| Cache: пустой handler → исключение | адаптер (или `resolve()` с маппингом) |
| Cache: `Class@method` → `new Class` без кеша | resolver без реестра, `remember: false` |
| Cache: `Class::method` static → `[Class, method]`; instance → инстанс (bugfix §5.1) | Reflection в resolver |
| Cache: возврат `[callable, params]` | адаптер |
| Router: `Closure`, функции, `Class@method`, `Class@`, `[Class, method]`, `[Class]` | `handlerResolver->resolve()` |
| Router: `[Class, method]` новый инстанс на dispatch | `remember: false` (+ `get()` для предрегистрации) |
| Router: middleware memoize | `middlewareResolver` с `remember: true` |
| Router: `addHandler*` | `InstanceRegistry` в адаптере (два реестра) |
| Router: `addHandler` для `'Class@method'` (bugfix) | resolver читает `get()` для любой формы |
| Router: middleware static → без инстанса (bugfix) | Reflection в resolver |
| Router: namespace-префикс | остаётся в `AppRouter::dispatch()`, пакет о нём не знает |
| Router: пустой handler | обрабатывает `AppRouter` до резолвера (регистрация / no-op) |
| Router: контекст ошибки | адаптер ловит `CallbackException` → `AppRouterHandlerError` |

## 5. Контракт совместимости (что значит «бесшовно»)

Минорная версия Cache/Router допустима, только если выполняются все пункты:

1. Публичный API не меняется: сигнатуры `CacheHelper::compileCallbackHandler()`,
   `AppRouter::compileHandler*()`, `addHandler*()` сохраняются.
2. Типы исключений не меняются: `CacheCallbackException` остаётся самостоятельным классом,
   `AppRouterHandlerError` — со своим `getInfo()` и кодом 500. Адаптеры оборачивают
   `CallbackException` (`previous` сохраняется).
3. Тексты, которые проверяются тестами, сохраняются:
   Cache — `"Callback handler is empty"`,
   `"Second argument of callback array MUST be an array of params"`,
   `"First argument of callback array is NOT a string"`, код `500` для not-found;
   Router — тип исключения и `getInfo()` (`request`, `uri`, `method`, `info`, `rule`).
4. Идентичность инстансов сохраняется:
   - Cache: новый инстанс на каждый `compileCallbackHandler()` для `Class@method`;
     для `Class::method` static инстанс не создаётся;
   - Router handler: новый инстанс на каждый `dispatch()`; предрегистрация через
     `addHandler*()` перекрывает создание **для всех форм**, включая `'Class@method'`
     (исправление текущего расхождения, см. §1.1 п.8);
   - Router middleware: один инстанс на жизненный цикл `init()` (memoize); предрегистрация
     перекрывает; `init()` сбрасывает оба реестра (см. также §6.5 про `dispatch($request)`
     и сброс memo на запрос).
5. Пустой handler: Cache — исключение; Router — обрабатывается `AppRouter` до резолвера.
6. Namespace-префикс для строковых хендлеров остаётся в Router.

### 5.1. Разрешённые изменения (bugfix, не ломают BC)

- Router: `addHandler()` начинает применяться и к `'Class@method'`/`'Class@'`, а не только
  к `[Class, method]` (сейчас строка создаёт новый инстанс — см. характеризующий тест).
- `'Class::method'` для нестатического метода: вместо `TypeError` — создание инстанса
  (Cache; сейчас форма просто нерабочая).
- `'Class@staticMethod'` при обязательном конструкторе: инстанс не создаётся
  (Router уже так делает; Cache — перестанет создавать; middleware — начнёт вести себя так же).
- `[Class, 'staticMethod']`: инстанс не создаётся (сейчас Router создаёт — характеризующий
  тест `testArrayHandlerWithStaticMethodStillInstantiates`; решение — в §9).
- `private`/`protected` метод: `CallbackInvalidException` вместо позднего `TypeError`
  (проверка `is_callable`).
- `ArgumentCountError` при создании инстанса заворачивается в `CallbackException`
  (`reason: instantiation_failed`).
- Cache может стать чуть терпимее: invokable object и `[object, 'method']` начнут работать
  вместо исключения — если это нежелательно, адаптер оставляет предпроверку типа.

Всё остальное — только мажорная версия.

## 6. Версии и миграция

### 6.1. Пакет `arris.toolkit.callbacks` 1.0.0

**Сделано (2026-12-15):** `CallbackResolver`, `InstanceRegistry`, `Exceptions/*`, `phpunit.xml`,
`tests/` (29 тестов / 80 assertions); `composer.json` очищен (phpunit `^11`, autoload-dev, scripts);
`composer.lock`/`.phpunit.cache` в `.gitignore`. Пакет подключён к Router через path-repository
(`../Arris.Toolkit.Callbacks`, symlink).

Заготовка уже есть: `composer.json` + пустой `src/` + `.gitignore` + `LICENSE`.
Перед реализацией:

- убрать дублирующийся ключ `require` в `composer.json` (сейчас их два: пустой и
  `{"php": "^8.2"}`); итог — `require: {"php": "^8.2"}`, `require-dev`: phpunit (выбрать
  `^10.5` или `^11` под окружение), `scripts.test`;
- `src/`: `CallbackResolver`, `InstanceRegistry`, `Exceptions/` (3 класса);
- тесты (см. §7.1);
- README + AGENTS.md + строка `karelwintersky/arris.toolkit.callbacks` в глобальной карте
  `~/.config/opencode/AGENTS.md`.

### 6.2. Cache → 1.4.0 (minor)

- `composer require karelwintersky/arris.toolkit.callbacks ^1`;
- `CacheHelper::compileCallbackHandler()` остаётся, внутри:
  1. `splitAction($actor)` → `[handler, params]` (конверт Cache);
  2. валидация params/пустого handler с прежними текстами;
  3. `CallbackResolver::resolve($handler)` (без реестра);
  4. маппинг `CallbackException` → `CacheCallbackException`;
- `Cache::addRule()` не меняется;
- `CacheCallbackException` не трогаем (никакого нового родителя);
- прогон существующего сьюта без правок ожиданий (по данным rev 2 на 1.3.0 — 130 тестов /
  340 assertions; перепроверить перед миграцией).

### 6.3. Router → 2.6.0 (minor)

**Сделано (2026-12-15):** `AppRouter` переведён на `CallbackResolver` (handler-резолвер `remember: false`,
middleware-резолвер `remember: true`, два `InstanceRegistry`, маппинг `CallbackException` →
`AppRouterHandlerError`); `addHandler()` теперь работает для `'Class@method'`, `[Class, 'staticMethod']`
и static-middleware не создают инстанс, `'Class::method'` поддержан; сьют 110 тестов / 190 assertions.

- **До** рефакторинга добавлены характеризующие тесты:
  `tests/RouterHandlersTest.php` + `tests/Fixtures/HandlerFixture.php`,
  `tests/Fixtures/RequiredCtorFixture.php` — 20 тестов, полный сьют Router на 2026-12-15:
  **109 тестов / 187 assertions**;
- `composer require karelwintersky/arris.toolkit.callbacks ^1`;
- `compileHandler()` / `compileHandlerMiddleware()` делегируют `CallbackResolver`
  (handler-резолвер `remember: false`, middleware-резолвер `remember: true`);
- `php: "8.*"` → `^8.2` в composer.json (метаданные) — если это считается breaking,
  Router 3.0.0; решить до релиза (см. §9);
- `self::$instances` / `self::$instances_middlewares` → два `InstanceRegistry`, как в §4;
  `addHandler*()` — без изменений сигнатур;
- `init()` сбрасывает оба реестра (`clear()`);
- маппинг `CallbackException` → `AppRouterHandlerError` с прежним контекстом;
- namespace-префикс остаётся в `dispatch()` до вызова резолвера;
- пустой handler остаётся ответственностью `AppRouter` (`assertHandlerAllowed()` + no-op при
  `OPTION_ALLOW_EMPTY_HANDLERS=true`), до резолвера не доходит;
- по итогам миграции обновить характеризующие тесты, которые фиксируют исправленные
  quirks: `testPreRegisteredInstanceIsIgnoredByStringClassHandlerFormCurrentBehavior`,
  `testArrayHandlerWithStaticMethodStillInstantiates` (если §9 решит менять).

### 6.4. Документация

README и AGENTS.md обоих пакетов, строка `karelwintersky/arris.toolkit.callbacks` в
`~/.config/opencode/AGENTS.md`. Обновить `Arris.Cache/AGENTS.md` (проверить актуальную
версию).

### 6.5. Долгоживущие воркеры, AMPHP и `dispatch($request)` — потенциальная фича Router

Сейчас `AppRouter` хранит request-состояние в статике (`$uri`, `$httpMethod`, `$routeInfo`,
`$routeRule`), а конфигурацию — тоже в статике (`$rules`, `$route_names`, алиасы, опции,
реестры инстансов). `init()` сбрасывает **всё**.

Для долгоживущих воркеров (последовательные запросы в одном процессе) нужно разделить:

| Уровень | Что входит | Живёт |
|---|---|---|
| Конфигурация | `$rules`, `$route_names`, алиасы, `$exclusions`, опции, `$current_prefix`, `$current_namespace`, реестры предрегистрации (`addHandler*`), будущий кэш диспетчера | от `init()` до следующего `init()` / перезапуска воркера |
| Запрос | `$uri`, `$httpMethod`, `$route_parts`, `$routeInfo`, `$routeRule`, memoize middleware-инстансы | один запрос |

Предлагаемый минимальный API — **без отдельного `startRequest()` для обычного случая**:

```php
// bootstrap воркера — один раз
AppRouter::init(logger: $logger);
AppRouter::setDefaultNamespace(...);
AppRouter::setOption(...);
AppRouter::addAlias(...);
AppRouter::get('/...', ...);

// на каждый запрос
AppRouter::dispatch([
    'REQUEST_URI'    => '/admin/users/',
    'REQUEST_METHOD' => 'GET',
]);
```

- `dispatch(?array $customDataSource = null): void`:
  - `null` / без аргумента — **текущее поведение**, используются `self::$uri`/`self::$httpMethod`
    от `init()`;
  - массив — те же правила разбора, что в `init()` (`REQUEST_URI` с отрезанием query и
    `rawurldecode`, `REQUEST_METHOD`; пропущенные ключи → `/`, `GET`), обновляет
    `self::$uri`/`self::$httpMethod` на запрос, чтобы middleware/исключения/`getRoutingInfo()`
    видели корректный контекст;
  - `routeInfo`/`routeRule` уже сбрасываются в начале `dispatch()`;
  - при явном аргументе сбрасывать `clearMemo()` у middleware-реестра (но не
    предрегистрацию), чтобы поведение совпадало с FPM («новый запрос — новые
    memo-инстансы middleware»). Персистентность memo между запросами — возможный opt-in позже.

**Потенциальный `beginRequest()` / `startRequest()`** нужен, только если между началом
запроса и `dispatch()` есть код, которому уже нужны `$uri`/`$httpMethod`:

- **условная регистрация роутов/алиасов/опций в зависимости от URI** (например,
  разные наборы маршрутов для `/admin` и `/api`, или per-request алиасы);
- собственный трейсинг/логирование с текущим URI;
- явный per-request сброс memo до dispatch;
- инспекция текущего URI до матчинга.

Возможный будущий контракт (не реализовывать сейчас):

```php
AppRouter::beginRequest(?array $customDataSource = null): void;
// устанавливает/сбрасывает request-состояние, чистит memo middleware,
// не трогая конфигурацию; возможно, плюс getUri()/getHttpMethod()
AppRouter::dispatch(); // без аргумента — использует состояние от beginRequest()
```

Решение о введении `beginRequest()` отложено до появления реального потребителя условной
регистрации; `dispatch($request)` покрывает обычный воркер без него.

**Ограничение AMPHP/конкурентности.** `dispatch($request)` решает проблему
последовательных запросов в одном процессе, но не конкурентных корутин: `self::$uri`,
`self::$httpMethod`, `self::$routeInfo` — единые статические слоты. Если хендлер/middleware
делает `await` и управление уходит другой корутине, вызывающей `dispatch()`, состояние
перезапишется. Полная поддержка конкурентных запросов требует отказа от статического
request-состояния (локальный контекст в `dispatch()` или инстанс роутера) — отдельная
задача v3. Сейчас роутер в ATFinder/ComposerProxy не используется.

## 7. Тесты

### 7.1. Пакет

- формы Cache C1–C4 и Router R1–R7 по отдельности;
- `$remember: false` → два `resolve()` дают разные инстансы; `$remember: true` → один и тот же;
- `InstanceRegistry`: `register` перекрывает `remember`, `clearMemo` не трогает `register`,
  `clear` сбрасывает всё;
- `factory`: вызывается ровно один раз на созданный инстанс; не вызывается для
  статических методов и предрегистрации; исключение фабрики → `instantiation_failed`;
- `reason`-коды для всех ошибок; `previous` пробрасывается;
- статические методы, `private`, обязательный конструктор, несуществующие класс/метод/функция;
- `'Class::method'` static → `[Class, method]`, non-static → инстанс;
- `[Class, 'staticMethod']` → без инстанса (по решению §9);
- без переданного `InstanceRegistry` и `$remember: true` используется внутренний реестр.

### 7.2. Cache

Существующий сьют без изменений ожиданий + делегирование + §5.1; отдельно — `splitAction()`
для конвертов C5/C6 и ошибок params/handler.

### 7.3. Router

Характеризующие тесты уже добавлены (`tests/RouterHandlersTest.php`, 2026-12-15):
R1–R7, `addHandler`/`addHandlerMiddleware`, идентичность инстансов, middleware memoize,
namespace-префикс, `Class::method` и `[object, method]` не поддерживаются.
После миграции — полный сьют + тесты на исправленные quirks.
При реализации §6.5 — тесты на `dispatch($request)` (переопределение URI/метода,
отсутствие влияния на конфигурацию, сброс memo middleware и сохранение предрегистрации),
и на `beginRequest()` (если появится).

## 8. Риски

- **Дрейф идентичности инстансов** — легко случайно включить `remember: true` для обычных
  хендлеров и получить singleton там, где раньше был новый объект.
- **Дрейф исключений**: тексты/коды Cache проверяются тестами; менять только через маппинг.
- **Сброс реестров**: `init()` чистит инстансы (с 2.5.0). Код, предрегистрировавший хендлеры
  до `init()` и полагавшийся на их переживание, меняет поведение — отразить в release notes.
- **PHP-констрейнт** Router `8.*` vs пакет `^8.2` (см. §9).
- **`is_callable`-валидация** может отвергнуть хендлеры, которые сейчас «случайно работают»
  (например, вызов instance-метода статически) — осознанный bugfix, нужен в release notes.
- **Автозагрузка по строке** (`class_exists`/`function_exists`) — строки приходят из
  конфигурации, не из HTTP; пакет не должен ослаблять это правило.
- **Изменение семантики `[Class, staticMethod]`** (если решим не инстанцировать) — затронет
  код, ожидающий создания инстанса (например, счётчики в конструкторе); проверить приложения.
- **`dispatch($request)` и статическое состояние** — в AMPHP с `await` в хендлерах
  конкурентные запросы могут перезаписать `$uri`/`$routeInfo`; в v1 фичи это только
  последовательные воркеры. Отразить в документации.
- **Memo middleware между запросами** — по умолчанию сбрасываем на `dispatch($request)`;
  если кто-то ожидает singleton между запросами, нужно явно документировать/опцию.

## 9. Открытые вопросы

1. **Нормализовать ли ключи реестра** (ведущий `\`)? Сейчас `addHandler('\Foo\Bar')` и
   хендлер `'Foo\Bar@m'` не совпадут — существующая особенность; менять в миноре нельзя,
   можно зафиксировать в документации.
2. **Добавлять ли Router `Class::method`** (`static_method`) — аддитивно, но не в этой
   миграции: сначала бесшовный перенос, потом расширение форм.
3. **PHP-констрейнт:** пакет требует `^8.2`. Повышать ли Router до `^8.2` в миноре 2.6.0,
   или это 3.0.0 / понизить пакет до `^8.0`? Требуется решение до реализации.
4. **`[Class, 'staticMethod']`:** сохранить текущее поведение (создаёт инстанс) или
   использовать Reflection и не создавать? Предлагается исправить (как `Class@staticMethod`).
5. **`[object, 'method']` / invokable object:** оставить неподдерживаемыми или добавить
   в резолвер (аддитивно, Cache станет терпимее)?
6. **`beginRequest()`/`startRequest()`:** вводить ли отдельный метод для URI-зависимой
   регистрации роутов/алиасов/опций (см. §6.5) и какие аксессоры нужны (`getUri()`,
   `getHttpMethod()`)? Пока отложено; `dispatch($request)` — минимальный вариант.
7. **`dispatch($request)`:** формат аргумента — массив в стиле `$_SERVER`
   (`REQUEST_URI`/`REQUEST_METHOD`, как `customDataSource` в `init()`) или отдельные
   `(?string $uri, ?string $method)` / PSR-7? Предпочтение — массив, единый с `init()`.
8. **Memo middleware в воркере:** сбрасывать на `dispatch($request)` (предложено, совпадает
   с FPM) или оставлять между запросами opt-in-флагом?

## 10. История документа

- rev 4 (2026-12-15) — конструктор `CallbackResolver` переписан без property promotion
  (явные свойства, PHP 8.2-совместимо), `$memoize` → `$remember`, `resolveMiddleware()`
  заменён на флаг `$remember`; уточнена роль `factory` (`?\Closure`) и передача
  `InstanceRegistry` объектом (не по ссылке); описаны middleware-предрегистрация и
  статический резолв middleware; добавлен раздел §6.5 про долгоживущие воркеры,
  `dispatch($request)` и потенциальный `beginRequest()` для URI-зависимой регистрации,
  а также ограничение конкурентных AMPHP-корутин.
- rev 3 (2026-12-15) — граница «резолвер vs конверт Cache»: params и `[handler, params]`
  вынесены из пакета в адаптер Cache; из API убраны `compile()`, `arrayForm`, `allowEmpty`;
  обновлено под Router 2.5.6 (пустой handler, `TypeError` на route, `init()`-сброс,
  `[object, method]` падает на регистрации); добавлены фактические статистики использования
  Cache/Router; добавлены характеризующие тесты Router (`tests/RouterHandlersTest.php`);
  целевая версия Router — 2.6.0.
- rev 2 (2026-12-11) — сокращено до MVP «parse + resolve», убраны `invoke()`/опции без
  потребителей; добавлен раздел §3 с фактическими формами Cache/Router; исправлены
  утверждения про кеш инстансов Router (реестр vs memoize), про `$is_middleware` и про
  `[object, method]`; зафиксирован контракт совместимости и минорные версии.
- rev 1 (2026-11-08) — первоначальный дизайн: менеджер с опциями, `CallbackDefinition`,
  `invoke()`, матрица конфигурации Cache/Router, план миграции.
