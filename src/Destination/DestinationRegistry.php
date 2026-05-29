<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

final class DestinationRegistry
{
    private static ?DestinationRegistry $instance = null;

    public static function getInstance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function reset(): void
    {
        self::$instance = null;
    }

    /**
     * @return array<string, class-string<DestinationInterface>>
     */
    public function getDestinations(): array
    {
        $defaults = [
            'post' => PostDestination::class,
            'user' => UserDestination::class,
            'term' => TermDestination::class,
        ];
        /** @var array<string, class-string<DestinationInterface>> $merged */
        $merged = apply_filters('flux_importer/destinations', $defaults);
        return $merged;
    }

    public function has(string $entityType): bool
    {
        return isset($this->getDestinations()[$entityType]);
    }

    /**
     * @return list<array{id:string, label:string, entity_type:string, priority:int}>
     */
    public function describe(): array
    {
        $rows = [];
        foreach ($this->getDestinations() as $class) {
            if (! class_exists($class)) {
                continue;
            }
            /** @var DestinationInterface $instance */
            $instance = new $class();
            if (! $instance instanceof DestinationInterface) {
                continue;
            }
            $rows[] = [
                'id'          => $instance->getId(),
                'label'       => $instance->getLabel(),
                'entity_type' => $instance->getEntityType(),
                'priority'    => $instance->getPriority(),
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $byPriority = $b['priority'] <=> $a['priority'];
            return 0 !== $byPriority ? $byPriority : ($a['id'] <=> $b['id']);
        });

        return $rows;
    }
}
