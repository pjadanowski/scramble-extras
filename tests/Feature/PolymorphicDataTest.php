<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use Dedoc\Scramble\Support\Generator\Discriminator;
use PawelJadanowski\ScrambleExtras\PolymorphicData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\AbstractData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic\CardPaymentData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic\EndlessData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic\FileData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic\FolderData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic\LinkData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic\MediaData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic\NodeData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic\PaymentData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic\PolymorphicController;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic\RemoteData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic\TransferPaymentData;
use PawelJadanowski\ScrambleExtras\Tests\Fixtures\Polymorphic\UploadData;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An abstract Data with #[PropertyForMorph] is one of several classes.
 */
class PolymorphicDataTest extends TestCase
{
    protected function setUp(): void
    {
        if (! interface_exists('Spatie\LaravelData\Contracts\PropertyMorphableData')) {
            $this->markTestSkipped('This laravel-data version has no polymorphic Data.');
        }

        parent::setUp();
    }

    protected function defineRoutes($router): void
    {
        foreach (['pay', 'order', 'node', 'upload', 'media'] as $method) {
            $router->post("api/$method", [PolymorphicController::class, $method]);
        }
        foreach (['search', 'amount', 'payments'] as $method) {
            $router->get("api/$method", [PolymorphicController::class, $method]);
        }
    }

    private function input(string $path): array
    {
        return $this->openApi()['paths'][$path]['post']['requestBody']['content']['application/json']['schema'];
    }

    private function returned(string $path, string $method = 'get', int $status = 200): array
    {
        return $this->openApi()['paths'][$path][$method]['responses'][$status]['content']['application/json']['schema'];
    }

    public function test_the_classes_are_found(): void
    {
        $this->assertSame([
            CardPaymentData::class => ['type' => ['card']],
            TransferPaymentData::class => ['type' => ['transfer']],
        ], PolymorphicData::variants(PaymentData::class));

        $this->assertEquals([
            LinkData::class => ['kind' => ['link']],
            FolderData::class => ['kind' => ['folder']],
            FileData::class => [],
        ], PolymorphicData::variants(NodeData::class));

        $this->assertSame([], PolymorphicData::variants(CardPaymentData::class));
        $this->assertSame([], PolymorphicData::variants(AbstractData::class));
    }

    public function test_the_request_is_any_of_them(): void
    {
        [$card, $transfer] = $this->input('/pay')['anyOf'];

        $this->assertSame(['type' => 'string', 'enum' => ['card']], $card['properties']['type']);
        $this->assertEqualsCanonicalizing(['number', 'amount', 'type'], $card['required']);
        $this->assertSame(['type' => 'string', 'enum' => ['transfer']], $transfer['properties']['type']);
        $this->assertEqualsCanonicalizing(['iban', 'amount', 'type'], $transfer['required']);
    }

    #[DataProvider('payloads')]
    public function test_laravel_asks_for_the_same(string $path, int $variant, array $payload): void
    {
        $this->postJson("api$path", $payload)->assertSuccessful();

        foreach ($this->input($path)['anyOf'][$variant]['required'] as $field) {
            // Without the property that decides, laravel-data fails with a 500.
            $this->assertFalse($this->postJson("api$path", array_diff_key($payload, [$field => true]))->isSuccessful(), $field);
        }
    }

    public static function payloads(): array
    {
        return [
            ['/pay', 0, ['type' => 'card', 'number' => '1', 'amount' => 1]],
            ['/pay', 1, ['type' => 'transfer', 'iban' => 'x', 'amount' => 1]],
            ['/node', 0, ['node_kind' => 'link', 'url' => 'x']],
        ];
    }

