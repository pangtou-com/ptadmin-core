<?php

declare(strict_types=1);

namespace PTAdmin\Core\Tests\Unit\Addon\Runtime;

use Illuminate\Foundation\Application;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use PTAdmin\Addon\Runtime\Contracts\BootstrapInterface;
use PTAdmin\Template\Directive\DirectiveRegistry;
use PTAdmin\Template\Directive\DirectiveRegistration;
use PTAdmin\Addon\Catalog\AddonCatalog;
use PTAdmin\Addon\Lifecycle\LifecycleStore;
use PTAdmin\Addon\Manifest\ManifestVerifier;
use PTAdmin\Addon\Runtime\RuntimeRegistrar;
use PTAdmin\Addon\Runtime\TemplateDirectiveLoader;
use PTAdmin\Schema\Runtime\RuntimeRegistry;
use PTAdmin\Core\Tasks\TaskManager;
use PTAdmin\Core\Tasks\TaskStore;
use PTAdmin\Core\Tasks\TaskEventLog;
use PTAdmin\Core\Tasks\TaskEventStream;

final class RuntimeRegistrarTest extends TestCase
{
    private string $root;
    private string $lifecycle;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/ptadmin-addon-runtime-'.bin2hex(random_bytes(5));
        $this->lifecycle = sys_get_temp_dir().'/ptadmin-addon-runtime-state-'.bin2hex(random_bytes(5));
        mkdir($this->root.'/runtime-addon/routes', 0700, true);
        mkdir($this->root.'/runtime-addon/src', 0700, true);
        mkdir($this->root.'/runtime-addon/database/migrations', 0700, true);
        file_put_contents($this->root.'/runtime-addon/src/Bootstrap.php', <<<'PHP'
<?php
namespace RuntimeAddon;
use Illuminate\Contracts\Foundation\Application;
use PTAdmin\Addon\Runtime\Contracts\BootstrapInterface;
final class Bootstrap implements BootstrapInterface
{
    public function register(Application $app, string $code, array $manifest): void
    {
        $app->instance('runtime-addon.loaded', $code);
    }
}
PHP);
        file_put_contents($this->root.'/runtime-addon/routes/admin.php', <<<'PHP'
<?php
return static function ($app): void {
    $app->instance('runtime-addon.routes', true);
    $app->make('router')->middleware('ptadmin.permission:runtime')->get('/runtime-addon', static fn (): string => 'ok');
};
PHP);
        file_put_contents($this->root.'/runtime-addon/src/RuntimeHook.php', <<<'PHP'
<?php
namespace RuntimeAddon;

use Illuminate\Contracts\Events\Dispatcher;
use PTAdmin\Addon\Runtime\Contracts\HookInterface;

final class RuntimeHook implements HookInterface
{
    public static bool $called = false;

    public function register(Dispatcher $events, string $code, array $manifest): void
    {
        $events->listen('runtime-addon.test', static function (): void {
            self::$called = true;
        });
    }
}
PHP);
        file_put_contents($this->root.'/runtime-addon/manifest.json', json_encode([
            'code' => 'runtime-addon', 'version' => '1.0.0',
            'namespace' => 'RuntimeAddon',
            'routes' => ['routes/admin.php'],
            'hooks' => [['file' => 'src/RuntimeHook.php', 'class' => 'RuntimeAddon\\RuntimeHook']],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->root.'/runtime-addon/routes/.keep', '');
        file_put_contents($this->root.'/runtime-addon/database/migrations/2026_09_17_000001_demo.php', '<?php return null;');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
        $this->remove($this->lifecycle);
    }

    #[DataProvider('applicationBootStates')]
    #[RunInSeparateProcess]
    public function testTaskProgressSurvivesAddonFilesRemovedAfterProviderBoot(bool $alreadyBooted): void
    {
        mkdir($this->root.'/runtime-addon/src/Providers', 0700, true);
        file_put_contents($this->root.'/runtime-addon/src/TaskType.php', <<<'PHP'
<?php
namespace RuntimeAddon;
final class TaskType { public const TYPE = 'runtimeaddon.push'; }
PHP);
        file_put_contents($this->root.'/runtime-addon/src/Providers/ServiceProvider.php', <<<'PHP'
<?php
namespace RuntimeAddon\Providers;
use PTAdmin\Addon\Runtime\Contracts\ProviderInterface;
use PTAdmin\Core\Tasks\TaskManager;
final class ServiceProvider extends \Illuminate\Support\ServiceProvider implements ProviderInterface
{
    public function boot(): void
    {
        $this->callAfterResolving(TaskManager::class, static function (TaskManager $tasks): void {
            $tasks->registerType(\RuntimeAddon\TaskType::TYPE, 'runtimeaddon.push');
        });
    }
}
PHP);
        $app = new Application($this->root);
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->instance('router', new Router($events, $app));
        $store = new TaskStore($this->lifecycle.'/tasks');
        $app->singleton(TaskManager::class, static fn (): TaskManager => new TaskManager($store, new TaskEventLog($store)));
        if ($alreadyBooted) {
            $app->boot();
        }
        $registrar = new RuntimeRegistrar($app, new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)), $this->root);
        self::assertSame(['loaded' => ['runtime-addon'], 'errors' => []], $registrar->register());
        $app->boot();

