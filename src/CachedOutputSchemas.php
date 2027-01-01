<?php

namespace PawelJadanowski\ScrambleExtras;

use Closure;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\Type\ObjectType as ScrambleObjectType;
use Illuminate\Support\Arr;
use ReflectionClass;
use ReflectionProperty;

/**
 * Keeps the output schemas of Data classes in the SchemaCache, and decides when
 * a cached one can still be used.
 */
class CachedOutputSchemas
{
    public function __construct(protected TypeTransformer $openApiTransformer) {}

    /**
     * The cached schema of a Data class, or the one $build makes now.
     *
     * @param  Closure(): array{0: OpenApiObjectType, 1: list<string>}  $build  the schema and the classes it refers to
     */
    public function remember(string $dataClass, Closure $build): OpenApiObjectType
    {
        $cache = $this->cache();

        if ($cache === null) {
            return $build()[0];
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

        [$schema, $classes] = $build();

        $cache->put($key, [
            'fingerprint' => $fingerprint,
            'deps' => $this->componentNames($classes),
            'array' => $schema->toArray(),
        ]);

        return $schema;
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
        if (! class_exists($class)) {
            return '';
        }

        $files = [];
        foreach ($this->sourcesOf(new ReflectionClass($class)) as $source) {
            $file = $source->getFileName();
            if ($file !== false && is_file($file)) {
                $files[$file] = filemtime($file);
            }
        }

        ksort($files);

        return md5(serialize([$files, config('data.name_mapping_strategy'), config('data.date_format'), config('data.wrap')]));
    }

    /**
     * @param  ReflectionClass<object>  $class
     * @return iterable<ReflectionClass<object>>
     */
    protected function sourcesOf(ReflectionClass $class): iterable
    {
        for ($r = $class; $r !== false; $r = $r->getParentClass()) {
            yield $r;
            yield from $this->traitsOf($r);
        }

        $attributes = $class->getAttributes();
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            array_push($attributes, ...$property->getAttributes());
        }

        foreach ($attributes as $attribute) {
            foreach (Arr::flatten($attribute->getArguments()) as $argument) {
                if ($argument instanceof \UnitEnum) { // #[In(Status::Active)]
                    $argument = $argument::class;
                }
                if (is_string($argument) && (class_exists($argument) || enum_exists($argument))) {
                    yield new ReflectionClass($argument);
                }
            }
        }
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
     * @param  list<string>  $classes
     * @return array<string, string> component name => class
     */
    protected function componentNames(array $classes): array
    {
        $deps = [];

        foreach (array_unique($classes) as $class) {
            $reference = $this->openApiTransformer->transform(new ScrambleObjectType($class));

            if ($reference instanceof Reference && $reference->referenceType === 'schemas') {
                $deps[$reference->getUniqueName()] = $class;
            }
        }

        return $deps;
    }
}
