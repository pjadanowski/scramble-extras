<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Infer;
use Dedoc\Scramble\Support\Type\FunctionLikeType;
use Dedoc\Scramble\Support\Type\KeyedArrayType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use ReflectionClass;
use ReflectionMethod;
use Spatie\LaravelData\Concerns\AppendableData;
use Throwable;

/**
 * The values laravel-data adds to a response: those of a class's with()
 * method, and those given to ->additional().
 */
class AdditionalValues
{
    /**
     * What the with() method of a class returns.
     *
     * @return array<string, Type>
     */
    public static function of(string $class): array
    {
        if (! method_exists($class, 'with')
            || (new ReflectionMethod($class, 'with'))->getFileName() === (new ReflectionClass(AppendableData::class))->getFileName()) {
            return [];
        }

        try {
            app(Infer::class)->analyzeClass($class);

            return self::in((new ObjectType($class))->getMethodReturnType('with'));
        } catch (Throwable) {
            // Code Scramble can't read: document the rest.
            return [];
        }
    }

    /**
     * The values of an array by name. laravel-data calls the closures in it.
     *
     * @return array<string, Type>
     */
    public static function in(Type $array): array
    {
        $values = [];

        foreach ($array instanceof KeyedArrayType ? $array->items : [] as $item) {
            if (is_string($item->key)) {
                $values[$item->key] = $item->value instanceof FunctionLikeType ? $item->value->getReturnType() : $item->value;
            }
        }

        return $values;
    }
}
