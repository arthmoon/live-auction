<?php

declare(strict_types=1);

namespace App\Catalog\Domain\Repository;

use App\Catalog\Domain\Exception\CategoryNotFound;
use App\Catalog\Domain\Model\Category;
use App\Catalog\Domain\Model\CategoryId;
use App\Catalog\Domain\Model\CategorySlug;

interface CategoryRepository
{
    public function save(Category $category): void;

    /**
     * @throws CategoryNotFound
     */
    public function get(CategoryId $id): Category;

    public function findBySlug(CategorySlug $slug): ?Category;

    /**
     * Separate from findBySlug for the same reason as in Identity: asking
     * "does this exist" should not load an aggregate, and the answer is a race
     * either way — the unique index is what actually decides.
     */
    public function existsWithSlug(CategorySlug $slug): bool;

    /**
     * Whether this category has any children.
     *
     * Asked before a lot is filed here: a lot hangs on a category with no
     * sub-categories, which is a different rule from "a lot hangs on the
     * deepest level" and the reason the tree does not have to be three deep
     * everywhere.
     */
    public function hasChildren(CategoryId $id): bool;

    /**
     * The whole tree, ordered so that a parent always comes before its
     * children.
     *
     * Three levels at most and a catalogue of this size means the whole thing
     * fits in one query and one pass. A recursive CTE would be the answer to a
     * depth we have ruled out.
     *
     * @return list<Category>
     */
    public function all(): array;
}
