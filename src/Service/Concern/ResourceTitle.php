<?php
declare(strict_types=1);

namespace DRESeo\Service\Concern;

use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\MediaRepresentation;

/** What a record is called, in every place that names its page. */
trait ResourceTitle
{
    /**
     * The page title, as the head, the JSON-LD and the breadcrumb name it. A media record is
     * often titled with its source URL ("https://epub.uni-bayreuth.de/…/file.pdf");
     * its item's title says more.
     */
    private function resourceTitle(AbstractResourceEntityRepresentation $resource): string
    {
        $title = trim((string) $resource->displayTitle());
        if (
            $resource instanceof MediaRepresentation
            && ($title === '' || preg_match('#\Ahttps?://#i', $title))
        ) {
            try {
                return trim((string) $resource->item()->displayTitle()) ?: $title;
            } catch (\Throwable $e) {
                return $title;
            }
        }
        return $title;
    }
}
