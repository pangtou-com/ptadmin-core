<?php

declare(strict_types=1);

namespace PTAdmin\Notice;

use PTAdmin\Addon\Manifest\ManifestVerifier;
use PTAdmin\Addon\Runtime\AddonAutoloader;
use Illuminate\Database\DatabaseManager;
use PTAdmin\Notice\Contracts\NoticeProviderInterface;

final class NoticeSynchronizer
{
    public function __construct(
        private DatabaseManager $database,
        private NoticeRegistry $registry,
        private ?AddonAutoloader $autoloader = null,
        private ?ManifestVerifier $manifestVerifier = null,
    )
    {
    }

    public function syncCore(): int
    {
        $this->registry->ensureCoreInAppChannel();
        $this->registry->ensureCoreEmailChannel();

        return $this->sync('system', 'ptadmin');
    }

    public function syncAddon(string $directory, string $ownerCode): int
    {
        $provider = $this->loadAddonProvider($directory);
        $this->registry->beginOwner('addon', $ownerCode);
        try {
            $provider?->register($this->registry);
        } finally {
            $this->registry->endOwner();
        }

        return $this->sync('addon', $ownerCode);
    }

    /** 宿主声明只返回 Provider 类名，通知来源固定为 app/host。 */
    public function syncApplication(string $directory): int
    {
        $path = rtrim($directory, '/').'/resources/NoticeProvider.php';
        $this->registry->beginOwner('app', 'host');
        try {
            if (is_file($path)) {
                $class = require $path;
                if (!is_string($class) || !is_subclass_of($class, NoticeProviderInterface::class)) {
                    throw new NoticeDefinitionException('宿主通知声明必须返回 NoticeProviderInterface 类名。', 'notice_provider_invalid');
                }
                app()->make($class)->register($this->registry);
            }
        } finally {
            $this->registry->endOwner();
        }

        return $this->sync('app', 'host');
    }

    public function deactivate(string $sourceType, string $sourceCode): void
    {
        $owner = ['source_type' => $sourceType, 'source_code' => strtolower($sourceCode)];
        $database = $this->database->connection();
        $database->table('notice_scenes')->where($owner)->update(['enabled' => false, 'updated_at' => time()]);
        $database->table('notice_channels')->where($owner)->update(['enabled' => false, 'updated_at' => time()]);
    }

    private function sync(string $sourceType, string $sourceCode): int
    {
        $sourceCode = strtolower(trim($sourceCode));
        return $this->database->connection()->transaction(function () use ($sourceType, $sourceCode): int {
            $database = $this->database->connection();
            $scenes = $this->registry->scenesFor($sourceType, $sourceCode);
            $channels = $this->registry->channelsFor($sourceType, $sourceCode);
            $codes = [];
            $rows = [];
            foreach ($scenes as $scene) {
                $code = strtolower(trim((string) ($scene['code'] ?? '')));
                if ($code === '' || isset($codes[$code])) {
                    throw new NoticeDefinitionException('通知场景编码无效或重复：'.$code);
                }
                $this->assertScene($scene, $code);
                $codes[$code] = true;
                $attributes = [
                    'source_type' => $sourceType,
                    'source_code' => $sourceCode,
                    'group_code' => 'general',
                    'group_title' => '常规通知',
                    'title' => (string) $scene['title'],
                    'description' => (string) ($scene['description'] ?? ''),
                    'purpose' => (string) ($scene['purpose'] ?? 'transactional'),
                    'parameters' => json_encode($scene['parameters'] ?? [], JSON_THROW_ON_ERROR),
                    'channels' => json_encode($scene['channels'] ?? [], JSON_THROW_ON_ERROR),
                    'supports' => json_encode($scene['supports'] ?? [], JSON_THROW_ON_ERROR),
                    'record_in_app' => (bool) ($scene['record_in_app'] ?? false),
                    'enabled' => true,
                    'updated_at' => time(),
                ];
                $rows[$code] = ['code' => $code, 'created_at' => time()] + $attributes;
            }
            $this->storeDefinitions('notice_scenes', $rows, $sourceType, $sourceCode);
            $query = $database->table('notice_scenes')->where(['source_type' => $sourceType, 'source_code' => $sourceCode]);
            if ($codes !== []) {
                $query->whereNotIn('code', array_keys($codes));
            }
            $query->update(['enabled' => false, 'updated_at' => time()]);
            $registeredChannels = [];
            $rows = [];
            foreach ($channels as $channel) {
                $channelCode = trim((string) ($channel['code'] ?? ''));
                $editor = (string) ($channel['editor'] ?? '');
                $type = (string) ($channel['type'] ?? '');
                if (preg_match('/^[a-z][a-z0-9_.-]{1,149}$/', $channelCode) !== 1
                    || preg_match('/^[a-z][a-z0-9_]{1,29}$/', $type) !== 1
                    || trim((string) ($channel['title'] ?? '')) === ''
                    || !in_array($editor, ['template', 'content', 'message', 'html'], true)
                    || isset($registeredChannels[$channelCode])
                ) {
                    throw new NoticeDefinitionException('发送渠道定义无效：'.$channelCode);
                }
                if ($type === 'in_app' && ($sourceType !== 'system' || $channelCode !== NoticeChannel::IN_APP_CODE)) {
                    throw new NoticeDefinitionException('站内信渠道由 Core 内置，插件不能重复注册。', 'notice_in_app_channel_reserved');
                }
                $registeredChannels[$channelCode] = true;
                $attributes = [
                    'source_type' => $sourceType,
                    'source_code' => $sourceCode,
                    'type' => $type,
                    'title' => (string) $channel['title'],
                    'editor' => (string) $channel['editor'],
                    'enabled' => true,
                    'updated_at' => time(),
                ];
                $rows[$channelCode] = ['code' => $channelCode, 'created_at' => time()] + $attributes;
            }
            $this->storeDefinitions('notice_channels', $rows, $sourceType, $sourceCode);
            $channelCodes = array_keys($registeredChannels);
            $staleChannels = $database->table('notice_channels')->where([
                'source_type' => $sourceType,
                'source_code' => $sourceCode,
            ]);
            if ($channelCodes !== []) {
                $staleChannels->whereNotIn('code', $channelCodes);
            }
            $staleChannels->update(['enabled' => false, 'updated_at' => time()]);

            return count($scenes) + count($channels);
        });
    }

