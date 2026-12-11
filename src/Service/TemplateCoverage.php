<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Doctrine\DBAL\Connection;
use Laminas\Log\LoggerInterface;

/**
 * The resource templates items use that the module's template maps do not
 * name, for Admin → SEO.
 *
 * Dispatch is by template id, and an unmapped template is not an error: its
 * items fall back to a generic `CreativeWork` and a generic citation. That
 * silence is how the publication templates 24–32 went live unmapped, so the
 * dashboard lists them instead. A template is listed when either map
 * (`structured_data.template_types`, `citation.template_kinds`) lacks it,
 * unless it is dispatched by resource class (`class_dispatch.templates`).
 */
final class TemplateCoverage
{
    /**
     * @param array<int|string,string> $templateTypes schema.org type per template id
     * @param array<int|string,string> $templateKinds citation kind per template id
     * @param array<int|string,int|string> $classTemplates templates dispatched by resource class
     * @param array<string,string> $classTypes schema.org type per class term (for class-dispatched templates)
     * @param array<string,string> $classKinds citation kind per class term (for class-dispatched templates)
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly array $templateTypes,
        private readonly array $templateKinds,
        private readonly ?LoggerInterface $logger = null,
        private readonly array $classTemplates = [],
        private readonly array $classTypes = [],
        private readonly array $classKinds = [],
    ) {
    }

    /**
     * The unmapped templates in use, by id, with their label, how many items
     * use them and which maps lack them; null when the database cannot say.
     *
     * @return list<array{id:int,label:string,items:int,missing:list<string>}>|null
     */
    public function unmapped(): ?array
    {
        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT r.resource_template_id AS id, MAX(t.label) AS label, COUNT(*) AS items'
                . ' FROM resource r LEFT JOIN resource_template t ON t.id = r.resource_template_id'
                . ' WHERE r.resource_type = ? AND r.resource_template_id IS NOT NULL'
                . ' GROUP BY r.resource_template_id ORDER BY r.resource_template_id',
                ['Omeka\Entity\Item']
            );
        } catch (\Throwable $e) {
            $this->logger?->warn('[DRESeo] Could not list the resource templates in use: ' . $e->getMessage());
            return null;
        }

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (in_array($id, array_map('intval', $this->classTemplates), true)) {
                continue;
            }
            $missing = [];
            if (!isset($this->templateTypes[$id])) {
                $missing[] = 'schema.org type';
            }
            if (!isset($this->templateKinds[$id])) {
                $missing[] = 'citation kind';
            }
            if ($missing !== []) {
                $out[] = [
                    'id' => $id,
                    'label' => (string) ($row['label'] ?? ''),
                    'items' => (int) $row['items'],
                    'missing' => $missing,
                ];
            }
        }
        return $out;
    }

    /**
     * Resource classes in use on class-dispatched templates that are missing
     * from `class_dispatch.types` or `class_dispatch.kinds`. Returns [] when
     * no class-dispatched templates are configured or all in-use classes are
     * mapped; null when the database cannot say.
     *
     * @return list<array{term:string,label:string,items:int,missing:list<string>}>|null
     */
    public function unmappedClasses(): ?array
    {
        $templateIds = array_values(array_unique(array_filter(
            array_map('intval', $this->classTemplates),
            static fn (int $id): bool => $id > 0
        )));
        if ($templateIds === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($templateIds), '?'));
        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT CONCAT(v.prefix, ":", c.local_name) AS term, MAX(c.label) AS label, COUNT(*) AS items'
                . ' FROM resource r'
                . ' INNER JOIN resource_class c ON c.id = r.resource_class_id'
                . ' INNER JOIN vocabulary v ON v.id = c.vocabulary_id'
                . ' WHERE r.resource_type = ? AND r.resource_template_id IN (' . $placeholders . ')'
                . ' GROUP BY v.prefix, c.local_name ORDER BY v.prefix, c.local_name',
                ['Omeka\Entity\Item', ...$templateIds]
            );
        } catch (\Throwable $e) {
            $this->logger?->warn('[DRESeo] Could not list the resource classes in use: ' . $e->getMessage());
            return null;
        }

        $out = [];
        foreach ($rows as $row) {
            $term = (string) ($row['term'] ?? '');
            if ($term === '') {
                continue;
            }
            $missing = [];
            if (!isset($this->classTypes[$term])) {
                $missing[] = 'schema.org type';
            }
            if (!isset($this->classKinds[$term])) {
                $missing[] = 'citation kind';
            }
            if ($missing !== []) {
                $out[] = [
                    'term' => $term,
                    'label' => (string) ($row['label'] ?? ''),
                    'items' => (int) $row['items'],
                    'missing' => $missing,
                ];
            }
        }
        return $out;
    }
}
