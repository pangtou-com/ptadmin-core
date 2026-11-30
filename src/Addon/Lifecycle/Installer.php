<?php

declare(strict_types=1);

namespace PTAdmin\Addon\Lifecycle;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migrator;
use PTAdmin\Addon\Exception\AddonException;
use PTAdmin\Addon\Catalog\AddonCatalog;
use PTAdmin\Addon\Frontend\FrontendPublisher;
use PTAdmin\Addon\Manifest\ManifestVerifier;
use PTAdmin\Addon\Manifest\AddonNamespace;
use PTAdmin\Addon\Manifest\CloudPackageTrust;
use PTAdmin\Addon\Package\PackageExtractor;
use PTAdmin\Addon\Resource\ResourceSynchronizerInterface;
use PTAdmin\Addon\Runtime\RuntimeLifecycleValidator;
use PTAdmin\Addon\Runtime\AddonAutoloader;
use PTAdmin\Schema\Runtime\RuntimeCacheStore;
use RuntimeException;

/**
 * 编排插件安装、升级、卸载和前端重新发布。
 *
 * 文件系统切换无法加入数据库事务，因此安装器先保留旧插件目录和生命周期快照，再同步资源与前端产物；
 * 任一步骤失败时执行补偿回滚。卸载只移除插件代码和公开前端文件，业务数据与配置值始终保留。
 */
final class Installer
{
    public function __construct(
        private ManifestVerifier $verifier,
        private PackageExtractor $extractor,
        private LifecycleStore $lifecycle,
        private FrontendPublisher $frontend,
        private string $addonsPath,
        private string $stagingPath,
        private bool $requireSignature = true,
        private ?ResourceSynchronizerInterface $resourceSynchronizer = null,
        private ?ConnectionInterface $database = null,
        private ?OperationLock $locks = null,
        private ?RuntimeCacheStore $runtimeCache = null,
        private ?RuntimeLifecycleValidator $runtimeValidator = null,
        private ?LifecycleRegistrar $lifecycleRegistrar = null,
        private ?Migrator $migrator = null,
        private ?AddonAutoloader $autoloader = null,
        private ?AddonCatalog $catalog = null,
        private ?AddonUsagePermissions $usagePermissions = null,
    ) {
        $this->addonsPath = rtrim($addonsPath, '/');
        $this->stagingPath = rtrim($stagingPath, '/');
        $this->autoloader ??= new AddonAutoloader();
        $this->catalog ??= new AddonCatalog($this->addonsPath, $this->verifier, $this->lifecycle);
    }

