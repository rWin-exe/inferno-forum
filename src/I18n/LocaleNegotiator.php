<?php

declare(strict_types=1);

namespace Inferno\I18n;

use Inferno\Http\Request;
use Inferno\Session\Session;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\User\User;

/**
 * Chooses the interface language for a request.
 *
 * For a member: the language they chose, or their browser's if they let the
 * board follow it. For a guest: the one they picked (kept in the session),
 * then — if the board allows it — their browser's. Where none of these is
 * installed, the board's default language. Forums in one language come
 * before a guest's browser; see Inferno\Forum\LanguageSections.
 */
final readonly class LocaleNegotiator
{
    public function __construct(
        private Translator $translator,
        private Settings $settings,
    ) {
    }

    public function resolve(?User $user, Session $session, Request $request): string
    {
        $available = $this->available();

        if ($user !== null && $user->localeAuto && !$request->isApi()) {
            // An API key's program is no browser: it gets the language the member last read in.
            $browser = $this->fromBrowser($request);
            if ($browser !== null) {
                return $browser;
            }
        }
        if ($user !== null && in_array($user->locale, $available, true)) {
            return $user->locale;
        }
        return $this->picked($session) ?? ($user === null ? $this->forGuest($request) : $this->defaultLocale());
    }

    /** The language a guest picked on the board, if it is still installed. */
    public function picked(Session $session): ?string
    {
        $picked = $session->get('locale');
        return is_string($picked) && in_array($picked, $this->available(), true) ? $picked : null;
    }

    /** The language of a guest who has not chosen one: the browser's, where allowed, else the board's. */
    public function forGuest(Request $request): string
    {
        $browser = $this->settings->bool(Setting::DetectBrowserLanguage) ? $this->fromBrowser($request) : null;
        return $browser ?? $this->defaultLocale();
    }

    /** The installed language the browser asks for, or null when it asks for none of them. */
    public function fromBrowser(Request $request): ?string
    {
        return self::fromAcceptLanguage((string) $request->header('accept-language'), $this->available());
    }

    /**
     * The language to use for a member outside a request of theirs (e-mails):
     * their own choice if it is still installed, else the board default.
     */
    public function forMember(string $preferred): string
    {
        return in_array($preferred, $this->available(), true) ? $preferred : $this->defaultLocale();
    }

    public function defaultLocale(): string
    {
        $default = $this->settings->string(Setting::DefaultLocale);
        return in_array($default, $this->available(), true) ? $default : 'en';
    }

    /**
     * Installed interface languages (a directory in resources/lang each).
     *
     * @return list<string>
     */
    public function available(): array
    {
        $locales = $this->translator->availableLocales();
        sort($locales);
        return $locales;
    }

    /**
     * Installed languages with their names in their own language, e.g.
     * ['de' => 'Deutsch', 'en' => 'English'].
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        $options = [];
        foreach ($this->available() as $locale) {
            $name = \Locale::getDisplayName($locale, $locale) ?: $locale;
            $options[$locale] = mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
        }
        return $options;
    }

    /**
     * Best match for an Accept-Language header ("de-CH,de;q=0.9,en;q=0.7").
     * Region subtags fall back to the base language; q=0 excludes a language.
     *
     * @param list<string> $available installed codes, e.g. ['de', 'en', 'pt_BR']
     */
    public static function fromAcceptLanguage(string $header, array $available): ?string
    {
        $installed = [];
        foreach ($available as $code) {
            $installed[strtolower(str_replace('_', '-', $code))] = $code;
        }

        $ranked = [];
        foreach (explode(',', substr($header, 0, 512)) as $index => $part) {
            $pieces = array_map(trim(...), explode(';', $part));
            $tag = strtolower(str_replace('_', '-', $pieces[0]));
            if ($tag === '' || $tag === '*' || preg_match('/^[a-z]{1,8}(-[a-z0-9]{1,8})*$/', $tag) !== 1) {
                continue;
            }
            $quality = 1.0;
            foreach (array_slice($pieces, 1) as $parameter) {
                if (preg_match('/^q=([01](?:\.\d{0,3})?)$/i', $parameter, $m) === 1) {
                    $quality = min(1.0, (float) $m[1]);
                }
            }
            if ($quality > 0) {
                // Stable ordering: equal weights keep the order the browser sent.
                $ranked[] = [$quality, -$index, $tag];
            }
        }
        rsort($ranked);

        foreach ($ranked as [, , $tag]) {
            if (isset($installed[$tag])) {
                return $installed[$tag];
            }
            $base = strstr($tag, '-', true);
            if ($base !== false && isset($installed[$base])) {
                return $installed[$base];
            }
        }
        return null;
    }
}
