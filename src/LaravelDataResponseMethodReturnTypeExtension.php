<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Infer\Extensions\Event\MethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\MethodReturnTypeExtension;
use Dedoc\Scramble\Support\Type\ArrayItemType_;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\KeyedArrayType;
use Dedoc\Scramble\Support\Type\Literal\LiteralIntegerType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Illuminate\Http\JsonResponse;
use Spatie\LaravelData\Contracts\BaseData;
use Spatie\LaravelData\Contracts\BaseDataCollectable;
use Spatie\LaravelData\DataCollection;

/**
 * $data->toResponse($request) returns a JsonResponse carrying the
 * transformed Data or collection. Typing it as JsonResponse<static, 200>
 * lets Scramble document the body with the regular Data/collection schema
 * (and keeps a later ->setStatusCode() working) instead of a bare string.
 * ->wrap() and ->withoutWrapping() are remembered on the type.
 *
 * Ported from HishamM1/scramble-extras.
 */
class LaravelDataResponseMethodReturnTypeExtension implements MethodReturnTypeExtension
{
    public function shouldHandle(ObjectType $type): bool
    {
        return $type->isInstanceOf(BaseData::class) || $type->isInstanceOf(BaseDataCollectable::class);
    }

    public function getMethodReturnType(MethodCallEvent $event): ?Type
    {
        return match ($event->name) {
            'toResponse' => $this->jsonResponse($event->getInstance()),
            'wrap' => $this->wrapped($event->getInstance(), $event->getArg('key', 0)),
            'withoutWrapping' => $this->withWrapKey($event->getInstance(), false),
            default => null,
        };
    }

    protected function jsonResponse(ObjectType $instance): Generic
    {
        $status = new LiteralIntegerType(200);
        $status->setAttribute(LaravelDataResponseStatusExtension::STATUS_OF_ATTRIBUTE, $instance->name);

        // Paginated collections put the wrap key in their own envelope.
        $wrapKey = $instance->isInstanceOf(BaseData::class) || $instance->isInstanceOf(DataCollection::class)
            ? ResponseWrapping::keyFor($instance)
            : null;

        $instance = clone $instance;
        $instance->setAttribute(LaravelDataPartialsParametersExtension::RESPONDED_ATTRIBUTE, true);

        return new Generic(JsonResponse::class, [
            $wrapKey === null ? $instance : new KeyedArrayType([new ArrayItemType_($wrapKey, $instance)]),
            $status,
            new KeyedArrayType,
        ]);
    }

    protected function wrapped(ObjectType $instance, Type $key): ObjectType
    {
        return $key instanceof LiteralStringType ? $this->withWrapKey($instance, $key->value) : $instance;
    }

    protected function withWrapKey(ObjectType $instance, string|false $key): ObjectType
    {
        $instance = clone $instance;
        $instance->setAttribute(ResponseWrapping::ATTRIBUTE, $key);

        return $instance;
    }
}
