<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Forum\Fields;

use Inferno\Forum\Fields\FieldInput;
use Inferno\Forum\Fields\FieldType;
use Inferno\Forum\Fields\ThreadField;
use Inferno\Forum\Fields\ThreadFieldFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ThreadFieldFilterTest extends TestCase
{
    #[DataProvider('numbers')]
    public function testNumbersAreReadAsPeopleWriteThem(string $typed, ?string $number): void
    {
        self::assertSame($number, FieldInput::number($typed));
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function numbers(): iterable
    {
        yield 'whole' => ['25', '25'];
        yield 'a point' => ['49.90', '49.9'];
        yield 'a comma' => ['49,90', '49.9'];
        yield 'nothing after the point' => ['3.00', '3'];
        yield 'zeros before' => ['007', '7'];
        yield 'only zeros' => ['000', '0'];
        yield 'less than nothing' => ['-4.5', '-4.5'];
        yield 'less than nothing, but nothing' => ['-0,0', '0'];
        yield 'thousands with spaces' => ["1\u{202F}250\u{A0}000", '1250000'];
        // 1.250,00 is a thousand here and one and a quarter there: neither is guessed.
        yield 'both signs' => ['1.250,00', null];
        yield 'two commas' => ['1,250,000', null];
        yield 'a word' => ['cheap', null];
        yield 'an exponent' => ['1e9', null];
        yield 'nothing' => ['', null];
        yield 'too long' => ['1234567890123', null];
        yield 'a line after it' => ["25\n", null];
    }

    public function testDaysHaveToExist(): void
    {
        self::assertSame('2028-02-29', FieldInput::date('2028-02-29'));
        self::assertNull(FieldInput::date('2027-02-29'));
        self::assertNull(FieldInput::date('29.02.2028'));
        self::assertSame(20_280_229.0, FieldInput::comparable(FieldType::Date, '2028-02-29'));
    }

    public function testANumberReturnsToItsInputWithAllDecimalPlaces(): void
    {
        $price = $this->field(1, FieldType::Number, decimals: 2);
        self::assertSame(['49.90', '49.95', '49', '49,9', 'cheap', ''], array_map($price->inputText(...), ['49.9', '49.95', '49', '49,9', 'cheap', '']));
        self::assertSame('0.01', $price->step());
        self::assertSame('v1.2', $this->field(2, FieldType::Text, decimals: 3)->inputText('v1.2'));
    }

    public function testAFilterTakesWhatItsFieldsKnow(): void
    {
        $fields = [
            $this->field(1, FieldType::Number, decimals: 2),
            $this->field(2, FieldType::Choice, options: [4 => 'New', 7 => 'Used']),
            $this->field(3, FieldType::Date),
            $this->field(4, FieldType::Number, filterable: false),
        ];
        $filter = ThreadFieldFilter::from($fields, ['f1_from' => '10,50', 'f1_to' => 'cheap', 'f2' => '7', 'f3_from' => '2027-02-30', 'f4_from' => '1', 'f9' => '3', 'page' => '2']);
        self::assertTrue($filter->isActive());
        self::assertSame(['f1_from' => '10.5', 'f2' => '7'], $filter->query());
        self::assertSame(['10.5', '', '7'], array_map($filter->value(...), ['f1_from', 'f1_to', 'f2']));
        self::assertSame([1, 2, 3], array_map(static fn (ThreadField $field): int => $field->id, $filter->fields), 'Only fields to filter by are offered.');

        // An option of another field is none of this one's.
        self::assertFalse(ThreadFieldFilter::from($fields, ['f2' => '5'])->isActive());
        self::assertFalse(ThreadFieldFilter::from($fields, ['f2' => ['7'], 'f1_from' => ['x' => '1']])->isActive());
    }

    public function testARangeTheWrongWayRoundIsTurned(): void
    {
        $filter = ThreadFieldFilter::from([$this->field(1, FieldType::Number), $this->field(3, FieldType::Date)], ['f1_from' => '90', 'f1_to' => '20', 'f3_from' => '2027-12-01', 'f3_to' => '2027-01-31']);
        self::assertSame(['f1_from' => '20', 'f1_to' => '90', 'f3_from' => '2027-01-31', 'f3_to' => '2027-12-01'], $filter->query());
    }

    public function testAddressesThatSayMoreThanTheFilterAreUntidy(): void
    {
        $fields = [$this->field(1, FieldType::Number), $this->field(2, FieldType::Choice, options: [4 => 'New'])];
        $untidy = static fn (array $query): bool => ThreadFieldFilter::from($fields, $query)->isUntidy($query);
        self::assertFalse($untidy([]));
        self::assertFalse($untidy(['f1_from' => '20', 'f2' => '4', 'sort' => 'title']), 'Other parameters are not its business.');
        self::assertTrue($untidy(['f1_from' => '', 'f1_to' => '', 'f2' => '']), 'A form sends its empty inputs, too.');
        self::assertTrue($untidy(['f1_from' => '20,0']));
        self::assertTrue($untidy(['f2' => '5']));
    }

    /**
     * @param array<int, string> $options
     */
    private function field(int $id, FieldType $type, int $decimals = 0, bool $filterable = true, array $options = []): ThreadField
    {
        return new ThreadField($id, "Field {$id}", '', $type, '', $decimals, 100, false, true, $filterable, $id, $options, [5]);
    }
}
