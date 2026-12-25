<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\LoginRequiredException;
use Inferno\Http\Response;
use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\Translator;
use Inferno\Page\PageService;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;

use function Inferno\View\message_html;

/**
 * A page of the board's own (legal notice, rules, FAQ, …), in the reader's
 * language where it was written in it. An unpublished page is shown only to
 * the team, as a preview.
 */
final class PageController extends Controller
{
    public function __construct(
        private readonly PageService $pages,
        private readonly LocaleNegotiator $locales,
        private readonly Translator $translator,
    ) {
    }

    #[Get('/pages/{slug:slug}', name: 'page')]
    #[CacheForGuests]
    public function show(Visitor $visitor, string $slug): Response
    {
        $page = $this->pages->findBySlug($slug) ?? $this->notFound();
        $preview = !$page->isPublished;
        if ($preview && !$visitor->can(Permission::AdminSettings)) {
            $this->notFound();
        }
        if (!$page->isVisibleTo($visitor)) {
            // Guests may sign in to see a page for members; to others it does not exist.
            $visitor->isGuest ? throw new LoginRequiredException() : $this->notFound();
        }
        $text = $page->textFor($this->translator->locale(), $this->locales->defaultLocale()) ?? $this->notFound();
        return $this->render('pages/view', [
            'page' => $page,
            'text' => $text,
            'html' => message_html($this->pages->html($page, $text)),
            'preview' => $preview,
            'canEdit' => $visitor->can(Permission::AdminSettings),
        ]);
    }
}
