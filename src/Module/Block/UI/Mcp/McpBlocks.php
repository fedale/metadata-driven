<?php

declare(strict_types=1);

namespace App\Module\Block\UI\Mcp;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Block\Application\BlockAdministration;
use App\Module\Block\Application\Layouts;
use App\Module\Block\Application\MenuBlock;
use App\Module\Block\Application\TextBlock;
use App\Module\Block\Application\TileBlock;
use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Domain\Exception\InvalidBlock;
use App\Module\Block\Domain\Model\Block;
use App\Shared\Mcp\McpCallers;
use App\Shared\Mcp\McpToolFailed;
use App\Shared\Message\MessageTranslator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What the block tools of the MCP server share: who may use them (whoever administers the model, and
 * to change a block, a caller allowed to), and a block as its reader meets it, as JSON.
 */
final readonly class McpBlocks
{
    /** The longest a definition may be: a text of the longest, each character escaped, and its keys. */
    public const int MAX_DEFINITION = 262144;

    public function __construct(
        private AccessCheckerInterface $access,
        private McpCallers $callers,
        private BlockAdministration $administration,
        private Layouts $layouts,
        private UrlGeneratorInterface $urls,
        private MessageTranslator $messages,
    ) {
    }

    /**
     * @param bool $changes whether the call changes a block
     *
     * @throws McpToolFailed
     */
    public function administrator(bool $changes): void
    {
        $caller = $this->callers->current() ?? throw new McpToolFailed('An API key, a personal token, an application or the assistant of the application manages the blocks.');
        if (!$this->access->canAdminister()) {
            throw new McpToolFailed('The blocks of the pages are for whoever administers the model (admin.metadata), which you do not.');
        }
        if ($changes && true !== $caller->changesModel) {
            throw new McpToolFailed('This connection may not change the model: its token reads only, or its application was not allowed model:write. Connect again allowing it.');
        }
    }

    /**
     * A block of the workspace: the built-in ones have no definition.
     *
     * @throws McpToolFailed
     */
    public function block(mixed $name): Block
    {
        $name = \is_string($name) ? $name : '';

        return $this->administration->find($name) ?? throw new McpToolFailed(\sprintf('No block "%s" of the workspace: list_blocks gives them, those of the application (own: false) can\'t be read or changed.', $name));
    }

    /**
     * The regions it is in, as the Layout page has them.
     *
     * @param string $key the id of a block of the workspace, the name of a built-in one
     *
     * @return list<array{area: string, region: string}>
     */
    public function places(string $key): array
    {
        return $this->layouts->placesOf($key);
    }

    /** Where a person places the blocks. */
    public function layoutAddress(): string
    {
        return $this->urls->generate('admin_block_layout');
    }

    /**
     * Runs what may find a block wrong; what is comes back in words, all at once.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     *
     * @throws McpToolFailed
     */
    public function checked(callable $work): mixed
    {
        try {
            return $work();
        } catch (InvalidBlock $e) {
            throw new McpToolFailed(implode("\n", $this->messages->transAll($e->problems)), 0, $e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function shown(MenuBlock|TextBlock|TileBlock $block): array
    {
        return ['label' => $block->info->label] + match (true) {
            $block instanceof MenuBlock => ['type' => 'menu', 'items' => array_map($this->item(...), $block->items)],
            $block instanceof TextBlock => ['type' => 'text', 'parts' => array_map(fn (string|MenuBlock|TextBlock|TileBlock $part): array => \is_string($part) ? ['html' => trim($part)] : $this->shown($part), $block->parts)],
            $block instanceof TileBlock => ['type' => 'tile', 'tile' => $block->tile->label],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function item(MenuItem $item): array
    {
        return ['label' => $item->label, 'address' => $item->url ?? (null === $item->route ? null : $this->urls->generate($item->route, $item->routeParameters))]
            + ([] === $item->children ? [] : ['items' => array_map($this->item(...), $item->children)]);
    }
}
