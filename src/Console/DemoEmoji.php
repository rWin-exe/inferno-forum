<?php

declare(strict_types=1);

namespace Inferno\Console;

/** Pictures the demo board has as emoji of its own, painted dot by dot. */
final class DemoEmoji
{
    public const string CATEGORY = 'Around the campfire';
    private const int DOT = 6;
    /** @var array<string, array{int, int, int}> */
    private const array COLORS = [
        'r' => [214, 62, 30], 'o' => [246, 128, 32], 'y' => [255, 200, 64], 'w' => [255, 246, 226], 'k' => [60, 32, 24],
        'b' => [134, 84, 48], 'd' => [92, 56, 34], 't' => [196, 138, 84], 'g' => [201, 184, 164], 'p' => [244, 160, 150],
    ];

    /** @var array<string, array{string, list<string>}> code => what it shows, and the picture's rows */
    public const array LIST = [
        'campfire' => ['A campfire', [
            '.......r........',
            '......rr..r.....',
            '......ror.r.....',
            '...r..roorr.....',
            '...rr.rooor.r...',
            '..rorroooororr..',
            '..rooooooooror..',
            '..roooyyooooor..',
            '...rooyyyyooor..',
            '...rooywwyyor...',
            '....royywwyor...',
            '.bb..royyyyr..bb',
            '.bbbb.rrrrr.bbbb',
            '...bbbbddbbbbb..',
            '..dbbbbbbbbbd...',
            '.bbbbdd...dbbbb.',
        ]],
        'marshmallow' => ['A smiling marshmallow on a stick', [
            '................',
            '....tttttttt....',
            '...tttttttttt...',
            '...gtttttttwg...',
            '...gwwttwwwwg...',
            '...gwwwwwwwwg...',
            '...gwkwwwwkwg...',
            '...gwkwwwwkwg...',
            '...gpwwwwwwpg...',
            '...gwwkwwkwwg...',
            '...gwwwkkwwwg...',
            '....gggggggg....',
            '.......bb.......',
            '.......bb.......',
            '.......bd.......',
            '.......bd.......',
        ]],
        'little_ember' => ['A little flame that smiles', [
            '........r.......',
            '.......rr.......',
            '......ror..r....',
            '..r..roor..rr...',
            '..rr.rooorrorr..',
            '.rorroooooooor..',
            '.rooooooooooor..',
            '.roooyyyyyyooor.',
            'rooyyyyyyyyyoor.',
            'rooyykyyyykyyor.',
            'rooyykyyyykyyor.',
            'rooypyyyyyypyor.',
            '.rooyykyykyyor..',
            '.rooyyykkyyoor..',
            '..rroyyyyyorr...',
            '....rrrrrrr.....',
        ]],
    ];

    /**
     * The picture as a PNG.
     *
     * @param list<string> $rows
     */
    public static function picture(array $rows): string
    {
        $side = count($rows) * self::DOT;
        $image = imagecreatetruecolor(max(1, $side), max(1, $side));
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        foreach ($rows as $y => $row) {
            foreach (str_split($row) as $x => $dot) {
                if (isset(self::COLORS[$dot])) {
                    imagefilledrectangle($image, $x * self::DOT, $y * self::DOT, ($x + 1) * self::DOT - 1, ($y + 1) * self::DOT - 1, (int) imagecolorallocate($image, ...self::COLORS[$dot]));
                }
            }
        }
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }
}
