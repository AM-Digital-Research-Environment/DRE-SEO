<?php
declare(strict_types=1);

namespace DRESeo\Controller\Admin;

use DRESeo\Form\PageSeoForm;
use DRESeo\Service\DefaultSite;
use DRESeo\Service\IndexNowKey;
use DRESeo\Service\PageSeoStore;
use DRESeo\Service\PingRepository;
use DRESeo\Service\ProjectResolver;
use DRESeo\Service\SettingsGate;
use DRESeo\Service\SiteScope;
use DRESeo\Service\SitemapGenerator;
use DRESeo\Service\TemplateCoverage;
use Laminas\Http\Request as HttpRequest;
use Laminas\Http\Response as HttpResponse;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\SiteRepresentation;

/**
 * Admin → SEO. A status dashboard (what is configured, sitemap URLs + counts,
 * regenerate button) and a table for the manual per-static-page SEO overrides.
 */
class SeoController extends AbstractActionController
{
    public function __construct(
        private readonly SitemapGenerator $generator,
        private readonly PageSeoStore $pageSeoStore,
        private readonly ApiManager $api,
        private readonly SettingsGate $settings,
        private readonly DefaultSite $defaultSite,
        private readonly ?ProjectResolver $projects = null,
        private readonly ?PingRepository $pingRepository = null,
        private readonly ?TemplateCoverage $templates = null,
        private readonly ?SiteScope $siteScope = null,
    ) {
    }

    public function dashboardAction(): ViewModel
    {
        $site = $this->resolveSite();
        $hostUrl = $site ? $this->hostUrl($site) : '';
        $indexNowKey = $this->settings->text('dre_seo_indexnow_key');

        // ConfirmForm's button reads "Confirm" unless told otherwise; the
        // dashboard and OPERATIONS.md call it Regenerate. The view points it
        // at the regenerate route.
        $confirmForm = $this->getForm(\Omeka\Form\ConfirmForm::class);
        $confirmForm->setButtonLabel('Regenerate'); // @translate

        $siteRows = $this->siteRows();

        $view = new ViewModel([
            'site'           => $site,
            'siteRows'       => $siteRows,
            'gscConfigured'  => $this->settings->text('dre_seo_gsc_verification') !== '',
            'jsonLdEnabled'  => $this->settings->isOn('dre_seo_jsonld_enabled', true),
            'citationEnabled' => $this->settings->isOn('dre_seo_citation_meta', true),
            'sitemapEnabled' => $this->settings->isOn('dre_seo_sitemap_enabled', true),
            'noindexSite'    => $this->settings->isOn('dre_seo_noindex_site'),
            'pingEnabled'    => $this->settings->isOn('dre_seo_ping_enabled'),
            'indexNowKey'    => $indexNowKey,
            // The /{key}.txt route only matches a hex key; a stored key of any
            // other shape can never be served, so nothing is queued or sent.
            'indexNowKeyValid' => $indexNowKey === '' || IndexNowKey::isValid($indexNowKey),
            'queueCounts'    => $this->queueCounts(),
            // Null when there is nothing to check against or the query fails.
            'unmappedTemplates' => $this->templates?->unmapped(),
            'unmappedClasses'   => $this->templates?->unmappedClasses(),
            'sitemapUrl'     => $hostUrl ? $hostUrl . '/sitemap.xml' : '',
            'robotsUrl'      => $hostUrl ? $hostUrl . '/robots.txt' : '',
            // The item sets the sitemap lists: less those redirecting to their project.
            'counts'         => $site
                ? $this->generator->counts($site->id(), $this->projects?->redirectsEnabled((int) $site->id()) ?? false)
                : ['items' => 0, 'itemSets' => 0, 'pages' => 0],
            'confirmForm'    => $confirmForm,
        ]);
        return $view->setTemplate('dre-seo/admin/seo/dashboard');
    }

    public function regenerateAction()
    {
        if ($this->isPost()) {
            $form = $this->getForm(\Omeka\Form\ConfirmForm::class);
            $form->setData($this->params()->fromPost());
            if ($form->isValid()) {
                $this->generator->clearCache();
                $this->messenger()->addSuccess('Sitemap cache cleared — it will be rebuilt on the next request.'); // @translate
            } else {
                $this->messenger()->addError('Invalid form submission.'); // @translate
            }
        }
        return $this->redirect()->toRoute('admin/dre-seo');
    }

    public function pagesAction()
    {
        $slug = trim((string) $this->params()->fromQuery('site', ''));
        $site = $slug !== '' ? $this->siteBySlug($slug) : $this->resolveSite();
        if (!$site) {
            $this->messenger()->addError('No site found.'); // @translate
            return $this->redirect()->toRoute('admin/dre-seo');
        }
        $options = $slug !== '' ? ['query' => ['site' => $site->slug()]] : [];
        return $this->renderSitePages($site, 'admin/dre-seo/pages', [], $options);
    }

    /** Sites → {site} → Static pages SEO. */
    public function sitePagesAction(): ViewModel|HttpResponse
    {
        $slug = trim((string) $this->params()->fromRoute('site-slug', ''));
        $site = $slug !== '' ? $this->siteBySlug($slug) : null;
        if (!$site) {
            $this->messenger()->addError('No site found.'); // @translate
            return $this->redirect()->toRoute('admin/dre-seo');
        }
        return $this->renderSitePages(
            $site,
            'admin/site/slug/dre-seo-pages',
            ['site-slug' => $site->slug()],
            []
        );
    }

