<?php declare(strict_types=1);

namespace AdvancedResourceTemplate;

use Common\Stdlib\PsrMessage;
use Omeka\Module\Exception\ModuleCannotInstallException;

/**
 * @var Module $this
 * @var \Laminas\ServiceManager\ServiceLocatorInterface $services
 * @var string $newVersion
 * @var string $oldVersion
 *
 * @var \Omeka\Api\Manager $api
 * @var callable $url
 * @var callable $linkParams
 * @var \Laminas\Log\Logger $logger
 * @var \Omeka\Settings\Settings $settings
 * @var \Laminas\I18n\View\Helper\Translate $translate
 * @var \Doctrine\DBAL\Connection $connection
 * @var \Laminas\Mvc\I18n\Translator $translator
 * @var \Doctrine\ORM\EntityManager $entityManager
 * @var \Omeka\Settings\SiteSettings $siteSettings
 * @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger
 */
$plugins = $services->get('ControllerPluginManager');
$helpers = $services->get('ViewHelperManager');
// Links of messages must never break an upgrade: outside of a web request, the
// router or a route may be unavailable, for example the one of a module that
// is upgraded in the same process, so an empty url is returned instead.
$url = function (string $route, array $params = [], array $options = []) use ($helpers): string {
    try {
        return (string) $helpers->get('url')($route, $params, $options);
    } catch (\Throwable $e) {
        return '';
    }
};
// The params "link" and "link_end" of a message, empty without url, so the
// text is kept without link.
$linkParams = fn (string $href): array => $href === ''
    ? ['link' => '', 'link_end' => '']
    : ['link' => sprintf('<a href="%s">', htmlspecialchars($href)), 'link_end' => '</a>'];
$api = $plugins->get('api');
$logger = $services->get('Omeka\Logger');
$settings = $services->get('Omeka\Settings');
$translate = $plugins->get('translate');
$translator = $services->get('MvcTranslator');
$connection = $services->get('Omeka\Connection');
$messenger = $plugins->get('messenger');
$siteSettings = $services->get('Omeka\Settings\Site');
$entityManager = $services->get('Omeka\EntityManager');

$localConfig = require dirname(__DIR__, 2) . '/config/module.config.php';

if (!method_exists($this, 'checkModuleActiveVersion') || !$this->checkModuleActiveVersion('Common', '3.4.98')) {
    $message = new \Omeka\Stdlib\Message(
        'The module %1$s should be upgraded to version %2$s or later.', // @translate
        'Common', '3.4.98'
    );
    $messenger->addError($message);
    throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $translate('Missing requirement. Unable to upgrade.')); // @translate
}

$hasError = false;

if (!$this->checkModuleAvailability('DynamicItemSets', '3.4.5')) {
    $message = new PsrMessage(
        $translate('Some features require the module {module} to be upgraded to version {version} or later.'), // @translate
        ['module' => 'Dynamic Item Sets', 'version' => '3.4.5']
    );
    $messenger->addError($message);
    $hasError = true;
}

if (!$this->checkModuleAvailability('Mapper', '3.4.10')) {
    $message = new \Omeka\Stdlib\Message(
        $translate('The module %1$s should be upgraded to version %2$s or later.'), // @translate
        'Mapper', '3.4.10'
    );
    $messenger->addError($message);
    $hasError = true;
}

if (!$this->checkModuleAvailability('AdvancedSearch', '3.4.62')) {
    $message = new \Common\Stdlib\PsrMessage(
        $translate('Some features require the module {module} to be upgraded to version {version} or later.'), // @translate
        ['module' => 'Advanced Search', 'version' => '3.4.62']
    );
    $messenger->addWarning($message);
}

if ($hasError) {
    throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $translate('Missing requirement. Unable to upgrade.')); // @translate
}

if (version_compare((string) $oldVersion, '3.3.3.3', '<')) {
    $this->execSqlFromFile($this->modulePath() . '/data/install/schema.sql');
}

if (version_compare((string) $oldVersion, '3.3.4', '<')) {
    $sql = <<<'SQL'
        ALTER TABLE `resource_template_property_data`
        DROP INDEX UNIQ_B133BBAA2A6B767B;
        SQL;
    try {
        $connection->executeStatement($sql);
    } catch (\Throwable $e) {
    }
    $sql = <<<'SQL'
        ALTER TABLE `resource_template_property_data`
        ADD INDEX IDX_B133BBAA2A6B767B (`resource_template_property_id`);
        SQL;
    try {
        $connection->executeStatement($sql);
    } catch (\Throwable $e) {
    }
}

if (version_compare((string) $oldVersion, '3.3.4.3', '<')) {
    // @link https://www.doctrine-project.org/projects/doctrine-dbal/en/2.6/reference/types.html#array-types
    $sql = <<<'SQL'
        ALTER TABLE `resource_template_data`
        CHANGE `data` `data` LONGTEXT NOT NULL COMMENT '(DC2Type:json)';
        SQL;
    $connection->executeStatement($sql);
    $sql = <<<'SQL'
        ALTER TABLE `resource_template_property_data`
        CHANGE `data` `data` LONGTEXT NOT NULL COMMENT '(DC2Type:json)';
        SQL;
    $connection->executeStatement($sql);
}

