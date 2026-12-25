<?php

declare(strict_types=1);

namespace Inferno\Console;

use Inferno\Forum\Fields\FieldType;

/** The demo's marketplace: a forum that asks about its threads, and some offers. */
final class DemoMarket
{
    public const string FORUM = 'Marketplace';
    public const string DESCRIPTION = 'Things looking for a new home. Please say what you ask for them and where they are.';

    /**
     * What the forum asks: title, hint, type, unit, decimals, required, in
     * lists, options.
     *
     * @var list<array{string, string, FieldType, string, int, bool, bool, list<string>}>
     */
    public const array FIELDS = [
        ['Price', 'Leave it empty to give something away.', FieldType::Number, '€', 2, false, true, []],
        ['Condition', '', FieldType::Choice, '', 0, true, true, ['New', 'Like new', 'Used', 'For spares']],
        ['Delivery', '', FieldType::Choices, '', 0, false, true, ['Pick-up', 'By post']],
        ['Place', 'The town is enough, please do not post your address.', FieldType::Text, '', 0, false, true, []],
        ['Available until', '', FieldType::Date, '', 0, false, false, []],
        ['More about it', 'For example the page of its maker.', FieldType::Url, '', 0, false, false, []],
    ];

    /**
     * Oldest first: author, title, text, and what it says to the fields in
     * their order (options by position, a date as days from now).
     *
     * @var list<array{string, string, string, array{string, list<int>, list<int>, string, int, string}}>
     */
    public const array OFFERS = [
        ['Kenji', 'Mechanical keyboard, brown switches', "Two years old, all keys work. I moved on to something quieter, as my flatmate asked me to.\n\n- Layout: ISO, 75 %\n- Cable: included, 1.5 m\n- Keycap puller: also included", ['65', [2], [1], 'Leipzig', 0, 'https://example.com/keyboards/75']],
        ['Zoë Lindqvist', 'Oak shelf, 180 cm', 'Solid oak, four boards, a few marks on the lowest one. It has to leave before we move, so make me an offer.', ['120', [2], [0], 'Göteborg', 21, '']],
        ['Nadia', 'Film camera with a 50 mm lens', "The light meter was checked in spring and the shutter is right at every speed. Comes with a strap and two rolls of film.\n\nSample pictures on request.", ['149.90', [1], [0, 1], 'Bristol', 0, '']],
        ['Jonas', 'Box of old computer magazines', 'About sixty issues from 1994 to 1999. Free to whoever carries them down the stairs with me.', ['', [2], [0], 'Hamburg', 30, '']],
        ['Mira Okafor', 'E-reader, display broken', 'Fell off a balcony. The board and the battery are fine, the display is not.', ['12.50', [3], [1], 'Leipzig', 0, '']],
    ];
}
