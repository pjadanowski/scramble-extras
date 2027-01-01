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
 * ->wrap(), ->withoutWrapping(), ->only(), ->except() and ->additional() are
 * remembered on the type, and so is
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
            'only', 'onlyPermanently' => $this->withPartials($event, 'only'),
            'except', 'exceptPermanently' => $this->withPartials($event, 'except'),
            'onlyWhen' => $this->withPartial($event->getInstance(), 'only', $event->getArg('only', 0), conditional: true),
            'exceptWhen' => $this->withPartial($event->getInstance(), 'except', $event->getArg('except', 0), conditional: true),
            'additional' => $this->withAdditional($event->getInstance(), $event->getArg('additional', 0)),
            'withoutWrapping' => $this->withWrapKey($event->getInstance(), false),
            default => null,
        };
    }

    protected function jsonResponse(ObjectType $instance): Generic
    {
        $status = new LiteralIntegerType(200);
        $status->setAttribute(LaravelDataResponseStatusExtension::STATUS_OF_ATTRIBUTE, $instance->name);

        $wrapKey = $this->hasEnvelope($instance) ? null : ResponseWrapping::keyFor($instance);

        // laravel-data adds these next to the wrap key.
        $shape = ResponseShape::of($instance);
        $instance = $wrapKey === null ? clone $instance : $shape->withoutAdditional()->on($instance);
        $instance->setAttribute(LaravelDataPartialsParametersExtension::RESPONDED_ATTRIBUTE, true);

        return new Generic(JsonResponse::class, [
            $wrapKey === null ? $instance : new KeyedArrayType([
                new ArrayItemType_($wrapKey, $instance),
                ...array_map(fn (string $name, Type $value) => new ArrayItemType_($name, $value), array_keys($shape->additional), $shape->additional),
            ]),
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
        DistinctTypes::mark($instance);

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

    /**
     * @param  'only'|'except'  $method
     */
    protected function withPartials(MethodCallEvent $event, string $method): ObjectType
    {
        return array_reduce(
            $event->arguments->all(),
            fn (ObjectType $instance, Type $expression) => $this->withPartial($instance, $method, $expression),
            $event->getInstance(),
        );
    }

    /**
     * @param  'only'|'except'  $method
     */
    protected function withPartial(ObjectType $instance, string $method, Type $expression, bool $conditional = false): ObjectType
    {
        $expression = $expression instanceof LiteralStringType ? $expression->value : null;

        // A collection passes them on to its items.
        if ($instance instanceof Generic && ($item = last($instance->templateTypes)) instanceof ObjectType) {
            $instance = clone $instance;
            $instance->templateTypes[array_key_last($instance->templateTypes)] = ResponseShape::of($item)->withPartial($method, $expression, $conditional)->on($item);

            return $instance;
        }

        return ResponseShape::of($instance)->withPartial($method, $expression, $conditional)->on($instance);
    }

    protected function withAdditional(ObjectType $instance, Type $additional): ObjectType
    {
        $values = [];

        foreach ($additional instanceof KeyedArrayType ? $additional->items : [] as $item) {
            if (is_string($item->key)) {
                $values[$item->key] = $item->value;
            }
        }

        return ResponseShape::of($instance)->withAdditional($values)->on($instance);
    }

    protected function wrapped(ObjectType $instance, Type $key): ObjectType
    {
        return $key instanceof LiteralStringType ? $this->withWrapKey($instance, $key->value) : $instance;
    }

    protected function withWrapKey(ObjectType $instance, string|false $key): ObjectType
    {
        $instance = clone $instance;
        $instance->setAttribute(ResponseWrapping::ATTRIBUTE, $key);
        DistinctTypes::mark($instance);

        return $instance;
    }
}
