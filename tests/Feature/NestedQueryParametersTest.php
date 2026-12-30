<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use PawelJadanowski\ScrambleExtras\Tests\Fixtures\ResponsesController;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * PHP only parses `tags[]=a&tags[]=b` and `owner[name]=x` back into arrays,
 * so nested query parameters need the bracket names.
 */
class NestedQueryParametersTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->get('api/search', [ResponsesController::class, 'search']);
    }

    #[Test]
    public function nested_values_use_bracket_names(): void
    {
        $parameters = collect($this->openApi()['paths']['/search']['get']['parameters'])->keyBy('name');

        $this->assertTrue($parameters->has('tags[]'));
        $this->assertSame('array', $parameters['tags[]']['schema']['type']);
        $this->assertTrue($parameters['tags[]']['required'] ?? false);

        $owner = $parameters->keys()->first(fn (string $name) => str_starts_with($name, 'owner['));
        $this->assertNotNull($owner);
        $this->assertTrue($parameters[$owner]['required'] ?? false);
        $this->assertFalse($parameters->has('owner'));

        // Inside an optional object nothing is required.
        $reviewer = $parameters->filter(fn (array $p, string $name) => str_starts_with($name, 'reviewer['));
        $this->assertNotEmpty($reviewer);
        $this->assertSame([], $reviewer->filter(fn (array $p) => $p['required'] ?? false)->keys()->all());
    }
}
