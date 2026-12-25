<?php

declare(strict_types=1);

namespace Inferno\User;

use SensitiveParameter;

/**
 * Passwords that members of an imported forum set there, checked the way
 * that forum checked them. Members sign in with their old password; the
 * board then stores an Argon2id hash in its place (Authenticator rehashes
 * whenever PasswordHasher::needsRehash() says so, which it does for all of
 * these). bcrypt and Argon2 hashes (phpBB 3.1 and later) need nothing extra.
 *
 *  - phpass "$H$…"/"$P$…": phpBB 3.0 (and many PHP applications), from imports before
 *    phpBB hashes got their own scheme
 *  - "legacy:phpbb::<hash>": any phpBB hash (bcrypt, Argon2, phpass, combined "$H\2y$…",
 *    converted "$CP$…", md5), checked with the password as phpBB saw it: HTML-escaped,
 *    NFC-normalised and trimmed; phpBB 2 hashed it with addslashes() applied
 *  - "legacy:md5::<md5>": plain md5, left in phpBB by boards converted from phpBB 2
 *  - "legacy:mybb:<salt>:<md5>": MyBB, md5(md5(salt) . md5(password))
 *  - "legacy:invision:<salt>:<md5>": IP.Board 3, the same, of the password with some characters as HTML
 *  - "legacy:sha1::<sha1>": FluxBB, plain sha1
 *  - "legacy:punbb:<salt>:<sha1>": PunBB, sha1(salt . sha1(password))
 *  - "legacy:xenforo:<salt>:<hash>": XenForo's first way, sha256(sha256(password) . salt), or the same with sha1
 *  - "legacy:vbulletin:<salt>:<md5>": vBulletin 3 and 4, md5(md5(password) . salt)
 *  - "legacy:vbulletin5::<hash>": vBulletin 5, bcrypt or Argon2id of md5(password)
 *  - "legacy:smf20:<name>:<sha1>": SMF 2.0, sha1(lower-case member name . password)
 *  - "legacy:smf21:<name>:<bcrypt>": SMF 2.1, bcrypt of lower-case member name . password
 *  - "legacy:nodebb::<bcrypt>": NodeBB, bcrypt of the hexadecimal SHA-512 of the password (of
 *    its first 72 characters, the most bcrypt reads)
 *  - "legacy:wordpress::<hash>": WordPress: "$wp$2y$…" is bcrypt of the password's HMAC-SHA384 in
 *    base64, earlier ones are phpass, those of its first years MD5; all with a backslash before
 *    quotation marks and backslashes, as WordPress still sees what a form sends
 *  - "legacy:discourse:<salt>:<iterations>:<hex>": Discourse, PBKDF2-HMAC-SHA256 of the password
 *    with the salt as Discourse stores it (32 hexadecimal characters), 32 bytes long
 *
 * Salts and names are base64url-encoded, so no character in them can confuse the format.
 */
final class LegacyPasswords
{
    private const string ITOA64 = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    /**
     * Work factors above these are refused rather than computed: real hashes stay far
     * below, and a planted one must not stall sign-ins (phpass: 2^18 rounds; phpBB's
     * default is 2^11).
     */
    public const int PHPASS_MAX_LOG2 = 18;
    public const int BCRYPT_MAX_COST = 15;
    public const int ARGON2_MAX_MEMORY_KIB = 262_144;
    public const int ARGON2_MAX_TIME = 16;
    public const int ARGON2_MAX_THREADS = 16;
    /**
     * The most PBKDF2 iterations a Discourse hash may ask for (Discourse uses 600,000; older
     * versions 64,000): checking a password costs about a second at this many.
     */
    public const int DISCOURSE_MAX_ITERATIONS = 2_000_000;

    public static function handles(string $hash): bool
    {
        return str_starts_with($hash, 'legacy:') || str_starts_with($hash, '$H$') || str_starts_with($hash, '$P$');
    }

