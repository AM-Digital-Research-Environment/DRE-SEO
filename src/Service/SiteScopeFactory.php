<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

final class SiteScopeFactory implements FactoryInterface
{
    /**
     * @param string $requestedName
     * @param array<mixed>|null $options
     */
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): SiteScope
    {
        $config = $container->get('Config')['dre_seo']['sitemap'] ?? [];
        $sites = array_values(array_filter(
            array_map('strval', (array) ($config['sites'] ?? [])),
            static fn (string $s): bool => $s !== '',
        ));
        return new SiteScope(
            $container->get(SettingsGate::class),
            $container->get(DefaultSite::class),
            $container->get('Omeka\Settings\Site'),
            $container->get('Omeka\ApiManager'),
            $sites,
            SiteHosts::fromContainer($container),
        );
    }
}
