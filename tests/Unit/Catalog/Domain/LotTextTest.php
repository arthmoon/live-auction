<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Domain;

use App\Catalog\Domain\Model\LotDescription;
use App\Catalog\Domain\Model\LotTitle;
use App\Catalog\Domain\Model\RejectionReason;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LotTitle::class)]
#[CoversClass(LotDescription::class)]
#[CoversClass(RejectionReason::class)]
final class LotTextTest extends TestCase
{
    public function testATitleIsCollapsed(): void
    {
        self::assertSame('A good title', LotTitle::fromString("  A   good \n title  ")->value);
        self::assertSame('A good title', (string) LotTitle::fromString('A good title'));
    }

    public function testATitleTooShortIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least 8 characters');

        LotTitle::fromString(str_repeat('a', LotTitle::MIN_LENGTH - 1));
    }

    public function testExactlyTheShortestTitleIsAccepted(): void
    {
        $value = str_repeat('a', LotTitle::MIN_LENGTH);

        self::assertSame($value, LotTitle::fromString($value)->value);
    }

    public function testATitleTooLongIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at most 200 characters');

        LotTitle::fromString(str_repeat('a', LotTitle::MAX_LENGTH + 1));
    }

    public function testExactlyTheLongestTitleIsAccepted(): void
    {
        $value = str_repeat('a', LotTitle::MAX_LENGTH);

        self::assertSame($value, LotTitle::fromString($value)->value);
    }

    /**
     * Two hundred Cyrillic letters are four hundred bytes. The limit is about
     * what a person reads, not about storage.
     */
    public function testATitleIsMeasuredInCharacters(): void
    {
        $value = str_repeat('я', LotTitle::MAX_LENGTH);
        self::assertSame(400, \strlen($value), 'The fixture only proves anything if these are multi-byte.');

        self::assertSame($value, LotTitle::fromString($value)->value);
    }

    public function testTwoTitlesWithTheSameTextAreTheSameTitle(): void
    {
        self::assertTrue(LotTitle::fromString('A good title')->equals(LotTitle::fromString('A  good  title')));
        self::assertFalse(LotTitle::fromString('A good title')->equals(LotTitle::fromString('Another title')));
    }

    /**
     * Trimmed but not collapsed, unlike a title: paragraphs are meaning in a
     * description, and squashing them would rewrite what the seller wrote.
     */
    public function testADescriptionKeepsItsParagraphs(): void
    {
        $value = "First paragraph here.\n\nSecond paragraph here.";

        self::assertSame($value, LotDescription::fromString("  {$value}  ")->value);
        self::assertSame($value, (string) LotDescription::fromString($value));
    }

    public function testADescriptionTooShortIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least 20 characters');

        LotDescription::fromString(str_repeat('a', LotDescription::MIN_LENGTH - 1));
    }

    public function testADescriptionTooLongIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at most 20000 characters');

        LotDescription::fromString(str_repeat('a', LotDescription::MAX_LENGTH + 1));
    }

    public function testExactlyTheLongestDescriptionIsAccepted(): void
    {
        $value = str_repeat('a', LotDescription::MAX_LENGTH);

        self::assertSame($value, LotDescription::fromString($value)->value);
    }

    /**
     * At the top of the range, not the bottom: a lower bound in bytes lets
     * multi-byte text through, so only the upper one can tell strlen from
     * mb_strlen.
     */
    public function testADescriptionIsMeasuredInCharacters(): void
    {
        $value = str_repeat('я', LotDescription::MAX_LENGTH);
        self::assertSame(40000, \strlen($value), 'The fixture only proves anything if these are multi-byte.');

        self::assertSame($value, LotDescription::fromString($value)->value);
    }

    public function testAReasonIsMeasuredInCharacters(): void
    {
        $value = str_repeat('я', RejectionReason::MAX_LENGTH);
        self::assertSame(4000, \strlen($value), 'The fixture only proves anything if these are multi-byte.');

        self::assertSame($value, RejectionReason::fromString($value)->value);
    }

    /**
     * A rejection the seller cannot act on comes back unchanged, so "no" is
     * not an answer this endpoint accepts.
     */
    public function testAReasonTooShortIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least 10 characters');

        RejectionReason::fromString('no');
    }

    public function testAReasonIsKeptAsWritten(): void
    {
        $value = 'The photographs do not show the damage described.';

        self::assertSame($value, RejectionReason::fromString("  {$value} ")->value);
        self::assertSame($value, (string) RejectionReason::fromString($value));
    }

    public function testAReasonTooLongIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at most 2000 characters');

        RejectionReason::fromString(str_repeat('a', RejectionReason::MAX_LENGTH + 1));
    }

    public function testExactlyTheLongestReasonIsAccepted(): void
    {
        $value = str_repeat('a', RejectionReason::MAX_LENGTH);

        self::assertSame($value, RejectionReason::fromString($value)->value);
    }

    public function testExactlyTheShortestReasonIsAccepted(): void
    {
        $value = str_repeat('a', RejectionReason::MIN_LENGTH);

        self::assertSame($value, RejectionReason::fromString($value)->value);
    }

    public function testExactlyTheShortestDescriptionIsAccepted(): void
    {
        $value = str_repeat('a', LotDescription::MIN_LENGTH);

        self::assertSame($value, LotDescription::fromString($value)->value);
    }
}
