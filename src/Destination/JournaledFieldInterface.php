<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

/**
 * A prefixed destination that names the meta keys its `write()` stores (WordPress Ruling 32), so the run journal keeps
 * them and a rollback puts them back. A destination that doesn't implement it is written as before, and a rollback of
 * an entity it wrote warns `rollback_partial`: its fields are left as the import wrote them.
 */
interface JournaledFieldInterface extends PrefixedFieldInterface
{
    /**
     * @param  string $entity `post`, `user` or `term`.
     * @param  string $name   The key after the prefix and its colon, unchanged.
     * @return list<string> The meta keys of the entity that `write()` stores the field in.
     */
    public function metaKeys(string $entity, string $name): array;
}
