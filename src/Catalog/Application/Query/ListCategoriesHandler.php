<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Domain\Model\Category;
use App\Catalog\Domain\Repository\CategoryRepository;

/**
 * The first query handler in the project, and deliberately a thin one: it
 * returns aggregates, which a read side is not supposed to do for long.
 *
 * It is honest while the read is "all of a small tree" and the write model is
 * the only model there is. The moment a listing needs a lot count, or a
 * translation, or anything the aggregate does not hold, this stops being a
 * repository call and becomes a projection — and that is a different file, not
 * a bigger one.
 */
final readonly class ListCategoriesHandler
{
    public function __construct(private CategoryRepository $categories) {}

    /**
     * @return list<Category>
     */
    public function __invoke(ListCategories $query): array
    {
        return $this->categories->all();
    }
}
