<?php
declare(strict_types=1);

namespace DRESeo\Service;

use DRESeo\Service\Citation\CitationRecord;
use DRESeo\Service\Citation\Creator;
use DRESeo\Service\Citation\IssuedDate;
use DRESeo\Service\Concern\ResourceValueReader;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ValueRepresentation;

/**
 * Builds a {@see CitationRecord} from a DRE item — the single source of truth
 * consumed by {@see CitationFormatter} (Chicago/APA/MLA text),
 * {@see CitationExport} (BibTeX/RIS/CSL-JSON), {@see CitationMeta} (the Highwire
 * tags) and the Citation view helper.
 *
 * This class knows the *archive*: which Omeka property holds which citation
 * field. The record it returns knows nothing about Omeka, and the formatters
 * that read it know nothing about either.
 *
 * Dispatch is by **resource template** via the {@see CitationKindMap}, and the
 * property conventions are:
 *   • the container (journal, proceedings, book, series, a research item's
 *     project) is the linked record in **dcterms:isPartOf**; a chapter's
 *     **dre:series** is its book's series, and its **bibo:volume** the book's
 *     number in that series; **dcterms:publisher**
 *     is its own field and doubles as a report's issuing body;
 *   • a thesis's awarding institution is its degree grantor (**marcrel:dgg**),
 *     and its degree is its resource class (fabio:MastersThesis, …);
 *   • authors come from the first populated of {@see CitationKind::authorTerms()},
 *     which reads a podcast's or video's host/speaker roles first, since they
 *     carry no dcterms:creator of their own; editors from EDITOR_TERMS;
 *   • dates are NumericDataTypes timestamps, read raw so month and day survive;
 *   • the accession id is **dre:id**; DOIs live in **bibo:doi**, ISBNs in
 *     **bibo:isbn13**;
 *   • a research item with a DOI or a **fabio:hasURL** is cited there, without
 *     the database name or its page here.
 *
 * Authority records (person, place, organisation, project, research section,
 * vocabulary term, journal) are not works. They build an *entry* record
 * instead — title, database, publisher, last-modified date — which the styles
 * cite as a page of the AMIRA database.
 */
final class CitationData
{
    use ResourceValueReader;

    /** Thesis degree per FaBiO class term; see {@see degree()}. */
    private const THESIS_DEGREES = [
        'fabio:DoctoralThesis' => 'doctoral',
        'fabio:MastersThesis' => 'masters',
        'fabio:BachelorsThesis' => 'bachelors',
    ];

    /** Watch-URL hosts that name a video platform. */
    private const PLATFORMS = [
        'youtube.com' => 'YouTube',
        'youtu.be' => 'YouTube',
        'vimeo.com' => 'Vimeo',
    ];

    /** Records kept per request by id; a CLI job building thousands keeps only the last few. */
    private const MEMO_SIZE = 64;

    /**
     * Built records, keyed by item id and timestamp, then URL and database
     * name. By id rather than by representation object: the meta tags, the
     * theme's record panel and the /cite download each hold their own
     * representation of the same item. The id is only
     * trusted together with the item's created/modified timestamp; a
     * representation that has neither is memoised per object instead.
     *
     * @var array<string,CitationRecord>
     */
    private array $built = [];

    /** @var \WeakMap<ItemRepresentation,array<string,CitationRecord>> */
    private \WeakMap $builtPerObject;

    /**
     * @param string|null $publisher who publishes the database, for entry
     *                               citations ("Africa Multiple Cluster of
     *                               Excellence, University of Bayreuth")
     */
    public function __construct(
        private readonly CitationKindMap $kinds,
        private readonly ?string $publisher = null,
    ) {
        $this->builtPerObject = new \WeakMap();
    }

    public function kind(?int $templateId): CitationKind
    {
        return $this->kinds->forTemplateId($templateId);
    }

    /**
     * Whether an item on this template is a citable *work* (not an authority
     * record). Authority records still get an entry citation from build(); this
     * is the question the Highwire tags and the theme's panel title ask.
     */
    public function isCitable(?int $templateId): bool
    {
        return !$this->kind($templateId)->isAuthorityRecord();
    }

    /**
     * Whether an item is a citable *work* (resolving class-dispatched templates
     * as well as fixed templates).
     */
    public function isCitableResource(ItemRepresentation $item): bool
    {
        return !$this->kinds->forResource($item)->isAuthorityRecord();
    }

