<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Catalog\Domain\Model\CategoryId;
use App\Catalog\Domain\Model\CategoryName;
use App\Catalog\Domain\Repository\CategoryRepository;

/**
 * Renaming only. There is no command to change a slug, because changing one
 * breaks every link that was ever printed or shared — and a catalogue whose
 * addresses move is a catalogue nobody can cite.
 */
final readonly class RenameCategoryHandler
{
    public function __construct(private CategoryRepository $categories) {}

    public function __invoke(RenameCategory $command): void
    {
        $category = $this->categories->get(CategoryId::fromString($command->categoryId));

        $category->rename(CategoryName::fromString($command->name));

        $this->categories->save($category);
    }
}
