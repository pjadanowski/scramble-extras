<?php

namespace PawelJadanowski\ScrambleExtras;

use PhpParser\Node;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Finds where a query builder is made, and the methods that configure it
 * further.
 */
trait FollowsQueryBuilders
{
    /**
     * `self::x()` / `static::x()` / `new static` continue in the current
     * class; `new SomeQuery` / `SomeQuery::make()` on a QueryBuilder subclass mean that
     * subclass configures the query, so its constructor / that method are
     * walked. `parent::__construct(User::query())` in such a subclass names
     * the model.
     */
    protected function collectFollowUp(StaticCall|New_ $node): void
    {
        $method = $node instanceof New_
            ? '__construct'
            : ($node->name instanceof Identifier ? $node->name->name : null);

        if ($method === null || ! $node->class instanceof Node\Name) {
            return;
        }

        $keyword = strtolower($node->class->toString());

        if (in_array($keyword, ['self', 'static'], true)) {
            if ($this->currentClass !== null) {
                $this->pendingMethods[] = [$this->currentClass, $method];
            }

            return;
        }

        if ($keyword === 'parent') {
            if ($method === '__construct' && $this->currentClass !== null && is_a($this->currentClass, QueryBuilder::class, true)) {
                $this->found = true;
                $this->modelClass ??= $this->extractModelClass($this->argument($node, 0, 'subject'));
            }

            return;
        }

        $class = $this->resolveClassName($node->class);

        if ($method !== 'for') {
            $this->followQueryBuilder($class, $method);
        }
    }

    /**
     * Walk $method next if $class is a QueryBuilder subclass.
     */
    public function followQueryBuilder(string $class, string $method): void
    {
        if (class_exists($class) && is_subclass_of($class, QueryBuilder::class)) {
            $this->found = true;
            $this->pendingMethods[] = [$class, $method];
        }
    }

    protected function isQueryBuilderFor(StaticCall $node): bool
    {
        $method = $node->name instanceof Identifier ? $node->name->name : null;
        if ($method !== 'for') {
            return false;
        }

        return $this->isClass($node->class, QueryBuilder::class, 'QueryBuilder');
    }
}
