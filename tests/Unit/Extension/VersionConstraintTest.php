<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Extension;

use Inferno\Extension\VersionConstraint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionConstraintTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function constraints(): iterable
    {
        yield 'caret' => ['^1.2', true];
        yield 'at least' => ['>=8.6', true];
        yield 'range' => ['>=1.0 <2.0', true];
        yield 'exact' => ['1.4.0', true];
        yield 'not' => ['!=1.2.3', true];
        yield 'pre-release' => ['>=1.0.0-beta.1', true];
        yield 'empty' => ['', false];
        yield 'tilde is not supported' => ['~1.0', false];
        yield 'space after the operator' => ['>= 1.0', false];
        yield 'wildcard' => ['1.x', false];
        yield 'words' => ['latest', false];
        yield 'operator alone' => ['^', false];
        yield 'or is not supported' => ['^1.0 || ^2.0', false];
    }

    #[DataProvider('constraints')]
    public function testRecognisesConstraints(string $constraint, bool $valid): void
    {
        self::assertSame($valid, VersionConstraint::isValid($constraint));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function versions(): iterable
    {
        yield 'caret allows the same major version' => ['1.9.9', '^1.2', true];
        yield 'caret starts at the version' => ['1.1.9', '^1.2', false];
        yield 'caret stops before the next major version' => ['2.0.0', '^1.2', false];
        yield 'caret before 1.0 stops at the next minor version' => ['0.3.0', '^0.2', false];
        yield 'caret before 1.0 allows patches' => ['0.2.7', '^0.2', true];
        yield 'short versions are whole releases' => ['8.6.0', '>=8.6', true];
        yield 'older than the minimum' => ['8.5.12', '>=8.6', false];
        yield 'inside a range' => ['1.5.0', '>=1.0 <2.0', true];
        yield 'at the end of a range' => ['2.0.0', '>=1.0 <2.0', false];
        yield 'exact' => ['1.4.0', '1.4', true];
        yield 'exact means exact' => ['1.4.1', '1.4', false];
        yield 'excluded' => ['1.2.3', '!=1.2.3', false];
        yield 'a pre-release comes before its release' => ['1.0.0-beta', '^1.0', false];
        yield 'not a version' => ['soon', '>=1.0', false];
        yield 'not a constraint' => ['1.0.0', 'any', false];
    }

    #[DataProvider('versions')]
    public function testChecksVersions(string $version, string $constraint, bool $satisfied): void
    {
        self::assertSame($satisfied, VersionConstraint::satisfies($version, $constraint));
    }

    public function testComparesVersions(): void
    {
        self::assertSame(0, VersionConstraint::compare('1.2', '1.2.0'));
        self::assertSame(1, VersionConstraint::compare('1.10.0', '1.9.0'));
        self::assertSame(-1, VersionConstraint::compare('1.0.0-beta', '1.0.0'));
        self::assertSame(-1, VersionConstraint::compare('0.9.0', '1.0.0'));
    }
}
