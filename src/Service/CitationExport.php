<?php
declare(strict_types=1);

namespace DRESeo\Service;

use DRESeo\Service\Citation\CitationRecord;
use DRESeo\Service\Citation\Creator;
use DRESeo\Service\Citation\IssuedDate;
use Laminas\View\Renderer\PhpRenderer;

/**
 * Serialises a {@see CitationRecord} to the citation formats offered on the
 * record page: **BibTeX**, **RIS** and **CSL-JSON**, and the formatted
 * citation in the default style as **plain text** (UTF-8), for a reader who
 * wants the reference itself rather than a reference manager's format.
 *
 * All three are dependency-free string builders (the module carries no vendor/),
 * and all emit UTF-8 — BibTeX targets biber/biblatex, which reads UTF-8 directly.
 * The RIS tags follow the ones Zotero's own RIS translator reads back (T2 is a
 * book's series and a web page's site, M3 a thesis or website type, DB/AN the
 * archive and accession number, M1 a podcast's episode number).
 *
 * An entry (an authority record) is exported as a web page of the database:
 * BibTeX @online, RIS ELEC, CSL `webpage`, dated by when the record last changed.
 */
final class CitationExport
{
    /** Format id => [extension, MIME type]. */
    public const FORMATS = [
        'bibtex'  => ['bib', 'application/x-bibtex; charset=utf-8'],
        'ris'     => ['ris', 'application/x-research-info-systems; charset=utf-8'],
        'csljson' => ['json', 'application/vnd.citationstyles.csl+json; charset=utf-8'],
        'txt'     => ['txt', 'text/plain; charset=utf-8'],
    ];

    /** The route the downloads are served at, /cite/{id}/{format}. */
    public const ROUTE = 'dre-seo-cite';

    /** The query parameter naming the language of a download. */
    public const LANGUAGE_PARAM = 'lang';

    /** The language of a download whose link names none. */
    public const DEFAULT_LOCALE = 'en';

    /**
     * A download's absolute URL, assembled from the route rather than written
     * out, so the record rail, the Signposting links and the route cannot
     * disagree, and an Omeka installed under a path keeps it.
     *
     * The route is outside every site, so the page's language travels in the
     * query: `?lang=fr`. An English page's link says nothing, as before.
     */
    public static function url(PhpRenderer $view, int $id, string $format): string
    {
        $options = ['force_canonical' => true];
        $locale = ViewLocale::forCitation($view);
        if ($locale !== self::DEFAULT_LOCALE) {
            $options['query'] = [self::LANGUAGE_PARAM => $locale];
        }
        return (string) $view->url(self::ROUTE, ['id' => $id, 'format' => $format], $options);
    }

    /**
     * @param CitationFormatter|null $formatter renders the plain-text citation
     * @param string                 $style     the style it is rendered in
     *                                          (`dre_seo.citation.default_style`)
     */
    public function __construct(
        private readonly ?CitationFormatter $formatter = null,
        private readonly string $style = 'chicago',
    ) {
    }

    /**
     * BibTeX entry type per thesis degree, and the {@see THESIS_GENRES} key of
     * its `type` label, null for none. Classic BibTeX has
     * only @phdthesis and @mastersthesis; the `type` field relabels the rest,
     * and a thesis that names no degree (a habilitation) prints as a plain
     * "Thesis" rather than as a PhD.
     */
    private const THESIS_ENTRIES = [
        'doctoral'  => ['phdthesis', null],
        'masters'   => ['mastersthesis', null],
        'bachelors' => ['mastersthesis', 'bachelors'],
    ];

    /**
     * The thesis type exported to RIS M3 and CSL `genre`, per language, as the
     * formatted citation names it; '' is a thesis that names no degree.
     */
    private const THESIS_GENRES = [
        'en' => [
            'doctoral'  => 'Doctoral dissertation',
            'masters'   => "Master's thesis",
            'bachelors' => "Bachelor's thesis",
            ''          => 'Thesis',
        ],
        'fr' => [
            'doctoral'  => 'Thèse de doctorat',
            'masters'   => 'Mémoire de master',
            'bachelors' => 'Mémoire de licence',
            ''          => 'Thèse',
        ],
    ];

    /**
     * @param string $locale the language of what the export words itself (the
     *                       plain-text citation, a thesis's or an entry's type),
     *                       one {@see CitationFormatter} knows; the record's own
     *                       values are the same in every language
     */
    public function serialize(CitationRecord $record, string $format, string $locale = self::DEFAULT_LOCALE): ?string
    {
        return match ($format) {
            'bibtex'  => $this->bibtex($record, $locale),
            'ris'     => $this->ris($record, $locale),
            'csljson' => $this->cslJson($record, $locale),
            'txt'     => $this->plainText($record, $locale),
            default   => null,
        };
    }

