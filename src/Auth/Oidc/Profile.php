<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

/** Who signed in, as the provider describes them. */
final readonly class Profile
{
    /**
     * @param string $subject the provider's permanent identifier for the person, never a name they can change
     * @param string $email lower-cased; empty when the provider shared none
     * @param bool $emailVerified whether the provider vouches that the address belongs to the person
     * @param list<string> $names what to call them here, the best first
     */
    public function __construct(
        public string $subject,
        public string $email,
        public bool $emailVerified,
        public array $names,
    ) {
    }

    /**
     * Cleans up what a provider sent: an address that is none counts as not given, and is not
     * vouched for.
     *
     * @param array<array-key, mixed> $names
     */
    public static function of(string $subject, mixed $email, bool $emailVerified, array $names): self
    {
        $email = is_string($email) && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? mb_strtolower($email) : '';
        $usable = [];
        foreach ($names as $name) {
            if (!is_string($name)) {
                continue;
            }
            // A user name that is an e-mail address: only the part before the @.
            $name = str_contains($name, '@') ? (string) strstr($name, '@', true) : $name;
            $name = mb_substr(trim((string) preg_replace('/\p{C}+/u', '', $name)), 0, 50);
            if ($name !== '') {
                $usable[] = $name;
            }
        }
        return new self($subject, $email, $email !== '' && $emailVerified, array_values(array_unique($usable)));
    }
}
