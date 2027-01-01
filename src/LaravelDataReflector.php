<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Components;
use Dedoc\Scramble\Support\Generator\Types\ArrayType as OpenApiArrayType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\Type\ObjectType as ScrambleObjectType;
use ReflectionClass;
use ReflectionProperty;
use Spatie\LaravelData\Attributes\Computed;
use Spatie\LaravelData\Attributes\FromRouteParameter;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Attributes\InjectsPropertyValue;
use Spatie\LaravelData\Attributes\Validation\Confirmed;
use Spatie\LaravelData\Attributes\Validation\Date;
use Spatie\LaravelData\Attributes\Validation\DateFormat;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Optional;
use Spatie\LaravelData\Support\DataConfig;

/**
 * Inspects a spatie/laravel-data class and produces an OpenAPI ObjectType.
 *
 * Why: replicates the Pro extension's behavior — without depending on the paid
 * package — for both output (response) and input (request body) schemas.
 */
class LaravelDataReflector
{
    /**
     * Data classes whose input (request body) schema is being built, outermost
     * first. While it isn't empty, nested Data are inlined with their own
     * input projection instead of referencing their output component.
     *
     * @var array<int, string>
     */
    protected static array $inputStack = [];

    /**
     * Attribute put on object types met while building an input schema. It
     * marks them for inlining as input, and makes Scramble's TypeTransformer
     * skip its cache for them.
     */
    public const INPUT_ATTRIBUTE = 'scramble-extras:input';

    protected PropertyPhpDoc $phpDoc;

    protected PropertyTypeResolver $types;

    protected SchemaAttributeApplier $applier;

    protected PropertyDateFormat $dates;

    protected PropertyRules $rules;

    protected PropertyDefault $defaults;

    public function __construct(
        protected TypeTransformer $openApiTransformer,
        protected Components $components,
        /** @var list<string>|null the parameters of the route the input is for, null when unknown */
        protected ?array $routeParameters = null,
    ) {
        $this->phpDoc = new PropertyPhpDoc;
        $this->types = new PropertyTypeResolver($openApiTransformer, $this->phpDoc);
        $this->applier = new SchemaAttributeApplier;
        $this->dates = new PropertyDateFormat;
        $this->rules = new PropertyRules($openApiTransformer);
        $this->defaults = new PropertyDefault;
    }

    /**
     * Whether a nested Data type should be inlined with its input projection:
     * an input schema is being built, the type was met by that build (tagged
     * with INPUT_ATTRIBUTE - an untagged type may be another component being
     * built along the way, which must stay output), and the class isn't
     * already being built further up (a self-referencing Data would recurse
     * forever; it falls back to its output component).
     */
    public static function shouldInlineAsInput(ScrambleObjectType $type): bool
    {
        return self::$inputStack !== []
            && $type->getAttribute(self::INPUT_ATTRIBUTE) === true
            && ! in_array($type->name, self::$inputStack, true);
    }

    public static function isBuildingInput(): bool
    {
        return self::$inputStack !== [];
    }

    public function buildSchema(string $dataClass, bool $input = false): OpenApiObjectType
    {
        // Only output schemas are cached. They end up as reusable components,
        // which Scramble serializes as-is. Input schemas are inlined into the
        // request body, where Scramble re-assembles the object from its
        // `properties` - which a cached, array-backed schema doesn't have.
        // They are cheap to rebuild anyway.
        if ($input) {
            self::$inputStack[] = $dataClass;

            try {
                return $this->doBuildSchema($dataClass, true);
            } finally {
                array_pop(self::$inputStack);
            }
        }

        // An output component can be built from inside an input schema (a
        // self-referencing Data falls back to its component): its own nested
        // Data must reference output components, so suspend input mode.
        $suspendedInputStack = self::$inputStack;
        self::$inputStack = [];

        try {
            return (new CachedOutputSchemas($this->openApiTransformer))->remember($dataClass, fn () => [
                $this->doBuildSchema($dataClass, false),
                $this->types->referencedClasses,
            ]);
        } finally {
            self::$inputStack = $suspendedInputStack;
        }
    }

    protected function doBuildSchema(string $dataClass, bool $input): OpenApiObjectType
    {
        $this->types->referencedClasses = [];

        $object = new OpenApiObjectType;
        $nested = [];

        foreach ($this->describeProperties($dataClass, $input) as $info) {
            // #[MapInputName('address.city')] reads a nested value. Output
            // keys are written as they are.
            if ($input && str_contains($info['name'], '.')) {
                $nested[] = $info;
            } else {
                $this->addProperty($object, [$info['name']], $info['type'], $info['required']);
            }
        }

        foreach ($nested as $info) {
            $this->addProperty($object, explode('.', $info['name']), $info['type'], $info['required']);
        }

        return $object;
    }

