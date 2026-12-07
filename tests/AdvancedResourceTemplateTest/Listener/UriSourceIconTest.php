<?php declare(strict_types=1);

namespace AdvancedResourceTemplateTest\Listener;

use AdvancedResourceTemplate\Listener\ValueDisplayListener;
use AdvancedResourceTemplateTest\AdvancedResourceTemplateTestTrait;
use Laminas\EventManager\Event;
use Omeka\Mvc\Status;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * The links to external uris display the icon and the name of their source.
 */
class UriSourceIconTest extends AbstractHttpControllerTestCase
{
    use AdvancedResourceTemplateTestTrait;

    protected $site;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $services = $this->getServiceLocator();
        $this->site = $this->api()->create('sites', [
            'o:slug' => 'uri-source-test',
            'o:title' => 'Uri source test',
            'o:theme' => 'default',
        ])->getContent();
        $settings = $services->get('Omeka\Settings');
        $settings->set('advancedresourcetemplate_uri_favicons', ['sudoc.fr' => 'sudoc.fr.ico']);
        $settings->set('advancedresourcetemplate_uri_sources', ['sudoc.fr' => 'Sudoc']);
    }

    public function tearDown(): void
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $settings->delete('advancedresourcetemplate_uri_favicons');
        $settings->delete('advancedresourcetemplate_uri_sources');
        $this->api()->delete('sites', $this->site->id());
        $this->cleanupResources();
        parent::tearDown();
    }

    protected function render(string $term, array $display): string
    {
        $services = $this->getServiceLocator();
        $siteSettings = $services->get('Omeka\Settings\Site');
        $siteSettings->setTargetId($this->site->id());
        $siteSettings->set('advancedresourcetemplate_properties_display_site', 'site');
        $siteSettings->set('advancedresourcetemplate_properties_display', $display);
        $siteSettings->set('advancedresourcetemplate_properties_as_search_whitelist', ['all']);
        $siteSettings->set('advancedresourcetemplate_properties_as_search_blacklist', ['dcterms:relation']);

        $status = $this->createMock(Status::class);
        $status->method('isSiteRequest')->willReturn(true);
        $status->method('isAdminRequest')->willReturn(false);
        $status->method('getRouteParam')->willReturn($this->site->slug());

        $listener = new ValueDisplayListener(
            $status,
            $services->get('Omeka\Settings'),
            $siteSettings,
            $services->get('ViewHelperManager'),
            $services
        );

        $item = $this->createItem([
            $term => [['type' => 'uri', '@id' => 'http://www.sudoc.fr/044617895', 'o:label' => 'Notice']],
        ]);
        $value = $item->value($term);
        $event = new Event('rep.value.html', $value, [
            'html' => '<a class="uri-value-link" target="_blank" href="http://www.sudoc.fr/044617895">Notice</a>',
        ]);
        $listener->handleRepresentationValueHtml($event);
        return (string) $event->getParam('html');
    }

    public function testAppendedIconIsTheIconOfTheSource(): void
    {
        $html = $this->render('dcterms:creator', ['append_icon_uri', 'uri_icon_source']);
        $this->assertStringContainsString('class="uri-value-link uri-source uri-source-sudoc"', $html);
        $this->assertStringContainsString('<img class="uri-source-icon" src="', $html);
        $this->assertStringContainsString('favicons&#x2F;sudoc.fr.ico', $html);
        $this->assertStringContainsString('record&#x20;&#x28;Sudoc&#x29;', $html);
        $this->assertStringNotContainsString('o-icon-external', $html);
    }

    public function testLabelLinkOfAPropertyWithoutSearchGetsTheIcon(): void
    {
        $html = $this->render('dcterms:relation', ['append_icon_uri', 'uri_icon_source']);
        $this->assertStringContainsString('<a class="uri-value-link uri-source uri-source-sudoc"', $html);
        $this->assertMatchesRegularExpression('~>Notice <img class="uri-source-icon"[^>]*></a>$~', $html);
    }

    public function testGenericIconWithoutTheOption(): void
    {
        $html = $this->render('dcterms:creator', ['append_icon_uri']);
        $this->assertStringContainsString('o-icon-external', $html);
        $this->assertStringNotContainsString('uri-source', $html);
    }
}
