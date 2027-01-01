<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;

/**
 * How a returned Data differs from its class: the properties picked with
 * ->only() and ->except(), and the values added with ->additional().
 */
class ResponseShape
{
    /**
     * Attribute on an inferred type holding its shape.
     */
    private const ATTRIBUTE = 'scramble-extras:shape';

    /**
     * A null expression is one the code doesn't tell.
     *
     * @var list<array{method: 'only'|'except', expression: ?string, conditional: bool}>
     */
    public array $partials = [];

    /** @var array<string, Type> */
    public array $additional = [];

    /**
     * Whether the values added to the Data are documented elsewhere.
     */
    private bool $isBare = false;

    public static function of(Type $type): self
    {
        return $type->getAttribute(self::ATTRIBUTE) ?? new self;
    }

    public function isEmpty(): bool
    {
        return $this->partials === [] && $this->additional === [] && ! $this->isBare;
    }

    /**
     * @template T of ObjectType
     *
     * @param  T  $type
     * @return T
     */
    public function on(ObjectType $type): ObjectType
    {
        $type = clone $type;
        $type->setAttribute(self::ATTRIBUTE, $this);
        DistinctTypes::mark($type);

        return $type;
    }

    /**
     * @param  'only'|'except'  $method
     */
    public function withPartial(string $method, ?string $expression, bool $conditional = false): self
    {
        $shape = clone $this;
        $shape->partials[] = ['method' => $method, 'expression' => $expression, 'conditional' => $conditional];

        return $shape;
    }

    /**
     * @param  array<string, Type>  $additional
     */
    public function withAdditional(array $additional): self
    {
        $shape = clone $this;
        $shape->additional = [...$this->additional, ...$additional];

        return $shape;
    }

    /**
     * The shape of what is inside a wrap key: added values are next to it.
     */
    public function withoutAdditional(string $dataClass): self
    {
        $shape = clone $this;
        $shape->additional = [];
        $shape->isBare = AdditionalValues::of($dataClass) !== [];

        return $shape;
    }

    /**
     * Everything added to a Data of this class.
     *
     * @return array<string, Type>
     */
    public function valuesAddedTo(string $dataClass): array
    {
        return $this->isBare ? [] : [...AdditionalValues::of($dataClass), ...$this->additional];
    }

    public function hides(string $property): bool
    {
        $only = $this->partialsOf('only', conditional: false);

        return $this->match($property, $this->partialsOf('except', conditional: false)) !== []
            || ($only !== [] && $this->match($property, [...$only, ...$this->partialsOf('only', conditional: true)], nested: true, unknown: true) === []);
    }

    /**
     * Whether a property that isn't hidden is there in every response.
     */
    public function guarantees(string $property): bool
    {
        if ($this->match($property, $this->partialsOf('except', conditional: true), unknown: true) !== []) {
            return false;
        }

        $only = $this->partialsOf('only', conditional: false);
        $maybe = $this->partialsOf('only', conditional: true);

        return $only === []
            ? count($this->match($property, $maybe, nested: true)) === count($maybe)
            : $this->match($property, $only, nested: true) !== [];
    }

    /**
     * What `only('artist.name')` means for the Data in `artist`.
     */
    public function nested(string $property): self
    {
        $shape = new self;

        foreach ($this->partials as $partial) {
            [$names, $rest] = $this->parse((string) $partial['expression']);

            if ($rest !== null && in_array($property, $names, true)) {
                $shape = $shape->withPartial($partial['method'], $rest, $partial['conditional']);
            }
        }

        return $shape;
    }

    /**
     * Those of a method that always apply, or those that may: with a condition,
     * or unknown. only('*') leaves everything.
     *
     * @return list<array{method: 'only'|'except', expression: ?string, conditional: bool}>
     */
    private function partialsOf(string $method, bool $conditional): array
    {
        return array_values(array_filter($this->partials, fn (array $partial) => $partial['method'] === $method
            && ($partial['conditional'] || $partial['expression'] === null) === $conditional
            && ! ($method === 'only' && $partial['expression'] === '*')));
    }

    /**
     * The partials that name a property.
     *
     * @param  list<array{method: 'only'|'except', expression: ?string, conditional: bool}>  $partials
     * @param  bool  $nested  whether naming something inside it counts
     * @param  bool  $unknown  whether one that may name anything counts
     * @return list<array{method: 'only'|'except', expression: ?string, conditional: bool}>
     */
    private function match(string $property, array $partials, bool $nested = false, bool $unknown = false): array
    {
        return array_values(array_filter($partials, function (array $partial) use ($property, $nested, $unknown) {
            if ($partial['expression'] === null) {
                return $unknown;
            }

            [$names, $rest] = $this->parse($partial['expression']);

            return ($rest === null || $nested) && ($names === ['*'] || in_array($property, $names, true));
        }));
    }

    /**
     * `artist.name` => what is named first, and the rest. `{name,artist}`
     * names several.
     *
     * @return array{0: list<string>, 1: ?string}
     */
    private function parse(string $expression): array
    {
        if (str_starts_with($expression, '{')) {
            return [array_map('trim', explode(',', trim($expression, '{}'))), null];
        }

        $parts = explode('.', $expression, 2);

        return [[$parts[0]], $parts[1] ?? null];
    }
}
