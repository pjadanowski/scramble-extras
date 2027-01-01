<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\TypeTransformer;
use ReflectionProperty;
use Spatie\LaravelData\Attributes\Validation\Confirmed;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\Rule;

/**
 * The plain Laravel rules a property has in #[Rule(...)], and what follows from
 * them for the request.
 */
class PropertyRules
{
    public function __construct(protected TypeTransformer $openApiTransformer) {}

    /**
     * The plain Laravel rules of #[Rule('min:3|max:9')], one by one.
     *
     * @return list<mixed>
     */
    public function of(ReflectionProperty $property): array
    {
        $rules = [];
        foreach ($property->getAttributes(Rule::class) as $attribute) {
            array_push($rules, ...$attribute->newInstance()->get());
        }

        return DataRulesSchemaMerger::normalizeRules($rules);
    }

    /**
     * Documents them like those of rules().
     *
     * @param  list<mixed>  $rules
     */
    public function apply(array $rules, AttributeAnalysis $analysis): void
    {
        $description = $analysis->type->description;
        $merged = (new DataRulesSchemaMerger($this->openApiTransformer))->mergeRules($analysis->type, $rules, $analysis->isFile);

        $analysis->type = $merged['type'];
        if ($merged['type']->description !== $description) {
            $analysis->addNote($merged['type']->description);
        }
        $analysis->forceRequired ??= $merged['required'];
    }

    /**
     * @param  list<mixed>  $rules
     */
    public function requires(ReflectionProperty $property, array $rules): bool
    {
        return $property->getAttributes(Required::class) !== [] || in_array('required', $rules, true);
    }

    /**
     * @param  list<mixed>  $rules
     */
    public function confirmationName(ReflectionProperty $property, array $rules, string $name): ?string
    {
        foreach ($rules as $rule) {
            if (is_string($rule) && str_starts_with($rule, 'confirmed:')) {
                return substr($rule, strlen('confirmed:'));
            }
        }

        return $property->getAttributes(Confirmed::class) !== [] || in_array('confirmed', $rules, true)
            ? "{$name}_confirmation"
            : null;
    }
}
