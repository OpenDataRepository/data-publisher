<?php

/**
 * Open Data Repository Data Publisher
 * AHEDPropertiesPerson Plugin
 * (C) 2015 by Nathan Stone (nate.stone@opendatarepository.org)
 * (C) 2015 by Alex Pires (ajpires@email.arizona.edu)
 * Released under the GPLv2
 *
 * TODO
 *
 */

namespace ODR\OpenRepository\GraphBundle\Plugins\Metadata;

// ODR
use ODR\OpenRepository\GraphBundle\Plugins\DatatypePluginInterface;
// Symfony

class AHEDPropertiesPersonPlugin implements DatatypePluginInterface
{

    /**
     * AHEDPropertiesPersonPlugin constructor.
     *
     * @param \Twig\Environment $templating
     */
    public function __construct(
        private readonly \Twig\Environment $templating
    ) {

    }


    /**
     * {@inheritDoc}
     */
    public function canExecutePlugin($render_plugin_instance, $datatype, $rendering_options)
    {
        if ( isset($rendering_options['context']) ) {
            $context = $rendering_options['context'];

            // This render plugin is only allowed to work when in Edit mode
            if ( $context === 'edit' )
                return true;

            // TODO - pass in stuff so the plugin is only executed when in wizard mode?
        }

        return false;
    }


    /**
     * {@inheritDoc}
     */
    public function execute($datarecords, $datatype, $render_plugin_instance, $theme_array, $rendering_options, $parent_datarecord = [], $datatype_permissions = [], $datafield_permissions = [], $token_list = [])
    {
        try {
            // ----------------------------------------
            // The datatype array shouldn't be wrapped with its ID number here...
            $initial_datatype_id = $datatype['id'];

            // The theme array is stacked, so there should be only one entry to find here...
            $initial_theme_id = '';
            foreach ($theme_array as $t_id => $t)
                $initial_theme_id = $t_id;


            // ----------------------------------------
            // Need to be able to pass this option along if doing edit mode
            $edit_shows_all_fields = $rendering_options['edit_shows_all_fields'];

            $output = $this->templating->render(
                '@ODROpenRepositoryGraph/Metadata/Person/person_childtype.html.twig',
                [
                    'datatype_array' => [$initial_datatype_id => $datatype],
                    'datarecord_array' => $datarecords,
                    'theme_array' => $theme_array,

                    'target_datatype_id' => $initial_datatype_id,
                    'parent_datarecord' => $parent_datarecord,
                    'target_theme_id' => $initial_theme_id,

                    'datatype_permissions' => $datatype_permissions,
                    'datafield_permissions' => $datafield_permissions,
                    'edit_shows_all_fields' => $edit_shows_all_fields,

                    'is_top_level' => $rendering_options['is_top_level'],
                    'is_link' => $rendering_options['is_link'],
                    'display_type' => $rendering_options['display_type'],
                    'multiple_allowed' => $rendering_options['multiple_allowed'],
                    'collapsed' => $rendering_options['collapsed'],

                    'token_list' => $token_list,
                ]
            );

            return $output;
        }
        catch (\Exception $e) {
            // Just rethrow the exception
            throw $e;
        }
    }
}
