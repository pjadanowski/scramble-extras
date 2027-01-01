<?php

namespace PawelJadanowski\ScrambleExtras;

use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use Spatie\QueryBuilder\AllowedFilter;

/**
 * Reads one entry of allowedFilters(): its name, kind and default, and the doc
 * comment on it.
 */
trait ReadsFilterEntries
{
    /**
     * @param  array<string, mixed>  $scope
     * @return array{name: string, kind: string, column?: string, default?: string, description?: string, example?: mixed, format?: string}|null
     */
    protected function buildFilterEntry(Node\Expr $expr, Node $hostForDoc, array $scope): ?array
    {
        $name = $this->stringValue($expr, $scope);
        if ($name !== null) {
            return $this->withDocAttributes(['name' => $name, 'kind' => 'partial'], $hostForDoc);
        }

        $builder = $this->builderCall($expr, AllowedFilter::class, 'AllowedFilter', $scope);
        if ($builder === null) {
            return null;
        }

        $entry = ['name' => $builder['name'], 'kind' => $builder['method']];

        // exact('name', 'internal_column'): the cast lives on the column.
        $column = $this->argument($builder['call'], 1, 'internalName');
        $column = $column === null ? null : $this->stringValue($column, $scope);
        if ($column !== null) {
            $entry['column'] = $column;
        }

        $default = $this->filterDefault($expr, $scope);
        if ($default !== null) {
            $entry['default'] = $default;
        }

        return $this->withDocAttributes($entry, $hostForDoc);
    }

    /**
     * The value given to ->default() in the chain, as the query string would
     * spell it.
     *
     * @param  array<string, mixed>  $scope
     */
    protected function filterDefault(Node\Expr $expr, array $scope): ?string
    {
        for (; $expr instanceof MethodCall; $expr = $expr->var) {
            if (! $expr->name instanceof Identifier || $expr->name->name !== 'default') {
                continue;
            }

            $value = $this->argument($expr, 0, 'value');
            if ($value === null) {
                return null;
            }

            // Several values are separated like in the query string; one that
            // can't be read leaves the default unknown.
            $values = array_map(
                fn (array $item) => $this->queryValue($item[0], $item[2]),
                $this->expand($value, $value, $scope, branches: false),
            );

            return $values === [] || in_array(null, $values, true)
                ? null
                : implode(config('query-builder.delimiter') ?? ',', $values);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $scope
     */
    protected function queryValue(Node\Expr $value, array $scope): ?string
    {
        if ($value instanceof ClassConstFetch) {
            $constant = $this->constantValue($value);
            $constant = $constant instanceof \BackedEnum ? $constant->value : $constant;

            return is_int($constant) || is_float($constant) || is_string($constant) ? (string) $constant : null;
        }

        if ($value instanceof Node\Expr\ConstFetch) {
            $name = $value->name->toLowerString();

            return in_array($name, ['true', 'false'], true) ? $name : null;
        }

        if ($value instanceof Node\Scalar\LNumber || $value instanceof Node\Scalar\DNumber) {
            return (string) $value->value;
        }

        return $this->stringValue($value, $scope);
    }

    /**
     * @param  array{name: string, kind: string}  $entry
     * @return array{name: string, kind: string, description?: string, example?: mixed, format?: string}
     */
    protected function withDocAttributes(array $entry, Node $host): array
    {
        $doc = $host->getDocComment();
        if ($doc !== null) {
            $text = $doc->getText();
            foreach (['example', 'format'] as $tag) {
                $value = PhpDocTags::first($text, $tag);
                if ($value !== null) {
                    $entry[$tag] = $value;
                }
            }
            $description = $this->cleanDocText($text);
            if ($description !== '') {
                $entry['description'] = $description;
            }
        }

        return $entry;
    }

    protected function cleanDocText(string $doc): string
    {
        $lines = preg_split('/\r?\n/', $doc) ?: [];
        $text = [];
        foreach ($lines as $line) {
            $line = trim($line, " \t/*");
            if ($line === '' || str_starts_with($line, '@')) {
                continue;
            }
            $text[] = $line;
        }

        return trim(implode(' ', $text));
    }
}
