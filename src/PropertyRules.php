<?php

namespace PawelJadanowski\ScrambleExtras;

use ReflectionAttribute;
use ReflectionProperty;
use Spatie\LaravelData\Attributes\Validation\Confirmed;
use Spatie\LaravelData\Attributes\Validation\Present;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\Rule;
use Spatie\LaravelData\Attributes\WithoutValidation;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\Validation\RequiringRule;

/**
 * Which rules laravel-data validates a property with, and what follows from
 * them for the request.
 */
class PropertyRules
{
    /**
     * @param  bool  $fromAttributes  whether the property's validation attributes count
     * @param  list<mixed>  $plain  the plain Laravel rules of #[Rule('min:3|max:9')], one by one
     * @param  bool  $mustBeSent  whether leaving it out is an error even with a default
     * @param  list<mixed>  $fromClass  its rules in rules()
     */
    private function __construct(
        private ReflectionProperty $property,
        public readonly bool $fromAttributes,
        public readonly array $plain,
        public readonly bool $mustBeSent,
        private array $fromClass,
    ) {}

    public static function of(ReflectionProperty $property, DataClassRules $classRules, string $name): self
    {
        $fromAttributes = ! $classRules->replaceAttributesOf($name) && $property->getAttributes(WithoutValidation::class) === [];
        $plain = [];

        foreach ($fromAttributes ? $property->getAttributes(Rule::class) : [] as $attribute) {
            array_push($plain, ...$attribute->newInstance()->get());
        }

        return new self($property, $fromAttributes, DataRulesSchemaMerger::normalizeRules($plain), $classRules->require($name), $classRules->for($name));
    }

    /**
     * Whether `required` applies, which rejects null whatever the property
     * could hold.
     */
    public function rejectNull(): bool
    {
        return $this->mustBeSent || in_array('required', $this->plain, true) || $this->has(Required::class);
    }

    /**
     * Whether an empty list counts as missing. It does for `required`, which
     * laravel-data adds itself, except to a collection of Data.
     */
    public function rejectEmptyList(): bool
    {
        return $this->rejectNull() || (
            $this->fromAttributes
            && ! $this->has(RequiringRule::class)
            && ! $this->has(Present::class)
            && ! $this->holdsData()
        );
    }

    protected function holdsData(): bool
    {
        $definition = app(DataConfig::class)->getDataClass($this->property->class)->properties->get($this->property->getName());

        return $definition?->type->kind->isDataCollectable() ?? false;
    }

    /**
     * The field the property has to be repeated in.
     */
    public function confirmationName(string $name): ?string
    {
        $rules = [...$this->plain, ...$this->fromClass];

        foreach ($rules as $rule) {
            if (is_string($rule) && str_starts_with($rule, 'confirmed:')) {
                return substr($rule, strlen('confirmed:'));
            }
        }

        return in_array('confirmed', $rules, true) || $this->has(Confirmed::class) ? "{$name}_confirmation" : null;
    }

    /**
     * @param  class-string  $attribute  or a parent or interface of it
     */
    public function has(string $attribute): bool
    {
        return $this->fromAttributes && $this->property->getAttributes($attribute, ReflectionAttribute::IS_INSTANCEOF) !== [];
    }
}
