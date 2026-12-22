<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Laminas\ServiceManager\Factory\FactoryInterface;
use Laminas\View\Helper\ServerUrl;
use Psr\Container\ContainerInterface;

final class SiteAddressFactory implements FactoryInterface
{
    /**
     * @param string $requestedName
     * @param array<mixed>|null $options
     */
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): SiteAddress
    {
        return new SiteAddress(
            $container->get(SiteScope::class)->hosts(),
            $container->get('Router'),
            $container->get('ViewHelperManager')->get(ServerUrl::class),
        );
    }
}
