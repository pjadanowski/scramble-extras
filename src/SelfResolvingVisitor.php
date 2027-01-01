<?php

namespace PawelJadanowski\ScrambleExtras;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\NodeVisitorAbstract;

/**
 * Writes `self` and `static` out, so that code of one class can be read while
 * another one is walked.
 */
class SelfResolvingVisitor extends NodeVisitorAbstract
{
    public function __construct(private string $class) {}

    public function enterNode(Node $node)
    {
        return $node instanceof Name && in_array($node->toLowerString(), ['self', 'static'], true)
            ? new FullyQualified($this->class)
            : null;
    }
}