        // 模拟另一请求完成卸载；当前请求已启动，但控制器尚未解析任务服务。
        $this->remove($this->root.'/runtime-addon');
        $tasks = $app->make(TaskManager::class);
        self::assertSame('runtimeaddon.push', $tasks->resourceFor('runtimeaddon.push'));
        $task = $tasks->create(TaskManager::ADDON_UNINSTALL, ['code' => 'runtime-addon']);
        $tasks->start($task['task_id']);
        $tasks->succeed($task['task_id']);
        $output = implode('', iterator_to_array((new TaskEventStream($tasks))->frames($task['task_id'], 0, 0, 0)));
        self::assertStringContainsString('event: complete', $output);
        self::assertStringContainsString('"status":"succeeded"', $output);
    }

    public static function applicationBootStates(): array
    {
        return [[false], [true]];
    }

    #[RunInSeparateProcess]
    public function testDefaultBootstrapAndRoutesAreRegistered(): void
    {
        $app = new Application($this->root);
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->instance('router', new Router($events, $app));
        $migrator = new class {
            /** @var list<string> */
            public array $paths = [];

            public function path(string $path): void
            {
                $this->paths[] = $path;
            }
        };
        $app->instance('migrator', $migrator);
        $registrar = new RuntimeRegistrar(
            $app,
            new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)),
            $this->root,
        );

        self::assertSame(['runtime-addon'], $registrar->register()['loaded']);
        self::assertSame('runtime-addon', $app->make('runtime-addon.loaded'));
        self::assertTrue($app->make('runtime-addon.routes'));
        $route = null;
        foreach ($app->make('router')->getRoutes() as $candidate) {
            if ($candidate->uri() === 'runtime-addon') {
                $route = $candidate;
                break;
            }
        }
        self::assertNotNull($route);
        self::assertContains('ptadmin.session', $route->gatherMiddleware());
        self::assertContains('ptadmin.permission:runtime', $route->gatherMiddleware());
        self::assertSame([$this->root.'/runtime-addon/database/migrations'], $migrator->paths);
        $events->dispatch('runtime-addon.test');
        self::assertTrue(\RuntimeAddon\RuntimeHook::$called);
    }

    #[RunInSeparateProcess]
    public function testSuspendedCatalogKeepsChangedRoutesOutOfNewRequests(): void
    {
        $lifecycle = new LifecycleStore($this->lifecycle);
        $lifecycle->transition('runtime-addon', 'active');
        $catalog = new AddonCatalog($this->root, new ManifestVerifier(), $lifecycle);
        $catalog->rebuild();
        $lifecycle->transition('runtime-addon', 'validating');
        $snapshot = $catalog->suspend('runtime-addon');
        $before = $lifecycle->read('runtime-addon');
        rename($this->root.'/runtime-addon/routes/admin.php', $this->root.'/runtime-addon/routes/new.php');
        $manifest = json_decode(file_get_contents($this->root.'/runtime-addon/manifest.json'), true);
        $manifest['version'] = '1.1.0';
        $manifest['routes'] = ['routes/new.php'];
        file_put_contents($this->root.'/runtime-addon/manifest.json', json_encode($manifest));
        $app = new Application($this->root);
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->instance('router', new Router($events, $app));
        $registrar = new RuntimeRegistrar($app, $catalog, $this->root);

        $registrar->registerMigrations();
        self::assertSame(['loaded' => [], 'errors' => []], $registrar->register());
        self::assertCount(0, $app['router']->getRoutes());
        $catalog->restore($snapshot);
        self::assertSame('active', $catalog->scan()['addons'][0]['state']);
        self::assertSame($before, $lifecycle->read('runtime-addon'));
    }

    #[RunInSeparateProcess]
    public function testPublishedRoutesRemainAvailableWhileLifecycleIsValidating(): void
    {
        $lifecycle = new LifecycleStore($this->lifecycle);
        $lifecycle->transition('runtime-addon', 'active');
        $catalog = new AddonCatalog($this->root, new ManifestVerifier(), $lifecycle);
        $catalog->rebuild();
        $lifecycle->transition('runtime-addon', 'validating');
        $before = $lifecycle->read('runtime-addon');
        file_put_contents($this->root.'/runtime-addon/manifest.json', '{unpublished');
        $app = new Application($this->root);
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->instance('router', new Router($events, $app));
        $registrar = new RuntimeRegistrar($app, $catalog, $this->root);

        $registrar->registerMigrations();
        self::assertSame(['loaded' => ['runtime-addon'], 'errors' => []], $registrar->register());
        self::assertSame('runtime-addon', $app['router']->getRoutes()->match(\Illuminate\Http\Request::create('/runtime-addon'))->uri());
        self::assertSame($before, $lifecycle->read('runtime-addon'));
    }

    #[RunInSeparateProcess]
    public function testNamespaceAutoloaderResolvesStandardSourceDirectories(): void
    {
        mkdir($this->root.'/runtime-addon/src/Services/SearchPush', 0700, true);
        mkdir($this->root.'/runtime-addon/src/Providers', 0700, true);
        file_put_contents($this->root.'/runtime-addon/src/Services/SearchPush/Probe.php', <<<'PHP'
<?php
namespace RuntimeAddon\Services\SearchPush;
final class Probe {}
PHP);
        file_put_contents($this->root.'/runtime-addon/src/Providers/ServiceProvider.php', <<<'PHP'
<?php
namespace RuntimeAddon\Providers;
use Illuminate\Support\ServiceProvider as LaravelServiceProvider;
use PTAdmin\Addon\Runtime\Contracts\ProviderInterface;
final class ServiceProvider extends LaravelServiceProvider implements ProviderInterface
{
    public function register(): void
    {
        $this->app->instance('runtime-addon.standard-directory-loaded', class_exists(\RuntimeAddon\Services\SearchPush\Probe::class));
    }
}
PHP);

        $app = new Application($this->root);
        $registrar = new RuntimeRegistrar(
            $app,
            new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)),
            $this->root,
        );

        self::assertSame(['runtime-addon'], $registrar->register()['loaded']);
        self::assertTrue($app->make('runtime-addon.standard-directory-loaded'));
    }

    #[RunInSeparateProcess]
    public function testServicePreparationResolvesInactiveDependenciesWithoutActivatingRuntime(): void
    {
        mkdir($this->root.'/runtime-addon/src/Services', 0700, true);
        mkdir($this->root.'/runtime-addon/src/Providers', 0700, true);
        file_put_contents($this->root.'/runtime-addon/src/Services/Probe.php', <<<'PHP'
<?php
namespace RuntimeAddon\Services;
final class Probe
{
    public function __construct(public string $value) {}
}
PHP);
        file_put_contents($this->root.'/runtime-addon/src/Providers/ServiceProvider.php', <<<'PHP'
<?php
namespace RuntimeAddon\Providers;
use Illuminate\Support\ServiceProvider as LaravelServiceProvider;
use PTAdmin\Addon\Runtime\Contracts\ProviderInterface;
final class ServiceProvider extends LaravelServiceProvider implements ProviderInterface
{
    public function register(): void
    {
        $this->app->singleton(\RuntimeAddon\Services\Probe::class, static fn () => new \RuntimeAddon\Services\Probe('可同步'));
    }
}
PHP);
        $lifecycle = new LifecycleStore($this->lifecycle);
        $lifecycle->restore('runtime-addon', ['state' => 'inactive', 'disabled_by_user' => true]);
        $stateBefore = $lifecycle->read('runtime-addon');
        $app = new Application($this->root);
        $registrar = new RuntimeRegistrar(
            $app,
            new AddonCatalog($this->root, new ManifestVerifier(), $lifecycle),
            $this->root,
        );
        self::assertFalse($app->bound('RuntimeAddon\\Services\\Probe'));
        $manifest = (new ManifestVerifier())->verifyRuntime($this->root.'/runtime-addon');
        $registrar->prepareServices($this->root.'/runtime-addon', $manifest);
        $service = $app->make('RuntimeAddon\\Services\\Probe');
        self::assertSame('可同步', $service->value);
        $registrar->prepareServices($this->root.'/runtime-addon', $manifest);
        self::assertSame($service, $app->make('RuntimeAddon\\Services\\Probe'));
        self::assertSame($stateBefore, $lifecycle->read('runtime-addon'));
        self::assertFalse($app->bound('runtime-addon.loaded'));
        self::assertFalse($app->bound('runtime-addon.routes'));
        self::assertFalse(class_exists('RuntimeAddon\\RuntimeHook', false));
    }

    #[RunInSeparateProcess]
    public function testAllActiveMappingsExistBeforeTheFirstBootstrapRuns(): void
    {
        mkdir($this->root.'/a-first/src', 0700, true);
        mkdir($this->root.'/runtime-addon/src/Services', 0700, true);
        file_put_contents($this->root.'/runtime-addon/src/Services/Dependency.php', '<?php namespace RuntimeAddon\\Services; final class Dependency {}');
        file_put_contents($this->root.'/a-first/manifest.json', json_encode([
            'code' => 'a-first', 'version' => '1.0.0', 'namespace' => 'FirstRuntimeAddon',
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->root.'/a-first/src/Bootstrap.php', <<<'PHP'
<?php
namespace FirstRuntimeAddon;
use Illuminate\Contracts\Foundation\Application;
use PTAdmin\Addon\Runtime\Contracts\BootstrapInterface;
final class Bootstrap implements BootstrapInterface
{
    public function register(Application $app, string $code, array $manifest): void
    {
        $app->instance('first.dependency', new \RuntimeAddon\Services\Dependency());
    }
}
PHP);
        $app = new Application($this->root);
        $registrar = new RuntimeRegistrar(
            $app,
            new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)),
            $this->root,
        );

        self::assertSame(['a-first', 'runtime-addon'], $registrar->register()['loaded']);
        self::assertInstanceOf(\RuntimeAddon\Services\Dependency::class, $app->make('first.dependency'));
    }

    #[RunInSeparateProcess]
    public function testActiveAddonRuntimeManifestRegistersWithVerifiedAddonOwner(): void
    {
        mkdir($this->root.'/runtime-addon/src/Runtime', 0700, true);
        file_put_contents($this->root.'/runtime-addon/src/Runtime/Registrar.php', <<<'PHP'
<?php
namespace RuntimeAddon\Runtime;

use PTAdmin\Addon\Runtime\Contracts\RuntimeRegistrarInterface;
use PTAdmin\Schema\Runtime\RuntimeContributor;

final class Registrar implements RuntimeRegistrarInterface
{
    public function registerRuntime(RuntimeContributor $runtime, array $manifest): void
    {
        $runtime->resource('runtime.posts')->hook('create.before', Handler::class, 'before');
    }
}

final class Handler
{
    public function before(): void {}
}
PHP);
        $this->writeRuntimeManifest();
        $app = new Application($this->root);
        $registry = new RuntimeRegistry();
        $app->instance(RuntimeRegistry::class, $registry);
        $registrar = new RuntimeRegistrar(
            $app,
            new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)),
            $this->root,
        );

        self::assertSame(['runtime-addon'], $registrar->register()['loaded']);
        $binding = $registry->build()->toArray()['resources']['runtime.posts']['hooks']['create.before'][0];

        self::assertEqualsCanonicalizing(['type' => 'addon', 'code' => 'runtime-addon'], $binding['owner']);
    }

    #[RunInSeparateProcess]
    public function testRuntimeRejectsAddonDirectoryThatDoesNotMatchLowercaseManifestCode(): void
    {
        rename($this->root.'/runtime-addon', $this->root.'/RuntimeAddon');
        mkdir($this->root.'/RuntimeAddon/src/Runtime', 0700, true);
        file_put_contents($this->root.'/RuntimeAddon/src/Runtime/Registrar.php', <<<'PHP'
<?php
namespace RuntimeAddon\Runtime;
use PTAdmin\Addon\Runtime\Contracts\RuntimeRegistrarInterface;
use PTAdmin\Schema\Runtime\RuntimeContributor;
final class Registrar implements RuntimeRegistrarInterface
{
    public function registerRuntime(RuntimeContributor $runtime, array $manifest): void
    {
        $runtime->resource('runtime.posts')->hook('create.before', Handler::class, 'before');
    }
}
final class Handler { public function before(): void {} }
PHP);
        $manifestPath = $this->root.'/RuntimeAddon/manifest.json';
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
        $registry = new RuntimeRegistry();
        $app = new Application($this->root);
        $registrar = new RuntimeRegistrar(
            $app,
            new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)),
            $this->root,
            null,
            $registry,
        );

        $result = $registrar->register();
        self::assertSame([], $result['loaded']);
        self::assertSame([], $result['errors']);
        self::assertSame([], $registry->build()->toArray()['resources']);
    }

    #[RunInSeparateProcess]
    public function testUserDisabledAddonDoesNotLoadRuntimeManifest(): void
    {
        mkdir($this->root.'/runtime-addon/src/Runtime', 0700, true);
        file_put_contents($this->root.'/runtime-addon/src/Runtime/Registrar.php', <<<'PHP'
<?php
namespace RuntimeAddon\Runtime;
use PTAdmin\Addon\Runtime\Contracts\RuntimeRegistrarInterface;
use PTAdmin\Schema\Runtime\RuntimeContributor;
final class Registrar implements RuntimeRegistrarInterface
{
    public function registerRuntime(RuntimeContributor $runtime, array $manifest): void
    {
        throw new \RuntimeException('runtime should not load');
    }
}
PHP);
        $this->writeRuntimeManifest();
        $lifecycle = new LifecycleStore($this->lifecycle);
        $lifecycle->transition('runtime-addon', 'inactive', ['disabled_by_user' => true]);
        (new AddonCatalog($this->root, new ManifestVerifier(), $lifecycle))->rebuild();
        $registry = new RuntimeRegistry();
        $app = new Application($this->root);
        $app->instance(RuntimeRegistry::class, $registry);
        $registrar = new RuntimeRegistrar(
            $app,
            new AddonCatalog($this->root, new ManifestVerifier(), $lifecycle),
            $this->root,
        );

        self::assertSame([], $registrar->register()['loaded']);
        self::assertSame([], $registry->build()->toArray()['resources']);
        self::assertFalse(class_exists('RuntimeAddon\\Runtime\\Registrar', false));
    }

    #[RunInSeparateProcess]
    public function testRuntimeRegistrationFailureAbortsBootWithoutChangingLifecycle(): void
    {
        mkdir($this->root.'/runtime-addon/src/Runtime', 0700, true);
        file_put_contents($this->root.'/runtime-addon/src/Runtime/Registrar.php', <<<'PHP'
<?php
namespace RuntimeAddon\Runtime;
use PTAdmin\Addon\Runtime\Contracts\RuntimeRegistrarInterface;
use PTAdmin\Schema\Runtime\RuntimeContributor;
final class Registrar implements RuntimeRegistrarInterface
{
    public function registerRuntime(RuntimeContributor $runtime, array $manifest): void
    {
        throw new \RuntimeException('runtime registration failed');
    }
}
PHP);
        $this->writeRuntimeManifest();
        $lifecycle = new LifecycleStore($this->lifecycle);
        $app = new Application($this->root);
        $registrar = new RuntimeRegistrar(
            $app,
            new AddonCatalog($this->root, new ManifestVerifier(), $lifecycle),
            $this->root,
            null,
            new RuntimeRegistry(),
        );

        mkdir($this->root.'/zzz-later/routes', 0700, true);
        file_put_contents($this->root.'/zzz-later/manifest.json', json_encode(['code' => 'zzz-later', 'version' => '1.0.0']));
        file_put_contents($this->root.'/zzz-later/routes/web.php', '<?php return function ($app) { $app->instance("later-loaded", true); };');
        $exception = $this->assertBootFails($registrar, 'addon_runtime_registration_failed');
        self::assertFalse($app->bound('later-loaded'));
        self::assertNull($lifecycle->read('runtime-addon'));
        self::assertStringContainsString('runtime registration failed', $exception->getMessage());
    }

    #[RunInSeparateProcess]
    public function testRuntimeManifestRequiresTheSharedRegistry(): void
    {
        mkdir($this->root.'/runtime-addon/src/Runtime', 0700, true);
        file_put_contents($this->root.'/runtime-addon/src/Runtime/Registrar.php', <<<'PHP'
<?php
namespace RuntimeAddon\Runtime;
use PTAdmin\Addon\Runtime\Contracts\RuntimeRegistrarInterface;
use PTAdmin\Schema\Runtime\RuntimeContributor;
final class Registrar implements RuntimeRegistrarInterface
{
    public function registerRuntime(RuntimeContributor $runtime, array $manifest): void {}
}
PHP);
        $this->writeRuntimeManifest();
        $lifecycle = new LifecycleStore($this->lifecycle);
        $registrar = new RuntimeRegistrar(
            new Application($this->root),
            new AddonCatalog($this->root, new ManifestVerifier(), $lifecycle),
            $this->root,
        );

        $this->assertBootFails($registrar, 'runtime_registry_unavailable');
        self::assertNull($lifecycle->read('runtime-addon'));
    }

    #[RunInSeparateProcess]
    public function testInvalidBootstrapDoesNotChangePublishedPluginState(): void
    {
        file_put_contents($this->root.'/runtime-addon/manifest.json', json_encode([
            'code' => 'runtime-addon', 'version' => '1.0.0', 'namespace' => 'Missing',
        ], JSON_THROW_ON_ERROR));
        $app = new Application($this->root);
        $registrar = new RuntimeRegistrar($app, new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)), $this->root);
        $this->assertBootFails($registrar, 'bootstrap_class_unavailable');
        $state = (new LifecycleStore($this->lifecycle))->read('runtime-addon');
        self::assertNull($state);
        $diagnostic = (new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)))->scan();
        self::assertSame('active', $diagnostic['addons'][0]['state']);
        self::assertNull($diagnostic['addons'][0]['diagnostic_code']);
        $this->assertBootFails($registrar, 'bootstrap_class_unavailable');
    }

    #[RunInSeparateProcess]
    public function testDefaultEntrypointsAndProviderInterfaceAreLoaded(): void
    {
        $this->remove($this->root.'/runtime-addon');
        $directory = $this->root.'/demo';
        mkdir($directory.'/routes', 0700, true);
        mkdir($directory.'/src/Providers', 0700, true);
        file_put_contents($directory.'/functions.php', "<?php \\DemoAddon\\Functions::load();");
        file_put_contents($directory.'/src/Bootstrap.php', <<<'PHP'
<?php
namespace DemoAddon;
use Illuminate\Contracts\Foundation\Application;
use PTAdmin\Addon\Runtime\Contracts\BootstrapInterface;
final class Bootstrap implements BootstrapInterface
{
    public function register(Application $app, string $code, array $manifest): void
    {
        $app->instance('demo.bootstrap', true);
    }
}
PHP);
        file_put_contents($directory.'/src/Functions.php', <<<'PHP'
<?php
namespace DemoAddon;
final class Functions
{
    public static function load(): void
    {
        $GLOBALS['ptadmin_demo_functions_loaded'] = true;
    }
}
PHP);
        file_put_contents($directory.'/routes/demo.php', <<<'PHP'
<?php
return static function ($app): void {
    $app->instance('demo.route', true);
};
PHP);
        file_put_contents($directory.'/src/Providers/ServiceProvider.php', <<<'PHP'
<?php
namespace DemoAddon\Providers;
use Illuminate\Support\ServiceProvider as LaravelServiceProvider;
use PTAdmin\Addon\Runtime\Contracts\ProviderInterface;
final class ServiceProvider extends LaravelServiceProvider implements ProviderInterface
{
    public function register(): void
    {
        $this->app->instance('demo.provider', true);
    }
}
PHP);
        file_put_contents($directory.'/manifest.json', json_encode([
            'code' => 'demo',
            'version' => '1.0.0',
            'namespace' => 'DemoAddon',
        ], JSON_THROW_ON_ERROR));

        $app = new Application($this->root);
        $app->instance('events', new Dispatcher($app));
        $registrar = new RuntimeRegistrar(
            $app,
            new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)),
            $this->root,
            new TemplateDirectiveLoader($app, new DirectiveRegistry()),
        );

        $result = $registrar->register();
        self::assertSame(['demo'], $result['loaded']);
        self::assertTrue(class_exists('DemoAddon\\Functions'));
        self::assertTrue($app->make('demo.bootstrap'));
        self::assertTrue($app->make('demo.route'));
        self::assertTrue($app->make('demo.provider'));
    }

    #[RunInSeparateProcess]
    public function testProviderWithoutProviderInterfaceIsRejected(): void
    {
        $this->remove($this->root.'/runtime-addon');
        $directory = $this->root.'/demo';
        mkdir($directory.'/src/Providers', 0700, true);
        file_put_contents($directory.'/src/Providers/ServiceProvider.php', <<<'PHP'
<?php
namespace InvalidDemo\Providers;
use Illuminate\Support\ServiceProvider as LaravelServiceProvider;
final class ServiceProvider extends LaravelServiceProvider {}
PHP);
        file_put_contents($directory.'/manifest.json', json_encode([
            'code' => 'demo',
            'version' => '1.0.0',
            'namespace' => 'InvalidDemo',
        ], JSON_THROW_ON_ERROR));
        $app = new Application($this->root);
        $registrar = new RuntimeRegistrar(
            $app,
            new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)),
            $this->root,
        );

        $this->assertBootFails($registrar, 'invalid_provider');
    }

    #[RunInSeparateProcess]
    public function testNamespaceDoesNotRequireAnImplicitProviderFile(): void
    {
        $this->remove($this->root.'/runtime-addon');
        $directory = $this->root.'/demo';
        mkdir($directory, 0700, true);
        file_put_contents($directory.'/manifest.json', json_encode([
            'code' => 'demo',
            'version' => '1.0.0',
            'namespace' => 'DemoAddon',
        ], JSON_THROW_ON_ERROR));

        $app = new Application($this->root);
        $registrar = new RuntimeRegistrar(
            $app,
            new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)),
            $this->root,
        );

        $result = $registrar->register();
        self::assertSame(['demo'], $result['loaded']);
        self::assertSame([], $result['errors']);
    }

    #[RunInSeparateProcess]
    public function testTemplateDirectiveWithoutTemplateDirectiveProviderInterfaceIsRejected(): void
    {
        $this->remove($this->root.'/runtime-addon');
        $directory = $this->root.'/demo';
        mkdir($directory.'/src/Directives', 0700, true);
        file_put_contents($directory.'/src/Directives/DemoDirective.php', <<<'PHP'
<?php
namespace InvalidDemo;
final class DemoDirective {}
PHP);
        file_put_contents($directory.'/manifest.json', json_encode([
            'code' => 'demo',
            'version' => '1.0.0',
        ], JSON_THROW_ON_ERROR));
        $app = new Application($this->root);
        $registrar = new RuntimeRegistrar(
            $app,
            new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)),
            $this->root,
        );

        $this->assertBootFails($registrar, 'invalid_directives');
    }

    #[RunInSeparateProcess]
    public function testTemplateDirectiveRegistersAndDuplicateAliasesAreRejectedAtInvocationAcrossAddons(): void
    {
        $this->remove($this->root.'/runtime-addon');
        foreach (['first', 'second'] as $code) {
            $directory = $this->root.'/'.$code.'/src/Directives';
            mkdir($directory, 0700, true);
            file_put_contents($directory.'/DemoDirective.php', <<<PHP
<?php
namespace {$code}Addon;
use PTAdmin\Addon\Runtime\Contracts\TemplateDirectiveProviderInterface;
use PTAdmin\Template\Directive\DirectiveRegistration;
final class DemoDirective implements TemplateDirectiveProviderInterface
{
    public function register(DirectiveRegistration \$registry, array \$manifest): void
    {
        \$registry->define('demo')->output([\$this, 'render'])->alias('shared')->commit();
    }

    public function render(array \$arguments = [], array \$context = []): string { return 'ok'; }
}
PHP);
            file_put_contents($this->root.'/'.$code.'/manifest.json', json_encode([
                'code' => $code,
                'version' => '1.0.0',
            ], JSON_THROW_ON_ERROR));
        }

        $app = new Application($this->root);
        $registry = new DirectiveRegistry();
        $registrar = new RuntimeRegistrar(
            $app,
            new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)),
            $this->root,
            new TemplateDirectiveLoader($app, $registry),
        );

        $result = $registrar->register();
        self::assertSame(['first', 'second'], $result['loaded']);
        self::assertSame('first', $registry->all()['first_demo']->namespace());
        self::assertSame('second', $registry->all()['second_demo']->namespace());
        self::assertCount(0, $result['errors']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('first_demo, second_demo');
        $registry->get('shared');
    }

    #[RunInSeparateProcess]
    public function testPreviouslyLoadedDirectiveCanRegisterThroughEquivalentDirectoryPath(): void
    {
        $directory = $this->root.'/demo';
        mkdir($directory.'/src/Directives', 0700, true);
        file_put_contents($directory.'/src/Directives/DemoDirective.php', <<<'PHP'
<?php
namespace ReloadedDemo;
use PTAdmin\Addon\Runtime\Contracts\TemplateDirectiveProviderInterface;
use PTAdmin\Template\Directive\DirectiveRegistration;
final class DemoDirective implements TemplateDirectiveProviderInterface
{
    public function register(DirectiveRegistration $registry, array $manifest): void
    {
        $registry->define('label')->output(static fn (): string => '已注册')->commit();
    }
}
PHP);
        require realpath($directory.'/src/Directives/DemoDirective.php');
        $app = new Application($this->root);
        $manifest = ['code' => 'demo', 'version' => '1.0.0', 'namespace' => 'ReloadedDemo'];
        foreach ([$directory.'/./', realpath($directory)] as $path) {
            $registry = new DirectiveRegistry();
            (new TemplateDirectiveLoader($app, $registry))->register($path, 'demo', $manifest);
            self::assertSame('已注册', (new \PTAdmin\Template\Runtime\TemplateRenderer($registry))->render('@pt:demo_label()'));
        }
    }

    #[RunInSeparateProcess]
    public function testLowercaseResourcesDirectoryIsAccepted(): void
    {
        $this->remove($this->root.'/runtime-addon');
        $directory = $this->root.'/demo';
        mkdir($directory.'/resources', 0700, true);
        file_put_contents($directory.'/manifest.json', json_encode([
            'code' => 'demo',
            'version' => '1.0.0',
        ], JSON_THROW_ON_ERROR));

        $app = new Application($this->root);
        $registrar = new RuntimeRegistrar(
            $app,
            new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)),
            $this->root,
        );

        $result = $registrar->register();

        self::assertSame(['demo'], $result['loaded']);
        self::assertSame([], $result['errors']);
    }

    private function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if (in_array($name, ['.', '..'], true)) {
                continue;
            }
            $entry = $path.'/'.$name;
            is_dir($entry) ? $this->remove($entry) : @unlink($entry);
        }
        @rmdir($path);
    }

    private function writeRuntimeManifest(): void
    {
        $manifest = json_decode((string) file_get_contents($this->root.'/runtime-addon/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        unset($manifest['runtime'], $manifest['files']);
        file_put_contents($this->root.'/runtime-addon/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    }
    #[RunInSeparateProcess]
    public function testTaskWorkerSkipsTargetBootstrapAndAutoload(): void
    {
        $app = new Application($this->root);
        $app->instance(\PTAdmin\Core\Tasks\AddonTaskProcess::class, new \PTAdmin\Core\Tasks\AddonTaskProcess('task', 'runtime-addon'));
        $registrar = new RuntimeRegistrar($app,
            new AddonCatalog($this->root, new ManifestVerifier(), new LifecycleStore($this->lifecycle)), $this->root);
        $registrar->registerMigrations();
        self::assertSame([], $registrar->register()['loaded']);
        self::assertFalse(class_exists('RuntimeAddon\\Bootstrap'));
    }

    private function assertBootFails(RuntimeRegistrar $registrar, string $cause): \PTAdmin\Addon\Exception\AddonException
    {
        try {
            $registrar->register();
            self::fail('部分注册失败后必须中止应用启动。');
        } catch (\PTAdmin\Addon\Exception\AddonException $exception) {
            self::assertSame('addon_runtime_boot_failed', $exception->errorCode);
            self::assertSame($cause, $exception->details['cause']);
            return $exception;
        }
    }

}
