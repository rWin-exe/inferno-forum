<?php

declare(strict_types=1);

namespace Inferno\Security;

use Inferno\I18n\ContentTranslations;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Time\Duration;

/**
 * A check at registration that involves no third party. The browser spends
 * a moment on a proof of work: it finds a number that, appended to a
 * one-time challenge, gives a SHA-256 hash starting with enough zero bits.
 * That is cheap for one person and expensive for mass sign-ups. Visitors
 * without JavaScript answer the board's question instead.
 *
 * The forms it guards (registration, the contact form) also carry a signed
 * time: a form sent back within seconds of arriving was not filled in by a
 * person.
 */
final readonly class RegistrationCheck
{
    /** Leading zero bits: about 65,000 hashes, a fraction of a second in a browser. */
    public const int BITS = 16;

    private const int MAX_AGE = 3600;

    /** A person needs at least this long to fill in a form. */
    private const int MIN_FORM_SECONDS = 3;

    public function __construct(
        private Keyring $keyring,
        private Clock $clock,
        private Settings $settings,
        private RateLimiter $limiter,
        private ContentTranslations $translations,
    ) {
    }

    public function enabled(): bool
    {
        return $this->settings->string(Setting::RegistrationCheck) === 'proof_of_work';
    }

    /** The question for visitors without JavaScript, in their language, or '' if there is none. */
    public function question(): string
    {
        return $this->translations->setting(Setting::RegistrationQuestion, trim($this->settings->string(Setting::RegistrationQuestion)));
    }

    /** A signed one-time challenge for one registration form. */
    public function challenge(): string
    {
        $payload = $this->clock->timestamp() . '.' . bin2hex(random_bytes(12));
        return $payload . '.' . $this->mac($payload);
    }

    /**
     * Whether the visitor passed: a valid proof of work for an unused
     * challenge, or else the right answer to the question.
     */
    public function passes(string $challenge, string $solution, string $answer): bool
    {
        if (!$this->enabled()) {
            return true;
        }
        if ($solution !== '' && $this->validWork($challenge, $solution)) {
            return true;
        }
        return $this->question() !== '' && $this->answerMatches($answer);
    }

    /** A signed note of when the form was shown, for a hidden field. */
    public function formToken(string $form): string
    {
        $time = (string) $this->clock->timestamp();
        return $time . '.' . $this->formMac($form, $time);
    }

    /** Whether the form came back after a person's time, and within a day. */
    public function isHumanForm(string $form, string $token): bool
    {
        [$time, $mac] = array_pad(explode('.', $token, 2), 2, '');
        $age = $this->clock->timestamp() - (int) $time;
        return ctype_digit($time) && hash_equals($this->formMac($form, $time), $mac) && $age >= self::MIN_FORM_SECONDS && $age <= 86400;
    }

    /**
     * Finds a solution the way the browser does (used by tests and tools).
     */
    public static function solve(string $challenge, int $bits = self::BITS): string
    {
        for ($n = 0; ; $n++) {
            if (self::leadingZeroBits(hash('sha256', $challenge . ':' . $n, true)) >= $bits) {
                return (string) $n;
            }
        }
    }

    private function validWork(string $challenge, string $solution): bool
    {
        $parts = explode('.', $challenge);
        if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_digit($solution) || strlen($solution) > 12) {
            return false;
        }
        $age = $this->clock->timestamp() - (int) $parts[0];
        if ($age < 0 || $age > self::MAX_AGE || !hash_equals($this->mac($parts[0] . '.' . $parts[1]), $parts[2])) {
            return false;
        }
        if (self::leadingZeroBits(hash('sha256', $challenge . ':' . $solution, true)) < self::BITS) {
            return false;
        }
        // Each challenge counts once, so one solved form cannot register many accounts,
        // also not by sending it several times at once.
        return $this->limiter->once('registration-check:' . substr(hash('sha256', $challenge), 0, 48), Duration::fromSeconds(self::MAX_AGE));
    }

    private function answerMatches(string $answer): bool
    {
        $normalize = static fn (string $s): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s) ?? $s));
        $given = $normalize($answer);
        // The answers in the question's language, and the original ones: a name or number may be the same.
        $original = $this->settings->string(Setting::RegistrationAnswers);
        $answers = ContentTranslations::lines($original . "\n" . $this->translations->setting(Setting::RegistrationAnswers, $original));
        return $given !== '' && in_array($given, array_map($normalize, $answers), true);
    }

    private function mac(string $payload): string
    {
        return substr(bin2hex($this->keyring->mac('url', 'registration-check:' . $payload)), 0, 32);
    }

    private function formMac(string $form, string $time): string
    {
        return substr(bin2hex($this->keyring->mac('url', $form . '-form:' . $time)), 0, 32);
    }

    private static function leadingZeroBits(string $hash): int
    {
        $bits = 0;
        foreach (str_split($hash) as $byte) {
            $value = ord($byte);
            if ($value === 0) {
                $bits += 8;
                continue;
            }
            while (($value & 0x80) === 0) {
                $value <<= 1;
                $bits++;
            }
            return $bits;
        }
        return $bits;
    }
}