    public function test_the_response_refers_to_their_components(): void
    {
        $this->assertSame('#/components/schemas/PaymentData', $this->returned('/pay', 'post', 201)['$ref']);

        $schemas = $this->openApi()['components']['schemas'];
        $this->assertSame(
            [['$ref' => '#/components/schemas/CardPaymentData'], ['$ref' => '#/components/schemas/TransferPaymentData']],
            $schemas['PaymentData']['anyOf'],
        );
        $this->assertArrayHasKey('CardPaymentData', $schemas);
        $this->assertArrayHasKey('TransferPaymentData', $schemas);

        if (class_exists(Discriminator::class)) {
            $this->assertSame('type', $schemas['PaymentData']['discriminator']['propertyName']);
            $this->assertSame(
                ['card' => '#/components/schemas/CardPaymentData', 'transfer' => '#/components/schemas/TransferPaymentData'],
                (array) $schemas['PaymentData']['discriminator']['mapping'],
            );
            $this->assertSame('node_kind', $schemas['NodeData']['discriminator']['propertyName']);
        }
    }

    public function test_they_can_be_nested(): void
    {
        $order = $this->input('/order')['properties'];

        $this->assertCount(2, $order['payment']['anyOf']);
        $this->assertSame(['card'], $order['payment']['anyOf'][0]['properties']['type']['enum']);
        $this->assertSame(['type' => 'null'], $order['deposit']['anyOf'][2]);
        $this->assertCount(2, $order['refunds']['items']['anyOf']);

        $this->assertSame(['$ref' => '#/components/schemas/PaymentData'], $this->openApi()['components']['schemas']['OrderData']['properties']['payment']);
        $this->postJson('api/order', ['payment' => ['type' => 'card', 'number' => '1', 'amount' => 1], 'deposit' => null])->assertSuccessful();
    }

    public function test_a_class_holding_its_own_kind_refers_to_the_component(): void
    {
        $schemas = array_column($this->input('/node')['anyOf'], 'properties');

        $this->assertSame(['$ref' => '#/components/schemas/NodeData'], array_column($schemas, 'children')[0]['items']);
        $this->assertSame([['link'], ['folder'], null], array_map(fn (array $properties) => $properties['node_kind']['enum'] ?? null, $schemas));
    }

    public function test_query_parameters_are_those_of_every_class(): void
    {
        $parameters = array_column($this->openApi()['paths']['/search']['get']['parameters'], null, 'name');

        $this->assertEqualsCanonicalizing(['number', 'amount', 'type', 'iban', 'title'], array_keys($parameters));
        $this->assertSame(['card', 'transfer'], $parameters['type']['schema']['enum']);
        $this->assertEqualsCanonicalizing(['amount', 'type'], array_keys(array_filter($parameters, fn (array $parameter) => $parameter['required'] ?? false)));
    }

    public function test_several_properties_can_decide(): void
    {
        $this->assertSame([
            UploadData::class => ['kind' => ['upload'], 'version' => [1]],
            RemoteData::class => ['kind' => ['remote'], 'version' => [1, 2]],
        ], PolymorphicData::variants(MediaData::class));
        $this->assertSame([], PolymorphicData::variants(EndlessData::class));

        $schemas = $this->openApi()['components']['schemas'];
        $this->assertCount(2, $schemas['MediaData']['anyOf']);
        $this->assertArrayNotHasKey('discriminator', $schemas['MediaData']);
    }

    public function test_form_fields_are_those_of_every_class(): void
    {
        $content = $this->openApi()['paths']['/upload']['post']['requestBody']['content'];
        $schema = $content['multipart/form-data']['schema'];

        $this->assertEqualsCanonicalizing(['kind', 'version', 'file', 'url'], array_keys($schema['properties']));
        $this->assertEqualsCanonicalizing(['kind', 'version'], $schema['required']);
        $this->assertSame(['type' => 'integer', 'enum' => [1, 2]], $schema['properties']['version']);
        $this->assertSame(['upload', 'remote'], $schema['properties']['kind']['enum']);
    }

    public function test_they_keep_the_shape_they_are_returned_in(): void
    {
        $this->assertSame([['amount'], ['amount']], array_map(fn (array $schema) => array_keys($schema['properties']), $this->returned('/amount')['anyOf']));
        $this->assertSame(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/PaymentData']], $this->returned('/payments'));
    }
}
