<?php

namespace PawelJadanowski\ScrambleExtras;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\ClosureUse;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp\Concat;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\Case_;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Switch_;

/**
 * Keeps what the local variables hold while a method body is walked, with every
 * branch of an `if` or `switch` taken into account.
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
     * The if and switch statements being walked, outermost first.
     *
     * @var list<Branches>
     */
    protected array $branches = [];

    /**
     * The variables around the closures being walked, outermost first.
     *
     * @var list<array<string, mixed>>
     */
    protected array $outerVariables = [];

    protected function trackVariables(Node $node): void
    {
        match (true) {
            $node instanceof Assign => $this->rememberVariable($node),
            $node instanceof Concat && $node->var instanceof Variable && is_string($node->var->name) => $this->variables[$node->var->name] = [$node, $this->variables],
            $node instanceof FuncCall => $this->rememberPush($node),
            $node instanceof FunctionLike => $this->enterFunction($node),
            $node instanceof If_ => $this->branches[] = new Branches($this->variables, $node->stmts),
            $node instanceof Switch_ => $this->branches[] = new Branches($this->variables),
            $node instanceof Foreach_ => $this->enterLoop($node),
            $node instanceof ElseIf_, $node instanceof Else_, $node instanceof Case_ => $this->enterBranch(),
            default => null,
        };
    }

    public function leaveNode(Node $node)
    {
        match (true) {
            $node instanceof FunctionLike => $this->leaveFunction($node),
            $node instanceof ElseIf_, $node instanceof Else_ => end($this->branches)->end($node->stmts, $this->variables),
            $node instanceof Case_ => end($this->branches)->endCase($node->stmts, $this->variables),
            $node instanceof If_ => $this->leaveBranches(isComplete: $node->else !== null),
            $node instanceof Switch_ => $this->leaveBranches(isComplete: $this->hasDefault($node)),
            $node instanceof Foreach_ => array_pop($this->loops),
            default => null,
        };

        return null;
    }

    /**
     * Every branch starts from the same state, and a `case` also from that of
     * a previous one without a `break`.
     */
    protected function enterBranch(): void
    {
        $branches = end($this->branches);
        $branches->endFirst($this->variables);

        $this->variables = $branches->fallThrough === null
            ? $branches->before
            : $this->mergeVariables([$branches->before, $branches->fallThrough], $branches->before);
    }

    /**
     * @param  bool  $isComplete  whether one of the branches is always taken
     */
    protected function leaveBranches(bool $isComplete): void
    {
        $branches = array_pop($this->branches);
        $branches->endFirst($this->variables);
        $outcomes = $branches->outcomes();

        $this->variables = $this->mergeVariables(
            $isComplete ? $outcomes : [$branches->before, ...$outcomes],
            $branches->before,
        );
    }

    /**
     * A closure only sees the variables it uses, an arrow function all but
     * those its parameters hide.
     */
    protected function enterFunction(FunctionLike $node): void
    {
        $this->outerVariables[] = $this->variables;

        $this->variables = match (true) {
            $node instanceof ArrowFunction => array_diff_key($this->variables, array_flip($this->variableNames($node->params))),
            $node instanceof Closure => array_intersect_key($this->variables, array_flip($this->variableNames($node->uses))),
            default => [],
        };
    }

    /**
     * What it assigns stays inside, except for `use (&$filters)`.
     */
    protected function leaveFunction(FunctionLike $node): void
    {
        $outer = array_pop($this->outerVariables);

        // Not entered: a visitor can skip functions.
        if ($outer === null) {
            return;
        }

        $shared = $node instanceof Closure ? $this->variableNames(array_filter($node->uses, fn (ClosureUse $use) => $use->byRef)) : [];

        $this->variables = array_merge($outer, array_intersect_key($this->variables, array_flip($shared)));
    }

    /**
     * @param  array<Param|ClosureUse>  $nodes
     * @return list<string>
     */
    protected function variableNames(array $nodes): array
    {
        $names = array_map(fn (Param|ClosureUse $node) => $node->var instanceof Variable ? $node->var->name : null, $nodes);

        return array_values(array_filter($names, 'is_string'));
    }

    protected function hasDefault(Switch_ $node): bool
    {
        return array_filter($node->cases, fn (Case_ $case) => $case->cond === null) !== [];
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
            $value = new Array_([new ArrayItem($target, unpack: true), new ArrayItem($this->inEveryRound($value), null, false, $node->getAttributes())]);
        }

        if ($target instanceof Variable && is_string($target->name)) {
            $this->variables[$target->name] = [$this->inLoop($target, $value), $this->variables];
        }
    }

    /**
     * array_push($filters, 'x') adds to what the variable holds.
     */
    protected function rememberPush(FuncCall $node): void
    {
        $arguments = array_filter($node->args, fn (Node $arg) => $arg instanceof Arg);
        $target = ($arguments[0] ?? null)?->value;

        if ($node->name instanceof Name && $node->name->toLowerString() === 'array_push'
            && $target instanceof Variable && is_string($target->name)) {
            $this->variables[$target->name] = [
                new Array_(array_map(fn (Arg $arg) => new ArrayItem($this->inEveryRound($arg->value), null, false, $arg->getAttributes()), array_values($arguments))),
                $this->variables,
            ];
        }
    }
}