if (version_compare((string) $oldVersion, '3.3.4.13', '<')) {
    // Add the term name to the list of suggested classes.
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'data')
        ->from('resource_template_data', 'resource_template_data')
        ->orderBy('resource_template_data.id', 'asc')
        ->where('resource_template_data.data LIKE "%suggested_resource_class_ids%"')
    ;
    $templateDatas = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($templateDatas as $id => $templateData) {
        $templateData = json_decode($templateData, true);
        if (empty($templateData['suggested_resource_class_ids'])) {
            continue;
        }
        $result = [];
        foreach ($api->search('resource_classes', ['id' => array_values($templateData['suggested_resource_class_ids'])], ['initialize' => false])->getContent() as $class) {
            $result[$class->term()] = $class->id();
        }
        $templateData['suggested_resource_class_ids'] = $result;
        $quotedTemplateData = $connection->quote(json_encode($templateData));
        $sql = <<<SQL
            UPDATE `resource_template_data`
            SET
                `data` = $quotedTemplateData
            WHERE `id` = $id;
            SQL;
        $connection->executeStatement($sql);
    }

    $message = new PsrMessage(
        'New settings were added to the resource templates.' // @translate
    );
    $messenger->addSuccess($message);
    $message = new PsrMessage(
        'Values are now validated against settings in all cases, included background or direct api process.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare((string) $oldVersion, '3.3.4.14', '<')) {
    // Use "yes" for all simple parameters.
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'data')
        ->from('resource_template_data', 'resource_template_data')
    ;
    $templateDatas = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($templateDatas as $id => $templateData) {
        $templateData = json_decode($templateData, true);
        foreach ([
            'require_resource_class',
            'closed_class_list',
            'closed_property_list',
            'quick_new_resource',
            'no_language',
            'value_suggest_keep_original_label',
            'value_suggest_require_uri',
        ] as $key) {
            if (array_key_exists($key, $templateData)) {
                if (in_array($templateData[$key], [true, 1, '1', 'true', 'yes', 'on'], true)) {
                    $templateData[$key] = 'yes';
                } else {
                    unset($templateData[$key]);
                }
            }
        }
        $quotedTemplateData = $connection->quote(json_encode($templateData));
        $sql = <<<SQL
            UPDATE `resource_template_data`
            SET
                `data` = $quotedTemplateData
            WHERE `id` = $id;
            SQL;
        $connection->executeStatement($sql);
    }

    $qb = $connection->createQueryBuilder();
    $qb
        ->select('id', 'data')
        ->from('resource_template_property_data', 'resource_template_property_data')
    ;
    $templatePropertyDatas = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($templatePropertyDatas as $id => $templatePropertyData) {
        $templatePropertyData = json_decode($templatePropertyData, true);
        foreach ([
            'property_read_only',
            'locked_value',
        ] as $key) {
            if (array_key_exists($key, $templatePropertyData)) {
                if (in_array($templatePropertyData[$key], [true, 1, '1', 'true', 'yes', 'on'], true)) {
                    $templatePropertyData[$key] = 'yes';
                } else {
                    unset($templatePropertyData[$key]);
                }
            }
        }
        $quotedTemplatePropertyData = $connection->quote(json_encode($templatePropertyData));
        $sql = <<<SQL
            UPDATE `resource_template_property_data`
            SET
                `data` = $quotedTemplatePropertyData
            WHERE `id` = $id;
            SQL;
        $connection->executeStatement($sql);
    }

    $settings->set('advancedresourcetemplate_resource_form_elements',
        $localConfig['advancedresourcetemplate']['settings']['advancedresourcetemplate_resource_form_elements']);

    $message = new PsrMessage(
        'New settings were added to the template.' // @translate
    );
    $messenger->addSuccess($message);
    $message = new PsrMessage(
        'New settings were added to the {link}main settings{link_end} to simplify resource form.', // @translate
        $linkParams($url('admin/default', ['controller' => 'setting', 'action' => 'browse'], ['fragment' => 'advanded-resource-template']))
    );
    $message->setEscapeHtml(false);
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.3.4.15', '<')) {
    $message = new PsrMessage(
        'It’s now possible to group a long list of template properties.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.4.4.16', '<')) {
    // Replace the option "default_language" by the new "o:default_language".
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('*')
        ->from('resource_template_property_data', 'resource_template_property_data')
    ;
    $templatePropertyDatas = $connection->executeQuery($qb->getSQL())->fetchAllAssociative();
    $sqlRtp = <<<SQL
        UPDATE `resource_template_property`
        SET
            `default_lang` = :default_lang
        WHERE `id` = :rtp_id;
        SQL;
    $sqlRtpd = <<<SQL
        UPDATE `resource_template_property_data`
        SET
            `data` = :data
        WHERE `id` = :id;
        SQL;
    foreach ($templatePropertyDatas as $templatePropertyData) {
        $rtpData = json_decode($templatePropertyData['data'], true);
        if (!empty($rtpData['default_language'])) {
            $connection->executeStatement($sqlRtp, [
                'default_lang' => $rtpData['default_language'],
                'rtp_id' => (int) $templatePropertyData['resource_template_property_id'],
            ]);
        }
        $rtpData['o:default_lang'] = empty($rtpData['default_language']) ? null : $rtpData['default_language'];
        unset($rtpData['default_language']);
        $connection->executeStatement($sqlRtpd, [
            'data' => json_encode($rtpData),
            'id' => (int) $templatePropertyData['id'],
        ]);
    }
}

if (version_compare((string) $oldVersion, '3.4.4.18', '<')) {
    $message = new PsrMessage(
        'It’s now possible to set a control input for literal values.' // @translate
    );
    $messenger->addSuccess($message);
    $message = new PsrMessage(
        'It’s now possible to set a custom vocab open, so the user can complete the authority list when filiing data for a resource.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.4.20', '<')) {
    $message = new PsrMessage(
        'It’s now possible to set resource template for annotations on each property.' // @translate
    );
    $messenger->addSuccess($message);
    $message = new PsrMessage(
        'The format for automatic value and autofilling has changed slightly and upgrade is not automatic. You should check them if you use this feature. See {link}readme{link_end} for more info.', // @translate
        [
            'link' => '<a href="https://gitlab.com/Daniel-KM/Omeka-S-module-AdvancedResourceTemplate#automatic-value" _target="blank" rel="noopener">',
            'link_end' => '</a>',
        ]
    );
    $message->setEscapeHtml(false);
    $messenger->addWarning($message);
}

