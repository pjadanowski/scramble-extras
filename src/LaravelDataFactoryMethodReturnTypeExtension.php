<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Infer\Extensions\Event\MethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\MethodReturnTypeExtension;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Spatie\LaravelData\Support\Creation\CreationContextFactory;

/**
 * `UserData::factory()->withoutValidation()->from(...)` returns a UserData,
 * and `->collect(...)` what UserData::collect() does. The Data class is kept
 * on the factory's type by LaravelDataReturnTypeExtension.
 */
class LaravelDataFactoryMethodReturnTypeExtension implements MethodReturnTypeExtension
{
    public function shouldHandle(ObjectType $type): bool
    {
        return $type->isInstanceOf(CreationContextFactory::class);
    }

    public function getMethodReturnType(MethodCallEvent $event): ?Type
    {
        $factory = $event->getInstance();
        $data = $factory instanceof Generic ? ($factory->templateTypes[0] ?? null) : null;

        if (! $data instanceof ObjectType) {
            return null;
        }

        return match ($event->name) {
            'from', 'collect' => LaravelDataReturnTypeExtension::resolveReturnType(
                $data->name,
                $event->name,
                $event->getArg('into', 1),
                $event->getArg('items', 0),
            ),
            'get' => null,
            default => $factory, // the rest configures the factory
        };
    }
}
