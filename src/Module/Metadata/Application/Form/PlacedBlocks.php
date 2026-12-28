<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application\Form;

use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Module\Metadata\Contract\LayoutBlocksInterface;
use App\Shared\Message\Message;

/**
 * Checks the {block:name} tokens of a layout: each names a block there is, once, in the text and not
 * inside a tag. Read when a definition is saved, not on every page.
 */
final readonly class PlacedBlocks
{
    public function __construct(
        private LayoutBlocksInterface $blocks,
    ) {
    }

    /**
     * What is wrong with them, prefixed by where they are.
     *
     * @param string $layout sanitized
     *
     * @return list<Message>
     */
    public function errorsFor(string|Message $where, string $layout): array
    {
        $names = ViewDefinitionDto::blockTokens($layout);
        if ([] === $names) {
            return [];
        }
        $errors = [];
        $placeable = $this->blocks->placeable();
        foreach (array_count_values($names) as $name => $count) {
            if (!isset($placeable[$name])) {
                $errors[] = new Message('metadata.block_unknown', '%where%: {block:%name%} is no block (Manage > Blocks).', ['where' => $where, 'name' => (string) $name]);
            } elseif ($count > 1) {
                $errors[] = new Message('metadata.block_twice', '%where%: {block:%name%} is placed more than once.', ['where' => $where, 'name' => (string) $name]);
            }
        }
        if (\count(ViewDefinitionDto::blockTokens(strip_tags($layout))) !== \count($names)) {
            $errors[] = new Message('metadata.block_in_tag', '%where%: {block:name} tokens go in the text of the layout, not inside a tag or an attribute.', ['where' => $where]);
        }

        return $errors;
    }
}
