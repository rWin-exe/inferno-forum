<?php

declare(strict_types=1);

namespace Inferno\Console;

/** Texts and cover images for the demo's article forum. */
final class DemoArticles
{
    public const string FORUM = 'Community Magazine';
    public const string DESCRIPTION = 'Longer reads by our members: reports, guides and things we learned.';

    /**
     * Oldest first: the author, title, teaser, cover (sky from, sky to, hills
     * from, hills to; null without one), what the cover shows, text, comments.
     *
     * @var list<array{string, string, string, ?list<array{int, int, int}>, string, string, list<array{string, string}>}>
     */
    public const array LIST = [
        [
            'Nadia', 'How to describe a picture you cannot see', '',
            null, '',
            "Most image descriptions I meet fall into one of two groups: a file name, or an essay. Neither helps me much. Here is what does, from someone who listens to web pages for a living.\n\n"
            . "Start with **why the picture is there**. A photo of a keyboard in a thread about switches needs the switches in its description. The same photo in a thread about tidy desks needs the desk.\n\n"
            . "Then say the one thing people would miss without it. If your diagram shows that requests drop at night, write that they drop at night. Nobody needs to hear the colour of the line.\n\n"
            . "And sometimes the best description is none at all. If a picture only makes the page prettier, leave the field empty, and my screen reader skips it. That is a kindness, not laziness.",
            [['Zoë Lindqvist', 'The part about why the picture is there changed how I write mine. Thank you!'], ['Mira Okafor', 'Printing this out and putting it next to my monitor.']],
        ],
        [
            'Jonas', 'Moving a forum with 2 million posts over a weekend',
            'We planned for a quiet Sunday. We got a full disk, a time zone from 1970 and a very good breakfast. What went wrong, what went right, and the checklist we wish we had had.',
            [[24, 32, 72], [232, 122, 94], [58, 48, 92], [18, 20, 44]], 'Dark hills under a red evening sky',
            "Two years ago the forum I help to run was still on software nobody dared to touch. Last month we moved it, all 2 million posts, in one weekend. This is the honest version of that story.\n\n"
            . "## Before the weekend\n\nWe rehearsed the import **four times** on a copy. The first run took 31 hours, the last one took six. Almost all of the difference came from two things: importing before creating the indexes, and reading rows in batches by their id.\n\n"
            . "```sql\nSELECT id, message FROM posts WHERE id > ? ORDER BY id LIMIT 1000;\n```\n\nWe also wrote down who does what, and when we would give up. *Giving up* sounds gloomy, but having the hour written down made everybody calmer.\n\n"
            . "## Saturday\n\nThe old board went read-only at eight. At ten the disk was full, because we had kept all four rehearsals. We deleted three of them and carried on.\n\n"
            . "### The time zone from 1970\n\nAround noon somebody noticed that a few hundred posts were written on 1 January 1970. They were imported from an even older forum in 2004, and their dates had been lost back then. We left them as they are. They are part of the history now.\n\n"
            . "## Sunday\n\nBreakfast. Then the old addresses: every link anyone ever posted to a thread should still work. We tested the thousand most visited ones with a script and fixed eleven.\n\n"
            . "## The checklist\n\n1. Rehearse until it is boring.\n2. Count everything twice, before and after.\n3. Keep the old board readable for a month.\n4. Tell people what will look different **before** they find out.\n5. Have breakfast.",
            [
                ['Theo.Grant', 'Point 3 saved us once. Somebody always finds the one thing that did not come along.'],
                ['Felix', 'Which tool did you use for checking the links?'],
                ['Jonas', 'Forty lines of shell and a long lunch. I will clean it up and post it.'],
                ['Søren', 'Six hours for 2 million posts is a good number. We are at nine with half of that.'],
            ],
        ],
        [
            'Theo.Grant', 'Three days on the ridge path, with a paper map',
            'No signal, no battery to worry about and one very determined goat. Why I leave my phone switched off when I walk, and what a paper map shows that a screen does not.',
            [[126, 178, 214], [250, 226, 186], [118, 146, 150], [38, 72, 74]], 'Green ridges fading into morning haze',
            "I make digital maps for a living, so people are surprised when they see me unfold a paper one. It is not nostalgia. A sheet of paper shows me the **whole valley at once**, and that changes how I decide where to go.\n\n"
            . "## Day one: up\n\nThe path starts behind the last house and does not waste time. After two hours the trees end, and with them the noise of the road. I marked our lunch place with a pencil. It is still there on the map, next to three others from earlier years.\n\n"
            . "## Day two: fog\n\nWe could see about twenty metres. With a screen, you follow the dot. With paper, you have to know where you are: count the streams, watch which way the slope falls, look at the compass more often than you like.\n\n> We were never lost. We were just not sure for a while.\n\nThat was when we met the goat. It had opinions about our sandwiches.\n\n"
            . "## Day three: down\n\nThe weather opened, and we saw the whole ridge we had walked through blind the day before. I spent an hour just comparing the map with the view.\n\n"
            . "## What I pack\n\n- The map, in a plastic sleeve, folded so that today is on the outside\n- A compass, and the habit of using it\n- A switched-off phone, for emergencies\n- One more sandwich than I need",
            [['Kenji', 'The extra sandwich is clearly for the goat.'], ['Lucía', 'I have never walked with a paper map. Which scale do you recommend for a beginner?'], ['Theo.Grant', '1:25,000. Two fingers are about a kilometre, and every wall is on it.']],
        ],
        [
            'Zoë Lindqvist', 'A month of drawing one small thing a day',
            'Thirty days, thirty postcards, one pencil. What happened when I stopped waiting for a good idea.',
            [[92, 62, 122], [246, 184, 160], [150, 92, 130], [62, 38, 78]], 'Violet hills in front of a pale pink sky',
            "The rule was simple: one drawing a day, on a postcard, with the same pencil, and never longer than fifteen minutes. The first week was dreadful. The second was fun. By the third I had stopped looking for ideas, because **everything on the table was one**.\n\n"
            . "What surprised me most is that the small format did the work for me. On a postcard there is no room for showing off. You draw the handle of the cup, not the kitchen.\n\n"
            . "I sent all thirty of them to friends. Two came back with a drawing on the other side, and that is why I will do it again in spring. If you want to join, tell me below, and I will put you on the list.",
            [['Priya_S', 'Count me in for spring!'], ['Ember', 'Me too. I can only draw cups, though.'], ['Zoë Lindqvist', 'Cups are perfect.']],
        ],
    ];

