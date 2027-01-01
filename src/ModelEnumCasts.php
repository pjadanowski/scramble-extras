<?php

namespace PawelJadanowski\ScrambleExtras;

use Illuminate\Database\Eloquent\Model;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * The columns of a model that are cast to a backed enum, in `$casts` or casts().
 */
class ModelEnumCasts
{
    /**
     * @return array<string, array<int, scalar>> column => the values of its enum
     */
    public static function of(?string $modelClass): array
    {
        $values = [];

        foreach (self::casts($modelClass) as $column => $cast) {
            if (is_string($cast) && is_a($cast, \BackedEnum::class, true)) {
                $values[$column] = array_column($cast::cases(), 'value');
            }
        }

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private static function casts(?string $modelClass): array
    {
        if ($modelClass === null || ! is_subclass_of($modelClass, Model::class)) {
            return [];
        }

        try {
            $model = (new ReflectionClass($modelClass))->newInstanceWithoutConstructor();

            // casts() is merged into $casts by the model's constructor, which
            // isn't run here.
            return array_merge($model->getCasts(), (array) (new ReflectionMethod($model, 'casts'))->invoke($model));
        } catch (Throwable) {
            return [];
        }
    }
}
