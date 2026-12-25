<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Support\Str;
use Normalizer;
use Spoofchecker;

/**
 * Username normalisation and validation.
 *
 * Two derived keys are stored and uniquely indexed:
 *  - key:      NFKC + case folded, for exact lookups ("Bob" == "bob")
 *  - skeleton: Unicode UTS #39 confusable skeleton (PHP 8.6
 *              Spoofchecker::getSkeleton()), so "admin", "adrnin",
 *              "аdmin" (Cyrillic а) or "ＡＤＭＩＮ" cannot coexist.
 */
final class UsernamePolicy
{
    private ?Spoofchecker $spoofchecker = null;

    public function normalize(string $username): string
    {
        $username = Str::clean($username, multiline: false);
        // Collapse runs of whitespace and remove invisible joiners used for impersonation.
        $username = preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{180E}]/u', '', $username) ?? $username;
        return Str::squish($username);
    }

    /**
     * The nearest name people can have here: without characters names cannot contain (emoji, for
     * one), and with single separators, none at either end. A name with nothing wrong stays as it is.
     */
    public function tidy(string $username): string
    {
        $username = preg_replace(
            ["/['\u{2019}`\u{00B4}]+/u", '/[^\p{L}\p{M}\p{N} ._-]+/u', '/([ ._-])[ ._-]+/', '/^[ ._-]+|[ ._-]+$/'],
            ['', ' ', '$1', ''],
            $this->normalize($username),
        );
        return $username ?? '';
    }

    public function key(string $username): string
    {
        $folded = Normalizer::normalize($this->normalize($username), Normalizer::FORM_KC) ?: $username;
        return mb_strtolower($folded);
    }

    public function skeleton(string $username): string
    {
        $this->spoofchecker ??= new Spoofchecker();
        $skeleton = $this->spoofchecker->getSkeleton($this->key($username));
        // Skeletons fold confusables; remove separators so "a.dmin" / "a_dmin" collide too.
        return str_replace([' ', '_', '-', '.'], '', $skeleton === false ? $this->key($username) : mb_strtolower($skeleton));
    }

    /**
     * @param list<string> $reserved
     * @return string|null phrase key describing the problem, or null when valid
     */
    public function validate(string $username, int $minLength, int $maxLength, array $reserved = []): ?string
    {
        $length = Str::length($username);
        if ($length < $minLength) {
            return 'auth.username_too_short';
        }
        if ($length > $maxLength) {
            return 'auth.username_too_long';
        }
        // Letters, marks, numbers, spaces and a few separators; no leading/trailing separator.
        if (preg_match('/^[\p{L}\p{M}\p{N}](?:[\p{L}\p{M}\p{N} ._-]*[\p{L}\p{M}\p{N}])?$/u', $username) !== 1) {
            return 'auth.username_invalid_chars';
        }
        if (preg_match('/[ ._-]{2,}/', $username) === 1) {
            return 'auth.username_invalid_chars';
        }

        // UTS #39 "highly restrictive": one script per name (plus the common CJK+Latin
        // combinations). Rejects Latin/Cyrillic mixes like "Maсha" and mixed digit
        // systems. In ICU >= 51 the SINGLE_SCRIPT bit is the RESTRICTION_LEVEL check.
        $checker = new Spoofchecker();
        $checker->setRestrictionLevel(Spoofchecker::HIGHLY_RESTRICTIVE);
        $checker->setChecks(Spoofchecker::SINGLE_SCRIPT | Spoofchecker::INVISIBLE | Spoofchecker::MIXED_NUMBERS | Spoofchecker::HIDDEN_OVERLAY);
        if ($checker->isSuspicious($username)) {
            return 'auth.username_suspicious';
        }

        $skeleton = $this->skeleton($username);
        foreach ($reserved as $word) {
            if ($word !== '' && $skeleton === $this->skeleton($word)) {
                return 'auth.username_reserved';
            }
        }
        return null;
    }
}
