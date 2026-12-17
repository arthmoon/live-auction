<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Command\ApproveLot;
use App\Catalog\Application\Command\ApproveLotHandler;
use App\Catalog\Application\Command\CreateCategory;
use App\Catalog\Application\Command\CreateCategoryHandler;
use App\Catalog\Application\Command\DraftLot;
use App\Catalog\Application\Command\DraftLotHandler;
use App\Catalog\Application\Command\RejectLot;
use App\Catalog\Application\Command\RejectLotHandler;
use App\Catalog\Application\Command\ReviseLot;
use App\Catalog\Application\Command\ReviseLotHandler;
use App\Catalog\Application\Command\SubmitLotForReview;
use App\Catalog\Application\Command\SubmitLotForReviewHandler;
use App\Catalog\Application\Command\WithdrawLot;
use App\Catalog\Application\Command\WithdrawLotHandler;
use App\Catalog\Domain\Exception\CategoryNotFound;
use App\Catalog\Domain\Exception\LotNotFound;
use App\Catalog\Domain\Exception\LotRejected;
use App\Catalog\Domain\Model\CategoryId;
use App\Catalog\Domain\Model\Lot;
use App\Catalog\Domain\Model\LotId;
use App\Catalog\Domain\Model\LotStatus;
use App\Catalog\Domain\Model\SellerId;
use App\Shared\Domain\Clock\FrozenClock;
use App\Tests\Support\Catalog\InMemoryCategoryRepository;
use App\Tests\Support\Catalog\InMemoryLotRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DraftLotHandler::class)]
#[CoversClass(ReviseLotHandler::class)]
#[CoversClass(SubmitLotForReviewHandler::class)]
#[CoversClass(ApproveLotHandler::class)]
#[CoversClass(RejectLotHandler::class)]
#[CoversClass(WithdrawLotHandler::class)]
#[CoversClass(CreateCategoryHandler::class)]
#[CoversClass(DraftLot::class)]
#[CoversClass(ReviseLot::class)]
#[CoversClass(SubmitLotForReview::class)]
#[CoversClass(ApproveLot::class)]
#[CoversClass(RejectLot::class)]
#[CoversClass(WithdrawLot::class)]
#[CoversClass(LotNotFound::class)]
final class LotLifecycleTest extends TestCase
{
    private const string NOW = '2026-12-17T09:00:00+00:00';

    private InMemoryLotRepository $lots;

    private InMemoryCategoryRepository $categories;

    private FrozenClock $clock;

    private DraftLotHandler $draft;

    private ReviseLotHandler $revise;

    private SubmitLotForReviewHandler $submit;

    private ApproveLotHandler $approve;

    private RejectLotHandler $reject;

    private WithdrawLotHandler $withdraw;

    private CreateCategoryHandler $createCategory;

    private string $sellerId;

    private string $categoryId;

    protected function setUp(): void
    {
        $this->lots = new InMemoryLotRepository();
        $this->categories = new InMemoryCategoryRepository();
        $this->clock = new FrozenClock(self::NOW);

        $this->draft = new DraftLotHandler($this->lots, $this->categories, $this->clock);
        $this->revise = new ReviseLotHandler($this->lots, $this->categories);
        $this->submit = new SubmitLotForReviewHandler($this->lots, $this->clock);
        $this->approve = new ApproveLotHandler($this->lots, $this->clock);
        $this->reject = new RejectLotHandler($this->lots, $this->clock);
        $this->withdraw = new WithdrawLotHandler($this->lots, $this->clock);
        $this->createCategory = new CreateCategoryHandler($this->categories, $this->lots);

        $this->sellerId = SellerId::generate()->value;
        $this->categoryId = ($this->createCategory)(new CreateCategory('Watches'))->value;
    }

    public function testASellerDraftsALot(): void
    {
        $id = ($this->draft)($this->aLot());

        $lot = $this->lots->get($id);
        self::assertSame(LotStatus::Draft, $lot->status());
        self::assertSame(self::NOW, $lot->createdAt()->format(DATE_RFC3339));
        self::assertSame(50000, $lot->startingPrice()->minorAmount());
    }

    /**
     * The whole reason the rule is "no children" rather than "deepest level":
     * a branch does not have to reach the bottom, but a lot may not hang on a
     * fork in it.
     */
    public function testALotCannotHangOnACategoryThatHasChildren(): void
    {
        ($this->createCategory)(new CreateCategory('Wristwatches', $this->categoryId));

        $this->expectException(LotRejected::class);
        $this->expectExceptionMessage('no sub-categories of its own');

        ($this->draft)($this->aLot());
    }

    /**
     * And the other half of it. Without this the rule holds at the moment a
     * lot is filed and breaks at the first reorganisation of the catalogue.
     */
    public function testACategoryThatHoldsLotsCannotGainAChild(): void
    {
        ($this->draft)($this->aLot());

        $this->expectException(LotRejected::class);
        $this->expectExceptionMessage('no sub-categories of its own');

        ($this->createCategory)(new CreateCategory('Wristwatches', $this->categoryId));
    }

