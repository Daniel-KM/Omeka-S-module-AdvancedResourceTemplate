Advanced Resource Template (module for Omeka S)
===============================================

> __New versions of this module and support for Omeka S version 3.0 and above
> are available on [GitLab], which seems to respect users and privacy better
> than the previous repository.__

Voir le [Lisez-moi] en français.

[Advanced Resource Template] is a module for [Omeka S] that adds new settings to
the resource templates in order to simplify and to improve the edition of
resources. If you do not see images, go to the [original repository]:

- Specify templates to be used for each resource (items, media, item sets,
  [digital objects]) and value annotations:

  ![Specify if a template can be use for a resource](data/images/template_by_resource_and_value_annotation.png)

- Specify a template for a value annotation globally:

  ![Specify the template to use by value annotation](data/images/value_annotation_template.png)

- Specify a template for a value annotation by property:

  ![Specify the template to use by value annotation by property](data/images/value_annotation_template_by_property.png)

- Require a resource class from a limited list of resource classes:

  ![Require a resource class from a limited list of resource classes](data/images/required_limited_class.png)

- Limit template to a closed list of properties:

  ![Limit template to defined properties](data/images/closed_template.png)

- Input control via a pattern:

  Force a literal value to follow a regex pattern, for example for identifiers.

  ![Input control via regex](data/images/input_control_regex.png)

- Minimum/maximum length of a literal value

- Minimum/maximum number of values:

  It allows to force to have only one value when needed, for example a main
  category or a publication date, or to limit the values to a specific number.

- Default value:

  This option simplifies creation of resources manually.

- Automatic value (on save):

  This option allows to add a value to the resource. It can be a raw string or a
  value created with placeholders and other values. By construction, this value
  cannot be removed. See below for more details.

  This value can be a simple string (to store a literal), or a json, formatted
  as the omeka api, to pass a value with a specific type (see below for more
  details):

  ```json
  {
    "type": "resource:item",
    "value_resource_id": 1
  }
  ```

  The value can be a string formatted with the inline format, for example
  `1 ^^resource:item`.

  The value can be related to another property, for example:

  ```
  {dcterms:creator.0.@value} [{dcterms:identifier.0.@value}]
  ```

- Automatic value issued

  This option allows to add the first time the resource is made public and to
  store this date in a property, generally dcterms:issued.

- Display fake value:

  This option allows to display a fake value in a record when there is no value
  in a property. For example, for a resource "Photography", you may want to
  display "[Unknown photographer]" when the creator in undefined. This value is
  not stored in the resource and is not available in the api.

- Locked values:

  This option is useful for identifiers. Note that an automatic value is always
  a locked value, so this option is designed for other values. A locked value
  can still be updated by the api.

- Explode a value with a separator:

  This option allows to let the user filling multiple values in one field, then
  the values are exploded on save. For example, the property "dcterms:subject"
  can use the ";" as separator, so when the user fills "alpha; beta", it will be
  exploded into two values "alpha" and "beta".

- Filter linked resources with a query:

  For properties filled with an internal resource, the right sidebar searches in
  all resources by default. The option allows to limit them with a query to find
  them quickly. The query is the arguments of an standard advanced search request.

  ![Filter to select of linked ressources](data/images/filter_linked_resources.png)

- Auto-completion with existing values:

  ![Example of autocompletion](data/images/autocompletion.png)

- Other parameters:

  An option is added to add new parameters to the property. It does nothing by
  default, but can be used to pass informations about template properties to
  complex themes. There is no format for the parameters for now, since they
  should be managed by the theme or a specific module. It is recommended to use
  keys values pairs separated by "=" or json.

- Multiple fields with the same property:

  This option allows to have multiple times the same property with different
  settings. For example, you may want to have a free subject and a subject from
  two thesaurus. They can be set as different data types of the same property,
  but as multple template properties too, so each one has its own label and
  settings (size, number, etc.), as for spatial cover ("couverture spatiale") in
  the example below.

  **Warning**: for compatibility with core and modules and because they are
  variants of the same property, the template properties are kept gathered
  according to the original term in the resource template. So, in the example
  below, it is not possible to include another template property between the two
  spatial covers.

  ![Example of multiple subjects with different settings](data/images/duplicate_properties.png)

