<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * create_object: an object added to the installed model, as the admin's new object page does.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class CreateObjectTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
        private MetadataManagerInterface $manager,
    ) {
    }

    public function name(): string
    {
        return 'create_object';
    }

    public function title(): string
    {
        return 'Create an object';
    }

    public function description(): string
    {
        return 'Adds an object to the workspace\'s model at once, with its table, its form and its list: a name in snake_case, singular (deal), and its labels. Its fields come next, one add_field each. To build a whole application, prefer a draft package (describe_platform, write_draft): it is reviewed before it changes anything.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'description' => 'snake_case, singular: deal, support_ticket.', 'maxLength' => 63],
                'label' => ['type' => 'string', 'description' => 'The singular label: Deal.', 'maxLength' => 255],
                'plural' => ['type' => 'string', 'description' => 'The plural label: Deals.', 'maxLength' => 255],
                'icon' => ['type' => 'string', 'description' => 'A Bootstrap icon\'s name, without bi-: briefcase.', 'maxLength' => 63],
                'key' => ['type' => 'string', 'enum' => array_map(static fn (KeyType $type): string => $type->value, KeyType::cases()), 'description' => 'The records\' ids: uuid (the default) or integer.'],
            ],
            'required' => ['name', 'label', 'plural'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        return false;
    }

    public function call(array $arguments): array
    {
        $this->mcp->administrator(true);
        $name = McpModel::text($arguments['name']);
        $icon = isset($arguments['icon']) ? McpModel::text($arguments['icon']) : null;
        $key = KeyType::tryFrom(McpModel::text($arguments['key'] ?? null)) ?? KeyType::Uuid;
        $this->mcp->change(fn (): string => $this->manager->createObject($name, McpModel::text($arguments['label']), McpModel::text($arguments['plural']), $icon, $key));

        return McpModel::summary($this->mcp->object($name));
    }
}
