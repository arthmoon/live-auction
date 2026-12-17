<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Domain\Exception\LotRejected;
use App\Catalog\Domain\Exception\SlugAlreadyTaken;
use App\Catalog\Domain\Model\Category;
use App\Catalog\Domain\Model\CategoryId;
use App\Catalog\Domain\Model\CategoryName;
use App\Catalog\Domain\Model\CategorySlug;
use App\Catalog\Domain\Repository\CategoryRepository;
use App\Catalog\Domain\Repository\LotRepository;

final readonly class CreateCategoryHandler
{
    public function __construct(
        private CategoryRepository $categories,
        private LotRepository $lots,
    ) {}

    public function __invoke(CreateCategory $command): CategoryId
    {
        $name = CategoryName::fromString($command->name);
        $slug = '' === $command->slug
            ? CategorySlug::fromName($name)
            : CategorySlug::fromString($command->slug);

        // A courtesy check, not the guarantee: two requests can both pass it,
        // and the unique index is what actually decides. Same arrangement as
        // registration in Identity.
        if ($this->categories->existsWithSlug($slug)) {
            throw SlugAlreadyTaken::for($slug);
        }

        $id = CategoryId::generate();

        $category = '' === $command->parentId
            ? Category::root($id, $name, $slug)
            : Category::under($this->parentOf($command->parentId), $id, $name, $slug);

        $this->categories->save($category);

        return $id;
    }

    /**
     * The other half of "a lot hangs on a category with no children": a
     * category that holds lots must not gain one. Without this the rule holds
     * only at the moment a lot is filed, and the first reorganisation of the
     * catalogue breaks it silently.
     *
     * @throws LotRejected
     */
    private function parentOf(string $parentId): Category
    {
        $parent = $this->categories->get(CategoryId::fromString($parentId));

        if ($this->lots->hasAnyIn($parent->id())) {
            throw LotRejected::categoryHasChildren();
        }

        return $parent;
    }
}
