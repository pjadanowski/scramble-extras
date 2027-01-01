<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Attributes\Response as ResponseAttribute;
use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\RouteInfo;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\Union;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use ReflectionClass;
use ReflectionMethod;
use Spatie\LaravelData\Contracts\ResponsableData;
use Throwable;

/**
 * laravel-data answers a POST with 201, not 200 (and lets a class decide
 * otherwise in calculateResponseStatus()). The schema extensions don't know
 * the HTTP method, so they document 200; this moves that response to the
 * status the route really answers with. A status chosen by the route
 * (->setStatusCode(), #[Response(200)]) is kept.
 */
class LaravelDataResponseStatusExtension extends OperationExtension
{
    /**
     * Attribute on the status of an inferred JsonResponse, naming the class
     * whose toResponse() chose it. ->setStatusCode() replaces that type, and
     * the attribute with it.
     */
    public const STATUS_OF_ATTRIBUTE = 'scramble-extras:status-of';

    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $returnType = $routeInfo->getReturnType();

        if (! $returnType instanceof Type || $this->declaresOk($routeInfo)) {
            return;
        }

        // Only when every returned type agrees: other members of a union
        // share the same 200 response.
        $statuses = array_unique(array_map(
            fn (Type $type) => $this->statusOf($type, $operation->method) ?? 200,
            $returnType instanceof Union ? $returnType->types : [$returnType],
        ));

        if (count($statuses) !== 1 || ($status = reset($statuses)) === 200) {
            return;
        }

        $this->moveOkResponse($operation, $status);
    }

    protected function statusOf(Type $type, string $method): ?int
    {
        $class = $type instanceof ObjectType && $type->isInstanceOf(ResponsableData::class)
            && $type->getAttribute(LaravelDataResponseMethodReturnTypeExtension::ARRAY_ATTRIBUTE) === null
            ? $type->name
            : null;

        if ($type instanceof Generic && $type->isInstanceOf(JsonResponse::class)) {
            $class = ($type->templateTypes[1] ?? null)?->getAttribute(self::STATUS_OF_ATTRIBUTE);
        }

        if ($class === null) {
            return null;
        }

        $request = Request::create('/', strtoupper($method));

        try {
            return (new ReflectionMethod($class, 'calculateResponseStatus'))
                ->invoke((new ReflectionClass($class))->newInstanceWithoutConstructor(), $request);
        } catch (Throwable) {
            // An abstract class, or a status that depends on the data.
            return $request->isMethod('POST') ? 201 : 200;
        }
    }

    protected function declaresOk(RouteInfo $routeInfo): bool
    {
        if (! class_exists(ResponseAttribute::class)) {
            return false;
        }

        foreach ($routeInfo->reflectionMethod()?->getAttributes(ResponseAttribute::class) ?? [] as $attribute) {
            if ((int) $attribute->newInstance()->status === 200) {
                return true;
            }
        }

        return false;
    }

    protected function moveOkResponse(Operation $operation, int $status): void
    {
        $responses = $operation->responses ?? [];
        $isDocumented = array_filter($responses, fn ($response) => $response instanceof Response && (int) $response->code === $status) !== [];

        foreach ($responses as $index => $response) {
            if (! $response instanceof Response || (int) $response->code !== 200) {
                continue;
            }

            // The route documents the real status itself: that one wins.
            if ($isDocumented) {
                unset($responses[$index]);
            } else {
                $response->code = $status;
            }
        }

        $operation->responses = array_values($responses);
    }
}
