<?php
declare(strict_types=1);

namespace DRESeo\Service;

use DRESeo\Service\Citation\Creator;
use DRESeo\Service\Concern\ResourceValueReader;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Api\Representation\SiteRepresentation;
use Omeka\Api\Representation\ValueRepresentation;

/**
 * Builds schema.org JSON-LD documents for resource and site pages.
 *
 * The resource template id selects the @type (see the 'dre_seo.structured_data'
 * config map). Descriptive records get an entity shape — a Person, Place,
 * Organization, ResearchProject, DefinedTerm (a subject heading or other
 * vocabulary term) or Periodical (a journal) — with their authority links as
 * `sameAs`. Everything else gets a scholarly "creative work" shape: authors in
 * natural name order, dates, identifiers, subjects, language, coverage,
 * containment and funding. All values are read through the representation API,
 * so labels of linked authority items come for free via displayTitle().
 *
 * Google renders only a few of these types as rich results (Article, Video,
 * Dataset in Dataset Search, Breadcrumb); the rest still state what each page
 * is about for any consumer that reads schema.org.
 *
 * With DRE Linked Data installed, the record and every linked record it names
 * (authors, containers, affiliations, subjects, places …) carry their permanent
 * resource URI as `@id`, so a harvester reading the page and a Linked Data
 * client dereferencing the URI see one identity. `url` stays the record page.
 * A linked record is typed as its own page types it (a research item's project
 * is a ResearchProject, not a CreativeWork), whatever role it plays here,
 * unless its page is a DefinedTerm ({@see linkedType()}).
 *
 * forResource() is the entry point for a record page. The BreadcrumbList is
 * {@see BreadcrumbTrail}'s trail, the one dreBreadcrumb() shows; the
 * catalogue Dataset, an item set's CollectionPage and a Dataset record's
 * distribution are built by {@see CollectionNodes}.
 */
class StructuredData
{
    use ResourceValueReader;

    /** Types that describe a thing rather than a work: they take no authors, dates or containers. */
    private const ENTITY_TYPES = [
        'Person', 'Place', 'Organization', 'ResearchProject',
        'DefinedTerm', 'Periodical', 'BookSeries',
    ];

    /** Article types whose container is a periodical. */
    private const PERIODICAL_PARTS = ['ScholarlyArticle', 'NewsArticle', 'Article', 'BlogPosting'];

    /**
     * What a research item's conditionsOfAccess says after its access rights,
     * unless the dre_seo_access_statement setting says otherwise.
     */
    public const ACCESS_STATEMENT = 'AMIRA holds the description of this material, not the material itself. Requests for access go to the research project named in the record.'; // @translate

    private ?string $resolvedAccessStatement = null;

    private readonly BreadcrumbTrail $breadcrumbTrail;

    private readonly CollectionNodes $collections;

    /**
     * @param array<int,string> $templateTypes resource template id => schema @type
     * @param array{access_free?:array<string,bool>,access_statement?:\Closure|string|null} $options
     *        access_free: access-right label => whether that access is free;
     *        access_statement: the sentence a research item's conditionsOfAccess
     *        ends with (a closure is resolved on first use, so it is translated
     *        in the page's locale)
     * @param BreadcrumbTrail|null $breadcrumbTrail the trail the BreadcrumbList
     *        states; without one, a record is placed in its item set only
     * @param array{templates?:array<int|string,int|string>,types?:array<string,string>} $classDispatch
     *        templates whose records take their @type from their resource
     *        class (`dre_seo.class_dispatch`), and the type per class term
     */
    public function __construct(
        private readonly array $templateTypes,
        private readonly string $defaultType = 'CreativeWork',
        private readonly ?CitationKindMap $kinds = null,
        private readonly ?LinkedDataIdentity $identity = null,
        private readonly array $options = [],
        ?BreadcrumbTrail $breadcrumbTrail = null,
        private readonly array $classDispatch = [],
        private readonly ?SiteScope $siteScope = null,
    ) {
        $this->breadcrumbTrail = $breadcrumbTrail ?? new BreadcrumbTrail();
        $this->collections = new CollectionNodes();
    }

