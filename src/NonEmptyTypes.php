<?php

namespace PawelJadanowski\ScrambleExtras;

use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;

/**
 * `non-empty-string`, `non-empty-list<int>` and the like in PHPDoc.
 */
class NonEmptyTypes
{
    private const STRINGS = ['non-falsy-string', 'truthy-string'];

    /**
     * Whether every value of the type but null is one that cannot be empty.
     */
    public static function includes(TypeNode $type): bool
    {
        return match (true) {
            $type instanceof IdentifierTypeNode => str_starts_with($type->name, 'non-empty-') || in_array($type->name, self::STRINGS, true),
            $type instanceof GenericTypeNode, $type instanceof NullableTypeNode => self::includes($type->type),
            $type instanceof UnionTypeNode => array_filter(
                $type->types,
                fn (TypeNode $member) => ! self::includes($member) && ! ($member instanceof IdentifierTypeNode && $member->name === 'null'),
            ) === [],
            default => false,
        };
    }

    /**
     * The same type without saying so: Scramble doesn't know the lists, and
     * older versions not the strings either.
     */
    public static function plain(TypeNode $type): TypeNode
    {
        // Older Scramble versions don't read `?type` in PHPDoc.
        $type = $type instanceof NullableTypeNode && self::includes($type)
            ? new UnionTypeNode([$type->type, new IdentifierTypeNode('null')])
            : clone $type;

        if ($type instanceof IdentifierTypeNode) {
            $type->name = match (true) {
                ! self::includes($type) => $type->name,
                str_ends_with($type->name, 'string') => 'string',
                default => substr($type->name, strlen('non-empty-')),
            };
        }

        if ($type instanceof GenericTypeNode) {
            $type->type = self::plain($type->type);
        }

        if ($type instanceof UnionTypeNode) {
            $type->types = array_map(self::plain(...), $type->types);
        }

        return $type;
    }
}
