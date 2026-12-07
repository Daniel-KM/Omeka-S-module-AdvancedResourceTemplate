<?php declare(strict_types=1);

namespace AdvancedResourceTemplate\Form;

use Common\Form\Element as CommonElement;
use Laminas\Form\Element;
use Laminas\Form\Form;

class ConfigForm extends Form
{
    public function init(): void
    {
        $this
            ->add([
                'name' => 'advancedresourcetemplate_uri_sources',
                'type' => CommonElement\ArrayTextarea::class,
                'options' => [
                    'label' => 'Sources of external uris', // @translate
                    'info' => 'One domain by line, then "=", the name of the source and optionally "|" and its icon: a file of the directory "files/favicons" or an url, downloaded by the job below. The name and the icon replace the fetched favicon and the domain in the display of the uris, for example "sudoc.fr = Sudoc" or "primo.exlibrisgroup.com = Primo | https://example.org/primo.png".', // @translate
                    'as_key_value' => true,
                    'pairs_editor' => [
                        'key_label' => 'Domain', // @translate
                        'value_label' => 'Name | icon', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'advancedresourcetemplate_uri_sources',
                    'rows' => 8,
                    'placeholder' => 'idref.fr = IdRef
sudoc.fr = Sudoc
primo.exlibrisgroup.com = Primo | primo.png',
                ],
            ])
            ->add([
                'name' => 'advancedresourcetemplate_uri_favicons_fetch',
                'type' => Element\Radio::class,
                'options' => [
                    'label' => 'Fetch the favicons of the domains of the uris', // @translate
                    'info' => 'A background job fetches the favicon of each domain of the uri values, so it can be displayed instead of the generic icon (option of the display of property values). The domains with an icon set above are skipped.', // @translate
                    'value_options' => [
                        '' => 'No', // @translate
                        'missing' => 'Only the missing ones', // @translate
                        'all' => 'All, replacing the existing ones', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'advancedresourcetemplate_uri_favicons_fetch',
                    'value' => '',
                ],
            ])
        ;

        $this->getInputFilter()
            ->add([
                'name' => 'advancedresourcetemplate_uri_favicons_fetch',
                'required' => false,
            ]);
    }
}
