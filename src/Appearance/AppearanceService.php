<?php

declare(strict_types=1);

namespace Inferno\Appearance;

use GdImage;
use Inferno\Emoji\EmojiRepository;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\UploadedFile;
use Inferno\Media\Raster;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\View\Runtime;

/**
 * The board's own look: accent colour, background tone and corners, the
 * colour scheme for visitors who chose none, logos for both schemes, the
 * site icon and custom CSS.
 *
 * Everything is written to the appearance store (public/data/appearance, or
 * a bucket shared by several servers, each keeping copies there for the web
 * server to send) under names that change with their content, so browsers
 * and proxies can keep the files forever and the Content Security Policy
 * stays at style-src 'self'. The theme (accent, tone, corners) is one
 * stylesheet, used everywhere; custom CSS is another, left out of the Admin
 * CP, so a mistake in it can always be undone there.
 */
final readonly class AppearanceService
{
    public const int MAX_CSS_LENGTH = 50_000;
    public const array SCHEMES = ['auto', 'light', 'dark'];
    private const int MAX_IMAGE_BYTES = 2 * 1024 * 1024;
    /** Logos are shown up to 40 px high; stored at twice that for sharp screens. */
    private const int LOGO_HEIGHT = 80;
    private const int LOGO_MAX_WIDTH = 640;
    /** Site icon files: the favicon, Apple's home screen icon, the app icons, and the app icon masks may crop. */
    private const array ICON_FILES = ['32', '180', '192', '512', 'maskable'];
    private const int ICON_MIN_SIDE = 192;

    public function __construct(
        private Settings $settings,
        private LookFiles $files,
        private EmojiRepository $emoji,
    ) {
    }

    public function theme(): Theme
    {
        $tone = SurfaceTone::tryFrom($this->settings->string(Setting::BackgroundTone)) ?? SurfaceTone::Warm;
        $corners = CornerStyle::tryFrom($this->settings->string(Setting::Corners)) ?? CornerStyle::Standard;
        return Theme::of($this->accentColour(), $tone, $corners);
    }

    /** The chosen accent colour ("#rrggbb"), or null for the built-in one. */
    private function accentColour(): ?string
    {
        return CssColor::hex($this->settings->string(Setting::AccentColour));
    }

    /** The colour scheme for visitors who have not chosen one: auto, light or dark. */
    public function defaultScheme(): string
    {
        $scheme = $this->settings->string(Setting::DefaultTheme);
        return in_array($scheme, self::SCHEMES, true) ? $scheme : 'auto';
    }

    public function saveTheme(Theme $theme, string $defaultScheme): void
    {
        $this->settings->save([
            Setting::AccentColour->value => $theme->colour ?? '',
            Setting::BackgroundTone->value => $theme->tone->value,
            Setting::Corners->value => $theme->corners->value,
            Setting::DefaultTheme->value => in_array($defaultScheme, self::SCHEMES, true) ? $defaultScheme : 'auto',
            Setting::ThemeStylesheet->value => $this->write('theme', $theme->css(), $this->settings->string(Setting::ThemeStylesheet)),
        ]);
    }

    public function customCss(): string
    {
        return $this->settings->string(Setting::CustomCss);
    }

    public function setCustomCss(string $css): void
    {
        $css = str_replace(["\r\n", "\r"], "\n", trim($css));
        if (mb_strlen($css) > self::MAX_CSS_LENGTH) {
            throw new ValidationException(['custom_css' => Runtime::translator()->get('appearance.css_too_long', ['max' => self::MAX_CSS_LENGTH])]);
        }
        // A stylesheet cannot end the <link> it is loaded by, but stray NUL bytes have no place in it.
        $css = str_replace("\0", '', $css);
        $this->settings->save([
            Setting::CustomCss->value => $css,
            Setting::CustomStylesheet->value => $this->write('custom', $css === '' ? '' : "/* Custom CSS, added in the Admin CP. */\n" . $css . "\n", $this->settings->string(Setting::CustomStylesheet)),
        ]);
    }

    /**
     * Stores a new logo, for both schemes or (with $dark) for the dark one:
     * decoded and re-encoded as WebP (which drops metadata and anything
     * hidden in the file), scaled to a fixed height.
     */
    public function uploadLogo(UploadedFile $file, bool $dark = false): void
    {
        $field = $dark ? 'logo_dark' : 'logo';
        $source = $this->decode($file, $field, 'appearance.logo_invalid', 16);
        $height = max(1, min(self::LOGO_HEIGHT, imagesy($source)));
        $width = max(1, (int) round(imagesx($source) * $height / imagesy($source)));
        if ($width > self::LOGO_MAX_WIDTH) {
            $width = self::LOGO_MAX_WIDTH;
            $height = max(1, (int) round(imagesy($source) * $width / imagesx($source)));
        }
        $scaled = Raster::scaled($source, $width, $height);

        $temporary = LookFiles::temporary();
        try {
            if (!imagewebp($scaled, $temporary, 90)) {
                throw new ValidationException([$field => Runtime::translator()->get('appearance.logo_invalid')]);
            }
            // The name carries the hash (for caching) and the size (for the page layout).
            $name = sprintf('logo-%s-%dx%d.webp', substr((string) hash_file('sha256', $temporary), 0, 16), $width, $height);
            $this->files->keep($name, $temporary);
        } finally {
            @unlink($temporary);
        }
        $setting = $dark ? Setting::LogoDark : Setting::Logo;
        $previous = $this->settings->string($setting);
        $this->settings->save([$setting->value => $name]);
        $this->removeUnused($previous);
    }

    /** Removes the dark logo, or (without $dark) both: a dark logo is only shown next to the other. */
    public function removeLogo(bool $dark = false): void
    {
        $settings = $dark ? [Setting::LogoDark] : [Setting::Logo, Setting::LogoDark];
        $previous = array_map($this->settings->string(...), $settings);
        $this->settings->save(array_fill_keys(array_map(static fn (Setting $setting): string => $setting->value, $settings), ''));
        array_map($this->removeUnused(...), $previous);
    }

    public function logoWithTitle(): bool
    {
        return $this->settings->bool(Setting::LogoWithTitle);
    }

    public function setLogoWithTitle(bool $withTitle): void
    {
        $this->settings->save([Setting::LogoWithTitle->value => $withTitle]);
    }

    /**
     * Makes the site icon from one image: centred on a square, re-encoded
     * as PNG in the sizes browsers and phones ask for. The Apple icon and
     * the maskable app icon get a white background (they are shown without
     * transparency), the maskable one with room for the mask to crop.
     */
    public function uploadIcon(UploadedFile $file): void
    {
        $source = $this->decode($file, 'icon', 'appearance.icon_invalid', 64);
        $side = max(imagesx($source), imagesy($source));
        if ($side < self::ICON_MIN_SIDE) {
            throw new ValidationException(['icon' => Runtime::translator()->get('appearance.icon_too_small', ['size' => self::ICON_MIN_SIDE])]);
        }
        $square = Raster::canvas($side, $side);
        imagecopy($square, $source, intdiv($side - imagesx($source), 2), intdiv($side - imagesy($source), 2), 0, 0, imagesx($source), imagesy($source));

        $images = [
            '32' => self::scaled($square, 32, 32, false),
            '180' => self::scaled($square, 180, 180, true),
            '192' => self::scaled($square, 192, 192, false),
            '512' => self::scaled($square, 512, 512, false),
            // Masks may crop to a circle of 80 % of the width: the icon keeps to the middle.
            'maskable' => self::scaled($square, 512, 388, true),
        ];
        $written = [];
        try {
            foreach ($images as $size => $image) {
                $written[$size] = $temporary = LookFiles::temporary();
                if (!imagepng($image, $temporary, 9)) {
                    throw new ValidationException(['icon' => Runtime::translator()->get('appearance.icon_invalid')]);
                }
            }
            $base = 'icon-' . substr(hash('sha256', implode('', array_map(static fn (string $path): string => (string) hash_file('sha256', $path), $written))), 0, 16);
            foreach ($written as $size => $temporary) {
                $this->files->keep($base . '-' . $size . '.png', $temporary);
            }
        } finally {
            array_map(static fn (string $path): bool => @unlink($path), $written);
        }
        $previous = $this->settings->string(Setting::SiteIcon);
        $this->settings->save([Setting::SiteIcon->value => $base]);
        if ($previous !== $base) {
            $this->removeIconFiles($previous);
        }
    }

    public function removeIcon(): void
    {
        $previous = $this->settings->string(Setting::SiteIcon);
        $this->settings->save([Setting::SiteIcon->value => '']);
        $this->removeIconFiles($previous);
    }

    /** Back to the built-in look: theme, colour scheme, logos and icon. Custom CSS stays. */
    public function reset(): void
    {
        $files = [$this->settings->string(Setting::Logo), $this->settings->string(Setting::LogoDark)];
        $icon = $this->settings->string(Setting::SiteIcon);
        $this->saveTheme(Theme::builtIn(), 'auto');
        $this->settings->save([Setting::Logo->value => '', Setting::LogoDark->value => '', Setting::LogoWithTitle->value => false, Setting::SiteIcon->value => '']);
        array_map($this->removeUnused(...), $files);
        $this->removeIconFiles($icon);
    }

    /**
     * What every page needs: the stylesheets, logos and icons, and the
     * colours browsers paint their own interface in.
     *
     * @return array{theme: ?string, custom: ?string, logo: array{url: string, width: int, height: int}|null, logoDark: array{url: string, width: int, height: int}|null, showTitle: bool, icon: array{32: string, 180: string, 192: string, 512: string, maskable: string}|null, colours: array{light: string, dark: string}}
     */
    public function forPages(): array
    {
        $logo = $this->logo(Setting::Logo);
        $icon = $this->settings->string(Setting::SiteIcon);
        $tone = SurfaceTone::tryFrom($this->settings->string(Setting::BackgroundTone)) ?? SurfaceTone::Warm;
        return [
            'theme' => $this->url($this->settings->string(Setting::ThemeStylesheet)),
            'custom' => $this->url($this->settings->string(Setting::CustomStylesheet)),
            'logo' => $logo,
            // A dark logo only makes sense next to a logo for the light scheme.
            'logoDark' => $logo !== null ? $this->logo(Setting::LogoDark) : null,
            'showTitle' => $logo === null || $this->settings->bool(Setting::LogoWithTitle),
            'icon' => $icon === '' ? null : array_combine(self::ICON_FILES, array_map(fn (string $size): string => (string) $this->iconUrl($size), self::ICON_FILES)),
            'colours' => SurfacePalette::browserColours($tone, Theme::surfaceHue($this->accentColour())),
        ];
    }

    /** The address of one size of the board's own site icon (32, 180, 192, 512, maskable), or null for the built-in one. */
    public function iconUrl(string $size): ?string
    {
        $icon = $this->settings->string(Setting::SiteIcon);
        return $icon === '' || !in_array($size, self::ICON_FILES, true) ? null : $this->url($icon . '-' . $size . '.png');
    }

    /** @return array{url: string, width: int, height: int}|null */
    private function logo(Setting $setting): ?array
    {
        $name = $this->settings->string($setting);
        $url = $this->url($name);
        return $url !== null && preg_match('/-(\d+)x(\d+)\.webp$/', $name, $m) === 1
            ? ['url' => $url, 'width' => intdiv((int) $m[1], 2), 'height' => intdiv((int) $m[2], 2)]
            : null;
    }

    private function url(string $name): ?string
    {
        return $name === '' ? null : LookFiles::url($name);
    }

    /** An uploaded image decoded by GD, or a validation error for $field. */
    private function decode(UploadedFile $file, string $field, string $error, int $minSide): GdImage
    {
        $invalid = new ValidationException([$field => Runtime::translator()->get($error)]);
        if (!$file->isValid() || $file->size > self::MAX_IMAGE_BYTES
            || !in_array($file->detectedMimeType(), ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            throw $invalid;
        }
        $info = @getimagesize($file->path);
        if ($info === false || $info[0] < $minSide || $info[1] < $minSide || $info[0] * $info[1] > 30_000_000) {
            throw $invalid;
        }
        return Raster::read($file->path) ?? throw $invalid;
    }

    /** $square scaled to $inner pixels, centred on a $size canvas (white with $solid, else transparent). */
    private static function scaled(GdImage $square, int $size, int $inner, bool $solid): GdImage
    {
        $image = Raster::canvas($size, $size);
        if ($solid) {
            imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
            imagealphablending($image, true);
        }
        $offset = intdiv($size - $inner, 2);
        imagecopyresampled($image, $square, $offset, $offset, 0, 0, $inner, $inner, imagesx($square), imagesy($square));
        return $image;
    }

    /** Writes a stylesheet named after its content; returns its name ('' for none). */
    private function write(string $kind, string $css, string $previous): string
    {
        if ($css === '') {
            $this->removeFile($previous);
            return '';
        }
        $name = $kind . '-' . substr(hash('sha256', $css), 0, 16) . '.css';
        $this->files->keepContents($name, $css);
        if ($previous !== $name) {
            $this->removeFile($previous);
        }
        return $name;
    }

    /** Deletes a logo file once no setting names it any more (the same image can be both logos). */
    private function removeUnused(string $name): void
    {
        foreach ([Setting::Logo, Setting::LogoDark] as $setting) {
            if ($this->settings->string($setting) === $name) {
                return;
            }
        }
        $this->removeFile($name);
    }

    /** Deletes a stylesheet or logo this service wrote (nothing else in the directory). */
    private function removeFile(string $name): void
    {
        if ($name !== '' && preg_match('/^[a-z]+-[0-9a-f]{16}(-\d+x\d+)?\.(css|webp)$/', $name) === 1) {
            $this->files->remove($name);
        }
    }

    private function removeIconFiles(string $base): void
    {
        if (preg_match('/^icon-[0-9a-f]{16}$/', $base) !== 1) {
            return;
        }
        $this->files->remove(...array_map(static fn (string $size): string => $base . '-' . $size . '.png', self::ICON_FILES));
    }

    /**
     * The files the board's look uses now: its stylesheets, logos, the sizes
     * of its site icon and its own emoji.
     *
     * @return list<string>
     */
    public function currentFiles(): array
    {
        $files = array_map($this->settings->string(...), [Setting::ThemeStylesheet, Setting::CustomStylesheet, Setting::Logo, Setting::LogoDark]);
        $icon = $this->settings->string(Setting::SiteIcon);
        if ($icon !== '') {
            foreach (self::ICON_FILES as $size) {
                $files[] = $icon . '-' . $size . '.png';
            }
        }
        return array_values(array_unique(array_filter([...$files, ...$this->emoji->files()], static fn (string $file): bool => $file !== '')));
    }

    public function isCurrentFile(string $name): bool
    {
        return in_array($name, $this->currentFiles(), true);
    }
}
