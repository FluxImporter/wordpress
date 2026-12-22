<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use Closure;
use FluxImporter\Security\ResolvedUrl;
use FluxImporter\Sources\Url\HttpTransport;
use FluxImporter\Sources\Url\TransportResult;

/**
 * An HTTP transport that answers `paging-cases.json`'s `pages` in the order the requests are made, whatever their URL,
 * as the EmDash fixture's fake `fetch` does. A reply is `{status?, headers?, body?}` (headers an object, or `[name,
 * value]` pairs when a field repeats) or `{fail}`, a transport failure. It records each request's URL and header names.
 */
final class PageServer implements HttpTransport
{
    /** @var list<array{url: string, headers: list<string>}> */
    public array $requests = [];

    /**
     * @param list<array<string, mixed>> $pages
     */
    public function __construct(private array $pages)
    {
    }

    /**
     * The URL source only sends GETs; the method and body play no part in the case.
     */
    public function request(
        string $method,
        ResolvedUrl $target,
        array $headers,
        ?string $body,
        float $headersDeadline,
        float $deadline,
        Closure $onHead,
        Closure $onBody
    ): TransportResult {
        return $this->get($target, $headers, $headersDeadline, $deadline, $onHead, $onBody);
    }

    public function get(
        ResolvedUrl $target,
        array $headers,
        float $headersDeadline,
        float $deadline,
        Closure $onHead,
        Closure $onBody
    ): TransportResult {
        $names = array_map('strtolower', array_map('strval', array_keys($headers)));
        sort($names);
        $this->requests[] = ['url' => $target->url, 'headers' => $names];
        $page = array_shift($this->pages);
        if (null === $page) {
            return new TransportResult(TransportResult::FAILED, 'no more pages in the case');
        }
        if (isset($page['fail'])) {
            return new TransportResult(TransportResult::FAILED, (string) $page['fail']);
        }
        $head = [];
        $fields = $page['headers'] ?? [];
        $pairs = is_array($fields) && array_is_list($fields)
            ? $fields
            : array_map(null, array_keys((array) $fields), array_values((array) $fields));
        foreach ($pairs as [$name, $value]) {
            $name = strtolower((string) $name);
            $head[$name] = isset($head[$name]) ? $head[$name] . ', ' . $value : (string) $value;
        }
        if (! $onHead((int) ($page['status'] ?? 200), $head)) {
            return new TransportResult(TransportResult::STOPPED);
        }
        foreach (str_split((string) ($page['body'] ?? ''), 64) as $chunk) {
            if ('' !== $chunk && ! $onBody($chunk)) {
                return new TransportResult(TransportResult::STOPPED);
            }
        }

        return new TransportResult(TransportResult::COMPLETE);
    }
}
