<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Omeka\Api\Representation\AbstractResourceEntityRepresentation;

/**
 * Resolves an Omeka **resource template** id to a {@see CitationKind}, from the
 * configured `dre_seo.citation.template_kinds` map.
 *
 * Template, not resource class: the DRE syncs one template per entity type and
 * one per publication type (11-20, 24-32), plus podcasts (21) and YouTube
 * videos (22),
 * and several of those share an RDF class — so the template is the finer and
 * authoritative signal. {@see CitationMeta} keys off the same map.
 *
 * A template_kinds value that is not a known kind (a config typo) resolves to
 * the default rather than to a kind nothing handles.
 *
 * The exception is a template listed in `dre_seo.class_dispatch.templates`,
 * which holds every kind of work (the ICDL bibliography's one template): its
 * records resolve by resource class through `class_dispatch.kinds`, and to the
 * default for a class not named there.
 */
final class CitationKindMap
{
    /** @var array<int,CitationKind> */
    private array $byTemplateId = [];

    private readonly CitationKind $default;

    /** @var array<int,true> templates dispatched by resource class */
    private array $classTemplates = [];

    /** @var array<string,CitationKind> class term => kind, for those templates */
    private array $byClassTerm = [];

    /**
     * @param array<int|string,string> $templateKinds resource template id => kind name
     * @param array<int|string,int|string> $classTemplates templates dispatched by resource class
     * @param array<string,string> $classKinds resource class term => kind name, for those templates
     */
    public function __construct(array $templateKinds, string $defaultKind = 'item', array $classTemplates = [], array $classKinds = [])
    {
        $this->default = CitationKind::tryFrom($defaultKind) ?? CitationKind::Item;
        foreach ($classTemplates as $templateId) {
            if ((int) $templateId > 0) {
                $this->classTemplates[(int) $templateId] = true;
            }
        }
        foreach ($classKinds as $term => $kind) {
            $resolved = CitationKind::tryFrom((string) $kind);
            if ($resolved !== null) {
                $this->byClassTerm[(string) $term] = $resolved;
            }
        }
        foreach ($templateKinds as $templateId => $kind) {
            $resolved = CitationKind::tryFrom((string) $kind);
            if ($resolved !== null) {
                $this->byTemplateId[(int) $templateId] = $resolved;
            }
        }
    }

    /** The kind for a resource template id; the default for null/unmapped/unknown. */
    public function forTemplateId(?int $templateId): CitationKind
    {
        return $templateId === null
            ? $this->default
            : ($this->byTemplateId[$templateId] ?? $this->default);
    }

    /**
     * The kind for a resource, read from its resource template, or from its
     * resource class on a template dispatched by class.
     */
    public function forResource(?AbstractResourceEntityRepresentation $resource): CitationKind
    {
        $templateId = self::templateId($resource);
        if ($resource !== null && $templateId !== null && isset($this->classTemplates[$templateId])) {
            $class = $resource->resourceClass();
            return ($class ? ($this->byClassTerm[$class->term()] ?? null) : null) ?? $this->default;
        }
        return $this->forTemplateId($templateId);
    }

    /** Whether the template's records are dispatched by resource class. */
    public function dispatchesByClass(?int $templateId): bool
    {
        return $templateId !== null && isset($this->classTemplates[$templateId]);
    }

    /**
     * Whether a linked authority record is an Organisation. Institutional
     * creators keep a single-field name and are never split or inverted.
     */
    public function isOrganization(?AbstractResourceEntityRepresentation $linked): bool
    {
        return $linked !== null && $this->forResource($linked) === CitationKind::Organization;
    }

    /** A resource's template id, or null when it carries no template. */
    public static function templateId(?AbstractResourceEntityRepresentation $resource): ?int
    {
        $template = $resource ? $resource->resourceTemplate() : null;

        return $template ? $template->id() : null;
    }
}