    /**
     * @param string|null $image       the resource's own image — never a site-wide
     *                                 fallback, which would claim the site logo
     *                                 depicts the person or the book
     * @param string|null $description the page description, when the caller has
     *                                 already worked it out
     * @return array<mixed>
     */
    public function forResource(
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site,
        ?string $canonical,
        ?string $image,
        ?string $description = null
    ): array {
        $type = $this->typeFor($resource);
        $videoEmbed = null;
        $videoContentUrl = null;
        if ($type === 'VideoObject') {
            $videoEmbed = $this->youTubeEmbed($resource);
            $videoContentUrl = $this->mediaVideoUrl($resource);
            if ($image === null && $videoEmbed === null && $videoContentUrl === null) {
                // Google rejects VideoObject when neither thumbnailUrl nor a
                // playable URL (embedUrl / contentUrl) exists.
                $type = $this->defaultType;
            }
        }

        $data = array_filter([
            '@context' => 'https://schema.org',
            '@id'      => $this->identity?->uri($resource),
            '@type'    => $type,
            // A media titled with its source URL is named by its item, as
            // the page title is.
            'name'     => $this->resourceTitle($resource),
        ], static fn ($value) => $value !== null);
        if ($canonical) {
            $data['url'] = $canonical;
        }
        if ($image) {
            $data['image'] = $image;
            if ($type === 'VideoObject') {
                // Google requires thumbnailUrl for video rich results. Omeka's
                // YouTube ingester exposes the video thumbnail as primary media.
                $data['thumbnailUrl'] = $image;
            }
        }
        // description is required for Dataset and universally useful; fall back
        // to a typed sentence — mirroring the <meta name="description"> — so it
        // is never absent. Dataset Search reads at most 5000 characters.
        $data['description'] = $this->clip(
            $description
                ?? $this->firstString($resource, self::DESCRIPTION_TERMS)
                ?? $this->fallbackDescription($resource)
        );

        $sameAs = $this->sameAsFor($resource);
        if ($type === 'VideoObject') {
            $watchUrl = $this->uris($resource, 'fabio:hasURL')[0] ?? null;
            if ($watchUrl !== null) {
                $sameAs[] = $watchUrl;
                $sameAs = array_values(array_unique($sameAs));
            }
        }
        if ($sameAs) {
            $data['sameAs'] = $sameAs;
        }

        if (in_array($type, self::ENTITY_TYPES, true)) {
            $this->decorateEntity($data, $type, $resource, $site);
        } elseif ($type === 'Event') {
            $this->decorateEvent($data, $resource, $site);
        } else {
            $this->decorateWork($data, $type, $resource, $site, $videoEmbed, $videoContentUrl);
        }

        $modified = $this->modifiedAtom($resource);
        if ($modified !== null) {
            $data['dateModified'] = $modified;
        }

        return $data;
    }

    /**
     * The terms a work's authors are read from: its kind's list, the one its
     * citation reads. Signposting's `author` links read it too.
     *
     * @return list<string>
     */
    public function authorTerms(AbstractResourceEntityRepresentation $resource): array
    {
        return ($this->kinds?->forResource($resource) ?? CitationKind::Item)->authorTerms();
    }

    /**
     * The IRIs a record is the same as: its allowlisted authority IRIs in
     * canonical form and its DOIs as https://doi.org/ IRIs. DRE Linked Data's
     * list when it publishes one, else the same rules applied here
     * ({@see identityUris()}), so the set does not change when that module is
     * switched on or off.
     *
     * @return string[]
     */
    public function sameAsFor(AbstractResourceEntityRepresentation $resource): array
    {
        return array_values(array_unique($this->identity?->sameAs($resource) ?? $this->identityUris($resource)));
    }

    /**
     * The schema.org @type a resource is published as, from its template. A
     * record without one (a media, as a rule) never looks the map up: PHP 8.5
     * deprecates null as an array key. A media page is a MediaObject, as its
     * Signposting `type` link says.
     */
    public function typeFor(AbstractResourceEntityRepresentation $resource): string
    {
        return $this->mappedType($resource)
            ?? ($resource instanceof MediaRepresentation ? 'MediaObject' : $this->defaultType);
    }

    /**
     * Whether the record describes a thing (a person, a project, a term …)
     * rather than a work: it takes no authors, here or in Signposting.
     */
    public function isEntity(AbstractResourceEntityRepresentation $resource): bool
    {
        return in_array($this->typeFor($resource), self::ENTITY_TYPES, true);
    }

    /**
     * The page's BreadcrumbList: the trail {@see BreadcrumbTrail} builds, the
     * one the theme shows through dreBreadcrumb().
     *
     * @return array<mixed>|null
     */
    public function breadcrumb(
        PhpRenderer $view,
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site,
        ?string $canonical
    ): ?array {
        return $this->breadcrumbTrail->breadcrumbList($view, $resource, $site, $canonical);
    }

