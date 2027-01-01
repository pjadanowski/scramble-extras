<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Types\ArrayType as OpenApiArrayType;
use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use ReflectionProperty;
use Spatie\LaravelData\Attributes\Computed;
use Spatie\LaravelData\Attributes\FromRouteParameter;
use Spatie\LaravelData\Attributes\InjectsPropertyValue;
use Spatie\LaravelData\Attributes\Validation\Date;
use Spatie\LaravelData\Attributes\Validation\DateFormat;
use Spatie\LaravelData\Optional;
use Spatie\LaravelData\Support\DataProperty;
use Spatie\LaravelData\Support\Validation\ValidationRule;

/**
 * The properties of a Data class as a client has to send them in a request.
 */
class InputProperties extends DataProperties
{
    protected PropertyDefault $defaults;

    public function __construct(protected TypeTransformer $openApiTransformer)
    {
        parent::__construct($openApiTransformer);

        $this->defaults = new PropertyDefault;
    }

    public function describe(string $dataClass): array
    {
        $classRules = DataClassRules::of($dataClass);
        $properties = $this->documentedProperties($dataClass);
        $described = [];
        $confirmations = [];

        foreach ($properties as $name => $property) {
            $name = (string) $name;
            $rules = PropertyRules::of($property, $classRules, $name);
            $described[] = $info = ['name' => $name, ...$this->describeProperty($property, $rules)];

            $confirmation = $rules->confirmationName($name);
            if ($confirmation !== null && ! isset($properties[$confirmation])) {
                $confirmations[] = $this->confirmation($confirmation, $info);
            }
        }

        return [...$described, ...$confirmations];
    }

    /**
     * Computed never appears in input, and neither does what laravel-data
     * always fills itself.
     */
    protected function isDocumented(ReflectionProperty $property): bool
    {
        // A property without a stored value (PHP 8.4 hooks) counts as computed.
        $isComputed = $this->hasAttribute($property, Computed::class)
            || (method_exists($property, 'isVirtual') && $property->isVirtual());

        return ! $isComputed && $this->injectionOf($property) !== true;
    }

    protected function mappedName(DataProperty $property): ?string
    {
        return $property->inputMappedName;
    }

    /**
     * @return array{type: OpenApiType, required: bool}
     */
    protected function describeProperty(ReflectionProperty $property, PropertyRules $rules): array
    {
        $analysis = $this->analyze($property, $rules);

        if ($rules->rejectNull()) {
            $analysis->type->nullable(false);
        }

        $type = $this->documented($property, $analysis);
        $isInjected = $this->injectionOf($property) !== null;
        $required = ! $isInjected && $this->isRequired($property, $analysis, $rules);

        if (! $required && ! $isInjected) {
            $this->defaults->apply($property, $type);
        }

        if ($required && $type instanceof OpenApiArrayType && $type->minItems === null && $rules->rejectEmptyList()) {
            $type->setMin(1);
        }

        return ['type' => $type, 'required' => $required];
    }

    protected function analyze(ReflectionProperty $property, PropertyRules $rules): AttributeAnalysis
    {
        $type = $this->types->resolve($property);
        $isDate = PropertyDateFormat::isDate($type);

        $analysis = $this->applier->analyze($property, $type, except: match (true) {
            ! $rules->fromAttributes => [ValidationRule::class],
            // It accepts more than the cast does, which needs its own format.
            $isDate => [Date::class],
            default => [],
        });

        // #[DateFormat] already said it.
        if (! $rules->has(DateFormat::class)) {
            $this->dates->apply($property, $analysis, input: true);
        }

        if ($rules->plain !== []) {
            $format = $analysis->type->format;
            $this->applyPlainRules($rules->plain, $analysis);

            // The `date` rule doesn't know what the cast reads either.
            if ($isDate) {
                $analysis->type->format($format);
            }
        }

        return $analysis;
    }

    /**
     * Documents them like those of rules().
     *
     * @param  list<mixed>  $rules
     */
    protected function applyPlainRules(array $rules, AttributeAnalysis $analysis): void
    {
        $description = $analysis->type->description;
        $merged = (new DataRulesSchemaMerger($this->openApiTransformer))->mergeRules($analysis->type, $rules, $analysis->isFile);

        $analysis->type = $merged['type'];
        if ($merged['type']->description !== $description) {
            $analysis->addNote($merged['type']->description);
        }
        $analysis->forceRequired ??= $merged['required'];
    }

    protected function isRequired(ReflectionProperty $property, AttributeAnalysis $analysis, PropertyRules $rules): bool
    {
        // laravel-data doesn't validate a property that is left out and has a
        // default, not even a #[Required] one. Only rules() are always checked.
        return $rules->mustBeSent || (
            ! $this->defaults->exists($property)
            && ($analysis->forceRequired ?? (! $this->types->accepts($property, Optional::class) && ! $this->types->isNullable($property)))
        );
    }

    /**
     * The field #[Confirmed] compares with. The Data object never sees it,
     * but without it the request is rejected.
     *
     * @param  array{name: string, type: OpenApiType, required: bool}  $confirmed
     * @return array{name: string, type: OpenApiType, required: bool}
     */
    protected function confirmation(string $name, array $confirmed): array
    {
        $type = clone $confirmed['type'];
        $type->default = (new OpenApiStringType)->default;
        $type->setDescription("Must equal field {$confirmed['name']}.");

        return ['name' => $name, 'type' => $type, 'required' => $confirmed['required']];
    }

    /**
     * Whether laravel-data fills the property itself (#[FromRouteParameter],
     * #[FromAuthenticatedUser], ...): true when that replaces whatever the
     * client sends, false when a sent value wins, null when it doesn't.
     *
     * Only for the Data the request is turned into: the payload is validated
     * before nested Data are created, so there the client has to send it.
     */
    protected function injectionOf(ReflectionProperty $property): ?bool
    {
        if (! InputBuild::isOutermost()) {
            return null;
        }

        foreach ($property->getAttributes() as $attribute) {
            // FromRouteParameter is older than the interface.
            if (! is_a($attribute->getName(), InjectsPropertyValue::class, true)
                && ! is_a($attribute->getName(), FromRouteParameter::class, true)) {
                continue;
            }

            $instance = $attribute->newInstance();
            $route = InputBuild::route()?->route;

            // Shared by routes with and without the parameter (update and
            // store): without it, the value comes from the client.
            if ($instance instanceof FromRouteParameter && $route !== null
                && ! in_array($instance->routeParameter, $route->parameterNames(), true)) {
                return null;
            }

            return $instance instanceof InjectsPropertyValue
                ? $instance->shouldBeReplacedWhenPresentInPayload()
                : $instance->replaceWhenPresentInBody;
        }

        return null;
    }
}
