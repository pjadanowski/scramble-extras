<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Infer\Services\FileNameResolver;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Database\Eloquent\Model;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeTraverser;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Walks a controller method's AST for spatie/laravel-query-builder usage and
 * adds matching query parameters to the OpenAPI operation.
 *
 * Extracts:
 *  - allowedFilters (string literals + AllowedFilter::exact/partial/scope/...)
 *  - allowedSorts, allowedIncludes, allowedFields
 *  - defaultSort(s) (-> sort param default)
 *  - jsonPaginate (-> page[number]/page[size], or page[cursor]/page[size])
 *  - the model class from QueryBuilder::for(Model::class) (used to detect
 *    enum-cast columns and emit `enum` on exact filters).
 */
class QueryBuilderOperationExtension extends OperationExtension
{
    use FindsQueryParameters;

    /**
     * Upper bound on the methods walked per route, so a large call graph
     * can't make generation crawl.
     */
    private const MAX_METHODS = 25;

    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $methodNode = $routeInfo->methodNode();
        if ($methodNode === null || $methodNode->stmts === null) {
            return;
        }

        $finder = new QueryBuilderUsageVisitor(null);

        // index(UserQuery $query): the container runs its constructor.
        foreach ($routeInfo->reflectionMethod()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
                $finder->followQueryBuilder($type->getName(), '__construct');
            }
        }

        $this->walk($finder, $methodNode, ClassMembers::nameResolver($routeInfo->reflectionMethod()?->getDeclaringClass()->getName()), $routeInfo->className(), $routeInfo->methodName());

        if (! $finder->found) {
            return;
        }

        // A parameter the route already documents (a #[QueryParameter]
        // attribute, a Data property) is more specific than the generic one
        // derived here, so it wins instead of being listed twice.
        $params = array_values(array_filter(
            (new QueryBuilderParameters)->build($finder),
            fn (Parameter $new) => ! $this->hasQueryParameter($operation, $new->name),
        ));

        if ($params !== []) {
            $operation->addParameters($params);
        }
    }

    /**
     * Walks the route method, then every method it leads to: methods of the
     * same class it calls, and the code of QueryBuilder subclasses it
     * instantiates. Framework and query-builder internals aren't walked.
     */
    protected function walk(
        QueryBuilderUsageVisitor $finder,
        ClassMethod $routeMethod,
        ?FileNameResolver $routeResolver,
        ?string $class,
        ?string $method,
    ): void {
        $traverser = new NodeTraverser;
        $traverser->addVisitor($finder);

        $finder->enterClass($class, $routeResolver);
        $traverser->traverse($routeMethod->stmts ?? []);

        $visited = $class !== null && $method !== null ? [strtolower($class.'::'.$method) => true] : [];

        while (($next = array_shift($finder->pendingMethods)) !== null && count($visited) < self::MAX_METHODS) {
            [$nextClass, $nextMethod] = $next;
            $key = strtolower($nextClass.'::'.$nextMethod);

            if (isset($visited[$key]) || ! method_exists($nextClass, $nextMethod)) {
                continue;
            }
            $visited[$key] = true;

            $declaring = (new ReflectionMethod($nextClass, $nextMethod))->getDeclaringClass()->getName();
            $stmts = ClassMembers::statements($declaring, $nextMethod);

            if ($stmts === null) {
                continue;
            }

            // $this / self / static inside it still mean the class it was
            // reached through (a subclass may override what it calls).
            $finder->enterClass($nextClass, ClassMembers::nameResolver($declaring));
            $traverser->traverse($stmts);
        }
    }
}
