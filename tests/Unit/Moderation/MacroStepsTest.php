<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Moderation;

use Inferno\Forum\SuggestionStatus;
use Inferno\Moderation\MacroSteps;
use PHPUnit\Framework\TestCase;

final class MacroStepsTest extends TestCase
{
    public function testStepsSurviveTheirStoredForm(): void
    {
        $steps = new MacroSteps(moveTo: 7, prefixId: 0, tags: ['solved', 'archive'], sticky: false, reply: 'Thanks {member}', locked: true);
        self::assertEquals($steps, MacroSteps::fromJson($steps->toJson()));
        self::assertSame('{"move_to":7,"prefix_id":0,"tags":["solved","archive"],"sticky":false,"reply":"Thanks {member}","locked":true}', $steps->toJson());
        self::assertFalse($steps->isEmpty());

        $answer = new MacroSteps(status: SuggestionStatus::Planned, reply: 'On our list.');
        self::assertEquals($answer, MacroSteps::fromJson($answer->toJson()));
        self::assertSame('{"status":"planned","reply":"On our list."}', $answer->toJson());
        self::assertFalse(new MacroSteps(status: SuggestionStatus::Done)->isEmpty());
    }

    public function testNothingStoredMeansNothingChanges(): void
    {
        self::assertTrue(new MacroSteps()->isEmpty());
        self::assertSame('[]', new MacroSteps()->toJson());
        self::assertEquals(new MacroSteps(), MacroSteps::fromJson('{}'));
        // Damaged or odd values do not become steps.
        self::assertEquals(new MacroSteps(), MacroSteps::fromJson('not json'));
        self::assertSame(0, MacroSteps::fromJson('{"move_to":-3}')->moveTo);
        self::assertNull(MacroSteps::fromJson('{"status":"brilliant"}')->status);
    }
}
