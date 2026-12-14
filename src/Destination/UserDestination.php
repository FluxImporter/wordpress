<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

/**
 * What the user import target is called, for the destinations list (`DestinationRegistry::describe()`). Writing
 * a record is `RecordWriter`'s.
 */
final class UserDestination implements DestinationInterface
{
    public function getId(): string
    {
        return 'user';
    }

    public function getLabel(): string
    {
        return 'User';
    }

    public function getEntityType(): string
    {
        return 'user';
    }

    public function getPriority(): int
    {
        return 100;
    }
}
