<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\User;

use Closure;
use Inferno\Tests\Support\CpuTime;
use Inferno\User\LegacyPasswords;
use Inferno\User\PasswordHasher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LegacyPasswordsTest extends TestCase
{
    public function testPhpassAsPhpbbStoresIt(): void
    {
        // The reference vector of the portable phpass scheme; phpBB 3.0 writes the same hash with "$H$".
        self::assertTrue(LegacyPasswords::verify('test12345', '$P$9IQRaTwmfeRo7ud9Fh4E2PdI0S3r.L0'));
        self::assertTrue(LegacyPasswords::verify('test12345', '$H$9IQRaTwmfeRo7ud9Fh4E2PdI0S3r.L0'));
        self::assertFalse(LegacyPasswords::verify('test12346', '$P$9IQRaTwmfeRo7ud9Fh4E2PdI0S3r.L0'));
        self::assertFalse(LegacyPasswords::verify('test12345', '$P$9IQRaTwmfeRo7ud9Fh4E2PdI0S3r.L1'));
    }

    public function testPhpbbChecksThePasswordAsPhpbbSawIt(): void
    {
        // phpBB escapes HTML characters (not the single quote) and normalises to NFC before hashing.
        $password = "Caf\u{0065}\u{0301} & <tea> \"time\" it's";
        $seen = htmlspecialchars(\Normalizer::normalize($password, \Normalizer::FORM_C) ?: $password, ENT_COMPAT, 'UTF-8');
        $bcrypt = LegacyPasswords::forPhpbb(password_hash($seen, PASSWORD_BCRYPT, ['cost' => 4]));
        self::assertStringStartsWith('legacy:phpbb::$2y$', $bcrypt);
        self::assertTrue(LegacyPasswords::verify($password, $bcrypt));
        self::assertFalse(LegacyPasswords::verify('Café & <tea> "time" its', $bcrypt));

        $phpass = LegacyPasswords::forPhpbb(self::phpass($seen, '$H$9abcdefgh'));
        self::assertTrue(LegacyPasswords::verify($password, $phpass));
    }

    public function testPhpbbCombinedConvertedAndPhpbb2Hashes(): void
    {
        // "Update hashes" put bcrypt over the old phpass hash.
        $inner = substr(self::phpass('garden-gnome', '$H$9abcdefgh'), 12);
        $bcrypt = password_hash($inner, PASSWORD_BCRYPT, ['cost' => 4]);
        $combined = '$H\2y$9abcdefgh$' . substr($bcrypt, 4, 2) . '\\' . substr($bcrypt, 7, 22) . '$' . substr($bcrypt, 29);
        self::assertTrue(LegacyPasswords::verify('garden-gnome', LegacyPasswords::forPhpbb($combined)));
        self::assertFalse(LegacyPasswords::verify('garden-gnomes', LegacyPasswords::forPhpbb($combined)));

        // Converted from phpBB 2: the md5 of the password with addslashes() applied.
        self::assertTrue(LegacyPasswords::verify("it's", LegacyPasswords::forPhpbb('$CP$' . md5(addslashes("it's")))));
        self::assertTrue(LegacyPasswords::verify("it's", LegacyPasswords::forPhpbb(md5(addslashes("it's")))));
        self::assertSame('', LegacyPasswords::forPhpbb('*not a hash*'));
    }

    public function testHashesAskingForTooMuchWorkAreRefused(): void
    {
        self::assertFalse(LegacyPasswords::reasonable('$2y$31$' . str_repeat('a', 53)));
        self::assertFalse(LegacyPasswords::reasonable('$argon2id$v=19$m=10000000,t=1,p=1$c2FsdHNhbHQ$aGFzaA'));
        self::assertTrue(LegacyPasswords::reasonable(password_hash('x', PASSWORD_BCRYPT, ['cost' => 4])));
        $start = CpuTime::used();
        // 2^30 phpass rounds would take minutes: refused at once.
        self::assertFalse(LegacyPasswords::verify('x', '$H$' . 'S' . 'abcdefgh' . str_repeat('a', 22)));
        self::assertFalse((new PasswordHasher())->verify('x', '$2y$31$' . str_repeat('a', 53)));
        self::assertLessThan(1.0, CpuTime::used() - $start);
    }

    /** phpass the way phpBB 3.0 wrote it. */
    private static function phpass(string $password, string $setting): string
    {
        $itoa = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $digest = md5(substr($setting, 4, 8) . $password, true);
        for ($count = 1 << strpos($itoa, $setting[3]); $count > 0; $count--) {
            $digest = md5($digest . $password, true);
        }
        $out = '';
        $i = 0;
        do {
            $value = ord($digest[$i++]);
            $out .= $itoa[$value & 0x3f];
            if ($i < 16) {
                $value |= ord($digest[$i]) << 8;
            }
            $out .= $itoa[($value >> 6) & 0x3f];
            if ($i++ >= 16) {
                break;
            }
            if ($i < 16) {
                $value |= ord($digest[$i]) << 16;
            }
            $out .= $itoa[($value >> 12) & 0x3f];
            if ($i++ >= 16) {
                break;
            }
            $out .= $itoa[($value >> 18) & 0x3f];
        } while ($i < 16);
        return substr($setting, 0, 12) . $out;
    }

    public function testPlainMd5(): void
    {
        $hash = LegacyPasswords::md5(strtoupper(md5('Kettle-blue-77')));
        self::assertTrue(LegacyPasswords::verify('Kettle-blue-77', $hash));
        self::assertFalse(LegacyPasswords::verify('kettle-blue-77', $hash));
    }

    public function testFluxbbSha1AndPunbbSaltedSha1(): void
    {
        $plain = LegacyPasswords::sha1(strtoupper(sha1('Wärme im Zelt 1')));
        self::assertTrue(LegacyPasswords::verify('Wärme im Zelt 1', $plain));
        self::assertFalse(LegacyPasswords::verify('Wärme im Zelt 2', $plain));
        // PunBB's salts have any printable character, colons among them.
        $salted = LegacyPasswords::punbb('a:b"\'$1', sha1('a:b"\'$1' . sha1('Wärme im Zelt 1')));
        self::assertTrue(LegacyPasswords::verify('Wärme im Zelt 1', $salted));
        self::assertFalse(LegacyPasswords::verify('Wärme im Zelt 2', $salted));
    }

    /** Its script hashed a password before it was sent, letter by letter. */
    public function testVbulletin(): void
    {
        $hash = LegacyPasswords::vbulletin('x:y', strtoupper(md5(md5('Sparrow 7') . 'x:y')));
        self::assertTrue(LegacyPasswords::verify('Sparrow 7', $hash));
        self::assertFalse(LegacyPasswords::verify('sparrow 7', $hash));
        foreach (["Gr\xFCn", 'Grün'] as $typed) {
            self::assertTrue(LegacyPasswords::verify('Grün', LegacyPasswords::vbulletin('abc', md5(md5($typed) . 'abc'))));
        }
        self::assertTrue(LegacyPasswords::verify('Яя1', LegacyPasswords::vbulletin('abc', md5(md5('&#1071;&#1103;1') . 'abc'))));

        $newer = LegacyPasswords::vbulletin5(password_hash(md5('Sparrow 7'), PASSWORD_BCRYPT, ['cost' => 4]));
        self::assertTrue(LegacyPasswords::verify('Sparrow 7', $newer));
        self::assertFalse(LegacyPasswords::verify(md5('Sparrow 7'), $newer));
        self::assertTrue(LegacyPasswords::verify('Sparrow 7', LegacyPasswords::vbulletin5(password_hash(md5('Sparrow 7'), PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1]))));
        self::assertSame('', LegacyPasswords::vbulletin5('d41d8cd98f00b204e9800998ecf8427e abc'));
    }

    /** IP.Board made some characters HTML before it hashed a password; some of its versions, and other software, did not. */
    public function testIpBoard(): void
    {
        $typed = 'a&b<c>"d\'e!f$g\\h';
        $hash = LegacyPasswords::invision('s"lt', strtoupper(md5(md5('s"lt') . md5('a&amp;b&lt;c&gt;&quot;d&#39;e&#33;f&#036;g&#092;h'))));
        self::assertTrue(LegacyPasswords::verify($typed, $hash));
        self::assertFalse(LegacyPasswords::verify('a&amp;b', LegacyPasswords::invision('s"lt', md5(md5('s"lt') . md5('a&b')))));
        self::assertTrue(LegacyPasswords::verify($typed, LegacyPasswords::invision('s"lt', md5(md5('s"lt') . md5($typed)))));
        self::assertFalse(LegacyPasswords::verify($typed . '!', $hash));
    }

    public function testWoltlab(): void
    {
        $crypt = static fn (string $password, string $salt): string => crypt(crypt($password, $salt), $salt);
        $salted = static fn (Closure $digest, string $salt, string $inside): string => $digest($salt . $inside);
        [$sha1, $md5, $crc] = [sha1(...), md5(...), static fn (string $text): string => (string) crc32($text)];
        $blowfish = $crypt('Sparrow 7', '$2a$04$abcdefghijklmnopqrstuu');
        $made = [
            // Its own, by generation: Burning Board 4, version 5.4 and later, Burning Board 3 as it came, and as administrators could set it.
            $blowfish, "wcf2:{$blowfish}", "DoubleBcrypt:{$blowfish}",
            'Bcrypt:' . password_hash('Sparrow 7', PASSWORD_BCRYPT, ['cost' => 4]),
            'Argon2:' . password_hash('Sparrow 7', PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1]),
            'wcf1:' . sha1('salt' . sha1('salt' . sha1('Sparrow 7'))) . ':salt',
            'wcf1em1a0:' . $salted($md5, 'sa:lt', md5('Sparrow 7sa:lt')) . ':sa:lt',
            'wcf1es0b1:' . $salted($sha1, 'salt', sha1('Sparrow 7')) . ':salt',
            'wcf1ec1b1:' . $salted($crc, 'salt', $crc('salt' . $crc('Sparrow 7'))) . ':salt',
            'wbb2:' . md5('Sparrow 7'), 'wbb2:' . sha1('Sparrow 7'),
            // Taken over from others.
            'vb3:' . md5(md5('Sparrow 7') . 'x:y') . ':x:y', 'vb5Bcrypt:' . password_hash(md5('Sparrow 7'), PASSWORD_BCRYPT, ['cost' => 4]), 'ipb2:' . md5(md5('Sparrow 7') . 'abc') . ':abc',
            'ipb3:' . md5(md5('abc') . md5('Sparrow 7')) . ':abc', 'mybb1:' . md5(md5('abc') . md5('Sparrow 7')) . ':abc',
            'phpass:' . self::phpass('Sparrow 7', '$H$9abcdefgh') . ':', 'phpbb3:' . password_hash('Sparrow 7', PASSWORD_BCRYPT, ['cost' => 4]),
            'smf2:' . sha1('miraSparrow 7') . ':mira', 'smf1:' . sha1('miraSparrow 7'), 'smf21:' . password_hash('miraSparrow 7', PASSWORD_BCRYPT, ['cost' => 4]) . ':mira',
            'xf1:' . hash('sha256', hash('sha256', 'Sparrow 7') . 'abc') . ':abc', 'xf12:' . password_hash('Sparrow 7', PASSWORD_BCRYPT, ['cost' => 4]),
        ];
        $hasher = new PasswordHasher();
        foreach ($made as $stored) {
            $hash = LegacyPasswords::woltlab($stored, 'Mira');
            self::assertNotSame('', $hash, $stored);
            self::assertTrue($hasher->verify('Sparrow 7', $hash), $stored);
            self::assertFalse($hasher->verify('Sparrow 8', $hash), $stored);
        }
        // Burning Board 2 had pages in a Western European character set.
        self::assertTrue($hasher->verify('Grün', LegacyPasswords::woltlab('wbb2:' . md5("Gr\xFCn"))));

        foreach (['', 'invalid:-', 'Invalid:', 'joomla1:' . md5('Sparrow 7abc') . ':abc', 'wcf1:not-a-hash:salt', 'Bcrypt:nothing', 'wcf1:', 'x'] as $unknown) {
            self::assertSame('', LegacyPasswords::woltlab($unknown, 'Mira'), $unknown);
        }
        // One planted to stall whoever signs in is not computed.
        self::assertFalse($hasher->verify('x', LegacyPasswords::woltlab('$2a$31$' . str_repeat('a', 53))));
        self::assertFalse(LegacyPasswords::verify('x', 'legacy:woltlab1::x1b1:' . sha1('x')));
    }

    public function testXenforoOneAndVbulletin(): void
    {
        // As XenForo 1.0 and 1.1 made them, with SHA-256 or SHA-1.
        $sha256 = LegacyPasswords::xenforo('s4lt:"é', hash('sha256', hash('sha256', 'Kettle-blue-77') . 's4lt:"é'));
        self::assertTrue(LegacyPasswords::verify('Kettle-blue-77', $sha256));
        self::assertFalse(LegacyPasswords::verify('kettle-blue-77', $sha256));
        $sha1 = LegacyPasswords::xenforo('abc', strtoupper(sha1(sha1('Kettle-blue-77') . 'abc')));
        self::assertTrue(LegacyPasswords::verify('Kettle-blue-77', $sha1));
        self::assertFalse(LegacyPasswords::verify('Kettle-blue-77', LegacyPasswords::xenforo('abd', sha1(sha1('Kettle-blue-77') . 'abc'))));

        $vbulletin = LegacyPasswords::vbulletin("x:'", md5(md5('Kettle-blue-77') . "x:'"));
        self::assertTrue(LegacyPasswords::verify('Kettle-blue-77', $vbulletin));
        self::assertFalse(LegacyPasswords::verify('Kettle-blue-78', $vbulletin));
    }

    public function testMybbSaltedMd5(): void
    {
        // Salts may hold any character, the separator of the stored format included.
        foreach (['f8Kd02Lz', 'a:b+c/=d'] as $salt) {
            $hash = LegacyPasswords::mybb($salt, md5(md5($salt) . md5('Kettle-blue-77')));
            self::assertTrue(LegacyPasswords::verify('Kettle-blue-77', $hash));
            self::assertFalse(LegacyPasswords::verify('Kettle-blue-78', $hash));
        }
    }

    public function testSmf20SaltsWithTheNameLowerCasedByteByByte(): void
    {
        $hash = LegacyPasswords::smf('ÄRGER Jörg', sha1(strtolower('ÄRGER Jörg') . 'Kettle-blue-77'));
        self::assertTrue(LegacyPasswords::verify('Kettle-blue-77', $hash));
        self::assertFalse(LegacyPasswords::verify('Kettle-blue-78', $hash));
        self::assertStringStartsWith('legacy:smf20:', $hash);
    }

    public function testSmf21SaltsWithTheNameLowerCasedByCharacter(): void
    {
        $hash = LegacyPasswords::smf('ÄRGER Jörg', password_hash('ärger jörg' . 'Kettle-blue-77', PASSWORD_BCRYPT, ['cost' => 4]));
        self::assertTrue(LegacyPasswords::verify('Kettle-blue-77', $hash));
        self::assertFalse(LegacyPasswords::verify('Kettle-blue-78', $hash));
        self::assertStringStartsWith('legacy:smf21:', $hash);
    }

    public function testNodebbBcryptOverTheHexadecimalSha512(): void
    {
        // What NodeBB stores: bcrypt of the 128 hexadecimal characters, of which bcrypt reads 72.
        $hash = LegacyPasswords::nodebb((string) crypt(hash('sha512', 'Kettle-blue-77'), '$2b$04$' . str_repeat('NodeBB.salt', 2)));
        self::assertTrue(LegacyPasswords::verify('Kettle-blue-77', $hash));
        self::assertFalse(LegacyPasswords::verify('Kettle-blue-78', $hash));
        self::assertFalse(LegacyPasswords::verify(hash('sha512', 'Kettle-blue-77'), $hash));
        self::assertStringStartsWith('legacy:nodebb::$2b$04$', $hash);
    }

    public function testWordpress(): void
    {
        // Made by WordPress's own functions, from what its forms send: with a backslash before quotation marks and backslashes.
        foreach ([
            'Mira-pass-1234' => ['$wp$2y$04$/G8jp0Rj073TzEkKf/b4bOKiFk4eApQFiN009NRyhb7W210Qz4zma', '$P$Bd6xAAZymvKhca1qV2xcfMLvn/3B25.', '7358a66b1c9f32786e87467669b16ca6'],
            'it\'s "5\\' => ['$wp$2y$04$BkFAy.iow2Oci5Ufls5JC.2KC3bG4zIl7dxn8ikcAkdYY8mcJdE.q', '$P$BuZ9x8sQ21Gmf35Sr.wr0puplda4Zl0', 'ac8a35160d77fdec0e75c11e6f89bafa'],
        ] as $password => $hashes) {
            foreach ([...$hashes, password_hash($password, PASSWORD_BCRYPT, ['cost' => 4])] as $hash) {
                $stored = LegacyPasswords::wordpress($hash);
                self::assertTrue(LegacyPasswords::handles($stored), $hash);
                self::assertTrue(LegacyPasswords::verify($password, $stored), $hash);
                self::assertFalse(LegacyPasswords::verify($password . ' ', $stored), $hash);
            }
        }
        foreach (['', '*', 'plain text', '$wp$2y$04$short', '$S$DkIkdKLIvRK0iVHm99X7B/M8QC17E1Tp/kMOd1Ie8V/PgWjtAZld'] as $hash) {
            self::assertSame('', LegacyPasswords::wordpress($hash), $hash);
        }
        // More work than a sign-in may take.
        self::assertFalse(LegacyPasswords::verify('x', LegacyPasswords::wordpress('$wp$2y$31$' . str_repeat('a', 53))));
    }

    public function testDiscoursePbkdf2(): void
    {
        // Discourse's own reference values (PasswordHasher and Pbkdf2 in its tests).
        $hash = LegacyPasswords::discourse('mysalt', '$pbkdf2-sha256$i=3,l=32$', '8d4f9a685ff73eef7b06e07ab5889784775290a0a9cebb6eb4492a695c93a51e');
        self::assertSame('legacy:discourse:bXlzYWx0:3:8d4f9a685ff73eef7b06e07ab5889784775290a0a9cebb6eb4492a695c93a51e', $hash);
        self::assertTrue(LegacyPasswords::verify('mypass', $hash));
        self::assertFalse(LegacyPasswords::verify('mypasS', $hash));
        $hash = LegacyPasswords::discourse('abcd', '$pbkdf2-sha256$l=32,i=100$', '0313A6ACA54DD4C5D82A699A8A0F0FFB0191B4EF62414B8D9DBC11C0C5AC04DA');
        self::assertTrue(LegacyPasswords::verify('test', $hash));
        self::assertFalse(LegacyPasswords::verify('test', str_replace(':100:', ':101:', $hash)));
        // Hashes the board cannot check leave the member to choose a new password.
        foreach ([
            ['mysalt', '$pbkdf2-sha256$i=3,l=20$'],
            ['mysalt', '$pbkdf2-sha512$i=3,l=32$'],
            ['mysalt', '$pbkdf2-sha256$i=0,l=32$'],
            ['mysalt', '$pbkdf2-sha256$i=2000001,l=32$'],
            ['mysalt', '$pbkdf2-sha256$l=32$'],
            ['', '$pbkdf2-sha256$i=3,l=32$'],
        ] as [$salt, $algorithm]) {
            self::assertSame('', LegacyPasswords::discourse($salt, $algorithm, '8d4f9a685ff73eef7b06e07ab5889784775290a0a9cebb6eb4492a695c93a51e'), $algorithm);
        }
        self::assertSame('', LegacyPasswords::discourse('mysalt', '$pbkdf2-sha256$i=3,l=32$', 'not-a-hash'));
    }

    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        yield 'no parts' => ['legacy:md5'];
        yield 'unknown scheme' => ['legacy:sha512::' . hash('sha512', 'Kettle-blue-77')];
        yield 'empty md5' => ['legacy:md5::'];
        yield 'short phpass' => ['$P$9IQRaTwmfeRo7ud9Fh4E2'];
        yield 'phpass rounds out of range' => ['$P$zIQRaTwmfeRo7ud9Fh4E2PdI0S3r.L0'];
        yield 'discourse without iterations' => ['legacy:discourse:bXlzYWx0::8d4f9a685ff73eef7b06e07ab5889784775290a0a9cebb6eb4492a695c93a51e'];
        yield 'discourse with too many iterations' => ['legacy:discourse:bXlzYWx0:99999999:8d4f9a685ff73eef7b06e07ab5889784775290a0a9cebb6eb4492a695c93a51e'];
        yield 'discourse short hash' => ['legacy:discourse:bXlzYWx0:3:8d4f9a68'];
    }

    #[DataProvider('malformed')]
    public function testRejectsMalformedHashes(string $hash): void
    {
        self::assertTrue(LegacyPasswords::handles($hash));
        self::assertFalse(LegacyPasswords::verify('Kettle-blue-77', $hash));
    }

    public function testTheHasherChecksThemAndAsksToReplaceThem(): void
    {
        $hasher = new PasswordHasher(8192, 1, 1);
        foreach ([LegacyPasswords::md5(md5('Kettle-blue-77')), LegacyPasswords::mybb('salt', md5(md5('salt') . md5('Kettle-blue-77')))] as $hash) {
            self::assertTrue($hasher->verify('Kettle-blue-77', $hash));
            self::assertTrue($hasher->needsRehash($hash));
        }
        self::assertFalse(LegacyPasswords::handles($hasher->hash('Kettle-blue-77')));
        self::assertFalse($hasher->verify('Kettle-blue-77', ''));
    }
}
