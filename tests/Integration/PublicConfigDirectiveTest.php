<?php

declare(strict_types=1);

namespace PTAdmin\Core\Tests\Integration;

use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PTAdmin\Core\Config\ConfigException;
use PTAdmin\Core\Config\ConfigService;
use PTAdmin\Core\Providers\PTAdminServiceProvider;
use PTAdmin\Template\Directive\DirectiveRegistry;
use PTAdmin\Template\Runtime\TemplateRenderer;
use PTAdmin\Template\Runtime\ThemeTemplateEngine;

final class PublicConfigDirectiveTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [PTAdminServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('x', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_09_15_000005_create_ptadmin_config_tables.php', '2026_09_21_000001_add_config_revision.php',
            '2026_09_21_000002_add_config_definition_metadata.php', '2026_09_30_000001_add_config_definition_icon.php'] as $file) {
            (require __DIR__.'/../../database/migrations/'.$file)->up();
        }
    }

    private function configuration(string $source = 'system', array $definition = [], array $field = []): ConfigService
    {
        $configs = $this->app->make(ConfigService::class);
        $configs->syncDefinition(array_replace([
            'owner_type' => $source === 'custom' ? 'app' : 'core',
            'owner_code' => $source === 'custom' ? 'host' : 'ptadmin',
            'config_key' => 'example', 'group_code' => 'system', 'title' => '公开配置', 'exposure' => 'public',
            'schema' => ['name' => 'example', 'fields' => [array_replace([
                'name' => 'content', 'type' => 'string', 'default' => '<strong title="站点">胖头 & PTAdmin</strong>',
            ], $field)]],
        ], $definition));

        return $configs;
    }

    public static function sources(): array
    {
        return [['system'], ['custom']];
    }

    #[DataProvider('sources')]
    public function testEscapingIsExplicitAndDoesNotChangeStoredValues(string $source): void
    {
        $configs = $this->configuration($source);
        $renderer = $this->app->make(TemplateRenderer::class);
        $arguments = 'code="example",field="content",source="'.$source.'"';
        $raw = '<strong title="站点">胖头 & PTAdmin</strong>';
        $escaped = '&lt;strong title=&quot;站点&quot;&gt;胖头 &amp; PTAdmin&lt;/strong&gt;';

        self::assertSame($escaped, $renderer->render('@pt:config('.$arguments.')'));
        self::assertSame($raw, $renderer->render('@pt:config('.$arguments.',escape=false)'));
        self::assertSame($escaped, $renderer->render('@pt:config('.$arguments.',escape=true)'));
        self::assertSame($escaped, $renderer->render('@pt:config('.$arguments.')'));
        self::assertSame($raw, $configs->value('example.content', $source === 'custom' ? 'app' : 'core', $source === 'custom' ? 'host' : 'ptadmin'));
        $parameter = $this->app->make(DirectiveRegistry::class)->metadata()['core_config']['parameters']['escape'];
        self::assertSame('boolean', $parameter['type']);
        self::assertTrue($parameter['default']);
    }

    public static function protectedFields(): array
    {
        return [
            '内部配置' => [['exposure' => 'internal'], []],
            '敏感字段' => [[], ['extensions' => ['secret' => ['storage_mode' => 'hash', 'readable' => false]]]],
            '隐藏字段' => [[], ['extensions' => ['secret' => ['readable' => false]]]],
        ];
    }

    #[DataProvider('protectedFields')]
    public function testRawOutputCannotReadProtectedConfiguration(array $definition, array $field): void
    {
        $this->configuration(definition: $definition, field: $field);
        $renderer = $this->app->make(TemplateRenderer::class);
        self::assertSame('', $renderer->render('@pt:config(code="example",field="content",escape=false)'));
        self::assertSame('', $renderer->render('@pt:config(code="example",field="missing",escape=false)'));
    }

    public function testStringFalseIsRejected(): void
    {
        $this->configuration();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('escape');
        $this->app->make(TemplateRenderer::class)->render('@pt:config(code="example",field="content",escape="false")');
    }

    public function testDisabledConfigurationStillRaisesNotFound(): void
    {
        $this->configuration(definition: ['status' => false]);
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Configuration definition was not found.');
        $this->app->make(TemplateRenderer::class)->render('@pt:config(code="example",field="content",escape=false)');
    }

    public static function valueTypes(): array
    {
        return [
            ['string', '', ''],
            ['string', null, ''],
            ['integer', 0, '0'],
            ['boolean', false, ''],
            ['boolean', true, '1'],
            ['json', ['title' => '<b>中文</b>'], '{"title":"<b>中文</b>"}'],
        ];
    }

    #[DataProvider('valueTypes')]
    public function testValueRepresentationsRemainCompatible(string $type, mixed $value, string $output): void
    {
        $this->configuration(field: ['type' => $type, 'default' => $value]);
        $renderer = $this->app->make(TemplateRenderer::class);
        self::assertSame($output, $renderer->render('@pt:config(code="example",field="content",escape=false)'));
        self::assertSame(htmlspecialchars($output, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $renderer->render('@pt:config(code="example",field="content")'));
    }

    public function testRawConfigurationIsNotExecutedAsTemplateSource(): void
    {
        $literal = '<script>window.example = true;</script>@pt:unknown() {{ 7 * 7 }} @php throw new \\RuntimeException("执行了数据"); @endphp';
        $this->configuration(field: ['default' => $literal]);
        $template = '@pt:config(code="example",field="content",escape=false)';
        self::assertSame($literal, $this->app->make(TemplateRenderer::class)->render($template));

        $directory = sys_get_temp_dir().'/ptadmin-config-directive-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $file = $directory.'/config.blade.php';
        file_put_contents($file, $template);
        try {
            $engine = $this->app->make('view.engine.resolver')->resolve('blade');
            self::assertInstanceOf(ThemeTemplateEngine::class, $engine);
            $engine->registerDirectory(realpath($directory));
            self::assertSame($literal, $engine->get($file));
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }
}
