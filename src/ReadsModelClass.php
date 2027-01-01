<?php

namespace PawelJadanowski\ScrambleExtras;

use Illuminate\Database\Eloquent\Model;
use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;

/**
 * Finds the model a query builder is made for.
 */
trait ReadsModelClass
{
    /**
     * The model of `QueryBuilder::for(User::class)`, `for(User::query())`
     * or `for(User::where(...))`, also through a variable
     * (`$query = User::query(); $query = $query->where(...)`).
     *
     * @param  array<string, mixed>|null  $scope
     */
    protected function extractModelClass(?Node $node, ?array $scope = null): ?string
    {
        $scope ??= $this->variables;
        $root = $this->chainRoot($node);

        if ($root instanceof Variable) {
            [$value, $valueScope] = $this->resolve($root, $scope);

            return $value instanceof Variable ? null : $this->extractModelClass($value, $valueScope);
        }

        if ($root instanceof AlternativeValues) {
            foreach ($root->items as [$item, , $itemScope]) {
                $class = $this->extractModelClass($item, $itemScope);
                if ($class !== null) {
                    return $class;
                }
            }

            return null;
        }

        $class = $this->extractClassConst($node);
        if ($class !== null) {
            return $class;
        }

        // User::query() / User::where(...)->...: only a model is a model.
        if ($root instanceof StaticCall && $root->class instanceof Node\Name) {
            $class = $this->resolveClassName($root->class);

            return class_exists($class) && is_subclass_of($class, Model::class) ? $class : null;
        }

        return null;
    }

    protected function extractClassConst(?Node $node): ?string
    {
        if (! $node instanceof ClassConstFetch) {
            return null;
        }
        if (! ($node->name instanceof Identifier && $node->name->name === 'class')) {
            return null;
        }

        return $this->resolveClassName($node->class) ?: null;
    }
}
