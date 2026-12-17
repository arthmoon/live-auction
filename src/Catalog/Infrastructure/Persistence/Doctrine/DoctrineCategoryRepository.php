<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine;

use App\Catalog\Domain\Exception\CategoryNotFound;
use App\Catalog\Domain\Model\Category;
use App\Catalog\Domain\Model\CategoryId;
use App\Catalog\Domain\Model\CategorySlug;
use App\Catalog\Domain\Repository\CategoryRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Category>
 */
final class DoctrineCategoryRepository extends ServiceEntityRepository implements CategoryRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Category::class);
    }

    public function save(Category $category): void
    {
        $em = $this->getEntityManager();
        $em->persist($category);
        $em->flush();
    }

    public function get(CategoryId $id): Category
    {
        return $this->find($id) ?? throw CategoryNotFound::withId($id);
    }

    public function findBySlug(CategorySlug $slug): ?Category
    {
        return $this->findOneBy(['slug' => $slug]);
    }

    public function existsWithSlug(CategorySlug $slug): bool
    {
        return 0 < (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->where('c.slug = :slug')
            ->setParameter('slug', $slug, 'catalog_category_slug')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function all(): array
    {
        /** @var list<Category> $categories */
        $categories = $this->createQueryBuilder('c')
            // Depth first, so a parent is always in hand before its children
            // and the caller can build the tree in one pass. Then by name,
            // because a catalogue ordered by insertion time is a catalogue
            // nobody can find anything in.
            ->orderBy('c.depth', 'ASC')
            ->addOrderBy('c.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $categories;
    }
}
