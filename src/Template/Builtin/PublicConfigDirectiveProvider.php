<?php

declare(strict_types=1);

namespace PTAdmin\Template\Builtin;

use PTAdmin\Core\Config\ConfigService;
use PTAdmin\Schema\Support\FieldProtection;
use PTAdmin\Template\Directive\DirectiveRegistration;

final class PublicConfigDirectiveProvider
{
    public function __construct(private ConfigService $configs)
    {
    }

    public function register(DirectiveRegistration $registry): void
    {
        $registry->define('config')->output([$this, 'value'])->alias('config')->safeHtml()
            ->description('读取公开配置字段，默认进行 HTML 转义；escape=false 时原样输出。')
            ->parameter('code', required: true, description: '配置编码。')
            ->parameter('field', required: true, description: '字段编码。')
            ->parameter('source', description: '配置来源。', default: 'system', enum: ['system', 'custom'])
            ->parameter('escape', 'boolean', description: '是否进行 HTML 转义；仅对可信 HTML 内容显式设为 false。', default: true)
            ->commit();
    }

    public function value(array $arguments): mixed
    {
        $source = $arguments['source'];
        $ownerType = $source === 'custom' ? 'app' : 'core';
        $ownerCode = $source === 'custom' ? 'host' : 'ptadmin';
        $configuration = $this->configs->get($ownerType, $ownerCode, $arguments['code']);
        if (($configuration['definition']['exposure'] ?? 'internal') !== 'public'
            || !($configuration['definition']['status'] ?? false)) {
            return null;
        }

        foreach ($configuration['definition']['schema']['fields'] as $field) {
            if ($field['name'] === $arguments['field']) {
                if (FieldProtection::mode($field) !== '' || FieldProtection::hidden($field)) {
                    return null;
                }

                $value = $configuration['effective_values'][$arguments['field']] ?? null;
                if ($value === null) {
                    return null;
                }
                $output = is_scalar($value)
                    ? (string) $value
                    : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                // 指令自行处理转义，避免默认输出被二次转义；只有显式 false 才输出原文。
                return ($arguments['escape'] ?? true) === false
                    ? $output
                    : htmlspecialchars($output, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }

        return null;
    }
}
