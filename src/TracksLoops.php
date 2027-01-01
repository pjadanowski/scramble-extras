<?php

namespace PawelJadanowski\ScrambleExtras;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\NodeFinder;

/**
 * Reads what a `foreach` adds to a list, once for each value it goes through.
 */
trait TracksLoops
{
    /**
     * The loops being walked, outermost first.
     *
     * @var list<Foreach_>
     */
    protected array $loops = [];

    /**
     * The variables of a loop are known by the list it goes through, until the
     * loop assigns something else to them.
     */
    protected function enterLoop(Foreach_ $loop): void
    {
        $this->loops[] = $loop;

        foreach ([$loop->keyVar, $loop->valueVar] as $variable) {
            if ($variable instanceof Variable && is_string($variable->name)) {
                unset($this->variables[$variable->name]);
            }
        }
    }

    /**
     * `$filters[] = AllowedFilter::exact($name)` in a loop over $names adds
     * what `array_map(fn ($name) => AllowedFilter::exact($name), $names)`
     * returns.
     */
    protected function inEveryRound(Expr $added): Expr
    {
        foreach (array_reverse($this->loops) as $loop) {
            $list = match (true) {
                $this->mentions($added, $loop->valueVar) => $loop->expr,
                $this->mentions($added, $loop->keyVar) => $this->call('array_keys', $loop->expr),
                default => null,
            };

            if ($list !== null) {
                $variable = $this->mentions($added, $loop->valueVar) ? $loop->valueVar : $loop->keyVar;
                $added = $this->call('array_map', new ArrowFunction(['params' => [new Param($variable)], 'expr' => $added]), $list);
            }
        }

        return $added;
    }

    /**
     * `$filters = [...$filters, $name]` and array_merge() in a loop add to what
     * the variable holds, like `$filters[] =` does.
     */
    protected function inLoop(Variable $target, Expr $value): Expr
    {
        if ($this->loops === []) {
            return $value;
        }

        $isMerge = $value instanceof FuncCall && $value->name instanceof Name && $value->name->toLowerString() === 'array_merge';

        $lists = match (true) {
            $value instanceof Array_ => [$value],
            $isMerge => array_map(fn (Node $arg) => $arg instanceof Arg ? $arg->value : null, $value->args),
            default => [],
        };

        $items = [];
        foreach ($lists as $list) {
            array_push($items, ...($list instanceof Array_ ? array_filter($list->items) : [new ArrayItem($list ?? $value, unpack: true)]));
        }

        $keepsTarget = array_filter($items, fn (ArrayItem $item) => $item->unpack && $item->value instanceof Variable && $item->value->name === $target->name) !== [];

        return ! $keepsTarget ? $value : new Array_(array_map(
            fn (ArrayItem $item) => $item->unpack ? $item : new ArrayItem($this->inEveryRound($item->value), $item->key, false, $item->getAttributes()),
            $items,
        ));
    }

    private function mentions(Expr $expr, ?Expr $variable): bool
    {
        return $variable instanceof Variable && ! isset($this->variables[$variable->name]) && (new NodeFinder)->findFirst(
            [$expr],
            fn (Node $node) => $node instanceof Variable && $node->name === $variable->name,
        ) !== null;
    }

    private function call(string $function, Expr ...$arguments): FuncCall
    {
        return new FuncCall(new Name($function), array_map(fn (Expr $argument) => new Arg($argument), $arguments));
    }
}
