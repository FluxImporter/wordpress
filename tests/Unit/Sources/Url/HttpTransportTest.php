<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Url;

use Closure;
use FluxImporter\Security\ResolvedUrl;
use FluxImporter\Sources\Url\HttpTransport;
use FluxImporter\Sources\Url\RequestTransport;
use FluxImporter\Sources\Url\TransportResult;
use FluxImporter\Sources\Url\WpHttpTransport;
use PHPUnit\Framework\TestCase;

/**
 * The transport interfaces: `HttpTransport` stays the GET an add-on may already implement (WordPress Pro's test
 * transport, a site's own), and `RequestTransport` adds the method and body `GuardedHttp` needs.
 */
final class HttpTransportTest extends TestCase
{
    public function test_a_transport_that_only_implements_get_still_loads(): void
    {
        $transport = new class () implements HttpTransport {
            public function get(
                ResolvedUrl $target,
                array $headers,
                float $headersDeadline,
                float $deadline,
                Closure $onHead,
                Closure $onBody
            ): TransportResult {
                return new TransportResult(TransportResult::COMPLETE);
            }
        };

        self::assertInstanceOf(HttpTransport::class, $transport);
        self::assertNotInstanceOf(RequestTransport::class, $transport);
        self::assertSame(['get'], get_class_methods(HttpTransport::class));
    }

    public function test_the_wordpress_transport_sends_requests_too(): void
    {
        self::assertInstanceOf(RequestTransport::class, new WpHttpTransport());
        self::assertInstanceOf(HttpTransport::class, new WpHttpTransport());
    }
}