    /**
     * 安装或升级本地插件包，依次完成 artifact 校验、私有解包、manifest 验证、目录切换和资源激活。
     *
     * @param string $source
     * @param string $webPrefix
     * @param bool $update true 表示目标插件必须已安装，false 表示不允许覆盖现有插件
     * @param string|null $expectedCode 任务请求指定的插件编码，用于阻止包身份与操作目标不一致
     * @param string|null $expectedSha256 下载阶段记录的 artifact 摘要，用于安装前再次确认包未被替换
     * @param callable(string, int, string): void|null $onProgress 阶段变化回调，由任务执行器写入过程日志
     * @param array{founder:bool,role_ids:list<int>}|null $usagePermissions null 沿用已保存选择，首次默认创始人
     * @param CloudPackageTrust|null $cloudTrust 仅由已验证云交付创建，普通安装入口不得从请求构造
     * @return array<string, mixed>
     * @throws \JsonException
     * @throws \Throwable
     */
    public function install(
        string $source,
        string $webPrefix,
        bool $update = false,
        ?string $expectedCode = null,
        ?string $expectedSha256 = null,
        ?callable $onProgress = null,
        ?array $usagePermissions = null,
        ?CloudPackageTrust $cloudTrust = null,
    ): array {
        if ($onProgress !== null) {
            $onProgress('verify', 10, '正在校验安装包摘要。');
        }
        $this->verifyArtifactChecksum($source, $expectedSha256);
        $cloudTrust?->assertArtifact($source);
        $stage = $this->stagingPath.'/'.bin2hex(random_bytes(8));
        if (!is_dir($stage) && !mkdir($stage, 0700, true) && !is_dir($stage)) {
            throw new RuntimeException('Unable to create addon task staging directory.');
        }
        $mappingCaptured = false;
        $previousMapping = null;
        try {
            if ($onProgress !== null) {
                $onProgress('extracting', 20, '正在解压插件包。');
            }
            $package = $this->extractor->extract($source, $stage.'/package');
            if (is_file($package.'/ptadmin-source.json')) {
                throw new AddonException('源码包用于二次开发，请选择安装包进行安装。', 'source_package_not_installable');
            }
            if ($onProgress !== null) {
                $onProgress('verifying', 30, '正在校验插件清单与签名。');
            }
            $manifest = $this->verifier->verify($package, $this->requireSignature, cloudTrust: $cloudTrust);
            $cloudDelivery = $cloudTrust?->record($this->verifier, $manifest);
            $code = strtolower((string) $manifest['code']);
            if ($expectedCode !== null && strcasecmp($expectedCode, $code) !== 0) {
                throw new AddonException('The addon code does not match the requested operation.', 'addon_code_mismatch');
            }
            $this->assertCodeNotLoaded($manifest);
            $lockHandle = $this->locks?->acquire($code);
            $catalogLock = $this->catalog->beginOperation();
            $this->runtimeCache?->clear();
            $target = $this->addonsPath.'/'.$code;
            $previousMapping = $this->autoloader->snapshot($code);
            $mappingCaptured = true;
            $previousLifecycle = $this->lifecycle->read($code);
            $lifecycleCaptured = true;
            $permissionSelection = $this->usagePermissions?->selection($code, $usagePermissions);
            if (!$update && is_dir($target)) {
                throw new AddonException('The addon is already installed.', 'addon_already_installed');
            }
            if ($update && !is_dir($target)) {
                throw new AddonException('The addon is not installed.', 'addon_not_installed');
            }
            if (($previousLifecycle['state'] ?? null) === 'disposed') {
                $this->lifecycle->transition($code, 'discovered');
            }
            if ($onProgress !== null) {
                $onProgress('installing', 45, '正在安装插件文件。');
            }
            $this->lifecycle->transition($code, 'validating', ['version' => $manifest['version']]);
            $this->lifecycle->transition($code, 'loading');
            if (!is_dir($this->addonsPath) && !mkdir($this->addonsPath, 0755, true) && !is_dir($this->addonsPath)) {
                throw new RuntimeException('Unable to create addon directory.');
            }
            $previousCatalog = $this->catalog->suspend($code);
            $replacement = $stage.'/replacement';
            rename($package, $replacement);
            $backup = $target.'.backup-'.bin2hex(random_bytes(5));
            // 先移走当前版本再原子切换 replacement，后续资源或前端失败时可恢复完整旧目录。
            if (is_dir($target) && !rename($target, $backup)) {
                throw new RuntimeException('Unable to stage installed addon.');
            }
            if (!rename($replacement, $target)) {
                if (is_dir($backup)) {
                    rename($backup, $target);
                }
                throw new RuntimeException('Unable to activate addon package.');
            }
            $frontendSource = $target.'/frontend/dist';
            // MySQL 的 DDL 会隐式提交，迁移与 Schema 发布不得进入激活事务。
            $this->autoloader->register($target, $manifest, $update);
            $this->runMigrations($target);
            if ($onProgress !== null) {
                $onProgress('sync_resources', 60, '正在同步插件资源。');
            }
            $resourcesStarted = true;
            $synced = $this->resourceSynchronizer?->sync($target, $code) ?? ['schemas' => 0, 'configs' => 0, 'dicts' => 0, 'notices' => 0, 'admin_menus' => 0, 'admin_resources' => 0];
            $activate = function () use ($target, $code, $manifest, $frontendSource, $webPrefix, $update, $onProgress, $previousLifecycle, $permissionSelection, $cloudDelivery): void {
                if ($onProgress !== null) {
                    $onProgress('install_hooks', 75, '正在执行插件安装流程。');
                }
                $this->lifecycleRegistrar?->invoke('install', $target, $code, $manifest);
                $this->lifecycle->transition($code, 'ready', ['version' => $manifest['version'], 'manifest' => $manifest, 'cloud_delivery' => $cloudDelivery]);
                $disabled = $update && ($previousLifecycle['disabled_by_user'] ?? false) === true;
                $metadata = ['disabled_by_user' => $disabled];
                if ($permissionSelection !== null && $this->usagePermissions !== null) {
                    $metadata['usage_permissions'] = $this->usagePermissions->apply($code, $permissionSelection, $previousLifecycle['usage_permissions'] ?? []);
                }
                $this->lifecycle->transition($code, $disabled ? 'inactive' : 'active', $metadata);
                if ($disabled) {
                    $this->resourceSynchronizer?->deactivate($code);
                    $this->runtimeValidator?->assertDeactivated($code);
                } else {
                    $this->runtimeValidator?->assertActivated($target, $code, $manifest);
                }
                if ($onProgress !== null) {
                    $onProgress('publishing', 90, '正在发布插件前端资源。');
                }
                if (!$disabled && is_dir($frontendSource)) {
                    $this->frontend->publish($webPrefix, $code, $frontendSource);
                } elseif ($update) {
                    $this->frontend->remove($webPrefix, $code);
                }
            };
            null !== $this->database ? $this->database->transaction($activate) : $activate();
            $this->catalog->publish($code);
            if (is_dir($backup)) {
                $this->deleteDirectory($backup);
            }
            return ['code' => $code, 'version' => $manifest['version'], 'path' => $target, 'frontend' => !($update && ($previousLifecycle['disabled_by_user'] ?? false)) && is_dir($frontendSource), 'resources' => $synced];
        } catch (\Throwable $exception) {
            if (isset($target, $backup) && is_dir($backup)) {
                if (is_dir($target)) {
                    $this->deleteDirectory($target);
                }
                @rename($backup, $target);
            } elseif (isset($target, $replacement) && is_dir($target) && !is_dir($replacement)) {
                $this->deleteDirectory($target);
            }
            if ($mappingCaptured && isset($code)) {
                $this->autoloader->restore($code, $previousMapping);
            }
            if (($resourcesStarted ?? false) && isset($code) && $this->resourceSynchronizer !== null) {
                try {
                    if (isset($target) && is_dir($target)) {
                        $this->resourceSynchronizer->sync($target, $code);
                    }
                    if (($previousLifecycle['state'] ?? null) !== 'active') {
                        $this->resourceSynchronizer->deactivate($code);
                    }
                } catch (\Throwable) {
                    // 已执行的 DDL 保留，补偿失败不能覆盖原始安装错误。
                }
            }
            if (isset($code) && ($lifecycleCaptured ?? false)) {
                $this->lifecycle->restore($code, $previousLifecycle ?? null);
                $restoredFrontend = isset($target) ? $target.'/frontend/dist' : '';
                if (($previousLifecycle['state'] ?? null) === 'active' && is_dir($restoredFrontend)) {
                    $this->frontend->publish($webPrefix, $code, $restoredFrontend);
                } else {
                    $this->frontend->remove($webPrefix, $code);
                }
            }
            if (isset($previousCatalog)) {
                $this->catalog->restore($previousCatalog);
            }
            throw $exception;
        } finally {
            if (isset($catalogLock) && is_resource($catalogLock)) {
                $this->catalog->endOperation($catalogLock);
            }
            if (is_dir($stage)) {
                $this->deleteDirectory($stage);
            }
            if (isset($lockHandle) && is_resource($lockHandle)) {
                $this->locks?->release($lockHandle);
            }
        }
    }

