<?php

namespace PawelJadanowski\ScrambleExtras;

use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;

/**
 * Keeps what the local variables hold while a method body is walked, with every
 * branch of an `if` taken into account.
 */
trait TracksVariables
{
    /**
     * Local variable => its last assigned value, and the variables as they
     * were before that assignment (which is what the value refers to, so
     * `$a = [...$a, 'x']` resolves instead of recursing).
     *
     * @var array<string, array{0: Node\Expr, 1: array<string, mixed>}>
     */
    protected array $variables = [];

    /**
     * The if statements being walked, outermost first: the variables before
     * it, and after each of its branches that goes on.
     *
     * @var list<array{node: If_, before: array<string, mixed>, after: list<array<string, mixed>>, inFirstBranch: bool}>
     */
    protected array $conditions = [];

    protected function trackVariables(Node $node): void
    {
        if ($node instanceof Assign) {
            $this->rememberVariable($node);
        }

        if ($node instanceof If_) {
            $this->conditions[] = ['node' => $node, 'before' => $this->variables, 'after' => [], 'inFirstBranch' => true];
        } elseif ($node instanceof ElseIf_ || $node instanceof Else_) {
            // The previous branch is over, this one starts from the same state.
            $this->endFirstBranch();
            $this->variables = end($this->conditions)['before'];
        }
    }

    public function leaveNode(Node $node)
    {
        if ($node instanceof ElseIf_ || $node instanceof Else_) {
            $this->endBranch($node->stmts);
        }

        if ($node instanceof If_) {
            $this->endFirstBranch();
            $condition = array_pop($this->conditions);
            $outcomes = $condition['after'];

            if ($node->else === null) {
                array_unshift($outcomes, $condition['before']);
            }

            $this->variables = $this->mergeVariables($outcomes, $condition['before']);
        }

        return null;
    }

    /**
     * The `if` itself has no node for its first branch.
     */
    protected function endFirstBranch(): void
    {
        $condition = count($this->conditions) - 1;

        if ($this->conditions[$condition]['inFirstBranch']) {
            $this->conditions[$condition]['inFirstBranch'] = false;
            $this->endBranch($this->conditions[$condition]['node']->stmts);
        }
    }

    /**
     * Keeps the variables of a branch, unless it leaves the method.
     *
     * @param  array<Node\Stmt>  $stmts
     */
    protected function endBranch(array $stmts): void
    {
        $last = end($stmts);
        $leaves = $last instanceof Return_
            || ($last instanceof Node\Stmt\Expression && $last->expr instanceof Node\Expr\Throw_);

        if (! $leaves) {
            $this->conditions[count($this->conditions) - 1]['after'][] = $this->variables;
        }
    }

    /**
     * The variables after a condition: one that differs between the branches
     * can hold the entries of each.
     *
     * @param  list<array<string, mixed>>  $outcomes
     * @param  array<string, mixed>  $before
     * @return array<string, mixed>
     */
    protected function mergeVariables(array $outcomes, array $before): array
    {
        if (count($outcomes) < 2) {
            return $outcomes[0] ?? $before;
        }

        $merged = [];

        foreach (array_keys(array_merge(...$outcomes)) as $name) {
            $values = [];
            foreach ($outcomes as $outcome) {
                if (isset($outcome[$name]) && ! in_array($outcome[$name][0], array_column($values, 0), true)) {
                    $values[] = $outcome[$name];
                }
            }

            if (count($values) === 1) {
                $merged[$name] = $values[0];

                continue;
            }

            $merged[$name] = [$this->alternatives($values), []];
        }

        return $merged;
    }

    /**
     * The entries are listed right away, so that a chain of conditions doesn't
     * double them with each one.
     *
     * @param  list<array{0: Node\Expr, 1: array<string, mixed>}>  $values
     */
    protected function alternatives(array $values): AlternativeValues
    {
        $items = [];
        foreach ($values as [$expr, $scope]) {
            foreach ($this->expand($expr, $expr, $scope, calls: false) as $item) {
                $items[spl_object_id($item[0])] ??= $item;
            }
        }

        return new AlternativeValues(array_values($items));
    }

    protected function rememberVariable(Assign $node): void
    {
        $target = $node->var;
        $value = $node->expr;

        // $filters[] = 'x' adds to what the variable holds.
        if ($target instanceof ArrayDimFetch && $target->dim === null) {
            $target = $target->var;
            $value = new Array_([new ArrayItem($target, unpack: true), new ArrayItem($value, null, false, $node->getAttributes())]);
        }

        if ($target instanceof Variable && is_string($target->name)) {
            $this->variables[$target->name] = [$value, $this->variables];
        }
    }
}
