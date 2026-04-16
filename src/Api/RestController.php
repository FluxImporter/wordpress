<?php

declare(strict_types=1);

namespace FluxImporter\Api;

use FluxImporter\Core\Container;

final class RestController
{
    /**
     * @param Container                        $container Service container used to resolve endpoints.
     * @param list<class-string<BaseEndpoint>> $endpoints Class names of endpoints to register.
     */
    public function __construct(
        private readonly Container $container,
        private readonly array $endpoints
    ) {
    }

    public function registerEndpoints(): void
    {
        foreach ($this->endpoints as $class) {
            /** @var BaseEndpoint $endpoint */
            $endpoint = $this->container->get($class);
            $endpoint->register();
        }
    }
}
