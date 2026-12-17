<?php

declare(strict_types=1);

namespace App\Tests\Support\Catalog;

use App\Catalog\Domain\Exception\CategoryNotFound;
use App\Catalog\Domain\Model\Category;
use App\Catalog\Domain\Model\CategoryId;
use App\Catalog\Domain\Model\CategorySlug;
use App\Catalog\Domain\Repository\CategoryRepository;

final class InMemoryCategoryRepository implements CategoryRepository
{
    /** @var array<string, Category> */
    private array $categories = [];

    public function save(Category $category): void
    {
        $this->categories[$category->id()->value] = $category;
    }

    public function get(CategoryId $id): Category
    {
        return $this->categories[$id->value] ?? throw CategoryNotFound::withId($id);
    }

    public function findBySlug(CategorySlug $slug): ?Category
    {
        foreach ($this->categories as $category) {
            if ($category->slug()->equals($slug)) {
                return $category;
            }
        }

        return null;
    }

    public function existsWithSlug(CategorySlug $slug): bool
    {
        return $this->findBySlug($slug) instanceof Category;
    }

    public function hasChildren(CategoryId $id): bool
    {
        return array_any($this->categories, fn(Category $category): bool => $category->parentId()?->equals($id) ?? false);
    }

    public function all(): array
    {
        $categories = array_values($this->categories);

        usort(
            $categories,
            static fn(Category $a, Category $b): int => [$a->depth(), $a->name()->value] <=> [$b->depth(), $b->name()->value],
        );

        return $categories;
    }

    public function count(): int
    {
        return \count($this->categories);
    }
}
