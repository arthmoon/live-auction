<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity\Domain;

use App\Identity\Domain\Model\RecoveryCode;
use App\Identity\Domain\Model\RecoveryCodes;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(RecoveryCode::class)]
#[CoversClass(RecoveryCodes::class)]
final class RecoveryCodeTest extends TestCase
{
    public function testACodeIsTwentySixCharactersInGroupsOfFour(): void
    {
        $code = RecoveryCode::generate();

        self::assertMatchesRegularExpression('/^[0-9A-Z]{4}(-[0-9A-Z]{4}){5}-[0-9A-Z]{2}$/', $code->value);
        self::assertSame(26, \strlen(str_replace('-', '', $code->value)));
    }

    /**
     * The alphabet is Crockford's: no I, L, O or U. The first three are the
     * ones that are read two ways on paper; the fourth is there so that no
     * generated code can spell the obvious.
     */
    public function testGeneratedCodesAvoidTheAmbiguousLetters(): void
    {
        for ($i = 0; $i < 50; ++$i) {
            self::assertDoesNotMatchRegularExpression('/[ILOU]/', RecoveryCode::generate()->value);
        }
    }

    /**
     * Every character in the alphabet has to be reachable, or the code is
     * shorter in entropy than it looks and nothing says so. Two hundred codes
     * is five thousand draws: missing one particular character by chance is
     * not a number worth writing down.
     */
    public function testTheWholeAlphabetIsReachable(): void
    {
        $seen = [];
        for ($i = 0; $i < 200; ++$i) {
            foreach (str_split(str_replace('-', '', RecoveryCode::generate()->value)) as $character) {
                $seen[$character] = true;
            }
        }

        foreach (str_split('0123456789ABCDEFGHJKMNPQRSTVWXYZ') as $character) {
            self::assertArrayHasKey($character, $seen, 'This character can never appear in a code.');
        }
    }

    public function testTwoCodesAreNeverTheSame(): void
    {
        self::assertNotSame(RecoveryCode::generate()->value, RecoveryCode::generate()->value);
    }

    /**
     * Whatever the person typed has to reach the same hash, or the code they
     * were given stops being the code they have.
     */
    #[DataProvider('spellings')]
    public function testTypingItAnyWayReachesTheSameCode(string $typed, string $canonical): void
    {
        self::assertSame($canonical, RecoveryCode::fromString($typed)->value);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function spellings(): iterable
    {
        $canonical = '0123-4567-89AB-CDEF-GHJK-MNPQ-RS';

        yield 'as printed' => [$canonical, $canonical];
        yield 'no dashes' => ['0123456789ABCDEFGHJKMNPQRS', $canonical];
        yield 'lower case' => ['0123-4567-89ab-cdef-ghjk-mnpq-rs', $canonical];
        yield 'spaces instead of dashes' => ['0123 4567 89AB CDEF GHJK MNPQ RS', $canonical];
        yield 'O read for zero' => ['O123-4567-89AB-CDEF-GHJK-MNPQ-RS', $canonical];
        yield 'l read for one' => ['0l23-4567-89AB-CDEF-GHJK-MNPQ-RS', $canonical];
        yield 'I read for one' => ['0I23-4567-89AB-CDEF-GHJK-MNPQ-RS', $canonical];
    }

    /**
     * One character short, not nine: a length check is only worth anything at
     * its boundary, and a nine-character fixture would pass a rule that said
     * twenty-five.
     */
    public function testOneCharacterShortIsNotACode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A recovery code must be 26 base32 characters.');

        RecoveryCode::fromString(str_repeat('A', 25));
    }

    public function testOneCharacterTooLongIsNotACode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A recovery code must be 26 base32 characters.');

        RecoveryCode::fromString(str_repeat('A', 27));
    }

    public function testTheSetStartsWithEveryCodeUnused(): void
    {
        $codes = $this->ten();
        self::assertCount(RecoveryCodes::COUNT, $codes);
        $set = RecoveryCodes::issue($codes);

        self::assertSame(10, $set->total());
        self::assertSame(10, $set->remaining());
        self::assertTrue($set->hasUnused($codes[0]->hash()));
    }

    public function testSpendingACodeLeavesItInThePileWithItsTime(): void
    {
        $codes = $this->ten();
        self::assertCount(RecoveryCodes::COUNT, $codes);
        $at = new DateTimeImmutable('2026-12-17T09:00:00+00:00');

        $set = RecoveryCodes::issue($codes)->consume($codes[3]->hash(), $at);

        self::assertFalse($set->hasUnused($codes[3]->hash()));
        self::assertTrue($set->hasUnused($codes[4]->hash()));
        self::assertSame(9, $set->remaining());

        // Kept rather than deleted: "when was that used" is the first question
        // anyone asks after an account is taken over.
        self::assertSame(10, $set->total());
        self::assertContains('2026-12-17T09:00:00+00:00', $set->toArray());
    }

    public function testSpendingTheSameCodeTwiceChangesNothingTheSecondTime(): void
    {
        $codes = $this->ten();
        self::assertCount(RecoveryCodes::COUNT, $codes);
        $at = new DateTimeImmutable('2026-12-17T09:00:00+00:00');
        $later = new DateTimeImmutable('2026-12-18T09:00:00+00:00');

        $set = RecoveryCodes::issue($codes)->consume($codes[0]->hash(), $at);
        $again = $set->consume($codes[0]->hash(), $later);

        self::assertSame($set->toArray(), $again->toArray());
        self::assertSame(9, $again->remaining());
    }

    public function testTheSetSurvivesBeingWrittenDownAndReadBack(): void
    {
        $codes = $this->ten();
        self::assertCount(RecoveryCodes::COUNT, $codes);
        $set = RecoveryCodes::issue($codes)->consume($codes[1]->hash(), new DateTimeImmutable());

        $restored = RecoveryCodes::fromArray($set->toArray());

        self::assertSame($set->toArray(), $restored->toArray());
        self::assertSame(9, $restored->remaining());
    }

    public function testAnEmptySetHasNothingToSpend(): void
    {
        $set = RecoveryCodes::none();

        self::assertSame(0, $set->total());
        self::assertSame(0, $set->remaining());
        self::assertFalse($set->hasUnused(RecoveryCode::generate()->hash()));
    }

    /**
     * @return list<RecoveryCode>
     */
    private function ten(): array
    {
        $codes = [];
        for ($i = 0; $i < RecoveryCodes::COUNT; ++$i) {
            $codes[] = RecoveryCode::generate();
        }

        return $codes;
    }
}
