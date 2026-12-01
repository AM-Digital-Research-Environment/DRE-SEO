<?php
declare(strict_types=1);

namespace DRESeo\Service;

use Laminas\Http\Client;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

final class PingerFactory implements FactoryInterface
{
    /**
     * @param string $requestedName
     * @param array<mixed>|null $options
     */
    public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): Pinger
    {
        // Built as Omeka's own Omeka\HttpClient is (its proxy, adapter and
        // TLS options), but a new one per submission rather than the shared one.
        $config = $container->get('Config');
        $options = is_array($config['http_client'] ?? null) ? $config['http_client'] : [];

        return new Pinger(static fn (): Client => new Client(null, $options));
    }
}
