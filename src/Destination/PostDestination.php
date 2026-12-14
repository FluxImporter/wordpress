<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

/**
 * What the post import target is called, for the destinations list (`DestinationRegistry::describe()`). Writing
 * a record is `RecordWriter`'s.
 */
final class PostDestination implements DestinationInterface
{
    public function getId(): string
    {
        return 'post';
    }

    public function getLabel(): string
    {
        return 'Post';
    }

    public function getEntityType(): string
    {
        return 'post';
    }

    public function getPriority(): int
    {
        return 100;
    }
}
