<?php

declare(strict_types=1);

use CorePanel\Tests\TestCase;
use L5Swagger\ConfigFactory;
use L5Swagger\L5SwaggerServiceProvider;
use OpenApi\Analysis;
use OpenApi\Context;

abstract class CorePanelSwaggerProviderTestCase extends TestCase
{
    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [
            ...parent::getPackageProviders($app),
            L5SwaggerServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $hostConfig = require __DIR__.'/../../stubs/config/l5-swagger.php';
        unset($hostConfig['defaults']['scanOptions']['mode']);
        $hostConfig['defaults']['scanOptions']['analysis'] = new Analysis([], new Context);
        $hostConfig['defaults']['paths']['docs'] = static::temporaryPath('swagger-docs');
        $hostConfig['documentations']['explicit-mode']['scanOptions'] = [
            'mode' => 'hybrid',
            'analysis' => null,
        ];

        $app['config']->set('l5-swagger', $hostConfig);
    }
}

uses(CorePanelSwaggerProviderTestCase::class);

it('generates OpenAPI documentation for existing hosts with a custom analysis and no scan mode', function (): void {
    $this->artisan('l5-swagger:generate')->assertSuccessful();

    $document = json_decode(
        file_get_contents(config('l5-swagger.defaults.paths.docs').'/api-docs.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    expect($document['paths'])->toHaveKeys(['/api/v1/ping', '/api/v1/me'])
        ->and($document['components']['securitySchemes']['bearerAuth']['scheme'])->toBe('bearer');
});

it('preserves an explicitly configured documentation scan mode', function (): void {
    $documentation = app(ConfigFactory::class)->documentationConfig('explicit-mode');

    expect($documentation['scanOptions']['mode'])->toBe('hybrid');
});