    /** 已存在的编码须先核对归属。新编码单独插入，唯一约束可防止并发同步覆盖其他来源。 */
    private function storeDefinitions(string $table, array $rows, string $sourceType, string $sourceCode): void
    {
        $database = $this->database->connection();
        foreach (array_chunk($rows, 500, true) as $batch) {
            $stored = $database->table($table)->whereIn('code', array_keys($batch))->orderBy('code')->lockForUpdate()
                ->get(['code', 'source_type', 'source_code'])->keyBy('code')->all();
            foreach ($stored as $record) {
                if ($record->source_type !== $sourceType || $record->source_code !== $sourceCode) {
                    throw new NoticeDefinitionException('通知编码已属于其他来源：'.$record->code, 'notice_owner_conflict');
                }
            }
            $new = array_diff_key($batch, $stored);
            foreach (array_chunk($new, 50) as $chunk) {
                $database->table($table)->insert($chunk);
            }
            $updates = array_intersect_key($batch, $stored);
            foreach (array_chunk($updates, 50) as $chunk) {
                $columns = array_diff(array_keys($chunk[0]), ['code', 'created_at', 'source_type', 'source_code']);
                $database->table($table)->upsert($chunk, ['code'], array_values($columns));
            }
        }
    }

    /** @param array<string, mixed> $scene */
    private function assertScene(array $scene, string $code): void
    {
        if (preg_match('/^[a-z][a-z0-9_.-]{1,99}$/', $code) !== 1 || trim((string) ($scene['title'] ?? '')) === '') {
            throw new NoticeDefinitionException('通知场景定义无效：'.$code);
        }
        $parameterKeys = [];
        foreach ((array) ($scene['parameters'] ?? []) as $parameter) {
            if (!is_array($parameter) || array_is_list($parameter)) {
                throw new NoticeDefinitionException('通知场景参数必须是对象：'.$code);
            }
            $key = (string) ($parameter['key'] ?? '');
            if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) !== 1 || isset($parameterKeys[$key])) {
                throw new NoticeDefinitionException('通知场景参数编码无效或重复：'.$code.'.'.$key);
            }
            if (trim((string) ($parameter['label'] ?? '')) === '' || !in_array(($parameter['type'] ?? null), ['string', 'number', 'boolean'], true)) {
                throw new NoticeDefinitionException('通知场景参数定义无效：'.$code.'.'.$key);
            }
            $parameterKeys[$key] = true;
        }
        foreach ((array) ($scene['channels'] ?? []) as $channel) {
            if (!is_string($channel) || preg_match('/^[a-z][a-z0-9_]{1,29}$/', $channel) !== 1) {
                throw new NoticeDefinitionException('通知场景渠道类型无效：'.$code);
            }
        }
        foreach ((array) ($scene['supports'] ?? []) as $support) {
            if ($support !== 'action') {
                throw new NoticeDefinitionException('通知场景能力暂不支持：'.$code.'.'.(string) $support);
            }
        }
        if ((bool) ($scene['record_in_app'] ?? false)) {
            $channels = (array) ($scene['channels'] ?? []);
            if ($channels !== [] && !in_array('in_app', $channels, true)) {
                throw new NoticeDefinitionException('自动记录站内信的场景必须允许 in_app 渠道：'.$code);
            }
        }
    }

    private function loadAddonProvider(string $directory): ?NoticeProviderInterface
    {
        $path = rtrim($directory, '/').'/src/NoticeProvider.php';
        if (!is_file($path)) {
            return null;
        }
        $manifest = ($this->manifestVerifier ??= new ManifestVerifier())->verifyRuntime($directory);
        $namespace = ($this->autoloader ??= new AddonAutoloader())->register($directory, $manifest);
        $class = $namespace.'\\NoticeProvider';
        if (!class_exists($class)) {
            throw new NoticeDefinitionException('插件通知 Provider 类不存在：'.$manifest['code'], 'notice_provider_invalid');
        }
        $provider = app()->make($class);
        if (!$provider instanceof NoticeProviderInterface) {
            throw new NoticeDefinitionException('插件通知 Provider 必须实现 NoticeProviderInterface。', 'notice_provider_invalid');
        }

        return $provider;
    }
}