    /**
     * 对已有本地插件目录执行幂等 Setup，不替换插件代码或重新执行应用安装。
     *
     * Setup 会重新同步插件声明的资源和前端产物；用户主动禁用的插件默认保持停用，只有显式传入
     * $enable 才恢复 active。资源同步失败或 Runtime 校验失败时，生命周期和已同步资源会尽量恢复到操作前状态。
     *
     * @return array<string, mixed>
     * @throws \Throwable
     */
    public function setup(string $code, string $webPrefix, bool $enable = false): array
    {
        $code = strtolower($code);
        if (preg_match('/^[a-z][a-z0-9._-]{1,63}$/', $code) !== 1) {
            throw new AddonException('The addon code is invalid.', 'invalid_addon_code');
        }

        $target = $this->resolveInstalledAddonDirectory($code);
        if (null === $target) {
            throw new AddonException('The addon is not installed.', 'addon_not_installed');
        }

        $previousLifecycle = null;
        $lifecycleCaptured = false;
        $previousMapping = null;
        $mappingCaptured = false;
        $resourcesChanged = false;
        $lockHandle = null;
        $frontendSource = $target.'/frontend/dist';
        try {
            $manifest = $this->verifier->verifyRuntime($target);
            $manifestCode = (string) ($manifest['code'] ?? '');
            if ($manifestCode !== $code) {
                throw new AddonException('The addon manifest code does not match the requested operation.', 'addon_code_mismatch');
            }
            $code = $manifestCode;
            $lockHandle = $this->locks?->acquire($code);
            $catalogLock = $this->catalog->beginOperation();
            $previousLifecycle = $this->lifecycle->read($code);
            $lifecycleCaptured = true;
            $previousState = (string) ($previousLifecycle['state'] ?? 'discovered');
            $previousMapping = $this->autoloader->snapshot($code);
            $mappingCaptured = true;
            $this->autoloader->register($target, $manifest);
            $disabledByUser = $previousState === 'inactive'
                && ($previousLifecycle['disabled_by_user'] ?? false) === true;
            $activate = $enable || !$disabledByUser;

            $this->runtimeCache?->clear();
            $this->runMigrations($target);
            $synced = $this->resourceSynchronizer?->sync($target, $code)
                ?? ['schemas' => 0, 'configs' => 0, 'dicts' => 0, 'notices' => 0, 'admin_menus' => 0, 'admin_resources' => 0];
            $resourcesChanged = true;

            if (!$activate) {
                $this->resourceSynchronizer?->deactivate($code);
                $this->frontend->remove($webPrefix, $code);
                $state = $this->lifecycle->transition($code, 'inactive', [
                    'disabled_by_user' => true,
                    'runtime_error' => null,
                    'version' => $manifest['version'],
                    'manifest' => $manifest,
                ]);
                $this->runtimeValidator?->assertDeactivated($code);
                $this->catalog->publish($code);

                return [
                    'code' => $code,
                    'version' => $manifest['version'],
                    'state' => $state['state'],
                    'enabled' => false,
                    'frontend' => false,
                    'resources' => $synced,
                ];
            }

            if ($previousState !== 'active') {
                $this->transitionToReady($code, $previousState, $manifest);
                $event = $previousLifecycle === null || in_array($previousState, ['discovered', 'validating', 'loading'], true)
                    ? 'install'
                    : 'enable';
                $this->lifecycleRegistrar?->invoke($event, $target, $code, $manifest);
            }

            $state = $this->lifecycle->transition($code, 'active', [
                'disabled_by_user' => false,
                'runtime_error' => null,
                'version' => $manifest['version'],
                'manifest' => $manifest,
            ]);
            $this->runtimeValidator?->assertActivated($target, $code, $manifest);

            $frontend = false;
            if (is_dir($frontendSource)) {
                $this->validateFrontendSource($target, $frontendSource);
                $this->frontend->publish($webPrefix, $code, $frontendSource);
                $frontend = true;
            } else {
                $this->frontend->remove($webPrefix, $code);
            }

            $this->catalog->publish($code);
            return [
                'code' => $code,
                'version' => $manifest['version'],
                'state' => $state['state'],
                'enabled' => true,
                'frontend' => $frontend,
                'resources' => $synced,
            ];
        } catch (\Throwable $exception) {
            if ($resourcesChanged) {
                try {
                    if (($previousLifecycle['state'] ?? null) === 'active') {
                        $this->resourceSynchronizer?->sync($target, $code);
                    } else {
                        $this->resourceSynchronizer?->deactivate($code);
                    }
                } catch (\Throwable) {
                    // 资源补偿失败不能覆盖原始错误；下一次 Setup 会重新按插件声明同步。
                }
            }
            try {
                if ($lifecycleCaptured) {
                    $this->lifecycle->restore($code, $previousLifecycle);
                }
            } catch (\Throwable) {
                // 生命周期快照恢复失败不能覆盖触发回滚的原始错误。
            }
            if ($lifecycleCaptured) {
                try {
                    if (($previousLifecycle['state'] ?? null) === 'active' && is_dir($frontendSource)) {
                        $this->frontend->publish($webPrefix, $code, $frontendSource);
                    } else {
                        $this->frontend->remove($webPrefix, $code);
                    }
                } catch (\Throwable) {
                    // 前端补偿失败不能覆盖触发回滚的原始错误；下一次 Setup 会重新发布。
                }
            }
            if ($mappingCaptured) {
                $this->autoloader->restore($code, $previousMapping);
            }
            throw $exception;
        } finally {
            if (isset($catalogLock) && is_resource($catalogLock)) {
                $this->catalog->endOperation($catalogLock);
            }
            if (is_resource($lockHandle)) {
                $this->locks?->release($lockHandle);
            }
        }
    }

