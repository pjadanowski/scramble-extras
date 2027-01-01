<?php

namespace PawelJadanowski\ScrambleExtras;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Return_;

/**
 * The variables around an `if` or `switch` that is being walked: as they were
 * before it, and as each of its branches leaves them.
 *
 * @phpstan-type Variables array<string, array{0: Expr, 1: array<string, mixed>}>
 */
class Branches
{
    /** @var list<Variables> */
    private array $outcomes = [];

    /**
     * What a `case` without a `break` passes on to the next one.
     *
     * @var Variables|null
     */
    public ?array $fallThrough = null;

    /**
     * @param  Variables  $before
     * @param  array<Stmt>|null  $first  the first branch of an `if`, which has no node of its own, until it ends
     */
    public function __construct(public readonly array $before, private ?array $first = null) {}

    /**
     * @param  Variables  $variables
     */
    public function endFirst(array $variables): void
    {
        if ($this->first !== null) {
            $this->end($this->first, $variables);
            $this->first = null;
        }
    }

    /**
     * Keeps the variables of a branch, unless it leaves the method.
     *
     * @param  array<Stmt>  $stmts
     * @param  Variables  $variables
     */
    public function end(array $stmts, array $variables): void
    {
        if (! $this->leavesMethod($stmts)) {
            $this->outcomes[] = $variables;
        }
    }

    /**
     * @param  array<Stmt>  $stmts
     * @param  Variables  $variables
     */
    public function endCase(array $stmts, array $variables): void
    {
        $breaks = end($stmts) instanceof Break_;
        $this->fallThrough = $breaks || $this->leavesMethod($stmts) ? null : $variables;

        if ($breaks) {
            $this->outcomes[] = $variables;
        }
    }

    /**
     * @return list<Variables>
     */
    public function outcomes(): array
    {
        return $this->fallThrough === null ? $this->outcomes : [...$this->outcomes, $this->fallThrough];
    }

    /**
     * @param  array<Stmt>  $stmts
     */
    private function leavesMethod(array $stmts): bool
    {
        $last = end($stmts);

        return $last instanceof Return_ || ($last instanceof Expression && $last->expr instanceof Throw_);
    }
}
