<?php

namespace Tests\Unit;

use App\Support\Import\OneC\OneCValue;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class OneCValueTest extends TestCase
{
    public function testDateLosesTwoThousandYears(): void
    {
        $date = OneCValue::date('4026-08-31 00:00:00.000');

        $this->assertSame('2026-08-31', $date->format('Y-m-d'));
    }

    public function testDateKeepsTime(): void
    {
        $date = OneCValue::date('4026-03-02 10:15:00.000');

        $this->assertSame('2026-03-02 10:15:00', $date->format('Y-m-d H:i:s'));
    }

    public function testEmptyDateOfOneCBecomesNull(): void
    {
        $this->assertNull(OneCValue::date('2001-01-01 00:00:00.000'));
    }

    public function testMissingDateBecomesNull(): void
    {
        $this->assertNull(OneCValue::date(null));
        $this->assertNull(OneCValue::date(''));
    }

    public function testRealDateOfYearTwoThousandOneIsNotTakenForEmpty(): void
    {
        $date = OneCValue::date('4001-01-01 00:00:00.000');

        $this->assertSame('2001-01-01', $date->format('Y-m-d'));
    }

    public function testStampShiftsDateForwardAndDropsDateSeparators(): void
    {
        $stamp = OneCValue::stamp(CarbonImmutable::parse('2026-04-01 00:00:00'));

        $this->assertSame('40260401 00:00:00', $stamp);
    }

    /**
     * Сторож формата: в этих двух проверках держится весь импорт из 1С.
     *
     * Дата с дефисами («4026-04-01 00:00:00») — рабочий запрос, который молча
     * возвращает ноль строк: datetime разбирается по языку сессии, а он
     * русский. Время без двоеточий («40260401 000000») SQL Server отвергает
     * ошибкой. Оба варианта уже были в коде, и ни один не виден в тесте на
     * равенство строк, если его однажды «упростят».
     */
    public function testStampKeepsFormatSqlServerUnderstands(): void
    {
        $stamp = OneCValue::stamp(CarbonImmutable::parse('2026-04-01 13:45:07'));

        $this->assertStringNotContainsString('-', $stamp);
        $this->assertStringContainsString(':', $stamp);
        $this->assertSame('40260401 13:45:07', $stamp);
    }

    public function testGuidBecomesHexString(): void
    {
        $raw = hex2bin('9a1f0c3d5e6b4a7c8d9e0f1a2b3c4d5e');

        $this->assertSame('9a1f0c3d5e6b4a7c8d9e0f1a2b3c4d5e', OneCValue::guid($raw));
    }

    public function testEmptyReferenceBecomesNull(): void
    {
        $this->assertNull(OneCValue::guid(hex2bin(OneCValue::EMPTY_GUID)));
        $this->assertNull(OneCValue::guid(null));
        $this->assertNull(OneCValue::guid(''));
    }

    public function testFlagIsReadFromByte(): void
    {
        $this->assertTrue(OneCValue::flag("\x01"));
        $this->assertFalse(OneCValue::flag("\x00"));
    }

    public function testMissingFlagIsFalse(): void
    {
        $this->assertFalse(OneCValue::flag(null));
        $this->assertFalse(OneCValue::flag(''));
    }

    public function testTextLosesPaddingAndDoubleSpaces(): void
    {
        $this->assertSame('И0000000348', OneCValue::text('И0000000348   '));
        $this->assertSame(
            'Костюм "Стриж-2" тк.ПШ р.44-46/158-164',
            OneCValue::text('  Костюм "Стриж-2" тк.ПШ  р.44-46/158-164 ')
        );
    }

    public function testMissingTextBecomesEmptyString(): void
    {
        $this->assertSame('', OneCValue::text(null));
    }

    public function testAmountBecomesFloat(): void
    {
        $this->assertSame(630.0, OneCValue::amount('630.00'));
        $this->assertSame(0.0, OneCValue::amount('0.00'));
    }

    public function testMissingAmountBecomesNull(): void
    {
        $this->assertNull(OneCValue::amount(null));
        $this->assertNull(OneCValue::amount(''));
    }
}