    /**
     * Hills under a low sun, drawn from four colours.
     *
     * @param list<array{int, int, int}> $colors
     * @return string a JPEG
     */
    public static function cover(array $colors, int $seed): string
    {
        [$width, $height] = [1600, 900];
        [$skyTop, $skyLow, $far, $near] = $colors;
        $image = imagecreatetruecolor($width, $height);
        for ($y = 0; $y < $height; $y++) {
            imageline($image, 0, $y, $width, $y, self::blend($skyTop, $skyLow, min(1.0, $y / ($height * 0.72))));
        }
        imageantialias($image, true);
        $sun = [(int) ($width * (0.25 + 0.17 * ($seed % 4))), (int) ($height * 0.44)];
        for ($glow = 5; $glow >= 0; $glow--) {
            $light = (int) imagecolorallocatealpha($image, 255, 240, 214, $glow === 0 ? 20 : 112 + $glow * 2);
            imagefilledellipse($image, $sun[0], $sun[1], 150 + $glow * 70, 150 + $glow * 70, $light);
        }
        for ($layer = 0; $layer < 5; $layer++) {
            $points = [0, $height];
            for ($x = 0; $x <= $width; $x += 8) {
                $t = $x / $width * M_PI * 2;
                $wave = sin($t * (0.8 + $layer * 0.35) + $seed * 1.7 + $layer * 2.1) * 0.6
                    + sin($t * (2.1 + $layer * 0.6) + $seed * 0.9 + $layer) * 0.28
                    + sin($t * (5.3 + $layer) + $seed + $layer * 3.3) * 0.12;
                array_push($points, $x, (int) ($height * (0.52 + $layer * 0.1) - $wave * $height * (0.09 - $layer * 0.008)));
            }
            array_push($points, $width, $height);
            imagefilledpolygon($image, $points, self::blend($far, $near, $layer / 4));
        }
        ob_start();
        imagejpeg($image, null, 86);
        return (string) ob_get_clean();
    }

    /**
     * @param array{int, int, int} $from
     * @param array{int, int, int} $to
     */
    private static function blend(array $from, array $to, float $share): int
    {
        $mix = static fn (int $a, int $b): int => (int) round($a + ($b - $a) * $share);
        return $mix($from[0], $to[0]) << 16 | $mix($from[1], $to[1]) << 8 | $mix($from[2], $to[2]);
    }
}