    /**
     * @param array<string,mixed> $routeParams
     * @param array<string,mixed> $routeOptions
     */
    private function renderSitePages(
        SiteRepresentation $site,
        string $routeName,
        array $routeParams,
        array $routeOptions
    ): ViewModel|HttpResponse {
        $this->pageSeoStore->setSite($site->id());
        $form = $this->getForm(PageSeoForm::class);
        // The pages this user can see: the rows the table shows and saves.
        $pages = $this->api->search('site_pages', ['site_id' => $site->id()])->getContent();

        if ($this->isPost()) {
            // The overrides are a setting of the site, which Omeka lets only
            // the site's owner and administrators change.
            if (!$site->userIsAllowed('update')) {
                $this->messenger()->addError('You may not change this site’s settings.'); // @translate
                return $this->redirect()->toRoute($routeName, $routeParams, $routeOptions);
            }
            $post = $this->params()->fromPost();
            $form->setData($post);
            if ($form->isValid()) {
                $this->pageSeoStore->replacePages(
                    (array) ($post['pages'] ?? []),
                    array_map(static fn ($page): int => (int) $page->id(), $pages)
                );
                // A page set to noindex leaves the pages sitemap now, not when
                // the cached copy expires.
                $this->generator->clearCache((int) $site->id());
                $this->messenger()->addSuccess('Static-page SEO saved.'); // @translate
                return $this->redirect()->toRoute($routeName, $routeParams, $routeOptions);
            }
            $this->messenger()->addError('Invalid form submission.'); // @translate
        }

        $view = new ViewModel([
            'site'       => $site,
            'pages'      => $pages,
            'overrides'  => $this->pageSeoStore->all(),
            'form'       => $form,
            'formAction' => $this->url()->fromRoute($routeName, $routeParams, $routeOptions),
        ]);
        return $view->setTemplate('dre-seo/admin/seo/pages');
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    private function resolveSite(): ?SiteRepresentation
    {
        return $this->defaultSite->get();
    }

    private function siteBySlug(string $slug): ?SiteRepresentation
    {
        if ($this->siteScope !== null) {
            return $this->siteScope->siteBySlug($slug);
        }
        try {
            $site = $this->api->read('sites', ['slug' => $slug])->getContent();
            return $site instanceof SiteRepresentation ? $site : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Per-site summary rows for the Admin → SEO dashboard.
     *
     * @return list<array{
     *   site:SiteRepresentation,
     *   isDefault:bool,
     *   isPublic:bool,
     *   noindex:bool,
     *   sitemapIncluded:bool,
     *   sitemapUrl:string,
     *   omekaJsonLdEnabled:bool,
     *   counts:array{items:int,itemSets:int,pages:int},
     * }>
     */
    private function siteRows(): array
    {
        if ($this->siteScope === null) {
            return [];
        }
        $rows = [];
        foreach ($this->siteScope->allSites() as $site) {
            $siteUrl = $this->siteUrl($site);
            $hostUrl = $this->hostUrl($site);
            $isPublic = !method_exists($site, 'isPublic') || (bool) $site->isPublic();
            $rows[] = [
                'site'               => $site,
                'isDefault'          => $this->siteScope->isDefaultSite($site),
                'isPublic'           => $isPublic,
                'noindex'            => $this->siteScope->isSiteClosed((int) $site->id()),
                'sitemapIncluded'    => $this->siteScope->sitemapIncluded($site),
                'sitemapUrl'         => $this->siteScope->sitemapUrl($site, $hostUrl, $siteUrl),
                'omekaJsonLdEnabled' => $this->siteScope->hasOmekaJsonLdEnabled($site),
                'counts'             => $this->generator->counts(
                    (int) $site->id(),
                    $this->projects?->redirectsEnabled((int) $site->id()) ?? false
                ),
            ];
        }
        return $rows;
    }

    private function siteUrl(SiteRepresentation $site): string
    {
        return rtrim(
            $this->url()->fromRoute('site', ['site-slug' => $site->slug()], ['force_canonical' => true]),
            '/'
        );
    }

    private function hostUrl(SiteRepresentation $site): string
    {
        $siteUrl = $this->url()->fromRoute('site', ['site-slug' => $site->slug()], ['force_canonical' => true]);
        $parts = parse_url($siteUrl);
        $host = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
        if (!empty($parts['port'])) {
            $host .= ':' . $parts['port'];
        }
        return $host;
    }

    /**
     * The IndexNow outbox's pending and failed URLs, or null when it cannot be
     * read (a database error): the dashboard then says nothing rather than
     * failing.
     *
     * @return array{pending:int,failed:int}|null
     */
    private function queueCounts(): ?array
    {
        if ($this->pingRepository === null) {
            return null;
        }
        try {
            return $this->pingRepository->counts();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Whether this is a form submission (Laminas types the request as any Stdlib request). */
    private function isPost(): bool
    {
        $request = $this->getRequest();
        return $request instanceof HttpRequest && $request->isPost();
    }
}