    public static function verify(#[SensitiveParameter] string $password, string $hash): bool
    {
        if (str_starts_with($hash, '$H$') || str_starts_with($hash, '$P$')) {
            return self::phpass($password, $hash);
        }
        $parts = explode(':', $hash, 4);
        if (count($parts) !== 4 || $parts[0] !== 'legacy') {
            return false;
        }
        [, $scheme, $encoded, $stored] = $parts;
        $extra = self::decode($encoded);
        return match ($scheme) {
            'md5' => hash_equals(strtolower($stored), md5($password)),
            'mybb' => hash_equals(strtolower($stored), md5(md5($extra) . md5($password))),
            'invision' => self::invisionHash($password, $extra, $stored),
            'sha1' => hash_equals(strtolower($stored), sha1($password)),
            'punbb' => hash_equals(strtolower($stored), sha1($extra . sha1($password))),
            'xenforo' => self::xenforoHash($password, $extra, $stored),
            'vbulletin' => array_any(self::typedInLatin($password), static fn (string $typed): bool => hash_equals(strtolower($stored), md5(md5($typed) . $extra))),
            'vbulletin5' => self::reasonable($stored) && array_any(self::typedInLatin($password), static fn (string $typed): bool => password_verify(md5($typed), $stored)),
            'burningboard' => array_any(self::typedInLatin($password), static fn (string $typed): bool => hash_equals(strtolower($stored), strlen($stored) === 32 ? md5($typed) : sha1($typed))),
            'woltlab1' => self::woltlabHash($password, $extra, $stored),
            'woltlab2' => self::reasonable($stored) && hash_equals($stored, crypt(crypt($password, $stored), $stored)),
            'smf20' => hash_equals(strtolower($stored), sha1($extra . $password)),
            'smf21' => password_verify($extra . $password, $stored),
            'nodebb' => password_verify(substr(hash('sha512', $password), 0, 72), $stored),
            'discourse' => self::pbkdf2($password, $extra, $stored),
            'phpbb' => self::phpbb($password, $stored),
            'wordpress' => self::wordpressHash($password, $stored),
            default => false,
        };
    }

    /**
     * Whether a bcrypt or Argon2 hash asks for no more work than the limits above,
     * so that checking it cannot take seconds (other hashes pass).
     */
    public static function reasonable(string $hash): bool
    {
        if (preg_match('/^\$2[abxy]\$(\d\d)\$/', $hash, $m) === 1) {
            return (int) $m[1] >= 4 && (int) $m[1] <= self::BCRYPT_MAX_COST;
        }
        if (str_starts_with($hash, '$argon2')) {
            return preg_match('/^\$argon2id?\$v=\d+\$m=(\d+),t=(\d+),p=(\d+)\$/', $hash, $m) === 1
                && (int) $m[1] <= self::ARGON2_MAX_MEMORY_KIB && (int) $m[2] <= self::ARGON2_MAX_TIME && (int) $m[3] <= self::ARGON2_MAX_THREADS;
        }
        return true;
    }

    /** A phpBB hash the board can check, or "" for one it cannot (the member then sets a new password). */
    public static function forPhpbb(string $hash): string
    {
        $known = preg_match('/^\$(?:2[aby]\$\d\d\$|argon2id?\$|[HP]\$)/', $hash) === 1
            || preg_match('/^\$CP\$(?:[a-f0-9]{32}|\$[HP]\$.{31})$/i', $hash) === 1
            || preg_match('/^\$[A-Za-z0-9]+\\\\[A-Za-z0-9\\\\]+\$/', $hash) === 1
            || preg_match('/^[a-f0-9]{32}$/i', $hash) === 1;
        return $known ? 'legacy:phpbb::' . $hash : '';
    }

    public static function md5(string $md5): string
    {
        return 'legacy:md5::' . strtolower($md5);
    }

    public static function sha1(string $sha1): string
    {
        return 'legacy:sha1::' . strtolower($sha1);
    }

    public static function punbb(string $salt, string $sha1): string
    {
        return 'legacy:punbb:' . self::encode($salt) . ':' . strtolower($sha1);
    }

    public static function xenforo(string $salt, string $hash): string
    {
        return 'legacy:xenforo:' . self::encode($salt) . ':' . strtolower($hash);
    }

    public static function vbulletin(string $salt, string $md5): string
    {
        return 'legacy:vbulletin:' . self::encode($salt) . ':' . strtolower($md5);
    }

    /** vBulletin 5's own way, or "" for a hash the board cannot check (the member then sets a new password). */
    public static function vbulletin5(string $hash): string
    {
        return preg_match('/^\$(?:2[aby]\$\d\d\$.{53}|argon2id?\$.+)$/', $hash) === 1 ? 'legacy:vbulletin5::' . $hash : '';
    }

    public static function mybb(string $salt, string $md5): string
    {
        return 'legacy:mybb:' . self::encode($salt) . ':' . strtolower($md5);
    }

    /**
     * A password of WoltLab's, which begins with how it was made
     * ("wcf1:hash:salt"), or "" for one the board cannot check (the member
     * then sets a new password). Those its forums took over from others are
     * still made in the others' ways.
     *
     * @param string $name the member's, which SMF put into theirs
     */
    public static function woltlab(#[SensitiveParameter] string $stored, string $name = ''): string
    {
        // Before version 5.4 its own ones said nothing.
        if (preg_match('/^\$2[afxy]\$\d\d\$.{53}$/', $stored) === 1) {
            return 'legacy:woltlab2::' . $stored;
        }
        [$way, $rest] = [...explode(':', $stored, 2), ''];
        [$hash, $salt] = [...explode(':', $rest, 2), ''];
        $way = strtolower($way);
        $isHex = static fn (int ...$lengths): bool => in_array(strlen($hash), $lengths, true) && ctype_xdigit($hash);
        return match (true) {
            in_array($way, ['bcrypt', 'argon2', 'xf12'], true) => preg_match('/^\$(?:2y\$\d\d\$.{53}|argon2id?\$.+)$/', $hash) === 1 ? $hash : '',
            in_array($way, ['wcf2', 'doublebcrypt'], true) => str_starts_with($hash, '$2') ? self::woltlab($hash) : '',
            $way === 'wcf1' && $isHex(40) => 'legacy:woltlab1:' . self::encode($salt) . ':s1b1:' . strtolower($hash),
            preg_match('/^wcf1e([cms][01][ab][01])$/', $way, $m) === 1 && ctype_xdigit($hash) => 'legacy:woltlab1:' . self::encode($salt) . ":{$m[1]}:" . strtolower($hash),
            $way === 'wbb2' && $isHex(32, 40) => 'legacy:burningboard::' . strtolower($hash),
            in_array($way, ['vb3', 'vb4', 'vb5', 'ipb2'], true) && $isHex(32) => self::vbulletin($salt, $hash),
            in_array($way, ['vb5bcrypt', 'vb5argon2'], true) => self::vbulletin5($hash),
            $way === 'ipb3' && $isHex(32) => self::invision($salt, $hash),
            $way === 'mybb1' && $isHex(32) => self::mybb($salt, $hash),
            in_array($way, ['phpbb3', 'phpass'], true) => self::forPhpbb($hash),
            in_array($way, ['smf1', 'smf2'], true) && $isHex(40), $way === 'smf21' && str_starts_with($hash, '$2') => self::smf($salt !== '' ? $salt : $name, $hash),
            $way === 'xf1' && $isHex(40, 64) => self::xenforo($salt, $hash),
            default => '',
        };
    }

    /** IP.Board 3's own way, which Invision Community keeps until a member signs in there. */
    public static function invision(string $salt, string $md5): string
    {
        return 'legacy:invision:' . self::encode($salt) . ':' . strtolower($md5);
    }

    /**
     * SMF 2.0 (sha1) or 2.1 (bcrypt), told apart by the stored hash. Both salt
     * with the member name as SMF stored it, lower-cased: SMF 2.0 byte by byte
     * (only A to Z), SMF 2.1 character by character.
     */
    public static function smf(string $memberName, string $hash): string
    {
        return str_starts_with($hash, '$2')
            ? 'legacy:smf21:' . self::encode(mb_strtolower($memberName, 'UTF-8')) . ':' . $hash
            : 'legacy:smf20:' . self::encode(strtolower($memberName)) . ':' . strtolower($hash);
    }

    /** A NodeBB hash marked "password:shaWrapped" (NodeBB's newer ones; older ones are plain bcrypt, which needs no scheme). */
    public static function nodebb(string $bcrypt): string
    {
        return 'legacy:nodebb::' . $bcrypt;
    }

    /** One of WordPress's hashes, or "" for one the board cannot check (the member then sets a new password). */
    public static function wordpress(string $hash): string
    {
        return preg_match('/^(?:\$wp\$2y\$\d\d\$.{53}|\$P\$.{31}|\$2[aby]\$\d\d\$.{53}|\$argon2id?\$.+|[0-9a-f]{32})$/i', $hash) === 1 ? 'legacy:wordpress::' . $hash : '';
    }

    /**
     * Discourse's "$pbkdf2-sha256$i=…,l=32$" hash, or "" for one this cannot check (another
     * algorithm, or more iterations than DISCOURSE_MAX_ITERATIONS).
     */
    public static function discourse(string $salt, string $algorithm, string $hash): string
    {
        if (preg_match('/^\$pbkdf2-sha256\$(?=.*\bl=32\b)(?=.*\bi=(\d{1,10})\b)[il=0-9,]+\$$/', $algorithm, $m) !== 1
            || $salt === '' || preg_match('/^[0-9a-f]{64}$/i', $hash) !== 1) {
            return '';
        }
        $iterations = (int) $m[1];
        return $iterations >= 1 && $iterations <= self::DISCOURSE_MAX_ITERATIONS
            ? 'legacy:discourse:' . self::encode($salt) . ':' . $iterations . ':' . strtolower($hash)
            : '';
    }

    private static function wordpressHash(#[SensitiveParameter] string $password, string $stored): bool
    {
        foreach (array_unique([$password, addslashes($password)]) as $input) {
            $ok = match (true) {
                str_starts_with($stored, '$wp$') => self::bcrypt(base64_encode(hash_hmac('sha384', $input, 'wp-sha384', true)), substr($stored, 3)),
                str_starts_with($stored, '$P$') => self::phpass($input, $stored),
                str_starts_with($stored, '$') => self::reasonable($stored) && password_verify($input, $stored),
                default => hash_equals(strtolower($stored), md5($input)),
            };
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    /**
     * What an older forum may have hashed for a password: its bytes as they
     * are, or letters beyond ASCII as one byte each, and those that have none
     * written as "&#1071;". vBulletin's script in the browser did that, and
     * browsers themselves on pages in a Western European character set.
     *
     * @return list<string>
     */
    private static function typedInLatin(#[SensitiveParameter] string $password): array
    {
        if (preg_match('/[^\x00-\x7F]/', $password) !== 1 || !mb_check_encoding($password, 'UTF-8')) {
            return [$password];
        }
        $bytes = implode('', array_map(static function (string $character): string {
            $code = mb_ord($character, 'UTF-8');
            return $code > 255 ? "&#{$code};" : pack('C', $code);
        }, mb_str_split($password, 1, 'UTF-8')));
        return [$password, $bytes];
    }

    /**
     * How WoltLab made its hashes before version 4 of Burning Board, which
     * administrators could choose: "s1b1" is sha1, with the salt inside, too,
     * before the password, and that hashed first.
     */
    private static function woltlabHash(#[SensitiveParameter] string $password, string $salt, string $stored): bool
    {
        if (preg_match('/^([cms])([01])([ab])([01]):([0-9a-f]+)$/', $stored, $m) !== 1) {
            return false;
        }
        [, $way, $isInside, $where, $isHashedFirst, $hash] = $m;
        $digest = static fn (string $text): string => match ($way) {
            'c' => (string) crc32($text),
            'm' => md5($text),
            default => sha1($text),
        };
        $inside = $isInside === '1' && $isHashedFirst === '0' ? $password : $digest($password);
        if ($isInside === '1') {
            $inside = $digest($where === 'b' ? $salt . $inside : $inside . $salt);
        }
        return hash_equals($hash, $digest($salt . $inside));
    }

    private static function xenforoHash(#[SensitiveParameter] string $password, string $salt, string $stored): bool
    {
        $way = strlen($stored) === 64 ? 'sha256' : 'sha1';
        return hash_equals(strtolower($stored), hash($way, hash($way, $password) . $salt));
    }

    /** Like MyBB's, but it made some characters HTML before it hashed them. */
    private static function invisionHash(#[SensitiveParameter] string $password, string $salt, string $stored): bool
    {
        $escaped = strtr($password, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#39;', '!' => '&#33;', '$' => '&#036;', '\\' => '&#092;']);
        return array_any(array_unique([$escaped, $password]), static fn (string $typed): bool => hash_equals(strtolower($stored), md5(md5($salt) . md5($typed))));
    }

    private static function pbkdf2(#[SensitiveParameter] string $password, string $salt, string $stored): bool
    {
        [$iterations, $hash] = array_pad(explode(':', $stored, 2), 2, '');
        if (!ctype_digit($iterations) || (int) $iterations < 1 || (int) $iterations > self::DISCOURSE_MAX_ITERATIONS || strlen($hash) !== 64 || $salt === '') {
            return false;
        }
        return hash_equals(strtolower($hash), hash_pbkdf2('sha256', $password, $salt, (int) $iterations, 64));
    }

    /** The portable phpass scheme (iterated salted md5). */
    private static function phpass(#[SensitiveParameter] string $password, string $hash): bool
    {
        $computed = strlen($hash) === 34 ? self::phpassHash($password, $hash) : null;
        return $computed !== null && hash_equals($hash, $computed);
    }

    /** The phpass hash of a password with the settings ("$H$9saltsalt") at the start of $setting, or null. */
    private static function phpassHash(#[SensitiveParameter] string $password, string $setting): ?string
    {
        $rounds = strpos(self::ITOA64, $setting[3] ?? '');
        $salt = substr($setting, 4, 8);
        if ($rounds === false || $rounds < 7 || $rounds > self::PHPASS_MAX_LOG2 || strlen($salt) !== 8) {
            return null;
        }
        $digest = md5($salt . $password, true);
        for ($count = 1 << $rounds; $count > 0; $count--) {
            $digest = md5($digest . $password, true);
        }
        return substr($setting, 0, 12) . self::encode64($digest, 16);
    }

    private static function bcrypt(#[SensitiveParameter] string $password, string $hash): bool
    {
        // PHP writes $2y$; $2b$ is the same algorithm.
        return self::reasonable($hash) && password_verify($password, (string) preg_replace('/^\$2b\$/', '\$2y\$', $hash));
    }

    /** What phpBB hashed: the submitted password without NUL or BOM, HTML-escaped (ENT_COMPAT), NFC-normalised and trimmed. */
    private static function phpbbInput(#[SensitiveParameter] string $password): string
    {
        $escaped = htmlspecialchars(str_replace(["\r\n", "\r", "\0", "\u{FEFF}"], ["\n", "\n", '', ''], $password), ENT_COMPAT, 'UTF-8');
        $normalized = class_exists(\Normalizer::class) ? \Normalizer::normalize($escaped, \Normalizer::FORM_C) : $escaped;
        return trim(is_string($normalized) ? $normalized : $escaped, " \t\n\r\0\x0B");
    }

    private static function phpbb(#[SensitiveParameter] string $password, string $hash): bool
    {
        foreach (array_unique([self::phpbbInput($password), $password]) as $input) {
            $ok = match (true) {
                str_starts_with($hash, '$argon2') => self::reasonable($hash) && password_verify($input, $hash),
                preg_match('/^\$2[aby]\$\d\d\$/', $hash) === 1 => self::bcrypt($input, $hash),
                // Hashes phpBB's "update hashes" task made from older ones; converted from phpBB 2,
                // these may hold the hash of the password's md5.
                preg_match('/^\$[A-Za-z0-9]+\\\\/', $hash) === 1 => self::phpbbCombined($input, $hash) || self::phpbbCombined(md5($input), $hash),
                default => self::phpbbOld($password, $input, str_starts_with($hash, '$CP$') ? substr($hash, 4) : $hash),
            };
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    /** phpass or md5, also of phpBB 2's md5 of the slashed password (and of the md5, wrapped in phpass). */
    private static function phpbbOld(#[SensitiveParameter] string $raw, #[SensitiveParameter] string $input, string $stored): bool
    {
        $phpass = strlen($stored) === 34 && (str_starts_with($stored, '$H$') || str_starts_with($stored, '$P$'));
        if ($phpass ? self::phpass($input, $stored) : hash_equals(strtolower($stored), md5($input))) {
            return true;
        }
        $old = md5(addslashes($raw));
        return $phpass ? self::phpass($old, $stored) || self::phpass(md5($input), $stored) : hash_equals(strtolower($stored), $old);
    }

    /**
     * A hash made from an older one, such as "$H\2y$9saltsalt$10\bcryptsalt…$hash": the
     * password goes through each algorithm in turn, each pass hashing the output of the
     * one before (bcrypt only as the last).
     */
    private static function phpbbCombined(#[SensitiveParameter] string $password, string $hash): bool
    {
        if (preg_match('/^\$([A-Za-z0-9\\\\]+?)\$/', $hash, $head) !== 1) {
            return false;
        }
        $types = explode('\\', $head[1]);
        if (count($types) < 2 || count($types) > 3 || count(array_unique($types)) !== count($types)) {
            return false;
        }
        $parts = explode('$', substr($hash, strlen($head[0])));
        if (count($parts) !== count($types) + 1) {
            return false;
        }
        $final = $parts[count($types)];
        $value = $password;
        foreach ($types as $i => $type) {
            $settings = str_replace('\\', '$', $parts[$i]);
            $last = $i === count($types) - 1;
            if ($type === 'H' || $type === 'P') {
                $setting = '$' . $type . '$' . $settings;
                $out = self::phpassHash($value, $setting);
                if ($out === null) {
                    return false;
                }
                $value = substr($out, strlen($setting));
                if ($last) {
                    return hash_equals($final, $value);
                }
            } elseif (in_array($type, ['2a', '2y', '2b'], true)) {
                // The settings are the cost and the 22-character salt; the stored value is the rest.
                return $last && preg_match('~^\d\d\$[./A-Za-z0-9]{22}$~', $settings) === 1
                    && self::bcrypt($value, '$' . $type . '$' . $settings . $final);
            } else {
                return false;
            }
        }
        return false;
    }

    private static function encode64(string $input, int $count): string
    {
        $output = '';
        $i = 0;
        do {
            $value = ord($input[$i++]);
            $output .= self::ITOA64[$value & 0x3f];
            if ($i < $count) {
                $value |= ord($input[$i]) << 8;
            }
            $output .= self::ITOA64[($value >> 6) & 0x3f];
            if ($i++ >= $count) {
                break;
            }
            if ($i < $count) {
                $value |= ord($input[$i]) << 16;
            }
            $output .= self::ITOA64[($value >> 12) & 0x3f];
            if ($i++ >= $count) {
                break;
            }
            $output .= self::ITOA64[($value >> 18) & 0x3f];
        } while ($i < $count);
        return $output;
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function decode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}
