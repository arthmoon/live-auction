<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Model;

use App\Catalog\Domain\Exception\InvalidCategory;

/**
 * A place in the catalogue's tree. Three levels deep at most.
 *
 * No domain events, on purpose. Nothing outside Catalog has an opinion about
 * categories — an auction cares about a lot, not about where the lot was
 * filed — and an event with no subscriber is a row in the outbox for ever.
 * That changes the day search wants to reindex on a rename, and this is the
 * file where it will change.
 */
final class Category
{
    /**
     * Depth counts from zero, so three levels are 0, 1 and 2.
     *
     * A bound rather than a shape: nothing says a branch has to reach the
     * bottom. Which is why a lot hangs on a category with no children instead
     * of on the deepest level — see LotRepository, where that is enforced.
     */
    public const int MAX_DEPTH = 2;

    private function __construct(
        private readonly CategoryId $id,
        private readonly ?CategoryId $parentId,
        private CategoryName $name,
        private readonly CategorySlug $slug,
        private readonly int $depth,
    ) {}

    public static function root(CategoryId $id, CategoryName $name, CategorySlug $slug): self
    {
        return new self($id, null, $name, $slug, 0);
    }

    /**
     * Takes the parent rather than its id, because the new depth is the
     * parent's plus one and that is not something a caller should be trusted
     * to compute.
     *
     * @throws InvalidCategory
     */
    public static function under(self $parent, CategoryId $id, CategoryName $name, CategorySlug $slug): self
    {
        if ($parent->depth >= self::MAX_DEPTH) {
            throw InvalidCategory::tooDeep(self::MAX_DEPTH);
        }

        if ($parent->id->equals($id)) {
            throw InvalidCategory::cannotBeItsOwnParent();
        }

        return new self($id, $parent->id(), $name, $slug, $parent->depth + 1);
    }

    /**
     * The name changes; the slug does not. A link that was printed somewhere
     * keeps working, which is the whole reason the two are separate values.
     */
    public function rename(CategoryName $name): void
    {
        $this->name = $name;
    }

    public function isRoot(): bool
    {
        return !$this->parentId instanceof CategoryId;
    }

    public function canHaveChildren(): bool
    {
        return $this->depth < self::MAX_DEPTH;
    }

    public function id(): CategoryId
    {
        return $this->id;
    }

    public function parentId(): ?CategoryId
    {
        return $this->parentId;
    }

    public function name(): CategoryName
    {
        return $this->name;
    }

    public function slug(): CategorySlug
    {
        return $this->slug;
    }

    public function depth(): int
    {
        return $this->depth;
    }
}
