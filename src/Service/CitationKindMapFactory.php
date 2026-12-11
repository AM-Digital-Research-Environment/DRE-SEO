<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

final class CitationKindMapFactory implements FactoryInterface
{
    /**
     * @param string $requestedName
     * @param array<mixed>|null $options
     */
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): CitationKindMap
    {
        $all = $container->get('Config')['dre_seo'] ?? [];
        $config = $all['citation'] ?? [];

        return new CitationKindMap(
            $config['template_kinds'] ?? [],
            $config['default_kind'] ?? 'item',
            (array) ($all['class_dispatch']['templates'] ?? []),
            (array) ($all['class_dispatch']['kinds'] ?? []),
        );
    }
}
