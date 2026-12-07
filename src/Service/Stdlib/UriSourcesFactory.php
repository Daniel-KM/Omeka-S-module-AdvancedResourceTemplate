<?php declare(strict_types=1);

namespace AdvancedResourceTemplate\Service\Stdlib;

use AdvancedResourceTemplate\Stdlib\UriSources;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Psr\Container\ContainerInterface;

class UriSourcesFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        return new UriSources(
            $services->get('Omeka\Settings'),
            $services->get('Omeka\File\Store')
        );
    }
}