if (version_compare((string) $oldVersion, '3.4.21', '<')) {
    $message = new PsrMessage(
        'It’s now possible to order linked resources by another property than title (require Omeka S v4.1).' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.4.22', '<')) {
    // Create a resource data for all resource templates.
    $sql = <<<SQL
        INSERT INTO resource_template_data (resource_template_id, data)
        SELECT resource_template.id, "{}"
        FROM resource_template
        LEFT JOIN resource_template_data ON resource_template_data.resource_template_id = resource_template.id
        WHERE resource_template_data.resource_template_id IS NULL
        ;
        SQL;
    $connection->executeStatement($sql);

    // Make all templates available to all resources by default.
    $qb = $connection->createQueryBuilder();
    $qb
        ->select(
            'resource_template_data.id',
            'resource_template_data.resource_template_id',
            'resource_template_data.data'
        )
        ->from('resource_template_data', 'resource_template_data')
    ;
    $templateDatas = $connection->executeQuery($qb->getSQL())->fetchAllAssociativeIndexed();

    // Except templates used for Annotations (module Cartography).
    $annotationTemplates = $settings->get('cartography_template_describe') ?: [];
    $annotationTemplates = array_merge($annotationTemplates, $settings->get('cartography_template_locate') ?: []);
    // It is not possible to search by class before Omeka S v4.1.
    try {
        $property = 'oa:Annotation';
        $vocabularyId = $api->read('vocabularies', ['prefix' => strtok($property, ':')])->getContent()->id();
        $classAnnotation = $api->read('resource_classes', ['vocabulary' => $vocabularyId, 'localName' => strtok(':')])->getContent();
    } catch (\Throwable $e) {
        $classAnnotation = null;
    }
    if ($classAnnotation) {
        $qb = $connection->createQueryBuilder();
        $qb
            ->select('id')
            ->from('resource_template', 'resource_template')
            ->where($qb->expr()->eq('resource_class_id', $classAnnotation->id()))
        ;
        $annotationTemplatesMore = $connection->executeQuery($qb->getSQL())->fetchFirstColumn() ?: [];
        $annotationTemplates = array_merge($annotationTemplates, $annotationTemplatesMore);
    }
    $annotationTemplates = array_unique(array_map('intval', $annotationTemplates));

    // Except template for Thesaurus.
    $thesaurusTemplates = [];
    try {
        $thesaurusTemplateScheme = $api->read('resource_templates', ['label' => 'Thesaurus Scheme'])->getContent();
    } catch (\Throwable $e) {
        $thesaurusTemplateScheme = null;
    }
    try {
        $thesaurusTemplateConcept = $api->read('resource_templates', ['label' => 'Thesaurus Concept'])->getContent();
    } catch (\Throwable $e) {
        $thesaurusTemplateConcept = null;
    }
    if ($thesaurusTemplateScheme) {
        $thesaurusTemplates[] = $thesaurusTemplateScheme->id();
    }
    if ($thesaurusTemplateConcept) {
        $thesaurusTemplates[] = $thesaurusTemplateConcept->id();
    }
    $thesaurusTemplateSchemeId = $settings->get('thesaurus_skos_scheme_template_id');
    if ($thesaurusTemplateSchemeId) {
        try {
            $thesaurusTemplateScheme = $api->read('resource_templates', ['id' => $thesaurusTemplateSchemeId])->getContent();
        } catch (\Throwable $e) {
            $thesaurusTemplateScheme = null;
        }
        if ($thesaurusTemplateScheme) {
            $thesaurusTemplates[] = $thesaurusTemplateScheme->id();
        }
    }
    $thesaurusTemplateConceptId = $settings->get('thesaurus_skos_concept_template_id');
    if ($thesaurusTemplateConceptId) {
        try {
            $thesaurusTemplateConcept = $api->read('resource_templates', ['id' => $thesaurusTemplateConceptId])->getContent();
        } catch (\Throwable $e) {
            $thesaurusTemplateConcept = null;
        }
        if ($thesaurusTemplateConcept) {
            $thesaurusTemplates[] = $thesaurusTemplateConcept->id();
        }
    }
    $thesaurusTemplates = array_unique(array_map('intval', $thesaurusTemplates));

    foreach ($templateDatas as $id => $templateRow) {
        $templateData = json_decode($templateRow['data'], true) ?: [];
        if (isset($templateData['use_for_resources']) && $templateData['use_for_resources'] === ['value_annotations']) {
            $templateData['use_for_resources'] = ['value_annotations'];
        } elseif (in_array($templateRow['resource_template_id'], $annotationTemplates)) {
            $templateData['use_for_resources'] = ['annotations'];
        } elseif (in_array($templateRow['resource_template_id'], $thesaurusTemplates)) {
            $templateData['use_for_resources'] = ['items'];
        } else {
            $templateData['use_for_resources'] = (int) $templateRow['resource_template_id'] === 1
                ? ['items', 'media', 'item_sets']
                : ['items'];
        }
        $quotedTemplateData = $connection->quote(json_encode($templateData));
        $sql = <<<SQL
            UPDATE `resource_template_data`
            SET
                `data` = $quotedTemplateData
            WHERE `id` = $id;
            SQL;
        $connection->executeStatement($sql);
    }

    $this->storeResourceTemplateSettings();

    $message = new PsrMessage(
        'It’s now possible to limit templates available by resource, for example the template "Incunable" for items only and the template "Folio" for medias only.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'It’s now possible to specify templates by property for value annotations.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'All existing templates are made available by items only. Check your templates if you need.' // @translate
    );
    $messenger->addWarning($message);

    $message = new PsrMessage(
        'If you use specific templates, you may have to check this new parameter.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare((string) $oldVersion, '3.4.23', '<')) {
    $message = new PsrMessage(
        'It’s now possible to specify templates for annotations of module Annotate.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.4.25', '<')) {
    $settings->set('advancedresourcetemplate_skip_private_values', false);
    $message = new PsrMessage(
        'A new main setting was added to hide private values in public sites.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.4.26', '<')) {
    // Update tables with new index names.
    $sql = <<<'SQL'
        ALTER TABLE `resource_template_data`
            DROP INDEX UNIQ_31D1FFC816131EA;
        SQL;
    try {
        $connection->executeStatement($sql);
    } catch (\Throwable $e) {
    }
    $sql = <<<'SQL'
        ALTER TABLE `resource_template_property_data`
            DROP INDEX IDX_B133BBAA16131EA,
            DROP INDEX IDX_B133BBAA2A6B767B;
        SQL;
    try {
        $connection->executeStatement($sql);
    } catch (\Throwable $e) {
    }
    $sql = <<<'SQL'
        ALTER TABLE `resource_template_data`
            ADD UNIQUE INDEX uniq_resource_template_id (`resource_template_id`);
        SQL;
    try {
        $connection->executeStatement($sql);
    } catch (\Throwable $e) {
    }
    $sql = <<<'SQL'
        ALTER TABLE `resource_template_property_data`
            ADD INDEX idx_resource_template_id (`resource_template_id`),
            ADD INDEX idx_resource_template_property_id (`resource_template_property_id`);
        SQL;
    try {
        $connection->executeStatement($sql);
    } catch (\Throwable $e) {
    }

    // Add the resource template and resource class to value annotations.
    // TODO Use a single query instead of four requests (or use a temp view).

    // Get the default template id for all templates.
    $sql = <<<'SQL'
        SELECT
            `resource_template_id` AS rtid,
            REPLACE(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(
                `data`, '"value_annotations_template":', -1
            ), ',', 1), '}', 1), '"', '') AS vartid
        FROM `resource_template_data`
        WHERE `data` LIKE '%"value#_annotations#_template":%' ESCAPE "#"
            AND `data` NOT LIKE '%"value#_annotations#_template":""%' ESCAPE "#"
            AND `data` NOT LIKE '%"value#_annotations#_template":"none"%' ESCAPE "#"
        ;
        SQL;
    $rtVaTemplates = $connection->executeQuery($sql)->fetchAllKeyValue();

    // Get the specific template id for all property templates.
    $sql = <<<'SQL'
        SELECT
            CONCAT(`resource_template_property`.`resource_template_id`, "-", `property_id`),
            REPLACE(SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(
                `data`, '"value_annotations_template":', -1
            ), ',', 1), '}', 1), '"', '') AS vartid
        FROM `resource_template_property_data`
        JOIN `resource_template_property` ON `resource_template_property`.`id` = `resource_template_property_data`.`resource_template_property_id`
        WHERE `data` LIKE '%"value#_annotations#_template":%' ESCAPE "#"
        ;
        SQL;
    $rtpVaTemplates = $connection->executeQuery($sql)->fetchAllKeyValue();

    // Get the main class associated with the templates.
    $sql = <<<'SQL'
        SELECT `id`, `resource_class_id`
        FROM `resource_template`
        WHERE `resource_class_id` IS NOT NULL
        ;
        SQL;
    $templateClasses = $connection->executeQuery($sql)->fetchAllKeyValue();

    // Set default value annotation template when there is no specific property
    // value annotation template.
    foreach ($rtpVaTemplates as $rtProp => &$rtpVaTemplate) {
        $rtpVaTemplate = $rtpVaTemplate ?: ($rtVaTemplates[strtok($rtProp, '-')] ?? null);
    }
    unset($rtpVaTemplate);

    $rtpVaTemplates = array_filter($rtpVaTemplates);

    if (count($rtpVaTemplates)) {
        $rtVaTemplatesString = '';
        $rtVaClassesString = '';
        $rtVaTemplatesCase = '';
        $rtVaClassesCase = '';
        foreach ($rtpVaTemplates as $rtProp => $rtpVaTemplate) {
            $rtVaTemplatesCase .= is_numeric($rtpVaTemplate)
                ? sprintf("        WHEN '%s' THEN %s\n", $rtProp, $rtpVaTemplate)
                : '';
            $rtVaClassesCase .= isset($templateClasses[$rtpVaTemplate])
                ? sprintf("        WHEN '%s' THEN %s\n", $rtProp, $templateClasses[$rtpVaTemplate])
                : '';
        }
        if (trim($rtVaTemplatesCase)) {
            $rtVaTemplatesString = '    CASE CONCAT(`resource_main`.`resource_template_id`, "-", `value`.`property_id`)' . "\n        "
                . $rtVaTemplatesCase
                . "        ELSE NULL\n    END";
        }
        if (trim($rtVaClassesCase)) {
            $rtVaClassesString = '    CASE CONCAT(`resource_main`.`resource_template_id`, "-", `value`.`property_id`)' . "\n        "
                . $rtVaClassesCase
                . "        ELSE NULL\n    END";
        }
    }
    if (empty($rtVaTemplatesString)) {
        $rtVaTemplatesString = 'NULL';
    }
    if (empty($rtVaClassesString)) {
        $rtVaClassesString = 'NULL';
    }

    // Do the update.
    $sql = <<<SQL
        UPDATE `resource`
        INNER JOIN `value` ON `value`.`value_annotation_id` = `resource`.`id`
        LEFT JOIN `resource` AS `resource_main` ON `resource_main`.`id` = `value`.`resource_id`
        SET
            `resource`.`resource_class_id` = $rtVaClassesString,
            `resource`.`resource_template_id` = $rtVaTemplatesString
        WHERE `value`.`value_annotation_id` IS NOT NULL
        ;
        SQL;
    $connection->executeStatement($sql);

    // Update new names of geometric data types that is not managed in the module.
    $sql = <<<SQL
        UPDATE `resource_template_property`
        SET
            `resource_template_property`.`data_type` = REPLACE(REPLACE(`resource_template_property`.`data_type`,
                "geometry:geometry", "geometry"),
                "geometry:geography", "geography")
        WHERE `resource_template_property`.`data_type` LIKE "%geometry%"
        ;
        UPDATE `resource_template_property_data`
        SET
            `resource_template_property_data`.`data` = REPLACE(REPLACE(`resource_template_property_data`.`data`,
                "geometry:geometry", "geometry"),
                "geometry:geography", "geography")
        WHERE `resource_template_property_data`.`data` LIKE "%geometry%"
        ;
        UPDATE `resource_template_data`
        SET
            `resource_template_data`.`data` = REPLACE(REPLACE(`resource_template_data`.`data`,
                "geometry:geometry", "geometry"),
                "geometry:geography", "geography")
        WHERE `resource_template_data`.`data` LIKE "%geometry%"
        ;
        SQL;
    foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $sql) {
        $connection->executeStatement($sql);
    }

    $message = new PsrMessage(
        'Value annotations can now have a resource class and an alternative label or comment.' // @translate
    );
    $messenger->addSuccess($message);

    $hasEasyAdmin = $this->isModuleActive('EasyAdmin');
    $message = new PsrMessage(
        'A job is added in tasks of the module {link}Easy Admin{link_end} to fill the annotation templates and classes when needed.', // @translate
        $linkParams(($hasEasyAdmin ? $url('admin/default', ['controller' => 'easy-admin', 'action' => 'check-and-fix'], ['fragment' => 'resource_values']) : '')
            ?: 'https://omeka.org/s/modules/EasyAdmin')
    );
    $message->setEscapeHtml(false);
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.4.27', '<')) {
    // $this->updateItemSetsQueries();
    $queries = $settings->get('advancedresourcetemplate_item_set_queries') ?: [];
    if ($queries) {
        // Use connection because the current user may not have access to all
        // item sets. Check all item sets one time.
        $itemSetIds = $connection
            ->executeQuery(
                'SELECT `id`, `id` FROM `item_set` WHERE `id` IN (:ids)',
                ['ids' => array_keys($queries)],
                ['ids' => \Doctrine\DBAL\Connection::PARAM_INT_ARRAY]
            )
            ->fetchAllKeyValue();
        $queries = array_intersect_key($queries, $itemSetIds);
        $settings->set('advancedresourcetemplate_item_set_queries', $queries);
    }
}

