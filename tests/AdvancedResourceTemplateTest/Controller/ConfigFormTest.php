<?php declare(strict_types=1);

namespace AdvancedResourceTemplateTest\Controller;

use AdvancedResourceTemplateTest\AdvancedResourceTemplateTestTrait;
use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Config of the module: sources of external uris and fetch of favicons.
 */
class ConfigFormTest extends AbstractHttpControllerTestCase
{
    use AdvancedResourceTemplateTestTrait;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
    }

    public function testConfigFormDisplaysTheUriSources(): void
    {
        $this->dispatch('/admin/module/configure?id=AdvancedResourceTemplate');
        $this->assertResponseStatusCode(200);
        $this->assertQuery('textarea[name="advancedresourcetemplate_uri_sources"]');
        $this->assertQuery('input[name="advancedresourcetemplate_uri_favicons_fetch"][value="missing"]');
    }

    public function testConfigFormListsTheFetchedAndMissingFavicons(): void
    {
        $settings = $this->getApplication()->getServiceManager()->get('Omeka\Settings');
        $settings->set('advancedresourcetemplate_uri_favicons', ['idref.fr' => 'idref.fr.png']);
        $settings->set('advancedresourcetemplate_uri_favicons_missing', ['example.org']);
        try {
            $this->dispatch('/admin/module/configure?id=AdvancedResourceTemplate');
            $this->assertResponseStatusCode(200);
            $this->assertQuery('fieldset.uri-sources-list li img[src$="favicons/idref.fr.png"]');
            $this->assertQueryContentRegex('fieldset.uri-sources-list li', '~idref\.fr~');
            $this->assertQueryContentRegex('fieldset.uri-sources-list p', '~example\.org~');
        } finally {
            $settings->delete('advancedresourcetemplate_uri_favicons');
            $settings->delete('advancedresourcetemplate_uri_favicons_missing');
        }
    }
}
