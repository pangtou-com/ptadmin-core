<?php

declare(strict_types=1);

namespace PTAdmin\Schema\Contracts;

/** 支持一次查询同一表单的多个闭集字典字段。 */
interface BatchDictionaryResolverInterface extends DictionaryResolverInterface
{
    /**
     * @param array<string, array{code:string, value:mixed, multiple:bool, type:string}> $fields
     * @return array<string, string> 按字段返回不可接受的选值及原因。
     */
    public function selectionErrors(array $fields): array;
}
