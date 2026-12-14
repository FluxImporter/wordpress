<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Url;

/**
 * What `WpHttpTransport` learns of one exchange as cURL calls back: the final response's status and headers, and why
 * it ended early, if it did.
 */
final class TransferState
{
    public int $status = 0;

    /** @var array<string, string> Header names in lower case; a repeated header's values joined with `, `. */
    public array $headers = [];

    /** Whether the final response's headers are complete. */
    public bool $head = false;

    /** Whether `$onHead` or `$onBody` asked to stop. */
    public bool $stopped = false;

    /** Whether the headers didn't come before their deadline. */
    public bool $headLate = false;

    /** Whether the exchange ran past its deadline. */
    public bool $late = false;

    /** Whether the request reached cURL (a `pre_http_request` filter can answer it before). */
    public bool $handled = false;
}
