<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Support;

use Inferno\Tests\Support\HtmlChecker;
use PHPUnit\Framework\TestCase;

/** The checker every integration test runs on the pages it receives. */
final class HtmlCheckerTest extends TestCase
{
    public function testACleanPageHasNoProblems(): void
    {
        self::assertSame([], HtmlChecker::problems(<<<'HTML'
            <!doctype html><html lang="en"><body>
            <label for="q">Search</label><input id="q" name="q">
            <label>Remember me <input type="checkbox" name="remember"></label>
            <input type="hidden" name="_token" value="x"><input type="submit">
            <button type="button" aria-label="Close"><svg aria-hidden="true"></svg></button>
            <button type="button" popovertarget="menu">Menu</button><div id="menu" popover></div>
            <a href="/"><img src="/logo.png" alt="Home"></a>
            <input name="code" aria-describedby="hint" title="Code"><p id="hint">Six digits</p>
            </body></html>
            HTML));
    }

    public function testBrokenIdsReferencesAndUnnamedControlsAreReported(): void
    {
        $problems = HtmlChecker::problems(<<<'HTML'
            <!doctype html><html lang="en"><body>
            <p id="twice"></p><p id="twice"></p>
            <label for="missing">Name</label>
            <input name="code" aria-describedby="hint gone">
            <p id="hint"></p>
            <button type="button"><svg aria-hidden="true"></svg></button>
            <a href="/x"></a>
            <select name="sort"><option>New</option></select>
            </body></html>
            HTML);

        $text = implode("\n", $problems);
        self::assertStringContainsString('id "twice" is used more than once', $text);
        self::assertStringContainsString('for="missing" points to no element', $text);
        self::assertStringContainsString('aria-describedby names "gone"', $text);
        self::assertStringNotContainsString('names "hint"', $text);
        self::assertSame(4, substr_count($text, 'no accessible name'), $text); // input, button, link, select
    }
}