    /**
     * The home page's WebSite node, which Google reads for the site name. The
     * SearchAction it once carried fed the sitelinks search box, which Google
     * retired in November 2024, so it is no longer emitted.
     *
     * @return array<mixed>
     */
    public function webSite(PhpRenderer $view, SiteRepresentation $site): array
    {
        $node = [
            '@context' => 'https://schema.org',
            '@type'    => 'WebSite',
            'name'     => $site->title(),
            'url'      => $this->homeUrl($view, $site),
        ];
        $publisherName = $this->siteScope?->publisherName($site);
        if ($publisherName !== null) {
            $publisher = ['@type' => 'Organization', 'name' => $publisherName];
            $publisherUrl = $this->siteScope?->publisherUrl($site);
            if ($publisherUrl !== null) {
                $publisher['url'] = $publisherUrl;
            }
            $node['publisher'] = $publisher;
        }
        return $node;
    }

    /**
     * The whole catalogue as a schema.org Dataset, for Google Dataset Search
     * ({@see CollectionNodes::dataset()}).
     *
     * @param array<string,mixed> $dataset `dreLinkedData()->dataset()`
     * @return array<mixed>|null
     */
    public function dataset(PhpRenderer $view, SiteRepresentation $site, array $dataset): ?array
    {
        return $this->collections->dataset($view, $site, $dataset);
    }

    /**
     * An item set's landing page: a CollectionPage about the set, which is
     * named by its own identity — its resource URI and sameAs IRIs.
     *
     * @return array<mixed>
     */
    public function collectionPage(
        PhpRenderer $view,
        AbstractResourceEntityRepresentation $itemSet,
        SiteRepresentation $site,
        string $url,
        string $description
    ): array {
        return $this->collections->collectionPage(
            $view,
            $itemSet,
            $site,
            $url,
            $description,
            $this->identity?->uri($itemSet),
            $this->sameAsFor($itemSet)
        );
    }

    // ─── @type-specific decoration ──────────────────────────────────────────