    /**
     * The formatted citation as plain text: the HTML the record page shows,
     * without its markup or entities, on one line.
     */
    private function plainText(CitationRecord $record, string $locale): string
    {
        $html = $this->formatter()->format($record, $this->style, $locale);
        $text = mb_scrub(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $text)) . "\n";
    }

    private function formatter(): CitationFormatter
    {
        return $this->formatter ?? new CitationFormatter();
    }

    /** Download filename stem — the DRE id if present, else item-<id>. */
    public function filename(CitationRecord $record, string $format): string
    {
        [$ext] = self::FORMATS[$format] ?? ['txt', ''];
        $stem = $record->accession !== null
            ? preg_replace('/[^A-Za-z0-9._-]+/', '-', $record->accession)
            : 'item-' . $record->id;
        return trim((string) $stem, '-') . '.' . $ext;
    }

    // ─── Shared ──────────────────────────────────────────────────────────────

    /** The date an export carries: an entry's last change, a work's publication. */
    private function date(CitationRecord $record): IssuedDate
    {
        return $record->isEntry() ? $record->updated : $record->issued;
    }

    /** CSL `genre` / RIS M3: an entry's or research item's form, a thesis's degree. */
    private function genre(CitationRecord $record, string $locale): ?string
    {
        if ($record->kind === CitationKind::Thesis) {
            return self::thesisGenre($record->degree ?? '', $locale);
        }
        // An entry's type is this module's wording; a research item's is a
        // value of the record, which is not translated.
        return $record->isEntry() && $locale !== self::DEFAULT_LOCALE
            ? $this->formatter()->entryLabel($record, $locale)
            : $record->genre;
    }

    private static function thesisGenre(string $degree, string $locale): string
    {
        $genres = self::THESIS_GENRES[$locale] ?? self::THESIS_GENRES[self::DEFAULT_LOCALE];
        return $genres[$degree] ?? $genres[''];
    }

    /** A book's or report's container is its series, not a containing work. */
    private function isSeries(CitationRecord $record): bool
    {
        return in_array($record->kind, [CitationKind::Book, CitationKind::Report], true);
    }

    /**
     * A record's CSL `volume`. A book or report in a series carries its number
     * as `collection-number`, and a report with no series as its `number`; a
     * book with no series is one volume of a multi-volume work.
     */
    private function cslVolume(CitationRecord $record): ?string
    {
        if ($this->isSeries($record)) {
            return $record->kind === CitationKind::Book && $record->container === null ? $record->volume : null;
        }
        return $record->volume;
    }

    // ─── BibTeX ──────────────────────────────────────────────────────────────

    private function bibtex(CitationRecord $record, string $locale): string
    {
        $kind = $record->kind;
        $type = $kind->bibtexType();
        $key = $this->citeKey($record);

        $fields = [];
        $authors = $this->nameListBibtex($record->authors);
        if ($authors !== '') {
            $fields['author'] = $authors;
        }
        $editors = $this->nameListBibtex($record->editors);
        if ($editors !== '') {
            $fields['editor'] = $editors;
        }
        if ($record->title !== null) {
            // Wrap in an extra pair of braces to protect title-case.
            $fields['title'] = '{' . $this->bibtexEscape($record->title) . '}';
        }

        // Container routes to journal / booktitle / publisher-adjacent fields.
        if ($record->isEntry()) {
            // biblatex @online: the database is the organisation that hosts
            // the page, the record type a note.
            $this->addField($fields, 'organization', $record->archive);
            $this->addField($fields, 'publisher', $record->publisher);
            $this->addField($fields, 'note', $this->genre($record, $locale));
        } else {
            switch ($kind) {
                case CitationKind::Article:
                    $this->addField($fields, 'journal', $record->container);
                    $this->addField($fields, 'publisher', $record->publisher);
                    break;
                case CitationKind::Chapter:
                    $this->addField($fields, 'booktitle', $record->bookTitle);
                    $this->addField($fields, 'publisher', $record->publisher);
                    // The book's series, and its number there as biblatex `number`.
                    $this->addField($fields, 'series', $record->series);
                    break;
                case CitationKind::Conference:
                    $this->addField($fields, 'booktitle', $record->container);
                    $this->addField($fields, 'eventtitle', $record->event);
                    $this->addField($fields, 'publisher', $record->publisher);
                    break;
                case CitationKind::Thesis:
                    [$type, $degree] = self::THESIS_ENTRIES[$record->degree ?? ''] ?? ['phdthesis', ''];
                    $this->addField($fields, 'school', $record->publisher ?? $record->container);
                    $this->addField($fields, 'type', $degree !== null ? self::thesisGenre($degree, $locale) : null);
                    break;
                case CitationKind::Report:
                    $this->addField($fields, 'institution', $record->publisher);
                    $this->addField($fields, 'series', $record->container);
                    break;
                case CitationKind::Book:
                    $this->addField($fields, 'publisher', $record->publisher);
                    $this->addField($fields, 'series', $record->container);
                    break;
                case CitationKind::Dataset:
                    $this->addField($fields, 'publisher', $record->publisher);
                    break;
                default: // post, podcast, video, item
                    $this->addField($fields, 'howpublished', $record->container ?? $record->platform ?? $record->publisher);
                    break;
            }
        }
        $this->addField($fields, 'address', $record->place);

        $date = $this->date($record);
        if ($date->hasYear()) {
            $fields['year'] = (string) $date->year;
            // biblatex reads the full date, an interval as a range
            // ("1950/1962"); classic BibTeX ignores the field.
            if ($date->month !== null || $date->isInterval()) {
                $fields['date'] = (string) $date->isoRange();
            }
        }
        if ($this->isSeries($record) && ($record->container !== null || $record->kind === CitationKind::Report)) {
            // A book's number in its series, or a report's number, is biblatex
            // `number`; `volume` would make it one volume of a multi-volume work.
            $this->addField($fields, 'number', $record->volume ?? $record->issue ?? $record->number);
        } else {
            $this->addField($fields, 'volume', $record->volume);
            $this->addField($fields, 'number', $record->issue ?? $record->number ?? $record->seriesNumber);
        }
        $this->addField($fields, 'pagetotal', $record->pageCount);
        // The range's two ends joined by an en dash; a hyphen inside a page
        // locator stays a hyphen.
        $range = $record->pageRange();
        $pages = $record->pageFirst !== null && $record->pageLast !== null && $record->pageFirst !== $record->pageLast
            ? $this->bibtexEscape($record->pageFirst) . '--' . $this->bibtexEscape($record->pageLast)
            : ($range !== null ? $this->bibtexEscape($range) : null);
        if ($pages !== null) {
            $fields['pages'] = $pages;
        }
        $this->addField($fields, 'issn', $record->issn);
        $this->addField($fields, 'isbn', $record->isbn);
        // DOI/URL are verbatim fields — do NOT LaTeX-escape them; an underscore
        // in a handle or slug must reach biber literally.
        if ($record->doi !== null) {
            $fields['doi'] = $this->bibtexVerbatim($record->doi);
        }
        if ($record->url !== null) {
            $fields['url'] = $this->bibtexVerbatim($record->url);
        }
        $this->addField($fields, 'language', $record->language);
        if ($record->keywords !== []) {
            // Comma-separated, so a heading that holds a comma ("Schramm,
            // Katharina") is braced to stay one keyword.
            $fields['keywords'] = implode(', ', array_map(
                fn (string $keyword): string => str_contains($keyword, ',')
                    ? '{' . $this->bibtexEscape($keyword) . '}'
                    : $this->bibtexEscape($keyword),
                $record->keywords
            ));
        }
        if ($record->abstract !== null) {
            $fields['abstract'] = $this->bibtexEscape($record->abstract);
        }

        $lines = ["@{$type}{{$key},"];
        $width = 0;
        foreach (array_keys($fields) as $name) {
            $width = max($width, strlen($name));
        }
        foreach ($fields as $name => $value) {
            $lines[] = sprintf('  %-' . $width . 's = {%s},', $name, $value);
        }
        $lines[] = '}';
        return implode("\n", $lines) . "\n";
    }

    private function citeKey(CitationRecord $record): string
    {
        $base = $record->accession ?? ('item-' . $record->id);
        return preg_replace('/[^A-Za-z0-9:_-]+/', '', $base) ?: 'dre';
    }

    /**
     * BibTeX author/editor list, " and "-joined; institutions kept in braces.
     *
     * @param Creator[] $people
     */
    private function nameListBibtex(array $people): string
    {
        $out = [];
        foreach ($people as $person) {
            if ($person->isSingleField()) {
                $out[] = '{' . $this->bibtexEscape($person->literal) . '}';
            } elseif ($person->given !== null) {
                $out[] = $this->bibtexEscape((string) $person->family)
                    . ', ' . $this->bibtexEscape($person->given);
            } else {
                $out[] = $this->bibtexEscape((string) $person->family);
            }
        }
        return implode(' and ', $out);
    }

    private function bibtexEscape(string $text): string
    {
        // Escape the LaTeX specials that would otherwise break a value, braces
        // included: an unbalanced one in a title would end the field early.
        // BibTeX and Biber count every brace, a backslashed one too, so a
        // brace becomes a command whose own braces balance. The braces this
        // class adds (around a title, a corporate name, a keyword) are added
        // after escaping. strtr() replaces in one pass, so the braces of
        // \textbackslash{} are not escaped again.
        return strtr($text, [
            '\\' => '\\textbackslash{}',
            '{'  => '\\textbraceleft{}',
            '}'  => '\\textbraceright{}',
            '&'  => '\\&',
            '%'  => '\\%',
            '$'  => '\\$',
            '#'  => '\\#',
            '_'  => '\\_',
            '~'  => '\\textasciitilde{}',
            '^'  => '\\textasciicircum{}',
        ]);
    }

    /**
     * A DOI or URL for a verbatim field: as it is, but on one line and with
     * its braces percent-encoded, since a verbatim field cannot escape a
     * brace and an unbalanced one would end the entry early.
     */
    private function bibtexVerbatim(string $value): string
    {
        return strtr((string) preg_replace('/[\r\n]+/', '', $value), ['{' => '%7B', '}' => '%7D']);
    }

    // ─── RIS ─────────────────────────────────────────────────────────────────

    private function ris(CitationRecord $record, string $locale): string
    {
        $eol = "\r\n";
        $lines = [];
        $lines[] = $this->risLine('TY', $record->kind->risType());

        foreach ($record->authors as $person) {
            $lines[] = $this->risLine('AU', $this->nameRis($person));
        }
        foreach ($record->editors as $person) {
            $lines[] = $this->risLine('ED', $this->nameRis($person));
        }
        $lines[] = $this->risLine('TI', $record->title);

        // T2 is the secondary title Zotero reads by type: a journal, a book's
        // or report's series, a chapter's book, a web page's site.
        $lines[] = $this->risLine('T2', $record->isEntry()
            ? $record->archive
            : ($record->container ?? $record->bookTitle ?? $record->event));
        // T3 and SV: a chapter's book's series and its number, as Zotero reads
        // them for a book section.
        $lines[] = $this->risLine('T3', $record->series);
        $lines[] = $this->risLine('SV', $record->seriesNumber);
        $lines[] = $this->risLine('PB', $record->publisher ?? ($record->kind === CitationKind::Video ? $record->platform : null));
        $lines[] = $this->risLine('CY', $record->place);

        // RIS holds one date: an interval gives only what its two ends share.
        $date = $this->date($record)->asSingleDate();
        if ($date->hasYear()) {
            $lines[] = $this->risLine('PY', (string) $date->year);
            // DA is YYYY/MM/DD (trailing parts optional).
            $lines[] = $this->risLine('DA', $date->slashed());
        }
        $lines[] = $this->risLine('VL', $record->volume);
        $lines[] = $this->risLine('IS', $record->issue);
        $lines[] = $this->risLine('M1', $record->number);
        $lines[] = $this->risLine('M3', $this->genre($record, $locale));
        $lines[] = $this->risLine('SP', $record->pageFirst);
        $lines[] = $this->risLine('EP', $record->pageLast);
        // RIS has one slot for a standard number. An article's is its journal's
        // ISSN; what is a book, or in one, has the book's ISBN, and an ISSN
        // beside it names only the series.
        $lines[] = $this->risLine('SN', $record->kind === CitationKind::Article
            ? $record->issn ?? $record->isbn
            : $record->isbn ?? $record->issn);
        $lines[] = $this->risLine('DO', $record->doi);
        $lines[] = $this->risLine('UR', $record->url);
        // A research item or entry is held in the archive under its accession id.
        if ($record->archive !== null) {
            $lines[] = $this->risLine('DB', $record->archive);
            $lines[] = $this->risLine('AN', $record->accession);
        }
        $lines[] = $this->risLine('LA', $record->language);
        foreach ($record->keywords as $keyword) {
            $lines[] = $this->risLine('KW', $keyword);
        }
        if ($record->abstract !== null) {
            $lines[] = $this->risLine('AB', $record->abstract);
        }
        $lines[] = 'ER  - ';

        return implode($eol, array_filter($lines, static fn ($l) => $l !== null)) . $eol;
    }

    private function risLine(string $tag, ?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        // RIS is line-oriented; collapse any embedded newlines in the value.
        // Invalid UTF-8 is replaced first: the pattern fails on it, and an
        // uncollapsed newline would start a tag of its own.
        $value = (string) preg_replace('/\s*\R\s*/u', ' ', mb_scrub($value, 'UTF-8'));
        return sprintf('%-2s  - %s', $tag, $value);
    }

    private function nameRis(Creator $person): string
    {
        if ($person->isSingleField()) {
            return $person->literal;
        }
        return $person->given !== null
            ? $person->family . ', ' . $person->given
            : (string) $person->family;
    }

    // ─── CSL-JSON ────────────────────────────────────────────────────────────

    private function cslJson(CitationRecord $record, string $locale): string
    {
        $item = [
            'id'   => $record->accession ?? ('dre-' . $record->id),
            'type' => $record->cslType(),
        ];
        if ($record->title !== null) {
            $item['title'] = $record->title;
        }
        $authors = $this->nameListCsl($record->authors);
        if ($authors) {
            $item['author'] = $authors;
        }
        $editors = $this->nameListCsl($record->editors);
        if ($editors) {
            $item['editor'] = $editors;
        }

        if ($record->isEntry()) {
            // A web page's container is the site it is on.
            $container = $record->archive;
        } elseif ($this->isSeries($record)) {
            $container = null;
            if ($record->container !== null) {
                $item['collection-title'] = $record->container;
                // The number of a book or report in its series, as biblatex
                // `number` above; with no series a book's number stays its
                // volume, and a report's is its report number.
                if ($record->volume !== null) {
                    $item['collection-number'] = $record->volume;
                }
            }
        } else {
            $container = $record->container ?? $record->bookTitle;
            // A chapter's book's series.
            if ($record->series !== null) {
                $item['collection-title'] = $record->series;
                if ($record->seriesNumber !== null) {
                    $item['collection-number'] = $record->seriesNumber;
                }
            }
        }
        if ($container !== null) {
            $item['container-title'] = $container;
        }
        $optional = [
            'publisher'        => $record->publisher ?? ($record->kind === CitationKind::Video ? $record->platform : null),
            'publisher-place'  => $record->place,
            'event-title'      => $record->event,
            'volume'           => $this->cslVolume($record),
            'issue'            => $record->issue,
            'number'           => $record->kind === CitationKind::Report && $record->container === null
                ? $record->number ?? $record->volume
                : $record->number,
            'page'             => $record->pageRange(),
            'number-of-pages'  => $record->pageCount,
            'genre'            => $this->genre($record, $locale),
            'archive'          => $record->archive,
            'archive_location' => $record->archive !== null ? $record->accession : null,
        ];
        foreach ($optional as $field => $value) {
            if ($value !== null && $value !== '') {
                $item[$field] = $value;
            }
        }
        // One array per end: an interval is a CSL date range.
        $dateParts = $this->date($record)->dateParts();
        if ($dateParts) {
            $item['issued'] = ['date-parts' => $dateParts];
        }
        if ($record->issn !== null) {
            $item['ISSN'] = $record->issn;
        }
        if ($record->isbn !== null) {
            $item['ISBN'] = $record->isbn;
        }
        if ($record->doi !== null) {
            $item['DOI'] = $record->doi;
        }
        if ($record->url !== null) {
            $item['URL'] = $record->url;
        }
        // CSL `language` is a locale code, as the page head gives it.
        $language = $record->languageCode ?? $record->language;
        if ($language !== null) {
            $item['language'] = $language;
        }
        if ($record->abstract !== null) {
            $item['abstract'] = $record->abstract;
        }
        if ($record->keywords !== []) {
            $item['keyword'] = implode(', ', $record->keywords);
        }

        // CSL-JSON is an array of item objects. Invalid UTF-8 in a legacy
        // value is replaced, not a reason to send an empty file.
        return json_encode(
            [$item],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        ) . "\n";
    }

    /**
     * @param Creator[] $people
     * @return array<int,array<string,string>>
     */
    private function nameListCsl(array $people): array
    {
        $out = [];
        foreach ($people as $person) {
            if ($person->isSingleField()) {
                $out[] = ['literal' => $person->literal];
                continue;
            }
            $name = ['family' => (string) $person->family];
            if ($person->given !== null) {
                $name['given'] = $person->given;
            }
            $out[] = $name;
        }
        return $out;
    }

    /** @param array<string,string> $fields */
    private function addField(array &$fields, string $name, ?string $value): void
    {
        if ($value !== null && $value !== '') {
            $fields[$name] = $this->bibtexEscape($value);
        }
    }
}