    /**
     * 卸载插件代码并停用资源；Schema 业务表、配置值和其他用户数据不会删除。
     *
     * @return array<string, mixed>
     */
    public function uninstall(string $code, string $webPrefix): array
    {
        $code = strtolower($code);
        if (preg_match('/^[a-z][a-z0-9._-]{1,63}$/', $code) !== 1) {
            throw new AddonException('The addon code is invalid.', 'invalid_addon_code');
        }
        $lockHandle = $this->locks?->acquire($code);
        try {
            $catalogLock = $this->catalog->beginOperation();
            $this->runtimeCache?->clear();
            $target = $this->addonsPath.'/'.$code;
            if (!is_dir($target)) {
                throw new AddonException('The addon is not installed.', 'addon_not_installed');
            }
            $previousLifecycle = $this->lifecycle->read($code);
            $manifest = $this->verifier->verifyRuntime($target);
            $previousMapping = $this->autoloader->snapshot($code);
            $backup = $target.'.uninstall-'.bin2hex(random_bytes(5));
            if (!rename($target, $backup)) {
                throw new RuntimeException('Unable to stage addon for uninstall.');
            }
            try {
                $this->autoloader->register($backup, $manifest);
                $dispose = function () use ($code, $webPrefix, $backup, $manifest): void {
                    $this->lifecycleRegistrar?->invoke('uninstall', $backup, $code, $manifest);
                    $this->lifecycle->transition($code, 'disposing');
                    $this->resourceSynchronizer?->deactivate($code);
                    $this->frontend->remove($webPrefix, $code);
                    $this->lifecycle->transition($code, 'disposed');
                    $this->runtimeValidator?->assertDeactivated($code);
                };
                null !== $this->database ? $this->database->transaction($dispose) : $dispose();
                $this->catalog->publish($code);
                $this->deleteDirectory($backup);
                $this->autoloader->restore($code, null);
            } catch (\Throwable $exception) {
                if (is_dir($backup)) {
                    @rename($backup, $target);
                }
                $this->autoloader->restore($code, $previousMapping);
                $this->lifecycle->restore($code, $previousLifecycle);
                $frontendSource = $target.'/frontend/dist';
                if (is_dir($frontendSource)) {
                    $this->frontend->publish($webPrefix, $code, $frontendSource);
                }
                throw $exception;
            }
            return ['code' => $code, 'removed' => true, 'data_preserved' => true];
        } finally {
            if (isset($catalogLock) && is_resource($catalogLock)) {
                $this->catalog->endOperation($catalogLock);
            }
            if (isset($lockHandle) && is_resource($lockHandle)) {
                $this->locks?->release($lockHandle);
            }
        }
    }

