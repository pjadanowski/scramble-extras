<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\PhpDoc\PhpDocTypeHelper;
use Dedoc\Scramble\Support\Generator\Components;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Types\ArrayType as OpenApiArrayType;
use Dedoc\Scramble\Support\Generator\Types\BooleanType as OpenApiBooleanType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType as OpenApiIntegerType;
use Dedoc\Scramble\Support\Generator\Types\NumberType as OpenApiNumberType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Generator\Types\UnknownType as OpenApiUnknownType;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\Type\ArrayItemType_;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\BooleanType;
use Dedoc\Scramble\Support\Type\FloatType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\KeyedArrayType;
use Dedoc\Scramble\Support\Type\NullType;
use Dedoc\Scramble\Support\Type\ObjectType as ScrambleObjectType;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\Type as ScrambleType;
use Dedoc\Scramble\Support\Type\Union;
use Illuminate\Support\Arr;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use Spatie\LaravelData\Attributes\Computed;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\FromRouteParameter;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Attributes\InjectsPropertyValue;
use Spatie\LaravelData\Attributes\Validation\Date;
use Spatie\LaravelData\Attributes\Validation\DateFormat;
use Spatie\LaravelData\Attributes\Validation\Rule;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithCastAndTransformer;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Casts\DateTimeInterfaceCast;
use Spatie\LaravelData\Optional;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Transformers\DateTimeInterfaceTransformer;

/**
 * Inspects a spatie/laravel-data class and produces an OpenAPI ObjectType.
 *
 * Why: replicates the Pro extension's behavior — without depending on the paid
 * package — for both output (response) and input (request body) schemas.
 */
class LaravelDataReflector
{
    /**
     * Classes handed to the transformer while building the current schema;
     * the cache dependencies of that schema.
     *
     * @var array<int, string>
     */
    protected array $referencedClasses = [];

    protected PropertyPhpDoc $phpDoc;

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

