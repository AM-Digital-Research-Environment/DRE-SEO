<?php
declare(strict_types=1);

namespace DRESeo\Service\Controller;

use DRESeo\Controller\SitemapController;
use DRESeo\Service\DefaultSite;
use DRESeo\Service\LlmsTxt;
use DRESeo\Service\PageSeoStore;
use DRESeo\Service\ProjectResolver;
use DRESeo\Service\RobotsTxt;
use DRESeo\Service\SettingsGate;
use DRESeo\Service\SiteAddress;
use DRESeo\Service\SiteLanguages;
use DRESeo\Service\SiteScope;
use DRESeo\Service\SitemapGenerator;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

final class SitemapControllerFactory implements FactoryInterface
{
    /**
     * @param string $requestedName
     * @param array<mixed>|null $options
     */
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): SitemapController
    {
        return new SitemapController(
            $container->get(SitemapGenerator::class),
            $container->get(SettingsGate::class),
            $container->get(DefaultSite::class),
            $container->get(SiteAddress::class),
            $container->get(PageSeoStore::class),
            $container->get(ProjectResolver::class),
            $container->get('Omeka\Logger'),
            $container->get(RobotsTxt::class),
            $container->get(SiteScope::class),
            $container->get(LlmsTxt::class),
            $container->get(SiteLanguages::class),
        );
    }
}
