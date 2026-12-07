<?php declare(strict_types=1);

namespace AdvancedResourceTemplateTest\Stdlib;

use AdvancedResourceTemplate\Stdlib\UriSources;
use AdvancedResourceTemplateTest\AdvancedResourceTemplateTestTrait;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Name and icon of the source of an external uri.
 */
class UriSourcesTest extends AbstractHttpControllerTestCase
{
    use AdvancedResourceTemplateTestTrait;

    public function tearDown(): void
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $settings->delete('advancedresourcetemplate_uri_favicons');
        $settings->delete('advancedresourcetemplate_uri_sources');
        parent::tearDown();
    }

    protected function uriSources(array $favicons, array $sources): UriSources
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $settings->set('advancedresourcetemplate_uri_favicons', $favicons);
        $settings->set('advancedresourcetemplate_uri_sources', $sources);
        return new UriSources($settings, $services->get('Omeka\File\Store'));
    }

    public function testHostIsLowerCaseWithoutWww(): void
    {
        $this->assertSame('sudoc.fr', UriSources::host('http://WWW.Sudoc.fr/044617895'));
        $this->assertSame('', UriSources::host('not an uri'));
    }

    public function testFetchedFaviconIsUsedWithTheDomainAsName(): void
    {
        $source = $this->uriSources(['idref.fr' => 'idref.fr.png'], [])->get('https://www.idref.fr/027058980');
        $this->assertSame('idref.fr', $source['name']);
        $this->assertStringEndsWith('/favicons/idref.fr.png', $source['icon']);
        $this->assertSame('idref-fr', $source['slug']);
    }

    public function testConfiguredNameReplacesTheDomainAndKeepsTheFavicon(): void
    {
        $source = $this->uriSources(['sudoc.fr' => 'sudoc.fr.ico'], ['sudoc.fr' => 'Sudoc'])->get('http://www.sudoc.fr/044617895');
        $this->assertSame('Sudoc', $source['name']);
        $this->assertStringEndsWith('/favicons/sudoc.fr.ico', $source['icon']);
        $this->assertSame('sudoc', $source['slug']);
    }

    public function testConfiguredIconReplacesTheFavicon(): void
    {
        $sources = $this->uriSources(
            ['example.com' => 'example.com.ico'],
            ['primo.exlibrisgroup.com' => 'Primo | https://example.org/primo.png', 'example.com' => 'Example | example.png']
        );
        $this->assertSame('https://example.org/primo.png', $sources->get('https://campus-condorcet.primo.exlibrisgroup.com/permalink/x')['icon']);
        $this->assertStringEndsWith('/favicons/example.png', $sources->get('https://example.com/a')['icon']);
    }

    public function testConfiguredIconUrlIsServedLocallyOnceDownloaded(): void
    {
        $sources = $this->uriSources(
            ['sudoc.fr' => 'sudoc.fr.png'],
            ['sudoc.fr' => 'Sudoc | https://www.sudoc.abes.fr/htdocs/psi_images/img_psi/3.0/icons/sudoc.png']
        );
        $this->assertStringEndsWith('/favicons/sudoc.fr.png', $sources->get('http://www.sudoc.fr/044617895')['icon']);
    }

    public function testParentDomainIsUsedForSubdomains(): void
    {
        $sources = $this->uriSources([], ['cnrs.fr = CNRS']);
        $this->assertSame('CNRS', $sources->get('https://histoire-sociale.cnrs.fr')['name']);
        $this->assertSame('', $sources->get('https://histoire-sociale.cnrs.fr')['icon']);
        $this->assertNull($sources->get('https://example.org/'));
    }
}
