<?php

declare(strict_types=1);

namespace FluxImporter\Blocks;

/**
 * A filled layout (parity slice 10, spec B6-B10): the blocks, ready for `serialize_blocks()`, what was left out
 * (`link_dropped`, `image_dropped`), or the error that fails the record (`not_scalar`, `alt_too_long`,
 * `layout_failed`), in which case `$blocks` is the layout as it was. `$pending` lists the image URLs a lookup missed
 * (they wait for a download) and `$attachments` the attachments the blocks use.
 *
 * @phpstan-import-type Block from BlockLayout
 */
final class FillResult
{
    /**
     * @param list<Block>                                $blocks
     * @param list<array{code: string, message: string}> $warnings
     * @param array{code: string, message: string}|null  $error
     * @param list<string>                               $pending
     * @param list<int>                                  $attachments
     */
    public function __construct(
        public readonly array $blocks,
        public readonly array $warnings,
        public readonly ?array $error,
        public readonly array $pending = [],
        public readonly array $attachments = []
    ) {
    }
}
