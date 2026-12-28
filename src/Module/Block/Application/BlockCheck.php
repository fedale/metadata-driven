<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Block\Contract\TargetKind;
use App\Module\Block\Domain\Exception\InvalidBlock;
use App\Module\Block\Domain\Model\BlockDefinition;
use App\Shared\Message\Message;

/**
 * Whether a source is a block that can be saved: its YAML, then what it names, against the pages
 * there are and the roles and permissions of the workspace.
 */
final readonly class BlockCheck
{
    public function __construct(
        private BlockTargets $targets,
        private WorkspaceRolesInterface $roles,
    ) {
    }

    /**
     * What the source says, once it is one that could be saved.
     *
     * @throws InvalidBlock
     */
    public function verified(string $source): BlockDefinition
    {
        $definition = BlockYaml::definition($source);
        $holdable = $this->roles->roles() + $this->roles->permissions();
        $problems = self::unknown($definition->visibleTo, $holdable, 'visible_to');
        $names = [];
        foreach ($definition->items as $i => $item) {
            $at = 'items.'.($i + 1);
            $problems = [...$problems, ...self::unknown($item->visibleTo, $holdable, $at.'.visible_to')];
            if (TargetKind::Url === $item->kind) {
                continue;
            }
            $names[$item->kind->value] ??= $this->targets->names($item->kind);
            if (!isset($names[$item->kind->value][$item->target])) {
                $problems[] = new Message('block.unknown_target', '%at%: there is no "%name%" to open.', ['at' => $at.'.'.$item->kind->value, 'name' => $item->target]);
            }
        }
        if ([] !== $problems) {
            throw new InvalidBlock($problems);
        }

        return $definition;
    }

    /**
     * @param list<string>               $names
     * @param array<string, string|null> $holdable by name
     *
     * @return list<Message>
     */
    private static function unknown(array $names, array $holdable, string $at): array
    {
        return array_map(
            static fn (string $name): Message => new Message('block.unknown_role', '%at%: there is no role or permission "%name%" for the members of the workspace.', ['at' => $at, 'name' => $name]),
            array_values(array_filter($names, static fn (string $name): bool => !\array_key_exists($name, $holdable))),
        );
    }
}
