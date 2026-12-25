<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Admin\PrivilegeGuard;
use Inferno\Appearance\AccentPalette;
use Inferno\Appearance\AppearanceService;
use Inferno\Appearance\CornerStyle;
use Inferno\Appearance\CssColor;
use Inferno\Appearance\SurfaceTone;
use Inferno\Appearance\Theme;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;

/**
 * The board's look, for administrators who may change settings: accent,
 * background tone, corners, the default colour scheme, logos and the site
 * icon. Custom CSS only for full administrators: a stylesheet can read what
 * a page shows (attribute selectors with background images), so it is no
 * tool to hand to delegated administrators.
 */
#[RouteGroup(prefix: '/admin/appearance', name: 'admin.appearance', middleware: [RequireAdmin::class])]
final class AppearanceController extends Controller
{
    public function __construct(
        private readonly AppearanceService $appearance,
        private readonly PrivilegeGuard $privileges,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $theme = $this->appearance->theme();
        return $this->render('admin/appearance', [
            'section' => 'appearance',
            // Not "theme": every page already has that, the visitor's colour scheme.
            'boardTheme' => $theme,
            'presets' => AccentPalette::PRESETS,
            'accentChoice' => match (true) {
                $theme->colour === null => 'default',
                in_array($theme->colour, AccentPalette::PRESETS, true) => $theme->colour,
                default => 'custom',
            },
            'tones' => SurfaceTone::cases(),
            'cornerStyles' => CornerStyle::cases(),
            'schemes' => AppearanceService::SCHEMES,
            'defaultScheme' => $this->appearance->defaultScheme(),
            'page' => $this->appearance->forPages(),
            'canEditCss' => $this->privileges->isFullAdministrator($visitor),
            'customCss' => $this->appearance->customCss(),
            'maxCss' => AppearanceService::MAX_CSS_LENGTH,
        ]);
    }

    /** Every token and the contrast for a set of choices, for the live preview. */
    #[Get('/preview', name: '.preview')]
    public function preview(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $colour = $this->chosenColour($request);
        $theme = Theme::of(
            is_string($colour) ? $colour : null,
            SurfaceTone::tryFrom($request->string('tone')) ?? SurfaceTone::Warm,
            CornerStyle::tryFrom($request->string('corners')) ?? CornerStyle::Standard,
        );
        return $this->json([
            'tokens' => $theme->tokens(all: true),
            'checks' => array_map(fn (array $check): array => [
                'label' => $this->t('appearance.check_' . $check['check'] . '_' . $check['theme']),
                'ratio' => round($check['ratio'], 1),
            ], $theme->checks()),
            'notes' => $this->notes($theme),
        ]);
    }

    #[Post('/theme', name: '.theme')]
    public function saveTheme(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $colour = $this->chosenColour($request);
        $errors = [];
        if ($colour === false) {
            $errors += $request->string('accent') === 'custom' ? ['accent_colour' => $this->t('appearance.colour_invalid')] : ['accent' => $this->t('validation.invalid')];
        }
        $tone = SurfaceTone::tryFrom($request->string('tone', SurfaceTone::Warm->value));
        $corners = CornerStyle::tryFrom($request->string('corners', CornerStyle::Standard->value));
        $scheme = $request->string('default_theme', 'auto');
        foreach (['tone' => $tone, 'corners' => $corners, 'default_theme' => in_array($scheme, AppearanceService::SCHEMES, true) ? $scheme : null] as $field => $value) {
            if ($value === null) {
                $errors[$field] = $this->t('validation.invalid');
            }
        }
        if ($errors !== [] || $tone === null || $corners === null) {
            throw new ValidationException($errors);
        }
        $before = $this->state();
        $this->appearance->saveTheme(Theme::of($colour, $tone, $corners), $scheme);
        $this->log->record($visitor, 'appearance_theme', changes: Changes::between($before, $this->state()));
        $this->flash($this->t('appearance.theme_saved'));
        return $this->redirect($this->url('admin.appearance', [], [], 'theme'));
    }

