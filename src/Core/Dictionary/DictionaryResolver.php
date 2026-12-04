<?php

declare(strict_types=1);

namespace PTAdmin\Core\Dictionary;

use PTAdmin\Core\Dictionary\Models\DictionaryItem;
use PTAdmin\Core\Dictionary\Models\DictionaryDefinition;
use PTAdmin\Schema\Contracts\BatchDictionaryResolverInterface;

/** Schema Runtime 的数据库字典解析实现。 */
final class DictionaryResolver implements BatchDictionaryResolverInterface
{
    public function __construct(private DictionaryService $dictionaries)
    {
    }

    public function candidates(string $code, array $query, string $fieldType): array
    {
        try {
            $definition = $this->dictionaries->definitionModel($code);
            $this->assertCompatible((string) $definition->value_type, $fieldType);
            $page = max(1, (int) ($query['page'] ?? 1));
            $limit = max(1, min(200, (int) ($query['limit'] ?? 20)));
            $items = DictionaryItem::query()->where([
                'dict_id' => $definition->getKey(),
                'enabled' => true,
            ]);
            $keyword = trim((string) ($query['keyword'] ?? ''));
            if ($keyword !== '') {
                $items->where(static function ($nested) use ($keyword): void {
                    $nested->where('label', 'like', '%'.$keyword.'%')
                        ->orWhere('value', 'like', '%'.$keyword.'%');
                });
            }
            $total = (clone $items)->count();
            $results = $items->orderBy('sort')->orderBy('id')->forPage($page, $limit)->get()
                ->map(fn (DictionaryItem $item): array => $this->candidate($item, (string) $definition->value_type, false))
                ->all();
            $selected = [];
            $values = $this->normalizedValues((array) ($query['values'] ?? []), $definition->value_type);
            $matches = $this->dictionaries->itemsByRequestedValues([$definition->id => $values], true)[$definition->id] ?? [];
            foreach ($values as $value) {
                $item = $matches[$value] ?? null;
                if ($item instanceof DictionaryItem) {
                    $selected[] = $this->candidate($item, (string) $definition->value_type, !$item->enabled || $item->trashed());
                }
            }

            return [
                'results' => $results,
                'selected' => $selected,
                'total' => $total,
                'page' => $page,
                'limit' => $limit,
                'has_more' => $total > $page * $limit,
            ];
        } catch (DictionaryException $exception) {
            throw new \InvalidArgumentException($exception->getMessage(), previous: $exception);
        }
    }

    public function assertAllowed(string $code, mixed $value, bool $multiple, string $fieldType): void
    {
        $errors = $this->selectionErrors(['selection' => ['code' => $code, 'value' => $value, 'multiple' => $multiple, 'type' => $fieldType]]);
        if ($errors !== []) {
            throw new \InvalidArgumentException($errors['selection']);
        }
    }

    public function selectionErrors(array $fields): array
    {
        $codes = array_unique(array_map(static fn ($field) => strtolower(trim($field['code'])), $fields));
        $definitions = [];
        foreach (array_chunk($codes, 300) as $batch) {
            $definitions += DictionaryDefinition::query()->where('status', true)->whereIn('code', $batch)
                ->get(['id', 'code', 'value_type'])->keyBy('code')->all();
        }
        $errors = [];
        $selections = [];
        $values = [];
        foreach ($fields as $name => $field) {
            $definition = $definitions[strtolower(trim($field['code']))] ?? null;
            if ($definition === null) {
                $errors[$name] = '数据字典不存在或已停用。';
                continue;
            }
            try {
                $this->assertCompatible($definition->value_type, $field['type']);
                $input = $field['multiple'] && is_array($field['value']) ? $field['value'] : [$field['value']];
                $normalized = $this->normalizedValues($input, $definition->value_type);
                $selections[$name] = [$definition->id, $normalized];
                foreach ($normalized as $value) {
                    $values[$definition->id][$value] = $value;
                }
            } catch (DictionaryException $error) {
                $errors[$name] = $error->getMessage();
            }
        }
        $matches = $this->dictionaries->itemsByRequestedValues($values, false);
        foreach ($selections as $name => [$id, $normalized]) {
            if (array_diff_key(array_flip($normalized), $matches[$id] ?? []) !== []) {
                $errors[$name] = '字段值不属于当前字典的启用条目。';
            }
        }
        return $errors;
    }

    /** @return list<string> */
    private function normalizedValues(array $values, string $valueType): array
    {
        return array_map(fn ($value): string => $this->dictionaries->normalizeValue($value, $valueType), array_values($values));
    }

    private function assertCompatible(string $valueType, string $fieldType): void
    {
        $compatible = $valueType === 'string'
            ? $fieldType === 'string'
            : in_array($fieldType, ['number', 'integer'], true);
        if (!$compatible) {
            throw new DictionaryException('Schema 字段类型与字典值类型不匹配。', 'dictionary_value_type_mismatch');
        }
    }

    /** @return array<string, mixed> */
    private function candidate(DictionaryItem $item, string $valueType, bool $disabled): array
    {
        return [
            'value' => $this->dictionaries->outputValue((string) $item->value, $valueType),
            'label' => (string) $item->label,
            'description' => '',
            'disabled' => $disabled,
            'display' => (array) ($item->display_json ?? ['type' => 'default']),
        ];
    }
}
