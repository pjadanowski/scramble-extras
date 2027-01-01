<?php

namespace PawelJadanowski\ScrambleExtras;

use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use Spatie\QueryBuilder\AllowedSort;

/**
 * Reads allowedSorts() and defaultSort().
 */
trait ReadsSorts
{
    protected function addSorts(MethodCall $node): void
    {
        foreach ($this->listItems($node) as [$expr, , $scope]) {
            $name = $this->stringValue($expr, $scope)
                ?? $this->builderCall($expr, AllowedSort::class, 'AllowedSort', $scope)['name'] ?? null;

            if ($name !== null) {
                // The query builder ignores a leading "-" here.
                $this->sorts = $this->append($this->sorts, ltrim($name, '-'));
            }
        }
    }

    /**
     * Every default sort, as the `sort` parameter would spell it: `-name,id`.
     */
    protected function defaultSortValue(MethodCall $node): ?string
    {
        $sorts = [];

        // Only one branch of a condition can be the default.
        foreach ($this->listItems($node, branches: false) as [$expr, , $scope]) {
            $name = $this->stringValue($expr, $scope);

            if ($name === null) {
                $name = $this->builderCall($expr, AllowedSort::class, 'AllowedSort', $scope)['name'] ?? null;

                if ($name !== null && $this->sortsDescending($expr)) {
                    $name = '-'.ltrim($name, '-');
                }
            }

            if ($name !== null) {
                $sorts[] = $name;
            }
        }

        return $sorts === [] ? null : implode(',', $sorts);
    }

    /**
     * Whether the chain has ->defaultDirection(SortDirection::Descending)
     * (DESCENDING in query builder 6).
     */
    protected function sortsDescending(Node $expr): bool
    {
        for (; $expr instanceof MethodCall; $expr = $expr->var) {
            $direction = $this->argument($expr, 0, 'defaultDirection');

            if ($expr->name instanceof Identifier && $expr->name->name === 'defaultDirection'
                && $direction instanceof ClassConstFetch && $direction->name instanceof Identifier) {
                return strtolower($direction->name->name) === 'descending';
            }
        }

        return false;
    }
}
