<?php
declare(strict_types=1);

namespace DRESeo\Controller;

use DRESeo\Controller\Concern\SendsResponses;
use DRESeo\Service\CitationData;
use DRESeo\Service\CitationExport;
use DRESeo\Service\DefaultSite;
use DRESeo\Service\LinkedDataIdentity;
use DRESeo\Service\SettingsGate;
use DRESeo\Service\SiteLanguages;
use DRESeo\Service\SiteScope;
use DRESeo\Service\ViewLocale;
use Laminas\Authentication\AuthenticationService;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\AbstractActionController;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\SiteRepresentation;

/**
 * /cite/:id/:format — single-item citation downloads (BibTeX, RIS, CSL-JSON,
 * plain text).
 *
 * Reuses the {@see CitationData} mapping + {@see CitationExport} serialisers that
 * back the theme's "Cite this record" rail, so a reader can save a record
 * straight into Zotero / Mendeley / EndNote / a LaTeX bibliography. Only public
 * items resolve. A work exports as its own type; an authority record (person,
 * place, subject heading, …) exports as a web page of the database, the same
 * entry citation the record page shows.
 *
 * The URL baked into the export is the record's persistent identifier — its
 * DRE Linked Data URI (`/resource/{id}`, which 303s to the page) — else the
 * *default site's* item page, so a downloaded citation points at the same
 * address regardless of which site the reader came from. A record the default
 * site does not hold (the ICDL bibliography, which lives on its own site and
 * has no Linked Data URI) is cited at, and named after, the first public site
 * that holds it: never at an AMIRA address that would not show it.
 *
 * `?lang=fr`, which a French page's links carry ({@see CitationExport::url()}),
 * asks for the export in French: the plain-text citation, the types the module
 * words itself, and the title and publisher of the French version of that site,
 * so that a download agrees with the citation shown beside it.
 *
 * The downloads are open to scripts on any origin (CORS) and revalidate by
 * their ETag alone (see {@see \DRESeo\Service\HttpCache}). Anonymous
 * downloads may be cached for five minutes. Authenticated downloads are private and must not be stored.
 */
class CitationController extends AbstractActionController
{
    use SendsResponses;

    public function __construct(
        private readonly CitationData $citationData,
        private readonly CitationExport $citationExport,
        private readonly ApiManager $api,
        private readonly SettingsGate $settings,
        private readonly DefaultSite $defaultSite,
        private readonly AuthenticationService $authentication,
        private readonly LinkedDataIdentity $identity,
        private readonly SiteScope $siteScope,
        private readonly SiteLanguages $languages,
    ) {
    }

    public function indexAction(): Response
    {
        if (!$this->settings->isOn('dre_seo_citation_meta', true)) {
            return $this->respondWithStatus(404);
        }

        $id = (int) $this->params()->fromRoute('id', 0);
        $format = (string) $this->params()->fromRoute('format', '');
        if ($id <= 0 || !isset(CitationExport::FORMATS[$format])) {
            return $this->respondWithStatus(404);
        }

        $item = $this->resolveItem($id);
        if ($item === null) {
            return $this->respondWithStatus(404);
        }

        $site = $this->citationSite($item);
        if ($site === false) {
            return $this->respondWithStatus(404);
        }
        $language = $this->params()->fromQuery(CitationExport::LANGUAGE_PARAM, '');
        $locale = ViewLocale::citationLocale(is_string($language) ? $language : '');
        if ($site !== null && $locale !== CitationExport::DEFAULT_LOCALE) {
            $site = $this->languages->siteIn($locale, $site, $item) ?? $site;
        }
        $record = $this->citationData->build(
            $item,
            $this->identity->uri($item) ?? $this->itemUrl($item, $site),
            $site?->title(),
            $this->siteScope->publisherName($site)
        );
        $body = $this->citationExport->serialize($record, $format, $locale);
        if ($body === null) {
            return $this->respondWithStatus(404);
        }

        [, $contentType] = CitationExport::FORMATS[$format];
        $headers = ['Access-Control-Allow-Origin' => '*'];
        // A public item may expose additional values to an authenticated reader.
        if ($this->authentication->hasIdentity()) {
            $headers['Cache-Control'] = 'private, no-store';
        }

        return $this->respondCacheable(
            $body,
            $contentType,
            $headers,
            ['Content-Disposition' => 'attachment; filename="' . $this->citationExport->filename($record, $format) . '"']
        );
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    private function resolveItem(int $id): ?ItemRepresentation
    {
        try {
            $item = $this->api->read('items', $id)->getContent();
        } catch (\Throwable $e) {
            return null;
        }

        return $item instanceof ItemRepresentation && $item->isPublic() ? $item : null;
    }

    /**
     * The site a downloaded citation names and links to: the default site
     * when it holds the item (or the item cannot say), else the first public
     * site that does. Returns false when the item explicitly belongs only to
     * private sites (or no site at all), so `/cite` refuses to mint a dead
     * default-site URL for a private-site record.
     */
    private function citationSite(ItemRepresentation $item): SiteRepresentation|null|false
    {
        $default = $this->defaultSite->get();
        try {
            $sites = $item->sites();
        } catch (\Throwable $e) {
            return $default;
        }
        if ($default === null || isset($sites[$default->id()])) {
            return $default;
        }
        foreach ($sites as $site) {
            if ($site instanceof SiteRepresentation && $site->isPublic()) {
                return $site;
            }
        }
        return false;
    }

    /** The citation site's public page URL — the citation's stable canonical. */
    private function itemUrl(ItemRepresentation $item, ?SiteRepresentation $site): ?string
    {
        if (!$site) {
            return null;
        }
        try {
            $url = (string) $item->siteUrl($site->slug(), true);
        } catch (\Throwable $e) {
            return null;
        }

        return $url !== '' ? $url : null;
    }
}
