<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

final class SiteLanguagesFactory implements FactoryInterface
{
    /**
     * @param string $requestedName
     * @param array<mixed>|null $options
     */
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): SiteLanguages
    {
        return new SiteLanguages(
            $container->get(SiteScope::class),
            $container->get('Omeka\Settings'),
            $container->get('Omeka\Settings\Site'),
            $container->get(PageSeoStore::class),
            $container->get(ProjectResolver::class),
            new PageTranslations($container->get('Omeka\Connection')),
            // Its view helper stands for the module, as in the theme: the
            // groups stay in the settings when it is deactivated.
            $container->get('ViewHelperManager')->has('languageList'),
        );
    }
}
