<?php

declare(strict_types=1);

namespace PTAdmin\Admin\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PTAdmin\Admin\Auth\PermissionPayloadReader;
use PTAdmin\Admin\Facades\AdminAuth;
use PTAdmin\Admin\Models\AdminRole;
use PTAdmin\Core\Http\Responses\AdminResponse;
use PTAdmin\Schema\Contracts\SchemaAuthorizationInterface;
use PTAdmin\Schema\Contracts\SchemaScopeResolverInterface;
use PTAdmin\Schema\Runtime\ServerConstraintApplier;

/** 授权工作台的角色来源，沿用角色详情的 view 权限及数据范围。 */
final class RolePermissionSourcesController
{
    public function __invoke(
        Request $request,
        SchemaAuthorizationInterface $authorization,
        SchemaScopeResolverInterface $scopes,
        ServerConstraintApplier $constraints,
        PermissionPayloadReader $permissions,
    ): JsonResponse {
        $input = $request->validate(['ids' => ['present', 'array', 'max:1000'], 'ids.*' => ['required', 'integer', 'min:1', 'distinct']]);
        $subject = AdminAuth::user();
        if (!$authorization->allows($subject, 'admin.admin_roles', 'view')) {
            return AdminResponse::error(40300, '当前账号无权查看角色授权来源。', null, 403);
        }
        $ids = array_map('intval', $input['ids']);
        $query = AdminRole::query()->whereIn('id', $ids);
        $constraints->apply($query, $scopes->resolve($subject, 'admin.admin_roles', 'view'));
        $roles = $query->get(['id', 'name', 'status'])->keyBy('id');
        $grants = $permissions->forSubjects('role', $roles->modelKeys());
        $results = [];
        foreach ($ids as $id) {
            if ($role = $roles->get($id)) {
                $results[] = ['id' => $role->id, 'name' => $role->name, 'enabled' => $role->status, 'permissions' => $grants[$id] ?? []];
            }
        }
        return AdminResponse::success('', ['roles' => $results, 'incomplete' => count($results) !== count($ids)]);
    }
}
