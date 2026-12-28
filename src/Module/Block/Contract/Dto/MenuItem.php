<?php

declare(strict_types=1);

namespace App\Module\Block\Contract\Dto;

/**
 * An item of a menu. With a route or an address, a link, whose children are listed under it; without, a group its
 * children are folded into, open while the page shown is one of theirs.
 */
final readonly class MenuItem
{
    /**
     * @param string                $label           in the reader's language
     * @param array<string, string> $routeParameters
     * @param string|null           $icon            the inside of a 24 by 24 <svg>, written as it is: from the code
     *                                               only (Icon), never from what someone typed
     * @param list<string>          $visibleTo       roles and permissions, one of which is enough to see it; empty: everyone.
     *                                               It only hides the link: the page keeps its own checks.
     * @param list<self>            $children
     * @param bool                  $special         in the accent colour, to tell it from its siblings
     */
    public function __construct(
        public string $label,
        public ?string $route = null,
        public array $routeParameters = [],
        public ?string $icon = null,
        public ?int $count = null,
        public Current $current = Current::No,
        public array $visibleTo = [],
        public array $children = [],
        public bool $special = false,
        /** An address elsewhere, instead of a route. */
        public ?string $url = null,
    ) {
    }

    /**
     * @param list<self> $children
     */
    public function withChildren(array $children): self
    {
        return new self($this->label, $this->route, $this->routeParameters, $this->icon, $this->count, $this->current, $this->visibleTo, $children, $this->special, $this->url);
    }

    /**
     * The same link in another menu: under another label, to whoever may see that menu.
     */
    public function shownAs(string $label): self
    {
        return new self($label, $this->route, $this->routeParameters, $this->icon, $this->count, $this->current, children: $this->children, special: $this->special, url: $this->url);
    }

    public function isLink(): bool
    {
        return null !== $this->route || null !== $this->url;
    }
}
