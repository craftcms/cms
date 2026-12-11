<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers;

use CraftCms\Cms\Cp\SiteSwitcher;
use CraftCms\Cms\Element\ElementSources as ElementSourcesService;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Http\Controllers\Concerns\AppliesStoredViewState;
use CraftCms\Cms\Http\Controllers\Concerns\RedirectsToShownSource;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\ViewModels\EntryIndexViewModel;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Facades\ElementSources;
use CraftCms\Cms\Support\Facades\Sections;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

use function CraftCms\Cms\cp_redirect;

/**
 * @since 6.0.0
 */
readonly class ContentIndexController
{
    use AppliesStoredViewState;
    use RedirectsToShownSource;

    public function __invoke(ElementIndexRequest $request, string $page, ?string $sectionHandle = null): Response|RedirectResponse
    {
        $pageRedirect = $this->pageRedirect($request, $page, $sectionHandle);

        if ($pageRedirect !== null) {
            return $pageRedirect;
        }

        $makeViewModel = fn (): EntryIndexViewModel => new EntryIndexViewModel(
            request: $request,
            page: $page,
            sectionHandle: $sectionHandle,
        );
        $viewModel = $makeViewModel();

        if ($viewModel->showSiteMenu()) {
            app(SiteSwitcher::class)->scopeToSite();
        }

        return $this->singleRedirect($request, $viewModel)
            ?? $this->shownSourceRedirect($request, $viewModel, $sectionHandle !== null && $sectionHandle !== '')
            ?? Inertia::render('content/Index', [$this->withStoredViewState($request, $viewModel, $makeViewModel)]);
    }

    /**
     * Sends a page that has no source the user can open to the section's own
     * page, when the URL names one, or else to the first page. Sources that
     * aren't arranged into named pages are all listed on `content/entries`.
     */
    private function pageRedirect(ElementIndexRequest $request, string $page, ?string $sectionHandle): ?RedirectResponse
    {
        $redirect = fn (string $uri): RedirectResponse => cp_redirect(
            $request->query() === [] ? $uri : $uri.'?'.http_build_query($request->query()),
        );
        $pages = ElementSources::getPages(Entry::class);
        $pageNameId = ElementSources::pageNameId($page);

        if ($pages->contains(fn (string $name): bool => ElementSources::pageNameId($name) === $pageNameId)) {
            return null;
        }

        if ($sectionHandle !== null && $sectionHandle !== '') {
            $sectionUri = Sections::getSectionByHandle($sectionHandle)?->getCpIndexUri();

            if ($sectionUri !== null && $sectionUri !== "content/$page/$sectionHandle") {
                return $redirect($sectionUri);
            }
        }

        $firstPage = $pages->first(fn (string $name): bool => $name !== '');

        if ($firstPage !== null || $pageNameId !== 'entries') {
            return $redirect(sprintf('content/%s', $firstPage !== null ? ElementSourcesService::pageSlug($firstPage) : 'entries'));
        }

        return null;
    }

    /**
     * Sends a single's source, and a page that opens on one, to the single's
     * entry: its index would only list the entry the person came to edit.
     *
     * A source named by `?source=` keeps its index, so the listing stays
     * reachable.
     */
    private function singleRedirect(ElementIndexRequest $request, EntryIndexViewModel $viewModel): ?RedirectResponse
    {
        if ($request->filled('source') || ! $request->isMethod('GET')) {
            return null;
        }

        $key = $viewModel->source()['key'] ?? null;

        if (! is_string($key) || ! preg_match('/^section:(.+)$/', $key, $matches)) {
            return null;
        }

        $section = Sections::getSectionByUid($matches[1]);

        if ($section?->type !== SectionType::Single) {
            return null;
        }

        $url = Entry::find()
            ->sectionId($section->id)
            ->siteId($viewModel->siteId())
            ->status(null)
            ->one()
            ?->getCpEditUrl();

        return $url !== null ? redirect($url) : null;
    }
}
