<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Session;

use Inferno\Session\Session;
use PHPUnit\Framework\TestCase;

final class SessionTest extends TestCase
{
    public function testFlashedValuesLastForOneRequest(): void
    {
        $first = Session::start();
        $first->flash('toast', 'Saved.');
        self::assertNull($first->flashed('toast'), 'meant for the next request');

        $second = self::next($first);
        self::assertSame('Saved.', $second->flashed('toast'));
        self::assertNull(self::next($second)->flashed('toast'));
    }

    public function testARequestThatShowsNothingPassesThemOn(): void
    {
        $first = Session::start();
        $first->flash('toast', 'Saved.');
        $first->flash('notice', 'Please log in.');

        // It leads to another page, and has something of its own to say.
        $second = self::next($first);
        $second->flash('notice', 'Please confirm.');
        $second->reflash();

        $third = self::next($second);
        self::assertSame(['Saved.', 'Please confirm.'], [$third->flashed('toast'), $third->flashed('notice')]);
        self::assertNull(self::next($third)->flashed('toast'));
    }

    private static function next(Session $session): Session
    {
        return new Session($session->token, $session->all(), isNew: false);
    }
}
