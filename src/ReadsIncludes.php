<?php

namespace PawelJadanowski\ScrambleExtras;

use PhpParser\Node\Expr\MethodCall;
use Spatie\QueryBuilder\AllowedInclude;

/**
 * Reads allowedIncludes() and allowedFields().
 */
trait ReadsIncludes
{
    /**
     * Each include is also recorded in $includeEntries with how it was
     * declared.
     */
    protected function addIncludes(MethodCall $node): void
    {
        foreach ($this->listItems($node) as [$expr, , $scope]) {
            $name = $this->stringValue($expr, $scope);
            $kind = 'string';

            if ($name === null) {
                $builder = $this->builderCall($expr, AllowedInclude::class, 'AllowedInclude', $scope);
                $name = $builder['name'] ?? null;
                $kind = ($builder['method'] ?? null) === 'relationship' ? 'relationship' : 'builder';
            }

            if ($name !== null) {
                $this->includes = $this->append($this->includes, $name);
                $this->includeEntries[] = ['name' => $name, 'kind' => $kind];
            }
        }
    }

    protected function addFields(MethodCall $node): void
    {
        foreach ($this->listItems($node) as [$expr, , $scope]) {
            $name = $this->stringValue($expr, $scope);

            if ($name !== null) {
                $this->fields = $this->append($this->fields, $name);
            }
        }
    }
}
