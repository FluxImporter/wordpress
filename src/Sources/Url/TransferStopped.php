<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Url;

use RuntimeException;

/**
 * Thrown from the HTTP API's `requests-request.progress` action to end an exchange `WpHttpTransport` stops (a head or
 * a body piece refused, or a deadline passed). It leaves the transfer at once, before the API's transport could send
 * the request again, and `WpHttpTransport` catches it around `wp_remote_request()`; it never reaches a caller.
 */
final class TransferStopped extends RuntimeException
{
}
