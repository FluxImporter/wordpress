<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Sources\Provider\DescribesForm;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\SourceProviderInterface;

/**
 * A provider of `$kind` with a form and nothing to fetch, for the pin's push keys (`connectors.md` §11.6), which the
 * kind's form bounds: Flux Importer Pro's WooCommerce and Shopify forms, as far as the pin reads them.
 */
final class FormProvider implements SourceProviderInterface, DescribesForm
{
    /**
     * @param list<array<string, mixed>> $fields
     */
    public function __construct(private readonly string $kind, private readonly array $fields)
    {
    }

    public static function woocommerce(): self
    {
        return new self('woocommerce', [
            // As WP Pro's `WooProvider::form()`: `store` is optional there.
            ['name' => 'store', 'label' => 'Store', 'type' => 'text'],
            ['name' => 'consumerKey', 'label' => 'Consumer key', 'type' => 'text'],
            ['name' => 'consumerSecret', 'label' => 'Consumer secret', 'type' => 'secret'],
            ['name' => 'resource', 'label' => 'Resource', 'type' => 'text'],
            ['name' => 'status', 'label' => 'Status', 'type' => 'text'],
            ['name' => 'variations', 'label' => 'Variations', 'type' => 'boolean'],
            ['name' => 'push', 'label' => 'Push changes', 'type' => 'boolean'],
        ]);
    }

    public static function shopify(): self
    {
        return new self('shopify', [
            ['name' => 'shop', 'label' => 'Shop', 'type' => 'text', 'required' => true],
            ['name' => 'auth', 'label' => 'Auth', 'type' => 'text'],
            ['name' => 'resource', 'label' => 'Resource', 'type' => 'text'],
            ['name' => 'status', 'label' => 'Status', 'type' => 'text'],
            ['name' => 'inventory', 'label' => 'Inventory', 'type' => 'boolean'],
            ['name' => 'token', 'label' => 'Token', 'type' => 'secret'],
            ['name' => 'credential', 'label' => 'Credential', 'type' => 'credential', 'kinds' => ['oauth2-client']],
            ['name' => 'push', 'label' => 'Push changes', 'type' => 'boolean'],
            ['name' => 'webhookSecret', 'label' => 'API secret key', 'type' => 'secret'],
        ]);
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function form(): array
    {
        return ['label' => $this->kind, 'fields' => $this->fields];
    }

    public function parseConfig(array $config): array
    {
        return $config;
    }

    public function fetchStep(FetchStepInput $in): FetchStepResult
    {
        throw new ProviderError('UNUSED', 'not fetched here', 503);
    }
}