    public function __construct(
        protected TypeTransformer $openApiTransformer,
        protected Components $components,
        /** @var list<string>|null the parameters of the route the input is for, null when unknown */
        protected ?array $routeParameters = null,
    ) {
        $this->phpDoc = new PropertyPhpDoc;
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
            return $this->buildOutputSchema($dataClass);
        } finally {
            self::$inputStack = $suspendedInputStack;
        }
    }

    protected function buildOutputSchema(string $dataClass): OpenApiObjectType
    {
        $cache = $this->cache();

        if ($cache === null) {
            return $this->doBuildSchema($dataClass, false);
        }

        $key = $dataClass.'.out';
        $fingerprint = $this->fingerprint($dataClass);
        $entry = $cache->get($key);

        if (
            $entry !== null
            && ($entry['fingerprint'] ?? null) === $fingerprint
            && $this->depsStillResolve($entry['deps'] ?? [])
        ) {
            return new CachedSchemaType($entry['array']);
        }

        $schema = $this->doBuildSchema($dataClass, false);

        $cache->put($key, [
            'fingerprint' => $fingerprint,
            'deps' => $this->extractDeps(),
            'array' => $schema->toArray(),
        ]);

        return $schema;
    }

    protected function doBuildSchema(string $dataClass, bool $input): OpenApiObjectType
    {
        $this->referencedClasses = [];

        $reflection = new ReflectionClass($dataClass);
        $object = new OpenApiObjectType;
        $required = [];
        $nested = [];

        $mappedNames = $this->mappedNames($dataClass, $input);
        $wrapKeys = $input ? [] : $this->collectionWrapKeys($dataClass);

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $info = $this->describeProperty(
                $property,
                $input,
                $mappedNames[$property->getName()] ?? $property->getName(),
                $wrapKeys[$property->getName()] ?? null,
            );
            if ($info === null) {
                continue;
            }

            // #[MapInputName('address.city')] reads a nested value. Output
            // keys are written as they are.
            if ($input && str_contains($info['name'], '.')) {
                $nested[] = $info;

                continue;
            }

            $object->addProperty($info['name'], $info['type']);

            if ($info['required']) {
                $required[] = $info['name'];
            }
        }

        $object->setRequired($required);

        foreach ($nested as $info) {
            $this->addNestedProperty($object, explode('.', $info['name']), $info['type'], $info['required']);
        }

        return $object;
    }

    /**
     * Adds a property at a path of objects, creating those that are missing.
     * A required value makes every object above it required.
     *
     * @param  non-empty-list<string>  $path
     */
    protected function addNestedProperty(OpenApiObjectType $object, array $path, OpenApiType $type, bool $required): void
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
            $this->addNestedProperty($parent, $path, $type, $required);
        }

        if ($required && ! in_array($name, $object->required, true)) {
            $object->addRequired([$name]);
        }
    }

    protected function cache(): ?SchemaCache
    {
        if (! app()->bound(SchemaCache::class)) {
            return null;
        }

        if (! config('scramble-extras.cache.enabled', true)) {
            return null;
        }

        return app(SchemaCache::class);
    }

    /**
     * Identifies the exact source a schema was built from: the Data class's
     * own file, its parent classes and traits (inherited properties), and
     * every class named in a class/property attribute (`#[Enum(X::class)]`
     * inlines enum values, `#[MapName(SomeMapper::class)]` decides names).
     * Any of those files changing - in either direction, so a deploy that
     * restores an older mtime counts too - invalidates the entry, as does a
     * change of config('data.name_mapping_strategy'), config('data.date_format')
     * or config('data.wrap').
     */
    protected function fingerprint(string $class): string
    {
        $files = [];

        try {
            $reflection = new ReflectionClass($class);
        } catch (\ReflectionException) {
            return '';
        }

        $related = [];
        for ($r = $reflection; $r !== false; $r = $r->getParentClass()) {
            $related[] = $r;
            foreach ($this->traitsOf($r) as $trait) {
                $related[] = $trait;
            }
        }

        $attributes = $reflection->getAttributes();
        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            array_push($attributes, ...$property->getAttributes());
        }
        foreach ($attributes as $attribute) {
            foreach (Arr::flatten($attribute->getArguments()) as $argument) {
                if ($argument instanceof \UnitEnum) { // #[In(Status::Active)]
                    $argument = $argument::class;
                }
                if (is_string($argument) && (class_exists($argument) || enum_exists($argument))) {
                    $related[] = new ReflectionClass($argument);
                }
            }
        }

        foreach ($related as $r) {
            $file = $r->getFileName();
            if ($file !== false && is_file($file)) {
                $files[$file] = filemtime($file);
            }
        }

        ksort($files);

        return md5(serialize([$files, config('data.name_mapping_strategy'), config('data.date_format'), config('data.wrap')]));
    }

    /**
     * @return array<int, ReflectionClass<object>>
     */
    protected function traitsOf(ReflectionClass $class): array
    {
        $traits = [];
        foreach ($class->getTraits() as $trait) {
            $traits[] = $trait;
            array_push($traits, ...$this->traitsOf($trait));
        }

        return $traits;
    }

    /**
     * A cached schema holds `$ref` names resolved in an earlier run. Scramble
     * picks component names in registration order (a short class name goes
     * to whichever class claims it first, others get their FQCN), so the same
     * class can get a different name in this run. Re-register every
     * dependency and only serve the entry when each still has the name the
     * cached `$ref` points to.
     *
     * @param  array<string, string>  $deps  component name => class
     */
    protected function depsStillResolve(array $deps): bool
    {
        foreach ($deps as $name => $class) {
            if (! is_string($class) || (! class_exists($class) && ! enum_exists($class))) {
                return false;
            }

            $reference = $this->openApiTransformer->transform(new ScrambleObjectType($class));

            if (! $reference instanceof Reference || $reference->getUniqueName() !== $name) {
                return false;
            }
        }

        return true;
    }

    /**
     * Maps every class handed to the transformer while building the schema
     * to the component name it is registered under in this run.
     *
     * @return array<string, string> component name => class
     */
    protected function extractDeps(): array
    {
        $deps = [];

        foreach (array_unique($this->referencedClasses) as $class) {
            $reference = $this->openApiTransformer->transform(new ScrambleObjectType($class));

            if ($reference instanceof Reference && $reference->referenceType === 'schemas') {
                $deps[$reference->getUniqueName()] = $class;
            }
        }

        return $deps;
    }

    /**
     * Scramble's TypeTransformer caches results by type name, so the input
     * schema of a nested Data and its output reference would be served for
     * each other. While building an input schema, every object type is
     * tagged with an attribute, which makes the transformer skip its cache.
     */
    protected function bypassTransformCacheForInput(ScrambleType $type): ScrambleType
    {
        if (self::$inputStack !== []) {
            foreach ($this->objectTypesIn($type) as $objectType) {
                $objectType->setAttribute(self::INPUT_ATTRIBUTE, true);
            }
        }

        return $type;
    }

    /**
     * Records the classes inside a type (`array<int, FooData>`,
     * `Collection<int, StatusEnum>`, ...) as cache dependencies.
     */
    protected function collectClasses(ScrambleType $type): void
    {
        foreach ($this->objectTypesIn($type) as $objectType) {
            if (class_exists($objectType->name) || enum_exists($objectType->name)) {
                $this->referencedClasses[] = $objectType->name;
            }
        }
    }

    /**
     * Every object type in $type: itself, and those inside generics, arrays,
     * array shapes and unions.
     *
     * @return iterable<ScrambleObjectType>
     */
    protected function objectTypesIn(ScrambleType $type): iterable
    {
        if ($type instanceof ScrambleObjectType) {
            yield $type;
        }

        $inner = match (true) {
            $type instanceof Generic => $type->templateTypes,
            $type instanceof ArrayType => [$type->value],
            $type instanceof Union => $type->types,
            $type instanceof KeyedArrayType => array_map(fn (ArrayItemType_ $item) => $item->value, $type->items),
            default => [],
        };

        foreach ($inner as $innerType) {
            yield from $this->objectTypesIn($innerType);
        }
    }

    /**
     * @return array{name: string, type: OpenApiType, required: bool}|null
     */
    protected function describeProperty(ReflectionProperty $property, bool $input, string $name, ?string $wrapKey = null): ?array
    {
        $isHidden = $this->hasAttribute($property, Hidden::class);
        // A property without a stored value (PHP 8.4 hooks) counts as computed.
        $isComputed = $this->hasAttribute($property, Computed::class)
            || (method_exists($property, 'isVirtual') && $property->isVirtual());

        // Hidden never appears in output. Computed never appears in input.
        if (! $input && $isHidden) {
            return null;
        }
        if ($input && $isComputed) {
            return null;
        }

        $injection = $input ? $this->injectionOf($property) : null;
        if ($injection === true) {
            return null;
        }

        $reflectionType = $property->getType();
        $unionTypes = $reflectionType instanceof ReflectionUnionType
            ? $reflectionType->getTypes()
            : ($reflectionType ? [$reflectionType] : []);

        $isOptional = false;
        $isLazy = false;
        $effectiveTypes = [];

        foreach ($unionTypes as $t) {
            if (! $t instanceof ReflectionNamedType) {
                continue;
            }

            $typeName = $t->getName();
            if (is_a($typeName, Optional::class, true)) {
                $isOptional = true;
                continue;
            }
            if (is_a($typeName, Lazy::class, true)) {
                $isLazy = true;
                continue;
            }
            $effectiveTypes[] = $t;
        }

        $isNullable = $reflectionType !== null && $reflectionType->allowsNull();

        $collectionOf = $this->extractDataCollectionOf($property);
        if ($collectionOf !== null) {
            $openApiType = (new OpenApiArrayType)->setItems(
                $this->resolveClassType($collectionOf),
            );
        } else {
            $openApiType = $this->resolveType($effectiveTypes, $this->phpDoc->type($property));
        }

        if ($isNullable) {
            $openApiType->nullable(true);
        }

        $applier = new SchemaAttributeApplier;
        // How a date is validated says nothing about how it is written. When
        // it is read, #[Date] accepts more than the cast does, which needs
        // its own format.
        $isDate = $openApiType instanceof OpenApiStringType && $openApiType->format === 'date-time';
        $analysis = $applier->analyze($property, $openApiType, except: match (true) {
            ! $isDate => [],
            $input => [Date::class],
            default => [Date::class, DateFormat::class],
        });
        $openApiType = $analysis->type;
        $this->applyDateTransformFormat($property, $analysis, $applier, $input);
        if ($input) {
            $this->applyRuleAttributes($property, $analysis);
            $openApiType = $analysis->type;
        }
        $this->applyDeprecation($property, $analysis);
        $applier->applyExamplesFromPhpDoc($property, $openApiType);

        $description = $this->buildDescription(
            base: $this->phpDoc->description($property),
            notes: $analysis->notes,
        );
        if ($description !== '') {
            $openApiType->setDescription($description);
        }

        if ($wrapKey !== null && $openApiType instanceof OpenApiArrayType) {
            $openApiType = ResponseWrapping::wrap($wrapKey, $openApiType->nullable(false))->nullable($isNullable);
        }

        if (! $input) {
            // laravel-data writes every property except Optional and Lazy ones
            // (null for a nullable one, the default for a defaulted one).
            // Validation attributes like #[Sometimes] only affect input.
            $required = ! $isOptional && ! $isLazy;
        } elseif ($injection === false) {
            $required = false;
        } elseif ($analysis->forceRequired !== null) {
            $required = $analysis->forceRequired;
        } else {
            $required = ! $isOptional
                && ! $isNullable
                && ! $this->promotedHasDefault($property);
        }

        if ($input && ! $required && $injection === null) {
            $this->applyDefaultValue($property, $openApiType);
        }

        return [
            'name' => $name,
            'type' => $openApiType,
            'required' => $required,
        ];
    }

    /**
     * laravel-data writes dates with DateTimeInterfaceTransformer and reads
     * them with DateTimeInterfaceCast, in the format given to
     * #[WithTransformer] / #[WithCast] or else config('data.date_format').
     * Output uses one format (the first); input accepts any of them. Only
     * applies to properties Scramble typed as date-time (DateTimeInterface)
     * and not to custom transformers/casts, whose output we can't know. On
     * input, a #[DateFormat] validation attribute already said it.
     */
    protected function applyDateTransformFormat(
        ReflectionProperty $property,
        AttributeAnalysis $analysis,
        SchemaAttributeApplier $applier,
        bool $input,
    ): void {
        $type = $analysis->type;

        if (! $type instanceof OpenApiStringType || $type->format !== 'date-time') {
            return;
        }

        if ($input && $this->hasAttribute($property, DateFormat::class)) {
            return;
        }

        [$attribute, $expected] = $input
            ? [WithCast::class, DateTimeInterfaceCast::class]
            : [WithTransformer::class, DateTimeInterfaceTransformer::class];

        // Always a custom class: laravel-data has none that does both.
        if ($this->hasAttribute($property, WithCastAndTransformer::class)) {
            return;
        }

        $formats = null;

        foreach ($property->getAttributes($attribute) as $reflectionAttribute) {
            $arguments = $reflectionAttribute->getArguments();
            $class = $arguments[0] ?? $arguments['castClass'] ?? $arguments['transformerClass'] ?? null;

            if (! is_string($class) || ! is_a($class, $expected, true)) {
                return;
            }

            $formats = $arguments['format'] ?? $arguments[1] ?? null;
        }

        $formats = Arr::wrap($formats ?? config('data.date_format'));

        if (! $input) {
            $formats = array_slice(array_values($formats), 0, 1);
        }

        $note = $applier->describeDateFormats($type, $formats);

        if ($note !== null) {
            $analysis->addNote($note);
        }
    }

    /**
     * #[Rule('min:3|max:9')] holds plain Laravel rules, which are documented
     * like those of rules().
     */
    protected function applyRuleAttributes(ReflectionProperty $property, AttributeAnalysis $analysis): void
    {
        $rules = [];
        foreach ($property->getAttributes(Rule::class) as $attribute) {
            array_push($rules, ...$attribute->newInstance()->get());
        }

        if ($rules === []) {
            return;
        }

        $description = $analysis->type->description;
        $merged = (new DataRulesSchemaMerger($this->openApiTransformer))->mergeRules($analysis->type, $rules, $analysis->isFile);

        $analysis->type = $merged['type'];
        if ($merged['type']->description !== $description) {
            $analysis->addNote($merged['type']->description);
        }
        $analysis->forceRequired ??= $merged['required'];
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

    /**
     * @param  string[]  $notes
     */
    protected function buildDescription(string $base, array $notes): string
    {
        return trim(implode(' ', [$base, ...$notes]));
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

    protected function extractDataCollectionOf(ReflectionProperty $property): ?string
    {
        $attrs = $property->getAttributes(DataCollectionOf::class);
        if ($attrs === []) {
            return null;
        }

        $args = $attrs[0]->getArguments();
        $class = $args[0] ?? ($args['class'] ?? null);

        return is_string($class) && class_exists($class) ? $class : null;
    }

    /**
     * What the property is when the client leaves it out. A `@default` tag
     * says it better; null says nothing `nullable` doesn't.
     */
    protected function applyDefaultValue(ReflectionProperty $property, OpenApiType $type): void
    {
        if (PhpDocTags::first((string) $property->getDocComment(), 'default') !== null) {
            return;
        }

        $definition = app(DataConfig::class)->getDataClass($property->class)->properties->get($property->getName());
        $default = $definition?->hasDefaultValue ? $this->jsonValue($definition->defaultValue) : null;

        // An empty PHP array would be a JSON list, not an object.
        if ($default === null || ($default === [] && $type instanceof OpenApiObjectType)) {
            return;
        }

        $type->default($default);
    }

    /**
     * A default as the client would send it, or null when it has no such
     * form (`new Carbon`, a Data object).
     */
    protected function jsonValue(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if (is_array($value)) {
            $items = array_map($this->jsonValue(...), $value);

            return in_array(null, $items, true) ? null : $items;
        }

        return is_scalar($value) ? $value : null;
    }

    protected function promotedHasDefault(ReflectionProperty $property): bool
    {
        if (! $property->isPromoted()) {
            return $property->hasDefaultValue();
        }

        $constructor = $property->getDeclaringClass()->getConstructor();
        if (! $constructor) {
            return false;
        }

        foreach ($constructor->getParameters() as $param) {
            if ($param->getName() === $property->getName()) {
                return $param->isDefaultValueAvailable() || $param->isOptional();
            }
        }

        return false;
    }

    /**
     * @param  ReflectionNamedType[]  $types
     */
    protected function resolveType(array $types, ?TypeNode $docType): OpenApiType
    {
        if ($docType !== null) {
            $resolved = $this->resolveDocType($docType);
            if (! $resolved instanceof OpenApiUnknownType) {
                return $resolved;
            }
        }

        if (count($types) === 0) {
            return new OpenApiUnknownType;
        }

        if (count($types) > 1) {
            return $this->resolveUnionType($types);
        }

        $name = $types[0]->getName();

        return match ($name) {
            'int' => new OpenApiIntegerType,
            'string' => new OpenApiStringType,
            'bool', 'true', 'false' => new OpenApiBooleanType,
            'float' => new OpenApiNumberType,
            'array' => new OpenApiArrayType,
            'mixed' => new OpenApiUnknownType,
            default => $this->resolveClassType($name),
        };
    }

    /**
     * A native union (`int|string`, `int|FooData|null`) documents every
     * member, null included.
     *
     * @param  ReflectionNamedType[]  $types
     */
    protected function resolveUnionType(array $types): OpenApiType
    {
        $members = [];

        foreach ($types as $type) {
            $member = match ($type->getName()) {
                'int' => new IntegerType,
                'string' => new StringType,
                'bool', 'true', 'false' => new BooleanType,
                'float' => new FloatType,
                'array' => new ArrayType,
                // Kept as a member: Scramble's anyOf ignores nullable().
                'null' => new NullType,
                'mixed' => null,
                default => class_exists($type->getName()) || enum_exists($type->getName())
                    ? new ScrambleObjectType($type->getName())
                    : null,
            };

            if ($member !== null) {
                $members[] = $member;
            }
        }

        if ($members === []) {
            return new OpenApiUnknownType;
        }

        $union = count($members) === 1 ? $members[0] : new Union($members);

        $this->collectClasses($union);

        return $this->openApiTransformer->transform($this->bypassTransformCacheForInput($union));
    }

    protected function resolveDocType(TypeNode $docType): OpenApiType
    {
        $scrambleType = $this->withoutMarkers(PhpDocTypeHelper::toType($docType));
        if ($scrambleType === null) {
            return new OpenApiUnknownType;
        }

        $this->collectClasses($scrambleType);

        return $this->openApiTransformer->transform($this->bypassTransformCacheForInput($scrambleType));
    }

    /**
     * Lazy and Optional in `Lazy|Collection<int, SongData>` say when the
     * value is there, not what it is. Null when nothing else is left.
     */
    protected function withoutMarkers(ScrambleType $type): ?ScrambleType
    {
        $members = $type instanceof Union ? $type->types : [$type];

        $values = array_values(array_filter($members, fn (ScrambleType $member) => ! $member instanceof ScrambleObjectType
            || (! is_a($member->name, Lazy::class, true) && ! is_a($member->name, Optional::class, true))));

        return match (true) {
            count($values) === count($members) => $type,
            $values === [] => null,
            count($values) === 1 => $values[0],
            default => new Union($values),
        };
    }

    protected function resolveClassType(string $className): OpenApiType
    {
        if (! class_exists($className) && ! enum_exists($className)) {
            return new OpenApiUnknownType;
        }

        $this->referencedClasses[] = $className;

        return $this->openApiTransformer->transform(
            $this->bypassTransformCacheForInput(new ScrambleObjectType($className)),
        );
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