    /**
     * The citation record for an item: a work, or an entry for an authority
     * record. Memoised per item, URL, database name and publisher for the
     * request: the record panel and the /cite download ask for the same one.
     *
     * @param string|null $url       the item's public (canonical) page URL
     * @param string|null $archive   the database the item is held in (the site title)
     * @param string|null $publisher per-site database publisher override for entry citations
     */
    public function build(
        ItemRepresentation $item,
        ?string $url = null,
        ?string $archive = null,
        ?string $publisher = null
    ): CitationRecord {
        $url = ($url !== null && $url !== '') ? $url : null;
        $archive = ($archive !== null && trim($archive) !== '') ? trim($archive) : null;
        $publisher = ($publisher !== null && trim($publisher) !== '') ? trim($publisher) : null;
        $variant = $url . "\0" . $archive . "\0" . $publisher;
        $stamp = $this->stamp($item);
        if ($stamp === null) {
            $records = $this->builtPerObject[$item] ?? [];
            if (!isset($records[$variant])) {
                $records[$variant] = $this->buildRecord($item, $url, $archive, $publisher);
                $this->builtPerObject[$item] = $records;
            }
            return $records[$variant];
        }

        $key = $item->id() . "\0" . CitationKindMap::templateId($item) . "\0" . $stamp . "\0" . $variant;
        if (!isset($this->built[$key])) {
            if (count($this->built) >= self::MEMO_SIZE) {
                array_shift($this->built);
            }
            $this->built[$key] = $this->buildRecord($item, $url, $archive, $publisher);
        }

        return $this->built[$key];
    }

    private function buildRecord(
        ItemRepresentation $item,
        ?string $url,
        ?string $archive,
        ?string $publisher
    ): CitationRecord {
        return $this->kinds->forResource($item)->isAuthorityRecord()
            ? $this->buildEntry($item, $url, $archive, $publisher)
            : $this->buildWork($item, $url, $archive);
    }

    /** When the item last changed (or was created), to the second; null when unknown. */
    private function stamp(ItemRepresentation $item): ?string
    {
        foreach (['modified', 'created'] as $method) {
            try {
                $date = method_exists($item, $method) ? $item->{$method}() : null;
            } catch (\Throwable $e) {
                $date = null;
            }
            if ($date instanceof \DateTimeInterface) {
                return $date->format('U');
            }
        }
        return null;
    }

    private function buildWork(ItemRepresentation $item, ?string $url, ?string $archive): CitationRecord
    {
        $kind = $this->kinds->forResource($item);

        // isPartOf is the container; a chapter's container IS its book title.
        $container = CitationRecord::tidyTitle($this->firstLabel($item, 'dcterms:isPartOf'));
        $abstract = $this->firstString($item, self::DESCRIPTION_TERMS);
        [$authorTerm, $authors] = $this->people($item, $kind->authorTerms());
        [$pageFirst, $pageLast] = $this->pageBounds($item);
        $volume = $this->firstString($item, ['bibo:volume']);
        // A chapter in a book in a series carries the series, and its volume
        // is the book's number there, not a volume of the book.
        $series = $kind === CitationKind::Chapter ? CitationRecord::tidyTitle($this->firstLabel($item, 'dre:series')) : null;
        $seriesNumber = $series !== null ? $volume : null;
        if ($series !== null) {
            $volume = null;
        }

        // A research item published elsewhere is cited where it lives: by its
        // DOI, else by the address its holder gives it (fabio:hasURL). Only a
        // record with neither is cited as held in this database, at its page
        // here. A publication's or video's fabio:hasURL is a full-text or
        // watch link, so those keep their page URL.
        $doi = $this->doi($item);
        if ($kind === CitationKind::Item) {
            $external = $this->uris($item, 'fabio:hasURL')[0] ?? null;
            if ($doi !== null || $external !== null) {
                $url = $external;
                $archive = null;
            }
        }

        return new CitationRecord(
            id: $item->id(),
            kind: $kind,
            title: CitationRecord::tidyTitle($this->firstString($item, ['dcterms:title']) ?? $this->displayTitle($item)),
            authors: $authors,
            editors: $this->people($item, self::EDITOR_TERMS)[1],
            issued: $this->issued($item),
            container: $kind === CitationKind::Chapter ? null : $container,
            publisher: $kind === CitationKind::Thesis
                ? ($this->firstLabel($item, 'marcrel:dgg') ?? $this->firstLabel($item, 'dcterms:publisher'))
                : $this->firstLabel($item, 'dcterms:publisher'),
            bookTitle: $kind === CitationKind::Chapter ? $container : null,
            volume: $volume,
            issue: $this->firstString($item, ['bibo:issue']),
            pageFirst: $pageFirst,
            pageLast: $pageLast,
            pageCount: in_array($kind, [CitationKind::Book, CitationKind::Report, CitationKind::Thesis], true)
                ? $this->pageCount($item)
                : null,
            issn: $this->firstString($item, ['bibo:issn']),
            isbn: $this->isbn($item),
            doi: $doi,
            url: $url,
            language: $this->firstLabel($item, 'dcterms:language'),
            languageCode: $this->languageCodes($item)[0] ?? null,
            abstract: $abstract !== null ? $this->clip($abstract) : null,
            keywords: $this->keywords($item),
            accession: $this->accession($item),
            degree: $kind === CitationKind::Thesis ? $this->degree($item) : null,
            place: $this->firstLabel($item, 'marcrel:pup'),
            number: $kind === CitationKind::Podcast ? $this->firstString($item, ['bibo:number']) : null,
            event: $kind === CitationKind::Conference ? $this->firstLabel($item, 'bibo:presentedAt') : null,
            platform: $kind === CitationKind::Video ? $this->platform($item) : null,
            // A research item's resource type is its form ("Moving image");
            // a publication's form is already its kind.
            genre: $kind === CitationKind::Item ? $this->firstLabel($item, 'dcterms:type') : null,
            // A research item is held in the archive, unless it is published
            // elsewhere (above); a publication is only catalogued there, so
            // naming AMIRA as its archive would mislead.
            archive: $kind === CitationKind::Item ? $archive : null,
            updated: $this->modifiedDate($item),
            authorRole: $authorTerm !== null ? $kind->roleFor($authorTerm) : null,
            series: $series,
            seriesNumber: $seriesNumber,
        );
    }