    /** PHP 无法卸载旧类，必须在替换文件之前拒绝已经加载目标代码的进程。 */
    private function assertCodeNotLoaded(array $manifest): void
    {
        $installed = realpath($this->addonsPath.'/'.$manifest['code']);
        if ($installed !== false) {
            foreach (get_included_files() as $file) {
                if (str_starts_with($file, $installed.DIRECTORY_SEPARATOR)) {
                    throw new AddonException('插件 '.$manifest['code'].' 的 PHP 文件已加载，请通过独立插件任务执行更新。', 'addon_code_already_loaded');
                }
            }
        }
        $prefix = strtolower(AddonNamespace::fromManifest($manifest).'\\');
        foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $class) {
            if (str_starts_with(strtolower($class), $prefix)) {
                throw new AddonException('插件 '.$manifest['code'].' 的 PHP 类已加载，请通过独立插件任务执行安装或更新。', 'addon_code_already_loaded');
            }
        }
    }

    /** 执行插件自身尚未应用的固定表迁移。 */
    private function runMigrations(string $directory): void
    {
        $path = $directory.'/database/migrations';
        if ($this->migrator === null || !is_dir($path)) {
            return;
        }
        $this->migrator->path($path);
        $this->migrator->run([$path]);
    }

    /** 把 Setup 的生命周期状态推进到可激活的 ready，保留状态图约束。 */
    private function transitionToReady(string $code, string $state, array $manifest): void
    {
        if ($state === 'ready') {
            return;
        }
        if ($state === 'disposed') {
            $this->lifecycle->transition($code, 'discovered');
            $state = 'discovered';
        }
        if ($state === 'inactive') {
            $this->lifecycle->transition($code, 'validating');
            $state = 'validating';
        }
        if ($state === 'discovered') {
            $this->lifecycle->transition($code, 'validating');
            $state = 'validating';
        }
        if ($state === 'validating') {
            $this->lifecycle->transition($code, 'loading');
            $state = 'loading';
        }
        if ($state === 'loading') {
            $this->lifecycle->transition($code, 'ready', [
                'version' => $manifest['version'],
                'manifest' => $manifest,
            ]);
            return;
        }

        if ($state !== 'ready') {
            throw new AddonException('The addon lifecycle state cannot be prepared for Setup.', 'invalid_lifecycle_state', ['state' => $state]);
        }
    }

    /**
     * 重新发布已安装插件的 frontend/dist，不改变插件生命周期或后端资源状态。
     *
     * 此入口只校验 frontend.json 的结构、入口路径和可读性；完整包签名与文件清单由安装流程负责。
     *
     * @return array<string, mixed>
     */
    public function syncFrontend(string $code, string $webPrefix): array
    {
        $code = strtolower($code);
        if (preg_match('/^[a-z][a-z0-9._-]{1,63}$/', $code) !== 1) {
            throw new AddonException('The addon code is invalid.', 'invalid_addon_code');
        }
        $lockHandle = $this->locks?->acquire($code);
        try {
            $catalogLock = $this->catalog->beginOperation();
            $source = $this->addonsPath.'/'.$code.'/frontend/dist';
            if (!is_dir($source)) {
                throw new AddonException('The addon frontend source is unavailable.', 'source_unavailable');
            }
            $this->validateFrontendSource($this->addonsPath.'/'.$code, $source);
            return $this->frontend->publish($webPrefix, $code, $source);
        } finally {
            if (isset($catalogLock) && is_resource($catalogLock)) {
                $this->catalog->endOperation($catalogLock);
            }
            if (isset($lockHandle) && is_resource($lockHandle)) {
                $this->locks?->release($lockHandle);
            }
        }
    }

    /** 确保 frontend.json 声明的 trusted/iframe 入口位于 dist 内且文件类型与 sandbox 匹配。 */
    private function validateFrontendSource(string $addonDirectory, string $source): void
    {
        $sourceRoot = realpath($source);
        if (!is_string($sourceRoot) || !is_dir($sourceRoot)) {
            throw new AddonException('The addon frontend source is unavailable.', 'source_unavailable');
        }

        $descriptorPath = $addonDirectory.'/frontend/frontend.json';
        if (!is_file($descriptorPath)) {
            return;
        }
        try {
            $descriptor = json_decode((string) file_get_contents($descriptorPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new AddonException('The addon frontend descriptor is invalid JSON.', 'frontend_descriptor_invalid');
        }
        $entries = is_array($descriptor) ? ($descriptor['entries'] ?? null) : null;
        if (!is_array($descriptor) || array_is_list($descriptor) || !is_array($entries) || !array_is_list($entries)) {
            throw new AddonException('The addon frontend descriptor entries are invalid.', 'frontend_entries_invalid');
        }
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw new AddonException('The addon frontend entry is invalid.', 'frontend_entry_invalid');
            }
            $entryPath = (string) ($entry['entry'] ?? '');
            $sandbox = (string) ($entry['sandbox'] ?? '');
            $segments = explode('/', $entryPath);
            if ($entryPath === '' || str_starts_with($entryPath, '/') || str_contains($entryPath, '\\')
                || in_array('', $segments, true) || in_array('.', $segments, true) || in_array('..', $segments, true)
                || preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/', $entryPath) !== 1
                || !in_array($sandbox, ['trusted', 'iframe'], true)) {
                throw new AddonException('The addon frontend entry path is invalid.', 'frontend_entry_path_invalid');
            }
            $extension = strtolower((string) pathinfo($entryPath, PATHINFO_EXTENSION));
            if (($sandbox === 'trusted' && !in_array($extension, ['js', 'mjs'], true))
                || ($sandbox === 'iframe' && $extension !== 'html')
            ) {
                throw new AddonException('The addon frontend entry type is invalid.', 'frontend_entry_type_invalid');
            }
            $publishedEntry = realpath($sourceRoot.'/'.$entryPath);
            if (!is_string($publishedEntry) || !str_starts_with($publishedEntry, $sourceRoot.DIRECTORY_SEPARATOR) || !is_file($publishedEntry) || !is_readable($publishedEntry)) {
                throw new AddonException('The addon frontend entry is unavailable.', 'frontend_entry_unavailable', ['entry' => $entryPath]);
            }
        }
    }

    /** 在解包前复核本地 artifact，避免下载完成到安装执行之间发生文件替换。 */
    private function verifyArtifactChecksum(string $source, ?string $expectedSha256): void
    {
        if (null === $expectedSha256 || '' === $expectedSha256) {
            return;
        }

        $path = realpath($source);
        if (!is_string($path) || !is_file($path)) {
            throw new AddonException(
                'The addon checksum can only verify a local package artifact.',
                'checksum_source_unavailable'
            );
        }

        $actualSha256 = hash_file('sha256', $path);
        if (!is_string($actualSha256) || !hash_equals(strtolower($expectedSha256), $actualSha256)) {
            throw new AddonException('The addon artifact checksum is invalid.', 'checksum_mismatch');
        }
    }

    private function deleteDirectory(string $directory): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }

    /**
     * Resolve the installed directory using its real filesystem spelling.
     * This keeps require_once and lifecycle operations stable on case-insensitive filesystems.
     */
    private function resolveInstalledAddonDirectory(string $code): ?string
    {
        if (is_dir($this->addonsPath)) {
            foreach (glob($this->addonsPath.'/*', GLOB_ONLYDIR) ?: [] as $directory) {
                $name = basename($directory);
                if ($name !== strtolower($code)) {
                    continue;
                }
                $resolved = realpath($directory);
                if (is_string($resolved) && is_dir($resolved)) {
                    return $resolved;
                }
            }
        }

        $direct = realpath($this->addonsPath.'/'.strtolower($code));
        if (is_string($direct) && is_dir($direct)) {
            return $direct;
        }

        return null;
    }
}