    /** A logo for both schemes, or (variant "dark") one for the dark scheme. */
    #[Post('/logo', name: '.logo')]
    public function saveLogo(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $dark = $request->string('variant') === 'dark';
        $field = $dark ? 'logo_dark' : 'logo';
        if ($request->bool('remove')) {
            $this->appearance->removeLogo($dark);
            $this->log->record($visitor, 'appearance_logo', details: [$field => 'removed']);
            $this->flash($this->t($dark ? 'appearance.logo_dark_removed' : 'appearance.logo_removed'));
        } else {
            $file = $request->file('logo') ?? throw new ValidationException([$field => $this->t('appearance.logo_invalid')]);
            $this->appearance->uploadLogo($file, $dark);
            $this->log->record($visitor, 'appearance_logo', details: [$field => 'uploaded']);
            $this->flash($this->t($dark ? 'appearance.logo_dark_saved' : 'appearance.logo_saved'));
        }
        return $this->redirect($this->url('admin.appearance', [], [], 'logo'));
    }

    #[Post('/logo-title', name: '.logo-title')]
    public function saveLogoTitle(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $before = $this->appearance->logoWithTitle();
        $this->appearance->setLogoWithTitle($request->bool('with_title'));
        $this->log->record($visitor, 'appearance_logo', changes: Changes::between(['logo_with_title' => $before], ['logo_with_title' => $request->bool('with_title')]));
        $this->flash($this->t('common.saved'));
        return $this->redirect($this->url('admin.appearance', [], [], 'logo'));
    }

    #[Post('/icon', name: '.icon')]
    public function saveIcon(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        if ($request->bool('remove')) {
            $this->appearance->removeIcon();
            $this->log->record($visitor, 'appearance_icon', details: ['icon' => 'removed']);
            $this->flash($this->t('appearance.icon_removed'));
        } else {
            $file = $request->file('icon') ?? throw new ValidationException(['icon' => $this->t('appearance.icon_invalid')]);
            $this->appearance->uploadIcon($file);
            $this->log->record($visitor, 'appearance_icon', details: ['icon' => 'uploaded']);
            $this->flash($this->t('appearance.icon_saved'));
        }
        return $this->redirect($this->url('admin.appearance', [], [], 'icon'));
    }

    #[Post('/reset', name: '.reset')]
    public function reset(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $before = $this->state();
        $this->appearance->reset();
        $this->log->record($visitor, 'appearance_reset', changes: Changes::between($before, $this->state()));
        $this->flash($this->t('appearance.reset_done'));
        return $this->redirect($this->url('admin.appearance'));
    }

    #[Post('/css', name: '.css')]
    public function saveCss(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        if (!$this->privileges->isFullAdministrator($visitor)) {
            throw new ForbiddenException($this->t('appearance.css_full_admins'));
        }
        $before = $this->appearance->customCss();
        $this->appearance->setCustomCss($request->string('custom_css'));
        $this->log->record($visitor, 'appearance_css', changes: Changes::between(['css' => $before], ['css' => $this->appearance->customCss()]));
        $this->flash($this->t('appearance.css_saved'));
        return $this->redirect($this->url('admin.appearance', [], [], 'css'));
    }

    /**
     * The accent a form chose: null for the built-in one, "#rrggbb" for a
     * ready-made or an own colour, false when what it sent is neither.
     */
    private function chosenColour(Request $request): string|false|null
    {
        $accent = $request->string('accent', 'default');
        return match (true) {
            $accent === 'default' => null,
            $accent === 'custom' => CssColor::hex($request->string('accent_colour')) ?? false,
            default => in_array($accent, AccentPalette::PRESETS, true) ? $accent : false,
        };
    }

    /**
     * Where a chosen colour is used darker or lighter, in words.
     *
     * @return list<string>
     */
    private function notes(Theme $theme): array
    {
        return array_map(
            fn (array $note): string => $this->t('appearance.adjusted_' . $note['part'], ['scheme' => $note['theme'], 'colour' => $note['colour']]),
            $theme->accent->notes,
        );
    }

    /**
     * The choices the admin log compares.
     *
     * @return array<string, int|string>
     */
    private function state(): array
    {
        $theme = $this->appearance->theme();
        return ['colour' => $theme->colour ?? 'built-in', 'tone' => $theme->tone->value, 'corners' => $theme->corners->value, 'default_theme' => $this->appearance->defaultScheme()];
    }
}