- Group properties under a label:

  When values and properties are numerous, the module allows to group them under
  a label. For example, you can group the Dublin Core properties like that:

```
  # Descriptive metadata
  dcterms:title
  dcterms:description
  dcterms:type
  dcterms:source
  dcterms:relation

  # Indexing metadata
  dcterms:coverage
  dcterms:subject

  # Intellectual property metadata
  dcterms:creator
  dcterms:contributor
  dcterms:publisher
  dcterms:rights

  # Instantiation metadata
  dcterms:date
  dcterms:format
  dcterms:identifier
  dcterms:language
```

  Here, the record is divided under four group labels.
  When some properties have multiple fields, you can group them more precisely
  appending the property label after a `/`, for example : `dcterms:subject/Sujets Rameau`
  and `dcterms:subject/Sujets libres`.

  Since version 3.4.54, the group labels are displayed as `h3` headings in the
  page resource/show (previously `h4`); theme css may need to be adapted.

  ![Example of display of grouped properties](data/images/groups_properties.png)

- Display of links on values of properties

  ![Example of display of property values with search link and direct link](data/images/property_values_links.png)

  In the record, the value of the properties can be displayed as a search link,
  that is useful in particular to bounce on the subjects. The links to the
  linked resource or to the external uri can be added too. The properties can be
  selected via a whitelist and a blacklist.

  The link to an external uri can display the icon and the name of its source
  (option "Use the icon and the name of the source"). A background job, run from
  the config of the module, fetches the favicon of each domain of the uri
  values and stores it in the directory "files/favicons", so the visitors never
  request the external sites. The name and the icon of a source can be set in
  the config of the module, for example `sudoc.fr = Sudoc` or
  `primo.exlibrisgroup.com = Primo | primo.png`, where the icon is a file of the
  directory "files/favicons" or an url.

- Define resource and media cards:

  Each template property can be flagged to appear in a compact card (resource or
  media card) used by themes. A card role can be set (heading, body, meta or
  footer), as well as the display of the first value only, a separator between
  values and a maximum number of values. The settings are stored on the template
  property and read by the theme to build the card, so no value is duplicated in
  the resource. See below for more details.

- Language selection and default by template and by property, or no language:

  ![Example of language by template and property](data/images/advanced_language_settings.png)

