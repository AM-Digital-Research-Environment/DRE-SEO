<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

final class ResourceSummaryFactory implements FactoryInterface
{
    /**
     * @param string $requestedName
     * @param array<mixed>|null $options
     */
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): ResourceSummary
    {
        return new ResourceSummary(
            $container->get(CitationKindMap::class),
            // Fetched when a sentence needs it, once the request's locale is set.
            static fn (string $text): string => $container->has('MvcTranslator')
                ? (string) $container->get('MvcTranslator')->translate($text)
                : $text,
        );
    }
}