    /**
     * @return list<array{name: string, type: OpenApiType, required: bool}>
     */
    protected function describeProperties(string $dataClass, bool $input): array
    {
        $names = $this->mappedNames($dataClass, $input);
        $wrapKeys = $input ? [] : $this->collectionWrapKeys($dataClass);
        $properties = [];
        $confirmations = [];

        foreach ((new ReflectionClass($dataClass))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() || ! $this->isDocumented($property, $input)) {
                continue;
            }

            $name = $names[$property->getName()] ?? $property->getName();

            if (! $input) {
                $properties[] = ['name' => $name, ...$this->describeOutput($property, $wrapKeys[$property->getName()] ?? null)];

                continue;
            }

            $properties[] = $info = ['name' => $name, ...$this->describeInput($property)];
            $confirmation = $this->confirmationOf($property, $info);

            if ($confirmation !== null && ! in_array($confirmation['name'], $names, true)) {
                $confirmations[] = $confirmation;
            }
        }

        return [...$properties, ...$confirmations];
    }

    /**
     * The field #[Confirmed] compares with. The Data object never sees it,
     * but without it the request is rejected.
     *
     * @param  array{name: string, type: OpenApiType, required: bool}  $info
     * @return array{name: string, type: OpenApiType, required: bool}|null
     */
    protected function confirmationOf(ReflectionProperty $property, array $info): ?array
    {
        $name = $this->rules->confirmationName($property, $this->rules->of($property), $info['name']);

        if ($name === null) {
            return null;
        }

        $type = clone $info['type'];
        $type->default = (new OpenApiStringType)->default;
        $type->setDescription("Must equal field {$info['name']}.");

        return ['name' => $name, 'type' => $type, 'required' => $info['required']];
    }

    /**
     * Hidden never appears in output. Computed never appears in input, and
     * neither does what laravel-data always fills itself.
     */
    protected function isDocumented(ReflectionProperty $property, bool $input): bool
    {
        if (! $input) {
            return ! $this->hasAttribute($property, Hidden::class);
        }

        // A property without a stored value (PHP 8.4 hooks) counts as computed.
        $isComputed = $this->hasAttribute($property, Computed::class)
            || (method_exists($property, 'isVirtual') && $property->isVirtual());

        return ! $isComputed && $this->injectionOf($property) !== true;
    }

    /**
     * @return array{type: OpenApiType, required: bool}
     */
    protected function describeOutput(ReflectionProperty $property, ?string $wrapKey): array
    {
        $type = $this->types->resolve($property);

        // How a date is validated says nothing about how it is written.
        $analysis = $this->applier->analyze($property, $type, except: PropertyDateFormat::isDate($type) ? [Date::class, DateFormat::class] : []);
        $this->dates->apply($property, $analysis, input: false);

        $type = $this->documented($property, $analysis);

        if ($wrapKey !== null && $type instanceof OpenApiArrayType) {
            $type = ResponseWrapping::wrap($wrapKey, $type->nullable(false))->nullable($this->types->isNullable($property));
        }

        return [
            'type' => $type,
            // laravel-data writes every property except Optional and Lazy ones
            // (null for a nullable one, the default for a defaulted one).
            // Validation attributes like #[Sometimes] only affect input.
            'required' => ! $this->types->accepts($property, Optional::class) && ! $this->types->accepts($property, Lazy::class),
        ];
    }

    /**
     * @return array{type: OpenApiType, required: bool}
     */
    protected function describeInput(ReflectionProperty $property): array
    {
        $type = $this->types->resolve($property);
        $isDate = PropertyDateFormat::isDate($type);
        $rules = $this->rules->of($property);

        // #[Date] accepts more than the cast does, which needs its own format.
        $analysis = $this->applier->analyze($property, $type, except: $isDate ? [Date::class] : []);
        $this->dates->apply($property, $analysis, input: true);

        if ($rules !== []) {
            $format = $analysis->type->format;
            $this->rules->apply($rules, $analysis);

            // Nor does the `date` rule know what the cast reads.
            if ($isDate) {
                $analysis->type->format($format);
            }
        }

        // `required` rejects null, whatever the property could hold.
        if ($this->rules->requires($property, $rules)) {
            $analysis->type->nullable(false);
        }

        $type = $this->documented($property, $analysis);
        $isInjected = $this->injectionOf($property) !== null;
        $required = ! $isInjected && $this->isRequired($property, $analysis);

        if (! $required && ! $isInjected) {
            $this->defaults->apply($property, $type);
        }

        return ['type' => $type, 'required' => $required];
    }

    protected function isRequired(ReflectionProperty $property, AttributeAnalysis $analysis): bool
    {
        // laravel-data doesn't validate a property that is left out and has a
        // default, not even a #[Required] one.
        return ! $this->defaults->exists($property)
            && ($analysis->forceRequired ?? (! $this->types->accepts($property, Optional::class) && ! $this->types->isNullable($property)));
    }

    /**
     * The analyzed type with the texts and values of the property's PHPDoc.
     */
    protected function documented(ReflectionProperty $property, AttributeAnalysis $analysis): OpenApiType
    {
        $this->applyDeprecation($property, $analysis);
        $this->applier->applyExamplesFromPhpDoc($property, $analysis->type);

        $description = trim(implode(' ', [$this->phpDoc->description($property), ...$analysis->notes]));
        if ($description !== '') {
            $analysis->type->setDescription($description);
        }

        return $analysis->type;
    }

    /**
     * Adds a property at a path of objects, creating those that are missing.
     * A required value makes every object above it required.
     *
     * @param  non-empty-list<string>  $path
     */
    protected function addProperty(OpenApiObjectType $object, array $path, OpenApiType $type, bool $required): void
    {
        $name = array_shift($path);

        if ($path === []) {
            $object->addProperty($name, $type);
        } else {
            $parent = $object->hasProperty($name) ? $object->getProperty($name) : new OpenApiObjectType;

            // Another property already says what is there.
            if (! $parent instanceof OpenApiObjectType) {
                return;
            }

            $object->addProperty($name, $parent);
            $this->addProperty($parent, $path, $type, $required);
        }

        if ($required && ! in_array($name, $object->required, true)) {
            $object->addRequired([$name]);
        }
    }

    protected function applyDeprecation(ReflectionProperty $property, AttributeAnalysis $analysis): void
    {
        $deprecation = $this->phpDoc->deprecation($property);

        if ($deprecation === null) {
            return;
        }

        // Older Scramble versions have no `deprecated` on a schema.
        if (method_exists($analysis->type, 'deprecated')) {
            $analysis->type->deprecated(true);
        }

        $analysis->addNote($deprecation === '' ? '' : "Deprecated: {$deprecation}");
    }

    protected function hasAttribute(ReflectionProperty $property, string $attributeClass): bool
    {
        return $property->getAttributes($attributeClass) !== [];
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
        if (count(self::$inputStack) !== 1) {
            return null;
        }

        foreach ($property->getAttributes() as $attribute) {
            // FromRouteParameter is older than the interface.
            if (! is_a($attribute->getName(), InjectsPropertyValue::class, true)
                && ! is_a($attribute->getName(), FromRouteParameter::class, true)) {
                continue;
            }

            $instance = $attribute->newInstance();

            // Shared by routes with and without the parameter (update and
            // store): without it, the value comes from the client.
            if ($instance instanceof FromRouteParameter && $this->routeParameters !== null
                && ! in_array($instance->routeParameter, $this->routeParameters, true)) {
                return null;
            }

            return $instance instanceof InjectsPropertyValue
                ? $instance->shouldBeReplacedWhenPresentInPayload()
                : $instance->replaceWhenPresentInBody;
        }

        return null;
    }

    /**
     * laravel-data wraps a collection of Data inside a response in
     * config('data.wrap'), like a top-level one.
     *
     * @return array<string, string> property name => wrap key
     */
    protected function collectionWrapKeys(string $dataClass): array
    {
        $wrapKey = ResponseWrapping::globalKey();
        $keys = [];

        if ($wrapKey !== null) {
            foreach (app(DataConfig::class)->getDataClass($dataClass)->properties as $property) {
                if ($property->type->kind->isDataCollectable()) {
                    $keys[$property->name] = $wrapKey;
                }
            }
        }

        return $keys;
    }

    /**
     * The names spatie/laravel-data itself reads (input) or writes (output)
     * for each property, taken from its own metadata so every mapping source
     * is honoured: MapName(input, output), MapInputName, MapOutputName on the
     * property or the class, and config('data.name_mapping_strategy').
     *
     * @return array<string, string> property name => mapped name
     */
    protected function mappedNames(string $dataClass, bool $input): array
    {
        $names = [];

        foreach (app(DataConfig::class)->getDataClass($dataClass)->properties as $property) {
            $mapped = $input ? $property->inputMappedName : $property->outputMappedName;
            $names[$property->name] = $mapped ?? $property->name;
        }

        return $names;
    }
}
