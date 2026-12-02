<?php

namespace Tests\Unit;

use App\Enums\PostSewingOperation;
use App\Support\PostSewingTime;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ValueError;

class PostSewingTimeTest extends TestCase
{
    public function testEmptyHasNoTime(): void
    {
        $time = PostSewingTime::empty();

        $this->assertSame(0, $time->total());
        $this->assertSame(0, $time->get(PostSewingOperation::Packaging));
    }

    public function testWithSumsOperations(): void
    {
        $time = PostSewingTime::empty()
            ->with(PostSewingOperation::Fittings, 120)
            ->with(PostSewingOperation::Packaging, 30);

        $this->assertSame(150, $time->total());
        $this->assertSame(120, $time->get(PostSewingOperation::Fittings));
    }

    public function testWithOverwritesSameOperation(): void
    {
        $time = PostSewingTime::empty()
            ->with(PostSewingOperation::Fittings, 120)
            ->with(PostSewingOperation::Fittings, 45);

        $this->assertSame(45, $time->total());
    }

    public function testWithDoesNotChangeOriginal(): void
    {
        $original = PostSewingTime::empty()->with(PostSewingOperation::Pressing, 20);
        $changed = $original->with(PostSewingOperation::Pressing, 60);

        $this->assertSame(20, $original->total());
        $this->assertSame(60, $changed->total());
    }

    public function testFromArrayReadsOperationKeys(): void
    {
        $time = PostSewingTime::fromArray(["pressing" => 60, "packaging" => 30]);

        $this->assertSame(90, $time->total());
        $this->assertSame(60, $time->get(PostSewingOperation::Pressing));
    }

    public function testUnknownOperationKeyIsRejected(): void
    {
        $this->expectException(ValueError::class);

        PostSewingTime::fromArray(["cutting" => 60]);
    }

    public function testNegativeMinutesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PostSewingTime::empty()->with(PostSewingOperation::Packaging, -1);
    }

    public function testNonIntegerMinutesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PostSewingTime::fromArray(["packaging" => 30.5]);
    }

    public function testToArrayListsEveryOperation(): void
    {
        $time = PostSewingTime::empty()->with(PostSewingOperation::Embroidery, 15);

        $expected = [
            "fittings" => 0,
            "pressing" => 0,
            "logo_printing" => 0,
            "embroidery" => 15,
            "packaging" => 0
        ];

        $this->assertSame($expected, $time->toArray());
        $this->assertSame($expected, $time->jsonSerialize());
    }

}