- Order of linked resources (subject values)

  Warning: The fix [Omeka/Omeka-S#2054] is required for Omeka S v4.0.

  By default, linked resources are ordered by title. This option allows to order
  them with another property or multiple other properties. For example, the
  interventions of a manifestation published in a journal can be ordered by
  `bibo:volume` and `bibo:issue`. So, if each intervention references the
  manifestation via `dcterms:isPartOf`, the parameter of the template
  Manifestation can be:

```
  # dcterms:isPartOf
  bibo:volume asc
  bibo:issue asc
```

  The default order can be set with `#` without property, but the use cases
  are probably very rare.

- Minimum number of media

  It is possible to require a minimum number of media for an item. The option
  can be set by media template (use 0 for other templates). Here, a media
  with a template named "File" and another media are required:

```
  File = 1
  0 = 1
```

- Module Custom Vocab: Open authority list to allow user to add a new term when
  none can be used for a value.

  ![Example of open custom vocab](data/images/custom_vocab_open.png)

- Module Value Suggest: keep original label

- Module Value Suggest: require uri

- Creation of a new linked resource during edition of a resource:

  This is useful to create a new author of a resource when authors are managed
  as resources. An option allows to allow it or to forbid it for each property.
  After creation, the new resource is automatically linked to the resource being
  edited.

  ![Creation of a new resource via a pop-up](data/images/new_resource_during_edition.png)

- Selection of default data types:

  ![Selection of default data types](data/images/default_datatypes.png)

- Autofill multiple fields with external data ([IdRef], and [Geonames] and generic
  json or xml services):

  See below.

- Import and export of templates as spreadsheet (csv/tsv):

  ![Export of templates as csv/tsv](data/images/export_spreadsheet.png)

- Dynamic Item Sets: Automatic attachment of items to item sets

  The feature allowing to create dynamic item sets was moved to a new module
  [Dynamic Item Sets] since version 3.4.38.

  When a query is set in the tab Advanced of the item set form, all existing and
  new items will be automatically attached to this item set, according to the
  request.

  Attention : items that are manually attached to the item set will be
  automatically detached if they are not in the results of the request.

  ![Automatic attachment of items to item sets](data/images/auto-attach_items_to_item_sets.png)

- Resource block with selected properties

  This block allows to manage a short record in the page resource/show, for
  example when a theme displays a tab with "Record" and "Advanced metadata".

  The option is set in site settings. Each line is the term and the optional
  alternatif label, separated with a "=". To group properties, a class and an
  optional label may be added with "# div-class = Title". Example:

```
  # values-type
  dcterms:type

  # values-creator
  dcterms:creator

  # values-date
  dcterms:date
  dcterms:created
  dcterms:issued

  # values-subject
  dcterms:subject

  # values-rights = Terms of use
  dcterms:rights
  dcterms:license
```

- Tabbed resource template edit form:

  The edit form of the resource template is split into two navigable sections,
  "Properties" and "Template settings".

- Support of resource forms with many fields:

  Resources with hundreds of properties and values may exceed the server limit
  `max_input_vars` (1000 by default) and lose data silently on save. The module
  serializes the form as a single json input, so the resource is saved entirely
  whatever the number of fields and the server configuration.


Installation
------------

See general end user documentation for [installing a module].

This module requires the module [Common], that should be installed first.

The module uses an external library, so use the release zip to install it, or
use and init the source.

* From the zip

Download the last release [AdvancedResourceTemplate.zip] from the list of releases
(the master does not contain the dependency), and uncompress it in the `modules` directory.

* From the source and for development

If the module was installed from the source, rename the name of the folder of
the module to `AdvancedResourceTemplate`, go to the root module, and run:

```sh
composer install --no-dev
```

* For test

The module includes a comprehensive test suite with unit and functional tests.
Run them from the root of Omeka:

```sh
vendor/bin/phpunit -c modules/AdvancedResourceTemplate/phpunit.xml --testdox
```


Usage
-----

Simply update your resource templates with the new options and use them in the
resource forms.

Here are some details for some features.

### Default value

By default, simply set the string to use a default value. For a resource, this
is the resource id and for uri this is the uri.

For a uri with a label, just separate the uri and the label with a space:

```
https://example.com/my-id Label of the value
```

For other data types that may be more complex, the default value can be set as a
json with all hidden sub-data that are in the Omeka resource form.

For a uri with a label and a language (for value suggest):

```json
{
    "@id": "https://example.com/my-id",
    "o:label": "Label of the value",
    "@value": "Value of the value (let empty)",
    "@language": "eng"
}
```

For a linked resource, that is useful only for a better display:

```json
{
    "display_title": "Title of my object",
    "value_resource_id": "1",
    "value_resource_name": "items",
    "url": "/admin/item/1",
}
```

### Automatic value

This option can be set at template level or template property level. The aim is
the same, but when created, the property level displays the input in the form.

#### Property level

The value specified in the field will be appended to the resource.

The value may be a simple string or a json representation of a value (like in
the api). The type of the value should be the one specified in the data types of
the template property. A check is done for validity, for example the id should
exists when the data type is a resource.

Some basic placeholders can be used with json dot notation and basic twig-like
commands. The format is the same than the auto-filling (see below). A future
release will integrate the improvements made for the module [Bulk Import].

Two placeholder syntaxes are available:

- single brace `{path}`: a value extracted from the resource itself, with the
  json dot notation, for example `{dcterms:title.0.@value}` for the first title;
- double brace `{{ value }}`: the twig-like variables and filters.

Examples of strings for the property level field:

| String                                                      | Result                                   |
|-------------------------------------------------------------|------------------------------------------|
| `Document`                                                  | the literal `Document`                   |
| `https://example.org/entity/{o:id}`                         | the resource id, resolved after creation |
| `archive-{o:created}`                                       | the creation date ([ISO 8601] datetime)  |
| `updated-{o:modified}`                                      | the last modification date (ISO 8601)    |
| `{dcterms:title.0.@value}`                                  | a copy of the first title                |
| `item-{dcterms:title.0.@value}`                             | the title prefixed with `item-`          |
| `{dcterms:creator.0.@value} [{dcterms:identifier.0.@value}]`| creator and identifier combined          |
| `1 ^^resource:item`                                         | a link to the item #1 (inline format)    |
| `{"type":"resource:item","value_resource_id":1}`            | a link to the item #1 (json format)      |

The placeholders `{o:id}`, `{o:created}` and `{o:modified}` are available
natively. Patterns reading other metadata require the module [Mapper].

#### Template level

Unlike property level, multiple values can be set, one by line.

For templates, the property should be specified too, and eventually other data
(language, visibility).

For example, to define the template and an automatic identifier for a media when
saving an item:

```
~ = o:resource_template = 1
~ = dcterms:identifier ^^literal {o:item.dcterms:creator.0.@value}_{o:item.o:template.o:label}_{{ index() }}
```

### Cards

To build a compact card for a resource or a media, flag the wanted template
properties with the option "Display in resource card" and set their options:

- Card role: the place of the value in the card (`heading`, `body`, `meta` or
  `footer`); the default is `body`.
- Card: first value only: keep only the first value of the property.
- Card: value separator: the string used to join the values (default `, `).
- Card: max values: the maximum number of values to display (`0` for no limit).

These settings are only stored on the template property: the theme reads them to
render the card. So the rendering itself (markup, order of the roles, css) is
managed by the theme, not by the module.

### Autofilling

The autofilling requires the module [Mapper]. It adds a field in the resource
form to search a remote service and to fill multiple properties with the values
of the selected result.

The autofillers are set in the resource template, one by line, with a service,
an optional sub-service, an optional variant to use a service multiple times,
and an optional mapping of the module [Mapper]:

```
idref:person
idref:corporation
geonames = mapping:5
generic:json #Mall History = user:mall-history.ini
```

The integrated services are:
- `geonames`;
- `idref`, `idref:person`, `idref:corporation`, `idref:conference`,
  `idref:subject`, `idref:rameau`, `idref:fmesh`, `idref:geo`, `idref:family`,
  `idref:title`, `idref:authorTitle`, `idref:trademark`, `idref:ppn`,
  `idref:library`;
- `generic:json` and `generic:xml` for any other service.

The mapping may be a mapping of the module Mapper (`mapping:5`), a file of the
directory `files/mapping` (`user:xxx.ini`), or a file of a module (`module:xxx.ini`).
For security, only references are allowed, not the content of a mapping, since
the templates may be edited by authors and editors.
Without mapping, the default one of the service is used: see the directory
`data/autofillers` of the module. The label of the field is the label set in
the section `[info]` of the mapping.

Note: the custom autofillers defined in the main settings before version 3.4.50
were converted into mappings of the module Mapper, with a label starting with
"ART: ". Since the link between the key of the autofiller and its mapping was
removed, the resource templates that use them should be updated with the
reference of the mapping, for example `generic:json #my api = mapping:5`. Only
the integrated services without variant work without mapping.

#### Integrated services

For example, if the service returns an xml Marc like for [Colbert], the mapping
can be a list of XPath and properties with some arguments (here with the
specialized ontology [bio] to manage biographic metadata):

```
[info]
label = IdRef Person
querier = xpath

[maps]
/record/controlfield[@tag="003"] = bibo:uri ^^uri
/record/datafield[@tag="900"]/subfield[@code="a"] = dcterms:title
/record/datafield[@tag="200"]/subfield[@code="a"] = foaf:familyName
/record/datafield[@tag="200"]/subfield[@code="b"] = foaf:firstName
/record/datafield[@tag="200"]/subfield[@code="f"] = dcterms:date
/record/datafield[@tag="103"]/subfield[@code="a"] = bio:birth ^^numeric:timestamp ~ {{ value|dateIso }}
/record/datafield[@tag="103"]/subfield[@code="b"] = bio:death ^^numeric:timestamp ~ {{ value|dateIso }}
/record/datafield[@tag="340"]/subfield[@code="a"] = bio:olb @fra
/record/datafield[@tag="200"]/subfield[@code="c"] = bio:position @fra
```

For a json service, use the object notation. Arguments may be appended to the
query sent to the service with the param `query` of the section `[params]`:

```
[info]
label = Geonames
querier = jsdot

[params]
query = "username=demo"

[maps]
toponymName = dcterms:title
geonameId = dcterms:identifier ^^uri ~ http://www.geonames.org/{{ value }}
adminCodes1.ISO3166_2 = dcterms:identifier ~ ISO 3166-2: {{ value }}
countryName = dcterms:isPartOf
~ = dcterms:spatial ~ Coordinates: {lat}/{lng}
```

Note that [geonames] requires a user name (that should be the one of your
institution, but it can be "demo", "google", or "johnsmith"). Test it on
https://secure.geonames.org/searchJSON?username=demo. The module [Value Suggest]
uses "kdlinfo" now, so it is used if no other user name is defined.

See the documentation of the module [Mapper] for the format of the maps, in
particular the patterns (`~`) and the [Twig filters].

#### Other services

If you want to include a service that is not supported currently, you can choose
the autofiller `generic:json` or `generic:xml`. The params of the service are
set in the section `[params]` of the mapping:
- `url`: the full url of the service,
  Note that the protocol may need to be `http`, not `https` on some servers (the
  server where Omeka is installed), because the request is done by Omeka itself,
  not by the browser. So, to use the recommended `https`, you may have to [config the keys]
  `sslcapath` and `sslcafile` in the Omeka file `config/local.config.php`.
- `query`: the query with the placeholder `{query}`, if it is not in the url;
- `resources_root`: the path to the list of results, when it is not root, in
  order to loop them (a dot path for json, a XPath for xml);
- `label`: the path to the value to use as a label for each result. If missing,
  the first value will be used.

For exemple, you can query another Omeka S service (try with "archives"):

```
[info]
label = Omeka S demo Mall History
querier = jsdot

[params]
url = https://dev.omeka.org/omeka-s-sandbox/api/items?site_id=4
query = "fulltext_search={query}"
label = o:title

[maps]
dcterms:title.0.@value = dcterms:title
dcterms:date.0.@value = dcterms:date
o:id = dcterms:identifier ^^uri ~ https://dev.omeka.org/omeka-s-sandbox/s/mallhistory/item/{{ value }}
```

### Development

#### Skip validation

A main setting allows to skip validation of the resource with the template and
property metadata.

For individual skipping, the key `skipValidation` as true can be added to api
requests for create and api update.

#### Order of the displayed values

By default, the values displayed with `displayValues()` are ordered according to
the properties of the resource template. To keep the order of the resource, pass
the option `keep_values_order`:

```php
echo $resource->displayValues(['keep_values_order' => true]);
```

The order is kept too when the option `properties` is used, so a customized view
can display the properties in the order it needs:

```php
echo $resource->displayValues(['properties' => ['dcterms:date', 'dcterms:title']]);
```


TODO
----

- [x] Integrate template for value annotations.
- [x] Replace the mapper with AutomapFields or MetaMapper from module [Bulk Import].
- [x] Replace `{__value__}` and `{__label__}` by `{{ value }}` and `{{ label }}` (ready in module [Bulk Import]).
- [ ] Include all suggesters from module [Value Suggest].
- [ ] Limit autocompletion to selected resources.
- [ ] Fill autocompletion with resource, not value.
- [ ] Take care of language with max values.
- [x] Use twig for more complex format.
- [x] Create a generic mapper.
- [ ] Improve performance of the autofiller.
- [ ] Export/import all templates together as spreadsheet.
- [ ] Validate imported templates with the standard form?
- [x] Validate items with data (unique value, strict template, etc.).
- [ ] Finalize the review-import form with duplicated properties and custom vocabs.
- [ ] Update from file.
- [x] Use the event and remove the specific template for resource-values.
- [ ] Fix copy alternative labels when importing a template (for now should re-save template).
- [ ] Select default custom vocabs when importing a template from the same server.
- [ ] Group properties in resource form.
- [ ] Allow to group properties differently between sites?
- [ ] Create a form element for the autofiller or simple mapping.
- [ ] Move the autofiller into a new module?
- [ ] Simplify all structures and processes for the feature "multiple times the same property with different data types and options" via only some js in form?
- [ ] Add an option "recalculated" to automatic values, to replace the existing values of the property instead of appending only new values, for example to store a count with `{{ dcterms:relation|length }}` (see module Louvre, that stores the number of linked resources of a property). Recalculate too when a linked resource is deleted, and without updating the modification date.


Warning
-------

Use it at your own risk.

It’s always recommended to backup your files and your databases and to check
your archives regularly so you can roll back if needed.


Troubleshooting
---------------

See online issues on the [module issues] page on GitLab.


License
-------

This module is published under the [CeCILL v2.1] license, compatible with
[GNU/GPL] and approved by [FSF] and [OSI].

In consideration of access to the source code and the rights to copy, modify and
redistribute granted by the license, users are provided only with a limited
warranty and the software’s author, the holder of the economic rights, and the
successive licensors only have limited liability.

In this respect, the risks associated with loading, using, modifying and/or
developing or reproducing the software by the user are brought to the user’s
attention, given its Free Software status, which may make it complicated to use,
with the result that its use is reserved for developers and experienced
professionals having in-depth computer knowledge. Users are therefore encouraged
to load and test the suitability of the software as regards their requirements
in conditions enabling the security of their systems and/or data to be ensured
and, more generally, to use and operate it in the same conditions of security.
This Agreement may be freely reproduced and published, provided it is not
altered, and that no provisions are either added or removed herefrom.


Copyright
---------

* Copyright Daniel Berthereau, 2020-2026 (see [Daniel-KM] on GitLab)

These features were designed for the digital library [Manioc] of the
Université des Antilles and Université de la Guyane, previously managed with
[Greenstone]. Some other ones were built for the institutional repository of
student works [Dante] of the [Université de Toulouse Jean-Jaurès] and for the
digital library of the [Musée de Bretagne].


[Advanced Resource Template]: https://gitlab.com/Daniel-KM/Omeka-S-module-AdvancedResourceTemplate
[original repository]: https://gitlab.com/Daniel-KM/Omeka-S-module-AdvancedResourceTemplate
[Lisez-moi]: https://gitlab.com/Daniel-KM/Omeka-S-module-AdvancedResourceTemplate/-/blob/master/LISEZMOI.md
[Omeka S]: https://omeka.org/s
[Dynamic Item Sets]: https://gitlab.com/Daniel-KM/Omeka-S-module-DynamicItemSets
[installing a module]: https://omeka.org/s/docs/user-manual/modules/#installing-modules
[Common]: https://gitlab.com/Daniel-KM/Omeka-S-module-Common
[AdvancedResourceTemplate.zip]: https://gitlab.com/Daniel-KM/Omeka-S-module-AdvancedResourceTemplate/-/releases
[Omeka/Omeka-S#2054]: https://github.com/omeka/omeka-s/pull/2054
[IdRef]: https://www.idref.fr
[Geonames]: https://www.geonames.org
[Colbert]: https://www.idref.fr/027274527.xml
[geonames]: https://www.geonames.org/export/geonames-search.html
[Twig filters]: https://twig.symfony.com/doc/3.x
[ISO 8601]: https://www.iso.org/iso-8601-date-and-time-format.html
[Bulk Import]: https://gitlab.com/Daniel-KM/Omeka-S-module-BulkImport
[Mapper]: https://gitlab.com/Daniel-KM/Omeka-S-module-Mapper
[digital objects]: https://gitlab.com/Daniel-KM/Omeka-S-module-DigitalObject
[Value Suggest]: https://github.com/omeka-s-modules/ValueSuggest
[bio]: https://vocab.org/bio
[config the keys]: https://github.com/omeka/omeka-s/blob/develop/config/local.config.php.dist
[module issues]: https://gitlab.com/Daniel-KM/Omeka-S-module-AdvancedResourceTemplate/-/work_items
[CeCILL v2.1]: https://www.cecill.info/licences/Licence_CeCILL_V2.1-en.html
[GNU/GPL]: https://www.gnu.org/licenses/gpl-3.0.html
[FSF]: https://www.fsf.org
[OSI]: http://opensource.org
[Manioc]: http://www.manioc.org
[Greenstone]: http://www.greenstone.org
[Dante]: https://dante.univ-tlse2.fr
[Université de Toulouse Jean-Jaurès]: https://www.univ-tlse2.fr
[Musée de Bretagne]: https://www.collections.musee-bretagne.fr
[GitLab]: https://gitlab.com/Daniel-KM
[Daniel-KM]: https://gitlab.com/Daniel-KM "Daniel Berthereau"
