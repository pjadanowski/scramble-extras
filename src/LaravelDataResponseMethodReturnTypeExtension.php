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
use ReflectionClass;
use ReflectionMethod;
use Spatie\LaravelData\Concerns\TransformableData;
use Spatie\LaravelData\Contracts\BaseData;
use Spatie\LaravelData\Contracts\BaseDataCollectable;
use Spatie\LaravelData\DataCollection;

/**
 * $data->toResponse($request) returns a JsonResponse carrying the
 * transformed Data or collection. Typing it as JsonResponse<static, 200>
 * lets Scramble document the body with the regular Data/collection schema
 * (and keeps a later ->setStatusCode() working) instead of a bare string.
 * ->wrap() and ->withoutWrapping() are remembered on the type, and so is
 * ->toArray(), which turns Data into a plain array of the same shape.
 *
 * Ported from HishamM1/scramble-extras.
 */
class LaravelDataResponseMethodReturnTypeExtension implements MethodReturnTypeExtension
{
    /**
     * Attribute on the type of Data turned into an array. Laravel answers with
     * it as it is: with 200, and without reading `?include=`.
     */
    public const ARRAY_ATTRIBUTE = 'scramble-extras:array';

    public function shouldHandle(ObjectType $type): bool
    {
        return $type->isInstanceOf(BaseData::class) || $type->isInstanceOf(BaseDataCollectable::class);
    }

    public function getMethodReturnType(MethodCallEvent $event): ?Type
    {
        return match ($event->name) {
            'toResponse' => $this->jsonResponse($event->getInstance()),
            'wrap' => $this->wrapped($event->getInstance(), $event->getArg('key', 0)),
            'toArray', 'jsonSerialize' => $this->asArray($event->getInstance(), $event->name),
            'withoutWrapping' => $this->withWrapKey($event->getInstance(), false),
            default => null,
        };
    }

    protected function jsonResponse(ObjectType $instance): Generic
    {
        $status = new LiteralIntegerType(200);
        $status->setAttribute(LaravelDataResponseStatusExtension::STATUS_OF_ATTRIBUTE, $instance->name);

        $wrapKey = $this->hasEnvelope($instance) ? null : ResponseWrapping::keyFor($instance);

        $instance = clone $instance;
        $instance->setAttribute(LaravelDataPartialsParametersExtension::RESPONDED_ATTRIBUTE, true);

        return new Generic(JsonResponse::class, [
            $wrapKey === null ? $instance : new KeyedArrayType([new ArrayItemType_($wrapKey, $instance)]),
            $status,
            new KeyedArrayType,
        ]);
    }

    /**
     * With a global wrap key, the collections inside Data are only wrapped in
     * a response, so the component doesn't describe the array. Neither does it
     * when the class has a method of its own.
     */
    protected function asArray(ObjectType $instance, string $method): ?ObjectType
    {
        if (ResponseWrapping::globalKey() !== null || ! $this->isLaravelDatas($instance->name, $method)) {
            return null;
        }

        $instance = $this->hasEnvelope($instance) ? clone $instance : $this->withWrapKey($instance, false);
        $instance->setAttribute(self::ARRAY_ATTRIBUTE, true);

        return $instance;
    }

    /**
     * Paginated collections put the wrap key in their own envelope.
     */
    protected function hasEnvelope(ObjectType $instance): bool
    {
        return ! $instance->isInstanceOf(BaseData::class) && ! $instance->isInstanceOf(DataCollection::class);
    }

    protected function isLaravelDatas(string $class, string $method): bool
    {
        return method_exists($class, $method)
            && (new ReflectionMethod($class, $method))->getFileName() === (new ReflectionClass(TransformableData::class))->getFileName();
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
