<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

/**
 * What a package's role names by id, as this instance names it now: an object (its record
 * permissions name it), a field (its object's and its own name, which its permissions name), a
 * workflow (its run permission names its id in the app), a role. Each
 * resolver may throw for an id it does not know: the checker has made sure every reference
 * resolves, so a miss is a bug.
 */
final readonly class RoleTargets
{
    /**
     * @param \Closure(string): string                $object   object id => its name
     * @param \Closure(string): array{string, string} $field    field id => [its object's name, its name]
     * @param \Closure(string): array{string, string} $workflow workflow id => [its id in the app, its name]
     * @param \Closure(string): string                $role     role id => its name
     */
    public function __construct(
        public \Closure $object,
        public \Closure $field,
        public \Closure $workflow,
        public \Closure $role,
    ) {
    }
}
