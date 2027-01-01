<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ArrayType as OpenApiArrayType;
use Dedoc\Scramble\Support\Generator\Types\MixedType as OpenApiMixedType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Generator\Types\UnknownType as OpenApiUnknownType;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\OperationExtensions\ParameterExtractor\FormRequestParametersExtractor;
use Dedoc\Scramble\Support\OperationExtensions\RulesExtractor\DeepParametersMerger;
use Dedoc\Scramble\Support\OperationExtensions\RulesExtractor\RulesToParameters;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Support\Arr;
use Spatie\LaravelData\Attributes\Validation\StringValidationAttribute;
use Throwable;

/**
 * Folds the constraints of a Data class's rules() into its input schema.
 *
 * The rules are evaluated and mapped by Scramble's own form request
 * machinery, so every rule Scramble understands is covered. The Data schema
 * stays the source of truth for the shape (names, types, nullability); rules
 * only fill in constraints the property doesn't have yet (length, range,
 * enum, pattern, format, ...) and mark properties they require. Rule keys
 * that aren't properties are ignored, since they never reach the Data object,
 * except for the field `confirmed` compares with.
 */
class DataRulesSchemaMerger
{
    /**
     * Constraint fields copied from a rule schema when the property has none.
     */
    private const CONSTRAINTS = [
        'format', 'pattern', 'enum', 'min', 'max', 'minItems', 'maxItems',
        'contentMediaType', 'description',
    ];

    /**
     * What a property without a type keeps when the rules give it one.
     */
    private const KEPT = ['description', 'enum', 'default', 'example', 'examples', 'deprecated'];

    public function __construct(protected TypeTransformer $openApiTransformer) {}

    public function merge(OpenApiObjectType $schema, string $dataClass, RouteInfo $routeInfo): void
    {
        $rules = $this->rulesSchema($dataClass, $routeInfo);

        if ($rules !== null) {
            $this->mergeObject($schema, $rules);
        }
    }

    /**
     * Folds plain Laravel rules into the schema of one property. `required`
     * is null when the rules don't decide it.
     *
     * @param  list<mixed>  $rules  see normalizeRules()
     * @return array{type: OpenApiType, required: bool|null}
     */
    public function mergeRules(OpenApiType $type, array $rules, bool $isFile = false): array
    {
        // What laravel-data infers from the property's type: `min` is a
        // length on a string and a value on a number.
        $typeRule = $isFile ? 'file' : match ($type->type) {
            'integer', 'string', 'array', 'boolean' => $type->type,
            'number' => 'numeric',
            default => null,
        };

        try {
            $parameters = (new RulesToParameters(
                ['value' => $typeRule === null ? $rules : [$typeRule, ...$rules]],
                [],
                $this->openApiTransformer,
                'body',
            ))->mergeDotNotatedKeys(false)->handle();
        } catch (Throwable) {
            // A rule that can't be read outside a request.
            $parameters = [];
        }

        $schema = ($parameters[0] ?? null)?->schema;

        return [
            'type' => $schema instanceof Schema ? $this->mergeType($type, $schema->type) : $type,
            'required' => match (true) {
                in_array('sometimes', $rules, true) => false,
                in_array('required', $rules, true) => true,
                default => null,
            },
        ];
    }

    /**
     * Rules given as strings (`min:3|max:9`), lists or attributes, as a list
     * of single rules.
     *
     * @param  array<mixed>  $rules
     * @return list<mixed>
     */
    public static function normalizeRules(array $rules): array
    {
        $normalized = [];

        foreach (Arr::flatten($rules) as $rule) {
            if ($rule instanceof StringValidationAttribute) { // #[Rule(new Min(3))]
                $rule = (string) $rule;
            }

            // Like laravel-data: a regex may contain the separator itself.
            array_push($normalized, ...(is_string($rule) && ! str_contains($rule, 'regex:') ? explode('|', $rule) : [$rule]));
        }

        return $normalized;
    }

    protected function rulesSchema(string $dataClass, RouteInfo $routeInfo): ?OpenApiObjectType
    {
        if (! method_exists($dataClass, 'rules')) {
            return null;
        }

        try {
            $result = app()
                ->make(FormRequestParametersExtractor::class, ['openApiTransformer' => $this->openApiTransformer])
                ->extractFormRequestParameters($dataClass, $routeInfo);
        } catch (Throwable) {
            // rules() that can't run outside a request: document without them.
            return null;
        }

        $object = new OpenApiObjectType;

        foreach ((new DeepParametersMerger(collect($result->parameters)))->handle() as $parameter) {
            if (! $parameter->schema instanceof Schema) {
                continue;
            }

            $object->addProperty($parameter->name, $parameter->schema->type);

            if ($parameter->required) {
                $object->addRequired([$parameter->name]);
            }
        }

        return $object;
    }

    protected function mergeObject(OpenApiObjectType $target, OpenApiObjectType $rules): void
    {
        foreach ($rules->properties as $name => $ruleType) {
            $property = $target->hasProperty($name) ? $target->getProperty($name) : null;

            if ($property === null) {
                // The `confirmed` rule needs this field in the request.
                if (str_ends_with($name, '_confirmation') && $target->hasProperty(substr($name, 0, -strlen('_confirmation')))) {
                    $confirmed = substr($name, 0, -strlen('_confirmation'));
                    $target->addProperty($name, $ruleType->setDescription("Must equal field {$confirmed}."));
                    if (in_array($confirmed, [...$target->required, ...$rules->required], true)) {
                        $target->addRequired([$name]);
                    }
                }

                continue;
            }

            $target->addProperty($name, $this->mergeType($property, $ruleType));

            if (in_array($name, $rules->required, true)) {
                $target->addRequired([$name]);
            }
        }

        $target->setRequired(array_values(array_unique($target->required)));
    }

    protected function mergeType(OpenApiType $target, OpenApiType $rules): OpenApiType
    {
        // The rules know more than `mixed` does.
        if ($target instanceof OpenApiUnknownType || $target instanceof OpenApiMixedType) {
            foreach (self::KEPT as $field) {
                if (property_exists($target, $field) && ! $this->isEmpty($target->{$field})) {
                    $rules->{$field} = $target->{$field};
                }
            }

            return $rules->nullable($target->nullable || $rules->nullable);
        }

        if (! $this->sameKind($target, $rules)) {
            return $target;
        }

        if ($target instanceof OpenApiObjectType && $rules instanceof OpenApiObjectType) {
            $this->mergeObject($target, $rules);
        }

        if ($target instanceof OpenApiArrayType && $rules instanceof OpenApiArrayType
            && $target->items instanceof OpenApiType && $rules->items instanceof OpenApiType) {
            $target->setItems($this->mergeType($target->items, $rules->items));
        }

        foreach (self::CONSTRAINTS as $field) {
            if (property_exists($target, $field) && property_exists($rules, $field)
                && $this->isEmpty($target->{$field}) && ! $this->isEmpty($rules->{$field})
                && ! ($field === 'format' && str_contains($target->description, DateFormats::NOTE))) {
                $target->{$field} = $rules->{$field};
            }
        }

        return $target;
    }

    protected function sameKind(OpenApiType $target, OpenApiType $rules): bool
    {
        return $target->type === $rules->type
            || ($target->type === 'integer' && $rules->type === 'number');
    }

    protected function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }
}
