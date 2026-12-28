<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Markdown;

use App\Module\Messaging\Domain\Model\ReferenceTokens;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

final class ReferenceParser implements InlineParserInterface
{
    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex(ReferenceTokens::PATTERN);
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        // The parsers ignore the case, a token does not.
        $token = $inlineContext->getFullMatch();
        if (!ReferenceTokens::isToken($token)) {
            return false;
        }
        $inlineContext->getCursor()->advanceBy($inlineContext->getFullMatchLength());
        $inlineContext->getContainer()->appendChild(new ReferenceNode($token));

        return true;
    }
}
