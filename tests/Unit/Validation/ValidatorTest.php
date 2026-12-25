<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Validation;

use Inferno\Http\Exception\ValidationException;
use Inferno\Tests\Support\UnitRuntime;
use Inferno\Validation\Field;
use Inferno\Validation\ValidInput;
use Inferno\Validation\Validator;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * Submitted forms come back with one type per rule, and reading a field
 * as another type is caught instead of being cast.
 */
final class ValidatorTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        UnitRuntime::boot(); // the translator the error messages come from
    }

    public function testEachRuleGivesItsType(): void
    {
        $input = Validator::validate([
            'title' => "  A title\u{0007} ",
            'about' => "line one\nline two",
            'email' => 'Member@Example.ORG',
            'site' => 'https://example.org/a b',
            'password' => ' secret ',
            'sort' => 'replies',
            'page' => '3',
            'remember' => 'on',
            'forums' => ['4', 'x', '4', 7],
        ], [
            'title' => Field::text()->required(),
            'about' => Field::textarea(),
            'email' => Field::email(),
            'site' => Field::url(),
            'password' => Field::secret(),
            'sort' => Field::choice(['last_post', 'replies']),
            'page' => Field::int()->min(1),
            'remember' => Field::bool(),
            'forums' => Field::intList(),
        ]);

        self::assertSame('A title', $input->string('title'));
        self::assertSame("line one\nline two", $input->string('about'));
        self::assertSame('member@example.org', $input->string('email'));
        self::assertSame('https://example.org/a%20b', $input->string('site'));
        self::assertSame(' secret ', $input->string('password'));
        self::assertSame('replies', $input->string('sort'));
        self::assertSame(3, $input->int('page'));
        self::assertTrue($input->bool('remember'));
        self::assertSame([4, 7], $input->ints('forums'));
    }

    public function testEmptyOptionalFieldsTakeTheirDefaults(): void
    {
        $input = Validator::validate(['note' => '   '], [
            'note' => Field::text(),
            'order' => Field::int()->default(10),
            'limit' => Field::int(),
            'style' => Field::choice(['plain', 'bold'])->default('plain'),
            'active' => Field::bool(),
            'groups' => Field::intList(),
        ]);

        self::assertSame('', $input->string('note'));
        self::assertSame(10, $input->int('order'));
        self::assertNull($input->intOrNull('limit'));
        self::assertSame(0, $input->int('limit'));
        self::assertSame('plain', $input->string('style'));
        self::assertFalse($input->bool('active'));
        self::assertSame([], $input->ints('groups'));
        self::assertSame(['note' => '', 'order' => 10, 'limit' => null, 'style' => 'plain', 'active' => false, 'groups' => []], $input->all());
    }

    public function testNumberKeysInTheInputAreIgnored(): void
    {
        $input = Validator::validate([0 => 'stray', 'title' => 'Kept'], ['title' => Field::text()]);

        self::assertSame(['title' => 'Kept'], $input->all());
    }

    public function testInvalidInputReportsEachFieldAndKeepsWhatWasSent(): void
    {
        try {
            Validator::validate(['title' => '', 'page' => 'two', 'other' => 'not a field'], [
                'title' => Field::text()->required(),
                'page' => Field::int(),
                'sort' => Field::choice(['a', 'b']),
            ]);
            self::fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            self::assertSame(['title', 'page'], array_keys($e->errors));
            self::assertSame(['title' => '', 'page' => 'two'], $e->input);
        }
    }

    public function testArraysAreRejectedForSingleValues(): void
    {
        $this->expectException(ValidationException::class);
        Validator::validate(['title' => ['a', 'b']], ['title' => Field::text()]);
    }

    public function testReadingAFieldThatWasNotValidatedIsAMistake(): void
    {
        $input = new ValidInput(['title' => 'A title']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The field "body" was not validated.');
        $input->string('body');
    }

    public function testReadingAFieldAsAnotherTypeIsAMistake(): void
    {
        $input = new ValidInput(['title' => 'A title', 'page' => 2, 'remember' => true, 'forums' => [1]]);

        foreach ([
            static fn (): mixed => $input->int('title'),
            static fn (): mixed => $input->string('page'),
            static fn (): mixed => $input->bool('page'),
            static fn (): mixed => $input->ints('remember'),
            static fn (): mixed => $input->string('forums'),
        ] as $read) {
            try {
                $read();
                self::fail('Expected a LogicException.');
            } catch (LogicException $e) {
                self::assertStringStartsWith('The field "', $e->getMessage());
            }
        }
    }
}