    /**
     * An authority record, cited as an entry of the database that holds it:
     * no creators, no publication date — the record's title, what kind of
     * record it is, the database, its publisher and when the record last
     * changed. A curated record changes over time, so that date is the one
     * that tells a reader which state of it was cited.
     */
    private function buildEntry(
        ItemRepresentation $item,
        ?string $url,
        ?string $archive,
        ?string $publisherOverride = null
    ): CitationRecord {
        $kind = $this->kinds->forResource($item);
        $rawPublisher = $publisherOverride ?? $this->publisher;
        $publisher = $rawPublisher !== null && trim($rawPublisher) !== '' ? trim($rawPublisher) : null;

        return new CitationRecord(
            id: $item->id(),
            kind: $kind,
            title: CitationRecord::tidyTitle($this->displayTitle($item) ?? $this->firstString($item, ['dcterms:title'])),
            publisher: $publisher,
            url: $url,
            accession: $this->accession($item),
            genre: $kind->entryLabel(),
            archive: $archive,
            updated: $this->modifiedDate($item),
        );
    }

    /**
     * A thesis's degree, from its FaBiO class. The doctoral, habilitation,
     * master's and bachelor's templates all share the 'thesis' kind, so the
     * class is the one place the degree is recorded. The habilitation
     * template's class (plain fabio:Thesis) names none, so it stays null.
     */
    private function degree(ItemRepresentation $item): ?string
    {
        $class = $item->resourceClass();

        return $class ? (self::THESIS_DEGREES[$class->term()] ?? null) : null;
    }

    /** The platform a video's watch URL (fabio:hasURL) points at, if known. */
    private function platform(ItemRepresentation $item): ?string
    {
        foreach ($this->uris($item, 'fabio:hasURL') as $uri) {
            $host = strtolower((string) parse_url($uri, PHP_URL_HOST));
            $host = preg_replace('/^(www|m)\./', '', $host) ?? $host;
            if (isset(self::PLATFORMS[$host])) {
                return self::PLATFORMS[$host];
            }
        }
        return null;
    }

    // ─── Creators ────────────────────────────────────────────────────────────

    /**
     * Structured creators from the first populated role property, in document
     * order, with the term they came from (which decides a role label such as
     * a podcast's "host"). Institutions (creators linked to an Organisation
     * record) keep a single-field literal name; everyone else is split into
     * given/family.
     *
     * @param string[] $terms
     * @return array{0:?string,1:Creator[]}
     */
    private function people(ItemRepresentation $item, array $terms): array
    {
        foreach ($terms as $term) {
            $people = $this->agentsOf($item, [$term]);
            if ($people !== []) {
                return [$term, array_map(
                    fn (array $person): Creator => Creator::parse($person['label'], $this->kinds->isOrganization($person['linked'])),
                    $people
                )];
            }
        }
        return [null, []];
    }

    // ─── Field readers ───────────────────────────────────────────────────────

    /**
     * The publication date. Prefer ->value() (the raw stored form) over the
     * localized rendering, so month and day survive.
     */
    private function issued(ItemRepresentation $item): IssuedDate
    {
        foreach (self::DATE_TERMS as $term) {
            $value = $item->value($term);
            if (!$value instanceof ValueRepresentation) {
                continue;
            }
            $raw = trim((string) $value->value());
            if ($raw === '') {
                $raw = trim(strip_tags((string) $value));
            }
            if ($raw !== '') {
                return IssuedDate::parse($raw);
            }
        }
        return IssuedDate::unknown();
    }

    /** The item's display title, for a record whose dcterms:title is empty. */
    private function displayTitle(ItemRepresentation $item): ?string
    {
        $title = trim((string) $item->displayTitle(''));

        return $title !== '' ? $title : null;
    }
}
