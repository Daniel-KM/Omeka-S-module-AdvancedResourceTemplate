<?php declare(strict_types=1);

namespace AdvancedResourceTemplate;

// Common may be installed but not registered in autoloader, in particular
// during upgrade. So dynamically register all classes of the module.
if (!defined('COMMON_PSR4_FALLBACK')) {
    foreach ([
        OMEKA_PATH . '/modules/Common/src',
        OMEKA_PATH . '/composer-addons/modules/Common/src',
        dirname(__DIR__) . '/Common/src',
    ] as $commonSrc) {
        if (file_exists($commonSrc . '/TraitModule.php')) {
            define('COMMON_PSR4_FALLBACK', $commonSrc);
            spl_autoload_register(static function ($class): void {
                if (str_starts_with($class, 'Common\\')) {
                    $file = COMMON_PSR4_FALLBACK . '/' . strtr(substr($class, 7), '\\', '/') . '.php';
                    if (file_exists($file)) {
                        require_once $file;
                    }
                }
            });
            break;
        }
    }
}

use AdvancedResourceTemplate\Stdlib\CountableAppendIterator;
use Common\Stdlib\PsrMessage;
use Common\TraitModule;
use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Mvc\Controller\AbstractController;
use Laminas\Mvc\MvcEvent;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\ValueRepresentation;
use Omeka\Module\AbstractModule;
use Omeka\Mvc\Status;

/**
 * Advanced Resource Template.
 *
 * @copyright Daniel Berthereau, 2020-2026
 * @license http://www.cecill.info/licences/Licence_CeCILL_V2.1-en.txt
 */
class Module extends AbstractModule
{
    use TraitModule;

    const NAMESPACE = __NAMESPACE__;

    protected function preInstall(): void
    {
        $services = $this->getServiceLocator();
        $plugins = $services->get('ControllerPluginManager');
        $translator = $services->get('MvcTranslator');

        if (!method_exists($this, 'checkModuleActiveVersion') || !$this->checkModuleActiveVersion('Common', '3.4.98')) {
            $message = new \Omeka\Stdlib\Message(
                $translator->translate('The module %1$s should be upgraded to version %2$s or later.'), // @translate
                'Common', '3.4.98'
            );
            throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $message);
        }

        $errors = [];

        if (!$this->checkModuleAvailability('DynamicItemSets', '3.4.5')) {
            $message = new \Common\Stdlib\PsrMessage(
                $translator->translate('Some features require the module {module} to be upgraded to version {version} or later.'), // @translate
                ['module' => 'Dynamic Item Sets', 'version' => '3.4.5']
            );
            $errors[] = (string) $message;
        }

        if (!$this->checkModuleAvailability('Mapper', '3.4.10')) {
            $errors[] = (string) new \Omeka\Stdlib\Message(
                $translator->translate('The module %1$s should be upgraded to version %2$s or later.'), // @translate
                'Mapper', '3.4.10'
            );
        }

        if ($errors) {
            throw new \Omeka\Module\Exception\ModuleCannotInstallException(implode("\n", $errors));
        }

        $messenger = $plugins->get('messenger');

        if (!$this->checkModuleAvailability('AdvancedSearch', '3.4.62')) {
            $message = new \Common\Stdlib\PsrMessage(
                $translator->translate('Some features require the module {module} to be upgraded to version {version} or later.'), // @translate
                ['module' => 'Advanced Search', 'version' => '3.4.62']
            );
            $messenger->addWarning($message);
        }

