<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Types\ArrayType as OpenApiArrayType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\Type\FunctionLikeType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Spatie\LaravelData\Support\DataConfig;

/**
 * Builds the schema of a Data returned in another shape than that of its class
 * (see ResponseShape). It belongs to one response, so it isn't a component.
 */
class ShapedSchemas
{
    public function __construct(protected TypeTransformer $openApiTransformer) {}

    public function build(string $dataClass, ResponseShape $shape): OpenApiObjectType
    {
        $object = new OpenApiObjectType;
        $definitions = app(DataConfig::class)->getDataClass($dataClass)->properties;

        foreach ((new OutputProperties($this->openApiTransformer))->describe($dataClass) as $info) {
            $property = $info['property'];

            if ($shape->hides($property)) {
                continue;
            }

            $object->addProperty($info['name'], $this->shaped($info['type'], $definitions->get($property)?->type->dataClass, $shape->nested($property)));

            if ($info['required'] && $shape->guarantees($property)) {
                $object->addRequired([$info['name']]);
            }
        }

        return $this->addAdditional($object, $shape);
    }

    /**
     * laravel-data adds them next to the properties, or next to the wrap key.
     */
    public function addAdditional(OpenApiObjectType $object, ResponseShape $shape): OpenApiObjectType
    {
        foreach ($shape->additional as $name => $value) {
            $object->addProperty($name, $this->openApiTransformer->transform($value instanceof FunctionLikeType ? $value->getReturnType() : $value));

            if (! in_array($name, $object->required, true)) {
                $object->addRequired([$name]);
            }
        }

        return $object;
    }

    /**
     * Gives the Data in a property its own shape.
     */
    protected function shaped(OpenApiType $type, ?string $dataClass, ResponseShape $shape): OpenApiType
    {
        if ($dataClass === null || $shape->isEmpty()) {
            return $type;
        }

        if ($type instanceof Reference) {
            return $this->openApiTransformer->transform($shape->on(new ObjectType($dataClass)))->nullable($type->nullable);
        }

        if ($type instanceof OpenApiArrayType && $type->items instanceof OpenApiType) {
            $type->setItems($this->shaped($type->items, $dataClass, $shape));
        }

        if ($type instanceof AnyOf) {
            $type->setItems(array_map(fn (OpenApiType $item) => $this->shaped($item, $dataClass, $shape), $type->items));
        }

        return $type;
    }
}
