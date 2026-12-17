<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Domain\Exception\SlugAlreadyTaken;
use App\Catalog\Domain\Model\Category;
use App\Catalog\Domain\Model\CategoryId;
use App\Catalog\Domain\Model\CategoryName;
use App\Catalog\Domain\Model\CategorySlug;
use App\Catalog\Domain\Repository\CategoryRepository;

final readonly class CreateCategoryHandler
{
    public function __construct(private CategoryRepository $categories) {}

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
            : Category::under($this->categories->get(CategoryId::fromString($command->parentId)), $id, $name, $slug);

        $this->categories->save($category);

        return $id;
    }
}
