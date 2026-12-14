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

    /** Whether the headers came after their deadline. */
    public bool $headLate = false;

    /** Whether the exchange ran past its deadline. */
    public bool $late = false;

    /** Whether the request on the wire is this one (set by `http_api_curl`, cleared once it is sent). */
    public bool $handled = false;
}
