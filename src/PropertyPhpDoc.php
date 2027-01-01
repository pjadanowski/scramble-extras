<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\PhpDoc\PhpDocTypeWalker;
use Dedoc\Scramble\PhpDoc\ResolveFqnPhpDocTypeVisitor;
use Dedoc\Scramble\Support\PhpDoc;
use PHPStan\PhpDocParser\Ast\PhpDoc\ParamTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocTextNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PropertyTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\VarTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use ReflectionClass;
use ReflectionProperty;

/**
 * What the PHPDoc of a Data property says about it, whether it is written on
 * the property, for a promoted one in the constructor's `@param`, or in a
 * `@property` of the class - the places laravel-data reads too.
 */
class PropertyPhpDoc
{
    /** @var array<string, PhpDocNode> */
    private array $parsed = [];

    /**
     * The property's PHPDoc type. Parsed with a real PHPDoc parser (generics
     * with spaces, multi-line array shapes), with class names resolved
     * against the file of the class that declares the property.
     */
    public function type(ReflectionProperty $property): ?TypeNode
    {
        return ($this->tags($property)[0] ?? null)?->type;
    }

    /**
     * The property's own text, else what follows its type in a tag.
     */
    public function description(ReflectionProperty $property): string
    {
        $doc = (string) $property->getDocComment();

        $descriptions = [
            $doc === '' ? '' : $this->leadingText($this->parse($doc, $property->getDeclaringClass())),
            ...array_map(
                fn (VarTagValueNode|ParamTagValueNode|PropertyTagValueNode $tag) => $tag->description,
                $this->tags($property),
            ),
        ];

        foreach ($descriptions as $description) {
            $description = $this->singleLine($description);
            if ($description !== '') {
                return $description;
            }
        }

        return '';
    }

    /**
     * The tags that describe the property, the closest one first.
     *
     * @return list<VarTagValueNode|ParamTagValueNode|PropertyTagValueNode>
     */
    private function tags(ReflectionProperty $property): array
    {
        $class = $property->getDeclaringClass();
        $name = '$'.$property->getName();
        $tags = [];

        if ($doc = $property->getDocComment()) {
            array_push($tags, ...array_values($this->parse($doc, $class)->getVarTagValues()));
        }

        if ($property->isPromoted() && ($doc = $class->getConstructor()?->getDocComment())) {
            foreach ($this->parse($doc, $class)->getParamTagValues() as $tag) {
                if ($tag->parameterName === $name) {
                    $tags[] = $tag;
                }
            }
        }

        if ($doc = $class->getDocComment()) {
            foreach ($this->parse($doc, $class)->getPropertyTagValues() as $tag) {
                if ($tag->propertyName === $name) {
                    $tags[] = $tag;
                }
            }
        }

        return $tags;
    }

    /**
     * The comments of a class and its constructor describe many properties, so
     * each comment is parsed once.
     *
     * @param  ReflectionClass<object>  $class  the class it is written in
     */
    private function parse(string $doc, ReflectionClass $class): PhpDocNode
    {
        $key = $class->getName().$doc;

        if (isset($this->parsed[$key])) {
            return $this->parsed[$key];
        }

        $nameResolver = ClassMembers::nameResolver($class->getName());
        $node = PhpDoc::parse($doc, $nameResolver);

        if ($nameResolver !== null) {
            // Older Scramble versions don't resolve names in this tag.
            foreach ($node->getPropertyTagValues() as $tag) {
                PhpDocTypeWalker::traverse($tag->type, [new ResolveFqnPhpDocTypeVisitor($nameResolver)]);
            }
        }

        return $this->parsed[$key] = $node;
    }

    private function singleLine(string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', $text) ?? '');
    }

    private function leadingText(PhpDocNode $doc): string
    {
        // Only the free text before the tags: a multi-line tag (an array
        // shape, a long @example) continues on lines that don't start with `@`.
        $text = [];
        foreach ($doc->children as $child) {
            if (! $child instanceof PhpDocTextNode) {
                break;
            }
            $text[] = trim((string) $child);
        }

        return implode(' ', $text);
    }

    /**
     * The text of the property's `@deprecated` tag (empty when it has none),
     * or null when the property isn't deprecated.
     */
    public function deprecation(ReflectionProperty $property): ?string
    {
        $doc = (string) $property->getDocComment();
        $tag = $doc === '' ? null : (array_values($this->parse($doc, $property->getDeclaringClass())->getDeprecatedTagValues())[0] ?? null);

        return $tag === null ? null : $this->singleLine($tag->description);
    }
}