    public function testACategoryThatIsNotThereIsNotACategory(): void
    {
        $this->expectException(CategoryNotFound::class);

        ($this->draft)($this->aLot(CategoryId::generate()->value));
    }

    public function testNothingIsStoredWhenThePriceIsRefused(): void
    {
        try {
            ($this->draft)(new DraftLot($this->sellerId, $this->categoryId, 'A perfectly good title', 'Long enough to be a description.', 0, 'EUR'));
            self::fail('A free lot is not a lot.');
        } catch (LotRejected) {
            // Expected.
        }

        self::assertSame(0, $this->lots->count());
    }

    public function testTheWholeRoundTrip(): void
    {
        $id = ($this->draft)($this->aLot());

        ($this->submit)(new SubmitLotForReview($id->value, $this->sellerId));
        self::assertSame(LotStatus::UnderReview, $this->lots->get($id)->status());

        ($this->reject)(new RejectLot($id->value, 'The photographs are too dark to judge.'));
        self::assertSame(LotStatus::Rejected, $this->lots->get($id)->status());

        ($this->revise)($this->aRevision($id));
        ($this->submit)(new SubmitLotForReview($id->value, $this->sellerId));
        ($this->approve)(new ApproveLot($id->value));

        self::assertSame(LotStatus::Approved, $this->lots->get($id)->status());
    }

    /**
     * Someone else's lot answers the way a missing one does: "forbidden" would
     * confirm that the lot is real, which is a question a competitor should not
     * be able to ask by trying ids.
     */
    public function testAnotherSellersLotIsSimplyNotThere(): void
    {
        $id = ($this->draft)($this->aLot());
        $stranger = SellerId::generate()->value;

        $this->expectException(LotNotFound::class);
        $this->expectExceptionMessage('No lot with id ' . $id->value . '.');

        ($this->submit)(new SubmitLotForReview($id->value, $stranger));
    }

    public function testAnotherSellersLotCannotBeEditedEither(): void
    {
        $id = ($this->draft)($this->aLot());

        $this->expectException(LotNotFound::class);

        ($this->revise)(new ReviseLot(
            $id->value,
            SellerId::generate()->value,
            $this->categoryId,
            'A rather better title',
            'A description that says more than the last one did.',
            60000,
            'EUR',
        ));
    }

    public function testASellerWithdrawsTheirOwn(): void
    {
        $id = ($this->draft)($this->aLot());

        ($this->withdraw)(new WithdrawLot($id->value, $this->sellerId));

        self::assertSame(LotStatus::Withdrawn, $this->lots->get($id)->status());
    }

    public function testASellerCannotWithdrawSomebodyElsesLot(): void
    {
        $id = ($this->draft)($this->aLot());

        $this->expectException(LotNotFound::class);

        ($this->withdraw)(new WithdrawLot($id->value, SellerId::generate()->value));
    }

    /**
     * A curator claims no ownership and needs none. Who may send this command
     * at all is settled at the edge, by the firewall.
     */
    public function testACuratorWithdrawsAnything(): void
    {
        $id = ($this->draft)($this->aLot());

        ($this->withdraw)(new WithdrawLot($id->value));

        self::assertSame(LotStatus::Withdrawn, $this->lots->get($id)->status());
    }

    public function testADecisionOnALotThatIsNotThereIsRefused(): void
    {
        $this->expectException(LotNotFound::class);

        ($this->approve)(new ApproveLot(LotId::generate()->value));
    }

    public function testTheReviewQueueIsOldestFirst(): void
    {
        $first = ($this->draft)($this->aLot());
        $second = ($this->draft)($this->aLot());

        ($this->submit)(new SubmitLotForReview($second->value, $this->sellerId));
        $this->clock->advance('1 hour');
        ($this->submit)(new SubmitLotForReview($first->value, $this->sellerId));

        $queue = array_map(
            static fn(Lot $lot): string => $lot->id()->value,
            $this->lots->findAwaitingReview(),
        );

        self::assertSame([$second->value, $first->value], $queue);
    }

    public function testASellerSeesOnlyTheirOwnLots(): void
    {
        ($this->draft)($this->aLot());
        ($this->draft)(new DraftLot(SellerId::generate()->value, $this->categoryId, 'Somebody elses title', 'Long enough to be a description.', 50000, 'EUR'));

        self::assertCount(1, $this->lots->findForSeller(SellerId::fromString($this->sellerId)));
    }

    private function aLot(?string $categoryId = null): DraftLot
    {
        return new DraftLot(
            $this->sellerId,
            $categoryId ?? $this->categoryId,
            'A perfectly good title',
            'Long enough to be a description.',
            50000,
            'EUR',
            75000,
        );
    }

    private function aRevision(LotId $id): ReviseLot
    {
        return new ReviseLot(
            $id->value,
            $this->sellerId,
            $this->categoryId,
            'A rather better title',
            'A description that says more than the last one did.',
            60000,
            'EUR',
        );
    }
}