if (version_compare((string) $oldVersion, '3.4.29', '<')) {
    $message = new PsrMessage(
        'The feature to display the property select with all alternative labels of templates was moved to a new module {link}Alternative Label Select{link_end}. You should install it if you need it.', // @translate
        [
            'link' => '<a href="https://gitlab.com/Daniel-KM/Omeka-S-module-AlternativeLabelSelect" _target="blank" rel="noopener">',
            'link_end' => '</a>',
        ]
    );
    $message->setEscapeHtml(false);
    $messenger->addWarning($message);
}

if (version_compare((string) $oldVersion, '3.4.31', '<')) {
    $settings->set('advancedresourcetemplate_properties_as_search_blacklist',
        $localConfig['advancedresourcetemplate']['settings']['advancedresourcetemplate_properties_as_search_blacklist']);
    $settings->delete('advancedresourcetemplate_properties_as_search');

    $message = new PsrMessage(
        'A new option allows to display property values as search links, or to add a search icon to values, compatible with module {link}Advanced search{link_end}.', // @translate
        [
            'link' => '<a href="https://gitlab.com/Daniel-KM/Omeka-S-module-AdvancedSearch" _target="blank" rel="noopener">',
            'link_end' => '</a>',
        ]
    );
    $message->setEscapeHtml(false);
    $messenger->addWarning($message);
}

