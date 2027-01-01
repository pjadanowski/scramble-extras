<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Generator\TypeTransformer;

/**
 * Inspects a spatie/laravel-data class and produces an OpenAPI ObjectType.
 *
 * Why: replicates the Pro extension's behavior — without depending on the paid
 * package — for both output (response) and input (request body) schemas.
 */
class LaravelDataReflector
{
    public function __construct(protected TypeTransformer $openApiTransformer) {}

    public function buildSchema(string $dataClass, bool $input = false): OpenApiObjectType
    {
        return $input
            ? InputBuild::of($dataClass, fn () => $this->inputSchema($dataClass))
            : InputBuild::suspended(fn () => $this->outputSchema($dataClass));
    }

    /**
     * Only output schemas are cached. They end up as reusable components,
     * which Scramble serializes as-is. Input schemas are inlined into the
     * request body, where Scramble re-assembles the object from its
     * `properties` - which a cached, array-backed schema doesn't have.
     * They are cheap to rebuild anyway.
     */
    protected function outputSchema(string $dataClass): OpenApiObjectType
    {
        return (new CachedOutputSchemas($this->openApiTransformer))->remember($dataClass, function () use ($dataClass) {
            $properties = new OutputProperties($this->openApiTransformer);
            $object = new OpenApiObjectType;

            foreach ($properties->describe($dataClass) as $info) {
                $this->addProperty($object, [$info['name']], $info['type'], $info['required']);
            }

            foreach (AdditionalValues::of($dataClass) as $name => $value) {
                $this->addProperty($object, [$name], $properties->schemas->transform($value), required: true);
            }

            return [$object, $properties->schemas->referencedClasses];
        });
    }

    protected function inputSchema(string $dataClass): OpenApiObjectType
    {
        $object = new OpenApiObjectType;
        $nested = [];

        foreach ((new InputProperties($this->openApiTransformer))->describe($dataClass) as $info) {
            // #[MapInputName('address.city')] reads a nested value. Output
            // keys are written as they are.
            if (str_contains($info['name'], '.')) {
                $nested[] = $info;
            } else {
                $this->addProperty($object, [$info['name']], $info['type'], $info['required']);
            }
        }

        foreach ($nested as $info) {
            $this->addProperty($object, explode('.', $info['name']), $info['type'], $info['required']);
        }

        if (($route = InputBuild::route()) !== null) {
            (new DataRulesSchemaMerger($this->openApiTransformer))->merge($object, $dataClass, $route);
        }

        return $object;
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
}
