<?php
declare(strict_types=1);

namespace DRESeo\Service;

use DRESeo\Service\Citation\Creator;
use DRESeo\Service\Concern\ResourceValueReader;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\MediaRepresentation;

/**
 * The one-line description a resource page offers search engines and link
 * previews — the <meta name="description">, og:description and the JSON-LD
 * `description` — so the three never disagree.
 *
 * The record's own description or abstract comes first. A record without one
 * gets a sentence built from what it does have, rather than a boilerplate that
 * repeats the title: a work names its type, its first authors, its year and its
 * container ("Book chapter by Ute Fendler and Marie-Anne Kohl (2024), in Of
 * Worlds and Artworks."); a descriptive record names what kind of record it is
 * and where ("Aas, Norbert — person record in the Africa Multiple …").
 *
 * The words of a generated sentence are in the page's language; the record's
 * own values, its type among them, stay as they are recorded.
 */
final class ResourceSummary
{
    use ResourceValueReader;

    /** @param (\Closure(string):string)|null $translate Omeka's translator; without it the sentence is English */
    public function __construct(
        private readonly CitationKindMap $kinds,
        private readonly ?\Closure $translate = null,
    ) {
    }

    /** The record's own description, tags stripped and whitespace collapsed; null when it has none. */
    public function own(AbstractResourceEntityRepresentation $resource): ?string
    {
        $text = $this->firstString($resource, self::DESCRIPTION_TERMS);
        if ($text === null && $resource instanceof MediaRepresentation) {
            // A media page describes its file; failing that, the item it belongs to.
            $text = $this->firstString($resource->item(), self::DESCRIPTION_TERMS);
        }
        return $text !== null ? trim(preg_replace('/\s+/u', ' ', $text) ?? $text) : null;
    }

    /** The own description, else a generated one. Never empty. */
    public function describe(AbstractResourceEntityRepresentation $resource, string $siteTitle): string
    {
        return $this->own($resource) ?? $this->generated($resource, $siteTitle);
    }

    /** A sentence built from the record's metadata, for a record with no description. */
    public function generated(AbstractResourceEntityRepresentation $resource, string $siteTitle): string
    {
        $title = trim((string) $resource->displayTitle());
        $kind = $this->kinds->forResource($resource);

        if ($kind->isAuthorityRecord()) {
            return $this->typeOnly($title, $this->translate((string) $kind->entryLabel()), $siteTitle);
        }

        $class = $resource->resourceClass();
        $type = $class ? $this->ucfirst(trim((string) $class->label())) : '';
        if ($type === '') {
            $type = $this->translate('Record'); // @translate
        }
        $sentence = $type;

        $names = array_map(
            function (array $person): string {
                // An organisation keeps its name ("Institute of African
                // Studies, University of Bayreuth"); a person is named in
                // natural order.
                $creator = Creator::parse($person['label'], $this->kinds->isOrganization($person['linked']));
                return $creator->given !== null ? $creator->given . ' ' . $creator->family : (string) $creator->literal;
            },
            $this->agentsOf($resource, $this->kinds->forResource($resource)->authorTerms())
        );
        if ($names !== []) {
            $pair = count($names) === 2
                ? '%1$s and %2$s' // @translate
                : '%1$s, %2$s et al.'; // @translate
            $by = '%1$s by %2$s'; // @translate
            $sentence = sprintf(
                $this->translate($by),
                $type,
                count($names) === 1 ? $names[0] : sprintf($this->translate($pair), $names[0], $names[1])
            );
        }
        $date = $this->firstString($resource, self::DATE_TERMS);
        if ($date !== null && preg_match('/\d{4}/', $date, $m)) {
            $sentence .= ' (' . $m[0] . ')';
        }
        $container = $this->firstLabel($resource, 'dcterms:isPartOf');
        if ($container !== null) {
            $in = '%1$s, in %2$s'; // @translate
            $sentence = sprintf($this->translate($in), $sentence, preg_replace('/\s+:\s+/u', ': ', $container));
        }
        if ($sentence === $type) {
            // Nothing beyond the type: say what the record is and where.
            return $this->typeOnly($title, $type, $siteTitle);
        }
        return rtrim($sentence, '.') . '.';
    }

    /** "Aas, Norbert — person record in AMIRA." */
    private function typeOnly(string $title, string $type, string $siteTitle): string
    {
        if ($title === '') {
            $title = $this->translate('Untitled'); // @translate
        }
        if ($siteTitle === '') {
            return sprintf('%s — %s.', $title, mb_strtolower($type));
        }
        $pattern = '%1$s — %2$s in %3$s.'; // @translate
        return sprintf($this->translate($pattern), $title, mb_strtolower($type), $siteTitle);
    }

    private function translate(string $text): string
    {
        return $this->translate !== null ? ($this->translate)($text) : $text;
    }

    private function ucfirst(string $text): string
    {
        return $text === '' ? '' : mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }
}
