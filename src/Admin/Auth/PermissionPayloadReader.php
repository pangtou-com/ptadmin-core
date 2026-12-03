<?php

declare(strict_types=1);

namespace PTAdmin\Admin\Auth;

use Illuminate\Database\ConnectionInterface;

/** 批量读取授权记录，供 Runtime 输出与授权来源共用。 */
final class PermissionPayloadReader
{
    public function __construct(private readonly ConnectionInterface $database)
    {
    }

    /**
     * @param list<int|string> $subjectIds
     * @return array<int|string, list<array<string,mixed>>>
     */
    public function forSubjects(string $subjectType, array $subjectIds): array
    {
        return $this->database->table('admin_grants as grants')
            ->join('admin_resources as resources', 'resources.id', '=', 'grants.resource_id')
            ->whereNull('resources.deleted_at')
            ->where('grants.subject_type', $subjectType)->whereIn('grants.subject_id', $subjectIds)
            ->orderBy('grants.id')
            ->get(['grants.subject_id', 'resources.resource_key', 'grants.effect', 'grants.abilities_json',
                'grants.priority', 'grants.scope_type', 'grants.scope_value_json', 'grants.conditions_json', 'grants.expires_at'])
            ->groupBy('subject_id')->map(static fn ($grants): array => $grants->map(static function ($grant): array {
            return [
                'resource_key' => (string) $grant->resource_key,
                'effect' => (string) $grant->effect,
                'abilities' => (array) json_decode((string) $grant->abilities_json, true),
                'priority' => (int) $grant->priority,
                'scope_type' => $grant->scope_type === null ? null : (string) $grant->scope_type,
                'scope_value' => $grant->scope_value_json === null ? null : json_decode((string) $grant->scope_value_json, true),
                'conditions' => $grant->conditions_json === null ? null : json_decode((string) $grant->conditions_json, true),
                'expires_at' => $grant->expires_at === null ? null : (string) $grant->expires_at,
            ];
        })->all())->all();
    }

}
