<?php

namespace PawelJadanowski\ScrambleExtras;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * What a variable can hold after an `if`, as one expression: the entries its
 * branches leave in it (see QueryBuilderUsageVisitor::mergeVariables()).
 */
class AlternativeValues extends Expr
{
    /**
     * @param  list<array{0: Expr, 1: Node, 2: array<string, mixed>}>  $items
     */
    public function __construct(public array $items)
    {
        parent::__construct();
    }

    public function getSubNodeNames(): array
    {
        return [];
    }

    public function getType(): string
    {
        return 'Expr_AlternativeValues';
    }
}
