<?php

namespace PawelJadanowski\ScrambleExtras;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeVisitor;

/**
 * Walks a method that returns a query builder list, and collects what its
 * return statements return with the variables each of them can refer to.
 */
class ReturnedValuesVisitor extends LocalValuesVisitor
{
    /** @var list<array{0: Expr, 1: Node, 2: array<string, mixed>}> */
    public array $returned = [];

    /**
     * @param  array<string, array{0: Expr, 1: array<string, mixed>}>  $arguments  parameter => what the caller passed
     */
    public function __construct(protected array $arguments)
    {
        parent::__construct(null);
    }

    public function beforeTraverse(array $nodes)
    {
        parent::beforeTraverse($nodes);
        $this->variables = $this->arguments;

        return null;
    }

    public function enterNode(Node $node)
    {
        // Their return statements and variables are their own.
        if ($node instanceof FunctionLike || $node instanceof ClassLike) {
            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        $this->trackVariables($node);

        if ($node instanceof Return_ && $node->expr !== null) {
            $this->returned[] = [$node->expr, $node->expr, $this->variables];
        }

        return null;
    }
}