if (version_compare((string) $oldVersion, '3.4.32', '<')) {
    $blockMetadataFields = $localConfig['advancedresourcetemplate']['site_settings']['advancedresourcetemplate_block_metadata_fields'] ?? [];
    $blockMetadataComponents = $localConfig['advancedresourcetemplate']['site_settings']['advancedresourcetemplate_block_metadata_components'] ?? [];
    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        $siteSettings->set('advancedresourcetemplate_block_metadata_fields', $blockMetadataFields);
        $siteSettings->set('advancedresourcetemplate_block_metadata_components', $blockMetadataComponents);
    }

    $message = new PsrMessage(
        'A new resource block was added to display selected metadata, for example for a short record.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.4.37', '<')) {
    $message = new PsrMessage(
        'A new check can be done on the number of attached medias.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.4.38', '<')) {
    $message = new PsrMessage(
        'The feature to create dynamic item sets was moved to a new module {link}Dynamic Item Sets{link_end}. You should install it if you need it.', // @translate
        [
            'link' => '<a href="https://gitlab.com/Daniel-KM/Omeka-S-module-DynamicItemSets" _target="blank" rel="noopener">',
            'link_end' => '</a>',
        ]
    );
    $message->setEscapeHtml(false);
    $messenger->addWarning($message);

    $itemSetQueries = $settings->get('advancedresourcetemplate_item_set_queries', []);
    if ($itemSetQueries) {
        // For compatibility with new name in module Dynamic Item Sets.
        if ($settings->get('dynamicitemsets_item_sets_queries_dynamic') === null) {
            $settings->set('dynamicitemsets_item_sets_queries_dynamic', $itemSetQueries);
        }
        if ($settings->get('dynamicitemsets_item_set_queries') === null) {
            $settings->set('dynamicitemsets_item_set_queries', $itemSetQueries);
        }
        $list = [];
        $baseUrlItemSet = rtrim($url('admin/id', ['controller' => 'item-set', 'id' => '00']), '0');
        foreach (array_keys($itemSetQueries) as $itemSetId) {
            $list[] = $baseUrlItemSet === ''
                ? sprintf('#%d', $itemSetId)
                : sprintf('#<a href="%s">%d</a>', htmlspecialchars($baseUrlItemSet . $itemSetId), $itemSetId);
        }
        $message = new PsrMessage(
            'Currently, the feature is used by {count} item sets: {item_sets}. Upgrade is automatic.', // @translate
            [
                'count' => count($itemSetQueries),
                'item_sets' => implode(', ', $list),
            ]
        );
        $message->setEscapeHtml(false);
        $messenger->addWarning($message);
    } else {
        $message = new PsrMessage(
            'Currently, the feature is not used by any item set.' // @translate
        );
        $messenger->addWarning($message);
    }
}