        // Mapper is optional but recommended for autofiller features.
        if (!$this->isModuleActive('Mapper')) {
            $message = new \Common\Stdlib\PsrMessage(
                $translator->translate('The module {link}Mapper{link_end} is recommended for autofiller features (IdRef, Geonames, etc.) and for automatic values.'), // @translate
                [
                    'link' => '<a href="https://gitlab.com/Daniel-KM/Omeka-S-module-Mapper" target="_blank" rel="noopener">',
                    'link_end' => '</a>',
                ]
            );
            $message->setEscapeHtml(false);
            $messenger->addWarning($message);
        }
    }

    public function onBootstrap(MvcEvent $event): void
    {
        parent::onBootstrap($event);

        // Decode `_post` JSON payload sent by the resource forms to bypass
        // php's max_input_vars limit. Runs before any controller reads POST.
        $application = $event->getApplication();
        $application->getEventManager()->attach(
            MvcEvent::EVENT_ROUTE,
            [$this, 'decodePostJson'],
            10000
        );

        // Copy or rights of the main Resource Template.
        /** @var \Omeka\Permissions\Acl $acl */
        $acl = $this->getServiceLocator()->get('Omeka\Acl');
        $roles = $acl->getRoles();
        $acl
            ->allow(
                null,
                [\AdvancedResourceTemplate\Api\Adapter\ResourceTemplateAdapter::class],
                ['search', 'read']
            )
            ->allow(
                ['author', 'editor'],
                [\AdvancedResourceTemplate\Api\Adapter\ResourceTemplateAdapter::class],
                ['create', 'update', 'delete']
            )
            ->allow(
                null,
                [
                    \AdvancedResourceTemplate\Entity\ResourceTemplateData::class,
                    \AdvancedResourceTemplate\Entity\ResourceTemplatePropertyData::class,
                ],
                ['read']
            )
            ->allow(
                ['author', 'editor'],
                [
                    \AdvancedResourceTemplate\Entity\ResourceTemplateData::class,
                    \AdvancedResourceTemplate\Entity\ResourceTemplatePropertyData::class,
                ],
                ['create', 'update', 'delete']
            )
            ->allow(
                $roles,
                ['AdvancedResourceTemplate\Controller\Admin\Index']
            )
        ;
    }

    public function decodePostJson(MvcEvent $event): void
    {
        $request = $event->getRequest();
        if (!method_exists($request, 'getPost')) {
            return;
        }
        $post = $request->getPost();
        $jsonPost = $post->get('_post');
        if (!is_string($jsonPost) || $jsonPost === '') {
            return;
        }
        $decoded = json_decode($jsonPost, true);
        if (!is_array($decoded)) {
            return;
        }
        $csrf = $post->get('csrf');
        if ($csrf !== null && !isset($decoded['csrf'])) {
            $decoded['csrf'] = $csrf;
        }
        $post->fromArray($decoded);
        $_POST = $decoded;
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager): void
    {
        // Store some template settings in main settings for simple access.
        $sharedEventManager->attach(
            \AdvancedResourceTemplate\Api\Adapter\ResourceTemplateAdapter::class,
            'api.create.post',
            [$this, 'handleTemplateConfigOnSave']
        );
        $sharedEventManager->attach(
            \AdvancedResourceTemplate\Api\Adapter\ResourceTemplateAdapter::class,
            'api.update.post',
            [$this, 'handleTemplateConfigOnSave']
        );
        $sharedEventManager->attach(
            \AdvancedResourceTemplate\Api\Adapter\ResourceTemplateAdapter::class,
            'api.delete.post',
            [$this, 'handleTemplateConfigOnSave']
        );

        // Filter resource templates by resource type via event instead of override.
        $sharedEventManager->attach(
            \AdvancedResourceTemplate\Api\Adapter\ResourceTemplateAdapter::class,
            'api.search.query',
            [$this, 'filterTemplateSearchQuery']
        );

        // Hydrate template custom data (o:data) via event instead of override.
        $sharedEventManager->attach(
            \AdvancedResourceTemplate\Api\Adapter\ResourceTemplateAdapter::class,
            'api.hydrate.post',
            [$this, 'handleTemplateHydratePost']
        );

        // Manage some settings (auto-value, exploding, order, etc.) for each
        // resource type.
        // ".pre" is used to allows to check validity in next event (hydrate).
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.create.pre',
            [$this, 'handleTemplateSettingsOnSave']
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.update.pre',
            [$this, 'handleTemplateSettingsOnSave']
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.create.pre',
            [$this, 'handleTemplateSettingsOnSave']
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.update.pre',
            [$this, 'handleTemplateSettingsOnSave']
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            'api.create.pre',
            [$this, 'handleTemplateSettingsOnSave']
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            'api.update.pre',
            [$this, 'handleTemplateSettingsOnSave']
        );
        $sharedEventManager->attach(
            \Annotate\Api\Adapter\AnnotationAdapter::class,
            'api.create.pre',
            [$this, 'handleTemplateSettingsOnSave']
        );
        $sharedEventManager->attach(
            \Annotate\Api\Adapter\AnnotationAdapter::class,
            'api.update.pre',
            [$this, 'handleTemplateSettingsOnSave']
        );
        $sharedEventManager->attach(
            'DigitalObject\Api\Adapter\DigitalObjectAdapter',
            'api.create.pre',
            [$this, 'handleTemplateSettingsOnSave']
        );
        $sharedEventManager->attach(
            'DigitalObject\Api\Adapter\DigitalObjectAdapter',
            'api.update.pre',
            [$this, 'handleTemplateSettingsOnSave']
        );

        // Check the resource according to the specified template settings.
        // Store the fallback title when needed.
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.hydrate.post',
            [$this, 'validateEntityHydratePost']
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.hydrate.post',
            [$this, 'validateEntityHydratePost']
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            'api.hydrate.post',
            [$this, 'validateEntityHydratePost']
        );
        $sharedEventManager->attach(
            \Annotate\Api\Adapter\AnnotationAdapter::class,
            'api.hydrate.post',
            [$this, 'validateEntityHydratePost']
        );
        $sharedEventManager->attach(
            'DigitalObject\Api\Adapter\DigitalObjectAdapter',
            'api.hydrate.post',
            [$this, 'validateEntityHydratePost']
        );

        // Store the template and the class of the value annotation. Ideally,
        // use api.hydrate.pre on value annotation. But it is complex to get the
        // main value and the resource from the annotation during a creation, so
        // use post for it. Nevertheless, with hydrate post for value
        // annotation, the value may be not yet stored, so not yet findable. The
        // issue is the same for the value: a new value has no id as long as
        // long as the resource is not stored. And the issue is the same for
        // resource during a bulk process. So it is not possible to use hydrate
        // post, so use api.create.post and api.update.post on each resource.
        /*
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ValueAnnotationAdapter::class,
            'api.hydrate.post',
            [$this, 'hydrateValueAnnotationPost']
        );
        */
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.create.post',
            [$this, 'storeVaTemplates']
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.update.post',
            [$this, 'storeVaTemplates']
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.create.post',
            [$this, 'storeVaTemplates']
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.update.post',
            [$this, 'storeVaTemplates']
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            'api.create.post',
            [$this, 'storeVaTemplates']
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            'api.update.post',
            [$this, 'storeVaTemplates']
        );
        $sharedEventManager->attach(
            \Annotate\Api\Adapter\AnnotationAdapter::class,
            'api.create.post',
            [$this, 'storeVaTemplates']
        );
        $sharedEventManager->attach(
            \Annotate\Api\Adapter\AnnotationAdapter::class,
            'api.update.post',
            [$this, 'storeVaTemplates']
        );
        $sharedEventManager->attach(
            'DigitalObject\Api\Adapter\DigitalObjectAdapter',
            'api.create.post',
            [$this, 'storeVaTemplates']
        );
        $sharedEventManager->attach(
            'DigitalObject\Api\Adapter\DigitalObjectAdapter',
            'api.update.post',
            [$this, 'storeVaTemplates']
        );

        // Resolve the deferred placeholders ("{o:id}", "{o:created}",
        // "{o:modified}") in automatic values once the resource is saved and
        // the real values are known. On update only "{o:modified}" remains a
        // sentinel (id and created are resolved inline), but the handler runs
        // on both create and update.
        foreach ([
            \Omeka\Api\Adapter\ItemAdapter::class,
            \Omeka\Api\Adapter\MediaAdapter::class,
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            \Annotate\Api\Adapter\AnnotationAdapter::class,
            \DigitalObject\Api\Adapter\DigitalObjectAdapter::class,
        ] as $adapterClass) {
            $sharedEventManager->attach(
                $adapterClass,
                'api.create.post',
                [$this, 'resolveAutomaticDeferredValues']
            );
            $sharedEventManager->attach(
                $adapterClass,
                'api.update.post',
                [$this, 'resolveAutomaticDeferredValues']
            );
        }

        // Display values according to options of the resource template.
        // For compatibility with other modules (HideProperties, Internationalisation)
        // that use the term as key in the list of displayed values, the event
        // should be triggered lastly.
        // Anyway, this is now an iterator that keeps the same key for multiple
        // values.
        $sharedEventManager->attach(
            \Omeka\Api\Representation\ItemRepresentation::class,
            'rep.resource.display_values',
            [$this, 'handleResourceDisplayValues'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Representation\MediaRepresentation::class,
            'rep.resource.display_values',
            [$this, 'handleResourceDisplayValues'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Representation\ItemSetRepresentation::class,
            'rep.resource.display_values',
            [$this, 'handleResourceDisplayValues'],
            -100
        );
        $sharedEventManager->attach(
            \Annotate\Api\Representation\AnnotationRepresentation::class,
            'rep.resource.display_values',
            [$this, 'handleResourceDisplayValues'],
            -100
        );
        $sharedEventManager->attach(
            'DigitalObject\Api\Representation\DigitalObjectRepresentation',
            'rep.resource.display_values',
            [$this, 'handleResourceDisplayValues'],
            -100
        );
        // Handle value annotations like values, since they may have a template
        // and all display settings are managed with it.
        $sharedEventManager->attach(
            \Omeka\Api\Representation\ValueAnnotationRepresentation::class,
            'rep.resource.value_annotation_display_values',
            [$this, 'handleResourceDisplayValues'],
            -100
        );

        // Display subject values according to options of the resource template.
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.subject_values.query',
            [$this, 'handleResourceDisplaySubjectValues'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemAdapter::class,
            'api.subject_values_simple.query',
            [$this, 'handleResourceDisplaySubjectValues'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.subject_values.query',
            [$this, 'handleResourceDisplaySubjectValues'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\MediaAdapter::class,
            'api.subject_values_simple.query',
            [$this, 'handleResourceDisplaySubjectValues'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            'api.subject_values.query',
            [$this, 'handleResourceDisplaySubjectValues'],
            -100
        );
        $sharedEventManager->attach(
            \Omeka\Api\Adapter\ItemSetAdapter::class,
            'api.subject_values_simple.query',
            [$this, 'handleResourceDisplaySubjectValues'],
            -100
        );
        $sharedEventManager->attach(
            \Annotate\Api\Adapter\AnnotationAdapter::class,
            'api.subject_values.query',
            [$this, 'handleResourceDisplaySubjectValues'],
            -100
        );
        $sharedEventManager->attach(
            \Annotate\Api\Adapter\AnnotationAdapter::class,
            'api.subject_values_simple.query',
            [$this, 'handleResourceDisplaySubjectValues'],
            -100
        );
        $sharedEventManager->attach(
            'DigitalObject\Api\Adapter\DigitalObjectAdapter',
            'api.subject_values.query',
            [$this, 'handleResourceDisplaySubjectValues'],
            -100
        );
        $sharedEventManager->attach(
            'DigitalObject\Api\Adapter\DigitalObjectAdapter',
            'api.subject_values_simple.query',
            [$this, 'handleResourceDisplaySubjectValues'],
            -100
        );

        // Display some property values with a search link or icons. Use a
        // dedicated listener for proper dependency injection.
        $services = $this->getServiceLocator();
        $valueDisplayListener = $services->get(\AdvancedResourceTemplate\Listener\ValueDisplayListener::class);
        $sharedEventManager->attach(
            \Omeka\Api\Representation\ValueRepresentation::class,
            'rep.value.html',
            [$valueDisplayListener, 'handleRepresentationValueHtml']
        );

        // Display some property values with a search link or icons in
        // resource/show only.
        $controllers = [
            'Omeka\Controller\Admin\Item',
            'Omeka\Controller\Admin\Media',
            'Omeka\Controller\Admin\ItemSet',
            'Annotate\Controller\Admin\AnnotationController',
            'DigitalObject\Controller\Admin\DigitalObject',
            'Omeka\Controller\Site\Item',
            'Omeka\Controller\Site\Media',
            'Omeka\Controller\Site\ItemSet',
            'Annotate\Controller\Site\AnnotationController',
            'DigitalObject\Controller\Site\DigitalObject',
        ];
        foreach ($controllers as $controller) {
            $sharedEventManager->attach(
                $controller,
                'view.show.value',
                [$valueDisplayListener, 'handleViewResourceShowValue']
            );
        }

        // Add css/js to some admin pages.
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\Item',
            'view.layout',
            [$this, 'addAdminResourceHeaders']
        );
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\ItemSet',
            'view.layout',
            [$this, 'addAdminResourceHeaders']
        );
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\Media',
            'view.layout',
            [$this, 'addAdminResourceHeaders']
        );
        // For simplicity, some modules that use resource form are added here.
        $sharedEventManager->attach(
            \Annotate\Controller\Admin\AnnotationController::class,
            'view.layout',
            [$this, 'addAdminResourceHeaders']
        );
        $sharedEventManager->attach(
            'DigitalObject\Controller\Admin\DigitalObject',
            'view.layout',
            [$this, 'addAdminResourceHeaders']
        );

        // Modify the resource form for templates or set one by default.
        $sharedEventManager->attach(
            \Omeka\Form\ResourceForm::class,
            'form.add_elements',
            [$this, 'handleResourceForm']
        );

        // Append settings and site settings.
        $sharedEventManager->attach(
            \Omeka\Form\SettingForm::class,
            'form.add_elements',
            [$this, 'handleMainSettings']
        );
        $sharedEventManager->attach(
            \Omeka\Form\SettingForm::class,
            'form.add_input_filters',
            [$this, 'handleMainSettingsFilters']
        );
        $sharedEventManager->attach(
            \Omeka\Form\SiteSettingsForm::class,
            'form.add_elements',
            [$this, 'handleSiteSettings']
        );

        // Modify display of resource template to add a button.
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\ResourceTemplate',
            'view.layout',
            [$this, 'handleViewLayoutResourceTemplate']
        );
        // Modify display of resource template to add a button for new resource
        // and a link to resources with the total of resources.
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\ResourceTemplate',
            'view.browse.actions',
            [$this, 'handleResourceTemplateBrowseActions']
        );
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\ResourceTemplate',
            'view.browse.after',
            [$this, 'handleResourceTemplateBrowseAfter']
        );

        // Add item set and media counts to property details sidebar.
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\Property',
            'view.details',
            [$this, 'handlePropertyViewDetails']
        );

        // Add elements to the resource template form.
        $sharedEventManager->attach(
            // \Omeka\Form\ResourceTemplateForm::class,
            \AdvancedResourceTemplate\Form\ResourceTemplateForm::class,
            'form.add_elements',
            [$this, 'addResourceTemplateFormElements']
        );
        $sharedEventManager->attach(
            // \Omeka\Form\ResourceTemplatePropertyFieldset::class,
            \AdvancedResourceTemplate\Form\ResourceTemplatePropertyFieldset::class,
            'form.add_elements',
            [$this, 'addResourceTemplatePropertyFieldsetElements']
        );
    }

    public function handleTemplateConfigOnSave(Event $event): void
    {
        $this->storeResourceTemplateSettings();
    }

    /**
     * Filter resource templates by resource type.
     *
     * This replaces the buildQuery() override in the Adapter.
     */
    public function filterTemplateSearchQuery(Event $event): void
    {
        $query = $event->getParam('request')->getContent();
        if (empty($query['resource'])) {
            return;
        }

        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $templateByResourceNames = $settings->get('advancedresourcetemplate_templates_by_resource', []);
        if (!$templateByResourceNames) {
            return;
        }

        $templateIds = $templateByResourceNames[$query['resource']] ?? [];
        if (!$templateIds) {
            return;
        }

        /** @var \Doctrine\ORM\QueryBuilder $qb */
        $qb = $event->getParam('queryBuilder');
        /** @var \Omeka\Api\Adapter\ResourceTemplateAdapter $adapter */
        $adapter = $event->getTarget();
        $qb->andWhere($qb->expr()->in(
            'omeka_root.id',
            $adapter->createNamedParameter($qb, $templateIds)
        ));
    }

    /**
     * Hydrate template custom data (o:data) via event.
     *
     * This replaces the hydrate() override in the Adapter.
     */
    public function handleTemplateHydratePost(Event $event): void
    {
        /** @var \Omeka\Api\Request $request */
        $request = $event->getParam('request');

        // Only handle o:data if it's present in the request.
        if (!$request->getValue('o:data') && empty($request->getContent()['o:resource_template_property'])) {
            return;
        }

        /** @var \Omeka\Entity\ResourceTemplate $entity */
        $entity = $event->getParam('entity');
        /** @var \AdvancedResourceTemplate\Api\Adapter\ResourceTemplateAdapter $adapter */
        $adapter = $event->getTarget();

        // Hydrate template-level data (o:data).
        if ($adapter->shouldHydrate($request, 'o:data')) {
            $hydrator = new Api\Adapter\ResourceTemplateDataHydrator();
            $hydrator->hydrate($request, $entity, $adapter);
        }

        // Hydrate property-level data (o:data within o:resource_template_property).
        $data = $request->getContent();
        if ($adapter->shouldHydrate($request, 'o:resource_template_property')
            && isset($data['o:resource_template_property'])
            && is_array($data['o:resource_template_property'])
        ) {
            $rtpdHydrator = new Api\Adapter\ResourceTemplatePropertyDataHydrator();
            // The hydrator will build the property mapping from entity if not set.
            $rtpdHydrator->hydrate($request, $entity, $adapter);
        }
    }

    public function handleTemplateSettingsOnSave(Event $event): void
    {
        $resourceOnSave = $this->getServiceLocator()->get(Listener\ResourceOnSave::class);
        $resourceOnSave->handleTemplateSettingsOnSave($event);
    }

    public function validateEntityHydratePost(Event $event): void
    {
        $resourceOnSave = $this->getServiceLocator()->get(Listener\ResourceOnSave::class);
        $resourceOnSave->validateEntityHydratePost($event);
    }

    public function storeVaTemplates(Event $event): void
    {
        $resourceOnSave = $this->getServiceLocator()->get(Listener\ResourceOnSave::class);
        $resourceOnSave->storeVaTemplates($event);
    }

    public function resolveAutomaticDeferredValues(Event $event): void
    {
        $resourceOnSave = $this->getServiceLocator()->get(Listener\ResourceOnSave::class);
        $resourceOnSave->resolveAutomaticDeferredValues($event);
    }

    /**
     * Prepare specific data to display the list of the resource values data.
     *
     * Specific data passed to display values for this module are:
     * - groups of properties, managed in overridden view template resource-values
     * - term, like the key
     * - duplicated properties with a specific label and comments
     *
     * Some of the complexity of the module is needed to kept compatibility
     * with core, even if the module is removed.
     *
     * @see \Omeka\Api\Representation\AbstractResourceEntityRepresentation::displayValues()
     */
    public function handleResourceDisplayValues(Event $event): void
    {
        /**
         * @var \Omeka\Api\Representation\AbstractResourceEntityRepresentation $resource
         * @var \AdvancedResourceTemplate\Api\Representation\ResourceTemplateRepresentation $template
         * @var \AdvancedResourceTemplate\Api\Representation\ResourceTemplatePropertyRepresentation[] $templateProperties
         * @var array $values
         * @var array $groups
         */
        $values = $event->getParam('values');
        if (!count($values)) {
            return;
        }

        $services = $this->getServiceLocator();
        $status = $services->get('Omeka\Status');

        $resource = $event->getTarget();
        $template = $resource->resourceTemplate();

        if ($status->isSiteRequest()) {
            $skipPrivate = $services->get('Omeka\Settings\Site')->get('advancedresourcetemplate_skip_private_values');
            $skipPrivate = is_numeric($skipPrivate)
                ? (int) $skipPrivate
                : $services->get('Omeka\Settings')->get('advancedresourcetemplate_skip_private_values');
            if ($skipPrivate) {
                $values = $this->hidePrivateValues($values);
                if (!count($values)) {
                    // Store the filtered values, else the original ones (with private
                    // or hidden values) are displayed.
                    $event->setParam('values', []);
                    return;
                }
            }

            // Filter properties hidden on public site per
            // resource template settings.
            if ($template) {
                $hasCheckedUser = false;
                $user = null;
                foreach ($template->resourceTemplateProperties() as $rtp) {
                    $display = $rtp->mainDataValue('display_on_public_site');
                    if (!$display) {
                        continue;
                    }
                    $term = $rtp->property()->term();
                    if (!isset($values[$term])) {
                        continue;
                    }
                    if ($display === 'no') {
                        unset($values[$term]);
                    } elseif ($display === 'authenticated') {
                        if (!$hasCheckedUser) {
                            $user = $services
                                ->get('Omeka\AuthenticationService')
                                ->getIdentity();
                            $hasCheckedUser = true;
                        }
                        if (!$user) {
                            unset($values[$term]);
                        }
                    }
                }
                if (!count($values)) {
                    // Store the filtered values, else the original ones (with private
                    // or hidden values) are displayed.
                    $event->setParam('values', []);
                    return;
                }
            }

            // Filter properties hidden via site settings.
            $hideProperties = $services->get('Omeka\Settings\Site')
                ->get('advancedresourcetemplate_hide_properties') ?: [];
            if ($hideProperties) {
                $values = array_diff_key(
                    $values,
                    array_flip($hideProperties)
                );
                if (!count($values)) {
                    // Store the filtered values, else the original ones (with private
                    // or hidden values) are displayed.
                    $event->setParam('values', []);
                    return;
                }
            }
        } else {
            // Filter properties hidden via global settings (admin).
            $hideProperties = $services->get('Omeka\Settings')
                ->get('advancedresourcetemplate_hide_properties') ?: [];
            if ($hideProperties) {
                $values = array_diff_key(
                    $values,
                    array_flip($hideProperties)
                );
                if (!count($values)) {
                    // Store the filtered values, else the original ones (with private
                    // or hidden values) are displayed.
                    $event->setParam('values', []);
                    return;
                }
            }
        }

        if ($template) {
            $groups = $template->dataValue('groups') ?: [];
            $templateProperties = $template->resourceTemplateProperties();
        } else {
            $groups = [];
            $templateProperties = [];
        }

        if (count($templateProperties)) {
            // Ideally, fake values should be checked first, but it is simpler
            // here and in most of the cases, there are visible values anyway.
            $newValues = $this->addFakeValues($resource, $templateProperties, $values);
            $newValues = $this->prepareGroupsValues($resource, $templateProperties, $newValues, $groups);
        } else {
            $newValues = $this->prependGroupsToValues($resource, $values, $groups);
        }

        // The values are ordered according to the template by default, but a
        // customized view may need another order, so keep the order of the
        // caller when it listed the properties or asked for it explicitly.
        // The groups define their own order, so they are skipped.
        // @see https://github.com/omeka/omeka-s/issues/2391
        $options = $event->getParam('options') ?: [];
        if (!$groups
            && (!empty($options['properties']) || !empty($options['keep_values_order']))
        ) {
            // The values may be an iterator when the template is used.
            if (!is_array($newValues)) {
                $newValues = iterator_to_array($newValues);
            }
            $order = empty($options['properties'])
                ? array_keys($values)
                : $options['properties'];
            $orderedValues = [];
            foreach ($order as $term) {
                if (array_key_exists($term, $newValues)) {
                    $orderedValues[$term] = $newValues[$term];
                }
            }
            // Append the values that are not in the order, in particular the
            // fake values added by the module.
            $newValues = $orderedValues + $newValues;
        }

        $event->setParam('values', $newValues);
    }

    protected function hidePrivateValues(array $values): array
    {
        foreach ($values as $term => &$propertyData) {
            /** @var \Omeka\Api\Representation\ValueRepresentation $value */
            foreach ($propertyData['values'] as $key => $value) {
                if (!$value->isPublic()) {
                    unset($propertyData['values'][$key]);
                }
            }
            if (count($propertyData['values'])) {
                $propertyData['values'] = array_values($propertyData['values']);
            } else {
                unset($values[$term]);
            }
        }
        unset($propertyData);
        return $values;
    }

    /**
     * Prepare specific data to display the list of the linked resources.
     *
     * Specific data passed to display values for this module are:
     * - order of subject values
     *
     * @see \Omeka\Api\Adapter\AbstractResourceEntityAdapter::getSubjectValues()
     */
    public function handleResourceDisplaySubjectValues(Event $event): void
    {
        /**
         * @var \Omeka\Api\Adapter\AbstractResourceEntityAdapter $adapter
         * @var \Doctrine\ORM\QueryBuilder $qb
         * @var \Omeka\Entity\Resource $resource
         * @var int|string|null $propertyId
         * @var string|null $resourceType
         * @var int|null $siteId
         * @var \AdvancedResourceTemplate\Api\Representation\ResourceTemplateRepresentation $template
         * @var \Common\Stdlib\EasyMeta $easyMeta
         *
         * Warning: the property id may not be the property id, but the property
         * id and a resource template property id like "123-234".
         * @see \Omeka\Api\Adapter\AbstractResourceEntityAdapter::getSubjectValuesQueryBuilder()
         */
        $resource = $event->getParam('resource');
        $template = $resource->getResourceTemplate();
        if (!$template) {
            return;
        }

        $adapter = $event->getTarget();
        $templateAdapter = $adapter->getAdapter('resource_templates');
        $template = $templateAdapter->getRepresentation($template);

        // Use the template order for the property when propertyId is set.
        $order = $template->dataValue('subject_values_order');
        if (!$order) {
            return;
        }

        $services = $this->getServiceLocator();
        $easyMeta = $services->get('Common\EasyMeta');

        $propertyId = $event->getParam('propertyId');
        $propertyTerm = $propertyId
            ? $easyMeta->propertyTerm(strtok((string) $propertyId, '-'))
            : null;
        if (empty($order[$propertyTerm])) {
            return;
        }

        $order = $order[$propertyTerm];

        // Filter order early.
        $orderPropertyIds = $easyMeta->propertyIds(array_keys($order));
        $order = array_replace($orderPropertyIds, array_intersect_key($order, $orderPropertyIds));
        if (!$order) {
            return;
        }

        $qb = $event->getParam('queryBuilder');
        $qb
            // Default order without "resource.title".
            ->orderBy('property.id, resource_template_property.alternateLabel');

        foreach ($order as $property => $sort) {
            $property = $easyMeta->propertyId($property);
            if (!$property) {
                continue;
            }
            $alias = $adapter->createAlias();
            $aliasProperty = $adapter->createAlias();
            $sort = strtoupper((string) $sort) === 'DESC' ? 'DESC' : 'ASC';
            $qb
                ->leftJoin(\Omeka\Entity\Value::class, $alias, 'WITH', "$alias.resource = value.resource AND $alias.property = :$aliasProperty AND $alias.value IS NOT NULL")
                ->setParameter($aliasProperty, $property, \Doctrine\DBAL\ParameterType::INTEGER)
                ->addOrderBy("$alias.value", $sort);
        }
    }

    /**
     * Add fake values for display.
     *
     * This fake value is used to display a property that has no value, for
     * example "no value" or "[unknown photographer]".
     *
     * Warning: the value may have been removed earlier, for example when the
     * private values are hidden.
     */
    protected function addFakeValues(
        AbstractResourceEntityRepresentation $resource,
        array $templateProperties,
        array $values
    ): array {
        $resourceEntity = null;
        $newValues = [];
        /** @var \AdvancedResourceTemplate\Api\Representation\ResourceTemplatePropertyRepresentation $templateProperty */
        foreach ($resource->resourceTemplate()->resourceTemplateProperties() as $rtp) {
            $property = $rtp->property();
            $term = $property->term();
            if (isset($values[$term])) {
                $newValues[$term] = $values[$term];
            }
            if (!isset($values[$term]['values']) || !count($values[$term]['values'])) {
                foreach ($rtp->data() as $rtpData) {
                    $displayValue = trim((string) $rtpData->dataValue('placeholder_value'));
                    if (strlen($displayValue)) {
                        if (empty($resourceEntity)) {
                            /** @var \Common\Stdlib\EasyMeta $easyMeta */
                            $services = $this->getServiceLocator();
                            $easyMeta = $services->get('Common\EasyMeta');
                            $entityClass = $easyMeta->entityClass(get_class($resource));
                            $entityManager = $services->get('Omeka\EntityManager');
                            $resourceEntity = $entityManager->find($entityClass, $resource->id());
                        }
                        $valueEntity = new \Omeka\Entity\Value();
                        $valueEntity->setResource($resourceEntity);
                        $valueEntity->setIsPublic(true);
                        $valueEntity->setProperty($entityManager->find(\Omeka\Entity\Property::class, $property->id()));
                        // TODO Add a fake hidden data type (fake:literal?) and manage it in search links (has no value).
                        $valueEntity->setType('literal');
                        $valueEntity->setValue($displayValue);
                        $newValues[$term] = [
                            'fake' => true,
                            'property' => $property,
                            'alternate_label' => $rtp->alternateLabel(),
                            'alternate_comment' => $rtp->alternateComment(),
                            'values' => [new ValueRepresentation($valueEntity, $services)],
                        ];
                        // Add only one value in case of multiple terms.
                        break;
                    }
                }
            }
        }
        // Append values that are not in the template, but in resource only.
        /** @see \Omeka\Api\Representation\AbstractResourceEntityRepresentation::values() */
        return $newValues + $values;
    }

    /**
     * Prepend keys "group" and "term" to display values.
     *
     * Manage the rare case where there is a template without property.
     *
     * Warning: Duplicate properties are not managed here.
     */
    protected function prependGroupsToValues(
        AbstractResourceEntityRepresentation $resource,
        array $values,
        array $groups
    ): array {
        if (!$groups) {
            foreach ($values as $term => &$propertyData) {
                $propertyData = [
                    'group' => null,
                    'term' => $term,
                ] + $propertyData;
            }
            unset($propertyData);
            return $values;
        }

        // Here, there is no duplicate labels,
        foreach ($values as $term => &$propertyData) {
            $currentGroup = null;
            foreach ($groups as $groupLabel => $termLabels) {
                if (in_array($term, $termLabels)) {
                    $currentGroup = $groupLabel;
                    break;
                }
            }
            $propertyData = [
                'group' => $currentGroup,
                'term' => $term,
            ] + $propertyData;
        }
        unset($propertyData);
        return $values;
    }

    /**
     * Prepare duplicate properties with specific labels and comments.
     *
     * In that case, convert the array into an IteratorIterator, so the key
     * (term) stays the same, but there are more values with it.
     *
     * In the previous version, the key "term" was modified as term + index,
     * and the label and comment were updated, so the default template "common/resource-values"
     * was wrapped and was able to display values as standard ones.
     *
     * @see \Omeka\Api\Representation\AbstractResourceEntityRepresentation::values()
     * @see \Omeka\Api\Representation\AbstractResourceEntityRepresentation::displayValues()
     */
    protected function prepareGroupsValues(
        AbstractResourceEntityRepresentation $resource,
        array $templateProperties,
        array $values,
        array $groups
    ): iterable {
        // The process should take care of values appended to a resource that
        // have a data type that is not specified in template properties, in
        // particular the default ones (literal, resource, uri). It may fix bad
        // imports too, or resources with a template that was updated later.

        $services = $this->getServiceLocator();
        $translator = $services->get('MvcTranslator');

        // TODO Check if this process can be simplified (three double loops, even if loops are small and for one resource a time).

        // The alternate comments are included too, even if they are not
        // displayed in the default resource template.

        // Check and prepare values when a property have multiple labels.
        $labelsAndComments = [];
        $hasMultipleLabels = false;
        /** @var \AdvancedResourceTemplate\Api\Representation\ResourceTemplatePropertyRepresentation $rtp */
        foreach ($templateProperties as $rtp) {
            $property = $rtp->property();
            $term = $property->term();
            $labelsAndComments[$term] = $rtp->labelsAndCommentsByDataType();
            $hasMultipleLabels = $hasMultipleLabels
                || count($rtp->labels()) > 1;
        }

        if (!$hasMultipleLabels) {
            return $this->prependGroupsToValues($resource, $values, $groups);
        }

        // Prepare values to display when specific labels are defined for some
        // data types for some properties.
        // So add a key with the prepared label for the data type.
        $valuesWithLabel = [];
        $dataTypesLabelsToComments = [];
        foreach ($values as $term => $propertyData) {
            /** @var \Omeka\Api\Representation\PropertyRepresentation $property */
            $property = $propertyData['property'];
            foreach ($propertyData['values'] as $value) {
                $dataType = $value->type();
                $dataTypeLabel = $labelsAndComments[$term][$dataType]['label']
                    ?? $labelsAndComments[$term]['default']['label']
                    // Manage properties appended to a resource that are not in
                    // the template for various reasons.
                    ?? $translator->translate($property->label());
                $valuesWithLabel[$term][$dataTypeLabel]['values'][] = $value;
                $dataTypesLabelsToComments[$dataTypeLabel] = $labelsAndComments[$term][$dataType]['comment']
                    ?? $labelsAndComments[$term]['default']['comment']
                    ?? $translator->translate($property->comment());
            }
        }

        foreach ($values as $term => &$propertyData) {
            $currentGroup = null;
            foreach ($groups as $groupLabel => $termLabels) {
                if (in_array($term, $termLabels)) {
                    $currentGroup = $groupLabel;
                    break;
                }
            }
            $propertyData = [
                'group' => $currentGroup,
                'term' => $term,
            ] + $propertyData;
        }
        unset($propertyData);

        // Instead of an array, use an iterator to keep the same term for
        // multiple propertyDatas.
        $newValues = new CountableAppendIterator();
        $hasGroups = !empty($groups);
        $currentGroup = null;
        foreach ($valuesWithLabel as $term => $propData) {
            foreach ($propData as $dataTypeLabel => $propertyData) {
                $termLabel = "$term/$dataTypeLabel";
                if ($hasGroups) {
                    $currentGroup = null;
                    foreach ($groups as $groupLabel => $termLabels) {
                        foreach ($termLabels as $termLab) {
                            $simpleTerm = strpos($termLab, '/') === false;
                            if ($termLab === ($simpleTerm ? $term : $termLabel)) {
                                $currentGroup = $groupLabel;
                                break 2;
                            }
                        }
                    }
                }
                // Unset values to keep it at the end of the array.
                unset($propertyData['values']);
                $propertyData['group'] = $currentGroup;
                $propertyData['term'] = $term;
                $propertyData['term_label'] = $termLabel;
                $propertyData['property'] = $values[$term]['property'];
                $propertyData['alternate_label'] = $dataTypeLabel;
                $propertyData['alternate_comment'] = $dataTypesLabelsToComments[$dataTypeLabel];
                $propertyData['values'] = $valuesWithLabel[$term][$dataTypeLabel]['values'];
                $newValues->append(new \ArrayIterator([$term => $propertyData]));
            }
        }

        return $newValues;
    }

    public function addAdminResourceHeaders(Event $event): void
    {
        /** @var \Laminas\View\Renderer\PhpRenderer $view */
        $view = $event->getTarget();

        $plugins = $view->getHelperPluginManager();
        $params = $plugins->get('params');
        $action = $params->fromRoute('action');
        if (!in_array($action, ['add', 'edit', 'show'])) {
            return;
        }

        // The css is also used on the show page to style metadata groups. The
        // form classes and js are only needed for the add/edit forms.
        $assetUrl = $plugins->get('assetUrl');
        $plugins->get('headLink')->appendStylesheet($assetUrl('css/advanced-resource-template-admin.css', 'AdvancedResourceTemplate'));
        if ($action === 'show') {
            return;
        }

        $setting = $plugins->get('setting');
        $resourceFormElements = $setting('advancedresourcetemplate_resource_form_elements', [
            'metadata_collapse',
            'metadata_description',
            'language',
            'visibility',
            'value_annotation',
            'more_actions',
        ]) ?: [];

        $classes = [];
        $classesElements = [
            'art-no-metadata-description' => 'metadata_description',
            'art-no-language' => 'language',
            'art-no-visibility' => 'visibility',
            'art-no-value-annotation' => 'value_annotation',
            'art-no-more-actions' => 'more_actions',
        ];

        $classes = array_diff($classesElements, $resourceFormElements);

        if (isset($classes['art-no-visibility']) || isset($classes['art-no-value-annotation'])) {
            $classes['art-no-more-actions'] = true;
        } elseif (isset($classes['art-no-more-actions'])
            && !isset($classes['art-no-visibility'])
            && !isset($classes['art-no-value-annotation'])
        ) {
            $classes['art-direct-buttons'] = true;
        }
        if (!isset($classes['art-no-metadata-description']) && in_array('metadata_collapse', $resourceFormElements)) {
            $classes['art-metadata-collapse'] = true;
        }

        $isModal = $params->fromQuery('window') === 'modal';
        if ($isModal) {
            $classes['modal'] = true;
        }

        if (count($classes)) {
            $plugins->get('htmlElement')('body')->appendAttribute('class', implode(' ', array_keys($classes)));
        }

        $plugins->get('headScript')
            ->appendFile($assetUrl('vendor/jquery-autocomplete/jquery.autocomplete.min.js', 'Common'), 'text/javascript', ['defer' => 'defer'])
            ->appendFile($assetUrl('js/advanced-resource-template-admin.js', 'AdvancedResourceTemplate'), 'text/javascript', ['defer' => 'defer']);
    }

    public function handleResourceForm(Event $event): void
    {
        // TODO Remove the admin check for contribute (or copy the feature in the module).

        /**
         * @var \Omeka\Mvc\Status $status
         * @var \Omeka\Form\ResourceForm $form
         * @var \Omeka\Settings\Settings $settings
         */
        $services = $this->getServiceLocator();
        $status = $services->get('Omeka\Status');

        if (!$status->isAdminRequest()) {
            return;
        }

        $form = $event->getTarget();
        $settings = $services->get('Omeka\Settings');

        // Limit resource templates to the current resource type.
        $resourceName = $this->getRouteResourceName($status);
        if ($resourceName && $form->has('o:resource_template[o:id]')) {
            /** @var \Omeka\Form\Element\ResourceSelect $templateSelect */
            $templateSelect = $form->get('o:resource_template[o:id]');
            $templateSelectOptions = $templateSelect->getOptions();
            $templateSelectOptions['resource_value_options']['query'] ??= [];
            $templateSelectOptions['resource_value_options']['query']['resource'] = $resourceName;
            // TODO The process is not optimal in the core, since the value options are set early when options are set.
            $templateSelect->setOptions($templateSelectOptions);
        }

        $closedPropertyList = (bool) (int) $settings->get('advancedresourcetemplate_closed_property_list');
        if ($closedPropertyList) {
            $form->setAttribute('class', trim($form->getAttribute('class') . ' closed-property-list on-load'));
        }

        /**
         * Set resource template and class ids from query for a new resource.
         * Else, it will be the user setting one.
         *
         * This feature is managed by modules Advanced Resource Template and
         * Easy Admin, but in a different way (internally or via settings).
         *
         * This feature requires to override file appliction/view/common/resource-fields.phtml.
         *
         * @see \AdvancedResourceTemplate\Module::handleResourceForm()
         * @see \EasyAdmin\Module::handleResourceForm()
         */

        if ($status->getRouteParam('action') === 'add') {
            $form = $event->getTarget();
            $params = $services->get('ControllerPluginManager')->get('Params');
            $resourceTemplateId = $params->fromQuery('resource_template_id');
            if ($resourceTemplateId && $form->has('o:resource_template[o:id]')) {
                /** @var \Omeka\Form\Element\ResourceTemplateSelect $templateSelect */
                $templateSelect = $form->get('o:resource_template[o:id]');
                if (in_array($resourceTemplateId, array_keys($templateSelect->getValueOptions()))) {
                    $templateSelect->setValue($resourceTemplateId);
                }
            }
            $resourceClassId = $params->fromQuery('resource_class_id');
            if ($resourceClassId && $form->has('o:resource_class[o:id]')) {
                /** @var \Omeka\Form\Element\ResourceClassSelect $templateSelect */
                $classSelect = $form->get('o:resource_class[o:id]');
                if (in_array($resourceClassId, array_keys($classSelect->getValueOptions()))) {
                    $classSelect->setValue($resourceClassId);
                }
            }
        }
    }

    public function getConfigForm(PhpRenderer $renderer)
    {
        $services = $this->getServiceLocator();
        return $this->getConfigFormAuto($renderer)
            . $renderer->partial('common/advanced-resource-template-uri-sources', [
                'sources' => $services->get(\AdvancedResourceTemplate\Stdlib\UriSources::class)->sources(),
                'missing' => $services->get('Omeka\Settings')->get('advancedresourcetemplate_uri_favicons_missing') ?: [],
            ]);
    }

    public function handleConfigForm(AbstractController $controller)
    {
        if (!$this->handleConfigFormAuto($controller)) {
            return false;
        }

        $fetch = $controller->params()->fromPost('advancedresourcetemplate_uri_favicons_fetch');
        if (in_array($fetch, ['missing', 'all'], true)) {
            $job = $this->getServiceLocator()->get('Omeka\Job\Dispatcher')->dispatch(
                \AdvancedResourceTemplate\Job\FetchUriFavicons::class,
                ['force' => $fetch === 'all']
            );
            $message = new PsrMessage(
                'The favicons of the domains of the uris are being fetched in background ({link}job #{job_id}{link_end}).', // @translate
                [
                    'link' => sprintf('<a href="%s">', htmlspecialchars($controller->url()->fromRoute('admin/id', ['controller' => 'job', 'id' => $job->getId()]))),
                    'job_id' => $job->getId(),
                    'link_end' => '</a>',
                ]
            );
            $message->setEscapeHtml(false);
            $controller->messenger()->addSuccess($message);
        }

        $this->redirectToConfigFormOnApply($controller);
        return true;
    }

    public function handleMainSettings(Event $event): void
    {
        $this->handleAnySettings($event, 'settings');

        /** @var \Omeka\Form\SettingForm $fieldset */
        $fieldset = $event->getTarget();

        // Autofillers feature has been moved to module Mapper.
        if ($fieldset->has('advancedresourcetemplate_autofillers')) {
            $services = $this->getServiceLocator();
            $settings = $services->get('Omeka\Settings');
            $autofillers = $settings->get('advancedresourcetemplate_autofillers') ?: [];
            $value = $this->autofillersToString($autofillers);
            $fieldset
                ->get('advancedresourcetemplate_autofillers')
                ->setValue($value);
        }

    }

    public function handleMainSettingsFilters(Event $event): void
    {
        // Autofillers feature has been moved to module Mapper.
        if (!$this->isModuleActive('Mapper')) {
            return;
        }

        $inputFilter = $event->getParam('inputFilter');
        $inputFilter
            ->add([
                'name' => 'advancedresourcetemplate_autofillers',
                'required' => false,
                'filters' => [
                    [
                        'name' => \Laminas\Filter\Callback::class,
                        'options' => [
                            'callback' => [$this, 'stringToAutofillers'],
                        ],
                    ],
                ],
            ]);
    }

    public function handleSiteSettings(Event $event): void
    {
        $this->handleAnySettings($event, 'site_settings');
    }

    public function handleViewLayoutResourceTemplate(Event $event): void
    {
        /** @var \Laminas\View\Renderer\PhpRenderer $view */
        $view = $event->getTarget();
        $params = $view->params()->fromRoute();
        $action = $params['action'] ?? 'browse';
        if ($action !== 'browse') {
            return;
        }

        $linkTableLabels = $view->hyperlink('Compare templates', $view->url('admin/default', ['action' => 'table-templates'], true), ['class' => 'button']);

        /** @var \Omeka\Api\Representation\AbstractResourceEntityRepresentation $resource */
        // Normally, the current resource should be present in vars.
        $vars = $view->vars();
        $html = $vars->offsetGet('content');
        $html = preg_replace(
            '~<div id="page-actions">(.*?)</div>~s',
            '<div id="page-actions">' . $linkTableLabels . '$1</div>',
            $html,
            1
        );

        $vars->offsetSet('content', $html);
    }

    public function handleResourceTemplateBrowseActions(Event $event): void
    {
        /**
         * @var \Laminas\View\Renderer\PhpRenderer $view
         * @var \Omeka\Api\Representation\ResourceTemplateRepresentation $resourceTemplate
         * @var \Omeka\View\Helper\UserIsAllowed $userIsAllowed
         * @var \Common\Stdlib\EasyMeta $easyMeta
         */

        $services = $this->getServiceLocator();
        // Don't add id for anonymous creation (for module Contribute).
        $user = $services->get('Omeka\AuthenticationService')->getIdentity();
        if (!$user) {
            return;
        }

        $resourceTemplate = $event->getParam('resource');
        $useForResources = $resourceTemplate->dataValue('use_for_resources');
        if (!$useForResources || in_array('items', $useForResources)) {
            $resourceName = 'items';
        } elseif (in_array('item_sets', $useForResources)) {
            $resourceName = 'item_sets';
        } elseif (in_array('media', $useForResources)) {
            $resourceName = 'media';
        } elseif (in_array('digital_objects', $useForResources)
            && class_exists('DigitalObject\Module', false)
        ) {
            $resourceName = 'digital_objects';
        } else {
            // TODO Allow to search resources.
            return;
        }

        $plugins = $services->get('ViewHelperManager');
        $translate = $plugins->get('translate');
        $hyperlink = $plugins->get('hyperlink');
        $urlHelper = $plugins->get('url');
        $easyMeta = $services->get('Common\EasyMeta');
        $userIsAllowed = $plugins->get('userIsAllowed');
        $translatePlural = $plugins->get('translatePlural');

        $resourceLabel = $easyMeta->resourceLabel($resourceName);
        $resourcesLabel = $easyMeta->resourceLabelPlural($resourceName);
        $controllerName = $easyMeta->resourceType($resourceName);
        $resourceEntity = $easyMeta->entityClass($resourceName);

        if ($resourceEntity) {
            $total = $services->get('Omeka\ApiManager')->search($resourceName, ['resource_template_id' => $resourceTemplate->id(), 'limit' => 0])->getTotalResults();
            $urlBrowse = $urlHelper('admin/default', ['controller' => $controllerName, 'action' => 'browse'], ['query' => ['resource_template_id' => $resourceTemplate->id()]]);
            $label = $translatePlural($resourceLabel, $resourcesLabel, $total);
            echo sprintf(
                '<li class="total-resources">%s</li>',
                $hyperlink($total, $urlBrowse, [
                    'class' => 'quick-total',
                    'title' => sprintf($translate('Browse %1$d %2$s'), $total, $label),
                ])
            );
        }

        if (!in_array($resourceName, ['resources', 'media']) && $userIsAllowed($resourceEntity, 'create')) {
            $urlPlus = $urlHelper('admin/default', ['controller' => $controllerName, 'action' => 'add'], ['query' => ['resource_template_id' => $resourceTemplate->id()]]);
            echo sprintf('<li>%s</li>', $hyperlink('', $urlPlus, ['class' => 'o-icon-add', 'title' => sprintf($translate('Add new %s'), $translate($resourceLabel))]));
        } else {
            echo '<li><span class="no-action" style="display: inline-block; width: 24px;"></span></li>';
        }

        // Check the entity permission, like the "add" button above, instead of
        // building the admin controller acl resource, whose name is not always
        // in the Omeka namespace (annotations, digital objects, etc.).
        if ($resourceEntity && $userIsAllowed($resourceEntity, 'update')) {
            echo sprintf(
                '<li><a class="apply-template-trigger" href="#" data-template-id="%d" data-resource-count="%d" title="%s"><span class="fas fa-sync" aria-hidden="true" style="margin-left: 8px;"></span></a></li>',
                $resourceTemplate->id(),
                $total,
                $translate('Apply template to resources')
            );
        }
    }

    public function handleResourceTemplateBrowseAfter(Event $event): void
    {
        $view = $event->getTarget();
        echo $view->partial('common/apply-template-sidebar', [
            'templateId' => 0,
            'resourceCount' => 0,
        ]);
        $view->headLink()->appendStylesheet(
            $view->assetUrl('css/advanced-resource-template-admin.css', 'AdvancedResourceTemplate')
        );
        $view->headScript()->appendFile(
            $view->assetUrl('js/apply-template.js', 'AdvancedResourceTemplate')
        );
    }

    public function handlePropertyViewDetails(Event $event): void
    {
        $view = $event->getTarget();
        $property = $event->getParam('entity');
        if (!$property instanceof \Omeka\Api\Representation\PropertyRepresentation) {
            return;
        }

        $url = $view->plugin('url');
        $api = $view->api();
        $escape = $view->plugin('escapeHtml');
        $hyperlink = $view->plugin('hyperlink');
        $translate = $view->plugin('translate');

        $propertyId = $property->id();
        $services = $this->getServiceLocator();
        $request = $services->get('Request');
        $templateId = $request->getQuery('resource_template_id');

        // Build query: filter by property existence and optionally by template.
        $baseQuery = [
            'property' => [
                ['property' => $propertyId, 'type' => 'ex'],
            ],
        ];
        if ($templateId) {
            $baseQuery['resource_template_id'] = (int) $templateId;
        }

        $itemSetCount = $api
            ->search('item_sets', $baseQuery + ['limit' => 0])
            ->getTotalResults();
        $mediaCount = $api
            ->search('media', $baseQuery + ['limit' => 0])
            ->getTotalResults();

        if ($itemSetCount) {
            echo '<div class="meta-group">';
            echo '<h4>' . $escape($translate('Item sets')) . '</h4>';
            echo '<div class="value">' . $hyperlink(
                $itemSetCount,
                $url('admin/default', ['controller' => 'item-set', 'action' => 'browse'], ['query' => $baseQuery])
            ) . '</div>';
            echo '</div>';
        }

        if ($mediaCount) {
            echo '<div class="meta-group">';
            echo '<h4>' . $escape($translate('Media')) . '</h4>';
            echo '<div class="value">' . $hyperlink(
                $mediaCount,
                $url('admin/default', ['controller' => 'media', 'action' => 'browse'], ['query' => $baseQuery])
            ) . '</div>';
            echo '</div>';
        }

        // If filtered by template, also show the template-specific item count,
        // after the global one shown by core.
        if ($templateId) {
            $itemCount = $api
                ->search('items', $baseQuery + ['limit' => 0])
                ->getTotalResults();
            $itemSetCount = $api
                ->search('item_sets', $baseQuery + ['limit' => 0])
                ->getTotalResults();
            $mediaCount = $api
                ->search('media', $baseQuery + ['limit' => 0])
                ->getTotalResults();
            echo '<div class="meta-group">';
            echo '<h4>' . $escape($translate('Resources for this template')) . '</h4>';
            echo '<div class="value">' . $hyperlink(
                sprintf($translate('Items: %d'), $itemCount),
                $url('admin/default', ['controller' => 'item', 'action' => 'browse'], ['query' => $baseQuery])
            ) . '</div>';
            if ($itemSetCount) {
                echo '<div class="value">' . $hyperlink(
                    sprintf($translate('Item sets: %d'), $itemSetCount),
                    $url('admin/default', ['controller' => 'item-set', 'action' => 'browse'], ['query' => $baseQuery])
                ) . '</div>';
            }
            if ($mediaCount) {
                echo '<div class="value">' . $hyperlink(
                    sprintf($translate('Media: %d'), $mediaCount),
                    $url('admin/default', ['controller' => 'media', 'action' => 'browse'], ['query' => $baseQuery])
                ) . '</div>';
            }
            echo '</div>';
        }
    }

    public function addResourceTemplateFormElements(Event $event): void
    {
        // For an example, see module Contribute (fully standard anyway).

        /** @var \Omeka\Form\ResourceTemplateForm $form */
        $form = $event->getTarget();
        $advancedFieldset = $this->getServiceLocator()->get('FormElementManager')
            ->get(\AdvancedResourceTemplate\Form\ResourceTemplateDataFieldset::class)
            ->setName('advancedresourcetemplate');
        // To simplify saved data, the elements are added directly to fieldset.
        $fieldset = $form->get('o:data');
        // Merge element groups for section headings.
        $existingGroups = $fieldset->getOption('element_groups') ?: [];
        $newGroups = $advancedFieldset->getOption('element_groups') ?: [];
        if ($newGroups) {
            $fieldset->setOption('element_groups', $existingGroups + $newGroups);
        }
        foreach ($advancedFieldset->getElements() as $element) {
            $fieldset->add($element);
        }
    }

    public function addResourceTemplatePropertyFieldsetElements(Event $event): void
    {
        // For an example, see module Contribute (fully standard anyway).

        /**
         * // @var \Omeka\Form\ResourceTemplatePropertyFieldset $fieldset
         * @var \AdvancedResourceTemplate\Form\ResourceTemplatePropertyFieldset $fieldset
         * @var \AdvancedResourceTemplate\Form\ResourceTemplatePropertyDataFieldset $advancedFieldset
         */
        $fieldset = $event->getTarget();
        $advancedFieldset = $this->getServiceLocator()->get('FormElementManager')
            ->get(\AdvancedResourceTemplate\Form\ResourceTemplatePropertyDataFieldset::class)
            ->setName('advancedresourcetemplate_property');
        // The bug inside the fieldset for o:data implies to set elements at the root.
        // Anyway, it simplifies saving data.
        // $fieldset
        //     ->get('o:data')
        //     ->add($advancedFieldset);
        foreach ($advancedFieldset->getElements() as $element) {
            $fieldset->add($element);
        }
    }

    protected function getRouteResourceName(?Status $status = null): ?string
    {
        if (!$status) {
            /** @var \Omeka\Mvc\Status $status */
            $services = $this->getServiceLocator();
            $status = $services->get('Omeka\Status');
        }

        // Limit resource templates to the current resource type.
        // The resource type can be known only via the route.
        $controllerToResourceNames = [
            'Omeka\Controller\Admin\Item' => 'items',
            'Omeka\Controller\Admin\Media' => 'media',
            'Omeka\Controller\Admin\ItemSet' => 'item_sets',
            'Omeka\Controller\Site\Item' => 'items',
            'Omeka\Controller\Site\Media' => 'media',
            'Omeka\Controller\Site\ItemSet' => 'item_sets',
            'item' => 'items',
            'media' => 'media',
            'item-set' => 'item_sets',
            'items' => 'items',
            'itemset' => 'item_sets',
            'item_sets' => 'item_sets',
            // Module Annotate.
            'Annotate\Controller\Admin\Annotation' => 'annotations',
            'Annotate\Controller\Site\Annotation' => 'annotations',
            'annotation' => 'annotations',
            'annotations' => 'annotations',
            // Module DigitalObject.
            'DigitalObject\Controller\Admin\DigitalObject' => 'digital_objects',
            'DigitalObject\Controller\Site\DigitalObject' => 'digital_objects',
            'digital-object' => 'digital_objects',
            'digital_objects' => 'digital_objects',
            // Module Thesaurus.
            'Thesaurus\Controller\Admin\ConceptController' => 'concepts',
            'concept' => 'concepts',
            'concepts' => 'concepts',
        ];
        $params = $status->getRouteMatch()->getParams();
        $controller = $params['controller'] ?? $params['__CONTROLLER__'] ?? null;

        return $controllerToResourceNames[$controller] ?? null;
    }

    /**
     * Store some settings of ressource templates in settngs for easier process.
     *
     * Instead of multiplying columns in the database table resource_template_data,
     * some settings are managed differently for now.
     */
    protected function storeResourceTemplateSettings(): void
    {
        // Resource templates can be searched only by id or by label, not data,
        // but they should be searched by option "use_for_resources" in many
        // places, so it is stored in main settings too.
        // TODO To store the options for available templates by resource is possible, but probably useless.

        /**
         * @var \Doctrine\DBAL\Connection $connection
         * @var \Omeka\Settings\Settings $settings
         */
        $services = $this->getServiceLocator();
        $connection = $services->get('Omeka\Connection');
        $settings = $services->get('Omeka\Settings');

        // The connection is required because the module entities are not
        // available during upgrade.

        // Since data are json, it's hard to extract them with mysql < 8, so
        // process here.
        $qb = $connection->createQueryBuilder();
        $qb
            ->select(
                'resource_template.id',
                'resource_template_data.data',
            )
            ->from('resource_template')
            ->leftJoin('resource_template', 'resource_template_data', 'resource_template_data', 'resource_template_data.resource_template_id = resource_template.id')
        ;
        $templatesData = $connection->executeQuery($qb->getSQL(), $qb->getParameters())->fetchAllKeyValue();
        $templatesByResourceNames = [
            'items' => [],
            'media' => [],
            'item_sets' => [],
            'value_annotations' => [],
            // Module Annotate.
            'annotations' => [],
            // Module DigitalObject.
            'digital_objects' => [],
            // Module Thesaurus.
            'concepts' => [],
        ];
        foreach ($templatesData as $templateId => $templateData) {
            $templateId = (int) $templateId;
            $templateData = $templateData ? json_decode($templateData, true) : null;
            if ($templateData === null
                // When null or empty array, the template is not used.
                || !array_key_exists('use_for_resources', $templateData)
            ) {
                $templatesByResourceNames['items'][] = $templateId;
                $templatesByResourceNames['media'][] = $templateId;
                $templatesByResourceNames['item_sets'][] = $templateId;
                $templatesByResourceNames['value_annotations'][] = $templateId;
                $templatesByResourceNames['annotations'][] = $templateId;
                $templatesByResourceNames['digital_objects'][] = $templateId;
                $templatesByResourceNames['concepts'][] = $templateId;
            } elseif (is_array($templateData['use_for_resources'])) {
                foreach ($templateData['use_for_resources'] as $resourceName) {
                    $templatesByResourceNames[$resourceName][] = $templateId;
                }
            }
        }
        $settings->set('advancedresourcetemplate_templates_by_resource', $templatesByResourceNames);
    }

    protected function autofillersToString($autofillers)
    {
        if (is_string($autofillers)) {
            return $autofillers;
        }

        $result = '';
        foreach ($autofillers as $key => $autofiller) {
            $label = empty($autofiller['label']) ? '' : $autofiller['label'];
            $result .= $label ? "[$key] = $label\n" : "[$key]\n";
            if (!empty($autofiller['url'])) {
                $result .= $autofiller['url'] . "\n";
            }
            if (!empty($autofiller['query'])) {
                $result .= '?' . $autofiller['query'] . "\n";
            }
            if (!empty($autofiller['mapping'])) {
                // For generic resource, display the label and the list first.
                $mapping = $autofiller['mapping'];
                foreach ($autofiller['mapping'] as $key => $map) {
                    if (isset($map['to']['pattern'])
                        && in_array($map['to']['pattern'], ['{__label__}', '{list}'])
                    ) {
                        unset($mapping[$key]);
                        unset($map['to']['pattern']);
                        $mapping = [$key => $map] + $mapping;
                    }
                }
                $autofiller['mapping'] = $mapping;
                foreach ($autofiller['mapping'] as $map) {
                    $to = &$map['to'];
                    if (!empty($map['from'])) {
                        $result .= $map['from'];
                    }
                    $result .= ' = ';
                    if (!empty($to['field'])) {
                        $result .= $to['field'];
                    }
                    if (!empty($to['type'])) {
                        $result .= ' ^^' . $to['type'];
                    }
                    if (!empty($to['@language'])) {
                        $result .= ' @' . $to['@language'];
                    }
                    if (!empty($to['is_public'])) {
                        $result .= ' §' . ($to['is_public'] === 'private' ? 'private' : 'public');
                    }
                    if (!empty($to['pattern'])) {
                        $result .= ' ~ ' . $to['pattern'];
                    }
                    $result .= "\n";
                }
            }
            $result .= "\n";
        }

        return mb_substr($result, 0, -1);
    }

    public function stringToAutofillers($string)
    {
        if (is_array($string)) {
            return $string;
        }

        /** @var \AdvancedResourceTemplate\Mvc\Controller\Plugin\FieldNameToProperty $fieldNameToProperty */
        $fieldNameToProperty = $this->getServiceLocator()->get('ControllerPluginManager')->get('fieldNameToProperty');

        $result = [];
        $lines = $this->stringToList($string);
        $matches = [];
        $autofillerKey = null;
        foreach ($lines as $line) {
            // Start a new autofiller.
            $first = mb_substr($line, 0, 1);
            if ($first === '[') {
                preg_match('~^\[\s*(?<service>[a-zA-Z][\w-]*)\s*(?:\:\s*(?<sub>[a-zA-Z][a-zA-Z0-9:]*))?\s*(?:#\s*(?<variant>[^\]]+))?\s*\]\s*(?:=?\s*(?<label>.*))$~', $line, $matches);
                if (empty($matches['service'])) {
                    continue;
                }
                $autofillerKey = $matches['service']
                    . (empty($matches['sub']) ? '' : ':' . $matches['sub'])
                    . (empty($matches['variant']) ? '' : ' #' . $matches['variant']);
                $result[$autofillerKey] = [
                    'service' => $matches['service'],
                    'sub' => $matches['sub'],
                    'label' => empty($matches['label']) ? null : $matches['label'],
                    'mapping' => [],
                ];
            } elseif (!$autofillerKey) {
                // Nothing.
            } elseif ($first === '?') {
                $result[$autofillerKey]['query'] = mb_substr($line, 1);
            } elseif (mb_strpos($line, 'https://') === 0 || mb_strpos($line, 'http://') === 0) {
                $result[$autofillerKey]['url'] = $line;
            } else {
                // Fill a map of an autofiller.
                $pos = $first === '~'
                    ? mb_strpos($line, '=')
                    : mb_strrpos(strtok($line, '~'), '=');
                $from = $pos === false ? '' : trim(mb_substr($line, 0, $pos));
                $to = $pos === false ? trim($line) : trim(mb_substr($line, $pos + 1));
                if (!$from || !$to) {
                    continue;
                }
                $ton = $fieldNameToProperty($to);
                if (!$ton) {
                    continue;
                }
                $result[$autofillerKey]['mapping'][] = [
                    'from' => $from,
                    'to' => array_filter($ton, fn ($v) => $v !== null),
                ];
            }
        }
        return $result;
    }

    /**
     * Get each line of a string separately.
     */
    protected function stringToList($string): array
    {
        return array_filter(array_map('trim', explode("\n", $this->fixEndOfLine($string))), 'strlen');
    }

    /**
     * Clean the text area from end of lines.
     *
     * This method fixes Windows and Apple copy/paste from a textarea input.
     */
    protected function fixEndOfLine($string): string
    {
        return strtr((string) $string, ["\r\n" => "\n", "\n\r" => "\n", "\r" => "\n"]);
    }
}