    /** @param array<mixed> $data */
    private function decorateEntity(
        array &$data,
        string $type,
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site
    ): void {
        // Every curated variant (dcterms:alternative), as one string or a list.
        $alternates = $this->labels($resource, 'dcterms:alternative');

        switch ($type) {
            case 'Person':
                // Records are titled "Surname, Forename"; schema.org's name is
                // the name as written, with the parts alongside, and the
                // inverted form is one more variant — unless it is the name.
                $creator = Creator::parse((string) $resource->displayTitle(), false);
                if ($creator->given !== null) {
                    $data['name'] = $creator->given . ' ' . $creator->family;
                    $data['givenName'] = $creator->given;
                    $data['familyName'] = $creator->family;
                    array_unshift($alternates, $creator->literal);
                }
                $affiliation = $this->oneOrMany($this->links($resource, ['dcterms:isPartOf'], $site, 'Organization'));
                if ($affiliation !== null) {
                    $data['affiliation'] = $affiliation;
                }
                break;

            case 'Place':
                $lat = $this->firstString($resource, ['schema:latitude', 'geo:lat']);
                $lng = $this->firstString($resource, ['schema:longitude', 'geo:long']);
                if ($lat !== null && $lng !== null && is_numeric($lat) && is_numeric($lng)) {
                    $data['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float) $lat, 'longitude' => (float) $lng];
                }
                $within = $this->firstLink($resource, 'dcterms:isPartOf', $site, 'Place');
                if ($within) {
                    $data['containedInPlace'] = $within;
                }
                break;

            case 'ResearchProject':
            case 'Organization':
                // A project may sit in more than one research section.
                $parent = $this->oneOrMany($this->links($resource, ['dcterms:isPartOf'], $site, 'Organization'));
                if ($parent !== null) {
                    $data['parentOrganization'] = $parent;
                }
                $funders = $this->links($resource, ['frapo:isFundedBy'], $site, 'Organization');
                if ($funders) {
                    $data['funder'] = $funders;
                }
                $members = $this->links($resource, ['foaf:member'], $site, 'Person');
                if ($members) {
                    $data['member'] = $members;
                }
                $identifier = $this->firstString($resource, ['dre:id']);
                if ($identifier !== null && $type !== 'Organization') {
                    $data['identifier'] = $identifier;
                }
                break;

            case 'DefinedTerm':
                // Subjects, languages, genres and tags share one template; the
                // vocabulary each belongs to is its dcterms:type.
                $scheme = $this->firstLabel($resource, 'dcterms:type');
                if ($scheme !== null) {
                    $data['inDefinedTermSet'] = ['@type' => 'DefinedTermSet', 'name' => $scheme];
                }
                break;

            case 'Periodical':
            case 'BookSeries':
                // A venue: its ISSN and who publishes it.
                $issn = $this->firstString($resource, ['bibo:issn', 'bibo:eissn']);
                if ($issn !== null) {
                    $data['issn'] = $issn;
                }
                $publisher = $this->firstLink($resource, 'dcterms:publisher', $site, 'Organization');
                if ($publisher) {
                    $data['publisher'] = $publisher;
                }
                break;
        }
        $name = $data['name'] ?? null;
        $alternates = array_values(array_unique(array_filter(
            $alternates,
            static fn (string $alternate): bool => $alternate !== '' && $alternate !== $name
        )));
        $alternateName = $this->oneOrMany($alternates);
        if ($alternateName !== null) {
            $data['alternateName'] = $alternateName;
        }
    }

    /**
     * One value as itself, several as a list, none as null: the shape a
     * single-valued property kept before it took more than one.
     *
     * @template T
     * @param list<T> $values
     * @return T|list<T>|null
     */
    private function oneOrMany(array $values): mixed
    {
        return match (count($values)) {
            0 => null,
            1 => $values[0],
            default => $values,
        };
    }

    /**
     * Valid schema.org/Event decoration: events take startDate, location and
     * organizer rather than CreativeWork properties (author, datePublished).
     *
     * @param array<mixed> $data
     */
    private function decorateEvent(
        array &$data,
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site
    ): void {
        $startDate = $this->isoDate($resource, ['dcterms:date', 'dcterms:issued', 'dcterms:created']);
        if ($startDate !== null) {
            $data['startDate'] = $startDate;
        }
        $locations = $this->nodes($resource, 'dcterms:spatial', 'Place');
        $location = $this->oneOrMany($locations);
        if ($location !== null) {
            $data['location'] = $location;
        }
        $organizers = $this->links($resource, ['dcterms:publisher'], $site, 'Organization');
        $organizer = $this->oneOrMany($organizers);
        if ($organizer !== null) {
            $data['organizer'] = $organizer;
        }
        $contributors = $this->links($resource, ['dcterms:creator', 'dcterms:contributor', 'marcrel:spk'], $site, 'Person');
        if ($contributors) {
            $data['contributor'] = $contributors;
        }
        $languages = $this->languageCodes($resource);
        if ($languages) {
            $data['inLanguage'] = count($languages) === 1 ? $languages[0] : $languages;
        }
        $subjects = $this->labels($resource, 'dcterms:subject');
        if ($subjects) {
            $data['keywords'] = implode(', ', $subjects);
        }
        $about = array_values(array_filter(
            $this->nodes($resource, 'dcterms:subject', 'DefinedTerm'),
            static fn (array $node) => isset($node['@id'])
        ));
        if ($about) {
            $data['about'] = $about;
        }
    }

    /** @param array<mixed> $data */
    private function decorateWork(
        array &$data,
        string $type,
        AbstractResourceEntityRepresentation $resource,
        SiteRepresentation $site,
        ?string $videoEmbed = null,
        ?string $videoContentUrl = null
    ): void {
        // The citation's author list, so the page's JSON-LD and its citation
        // name the same people: a podcast's host before any dcterms:creator.
        $authors = $this->links($resource, $this->authorTerms($resource), $site, 'Person');
        if ($authors) {
            // Google reads a Dataset's authors from `creator`; every other work
            // type uses `author`.
            $data[$type === 'Dataset' ? 'creator' : 'author'] = $authors;
        }
        // The citation's editors, as `editor` on every type (schema.org has it
        // on CreativeWork). The other contributors stay `contributor`;
        // marcrel:sde is the podcast sound engineer.
        $editors = $this->links($resource, self::EDITOR_TERMS, $site, 'Person');
        if ($editors) {
            $data['editor'] = $editors;
        }
        $contributors = $this->links($resource, ['dcterms:contributor', 'marcrel:sde'], $site, 'Person');
        if ($contributors) {
            $data['contributor'] = $contributors;
        }

        // ISO 8601, as precise as stored; a date that names no year is left out.
        $published = $this->isoDate($resource, ['dcterms:issued', 'dcterms:date']);
        $created = $this->isoDate($resource, ['dcterms:created']);
        if ($type === 'VideoObject') {
            // Google requires uploadDate on a video: when it was published,
            // else made, else when the record was created.
            $upload = $published ?? $created ?? $this->createdAtom($resource);
            if ($upload !== null) {
                $data['uploadDate'] = $upload;
            }
            if ($published === null && $created !== null) {
                $data['dateCreated'] = $created;
            }
        } elseif ($published !== null) {
            $data['datePublished'] = $published;
        } elseif ($created !== null) {
            $data['dateCreated'] = $created;
        }

        // BCP 47 tags ("de"), not labels ("German").
        $languages = $this->languageCodes($resource);
        if ($languages) {
            $data['inLanguage'] = count($languages) === 1 ? $languages[0] : $languages;
        }

        $subjects = $this->labels($resource, 'dcterms:subject');
        if ($subjects) {
            $data['keywords'] = implode(', ', $subjects);
        }
        // keywords is text; the subject headings that are records of their own
        // are also named as nodes, by their resource URI.
        $about = array_values(array_filter(
            $this->nodes($resource, 'dcterms:subject', 'DefinedTerm'),
            static fn (array $node) => isset($node['@id'])
        ));
        if ($about) {
            $data['about'] = $about;
        }

        $places = $this->nodes($resource, 'dcterms:spatial', 'Place');
        if ($places) {
            $data['spatialCoverage'] = $places;
        }

        // The DOI identifies the published version; it is an identifier and
        // `sameAs`, never the record's own @id or url.
        $doi = $this->doi($resource);
        if ($doi !== null) {
            $data['identifier'] = [
                '@type'      => 'PropertyValue',
                'propertyID' => 'DOI',
                'value'      => $doi,
                'url'        => IdentityAuthorities::doiIri($doi),
            ];
        }
        $isbn = $this->isbn($resource);
        if ($isbn !== null && $type === 'Book') {
            $data['isbn'] = $isbn;
        }
        $pageCount = $type === 'Book' ? $this->pageCount($resource) : null;
        if ($pageCount !== null) {
            $data['numberOfPages'] = (int) $pageCount;
        }
        [$pageFirst, $pageLast] = $this->pageBounds($resource);
        if (in_array($type, ['ScholarlyArticle', 'NewsArticle', 'Article', 'Chapter'], true)) {
            if ($pageFirst !== null) {
                $data['pageStart'] = $pageFirst;
            }
            if ($pageLast !== null) {
                $data['pageEnd'] = $pageLast;
            }
        }

        $partOf = $this->firstLink($resource, 'dcterms:isPartOf', $site, null);
        if ($partOf) {
            $this->containment($data, $type, $partOf, $resource, $isbn);
        }

        // A linked publisher or degree grantor keeps its resource URI and page.
        $publisher = $this->firstLink($resource, 'dcterms:publisher', $site, 'Organization');
        if ($publisher) {
            $data['publisher'] = $publisher;
        }
        if ($type === 'Thesis') {
            $grantor = $this->firstLink($resource, 'marcrel:dgg', $site, 'Organization');
            if ($grantor) {
                $data['sourceOrganization'] = $grantor;
            }
        }
        $funders = $this->links($resource, ['frapo:isFundedBy'], $site, 'Organization');
        if ($funders) {
            $data['funder'] = $funders;
        }

        // license is a recommended field for Dataset and valid on any creative
        // work; emit it whenever the item carries one. No default is asserted.
        $license = $this->licenseValue($resource);
        if ($license !== null) {
            $data['license'] = $license;
        }

        if ($this->isResearchItem($resource)) {
            $this->accessConditions($data, $resource, $site);
        }

        $duration = $this->firstString($resource, ['dcterms:extent']);
        if ($duration !== null && preg_match('/\AP(?:\d|T\d)/', $duration)) {
            $data['duration'] = $duration;
        }

        if ($type === 'VideoObject') {
            $embed = $videoEmbed ?? $this->youTubeEmbed($resource);
            if ($embed !== null) {
                // Google takes embedUrl when the file itself (contentUrl) is
                // not published, as for a YouTube video.
                $data['embedUrl'] = $embed;
            }
            if ($videoContentUrl !== null) {
                $data['contentUrl'] = $videoContentUrl;
            }
        }
        if ($type === 'PodcastEpisode') {
            $episode = $this->firstString($resource, ['bibo:number']);
            if ($episode !== null) {
                $data['episodeNumber'] = $episode;
            }
        }
        if ($type === 'Dataset') {
            $this->collections->distribution($data, $resource, $site);
        }
    }

    /**
     * The container: an article's periodical (nested in its volume and issue
     * when those are known), a chapter's book, a podcast episode's series; any
     * other work just isPartOf it. A linked container is typed as its own page
     * types it — a research item's project is a ResearchProject — and only a
     * container known by name alone takes the type its role implies.
     *
     * @param array<mixed> $data
     * @param array<string,mixed> $partOf a {@see firstLink()} node
     */
    private function containment(
        array &$data,
        string $type,
        array $partOf,
        AbstractResourceEntityRepresentation $resource,
        ?string $isbn
    ): void {
        // A container on the authority template (a podcast series, a playlist)
        // is typed by its role, as linkedType() does for every other link.
        $mapped = $partOf['@type'] ?? null;
        $node = static fn (string $roleType, array $extra = []): array => array_filter(
            ['@type' => $mapped === null || $mapped === 'DefinedTerm' ? $roleType : $mapped] + $partOf + $extra,
            static fn ($value) => $value !== null && $value !== ''
        );

        if (in_array($type, self::PERIODICAL_PARTS, true)) {
            $periodical = $node('Periodical', array_filter(['issn' => $this->firstString($resource, ['bibo:issn'])]));
            $volume = $this->firstString($resource, ['bibo:volume']);
            $issue = $this->firstString($resource, ['bibo:issue']);
            if ($volume !== null) {
                $periodical = ['@type' => 'PublicationVolume', 'volumeNumber' => $volume, 'isPartOf' => $periodical];
            }
            if ($issue !== null) {
                $periodical = ['@type' => 'PublicationIssue', 'issueNumber' => $issue, 'isPartOf' => $periodical];
            }
            $data['isPartOf'] = $periodical;
            return;
        }
        match ($type) {
            'Chapter' => $data['isPartOf'] = $node('Book', array_filter(['isbn' => $isbn])),
            'PodcastEpisode' => $data['partOfSeries'] = $node('PodcastSeries'),
            'Book' => $data['isPartOf'] = $node('BookSeries'),
            default => $data['isPartOf'] = $node('CreativeWork'),
        };
    }

    // ─── Value readers ──────────────────────────────────────────────────────

    /**
     * A non-empty description when the resource carries no literal one and the
     * caller supplied none, so the field is always present.
     */
    private function fallbackDescription(AbstractResourceEntityRepresentation $resource): string
    {
        $title = trim((string) $resource->displayTitle());
        $classLabel = $resource->resourceClass() ? ucfirst((string) $resource->resourceClass()->label()) : null;
        if ($classLabel && $title !== '') {
            return sprintf('%s: %s.', $classLabel, $title);
        }
        return $title !== '' ? $title . '.' : ($classLabel ?? 'Record') . '.';
    }

    /**
     * The resource's licence ({@see Licence}): its URL when it resolves to one
     * — a licence registry URL on the linked licence item, or the canonical
     * creativecommons.org URL of a well-known label — else, for a linked
     * licence item, a CreativeWork named by its label under its resource URI,
     * else the literal text.
     *
     * @return string|array<string,string>|null
     */
    private function licenseValue(AbstractResourceEntityRepresentation $resource): string|array|null
    {
        $licence = Licence::of($resource);
        if ($licence === null) {
            return null;
        }
        if ($licence->url !== null) {
            return $licence->url;
        }
        if ($licence->item !== null) {
            return array_filter([
                '@type' => 'CreativeWork',
                '@id'   => $this->identity?->uri($licence->item),
                'name'  => $licence->name,
            ], static fn ($value) => $value !== null);
        }
        return $licence->name;
    }

    /**
     * A research item's conditions of access. AMIRA holds the description,
     * not the material: the access rights it records (dcterms:accessRights,
     * "Public", "Group", "Individual", "No Raw Data") are followed by the
     * statement that requests go to the project. `isAccessibleForFree` is set
     * only when every access right recorded decides it.
     *
     * @param array<mixed> $data
     */
    private function accessConditions(
        array &$data,
        AbstractResourceEntityRepresentation $resource,
        ?SiteRepresentation $site = null
    ): void {
        $rights = $this->labels($resource, 'dcterms:accessRights');
        $statement = $this->accessStatement($site);
        $conditions = array_values(array_filter([...$rights, $statement], static fn ($text) => $text !== null && $text !== ''));
        if ($conditions) {
            $data['conditionsOfAccess'] = count($conditions) === 1 ? $conditions[0] : $conditions;
        }

        $free = [];
        $map = array_change_key_case((array) ($this->options['access_free'] ?? []), CASE_LOWER);
        foreach ($rights as $right) {
            $key = mb_strtolower(trim($right));
            if (!array_key_exists($key, $map)) {
                return; // an access right that decides nothing: say nothing
            }
            $free[] = (bool) $map[$key];
        }
        $free = array_unique($free);
        if (count($free) === 1) {
            $data['isAccessibleForFree'] = $free[0];
        }
    }

    private function accessStatement(?SiteRepresentation $site = null): ?string
    {
        $siteOwn = $this->siteScope?->accessStatement($site);
        if ($siteOwn !== null) {
            return $siteOwn;
        }
        if ($this->resolvedAccessStatement === null) {
            $statement = $this->options['access_statement'] ?? null;
            if ($statement instanceof \Closure) {
                try {
                    $statement = $statement();
                } catch (\Throwable $e) {
                    $statement = null;
                }
            }
            $this->resolvedAccessStatement = is_string($statement) ? trim($statement) : '';
        }
        return $this->resolvedAccessStatement !== '' ? $this->resolvedAccessStatement : null;
    }

    /** Direct video file URL from an item's attached media, when present. */
    private function mediaVideoUrl(AbstractResourceEntityRepresentation $resource): ?string
    {
        if (!$resource instanceof ItemRepresentation) {
            return null;
        }
        try {
            foreach ($resource->media() as $media) {
                if (!$media instanceof MediaRepresentation) {
                    continue;
                }
                $mime = (string) ($media->mediaType() ?? '');
                if ($mime !== '' && str_starts_with(strtolower($mime), 'video/')) {
                    $url = (string) ($media->originalUrl() ?? '');
                    if ($url !== '') {
                        return $url;
                    }
                }
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /** When the Omeka record was created, as an ISO 8601 timestamp. */
    private function createdAtom(AbstractResourceEntityRepresentation $resource): ?string
    {
        try {
            $created = method_exists($resource, 'created') ? $resource->created() : null;
        } catch (\Throwable $e) {
            return null;
        }
        return $created instanceof \DateTimeInterface ? $created->format(DATE_ATOM) : null;
    }

    /** The embed URL of a YouTube video, from its watch URL. */
    private function youTubeEmbed(AbstractResourceEntityRepresentation $resource): ?string
    {
        foreach ($this->uris($resource, 'fabio:hasURL') as $uri) {
            if (preg_match('~(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $uri, $m)) {
                return 'https://www.youtube.com/embed/' . $m[1];
            }
        }
        return null;
    }

    private function modifiedAtom(AbstractResourceEntityRepresentation $resource): ?string
    {
        try {
            $modified = $resource->modified();
        } catch (\Throwable $e) {
            return null;
        }
        return $modified instanceof \DateTimeInterface ? $modified->format(DATE_ATOM) : null;
    }

    /**
     * Linked resources for the first of $terms that has values. A person is
     * named in natural order with the parts alongside; a creator linked to an
     * Organisation record is an Organization, never split.
     *
     * @param string[] $terms
     * @return array<array<string,string>>
     */
    private function links(
        AbstractResourceEntityRepresentation $resource,
        array $terms,
        SiteRepresentation $site,
        string $type
    ): array {
        $out = [];
        // The first populated term's people, each once ({@see agentsOf()}).
        foreach ($this->agentsOf($resource, $terms) as ['label' => $label, 'linked' => $linked]) {
            $isOrganization = $type === 'Organization' || ($this->kinds?->isOrganization($linked) ?? false);
            $roleType = $isOrganization ? 'Organization' : $type;
            $node = $this->agent($label, $linked ? $this->linkedType($linked, $roleType) : $roleType);
            if ($linked) {
                $node = $this->identified($node, $linked);
                try {
                    $node['url'] = $linked->siteUrl($site->slug(), true);
                } catch (\Throwable $e) {
                    // no url
                }
            }
            $out[] = $node;
        }
        return $out;
    }

    /**
     * One node per distinct value of $term: a linked record by its title and
     * resource URI, a literal by its text.
     *
     * @return array<int,array<string,string>>
     */
    private function nodes(AbstractResourceEntityRepresentation $resource, string $term, string $type): array
    {
        $out = [];
        foreach ($resource->value($term, ['all' => true]) as $value) {
            if (!$value instanceof ValueRepresentation) {
                continue;
            }
            $linked = $value->valueResource();
            $label = $linked ? trim((string) $linked->displayTitle()) : trim(strip_tags((string) $value));
            if ($label === '' || isset($out[$label])) {
                continue;
            }
            $node = ['@type' => $linked ? $this->linkedType($linked, $type) : $type, 'name' => $label];
            $out[$label] = $linked ? $this->identified($node, $linked) : $node;
        }
        return array_values($out);
    }

    /**
     * $node with the linked record's resource URI as its `@id`, right after
     * its `@type`, when DRE Linked Data publishes one.
     *
     * @param array<string,string> $node
     * @return array<string,string>
     */
    private function identified(array $node, AbstractResourceEntityRepresentation $linked): array
    {
        $uri = $this->identity?->uri($linked);
        if ($uri === null) {
            return $node;
        }
        return ['@type' => $node['@type'], '@id' => $uri] + $node;
    }

    /** @return array<string,string> */
    private function agent(string $label, string $type): array
    {
        if ($type !== 'Person') {
            return ['@type' => $type, 'name' => $label];
        }
        $creator = Creator::parse($label, false);
        if ($creator->given === null) {
            return ['@type' => 'Person', 'name' => $label];
        }
        return [
            '@type'      => 'Person',
            'name'       => $creator->given . ' ' . $creator->family,
            'givenName'  => $creator->given,
            'familyName' => (string) $creator->family,
        ];
    }

    /**
     * The first value of $term as a node: a linked record typed as its own
     * page types it, with its resource URI and page; a literal by its name,
     * typed $roleType. A null $roleType leaves a literal untyped, for the
     * caller to type by role ({@see containment()}).
     *
     * @return array<string,string>|null
     */
    private function firstLink(
        AbstractResourceEntityRepresentation $resource,
        string $term,
        SiteRepresentation $site,
        ?string $roleType
    ): ?array {
        $value = $resource->value($term);
        if (!$value instanceof ValueRepresentation) {
            return null;
        }
        $linked = $value->valueResource();
        if ($linked) {
            $url = null;
            try {
                $url = $linked->siteUrl($site->slug(), true);
            } catch (\Throwable $e) {
                // ignore
            }
            return array_filter([
                '@type' => $roleType !== null ? $this->linkedType($linked, $roleType) : $this->mappedType($linked),
                '@id'   => $this->identity?->uri($linked),
                'name'  => (string) $linked->displayTitle(),
                'url'   => $url,
            ], static fn ($value) => $value !== null && $value !== '');
        }
        $name = trim(strip_tags((string) $value));
        return $name !== '' ? array_filter(['@type' => $roleType, 'name' => $name], static fn ($value) => $value !== null) : null;
    }

    /**
     * The type a linked record is given: the type its own page declares, when
     * its template is mapped, else the type the role implies. A vocabulary
     * term is the exception: AMIRA keeps podcast series, playlists, partner
     * categories and sponsors on the authority template, and schema.org gives
     * a DefinedTerm no place as a series, a parent organisation or a funder,
     * so the role's type wins there.
     */
    private function linkedType(AbstractResourceEntityRepresentation $linked, string $roleType): string
    {
        $mapped = $this->mappedType($linked);

        return $mapped === null || ($mapped === 'DefinedTerm' && $roleType !== 'DefinedTerm') ? $roleType : $mapped;
    }

    /**
     * The @type the template map gives a record, or null when its template is
     * not mapped. On a template dispatched by class, the class decides, and an
     * unnamed class takes the default type.
     */
    private function mappedType(AbstractResourceEntityRepresentation $resource): ?string
    {
        $templateId = $resource->resourceTemplate() ? $resource->resourceTemplate()->id() : null;
        if ($templateId !== null && in_array((int) $templateId, array_map('intval', (array) ($this->classDispatch['templates'] ?? [])), true)) {
            $class = $resource->resourceClass();
            $types = (array) ($this->classDispatch['types'] ?? []);
            return ($class && isset($types[$class->term()]) ? (string) $types[$class->term()] : null) ?? $this->defaultType;
        }
        return $templateId !== null && isset($this->templateTypes[$templateId]) ? $this->templateTypes[$templateId] : null;
    }

    /** The home page's own URL ({@see SiteHome::absoluteUrl()}). */
    private function homeUrl(PhpRenderer $view, SiteRepresentation $site): string
    {
        return SiteHome::absoluteUrl($view, $site);
    }
}