if (version_compare((string) $oldVersion, '3.4.39', '<')) {
    $message = new PsrMessage(
        'It is now possible to set item sets via the template.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.4.40', '<')) {
    $message = new PsrMessage(
        'It is now possible to display fake values in record, like "Unknown author".' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'It is now possible to store the date when the the resource is issued for the first time.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.4.47', '<')) {
    $siteIds = $api->search('sites', [], ['returnScalar' => 'id'])->getContent();
    foreach ($siteIds as $siteId) {
        $siteSettings->setTargetId($siteId);
        $siteSettings->set('advancedresourcetemplate_skip_private_values', '');
    }

    $message = new PsrMessage(
        'A new site setting allows to hide private values in public interface even for admin users.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'A new template setting allows to set fallbacks properties for title.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare((string) $oldVersion, '3.4.50', '<')) {
    // Migration: Autofiller feature now requires module Mapper.
    // Check if there are custom autofillers (different from default).
    $autofillers = $settings->get('advancedresourcetemplate_autofillers', []);
    $defaultAutofillerKeys = ['idref:person', 'geonames'];
    $hasCustomAutofillers = false;

    if (!empty($autofillers)) {
        foreach (array_keys($autofillers) as $key) {
            if (!in_array($key, $defaultAutofillerKeys, true)) {
                $hasCustomAutofillers = true;
                break;
            }
        }
    }

    // Check if autofillers are used in any template.
    $templatesUsingAutofillers = [];
    $qb = $connection->createQueryBuilder();
    $qb
        ->select('resource_template_data.resource_template_id', 'resource_template_data.data')
        ->from('resource_template_data', 'resource_template_data')
        ->where('resource_template_data.data LIKE \'%"autofillers"%\'')
    ;
    $templateDatas = $connection->executeQuery($qb->getSQL())->fetchAllKeyValue();
    foreach ($templateDatas as $templateId => $templateData) {
        $data = json_decode($templateData, true);
        if (!empty($data['autofillers'])) {
            $templatesUsingAutofillers[$templateId] = $data['autofillers'];
        }
    }

    // Mapper must be active for next.
    $mapperIsActive = $this->isModuleActive('Mapper')
        && $services->get('Omeka\ApiAdapterManager')->has('mappers');

    // If custom autofillers or templates use autofillers, require Mapper.
    if (($hasCustomAutofillers || !empty($templatesUsingAutofillers)) && !$mapperIsActive) {
        $message = new PsrMessage(
            'The autofiller feature has been moved to module {link}Mapper{link_end}. Please install and activate it before upgrading, then run the upgrade again.', // @translate
            [
                'link' => '<a href="https://gitlab.com/Daniel-KM/Omeka-S-module-Mapper" target="_blank" rel="noopener">',
                'link_end' => '</a>',
            ]
        );
        $message->setEscapeHtml(false);
        $messenger->addError($message);
        throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $translate('Missing requirement. Unable to upgrade.')); // @translate
    }

    // Inform about migration.
    $message = new PsrMessage(
        'The autofiller feature has been moved to module {link}Mapper{link_end}. Default autofillers (IdRef, Geonames) are available there.', // @translate
        [
            'link' => '<a href="https://gitlab.com/Daniel-KM/Omeka-S-module-Mapper" target="_blank" rel="noopener">',
            'link_end' => '</a>',
        ]
    );
    $message->setEscapeHtml(false);
    $messenger->addWarning($message);

    // If Mapper is active and there are custom autofillers, migrate them.
    if ($mapperIsActive && $hasCustomAutofillers) {
        $migratedCount = 0;
        foreach ($autofillers as $key => $autofiller) {
            if (in_array($key, $defaultAutofillerKeys, true)) {
                continue;
            }
            // Create a mapper entity for each custom autofiller.
            // Convert ART format to Mapper INI format.
            $label = $autofiller['label'] ?? $key;
            $mapping = $autofiller['mapping'] ?? '';
            if (empty($mapping)) {
                continue;
            }

            // Build Mapper INI format.
            $mapperIni = "[info]\n";
            $mapperIni .= 'label = "' . addslashes($label) . "\"\n";
            $mapperIni .= "querier = " . ($autofiller['service'] ?? 'xpath') . "\n\n";
            $mapperIni .= "[maps]\n";
            // Convert ART mapping array to Mapper INI lines.
            foreach ($mapping as $map) {
                $to = $map['to'] ?? [];
                $line = $map['from'] ?? '';
                $line .= ' = ';
                if (!empty($to['field'])) {
                    $line .= $to['field'];
                }
                if (!empty($to['type'])) {
                    $line .= ' ^^' . $to['type'];
                }
                if (!empty($to['@language'])) {
                    $line .= ' @' . $to['@language'];
                }
                if (isset($to['is_public'])) {
                    $line .= ' §' . ($to['is_public'] ? 'public' : 'private');
                }
                if (!empty($to['pattern'])) {
                    $line .= ' ~ ' . $to['pattern'];
                }
                $mapperIni .= trim($line) . "\n";
            }

            try {
                $api->create('mappers', [
                    'o:label' => 'ART: ' . $label,
                    'o:mapping' => $mapperIni,
                ]);
                $migratedCount++;
            } catch (\Throwable $e) {
                $logger->warn(
                    'Could not migrate autofiller "{label}": {error}', // @translate
                    ['label' => $label, 'error' => $e->getMessage()]
                );
            }
        }

        if ($migratedCount > 0) {
            $message = new PsrMessage(
                '{count} custom autofillers have been migrated to module Mapper. Check them in {link}Mapper admin{link_end}.', // @translate
                ['count' => $migratedCount] + $linkParams($url('admin/mapper'))
            );
            $message->setEscapeHtml(false);
            $messenger->addSuccess($message);
        }
    }

    // Update templates that use autofillers to reference Mapper mappings.
    if (!empty($templatesUsingAutofillers) && $mapperIsActive) {
        $message = new PsrMessage(
            '{count} templates use autofillers. You may need to update their configuration to reference Mapper mappings.', // @translate
            ['count' => count($templatesUsingAutofillers)]
        );
        $messenger->addWarning($message);
    }

    // Clean up old autofiller settings.
    $settings->delete('advancedresourcetemplate_autofillers');

    // Migration: automatic_values in templates now use Mapper format.
    // Check if any templates have automatic_values set.
    $qb = $connection->createQueryBuilder();
    $qb
        ->select(
            'resource_template_data.id',
            'resource_template_data.resource_template_id',
            'resource_template_data.data',
            'resource_template.label AS template_label'
        )
        ->from('resource_template_data', 'resource_template_data')
        ->innerJoin('resource_template_data', 'resource_template', 'resource_template', 'resource_template.id = resource_template_data.resource_template_id')
        ->where('resource_template_data.data LIKE \'%"automatic_values"%\'')
    ;
    $templatesWithAutomaticValues = $connection->executeQuery($qb->getSQL())->fetchAllAssociative();

    $affectedTemplates = [];
    foreach ($templatesWithAutomaticValues as $row) {
        $data = json_decode($row['data'], true);
        if (!empty($data['automatic_values']) && trim($data['automatic_values'])) {
            $affectedTemplates[] = [
                'id' => $row['resource_template_id'],
                'label' => $row['template_label'],
                'automatic_values' => $data['automatic_values'],
            ];
        }
    }

    if (!empty($affectedTemplates) && !$mapperIsActive) {
        // List affected templates in the error message.
        $templateList = array_map(function ($t) {
            return sprintf('"%s" (#%d)', $t['label'], $t['id']);
        }, $affectedTemplates);

        $message = new PsrMessage(
            'The automatic values feature now requires module {link}Mapper{link_end}. The following templates use automatic values and need migration: {templates}. Please install and activate Mapper before upgrading.', // @translate
            [
                'link' => '<a href="https://gitlab.com/Daniel-KM/Omeka-S-module-Mapper" target="_blank" rel="noopener">',
                'link_end' => '</a>',
                'templates' => implode(', ', $templateList),
            ]
        );
        $message->setEscapeHtml(false);
        $messenger->addError($message);
        throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $translate('Missing requirement. Unable to upgrade.')); // @translate
    }

    // If Mapper is active and there are templates with automatic_values, migrate them.
    if ($mapperIsActive && !empty($affectedTemplates)) {
        $migratedTemplates = [];

        foreach ($affectedTemplates as $template) {
            $artFormat = $template['automatic_values'];

            // Convert ART format to Mapper INI format.
            // ART format: field = source ^^type @lang ~ pattern
            // Mapper format: source = field ^^type @lang ~ pattern
            $mapperFormat = "[info]\nquerier = jsdot\n\n[maps]\n";

            $lines = array_filter(array_map('trim', explode("\n", str_replace(["\r\n", "\r"], "\n", $artFormat))));
            foreach ($lines as $line) {
                // Skip comments and section headers.
                if (empty($line) || mb_substr($line, 0, 1) === '#' || mb_substr($line, 0, 1) === ';') {
                    $mapperFormat .= $line . "\n";
                    continue;
                }

                // Parse ART line: field = source ^^type @lang ~ pattern
                // The source is before the first space/^/@/~ after =
                $equalsPos = mb_strpos($line, '=');
                if ($equalsPos === false) {
                    $mapperFormat .= "; Invalid: " . $line . "\n";
                    continue;
                }

                $field = trim(mb_substr($line, 0, $equalsPos));
                $rest = trim(mb_substr($line, $equalsPos + 1));

                // Extract source (first token before modifiers)
                // Source can be ~, a path, or empty for default values.
                $source = '';
                $modifiers = '';

                // Find where modifiers start (^^, @, ~)
                $modStart = mb_strlen($rest);
                foreach ([' ^^', ' @', ' ~', '^^', '@'] as $mod) {
                    $pos = mb_strpos($rest, $mod);
                    if ($pos !== false && $pos < $modStart) {
                        $modStart = $pos;
                    }
                }

                if ($modStart > 0) {
                    $source = trim(mb_substr($rest, 0, $modStart));
                    $modifiers = trim(mb_substr($rest, $modStart));
                } else {
                    $source = $rest;
                }

                // Build Mapper format line: source = field modifiers
                if ($source === '') {
                    $source = '~';
                }
                $mapperFormat .= $source . ' = ' . $field . ($modifiers ? ' ' . $modifiers : '') . "\n";
            }

            // Update the template data with the new format.
            $templateId = (int) $template['id'];
            $sql = "SELECT data FROM resource_template_data WHERE resource_template_id = $templateId";
            $currentData = json_decode($connection->executeQuery($sql)->fetchOne(), true);
            $currentData['automatic_values'] = $mapperFormat;

            $sql = 'UPDATE resource_template_data SET data = :data WHERE resource_template_id = :id';
            $connection->executeStatement($sql, [
                'data' => json_encode($currentData),
                'id' => $template['id'],
            ]);

            $migratedTemplates[] = sprintf('"%s" (#%d)', $template['label'], $template['id']);
        }

        if (!empty($migratedTemplates)) {
            $message = new PsrMessage(
                'Automatic values format migrated to Mapper format for {count} templates: {templates}.', // @translate
                [
                    'count' => count($migratedTemplates),
                    'templates' => implode(', ', $migratedTemplates),
                ]
            );
            $messenger->addSuccess($message);
        }
    }
}

