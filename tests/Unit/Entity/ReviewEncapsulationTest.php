<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Review;
use App\Entity\ReviewSetting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReviewEncapsulationTest extends TestCase
{
    /**
     * @return array<string, array{?string, bool}> stored value of the setting (null: no row), restricted
     */
    public static function valueProvider(): array
    {
        return [
            'no row stored' => [null, false],
            'empty value' => ['', false],
            '"0"' => ['0', false],
            '"1"' => ['1', true],
        ];
    }

    /**
     * As DefaultController::isEditorialStaffOfEveryPaper in the gpl (empty()), only a non-empty value other
     * than "0" restricts the editors (copy editors) to the papers they are assigned to.
     */
    #[DataProvider('valueProvider')]
    public function testOnlyANonEmptyValueOtherThanZeroRestricts(?string $value, bool $expected): void
    {
        $journal = $this->createPartialMock(Review::class, ['getSetting']);
        $journal->method('getSetting')->willReturnCallback(
            static fn(string $key): ?string => $key === ReviewSetting::ENCAPSULATE_EDITORS ? $value : null
        );

        self::assertSame($expected, $journal->isEncapsulated(ReviewSetting::ENCAPSULATE_EDITORS));
        self::assertFalse($journal->isEncapsulated(ReviewSetting::ENCAPSULATE_COPY_EDITORS));
    }
}
