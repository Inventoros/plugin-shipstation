<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\ShipStation;

/**
 * One page of a paginated ShipStation list ({total, page, pages}).
 *
 * @template T
 */
final class Page
{
    /**
     * @param  array<int, T>  $items
     */
    public function __construct(
        public readonly array $items,
        public readonly int $page = 1,
        public readonly int $pages = 1,
        public readonly int $total = 0,
    ) {}

    public function hasNextPage(): bool
    {
        return $this->page < $this->pages;
    }

    public function nextPage(): ?int
    {
        return $this->hasNextPage() ? $this->page + 1 : null;
    }
}