if (version_compare((string) $oldVersion, '3.4.54', '<')) {
    $message = new PsrMessage(
        'For accessibility, the heading level of metadata groups in the resource view changed from h4 to h3. Check your theme if needed.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare((string) $oldVersion, '3.4.55', '<')) {
    // The property setting "display_value" was renamed "placeholder_value".
    $sql = <<<'SQL'
        UPDATE `resource_template_property_data`
        SET `data` = REPLACE(`data`, '"display_value":', '"placeholder_value":')
        WHERE `data` LIKE '%"display_value":%'
        SQL;
    $count = $connection->executeStatement($sql);
}

if (version_compare((string) $oldVersion, '3.4.57', '<')) {
    $message = new PsrMessage(
        'The autofillers are available again in the resource templates. They require the module Mapper.' // @translate
    );
    $messenger->addSuccess($message);

    // The custom autofillers were converted into mappings "ART: xxx" of module
    // Mapper in version 3.4.50, but the link between the key and the mapping
    // was removed, so the templates should reference them.
    $templateDatas = $connection->executeQuery(
        'SELECT `resource_template_id`, `data` FROM `resource_template_data` WHERE `data` LIKE \'%"autofillers"%\''
    )->fetchAllKeyValue();
    $templateIds = [];
    foreach ($templateDatas as $templateId => $templateData) {
        $data = json_decode($templateData, true);
        foreach ((array) ($data['autofillers'] ?? []) as $line) {
            $service = strtok(trim((string) $line), ':# =');
            if (strpos((string) $line, '=') === false
                && (strpos((string) $line, '#') !== false || !in_array($service, ['geonames', 'idref'], true))
            ) {
                $templateIds[] = $templateId;
                break;
            }
        }
    }
    if ($templateIds) {
        $message = new PsrMessage(
            'Some resource templates use custom autofillers without mapping: append to them the reference of the mapping "ART: xxx" of module Mapper created in version 3.4.50, for example "generic:json #xxx = mapping:5": {template_ids}.', // @translate
            ['template_ids' => implode(', ', $templateIds)]
        );
        $messenger->addWarning($message);
    }
}

if (version_compare((string) $oldVersion, '3.4.58', '<')) {
    // Count the custom autofillers: the generic ones, the variants and the ones
    // with a mapping of module Mapper.
    $templateDatas = $connection->executeQuery(
        'SELECT `resource_template_id`, `data` FROM `resource_template_data` WHERE `data` LIKE \'%"autofillers"%\''
    )->fetchAllKeyValue();
    $customAutofillers = 0;
    $templateIds = [];
    foreach ($templateDatas as $templateId => $templateData) {
        $data = json_decode($templateData, true);
        foreach ((array) ($data['autofillers'] ?? []) as $line) {
            $line = trim((string) $line);
            $service = strtok($line, ':# =');
            if (strpos($line, '=') !== false
                || strpos($line, '#') !== false
                || !in_array($service, ['geonames', 'idref'], true)
            ) {
                ++$customAutofillers;
                $templateIds[$templateId] = $templateId;
            }
        }
    }
    $mapperTable = (bool) $connection->executeQuery('SHOW TABLES LIKE "mapper"')->fetchOne();
    $artMappers = $mapperTable
        ? (int) $connection->fetchOne('SELECT COUNT(`id`) FROM `mapper` WHERE `label` LIKE "ART: %"')
        : 0;
    if ($customAutofillers || $artMappers) {
        $message = new PsrMessage(
            'Custom autofillers: {count} in {count_templates} resource templates ({template_ids}), and {count_mappers} mappings "ART: xxx" of module Mapper created in version 3.4.50.', // @translate
            [
                'count' => $customAutofillers,
                'count_templates' => count($templateIds),
                'template_ids' => implode(', ', $templateIds) ?: '-',
                'count_mappers' => $artMappers,
            ]
        );
        $messenger->addNotice($message);
        $logger->notice($message->getMessage(), $message->getContext());
    }

    // The module Mapper 3.4.1 to 3.4.9 reused the first mapping registered with
    // the same name, so the automatic values computed since version 3.4.50 may
    // be missing. They are not added automatically, because a value may have
    // been removed on purpose.
    if ($oldVersion && version_compare((string) $oldVersion, '3.4.50', '>=')) {
        $propertyTemplateIds = $connection->executeQuery(<<<'SQL'
            SELECT `resource_template_id`
            FROM `resource_template_property_data`
            WHERE `data` REGEXP '"automatic_value": ?"[^"]*[{]'
            GROUP BY `resource_template_id`
            HAVING COUNT(*) >= 2
            SQL)->fetchFirstColumn();
        $templateTemplateIds = $connection->executeQuery(<<<'SQL'
            SELECT `resource_template_id`
            FROM `resource_template_data`
            WHERE `data` REGEXP '"automatic_values": ?"[^"]'
            SQL)->fetchFirstColumn();
        $affectedTemplateIds = array_values(array_unique(array_map('intval', array_merge($propertyTemplateIds, $templateTemplateIds))));
        sort($affectedTemplateIds);

        if ($affectedTemplateIds) {
            $message = $this->checkModuleActiveVersion('Mapper', '3.4.10')
                ? new PsrMessage(
                    'The automatic values of the resource templates {template_ids} may be missing for the resources modified since version 3.4.50, because of a bug of module Mapper before version 3.4.10. Check them, then use "Audit and fix resources" on the page of each template with the option "Recalculate automatic values".', // @translate
                    ['template_ids' => implode(', ', $affectedTemplateIds)]
                )
                : new PsrMessage(
                    'The automatic values of the resource templates {template_ids} may be missing for the resources modified since version 3.4.50, because of a bug of module Mapper before version 3.4.10. Upgrade it, check them, then use "Audit and fix resources" on the page of each template with the option "Recalculate automatic values".', // @translate
                    ['template_ids' => implode(', ', $affectedTemplateIds)]
                );
            $messenger->addWarning($message);
            $logger->warn($message->getMessage(), $message->getContext());
        }

        // A resource saved in the same process than a resource of another
        // template may have received its automatic values, that cannot be
        // removed automatically.
        if (count($templateTemplateIds) > 1) {
            $message = new PsrMessage(
                'The resource templates {template_ids} have automatic values: the resources saved in a batch with resources of another template since version 3.4.50 may have received the automatic values of the other template. Check them and remove the wrong values manually.', // @translate
                ['template_ids' => implode(', ', array_map('intval', $templateTemplateIds))]
            );
            $messenger->addWarning($message);
            $logger->warn($message->getMessage(), $message->getContext());
        }
    }
}
