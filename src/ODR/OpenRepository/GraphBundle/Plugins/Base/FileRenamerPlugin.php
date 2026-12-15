<?php

/**
 * Open Data Repository Data Publisher
 * File Renamer Plugin
 * (C) 2015 by Nathan Stone (nate.stone@opendatarepository.org)
 * (C) 2015 by Alex Pires (ajpires@email.arizona.edu)
 * Released under the GPLv2
 *
 * The RRUFF Project database (originally at rruff.info) renamed pretty much every single spectra
 * and image file that was uploaded to the website, so that users would see filenames like
 * "Actinolite_R040063_Sample_Photo_34230_M.jpg" instead of "040063(32)(8_0)1024.jpg".
 *
 * The problem with this is that getting these various pieces of data only really works when you have
 * a database with a known/pre-defined structure...and unfortunately, *THE PRIMARY DESIGN PRINCIPLE*
 * of ODR is that users need to be able to change the structure of their database, and it needs to
 * try to keep working even when they change stuff on a whim.
 *
 *
 * Unsurprisingly then, this plugin has to absolutely struggle to do its job.  It has to hook into
 * the {@see FilePostUploadEvent} and the {@see MassEditTriggerEvent} events to be able to change
 * filenames...the former happens after ODR thinks its already done with the file/image, and the
 * latter takes place during a mess of other stuff that's happening.
 *
 * Because the database structure can change on a whim, there's no reliable method for the file/image
 * field in question to "depend on" the fields this plugin is configured to use...and therefore it's
 * effectively impossible for changes made to these fields to automatically trigger an update to the
 * relevant files/images.
 *
 * On top of this, the "relevant fields" can come from a linked database, so any config made for this
 * plugin has a very real chance of getting invalidated due to changes made by a user that doesn't
 * even have permissions to touch this plugin's config in the first place.  There is no solution for
 * this problem that won't violate the autonomy of one of the relevant datatype admins.  Additionally,
 * this means that the plugin violates one of the other primary design principles of ODR...which is
 * that each database can be handled as its own self-contained unit.
 *
 * Finally, automatically checking whether the filename is out of sync is incredibly expensive,
 * and ODR is already slow enough.  As such, there's no way to notify the user when a filename is
 * "out of date".  The Edit and MassEdit controllers have to be hijacked so the user at least has
 * the option of manually triggering a rename...and it still requires additional event dispatches and
 * controllers to work correctly.
 *
 *
 * Given how many design principles this plugin violates...both of ODR and generic programming...I'm
 * somewhat surprised it works at all.
 */

namespace ODR\OpenRepository\GraphBundle\Plugins\Base;

