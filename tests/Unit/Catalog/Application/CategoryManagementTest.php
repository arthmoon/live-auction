<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Command\CreateCategory;
use App\Catalog\Application\Command\CreateCategoryHandler;
use App\Catalog\Application\Command\RenameCategory;
use App\Catalog\Application\Command\RenameCategoryHandler;
use App\Catalog\Application\Query\ListCategories;
use App\Catalog\Application\Query\ListCategoriesHandler;
use App\Catalog\Domain\Exception\CategoryNotFound;
use App\Catalog\Domain\Exception\InvalidCategory;
use App\Catalog\Domain\Exception\SlugAlreadyTaken;
use App\Catalog\Domain\Model\Category;
use App\Catalog\Domain\Model\CategoryId;
use App\Tests\Support\Catalog\InMemoryCategoryRepository;
use App\Tests\Support\Catalog\InMemoryLotRepository;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CreateCategoryHandler::class)]
#[CoversClass(RenameCategoryHandler::class)]
#[CoversClass(ListCategoriesHandler::class)]
#[CoversClass(CreateCategory::class)]
#[CoversClass(RenameCategory::class)]
#[CoversClass(ListCategories::class)]
#[CoversClass(SlugAlreadyTaken::class)]
#[CoversClass(CategoryNotFound::class)]
final class CategoryManagementTest extends TestCase
{
    private InMemoryCategoryRepository $categories;

    private CreateCategoryHandler $create;

    private RenameCategoryHandler $rename;

    private ListCategoriesHandler $list;

    protected function setUp(): void
    {
        $this->categories = new InMemoryCategoryRepository();
        $this->create = new CreateCategoryHandler($this->categories, new InMemoryLotRepository());
        $this->rename = new RenameCategoryHandler($this->categories);
        $this->list = new ListCategoriesHandler($this->categories);
    }

    public function testASlugIsDerivedWhenNoneIsGiven(): void
    {
        $id = ($this->create)(new CreateCategory('Fine Art'));

        self::assertSame('fine-art', $this->categories->get($id)->slug()->value);
    }

    public function testAGivenSlugWins(): void
    {
        $id = ($this->create)(new CreateCategory('Fine Art', '', 'art'));

        self::assertSame('art', $this->categories->get($id)->slug()->value);
    }

    public function testACategoryCanBeCreatedUnderAnother(): void
    {
        $parent = ($this->create)(new CreateCategory('Watches'));

        $child = ($this->create)(new CreateCategory('Wristwatches', $parent->value));

        self::assertSame($parent->value, $this->categories->get($child)->parentId()?->value);
        self::assertSame(1, $this->categories->get($child)->depth());
    }

    public function testTwoCategoriesCannotShareAnAddress(): void
    {
        ($this->create)(new CreateCategory('Fine Art'));

        $this->expectException(SlugAlreadyTaken::class);
        $this->expectExceptionMessage('"fine-art" is already in use');

        // A different name that derives the same slug, which is how this
        // actually happens rather than by typing the same name twice.
        ($this->create)(new CreateCategory('Fine  Art'));
    }

    public function testAFourthLevelIsRefusedByTheHandlerToo(): void
    {
        $first = ($this->create)(new CreateCategory('Watches'));
        $second = ($this->create)(new CreateCategory('Wristwatches', $first->value));
        $third = ($this->create)(new CreateCategory('Chronographs', $second->value));

        $this->expectException(InvalidCategory::class);

        ($this->create)(new CreateCategory('Flyback', $third->value));
    }

    public function testCreatingUnderSomethingThatIsNotThereIsRefused(): void
    {
        $missing = CategoryId::generate();

        $this->expectException(CategoryNotFound::class);
        // The id is in the message because this one is for the log and for
        // whoever is debugging a broken import, not for a stranger.
        $this->expectExceptionMessage('No category with id ' . $missing->value . '.');

        ($this->create)(new CreateCategory('Orphan', $missing->value));
    }

    public function testNothingIsStoredWhenTheNameIsRefused(): void
    {
        try {
            ($this->create)(new CreateCategory('   '));
            self::fail('An empty name is not a name.');
        } catch (InvalidArgumentException) {
            // Expected.
        }

        self::assertSame(0, $this->categories->count());
    }

    public function testRenamingKeepsTheAddress(): void
    {
        $id = ($this->create)(new CreateCategory('Watches'));

        ($this->rename)(new RenameCategory($id->value, 'Watches & Clocks'));

        self::assertSame('Watches & Clocks', $this->categories->get($id)->name()->value);
        self::assertSame('watches', $this->categories->get($id)->slug()->value);
    }

    public function testRenamingSomethingThatIsNotThereIsRefused(): void
    {
        $this->expectException(CategoryNotFound::class);

        ($this->rename)(new RenameCategory(CategoryId::generate()->value, 'Anything'));
    }

    /**
     * The listing is built in one pass by whoever draws the tree, which only
     * works if a parent is always in hand before its children.
     */
    public function testTheListingPutsParentsBeforeChildren(): void
    {
        $watches = ($this->create)(new CreateCategory('Watches'));
        ($this->create)(new CreateCategory('Wristwatches', $watches->value));
        ($this->create)(new CreateCategory('Art'));

        $depths = array_map(
            static fn(Category $category): int => $category->depth(),
            ($this->list)(new ListCategories()),
        );

        self::assertSame([0, 0, 1], $depths);
    }

    public function testTheListingIsAlphabeticalWithinALevel(): void
    {
        ($this->create)(new CreateCategory('Watches'));
        ($this->create)(new CreateCategory('Art'));
        ($this->create)(new CreateCategory('Jewellery'));

        $names = array_map(
            static fn(Category $category): string => $category->name()->value,
            ($this->list)(new ListCategories()),
        );

        self::assertSame(['Art', 'Jewellery', 'Watches'], $names);
    }
}
