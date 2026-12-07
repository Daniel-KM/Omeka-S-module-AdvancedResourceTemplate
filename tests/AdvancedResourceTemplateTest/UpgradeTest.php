<?php declare(strict_types=1);

namespace AdvancedResourceTemplateTest;

use Omeka\Test\AbstractHttpControllerTestCase;

/**
 * Upgrade to 3.4.58: count of the custom autofillers and warning about the
 * automatic values that may be missing because of module Mapper.
 *
 * No job should be dispatched: a background process would use the main
 * database, not the test one.
 */
class UpgradeTest extends AbstractHttpControllerTestCase
{
    use AdvancedResourceTemplateTestTrait;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
    }

    public function tearDown(): void
    {
        $this->cleanupResources();
        $this->logout();
        parent::tearDown();
    }

    public function testUpgradeTo3458(): void
    {
        $services = $this->getServiceLocator();
        if (!$services->has('Mapper\Mapper')) {
            $this->markTestSkipped('Mapper module not available');
        }

        $affected = $this->createTemplate('Upgrade two automatic values', [
            'autofillers' => ['idref:person', 'generic:json #api = mapping:5', 'geonames #places'],
        ], [
            'dcterms:title' => ['data_type' => ['literal']],
            'dcterms:type' => ['data_type' => ['literal'], 'data' => ['automatic_value' => '{dcterms:title.0.@value}']],
            'dcterms:subject' => ['data_type' => ['literal'], 'data' => ['automatic_value' => 'Subject {dcterms:title.0.@value}']],
        ]);
        $single = $this->createTemplate('Upgrade one automatic value', [], [
            'dcterms:title' => ['data_type' => ['literal']],
            'dcterms:type' => ['data_type' => ['literal'], 'data' => ['automatic_value' => '{dcterms:title.0.@value}']],
        ]);

        [$dispatched, $messages] = $this->upgradeWithoutJobs('3.4.57');

        // A value may have been removed on purpose, so nothing is fixed.
        $this->assertSame([], $dispatched);
        $warnings = implode("\n", array_map('strval', $messages[\Omeka\Mvc\Controller\Plugin\Messenger::WARNING] ?? []));
        $this->assertMatchesRegularExpression('~resource templates [\d, ]*\b' . $affected->id() . '\b[\d, ]* may be missing~', $warnings);
        $this->assertDoesNotMatchRegularExpression('~resource templates [\d, ]*\b' . $single->id() . '\b[\d, ]* may be missing~', $warnings);

        $notices = implode("\n", array_map('strval', $messages[\Omeka\Mvc\Controller\Plugin\Messenger::NOTICE] ?? []));
        $this->assertMatchesRegularExpression('~Custom autofillers: \d+ in \d+ resource templates \([^)]*\b' . $affected->id() . '\b~', $notices);
    }

    /**
     * Before version 3.4.50, the automatic values did not use module Mapper.
     */
    public function testUpgradeFromBefore3450WarnsNothing(): void
    {
        $this->createTemplate('Upgrade old automatic values', [], [
            'dcterms:title' => ['data_type' => ['literal']],
            'dcterms:type' => ['data_type' => ['literal'], 'data' => ['automatic_value' => '{dcterms:title.0.@value}']],
            'dcterms:subject' => ['data_type' => ['literal'], 'data' => ['automatic_value' => 'Subject {dcterms:title.0.@value}']],
        ]);
        [$dispatched, $messages] = $this->upgradeWithoutJobs('3.4.49');
        $this->assertSame([], $dispatched);
        $warnings = implode("\n", array_map('strval', $messages[\Omeka\Mvc\Controller\Plugin\Messenger::WARNING] ?? []));
        $this->assertStringNotContainsString('may be missing', $warnings);
    }

    /**
     * Run the upgrade with a dispatcher that records the jobs without running
     * them.
     *
     * @return array The dispatched jobs and the messages.
     */
    protected function upgradeWithoutJobs(string $oldVersion): array
    {
        $services = $this->getServiceLocator();
        $dispatched = [];
        $stub = new class($dispatched) {
            private $calls;
            public function __construct(array &$calls)
            {
                $this->calls = &$calls;
            }
            public function __invoke(string $jobClass, array $args = [], array $requireFiles = [])
            {
                $this->calls[] = [$jobClass, $args, $requireFiles];
                return null;
            }
        };
        $services->setAllowOverride(true);
        $original = $services->get('Common\UpgradeJobDispatch');
        $services->setService('Common\UpgradeJobDispatch', $stub);
        // Never run a real job: it would use the main database.
        $this->assertSame($stub, $services->get('Common\UpgradeJobDispatch'));

        $messenger = new \Omeka\Mvc\Controller\Plugin\Messenger();
        $messenger->clear();
        try {
            $module = new \AdvancedResourceTemplate\Module();
            $module->setServiceLocator($services);
            $module->upgrade($oldVersion, '3.4.58', $services);
            $messages = $messenger->get();
        } finally {
            $services->setService('Common\UpgradeJobDispatch', $original);
            $services->setAllowOverride(false);
            $messenger->clear();
        }
        return [$dispatched, $messages];
    }
}