// ODR
use ODR\AdminBundle\Entity\DataFields;
use ODR\AdminBundle\Entity\DataRecordFields;
use ODR\AdminBundle\Entity\DataType;
use ODR\AdminBundle\Entity\FieldType;
use ODR\AdminBundle\Entity\File;
use ODR\AdminBundle\Entity\Image;
use ODR\AdminBundle\Entity\RenderPlugin;
use ODR\AdminBundle\Entity\RenderPluginInstance;
use ODR\AdminBundle\Entity\RenderPluginOptionsDef;
use ODR\OpenRepository\UserBundle\Entity\User as ODRUser;
// Events
use ODR\AdminBundle\Component\Event\DatafieldModifiedEvent;
use ODR\AdminBundle\Component\Event\DatarecordModifiedEvent;
use ODR\AdminBundle\Component\Event\FilePostUploadEvent;
use ODR\AdminBundle\Component\Event\MassEditTriggerEvent;
// Exceptions
use ODR\AdminBundle\Exception\ODRBadRequestException;
use ODR\AdminBundle\Exception\ODRException;
// Services
use ODR\AdminBundle\Component\Service\DatabaseInfoService;
use ODR\AdminBundle\Component\Service\DatarecordInfoService;
use ODR\AdminBundle\Component\Service\DatatreeInfoService;
use ODR\AdminBundle\Component\Service\EntityMetaModifyService;
use ODR\AdminBundle\Component\Service\ODRFileService;
use ODR\AdminBundle\Component\Utility\ValidUtility;
use ODR\OpenRepository\GraphBundle\Plugins\DatafieldHeaderPluginInterface;
use ODR\OpenRepository\GraphBundle\Plugins\FileRenamerPluginInterface;
use ODR\OpenRepository\GraphBundle\Plugins\PluginSettingsDialogOverrideInterface;
use ODR\OpenRepository\GraphBundle\Plugins\MassEditTriggerEventInterface;
// Symfony
use Doctrine\ORM\EntityManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class FileRenamerPlugin implements DatafieldHeaderPluginInterface, PluginSettingsDialogOverrideInterface, MassEditTriggerEventInterface, FileRenamerPluginInterface
{

    /**
     * FileRenamer Plugin constructor.
     *
     * @param EntityManager $em
     * @param EventDispatcherInterface $event_dispatcher
     * @param DatabaseInfoService $database_info_service
     * @param DatarecordInfoService $datarecord_info_service
     * @param DatatreeInfoService $datatree_info_service
     * @param EntityMetaModifyService $entity_modify_service
     * @param ODRFileService $odr_file_service
     * @param \Twig\Environment $templating
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly EntityManager $em,
        private readonly EventDispatcherInterface $event_dispatcher,
        private readonly DatabaseInfoService $database_info_service,
        private readonly DatarecordInfoService $datarecord_info_service,
        private readonly DatatreeInfoService $datatree_info_service,
        private readonly EntityMetaModifyService $entity_modify_service,
        private readonly ODRFileService $odr_file_service,
        private readonly \Twig\Environment $templating,
        private readonly LoggerInterface $logger
    ) {

    }


    /**
     * {@inheritDoc}
     */
    public function canExecutePlugin($render_plugin_instance, $datafield, $datarecord, $rendering_options)
    {
        if ( isset($rendering_options['context']) ) {
            $context = $rendering_options['context'];

            // The FileRenamer Plugin should work in the 'edit' context
            if ( $context === 'edit' )
                return true;

            // TODO - also work in the 'display' context?  but finding errors to display is expensive...
        }

        return false;
    }


    /**
     * {@inheritDoc}
     */
    public function execute($datafield, $datarecord, $render_plugin_instance, $rendering_options)
    {

        try {
            // ----------------------------------------
            // Extract various properties from the render plugin array
            $fields = $render_plugin_instance['renderPluginMap'];
            $options = $render_plugin_instance['renderPluginOptionsMap'];


            // ----------------------------------------
            $output = "";
            if ( $rendering_options['context'] === 'display' ) {
                // TODO - also work in the 'display' context?  but finding errors to display is expensive...

//                $output = $this->templating->render(
//                    '@ODROpenRepositoryGraph/Base/FileRenamer/display_file_datafield.html.twig',
//                    array(
//                        'datafield' => $datafield,
//                        'datarecord' => $datarecord,
//
//                        'value' => $str,
//                    )
//                );
            }
            else if ( $rendering_options['context'] === 'edit' ) {
                $output = $this->templating->render(
                    '@ODROpenRepositoryGraph/Base/FileRenamer/file_renamer_edit_addon.html.twig',
                    [
                        'datafield' => $datafield,
                        'datarecord' => $datarecord,
                    ]
                );
            }

            return $output;
        }
        catch (\Exception $e) {
            // Just rethrow the exception
            throw $e;
        }
    }


    /**
     * Returns whether the given datafield is using the FileRenamer plugin.
     *
     * @param DataFields $datafield
     * @param bool $is_post_upload_event
     *
     * @return bool
     */
    private function isEventRelevant($datafield, $is_post_upload_event)
    {
        // Going to use the cached datatype array to locate the correct datafield...
        $datatype = $datafield->getDataType();
        $dt_array = $this->database_info_service->getDatatypeArray($datatype->getGrandparent()->getId(), false);    // don't want links

        $dt = $dt_array[$datatype->getId()];
        if ( !isset($dt['dataFields']) || !isset($dt['dataFields'][$datafield->getId()]) )
            return false;

        $df = $dt['dataFields'][$datafield->getId()];
        if ( !isset($df['renderPluginInstances']) )
            return false;

        foreach ($df['renderPluginInstances'] as $rpi_id => $rpi) {
            if ( $rpi['renderPlugin']['pluginClassName'] === 'odr_plugins.base.file_renamer' ) {
                // Datafield is using the correct plugin...
                if ( $is_post_upload_event ) {
                    // ...but if it's for a filePostUpload event, then need to also check one of the
                    //  options for this plugin.  The optionName isn't changed for legacy reasons.
                    if ( !isset($rpi['renderPluginOptionsMap']['fire_on_pre_encrypt'])
                        || $rpi['renderPluginOptionsMap']['fire_on_pre_encrypt'] === 'yes'
                    ) {
                        // The somewhat strange conditions are meant for the off-chance that the
                        //  plugin config doesn't have this option set
                        return true;
                    }
                }
                else {
                    // ...no reason to not return true here
                    return true;
                }
            }
        }

        // Otherwise, the event needs to be ignored
        return false;
    }


    /**
     * Locates the configuration for the plugin if it exists, and converts it into a more useful
     * array format for actual use.
     * <pre>
     * array(
     *   'prefix' => '<prefix string>',
     *   'field_list' => array(
     *       0 => 'a9d1d8a812ee000b8f477f07b775',
     *       1 => 'original',
     *       2 => '77bff846555653b1530001b25c23',
     *       ...
     *   ),
     *   'alt_field_list' => array(
     *       [0] => array(
     *           0 => 'bff1b232f3fc50894e867a450867',
     *           1 => 'unknown'
     *       ),
     *       ...
     *   ),
     *   'field_lengths' => array(
     *       <field_uuid> => <integer>,
     *       ...
     *   ),
     *   'separator' => '<string>',
     *   'file_extension' => '<string>',
     *   'period_substitute' => '<string>',
     *   'enforce_filename_length' => '<boolean>',
     *   'remove_spaces' => '<boolean>',
     *   'delete_invalid_characters' => <boolean>,
     *   'append_file_uuid' => <boolean>,
     * );
     * </pre>
     *
     * The string/boolean entries are handled via the regular RenderPluginOptionsMap system...they're
     * copied into this array for convenience.
     *
     * The 'prefix' entry is an underscore-separated string of datatype ids which indicate any linked
     * datatypes that have to be traverserd to reach the "ultimate ancestor" of this record that
     * this plugin is attached to...this traversal is how the plugin figures out all possible values
     * that could get used in the resulting filename, and will always have at least one datatype id.
     *
     * The 'field_list' entry is an ordered list of either field uuids or strings to use in the filename,
     * and the optional 'alts' entry specifies another ordered list of alternate field uuids or strings
     * to use in case the "preferred" value doesn't exist.  It's done this way due to backwards
     * compatability...
     *
     * The example config would end up attempting to find three items to use for the filename...
     * the first items would preferrentially be the value for the field 'a9d1d8a812ee000b8f477f07b775',
     * but falls back to the value for the field 'bff1b232f3fc50894e867a450867' if that doesn't
     * exist, and would fallback further to the string "uknown" if neither of those fields have a
     * value.  The second item is always the string "original", and the third item is the value for
     * the field '77bff846555653b1530001b25c23' (or just be the empty string if that doesn't exist).
     *
     * The plugin would prefer to always append the uuid of the file/image to the end, but users hate
     * that...so it's a plugin option instead.
     *
     * @param DataFields $datafield
     * @return array
     */
    private function getCurrentPluginConfig($datafield)
    {
        // Going to try to create an array of datafield uuids and string constants...
        $config = [];

        // Neither Event has direct access to the renderPluginInstance, so might as well just always
        //  get the data from the cached datatype array
        $datatype = $datafield->getDataType();
        $datatype_array = $this->database_info_service->getDatatypeArray($datatype->getGrandparent()->getId(), false);    // don't want linked datatypes
        $dt = $datatype_array[$datatype->getId()];

        // The datafield entry in this array is guaranteed to exist...
        $df = $dt['dataFields'][$datafield->getId()];
        // ...but the renderPluginInstance won't be, if the renderPlugin hasn't been attached to the
        //  datafield in question
        if ( !empty($df['renderPluginInstances']) ) {
            // The datafield could have more than one renderPluginInstance
            foreach ($df['renderPluginInstances'] as $rpi_id => $rpi) {
                if ( $rpi['renderPlugin']['pluginClassName'] === 'odr_plugins.base.file_renamer' ) {
                    // Need to know the simple configuration values...
                    $separator = '__';
                    if ( isset($rpi['renderPluginOptionsMap']['separator']) )
                        $separator = trim($rpi['renderPluginOptionsMap']['separator']);
                    $file_extension = 'auto';
                    if ( isset($rpi['renderPluginOptionsMap']['file_extension']) )
                        $file_extension = trim($rpi['renderPluginOptionsMap']['file_extension']);
                    $period_substitute = '-';
                    if ( isset($rpi['renderPluginOptionsMap']['period_substitute']) )
                        $period_substitute = trim($rpi['renderPluginOptionsMap']['period_substitute']);
                    $enforce_filename_length = 'yes';
                    if ( isset($rpi['renderPluginOptionsMap']['enforce_filename_length']) )
                        $enforce_filename_length = trim($rpi['renderPluginOptionsMap']['enforce_filename_length']);
                    $remove_spaces = 'yes';
                    if ( isset($rpi['renderPluginOptionsMap']['remove_spaces']) )
                        $remove_spaces = trim($rpi['renderPluginOptionsMap']['remove_spaces']);
                    $delete_invalid_characters = 'yes';
                    if ( isset($rpi['renderPluginOptionsMap']['delete_invalid_characters']) )
                        $delete_invalid_characters = trim($rpi['renderPluginOptionsMap']['delete_invalid_characters']);
                    $append_file_uuid = 'yes';
                    if ( isset($rpi['renderPluginOptionsMap']['append_file_uuid']) )
                        $append_file_uuid = trim($rpi['renderPluginOptionsMap']['append_file_uuid']);

                    // ...and the semi-encoded value for the list of fields.
                    $field_list_value = trim((string) $rpi['renderPluginOptionsMap']['field_list']);

                    // If this is an image datafield, then changing the file extension is not allowed
                    if ( $datafield->getFieldType()->getTypeClass() === 'Image' )
                        $file_extension = 'auto';


                    // ----------------------------------------
                    // The first line in this config value is the prefix, while each subsequent line
                    //  is either a field uuid or a string constant

                    // Due to using newlines to separate values, the list of fields probably ends up
                    //  with "\r" characters following a browser submission...
                    $field_list_value = str_replace("\r", "", $field_list_value);
                    $lines = explode("\n", $field_list_value);

                    $field_list = $alt_field_list = [];
                    for ($i = 1; $i < count($lines); $i++) {
                        if ( str_contains($lines[$i], '|') ) {
                            // Has alternate fields/constants available
                            $keys = explode("|", $lines[$i]);
                            // The first one will be the primary
                            $field_list[] = $keys[0];
                            // Any remaining ones will be the alternates
                            $alt_field_list[$i-1] = array_slice($keys, 1);
                        }
                        else {
                            // No alternate values for this
                            $field_list[] = $lines[$i];
                        }
                    }

                    // Both the regular and alternate field lists might have an optional "field length"
                    //  value after the uuid
                    $field_lengths = [];
                    foreach ($field_list as $num => $df_uuid) {
                        if ( str_contains($df_uuid, '/') ) {
                            $pieces = explode('/', $df_uuid);
                            $df_uuid = $pieces[0];
                            $length = $pieces[1];

                            $field_list[$num] = $df_uuid;
                            // Slightly easier for me/twig if the length is stored by uuid
                            $field_lengths[$df_uuid] = $length;
                        }
                    }
                    foreach ($alt_field_list as $num => $alternates) {
                        foreach ($alternates as $alt_num => $val) {
                            if ( str_contains($val, '/') ) {
                                $pieces = explode('/', $val);
                                $df_uuid = $pieces[0];
                                $length = $pieces[1];

                                $alt_field_list[$num][$alt_num] = $df_uuid;
                                // Slightly easier for me/twig if the length is stored by uuid
                                $field_lengths[$df_uuid] = $length;
                            }
                        }
                    }

                    $config = [
                        'prefix' => $lines[0],
                        'field_list' => $field_list,
                        'alt_field_list' => $alt_field_list,
                        'field_lengths' => $field_lengths,
                        'separator' => $separator,
                        'file_extension' => $file_extension,
                        'period_substitute' => $period_substitute,
                        'enforce_filename_length' => $enforce_filename_length,
                        'remove_spaces' => $remove_spaces,
                        'delete_invalid_characters' => $delete_invalid_characters,
                        'append_file_uuid' => $append_file_uuid,
                    ];
                }
            }
        }

        // If the prefix is blank somehow, then the plugin isn't configured
        if ( isset($config['prefix']) && $config['prefix'] === '' )
            return [];
        // If no fields or string constants were set, then the plugin isn't configured
        if ( isset($config['field_list']) && empty($config['field_list']) )
            return [];
        // The alt_field_list array can be empty
        // If there's no separator, then the plugin isn't configured
        if ( isset($config['separator']) && $config['separator'] === '' )
            return [];

        if ( isset($config['file_extension']) ) {
            // If the file extension is blank, then it's not configured correctly
            if ( $config['file_extension'] === '' )
                return [];
            // If the file extension ends with a period, then it's not valid
            if ( str_ends_with($config['file_extension'], '.') )
                return [];
        }

        // Otherwise, attempt to return the plugin's config
        return $config;
    }


    /**
     * This plugin attempts to rename all files/images in the datafield it's attached to, based on
     * the values of other acceptable datafields that are related to the datafield using the plugin.
     *
     * A field is considered "acceptable" if it's a text/number field or a single radio/select...it
     * also has to belong to one of the following:
     * 1) the current datatype
     * 2) an ancestor of this datatype (whether it's linked or not)
     * 3) a descendant of any datatype from 1 or 2, provided that only a single child is allowed
     *
     *
     * Additionally, this function determines the "config prefix" that assists self::getNewFilenames()
     * in locating both the correct datarecord to load the cached version of, and also the actual
     * values to use for the new filenames.
     *
     * Unfortunately, due to how ODR works, there could be multiple datatypes that link to the
     * datatype this plugin is getting attached to, so there will be multiple possible prefixes. The
     * user will be forced to choose a single prefix in the render plugin settings dialog, and their
     * chosen prefix will be the one saved to the database.
     *
     * @param DataFields $datafield
     * @return array
     */
    private function getAvailableConfigurations($datafield)
    {
        // ----------------------------------------
        // This could probably be done via the cached datatree array...but long covid seems to have
        //  rendered my brain incapable of visualizing how that would work.
        // Fortunately, the only time this will get called is in the renderplugin settings dialog...
        //  ...so it won't be entirely terrible to load the entire datatree table from the database
        //  and convert it into a format that my brain can use to solve this problem
        $query = $this->em->createQuery(
           'SELECT ancestor.id AS ancestor_id, descendant.id AS descendant_id, dtm.multiple_allowed
            FROM ODR\AdminBundle\Entity\DataType AS ancestor
            JOIN ODR\AdminBundle\Entity\DataTree AS dt WITH dt.ancestor = ancestor
            JOIN ODR\AdminBundle\Entity\DataType AS descendant WITH dt.descendant = descendant
            JOIN ODR\AdminBundle\Entity\DataTreeMeta AS dtm WITH dtm.dataTree = dt
            WHERE ancestor.deletedAt IS NULL AND dt.deletedAt IS NULL
            AND descendant.deletedAt IS NULL AND dtm.deletedAt IS NULL'
        );
        $results = $query->getArrayResult();

        $by_ancestors = [];
        $by_descendants = [];
        foreach ($results as $result) {
            $ancestor_id = $result['ancestor_id'];
            $descendant_id = $result['descendant_id'];
            $multiple_allowed = $result['multiple_allowed'];
            // Don't care about whether it's a link or not

            if ( !isset($by_ancestors[$ancestor_id]) )
                $by_ancestors[$ancestor_id] = [];
            $by_ancestors[$ancestor_id][$descendant_id] = $multiple_allowed;

            if ( !isset($by_descendants[$descendant_id]) )
                $by_descendants[$descendant_id] = [];
            $by_descendants[$descendant_id][$ancestor_id] = $multiple_allowed;
        }


        // ----------------------------------------
        // The reason for making two arrays out of the datatree table is because this problem needs
        //  to solved in two steps...
        $all_valid_datatypes = [];
        $prefix_data = [];

        // The first step is to take this datatype and find every single ancestor it has
        $dt_id = $datafield->getDataType()->getId();
        $all_valid_datatypes[$dt_id] = 1;
        $prefix_data[$dt_id] = '';

        $datatypes_to_check = [$dt_id];
        while ( !empty($datatypes_to_check) ) {
            $tmp = [];
            foreach ($datatypes_to_check as $num => $descendant_dt_id) {
                if ( isset($by_descendants[$descendant_dt_id]) ) {
                    foreach ($by_descendants[$descendant_dt_id] as $ancestor_id => $multiple_allowed) {
                        // All ancestors of the original datatype are considered valid...
                        $all_valid_datatypes[$ancestor_id] = 1;
                        // ...and need to also find all ancestors of this ancestor datatype
                        $tmp[] = $ancestor_id;

                        if ( !isset($prefix_data[$ancestor_id]) ) {
                            // This is the first time this ancestor has been seen
                            $prefix_data[$ancestor_id] = [$descendant_dt_id => $prefix_data[$descendant_dt_id]];
                        }
                        else {
                            // This descendant has multiple paths to reach the same ancestor...
                            // ...e.g. Sample links to Reference, and Sample links to Mineral which
                            //  also links to Reference...there are two ways to go from Reference to
                            //  Sample in this example.
                            $prefix_data[$ancestor_id][$descendant_dt_id] = $prefix_data[$descendant_dt_id];
                        }
                    }

                    // Don't want to remove previous descendants from this list...it's plausible that
                    //  there are "ancestors" that have no "ownership" over the database in question,
                    //  which is one of the hazards of being able to freely link to (almost) whichever
                    //  database you feel like...
//                    unset( $prefix_data[$descendant_dt_id] );
                }
            }

            // Continue looking for ancestors
            $datatypes_to_check = $tmp;
        }

        // The second step is to take each of the ancestors of the original datatype, and find all
        //  descendants that only allow single child/linked records.  This ensures that there is at
        //  most a single string available to use as part of a filename, regardless of whether the
        //  file/image field belongs to a top-level datatype, or a child/linked datatype

        // TODO - actually, it doesn't quite do that...the "multiple_allowed" is technically "multiple_allowed_descendants"
        // TODO - should something be added to set "multiple_allowed_ancestors"?

        $datatypes_to_check = array_keys($all_valid_datatypes);
        while ( !empty($datatypes_to_check) ) {
            $tmp = [];
            foreach ($datatypes_to_check as $num => $ancestor_dt_id) {
                if ( isset($by_ancestors[$ancestor_dt_id]) ) {
                    foreach ($by_ancestors[$ancestor_dt_id] as $descendant_id => $multiple_allowed) {
                        if ( !$multiple_allowed ) {
                            // This ancestor datatype has a descendant that only allows a single
                            //  child/linked record, so it's considered valid...
                            $all_valid_datatypes[$descendant_id] = 1;
                            // ...and need to also find all descendants of this descendant datatype
                            $tmp[] = $descendant_id;
                        }
                    }
                }
            }

            // Continue looking for descendants
            $datatypes_to_check = $tmp;
        }

        // Reverse the array so that it can be used in a database query
        $all_valid_datatypes = array_keys($all_valid_datatypes);


        // ----------------------------------------
        // Now that there's a list of valid datatypes, need to determine which fields are available
        /** @var FieldType[] $all_fieldtypes */
        $all_fieldtypes = $this->em->getRepository('ODR\AdminBundle\Entity\FieldType')->findAll();

        // Only datafields with certain fieldtypes are valid for this application
        $valid_fieldtypes = [];
        foreach ($all_fieldtypes as $ft) {
            switch ($ft->getTypeName()) {
                // These fieldtypes can be converted into a string
                case 'Integer':
                case 'Decimal':
                case 'Short Text':
                case 'Medium Text':
                case 'DateTime':
                case 'Single Radio':
                case 'Single Select':
                // These fields are allowed despite length concerns
                case 'Long Text':
                case 'Paragraph Text':
                    $valid_fieldtypes[] = $ft->getId();
                    break;

                // These fields are impossible to convert into a filename
//                case 'Boolean':
//                case 'File':
//                case 'Image':
//                case 'Markdown':
//                case 'Multiple Radio':
//                case 'Multiple Select':
//                case 'Tags':
//                case 'XYZ Data':
                default:
                    /* do nothing */
            }
        }

        // Since there could easily be multiple top-level datatypes from the first step, it's faster
        //  to use a database query to determine the names of the relevant datatypes...
        $query = $this->em->createQuery(
           'SELECT dt.id AS dt_id, dtm.shortName AS dt_name
            FROM ODR\AdminBundle\Entity\DataType dt
            JOIN ODR\AdminBundle\Entity\DataTypeMeta dtm WITH dtm.dataType = dt
            WHERE dt.id IN (:datatype_ids)
            AND dt.deletedAt IS NULL AND dtm.deletedAt IS NULL'
        )->setParameters( ['datatype_ids' => $all_valid_datatypes] );
        $results = $query->getArrayResult();

        $name_data = [];
        foreach ($results as $result) {
            $dt_id = $result['dt_id'];
            $dt_name = $result['dt_name'];

            // Want the names of all the valid datatypes, hence the separate query
            if ( !isset($name_data[$dt_id]) )
                $name_data[$dt_id] = ['name' => $dt_name, 'fields' => []];
        }

        // ...then use a second query to determine the ids/names of the relevant datafields
        // Non-public datafields are not allowed to be used
        $query = $this->em->createQuery(
           'SELECT dt.id AS dt_id, df.id AS df_id, df.fieldUuid, dfm.fieldName, ft.typeName
            FROM ODR\AdminBundle\Entity\DataType dt
            JOIN ODR\AdminBundle\Entity\DataFields df WITH df.dataType = dt
            JOIN ODR\AdminBundle\Entity\DataFieldsMeta dfm WITH dfm.dataField = df
            JOIN ODR\AdminBundle\Entity\FieldType ft WITH dfm.fieldType = ft
            WHERE dt.id IN (:datatype_ids) AND dfm.fieldType IN (:fieldtype_ids)
            AND dfm.publicDate != :public_date
            AND dt.deletedAt IS NULL AND df.deletedAt IS NULL AND dfm.deletedAt IS NULL'
        )->setParameters(
            [
                'datatype_ids' => $all_valid_datatypes,
                'fieldtype_ids' => $valid_fieldtypes,
                'public_date' => "2200-01-01 00:00:00",
            ]
        );
        $results = $query->getArrayResult();

        foreach ($results as $result) {
            $dt_id = $result['dt_id'];
            $df_id = $result['df_id'];
            $df_uuid = $result['fieldUuid'];
            $df_name = $result['fieldName'];
            $df_typename = $result['typeName'];

            $name_data[$dt_id]['fields'][$df_id] = ['uuid' => $df_uuid, 'name' => $df_name, 'typeName' => $df_typename];
        }


        // ----------------------------------------
        // Didn't forget about the prefixes from the first step...it's just easier to display them
        //  to the user if we also have some datatype names to go along with them...
        $prefixes = self::buildPrefixes($prefix_data, $name_data);

        // In an attempt to assist users, the list of "valid datatypes" on the left side of the
        //  renderplugin settings dialog should attempt to display only the datatypes that the
        //  currently selected prefix would provide access to
        $descendants_by_prefix = [];

        foreach ($prefixes as $prefix_string => $name_string) {
            // ...the easiest way to do this is to explode each prefix again, and find all "valid"
            //  datatypes descended from them
            $descendants_by_prefix[$prefix_string] = [];

            $valid_datatypes = explode('_', (string) $prefix_string);

            // Keep track of all valid datatypes for this prefix
            foreach ($valid_datatypes as $num => $dt_id)
                $descendants_by_prefix[$prefix_string][$dt_id] = 1;

            while ( !empty($valid_datatypes) ) {
                $tmp = [];
                foreach ($valid_datatypes as $num => $ancestor_dt_id) {
                    if ( isset($by_ancestors[$ancestor_dt_id]) ) {
                        foreach ($by_ancestors[$ancestor_dt_id] as $descendant_id => $multiple_allowed) {
                            if ( !$multiple_allowed ) {
                                // This ancestor datatype has a descendant that only allows a single
                                //  child/linked record, so it's considered valid...
//                                $descendants_by_prefix[$descendant_id] = 1;
                                // ...and need to also find all descendants of this descendant datatype
                                $tmp[] = $descendant_id;
                            }
                        }
                    }
                }

                // Need to also save any potential descendants found
                foreach ($tmp as $num => $dt_id)
                    $descendants_by_prefix[$prefix_string][$dt_id] = 1;

                // Continue looking for descendants
                $valid_datatypes = $tmp;
            }
        }


        // ----------------------------------------
        return [
            'prefixes' => $prefixes,
            'name_data' => $name_data,
            'allowed_datatypes' => $descendants_by_prefix,
        ];
    }


    /**
     * Recursively builds a hierarchy of datatypes by converting the prefix array into a flattened
     * format.
     *
     * @param array $prefix_data
     * @param array $fields
     * @return array
     */
    private function buildPrefixes($prefix_data, $fields)
    {
        $prefixes = [];

        foreach ($prefix_data as $ancestor_id => $descendants) {
            if ( !is_array($descendants) ) {
                $prefixes[$ancestor_id] = $fields[$ancestor_id]['name'];
            }
            else {
                $descendant_prefixes = self::buildPrefixes($descendants, $fields);
                foreach ($descendant_prefixes as $key => $value)
                    $prefixes[$ancestor_id.'_'.$key] = $fields[$ancestor_id]['name'].' >> '.$value;
            }
        }

        return $prefixes;
    }


    /**
     * {@inheritDoc}
     *
     * Determines what the files/images uploaded to the given dataRecordFields entity should actually
     * be named on the server, based on the given plugin config.
     *
     * This process consists of taking the datarecord with files/images that need renaming, then
     * finding its "ultimate ancestor" datarecord through a targeted database query...due to the
     * rules enforced by self::getAvailableConfigurations(), this "ultimate ancestor" record will
     * contain all the possible values the files/images could be set to once it's loaded from redis.
     *
     * The cached entry can then be iterated over with the rest of the config info to find the values
     * to use for the new filenames for the files/images...though if the plugin isn't configured
     * correctly, or told to run on databases it shouldn't, or records that are expected to exist
     * don't actually exist...then the plugin won't be able to work properly.
     *
     * @param DataRecordFields $original_drf
     * @return array|string Returns an array of changes organized by file/image id, or a single
     *                      string attempting to indicate why the "correct" names can't be determined
     */
    public function getNewFilenames($original_drf)
    {
        if ( is_null($original_drf) )
            throw new ODRBadRequestException('Unable to find new filenames for a null drf', 0x08fc0ad3);

        // Going to need both the datafield and the datarecord belonging to this drf entry...
        $dr = $original_drf->getDataRecord();
        $df = $original_drf->getDataField();
        $typeclass = $df->getFieldType()->getTypeClass();
        if ( !($typeclass === 'File' || $typeclass === 'Image') )
            throw new ODRBadRequestException('Unable to find new filenames for a '.$typeclass.' field', 0x08fc0ad3);

        // Determine the requested configuration info from the plugin's config
        $config_info = self::getCurrentPluginConfig($df);
        // If nothing is configured, then don't attempt to rename any files/images
        if ( empty($config_info) )
            return [];


        // ----------------------------------------
        // Makes no sense to run all this stuff if the field has no files/images in it
        $entities = [];
        if ( $typeclass === 'File' )
            $entities = $original_drf->getFile();
        else
            $entities = $original_drf->getImage();
        $entities = $entities->toArray();

        if ( $typeclass === 'Image' ) {
            // Ignore thumbnails, since their name depends solely on their parent image
            foreach ($entities as $num => $entity) {
                /** @var Image $entity */
                if ( !$entity->getOriginal() )
                    unset( $entities[$num] );
            }
        }

        if ( empty($entities) )
            return [];


        // ----------------------------------------
        // Need to find the "ultimate ancestor" of this datarecord, as far as the config for this
        //  render plugin is concerned at least.  The "prefix" string...an underscore-separated list
        //  of datatype ids...indicates how far to go looking for this "ultimate ancestor".
        $ancestor_dr_id = null;
        // Also will be useful to get all the intermediate ids
        $intermediate_dr_ids = [];

        $prefix = $config_info['prefix'];
        $split_prefix = explode('_', (string) $prefix);


        // ----------------------------------------
        // If the "prefix" string only has a single datatype id in it, then we don't need to locate
        //  the "ultimate ancestor"...it's just the datarecord of the drf given
        if ( count($split_prefix) == 1 ) {
            // Note that this is desired behavior even if the record not top-level or linked to from
            //  somewhere...it just means that the values for the files only come from this record
            //  and its descendants (if any exist)
            $ancestor_dr_id = $dr->getId();
            $intermediate_dr_ids[$ancestor_dr_id] = 0;
        }
        else {
            // ...but if the "prefix" has more than one datatype id, then we're going to need to build
            //  a query to find the "ultimate ancestor".  Unlike the dataTree table, which contains
            //  entries for both regular and linked descendants, the linkedDataTree table only
            //  contains entries for linked records.

            // This means that the query to find said "ultimate ancestor" might need to keep switching
            //  between locating the parent with the dataRecord table, and locating the ancestor via
            //  the linkedDataTree table...
            $cached_datatree_array = $this->datatree_info_service->getDatatreeArray();

            // Due to doctrine being a pain, just going to manually emulate the querybuilder
            $select_array = ['dr_0.id AS dr_0_id'];
            $from_str = 'FROM odr_data_record dr_0';
            $join_array = [];
            $where_array = ['dr_0.data_type_id = :dr_0_dt'];
            $deleted_array = ['dr_0.deletedAt IS NULL'];
            $params = ['dr_0_dt' => intval($split_prefix[0])];

            $dr_num = 1;
            $ldt_num = 1;
            $param_num = 2;

            for ($i = 1; $i < count($split_prefix); $i++) {
                // This is the primary reason for the "prefix"...already knowing the dataypes makes
                //  building this specific query considerably easier
                $current_dt_id = intval($split_prefix[$i]);
                $prev_dt_id = intval($split_prefix[$i-1]);

                // Determine whether this relationship is a link or not...
                $is_link = false;
                if ( isset($cached_datatree_array['linked_from'][$current_dt_id]) ) {
                    if ( in_array($prev_dt_id, $cached_datatree_array['linked_from'][$current_dt_id]) )
                        $is_link = true;
                }

                if ( !$is_link ) {
                    // If it's not a link, then we just need to join another instance of the
                    //  datarecord table
                    $select_array[] = 'dr_'.$dr_num.'.id AS dr_'.$dr_num.'_id';
                    $join_array[] = 'LEFT JOIN odr_data_record dr_'.$dr_num.' ON dr_'.($dr_num-1).'.id = dr_'.$dr_num.'.parent_id';
                    // Limiting the newly joined table to the correct data_type_id helps mysql immensely
                    $where_array[] = 'dr_'.$dr_num.'.data_type_id = :dr_'.$dr_num.'_dt';
                    $params['dr_'.$dr_num.'_dt'] = $current_dt_id;
                    // Have to define deletedAt since this is a native SQL query
                    $deleted_array[] = 'dr_'.$dr_num.'.deletedAt IS NULL';

                    // Increment these numbers for the next datatype in the prefix
                    $dr_num++;
                    $param_num++;
                }
                else {
                    // If it is a link, then need to join a linkedDataTree table first, then another
                    //  instance of the datarecord table after that
                    $select_array[] = 'dr_'.$dr_num.'.id AS dr_'.$dr_num.'_id';
                    $join_array[] = 'LEFT JOIN odr_linked_data_tree ldt_'.$ldt_num.' ON ldt_'.$ldt_num.'.ancestor_id = dr_'.($dr_num-1).'.id';
                    $join_array[] = 'LEFT JOIN odr_data_record dr_'.$dr_num.' ON ldt_'.$ldt_num.'.descendant_id = dr_'.$dr_num.'.id';
                    // Limiting the newly joined table to the correct data_type_id helps mysql immensely
                    $where_array[] = 'dr_'.$dr_num.'.data_type_id = :dr_'.$dr_num.'_dt';
                    $params['dr_'.$dr_num.'_dt'] = $current_dt_id;
                    // Have to define deletedAt since this is a native SQL query
                    $deleted_array[] = 'ldt_'.$ldt_num.'.deletedAt IS NULL';
                    $deleted_array[] = 'dr_'.$dr_num.'.deletedAt IS NULL';

                    // Increment these numbers for the next datatype in the prefix
                    $dr_num++;
                    $ldt_num++;
                    $param_num++;
                }
            }

            // Need one more WHERE clause to tie the entire query to the datarecord the files/images
            //  were uploaded to...
            $where_array[] = 'dr_'.($dr_num-1).'.id = :dr_'.($dr_num-1).'_id';
            $params['dr_'.($dr_num-1).'_id'] = $dr->getId();

            // Implode all the pieces together...
            $select_str = 'SELECT '.implode(', ', $select_array);
            $join_str = implode("\n", $join_array);
            $where_str = 'WHERE '.implode(' AND ', $where_array);
            $deleted_str = implode(' AND ', $deleted_array);
            // ...so they can be spliced into a single coherent query
            $query = $select_str."\n".$from_str."\n".$join_str."\n".$where_str."\nAND ".$deleted_str;

            // Since it's native SQL, have to get the raw connection...
            $conn = $this->em->getConnection();
            $tmp = $conn->executeQuery($query, $params);

            $results = [];
            foreach ($tmp->iterateAssociative() as $key => $value)
                $results[$key] = $value;

            // Ideally, there's only a single "ultimate ancestor" for the requested datarecord...
            //  but the query could easily return nothing (typically when an expected record hasn't
            //  been linked...), or it could return a lot of records (typically when the plugin is
            //  either configured to run on a datatype that shouldn't be renaming files, or when
            //  the "prefix" includes too many ancestor datatypes)

            // Regardless of why there's a problem, it means that there's no way to get the correct
            //  values to rename the files/images...so nothing should get renamed at all
            if ( count($results) < 1 )
                return "Unable to find the correct ancestors for datarecord ".$dr->getId()."...most likely, one of the ancestors is supposed to be a linked record, but it hasn't been linked to.";
            else if ( count($results) > 1 )
                return "Multiple possible ancestors for datarecord ".$dr->getId()."...plugin is likely either configured wrong, or being used incorrectly.";

            // It'll be useful to save each of the datarecord ids found in the previous query...
            for ($i = 0; $i < $dr_num; $i++)
                $intermediate_dr_ids[$i] = intval($results[0]['dr_'.$i.'_id']);
            $ancestor_dr_id = $intermediate_dr_ids[0];

            // ...but after this point, they're only useful if they're flipped
            $intermediate_dr_ids = array_flip($intermediate_dr_ids);
        }

        // This variable shouldn't be null at this point, but make sure...if it is, then there's no
        //  way to determine what the files/images should be renamed to
        if ( is_null($ancestor_dr_id) )
            return "Unable to find the correct ancestors for datarecord ".$dr->getId()."...no clue why.";


        // ----------------------------------------
        // The "ultimate ancestor" could be a child record if the plugin is configured that way, so
        //  need to get its grandparent id to load all relevant data from a cached array
        $query = $this->em->createQuery(
           'SELECT gp.id
            FROM ODR\AdminBundle\Entity\DataRecord dr
            JOIN ODR\AdminBundle\Entity\DataRecord gp WITH dr.grandparent = gp
            WHERE dr.id = :datarecord_id
            AND dr.deletedAt IS NULL AND gp.deletedAt IS NULL'
        )->setParameters( ['datarecord_id' => $ancestor_dr_id] );
        $results = $query->getArrayResult();
        $grandparent_dr_id = $results[0]['id'];

        $dr_array = $this->datarecord_info_service->getDatarecordArray($grandparent_dr_id);
        // Don't want to stack this array, because that would force the use of recursion later on


        // At this point, the config info only has uuids...but the cached datarecord array refers
        //  to fields by ids instead.  It's probably faster to run a quick query to create a mapping
        //  linking field id, uuid, and name (for error purposes, if needed), instead of digging
        //  through the cached array using strcmp() a bunch of times
        $query_field_uuids = [];
        if ( is_array($config_info['field_list']) ) {
            foreach ($config_info['field_list'] as $display_order => $value)
                $query_field_uuids[] = $value;
        }
        if ( is_array($config_info['alt_field_list']) ) {
            foreach ($config_info['alt_field_list'] as $replacement_num => $values) {
                foreach ($values as $display_order => $value)
                    $query_field_uuids[] = $value;
            }
        }

        $query = $this->em->createQuery(
           'SELECT df.id, df.fieldUuid, dfm.fieldName
            FROM ODR\AdminBundle\Entity\DataFields df
            LEFT JOIN ODR\AdminBundle\Entity\DataFieldsMeta dfm WITH dfm.dataField = df
            WHERE df.fieldUuid IN (:uuids)
            AND df.deletedAt IS NULL AND dfm.deletedAt IS NULL'
        )->setParameters( ['uuids' => $query_field_uuids] );
        $results = $query->getArrayResult();

        $uuid_mapping = [];
        $datafield_names = [];
        foreach ($results as $result) {
            $id = $result['id'];
            $uuid = $result['fieldUuid'];
            $field_name = $result['fieldName'];

            $uuid_mapping[$id] = $uuid;
            $datafield_names[$id] = $field_name;
        }


        // ----------------------------------------
        // Unfortunately, there doesn't seem to be a better method to actually get the values than to
        //  iterate over every single datafield listed in the plugin's config...if the database was
        //  queried here, it would either have to be done with a massive really slow query like the
        //  one in DatarecordInfoService, or a potentially large number of simple queries...
        $mapping = [];
        foreach ($uuid_mapping as $df_id => $df_uuid) {
            // While the config_prefix attempts to mitigate this, there is a very real possibility
            //  that there are multiple datarecords for each datafield...which results in the
            //  possibility of "multiple values" per datafield...
            $mapping[$df_id] = [];

            // ...so we need to iterate over all records in the cached array and hope we find the
            //  correct/desired value
            foreach ($dr_array as $dr_id => $dr) {
                if ( isset($dr['dataRecordFields'][$df_id]) ) {
                    $drf = $dr['dataRecordFields'][$df_id];
                    if ( isset($drf['shortVarchar']) )
                        $mapping[$df_id][$dr_id] = $drf['shortVarchar'][0]['value'];
                    else if ( isset($drf['mediumVarchar']) )
                        $mapping[$df_id][$dr_id] = $drf['mediumVarchar'][0]['value'];
                    else if ( isset($drf['longVarchar']) )
                        $mapping[$df_id][$dr_id] = $drf['longVarchar'][0]['value'];
                    else if ( isset($drf['longText']) )
                        $mapping[$df_id][$dr_id] = $drf['longText'][0]['value'];
                    else if ( isset($drf['integerValue']) )
                        $mapping[$df_id][$dr_id] = $drf['integerValue'][0]['value'];
                    else if ( isset($drf['decimalValue']) )
                        $mapping[$df_id][$dr_id] = $drf['decimalValue'][0]['original_value'];
                    else if ( isset($drf['datetimeValue']) )
                        $mapping[$df_id][$dr_id] = $drf['datetimeValue'][0]['value'];
                    else if ( isset($drf['radioSelection']) ) {
                        // Because of the config, this shouldn't be a multiple radio/select...
                        foreach ($drf['radioSelection'] as $ro_id => $ro) {
                            $mapping[$df_id][$dr_id] = $ro['radioOption']['optionName'];
                        }
                    }
                }
            }
        }

        // At this point, $mapping could have zero, one, or more than one value for each datafield
        foreach ($mapping as $df_id => $data) {
            if ( count($data) > 1 ) {
                // When there are multiple datarecords with values for this datafield, it means the
                //  "ultimate ancestor" allows multiple descendants of this datafield's datatype

                // e.g. Raman Spectra typically have multiple wavelengths (532nm, 785nm, etc)...if
                //  this entire process is called on the 532nm spectra, then the values for the 785nm
                //  spectra will also be in here.

                // In order for the FileRenamer plugin to work, however, there needs to be at most
                //  one value per datafield.  Fortunately, the "correct" record should be in the list
                //  of previously determined $intermediate_dr_ids, so we can discard the values that
                //  belong to datarecords not in that list
                foreach ($data as $dr_id => $value) {
                    if ( !isset($intermediate_dr_ids[$dr_id]) )
                        unset( $mapping[$df_id][$dr_id] );
                }

                // There shouldn't (?) be more than one datarecord left in $data at this point...
                //  it should either have one entry or be empty...
            }
        }

        // Need to run through the mapping array again...if any issues from the previous loop still
        //  persist, then the plugin can't create filenames from the data.  This could be a config
        //  issue, or could be missing data (field not filled out, or record not linked to)
        $df_values = [];
        foreach ($mapping as $df_id => $data) {
            if ( empty($data) ) {
                // If no datarecord had a value for this datafield, then the filename will be missing
                //  a required part...since the data could legitimately be blank, provide the empty string
//                return "Unable to find a value for the \"".$datafield_names[$df_id]."\" datafield to use for renaming purposes...most likely, the field has no value or an expected record hasn't been linked to.";
                $df_values[$df_id] = '';

                // This typically happens when the field hasn't been filled out, or when the config
                //  tries to pull a value from a linked datarecord...that hasn't actually been linked
            }
            else if ( count($data) > 1 ) {
                // If there are still multiple records with values for this datafield, then it's a
                //  problem with the plugin config...most likely, it's been told to try to find a
                //  value in a linked descendant that permits more than one datarecord to link to it
                return "Found multiple values for the \"".$datafield_names[$df_id]."\" datafield...unable to determine which value to use for renaming the field.  Most likely, the plugin shouldn't be used on this field.";
            }
            else {
                // If there's just one piece of data, then it's slightly easier to flatten the array
                //  at this point...
                foreach ($data as $dr_id => $value)
                    $df_values[$df_id] = $value;

                // ...and also might as well apply one of the regexes to try to prevent illegal
                //  characters in filenames at this point in time
                if ( $config_info['delete_invalid_characters'] === 'yes' ) {
                    // Delete these invalid characters by default
                    $df_values[$df_id] = preg_replace(ValidUtility::FILENAME_ILLEGAL_CHARACTERS_REGEX_A, '', (string) $df_values[$df_id]);
                }
            }
        }

        // Need to determine which values actually go into the filename now
        $values = [];
        // Might need to enforce field lengths
        $field_lengths = $config_info['field_lengths'];
        foreach ($config_info['field_list'] as $display_order => $key) {
            // Attempt to locate the value tied to this uuid
            $value = null;
            $df_id = array_search($key, $uuid_mapping);

            if ( $df_id === false ) {
                // ...if array_search() found nothing, then $key is a string constant...just use that
                $value = $key;
            }
            else {
                // ...otherwise, locate the value for this field in $df_values
                $value = $df_values[$df_id];

                // The value could be blank because there's no data for it...but if that's the case,
                //  then we should attempt to check if there are any alternate values...
                if ( $value === '' && isset($config_info['alt_field_list'][$display_order]) ) {
                    // There are theoretically alternate values for this field...
                    foreach ($config_info['alt_field_list'][$display_order] as $num => $alt_key) {
                        $alt_df_id = array_search($alt_key, $uuid_mapping);
                        if ( $alt_df_id === false ) {
                            // This is a string constant, so it should already be valid for a filename
                            $value = $alt_key;
                            break;
                        }
                        else {
                            // This is a field...
                            if ( $df_values[$alt_df_id] === '' ) {
                                // ...if it's blank, then continue looking
                                continue;
                            }
                            else {
                                // ...otherwise, use the value
                                $value = $df_values[$alt_df_id];
                                break;
                            }
                        }
                    }
                }
            }

            // In order to preserve as much information as possible if the filename is going to get
            //  truncated later...replace periods now, in case the substitution sequence has more
            //  than one character in it
            $value = str_replace(".", $config_info['period_substitute'], $value);
            // Also remove spaces here, if configured
            if ( $config_info['remove_spaces'] === 'yes' )
                $value = str_replace(" ", "", $value);

            // Apply any length restrictions the field has
            if ( isset($field_lengths[$key]) )
                $value = substr($value, 0, $field_lengths[$key]);

            // Store the value by display order
            $values[$display_order] = $value;
        }

        // The base of the new filename is found by imploding all the various pieces together...
        $separator = $config_info['separator'];
        $base_filename = implode($separator, $values);


        // ----------------------------------------
        // NOTE: this is mostly a duplicate of code in EntityMetaModifyService::updateFileMeta()
        // ...unlike that location, which is more of a "last resort" to prevent invalid filenames,
        //  this plugin will skip attempting to save anything it thinks is invalid

        // Need to try to prevent illegal characters in the filenames...
        if ( $config_info['delete_invalid_characters'] === 'yes' ) {
            // Delete these invalid characters by default
            $base_filename = preg_replace(ValidUtility::FILENAME_ILLEGAL_CHARACTERS_REGEX_A, '', $base_filename);
        }
        else {
            // If the user doesn't want any invalid characters deleted...
            if ( preg_match(ValidUtility::FILENAME_ILLEGAL_CHARACTERS_REGEX_A, $base_filename) === 1 )
                // ...then refuse to continue executing the plugin when the filename has them
                return [];
        }

        // ...also try to prevent leading/trailing spaces in the filename...
        $base_filename = trim((string) $base_filename);
        // ...and other various illegal names in both linux and windows...
        if ( preg_match(ValidUtility::FILENAME_ILLEGAL_CHARACTERS_REGEX_B, $base_filename) === 1 )
            return [];
        // ...and filenames starting with a dash are also bad
        if ( str_starts_with($base_filename, '-') )
            return [];


        // ----------------------------------------
        // Now that we've got part of the filename, we need to update every one of the files/images
        //  uploaded to this drf...
        $new_filenames = [];

        foreach ($entities as $entity) {
            /** @var File|Image $entity */
            $id = $entity->getId();
            $uuid = $entity->getUniqueId();

            // ...so that the filename for this file/image entity can be determined
            $new_filenames[$id] = [
                'new_filename' => $base_filename,
                'entity' => $entity,
            ];

            // Determine the latter part of the filename before checking length...
            $filename_append = '';
            if ( $config_info['append_file_uuid'] === 'yes' )
                $filename_append .= $separator.$uuid;
            if ( $config_info['file_extension'] === 'auto' )
                $filename_append .= '.'.$entity->getExt();
            else
                $filename_append .= '.'.$config_info['file_extension'];

            // If the plugin is configured to enforce filename length...
            if ( $config_info['enforce_filename_length'] === 'yes' ) {
                // ...then need to compute the length of the two parts of the new filename
                $filename_len = strlen($new_filenames[$id]['new_filename']);
                $append_len = strlen($filename_append);

                // If the two parts would exceed 255 characters...
                if ( ($filename_len + $append_len) > 255 ) {
                    // ...then truncate the first part of the new filename
                    $new_filenames[$id]['new_filename'] = substr($new_filenames[$id]['new_filename'], 0, (255-$append_len));
                }
            }

            // If the plugin is not configured to enforce filename length, then do nothing here
            // The caller will typically throw an exception or silently refuse to save when the
            //  filename is longer than 255 characters

            // Concatenate the two parts together
            $new_filenames[$id]['new_filename'] = $new_filenames[$id]['new_filename'].$filename_append;

            // If the file's extension is getting overriden, then inform the caller it needs to save
            //  that value too
            if ( $config_info['file_extension'] !== 'auto' )
                $new_filenames[$id]['new_ext'] = $config_info['file_extension'];

            // Actually saving the new names is done by whatever called this function
        }

        return $new_filenames;
    }


    /**
     * Attempts to rename a file/image after it gets fully uploaded by ODR.
     *
     * @param FilePostUploadEvent $event
     *
     * @throws \Exception
     */
    public function onFilePostUpload(FilePostUploadEvent $event)
    {
        // Need these variables defined out here so that the catch block can use them in case
        //  of an error
        $is_event_relevant = false;
        $entity = null;
        $typeclass = null;

        try {
            // Get entities related to the file
            /** @var File|Image $entity */
            $entity = $event->getFile();
            $drf = $entity->getDataRecordFields();
            $datafield = $drf->getDataField();
            $datarecord = $drf->getDataRecord();
            $user = $entity->getCreatedBy();

            $typeclass = $datafield->getFieldType()->getTypeClass();

            // Only care about a file that get uploaded to a field using this plugin...
            $is_event_relevant = self::isEventRelevant($datafield, true);
            if ( $is_event_relevant ) {
                // This file was uploaded to the correct field, so it now needs to be processed
                $this->logger->debug('Want to rename '.$typeclass.' '.$entity->getId().' "'.$entity->getOriginalFileName().'"...', [self::class, 'onFilePostUpload()', $typeclass.' '.$entity->getId()]);

                // ----------------------------------------
                // Determine what the new filename should be
                $ret = self::getNewFilenames($drf);
                if ( is_array($ret) ) {
                    // ...and after we find the correct name for the newly uploaded file/image...
                    if ( !isset($ret[$entity->getId()]) )
                        throw new ODRException('FileRenamerPlugin::onFilePostUpload() unable to find new filename for '.$typeclass.' '.$entity->getId(), 0x08fc0ad3);
                    $data = $ret[$entity->getId()];
                    $new_filename = $data['new_filename'];

                    if ( strlen((string) $new_filename) <= 255 ) {
                        $this->logger->debug('...renaming '.$typeclass.' '.$entity->getId().' to "'.$new_filename.'"...', [self::class, 'onFilePostUpload()', $typeclass.' '.$entity->getId()]);

                        // If the plugin is enforcing a particular file extension...
                        $old_ext = $new_ext = null;
                        if ( isset($data['new_ext']) ) {
                            // ...then need to update both values involving the extension inside
                            //  the File entity
                            $old_ext = $entity->getExt();
                            $new_ext = $data['new_ext'];
                            $entity->setExt($new_ext);

                            $new_localfilename = str_replace('.'.$old_ext, '.'.$new_ext, $entity->getLocalFileName());
                            $entity->setLocalFileName($new_localfilename);

                            $this->em->persist($entity);
                        }

                        // The new filename can now be saved in the database
                        $props = ['original_filename' => $new_filename];
                        if ($typeclass === 'File')
                            $this->entity_modify_service->updateFileMeta($user, $entity, $props);
                        else
                            $this->entity_modify_service->updateImageMeta($user, $entity, $props);

                        // If the plugin is enforcing a particular file extension, and it actually
                        //  did something...
                        if ( !is_null($new_ext) && $old_ext !== $new_ext ) {
                            // ...then the file stored in the non-web-accessible space (and possibly
                            //  the symlink) need to be renamed
                            $this->odr_file_service->changeExistingFileExtension($entity, $old_ext, $new_ext);
                        }


                        // ----------------------------------------
                        // The change from a "FilePreEncrypt" to a "FilePostUpload" event means this
                        //  handler now has to dispatch events of its own
                        try {
                            $event = new DatafieldModifiedEvent($datafield, $user);
                            $this->event_dispatcher->dispatch($event, DatafieldModifiedEvent::NAME);
                        }
                        catch (\Exception $e) {
//                            if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                                throw $e;
                        }

                        try {
                            // Do NOT mark the record as updated in the database after encryption
                            //  finished...stuff was already marked as updated when the initial upload
                            //  was completed
                            $event = new DatarecordModifiedEvent($datarecord, $user, false);
                            $this->event_dispatcher->dispatch($event, DatarecordModifiedEvent::NAME);
                        }
                        catch (\Exception $e) {
//                            if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                                throw $e;
                        }
                    }
                    else {
                        $this->logger->debug('-- (ERROR) unable to save new filename "'.$new_filename.'" for '.$typeclass.' '.$entity->getId().' because it exceeds 255 characters', [self::class, 'onFilePostUpload()', $typeclass.' '.$entity->getId()]);
                    }
                }
                else {
                    // ...if getNewFilenames() returns null, then there's some unrecoverable problem
                    //  that prevents the file/image from being renamed
                    $this->logger->debug('-- (ERROR) unable to rename '.$typeclass.' '.$entity->getId().'...', [self::class, 'onFilePostUpload()', $typeclass.' '.$entity->getId()]);

                    // Regardless of the reason why there's a problem, this plugin can't fix it
                    // As such, nothing should be done
                    throw new \Exception($ret);
                }
            }
        }
        catch (\Exception $e) {
            // Can't really display the error to the user yet, but can log it...
            $this->logger->debug('-- (ERROR) '.$e->getMessage(), [self::class, 'onFilePostUpload()', $typeclass.' '.$entity->getId()]);

            // DO NOT want to rethrow the error here...if this subscriber "exits with error", then
            //  any additional subscribers won't run either
        }
        finally {
            // Would prefer if these happened regardless of success/failure...
            if ( $is_event_relevant )
                $this->logger->debug('finished rename attempt for '.$typeclass.' '.$entity->getId(), [self::class, 'onFilePostUpload()', $typeclass.' '.$entity->getId()]);
        }
    }


    /**
     * Does the work of renaming files/images as part of a MassEdit event
     *
     * @param MassEditTriggerEvent $event
     *
     * @throws \Exception
     */
    public function onMassEditTrigger(MassEditTriggerEvent $event)
    {
        // Need these variables defined out here so that the catch block can use them in case
        //  of an error
        $is_event_relevant = false;
        $typeclass = null;

        try {
            // Get entities related to the event
            $drf = $event->getDataRecordFields();
            $datafield = $drf->getDataField();
            $datarecord = $drf->getDataRecord();
            $user = $event->getUser();

            // Only care about a file that get changed in a field using this plugin...
            $is_event_relevant = self::isEventRelevant($datafield, false);
            if ( $is_event_relevant ) {
                // Load all files/images uploaded to this field
                $typeclass = $datafield->getFieldType()->getTypeClass();

                $tmp = null;
                if ( $typeclass === 'File' ) {
                    $query = $this->em->createQuery(
                       'SELECT f
                        FROM ODR\AdminBundle\Entity\File f
                        WHERE f.dataRecordFields = :drf
                        AND f.deletedAt IS NULL'
                    )->setParameters( ['drf' => $drf->getId()] );
                    $tmp = $query->getResult();
                }
                else {
                    $query = $this->em->createQuery(
                       'SELECT i
                        FROM ODR\AdminBundle\Entity\Image i
                        WHERE i.dataRecordFields = :drf AND i.original = 1
                        AND i.deletedAt IS NULL'
                    )->setParameters( ['drf' => $drf->getId()] );
                    $tmp = $query->getResult();
                }

                // There could be nothing uploaded to the field, or there could be multiple files/images
                /** @var File[]|Image[] $tmp */
                $entities = [];
                foreach ($tmp as $num => $entity)
                    $entities[ $entity->getId() ] = $entity;
                /** @var File[]|Image[] $entities */

                // This file was uploaded to the correct field, so it now needs to be processed
                $this->logger->debug('Want to rename the '.$typeclass.'s in datafield '.$datafield->getId().' datarecord '.$datarecord->getId().'...', [self::class, 'onMassEditTrigger()', 'drf '.$drf->getId()]);


                // ----------------------------------------
                // Like the FilePostUpload Event, need to figure out the relevant information to be
                //  able to rename the files/images...
                $ret = self::getNewFilenames($drf);
                $extension_changes = [];

                if ( is_array($ret) ) {
                    foreach ($ret as $entity_id => $data) {
                        // ...so for each file/image uploaded to the datafield...
                        /** @var File|Image $entity */
                        $entity = $data['entity'];
                        $new_filename = $data['new_filename'];

                        // ...if the filename changed...
                        if ( $new_filename !== $entity->getOriginalFileName() ) {
                            // ...and it's not too long...
                            if ( strlen((string) $new_filename) <= 255 ) {
                                // ...then the file/image needs to get renamed
                                $changes_made = true;
                                $this->logger->debug('-- renaming '.$typeclass.' '.$entity_id.' from "'.$entity->getOriginalFileName().'" to "'.$new_filename.'"', [self::class, 'onMassEditTrigger()']);

                                // If the plugin is enforcing a particular file extension...
                                if ( isset($data['new_ext']) ) {
                                    // ...then need to update both values involving the extension inside
                                    //  the File entity
                                    $old_ext = $entity->getExt();
                                    $new_ext = $data['new_ext'];
                                    $extension_changes[] = ['old' => $old_ext, 'new' => $new_ext, 'entity' => $entity];
                                    $entity->setExt($new_ext);

                                    $new_localfilename = str_replace('.'.$old_ext, '.'.$new_ext, $entity->getLocalFileName());
                                    $entity->setLocalFileName($new_localfilename);

                                    $this->em->persist($entity);
                                }

                                // The new filename can now be saved in the database
                                $props = ['original_filename' => $new_filename];
                                if ($typeclass === 'File')
                                    $this->entity_modify_service->updateFileMeta($user, $entity, $props, true);  // delay flush
                                else
                                    $this->entity_modify_service->updateImageMeta($user, $entity, $props, true);
                            }
                            else {
                                $this->logger->debug('-- (ERROR) unable to save new filename "'.$new_filename.'" for '.$typeclass.' '.$entity_id.' because it exceeds 255 characters', [self::class, 'onMassEditTrigger()']);
                            }
                        }
                        else {
                            $this->logger->debug('...no need to rename '.$typeclass.' '.$entity_id.' in datafield '.$datafield->getId().' datarecord '.$datarecord->getId(), [self::class, 'onMassEditTrigger()']);
                        }
                    }

                    // Now that the files/images are named correctly, flush the changes
                    $this->em->flush();

                    // Have to trigger any file extension change after the flush...if this took place
                    //  before the flush, and an exception happened, then the database would get
                    //  rolled back...but the extension change in the filesystem would remain, and
                    //  the file would no longer be accessible from inside ODR
                    foreach ($extension_changes as $change) {
                        $old_ext = $change['old'];
                        $new_ext = $change['new'];
                        $entity = $change['entity'];

                        if ( $old_ext !== $new_ext ) {
                            // ...the file stored in the non-web-accessible space (and possibly
                            //  the symlink) need to be renamed
                            $this->odr_file_service->changeExistingFileExtension($entity, $old_ext, $new_ext);
                        }
                    }
                }
                else {
                    // ...if getNewFilenames() returns null, then there's some unrecoverable problem
                    //  that prevents the file from being renamed
                    $this->logger->debug('-- (ERROR) unable to rename the '.$typeclass.'s...', [self::class, 'onMassEditTrigger()', 'drf '.$drf->getId()]);

                    // Regardless of the reason why there's a problem, this plugin can't fix it
                    // As such, nothing should be done
                    throw new \Exception($ret);
                }
            }
        }
        catch (\Exception $e) {
            // Can't really display the error to the user yet, but can log it...
            $this->logger->debug('-- (ERROR) '.$e->getMessage(), [self::class, 'onMassEditTrigger()', 'drf '.$drf->getId()]);

            // DO NOT want to rethrow the error here...if this subscriber "exits with error", then
            //  any additional subscribers won't run either
        }
        finally {
            // Would prefer if these happened regardless of success/failure...
            if ( $is_event_relevant )
                $this->logger->debug('finished rename attempt for the '.$typeclass.'s in datafield '.$datafield->getId().' datarecord '.$datarecord->getId(), [self::class, 'onMassEditTrigger()', 'drf '.$drf->getId()]);

            // Don't need to clear caches here, since the mass update process will always do it
        }
    }


    /**
     * Returns an array of HTML strings for each RenderPluginOption in this RenderPlugin that needs
     * to use custom HTML in the RenderPlugin settings dialog.
     *
     * @param ODRUser $user                                     The user opening the dialog
     * @param boolean $is_datatype_admin                        Whether the user is able to make changes to this RenderPlugin's config
     * @param RenderPlugin $render_plugin                       The RenderPlugin in question
     * @param DataType $datatype                                The relevant datatype if this is a Datatype Plugin, otherwise the Datatype of the given Datafield
     * @param DataFields|null $datafield                        Will be null unless this is a Datafield Plugin
     * @param RenderPluginInstance|null $render_plugin_instance Will be null if the RenderPlugin isn't in use
     * @return string[]
     */
    public function getRenderPluginOptionsOverride($user, $is_datatype_admin, $render_plugin, $datatype, $datafield = null, $render_plugin_instance = null)
    {
        $custom_rpo_html = [];
        foreach ($render_plugin->getRenderPluginOptionsDef() as $rpo) {
            // This plugin currently has several options, but only "field_list" needs to use a
            //  custom render for the dialog...
            /** @var RenderPluginOptionsDef $rpo */
            if ( $rpo->getUsesCustomRender() ) {
                // This is the "field_list" option...for this plugin, we need to figure out which
                //  fields are available first...
                $available_configurations = self::getAvailableConfigurations($datafield);
                $available_prefixes = $available_configurations['prefixes'];
                $available_fields = $available_configurations['name_data'];
                $allowed_datatypes = $available_configurations['allowed_datatypes'];

                // ...and also need to figure out what the current config is if possible...
                $current_plugin_config = self::getCurrentPluginConfig($datafield);
                $current_prefix = '';
                if ( isset($current_plugin_config['prefix']) )
                    $current_prefix = $current_plugin_config['prefix'];

                $field_list = '';
                if ( isset($current_plugin_config['field_list']) )
                    $field_list = $current_plugin_config['field_list'];
                $alt_field_list = '';
                if ( isset($current_plugin_config['alt_field_list']) )
                    $alt_field_list = $current_plugin_config['alt_field_list'];
                $field_lengths = $current_plugin_config['field_lengths'];

                // ...to create a mapping from "df_uuid" => "df_name"...
                $uuid_mapping = self::getUUIDMapping($available_fields, $field_list, $alt_field_list);

                // ...which allows a template to be rendered
                $custom_rpo_html[$rpo->getId()] = $this->templating->render(
                    '@ODROpenRepositoryGraph/Base/FileRenamer/plugin_settings_dialog_field_list_override.html.twig',
                    [
                        'rpo_id' => $rpo->getId(),

                        'available_prefixes' => $available_prefixes,
                        'available_fields' => $available_fields,
                        'current_prefix' => $current_prefix,

                        'field_list' => $field_list,
                        'alt_field_list' => $alt_field_list,
                        'field_lengths' => $field_lengths,

                        'allowed_datatypes' => $allowed_datatypes,

                        'uuid_mapping' => $uuid_mapping,
                    ]
                );
            }
        }

        // As a side note, the plugin settings dialog does no logic to determine which options should
        //  have custom rendering...it's solely determined by the contents of the array returned by
        //  this function.  As such, there's no validation whatsoever
        return $custom_rpo_html;
    }


    /**
     * Slightly easier to get a field_uuid => field_name mapping if it's off in its own function...
     *
     * @param array $available_fields
     * @param array $field_list Will be a string if no fields are set
     * @param array $alt_field_list Will be a string if no fields are set
     * @return array
     */
    private function getUUIDMapping($available_fields, $field_list, $alt_field_list)
    {
        $fields_in_use = [];
        if ( is_array($field_list) ) {
            foreach ($field_list as $display_order => $value)
                $fields_in_use[$value] = 1;
        }
        if ( is_array($alt_field_list) ) {
            foreach ($alt_field_list as $display_order => $alternates) {
                foreach ($alternates as $alternate_order => $value)
                    $fields_in_use[$value] = 1;
            }
        }

        $uuid_mapping = [];
        foreach ($available_fields as $dt_id => $dt_data) {
            foreach ($dt_data['fields'] as $df_id => $df_data) {
                $df_uuid = $df_data['uuid'];
                if ( isset($fields_in_use[$df_uuid]) )
                    $uuid_mapping[$df_uuid] = $df_data['name'];
            }
        }

        return $uuid_mapping;
    }


    /**
     * @inheritDoc
     */
    public function getMassEditOverrideFields($render_plugin_instance)
    {
        if ( !isset($render_plugin_instance['renderPluginMap']) )
            throw new ODRException('Invalid plugin config');

        // Since this is a datafield plugin, there will only be the one datafield...want it to
        //  always display this option
        foreach ($render_plugin_instance['renderPluginMap'] as $rpf_name => $rpf) {
            return [
                $rpf['id']
            ];
        }

        return [];
    }


    /**
     * @inheritDoc
     */
    public function getMassEditTriggerFields($render_plugin_instance)
    {
        // This datafield plugin does not care whether the user entered a value or not...the plugin's
        //  activation is independent of the user changing public status of the file/image field
        $trigger_fields = [];
        foreach ($render_plugin_instance['renderPluginMap'] as $rpf_name => $rpf) {
            // Since this is a datafield plugin, it only has one entry in renderPluginMap
            $trigger_fields[ $rpf['id'] ] = true;
        }

        return $trigger_fields;
    }
}
