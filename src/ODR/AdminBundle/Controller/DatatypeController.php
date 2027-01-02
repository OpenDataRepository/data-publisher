<?php

/**
 * Open Data Repository Data Publisher
 * DataType Controller
 * (C) 2015 by Nathan Stone (nate.stone@opendatarepository.org)
 * (C) 2015 by Alex Pires (ajpires@email.arizona.edu)
 * Released under the GPLv2
 *
 * The DataType controller handles creation and editing (most)
 * properties of datatypes.  Deletion is handled in DisplayTemplate.
 * It also handles rendering the pages that allow the user to design
 * datatypes, or modify datarecords of each datatype.
 *
 */

namespace ODR\AdminBundle\Controller;

// Entities
use ODR\AdminBundle\Entity\DataType;
use ODR\AdminBundle\Entity\DataTypeMeta;
use ODR\OpenRepository\UserBundle\Entity\User as ODRUser;
// Events
use ODR\AdminBundle\Component\Event\DatarecordCreatedEvent;
use ODR\AdminBundle\Component\Event\DatatypeCreatedEvent;
use ODR\AdminBundle\Component\Event\DatatypeModifiedEvent;
// Exceptions
use ODR\AdminBundle\Exception\ODRBadRequestException;
use ODR\AdminBundle\Exception\ODRException;
use ODR\AdminBundle\Exception\ODRForbiddenException;
use ODR\AdminBundle\Exception\ODRNotFoundException;
// Forms
use ODR\AdminBundle\Form\UpdateDatatypePropertiesForm;
use ODR\AdminBundle\Form\CreateDatatypeForm;
// Services
use ODR\AdminBundle\Component\Service\CacheService;
use ODR\AdminBundle\Component\Service\CloneMasterDatatypeService;
use ODR\AdminBundle\Component\Service\DatabaseInfoService;
use ODR\AdminBundle\Component\Service\DatatreeInfoService;
use ODR\AdminBundle\Component\Service\DatatypeCreateService;
use ODR\AdminBundle\Component\Service\EntityCreationService;
use ODR\AdminBundle\Component\Service\ODRRenderService;
use ODR\AdminBundle\Component\Service\ODRUserGroupMangementService;
use ODR\AdminBundle\Component\Service\PermissionsManagementService;
use ODR\AdminBundle\Component\Service\ThemeInfoService;
use ODR\AdminBundle\Component\Service\UUIDService;
use ODR\AdminBundle\Component\Utility\UserUtility;
use ODR\OpenRepository\UserBundle\Component\Service\ODRUserManager as UserManager;
// Symfony
use Doctrine\ORM\EntityManager;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;


class DatatypeController extends ODRCustomController
{

    public function __construct(
        $clone_theme_service,
        $database_info_service,
        $datarecord_info_service,
        $datatree_info_service,
        $entity_meta_modify_service,
        $render_service,
        $tab_helper_service,
        $permissions_management_service,
        $table_theme_helper_service,
        $theme_info_service,
        $search_service,
        $search_key_service,
        private readonly CacheService $cache_service,
        private readonly DatatypeCreateService $datatype_create_service,
        private readonly EntityCreationService $entity_creation_service,
        private readonly ODRUserGroupMangementService $user_group_management_service,
        private readonly UUIDService $uuid_service
    ) {
        parent::__construct($clone_theme_service, $database_info_service, $datarecord_info_service, $datatree_info_service, $entity_meta_modify_service, $render_service, $tab_helper_service, $permissions_management_service, $table_theme_helper_service, $theme_info_service, $search_service, $search_key_service);
    }

    /**
     * Update the database properties metadata and database metadata
     * to reflect the updated database name.
     *
     * Also updates metadata for all datatypes in the template set.
     *
     * @param int $datatype_id
     * @param Request $request
     *
     * @return Response
     */
    public function update_propertiesAction($datatype_id, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = 'html';
        $return['d'] = [];

        try {
            // Grab necessary objects
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var PermissionsManagementService $permissions_service */
            $permissions_service = $this->permissions_management_service;
            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');

            // Don't need to verify permissions, firewall won't let this action be called unless user is admin
            /** @var ODRUser $user */
            $user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            // Create new DataType form
            $submitted_data = new DataTypeMeta();
            $form = $this->createForm(UpdateDatatypePropertiesForm::class, $submitted_data);

            $form->handleRequest($request);

            if ($form->isSubmitted()) {
                if ($form->isValid()) {
                    // Get datatype by looking up meta ...
                    $repo_datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType');

                    /** @var DataType $datatype */
                    $datatype = $repo_datatype->find($datatype_id);

                    // This is a properties database - it should have metadata_for
                    if($datatype->getMetadataFor() == null) {
                        throw new ODRException('Incorrect datatype.  Must be properties datatype.');
                    }

                    $datatype_array = $repo_datatype->findBy(['template_group' => $datatype->getTemplateGroup()]);

                    /** @var DataType $dt */
                    foreach($datatype_array as $dt) {

                        // Must be admin to update the related metadata
                        if($permissions_service->isDatatypeAdmin($user, $dt)) {
                            $metadata = $dt->getDataTypeMeta();
                            $new_meta = clone $metadata;

                            $new_meta->setCreated(new \DateTime());
                            $new_meta->setUpdated(new \DateTime());
                            $new_meta->setCreatedBy($user);
                            $new_meta->setUpdatedBy($user);

                            if($dt->getUniqueId() == $dt->getTemplateGroup()) {
                                // This is the actual datatype
                                $new_meta->setLongName($submitted_data->getLongName());
                                $new_meta->setDescription($submitted_data->getDescription());
                            }
                            elseif($dt->getMetadataFor() !== null) {
                                // This is the datatype properties
                                $new_meta->setLongName($submitted_data->getLongName());
                                $new_meta->setDescription($submitted_data->getDescription());
                            }
                            else {
                                $new_meta->setLongName($submitted_data->getLongName() . " - " . $new_meta->getShortName());
                            }


                            // Save and commit
                            $em->persist($new_meta);
                            $em->remove($metadata);
                            $em->flush();
                        }
                    }

                    // Need to create a form for editing datatype metadata
                    // Should edit the properties type and the datatype itself...
                    $em->refresh($datatype);
                    $new_datatype_meta = $datatype->getDataTypeMeta();
                    $params = [
                        'form_settings' => [
                        ]
                    ];
                    $form = $this->createForm(UpdateDatatypePropertiesForm::class, $new_datatype_meta, $params);

                    $html = $templating->render(
                        '@ODRAdmin/Datatype/update_datatype_properties_form.html.twig',
                        [
                            'datatype' => $datatype,
                            'form' => $form->createView(),
                        ]
                    );

                    $return['d'] = [
                        'datatype_id' => $datatype->getId(),
                        'html' => $html,
                    ];
                }
            }
        }
        catch (\Exception $e) {
            $source = 0x28381af2;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }

        $response = new Response(json_encode($return));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }


    /**
     * Redirects to the datatype's metadata entry, creating a datarecord for that purpose if it
     * doesn't already exist.
     *
     * @param $datatype_id
     * @param int $wizard
     * @param Request $request
     *
     * @return Response
     */
    public function propertiesAction($datatype_id, $wizard, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var EntityCreationService $entity_create_service */
            $entity_create_service = $this->entity_creation_service;
            /** @var ODRRenderService $odr_render_service */
            $odr_render_service = $this->render_service;
            /** @var PermissionsManagementService $permissions_service */
            $permissions_service = $this->permissions_management_service;
            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');

            /** @var DataType $datatype */
            $datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType')->find($datatype_id);
            if ($datatype == null)
                throw new ODRNotFoundException('Datatype');

            /** @var ODRUser $user */
            $user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            // ----------------------------------------
            // Check if this is a master template based datatype that is still in the creation process...
            // TODO Change the checker to re-route to landing when complete? not sure
            if ($datatype->getSetupStep() == DataType::STATE_CLONE_FAIL) {
                throw new ODRException('Cloning failure, please contact the ODR team');
            }
            else if ($datatype->getSetupStep() == DataType::STATE_INITIAL && $datatype->getMasterDataType() != null) {
                // The database is still in the process of being created...return the HTML for the page that'll periodically check for progress
                $return['t'] = "html";
                $return['d'] = [
                    'html' => $templating->render(
                        '@ODRAdmin/Datatype/create_status_checker.html.twig',
                        [
                            "datatype" => $datatype
                        ]
                    )
                ];
            }
            else {

                $properties_datatype = null;
                if ( !is_null($datatype->getMetadataDatatype()) ) {
                    // If this is a regular datatype, load its metadata datatype
                    $properties_datatype = $datatype->getMetadataDatatype();
                }
                else if ( !is_null($datatype->getMetadataFor()) ) {
                    // This is already a metadata datatype
                    $properties_datatype = $datatype;
                }
                else {
                    // TODO - how to handle a datatype without a metadata entry
                    throw new ODRException('This datatype does not have a metadata entry');
                }

                // Ensure user has admin permissions to both the datatype and its metadata datatype
                if (!$permissions_service->isDatatypeAdmin($user, $datatype))
                    throw new ODRForbiddenException();
                if (!$permissions_service->isDatatypeAdmin($user, $properties_datatype))
                    throw new ODRForbiddenException();


                // Retrieve what should be the first and only datarecord...
                $results = $em->getRepository('ODR\AdminBundle\Entity\DataRecord')->findBy(
                    [
                        'dataType' => $properties_datatype->getId()
                    ]
                );

                if ( count($results) == 0 ) {
                    // A metadata datarecord doesn't exist...create one
                    $datarecord = $entity_create_service->createDatarecord($user, $properties_datatype);

                    // This is wrapped in a try/catch block because any uncaught exceptions will abort
                    //  creation of the new metadata datarecord...
                    try {
                        // NOTE - $dispatcher is an instance of \Symfony\Component\Event\EventDispatcher in prod mode,
                        //  and an instance of \Symfony\Component\Event\Debug\TraceableEventDispatcher in dev mode
                        /** @var EventDispatcherInterface $event_dispatcher */
                        $dispatcher = $this->container->get('event_dispatcher');
                        $event = new DatarecordCreatedEvent($datarecord, $user, null);
                        $dispatcher->dispatch($event, DatarecordCreatedEvent::NAME);
                    }
                    catch (\Exception) {
                        // ...don't want to rethrow the error since it'll interrupt everything after
                        //  this event.  In this case, a datarecord gets created, but the rest of
                        //  the values aren't saved and the provisioned flag never gets changed to
                        //  "false"...leaving the datarecord in a state that the user can't view/edit
//                        if ( $this->getParameter('kernel.environment') === 'dev' )
//                            throw $e;
                    }

                    // Don't need to do anything else to the metadata datarecord, immediately
                    //  remove provisioned flag
                    $datarecord->setProvisioned(false);
                    $em->flush();
                }
                else {
                    $datarecord = $results[0];
                }


                // ----------------------------------------
                // Render the required version of the page
                $edit_html = $odr_render_service->getEditHTML($user, $datarecord);

                // Need to create a form for editing datatype metadata
                // Should edit the properties type and the datatype itself...
                $new_datatype_data = $properties_datatype->getDataTypeMeta();
                $params = [
                    'form_settings' => []
                ];
                $form = $this->createForm(UpdateDatatypePropertiesForm::class, $new_datatype_data, $params);

                // $redirect_path = $router->generate('odr_record_edit', array('datarecord_id' => 0));
                $redirect_path = '';
                $datatype_permissions = $permissions_service->getDatatypePermissions($user);

                $record_header_html = $templating->render(
                    '@ODRAdmin/Edit/properties_edit_header.html.twig',
                    [
                        'datatype_permissions' => $datatype_permissions,
                        'datarecord' => $datarecord,
                        'datatype' => $datatype,

                        // values used by search_header.html.twig
                        'redirect_path' => $redirect_path,
                    ]
                );

                $html = $templating->render(
                    '@ODRAdmin/Datatype/properties.html.twig',
                    [
                        'wizard' => $wizard,
                        'datatype' => $datatype,
                        'user' => $user,
                        'form' => $form->createView(),
                        'edit_html' => $edit_html
                    ]
                );

                $return['d'] = [
                    'datatype_id' => $datatype->getId(),
                    'html' => $record_header_html . $html,
                ];
            }
        }
        catch (\Exception $e) {
            $source = 0x5ae7d1e5;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }

        $response = new Response(json_encode($return));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }


    /**
     * Renders and returns the HTML for a datatype's "landing" page...has links for administration
     * and for listing related datatypes.
     *
     * @param integer $datatype_id
     * @param Request $request
     *
     * @return Response
     */
    public function landingAction($datatype_id, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var DatabaseInfoService $database_info_service */
            $database_info_service = $this->database_info_service;
            /** @var DatatreeInfoService $datatree_info_service */
            $datatree_info_service = $this->datatree_info_service;
            /** @var PermissionsManagementService $permissions_service */
            $permissions_service = $this->permissions_management_service;
            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');


            /** @var DataType $datatype */
            $datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType')->find($datatype_id);
            if ($datatype == null)
                throw new ODRNotFoundException('Datatype');
            $grandparent_datatype = $datatype->getGrandparent();

            /** @var ODRUser $user */
            $user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            // ----------------------------------------
            // Check if this is a master template based datatype that is still in the creation process...
            // TODO Change the checker to re-route to landing when complete? not sure
            if ($datatype->getSetupStep() == DataType::STATE_CLONE_FAIL) {
                throw new ODRException('Cloning failure, please contact the ODR team');
            }
            else if ($datatype->getSetupStep() == DataType::STATE_INITIAL && $datatype->getMasterDataType() != null) {
                // The database is still in the process of being created...return the HTML for the page that'll periodically check for progress
                $return['t'] = "html";
                $return['d'] = [
                    'html' => $templating->render(
                        '@ODRAdmin/Datatype/create_status_checker.html.twig',
                        [
                            "datatype" => $datatype
                        ]
                    )
                ];
            }
            else {
                // Ensure user has permissions to be doing this
                if ( !$permissions_service->canViewDatatype($user, $datatype) )
                    throw new ODRForbiddenException();

                $datatype_permissions = $permissions_service->getDatatypePermissions($user);


                // ----------------------------------------
                // Need to locate all datatypes that link to the requested datatype
                $datatree_array = $datatree_info_service->getDatatreeArray();
                $linked_ancestors = $datatree_info_service->getLinkedAncestors( [$grandparent_datatype->getId()], $datatree_array );

                // Need to also locate every linked descendants...first step is to get all children
                //  of this datatype
                $child_descendants = $datatree_info_service->getChildDescendants( [$grandparent_datatype->getId()], $datatree_array, true);
                // ...and then combine those ids with the requested datatype...
                $tmp = array_merge([$grandparent_datatype->getId()], $child_descendants);
                // ...so that all linked datatypes can be located
                $linked_descendants = $datatree_info_service->getLinkedDescendants( $tmp, $datatree_array, true );

                // Combine the arrays of both the ancestors and the descendants...
                $linked_datatypes = array_merge($linked_ancestors, $linked_descendants);
                // ...so basic information about all of them can be loaded from the database
                $query = $em->createQuery(
                   'SELECT dt, dtm, partial gp.{id}, md, mf, dt_cb, dt_ub
                    FROM ODR\AdminBundle\Entity\DataType AS dt
                    LEFT JOIN dt.dataTypeMeta AS dtm
                    LEFT JOIN dt.grandparent AS gp
                    LEFT JOIN dt.metadata_datatype AS md
                    LEFT JOIN dt.metadata_for AS mf
                    LEFT JOIN dt.createdBy AS dt_cb
                    LEFT JOIN dt.updatedBy AS dt_ub
                    WHERE dt.setup_step IN (:setup_steps)
                    AND (dt.template_group LIKE :template_group OR dt.id IN (:linked_datatypes))
                    AND dt.deletedAt IS NULL AND dtm.deletedAt IS NULL AND gp.deletedAt IS NULL'
                )->setParameters(
                    [
                        'template_group' => $datatype->getTemplateGroup(),
                        'linked_datatypes' => $linked_datatypes,
                        'setup_steps' => DataType::STATE_VIEWABLE
                    ]
                );
                // AND dt.is_master_type = (:is_master_type)
                // 'is_master_type' => $is_master_type

                $results = $query->getArrayResult();

                $datatypes = [];
                foreach ($results as $result) {
                    $dt_id = $result['id'];

                    $dt = $result;
                    $dt['dataTypeMeta'] = $result['dataTypeMeta'][0];
                    $dt['createdBy'] = UserUtility::cleanUserData($result['createdBy']);
                    $dt['updatedBy'] = UserUtility::cleanUserData($result['updatedBy']);
                    if (isset($result['metadata_datatype']) && count($result['metadata_datatype']) > 0) {
                        // $dt['metadata_datatype']['dataTypeMeta'] = $result['metadata_datatype']['dataTypeMeta'][0];
                        $dt['metadata_datatype'] = $result['metadata_datatype'];
                    }
                    if (isset($result['metadata_for']) && count($result['metadata_for']) > 0) {
                        $dt['metadata_for'] = $result['metadata_for'];
                    }

                    // TODO - why was this data loaded?  it wasn't used in the twig files...
//                    $dt['associated_datatypes'] = $datatree_info_service->getAssociatedDatatypes(array($dt_id));
                    $datatypes[$dt_id] = $dt;
                }


                // ----------------------------------------
                // Determine how many datarecords the user has the ability to view for each datatype
                $datatype_ids = array_keys($datatypes);
                $related_metadata = $database_info_service->getDatarecordCounts($datatype_ids, $datatype_permissions);

                // Only want to display recent changes for the top-level datatypes...
                $datatype_names = [];
                foreach ($datatypes as $dt_id => $dt) {
                    if ( $dt['id'] === $dt['grandparent']['id'] ) {
                        // ...don't want to display changes for the metadata datatypes
                        if ( is_null($dt['metadata_for']) )
                            $datatype_names[$dt_id] = $dt['dataTypeMeta']['shortName'];
                    }
                }

                // Build the graphs for each of the top-level datatypes
                $dashboard_graphs = self::getDashboardGraphs($em, $datatype_names, $datatype_permissions);


                // ----------------------------------------
                // Render the required version of the page
                $html = $templating->render(
                    '@ODRAdmin/Datatype/landing.html.twig',
                    [
                        'user' => $user,
                        'initial_datatype_id' => $datatype->getId(),
                        'datatype_permissions' => $datatype_permissions,
                        'related_datatypes' => $datatypes,
                        'related_metadata' => $related_metadata,
                        'odr_wordpress_integrated' => $this->getParameter('odr_wordpress_integrated'),
                        'site_baseurl' => $this->getParameter('site_baseurl'),
                        'wordpress_site_baseurl' => $this->getParameter('wordpress_site_baseurl'),
                        'dashboard_graphs' => $dashboard_graphs,
                    ]
                );

                $return['d'] = [
                    'datatype_id' => $datatype->getId(),
                    'html' => $html,
                ];
            }
        }
        catch (\Exception $e) {
            $source = 0x74c7b210;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }

        $response = new Response(json_encode($return));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }


    /**
     * Recalculates the dashboard blurb for a specified datatype.  Caching barely speeds this up.
     *
     * @param EntityManager $em
     * @param array $graph_datatypes
     * @param array $datatype_permissions
     *
     * @return string
     */
    private function getDashboardGraphs($em, $graph_datatypes, $datatype_permissions)
    {
        /** @var CacheService $cache_service */
        $cache_service = $this->cache_service;
        /** @var \Twig\Environment $templating */
        $templating = $this->container->get('twig');

        $conn = $em->getConnection();

        $graph_str = '';
        foreach ($graph_datatypes as $dt_id => $dt_name) {
            $str = $cache_service->get('dashboard_'.$dt_id);
            if ( $str === false || $str === ''  ) {
                // Going to need to run queries to figure out these values...
                $created = [];
                $total_created = 0;
                $updated = [];
                $total_updated = 0;

                // Going to need to know whether the user can view non-public datarecords in order
                //  to calculate the correct values...
                $can_view_datarecord = false;
                if ( isset($datatype_permissions[$dt_id])
                    && isset($datatype_permissions[$dt_id]['dr_view'])
                ) {
                    $can_view_datarecord = true;
                }

                for ($i = 1; $i <= 6; $i++) {
                    // Created...
                    $query_str = '';
                    if ( $can_view_datarecord ) {
                        $query_str =
                           'SELECT COUNT(*) AS dr_count
                            FROM odr_data_record dr
                            WHERE dr.data_type_id = '.$dt_id.'
                            AND dr.created >= DATE_SUB(NOW(), INTERVAL '.($i).'*7 DAY)
                            AND dr.created < DATE_SUB(NOW(), INTERVAL '.($i - 1).'*7 DAY)
                            AND dr.deletedAt IS NULL';
                    }
                    else {
                        $query_str =
                           'SELECT COUNT(*) AS dr_count
                            FROM odr_data_record dr
                            JOIN odr_data_record_meta drm ON drm.data_record_id = dr.id
                            WHERE dr.data_type_id = '.$dt_id.' AND drm.public_date != "2200-01-01 00:00:00"
                            AND dr.created >= DATE_SUB(NOW(), INTERVAL '.($i).'*7 DAY)
                            AND dr.created < DATE_SUB(NOW(), INTERVAL '.($i - 1).'*7 DAY)
                            AND dr.deletedAt IS NULL AND drm.deletedAt IS NULL';
                    }

                    $result = $conn->executeQuery($query_str);
                    $results = $result->fetchAllAssociative();

                    $num = $results[0]['dr_count'];
                    $total_created += $num;
                    $created[] = $num;

                    // Updated...
                    if ( $can_view_datarecord ) {
                        $query_str =
                           'SELECT COUNT(*) AS dr_count
                            FROM odr_data_record dr
                            WHERE dr.data_type_id = '.$dt_id.'
                            AND dr.updated >= DATE_SUB(NOW(), INTERVAL '.($i).'*7 DAY)
                            AND dr.updated < DATE_SUB(NOW(), INTERVAL '.($i - 1).'*7 DAY)
                            AND dr.deletedAt IS NULL';
                    }
                    else {
                        $query_str =
                           'SELECT COUNT(*) AS dr_count
                            FROM odr_data_record dr
                            JOIN odr_data_record_meta drm ON drm.data_record_id = dr.id
                            WHERE dr.data_type_id = '.$dt_id.' AND drm.public_date != "2200-01-01 00:00:00"
                            AND dr.updated >= DATE_SUB(NOW(), INTERVAL '.($i).'*7 DAY)
                            AND dr.updated < DATE_SUB(NOW(), INTERVAL '.($i - 1).'*7 DAY)
                            AND dr.deletedAt IS NULL AND drm.deletedAt IS NULL';
                    }

                    $result = $conn->executeQuery($query_str);
                    $results = $result->fetchAllAssociative();

                    $num = $results[0]['dr_count'];
                    $total_updated += $num;
                    $updated[] = $num;
                }

                $created_str = $total_created.' created';
                $updated_str = $total_updated.' modified';

                $value_str = '';
                for ($i = 5; $i >= 0; $i--)
                    $value_str .= $created[$i].':'.$updated[$i].',';
                $value_str = substr($value_str, 0, -1);

                $graph = $templating->render(
                    '@ODRAdmin/Datatype/dashboard_graphs.html.twig',
                    [
                        'datatype_name' => $dt_name,
                        'created_str' => $created_str,
                        'updated_str' => $updated_str,
                        'value_str' => $value_str,
                    ]
                );

                // Cache this, because it does make a difference on large datasets...
                $cache_service->set('dashboard_'.$dt_id, $graph);
                $cache_service->expire('dashboard_'.$dt_id, 1*24*60*60);    // Cache this dashboard entry for upwards of one day

                $graph_str .= $graph;
            }
            else {
                $graph_str .= $str;
            }
        }

        return $graph_str;
    }


    /**
     * Builds and returns a list of top-level datatypes or master templates.
     *
     * @param string $section Either "databases", "templates", or "datatemplates"
     * @param Request $request
     *
     * @return Response
     */
    public function listAction($section, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Grab necessary objects
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var DatabaseInfoService $database_info_service */
            $database_info_service = $this->database_info_service;
            /** @var DatatreeInfoService $datatree_info_service */
            $datatree_info_service = $this->datatree_info_service;
            /** @var PermissionsManagementService $permissions_service */
            $permissions_service = $this->permissions_management_service;
            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');


            // --------------------
            // Grab user privileges to determine what they can do
            /** @var ODRUser $user */
            $user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';
            $datatype_permissions = $permissions_service->getDatatypePermissions($user);

            // --------------------


            // Grab a list of top top-level datatypes
            $top_level_datatypes = $datatree_info_service->getTopLevelDatatypes();

            // Grab each top-level datatype from the repository
            $is_master_type = ($section == "templates" || $section == "datatemplates") ? 1 : 0;

            $query_sql =
               'SELECT dt, dtm, md, mf, dt_cb, dt_ub
                FROM ODR\AdminBundle\Entity\DataType AS dt
                LEFT JOIN dt.dataTypeMeta AS dtm
                LEFT JOIN dt.metadata_datatype AS md
                LEFT JOIN dt.metadata_for AS mf
                LEFT JOIN dt.createdBy AS dt_cb
                LEFT JOIN dt.updatedBy AS dt_ub
                WHERE 
                dt.id IN (:datatypes)
                AND dt.is_master_type = (:is_master_type)
                AND dt.deletedAt IS NULL 
                AND dtm.deletedAt IS NULL
                AND (
                        dt.preload_status IS NULL 
                        OR dt.preload_status LIKE \'issued\'
                        OR dt.preload_status LIKE \'\'
                    )
                ';

            if($section == 'databases')
                $query_sql .= ' AND dt.unique_id = dt.template_group';

            if ($section == "datatemplates")
                $query_sql .= ' AND dt.metadata_datatype IS NULL';

            $query = $em->createQuery($query_sql);
            $query->setParameters(
                [
                    'datatypes' => $top_level_datatypes,
                    'is_master_type' => $is_master_type
                ]
            );

            $results = $query->getArrayResult();

            // TODO This whole loop seems superfluous
            $datatypes = [];
            $metadata_datatype_ids = [];
            foreach ($results as $result) {
                $dt_id = $result['id'];

                $dt = $result;
                $dt['dataTypeMeta'] = $result['dataTypeMeta'][0];
                $dt['createdBy'] = UserUtility::cleanUserData($result['createdBy']);
                $dt['updatedBy'] = UserUtility::cleanUserData($result['updatedBy']);
                if (isset($result['metadata_datatype']) && count($result['metadata_datatype']) > 0) {
                    $dt['metadata_datatype'] = $result['metadata_datatype'];
                    array_push($metadata_datatype_ids, $dt['metadata_datatype']['id']);
                }
                if (isset($result['metadata_for']) && count($result['metadata_for']) > 0) {
                    $dt['metadata_for'] = $result['metadata_for'];
                }

                $datatypes[$dt_id] = $dt;
            }


            // ----------------------------------------
            // Determine how many datarecords the user has the ability to view for each datatype
            $datatype_ids = array_keys($datatypes);
            $metadata = $database_info_service->getDatarecordCounts($datatype_ids, $datatype_permissions);
            $datatypes = self::getCorrectedNames($em, $metadata_datatype_ids, $datatypes);

            // Get corrected names


            // Render and return the html for the datatype list
            $return['d'] = [
                'html' => $templating->render(
                    '@ODRAdmin/Datatype/type_list.html.twig',
                    [
                        'user' => $user,
                        'datatype_permissions' => $datatype_permissions,
                        'section' => $section,
                        'datatypes' => $datatypes,
                        'metadata' => $metadata,
                    ]
                )
            ];

            // Clear the previously viewed datarecord since the user is probably pulling up a new list if he looks at this
            $session = $request->getSession();
            $session->set('scroll_target', '');
        }
        catch (\Exception $e) {
            $source = 0x24d5aae9;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }

        $response = new Response(json_encode($return));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }

    private function getCorrectedNames($em, $datatype_ids, $datatypes) {
        // We need to get true database name for this datatype
        $query_sql =
           'SELECT dt, mf, dr, drm, drf, drf_df, drf_drm, e_lt, e_lvc, e_mvc, e_svc
            FROM ODR\AdminBundle\Entity\DataType dt
            LEFT JOIN dt.metadata_for AS mf
            LEFT JOIN dt.dataRecords AS dr
            LEFT JOIN dr.dataRecordMeta AS drm
            LEFT JOIN dr.dataRecordFields AS drf
            LEFT JOIN drf.dataField AS drf_df
            LEFT JOIN drf_df.dataFieldMeta AS drf_drm
            LEFT JOIN drf.longText AS e_lt
            LEFT JOIN drf.longVarchar AS e_lvc
            LEFT JOIN drf.mediumVarchar AS e_mvc
            LEFT JOIN drf.shortVarchar AS e_svc
                        
            WHERE dt.id IN (:datatype_ids) AND dt.deletedAt IS NULL
            AND drf_drm.internal_reference_name LIKE \'datatype_name\'';
        $query = $em->createQuery($query_sql);
        $query->setParameters(
            [
                'datatype_ids' => $datatype_ids
            ]
        );

        $datatype_results = $query->getArrayResult();

        foreach ($datatype_results as $datatype_result) {
            if (
                isset($datatype_result['dataRecords'])
                && isset($datatype_result['dataRecords'][0])
                && isset($datatype_result['dataRecords'][0]['dataRecordFields'])
                && isset($datatype_result['dataRecords'][0]['dataRecordFields'][0])
            ) {
                $field = $datatype_result['dataRecords'][0]['dataRecordFields'][0];
                $datatype_id = $datatype_result['metadata_for']['id'];
                if (count($field['longText']) > 0) {
                    $datatypes[$datatype_id]['dataTypeMeta']['shortName'] = $field['longText'][0]['value'];
                    $datatypes[$datatype_id]['dataTypeMeta']['longName'] = $field['longText'][0]['value'];
                } else if (count($field['longVarchar']) > 0) {
                    $datatypes[$datatype_id]['dataTypeMeta']['shortName'] = $field['longVarchar'][0]['value'];
                    $datatypes[$datatype_id]['dataTypeMeta']['longName'] = $field['longVarchar'][0]['value'];
                } else if (count($field['mediumVarchar']) > 0) {
                    $datatypes[$datatype_id]['dataTypeMeta']['shortName'] = $field['mediumVarchar'][0]['value'];
                    $datatypes[$datatype_id]['dataTypeMeta']['longName'] = $field['mediumVarchar'][0]['value'];
                } else if (count($field['shortVarchar']) > 0) {
                    $datatypes[$datatype_id]['dataTypeMeta']['shortName'] = $field['shortVarchar'][0]['value'];
                    $datatypes[$datatype_id]['dataTypeMeta']['longName'] = $field['shortVarchar'][0]['value'];
                }
            }
        }

        return $datatypes;

    }


    /**
     * Starts the create database wizard and loads master templates available for creation
     * from templates.
     *
     * @param bool $create_master - Create a master template (true/false). Only allows custom type creation when true.
     * @param Request $request
     *
     * @return Response
     */
    public function createAction($create_master, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        // TODO - rename this controller action

        try {
            // Grab necessary objects
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var DatatreeInfoService $datatree_info_service */
            $datatree_info_service = $this->datatree_info_service;
            /** @var PermissionsManagementService $permissions_service */
            $permissions_service = $this->permissions_management_service;
            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');


            // --------------------
            // Grab user privileges to determine what they can do
            /** @var ODRUser $user */
            $user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';
            $datatype_permissions = $permissions_service->getDatatypePermissions($user);

            if ( $user === 'anon.' )
                throw new ODRForbiddenException();
            // --------------------


            // Grab a list of top top-level datatypes
            $top_level_datatypes = $datatree_info_service->getTopLevelDatatypes();

            // Master Templates must have Dataset Properties/metadata
            $query = $em->createQuery(
               'SELECT dt, dtm, md, dt_cb, dt_ub
                FROM ODR\AdminBundle\Entity\DataType AS dt
                LEFT JOIN dt.dataTypeMeta AS dtm
                LEFT JOIN dt.metadata_datatype AS md
                LEFT JOIN dt.createdBy AS dt_cb
                LEFT JOIN dt.updatedBy AS dt_ub
                WHERE dt.id IN (:datatypes) AND dt.is_master_type = 1
                AND md.id IS NOT NULL AND dt.deletedAt IS NULL AND dtm.deletedAt IS NULL'
            )->setParameters(['datatypes' => $top_level_datatypes]);
            $master_templates = $query->getArrayResult();

            // Sort the templates by name
            usort($master_templates, function($a, $b) {    // Don't need to preserve array keys
                $a_name = $a['dataTypeMeta'][0]['shortName'];
                $b_name = $b['dataTypeMeta'][0]['shortName'];
                return strnatcasecmp($a_name, $b_name);
            });

            // Render and return the html
            $return['d'] = [
                'html' => $templating->render(
                    '@ODRAdmin/Datatype/create_type_choose_template.html.twig',
                    [
                        'user' => $user,
                        'datatype_permissions' => $datatype_permissions,
                        'master_templates' => $master_templates,
                        'create_master' => $create_master
                    ]
                )
            ];
        }
        catch (\Exception $e) {
            $source = 0x1bb84021;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }

        $response = new Response(json_encode($return));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }


    /**
     * Datatypes without metadata datatypes are given a choice of available templates to create a
     * metadata datatype from.
     *
     * TODO - this is ONLY accessible via the landing page when the database does not have a metadata datatype
     * TODO - it needs to be modified so you can create a blank metadata datatype
     *
     * @param $datatype_id
     * @param Request $request
     *
     * @return Response
     */
    public function choosemetaAction($datatype_id, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Grab necessary objects
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var DatatreeInfoService $datatree_info_service */
            $datatree_info_service = $this->datatree_info_service;
            /** @var PermissionsManagementService $permissions_service */
            $permissions_service = $this->permissions_management_service;
            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');


            /** @var DataType $datatype */
            $datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType')->find($datatype_id);
            if ($datatype == null)
                throw new ODRNotFoundException('Datatype');


            // --------------------
            // Grab user privileges to determine what they can do
            /** @var ODRUser $user */
            $user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';
            $datatype_permissions = $permissions_service->getDatatypePermissions($user);

            // Check if user is datatype admin
            if (!$permissions_service->isDatatypeAdmin($user, $datatype))
                throw new ODRForbiddenException();
            // --------------------

            if ( !is_null($datatype->getMetadataDatatype()) )
                throw new ODRBadRequestException('This database already has a metadata datatype');
            if ( !is_null($datatype->getMetadataFor()) )
                throw new ODRBadRequestException('Metadata datatypes are not allowed to have their own metadata');


            // ----------------------------------------
            // Create master == 0
            $create_master = 0;

            // Grab a list of top top-level datatypes
            $top_level_datatypes = $datatree_info_service->getTopLevelDatatypes();

            // Master Templates must have Dataset Properties/metadata
            $query = $em->createQuery(
               'SELECT dt, dtm, md, dt_cb, dt_ub
                FROM ODR\AdminBundle\Entity\DataType AS dt
                LEFT JOIN dt.dataTypeMeta AS dtm
                LEFT JOIN dt.metadata_datatype AS md
                LEFT JOIN dt.createdBy AS dt_cb
                LEFT JOIN dt.updatedBy AS dt_ub
                WHERE dt.id IN (:datatypes) AND dt.is_master_type = 1
                AND md.id IS NOT NULL AND dt.deletedAt IS NULL AND dtm.deletedAt IS NULL'
            )->setParameters( ['datatypes' => $top_level_datatypes] );
            $master_templates = $query->getArrayResult();

            // TODO - modify this so that you can create a metadata entry that isn't based on a template

            // Render and return the html
            $return['d'] = [
                'html' => $templating->render(
                    '@ODRAdmin/Datatype/create_type_choose_template.html.twig',
                    [
                        'user' => $user,
                        'datatype_permissions' => $datatype_permissions,
                        'master_templates' => $master_templates,
                        'create_master' => $create_master,
                        'datatype_id' => $datatype_id
                    ]
                )
            ];
        }
        catch (\Exception $e) {
            $source = 0x72002e34;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }

        $response = new Response(json_encode($return));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }



    /**
     * Starts the create database wizard and loads master templates available for creation
     * from templates.
     *
     * TODO - this is supposedly only used when a template doesn't have a metadata datatype, but all new templates receive one by default, and templates without use createblankmetaAction() instead
     * TODO - ...delete this?
     *
     * @param integer $template_choice
     * @param integer $creating_master_template
     * @param Request $request
     *
     * @return Response
     */
    public function createinfoAction($template_choice, $creating_master_template, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        // TODO - rename this controller action

        try {
            // Grab necessary objects
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var DatatreeInfoService $datatree_info_service */
            $datatree_info_service = $this->datatree_info_service;
            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');


            // Grab user privileges to determine what they can do
            /** @var ODRUser $user */
            $user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';
            if ( $user === 'anon.' )
                throw new ODRForbiddenException();

            $create_master = false;
            if ($creating_master_template > 0)
                $create_master = true;

            if ($template_choice != 0 && $create_master)
                throw new ODRBadRequestException('Currently unable to copy a new Master Template from an existing Master Template');

            // If cloning from master and master has metadata...
            if($template_choice > 0) {
                // The person has to be able to view the database they're copying
                $source = $em->getRepository('ODR\AdminBundle\Entity\DataType')->find($template_choice);
                self::checkCopySource($source, $user);

                // Immediately creates templates and databases.
                return self::direct_add_datatype($template_choice);
            }
            else {
                // Build a form for creating a new datatype, if needed
                $new_datatype_data = new DataTypeMeta();
                $params = [
                    'form_settings' => [
                        'is_master_type' => $creating_master_template,
                        'master_type_id' => $template_choice,
                    ]
                ];
                $form = $this->createForm(CreateDatatypeForm::class, $new_datatype_data, $params);

                // Grab a list of top top-level datatypes
                $top_level_datatypes = $datatree_info_service->getTopLevelDatatypes();

                // TODO - why does this not exclude metadata datatypes while the one in createAction() does?
                // Get the master templates
                $query = $em->createQuery(
                    'SELECT dt, dtm, dt_cb, dt_ub
                    FROM ODR\AdminBundle\Entity\DataType AS dt
                    JOIN dt.dataTypeMeta AS dtm
                    JOIN dt.createdBy AS dt_cb
                    JOIN dt.updatedBy AS dt_ub
                    WHERE dt.id IN (:datatypes) AND dt.is_master_type = 1
                    AND dt.deletedAt IS NULL AND dtm.deletedAt IS NULL'
                )->setParameters(['datatypes' => $top_level_datatypes]);
                $master_templates = $query->getArrayResult();

                // Render and return the html
                $return['d'] = [
                    'html' => $templating->render(
                        '@ODRAdmin/Datatype/create_type_database_info.html.twig',
                        [
                            'user' => $user,
                            'form' => $form->createView(),

                            // required for the wizard  TODO - why aren't these all empty or 0?
                            // TODO - The wizard is used in multiple places.  Options are set to tell it how to display.
                            'master_templates' => $master_templates,
                            'master_type_id' => $template_choice,
                            'create_master' => $create_master,
                        ]
                    )
                ];

            }
        }
        catch (\Exception $e) {
            $source = 0xeaff78ff;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }

        $response = new Response(json_encode($return));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }


    /**
     * Creates a metadata dataype for the given datatype, based off the selected template.
     *
     * @param $template_choice
     * @param $datatype_id
     * @param Request $request
     *
     * @return Response
     */
    public function addmetadataAction($template_choice, $datatype_id, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Grab necessary objects
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var PermissionsManagementService $permissions_service */
            $permissions_service = $this->permissions_management_service;

            // TODO - verifies this works properly

            /** @var DataType $datatype */
            $datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType')->find($datatype_id);
            if ($datatype == null)
                throw new ODRNotFoundException('Datatype');

            // --------------------
            // Grab user privileges to determine what they can do
            /** @var ODRUser $user */
            $user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            // Check if user is datatype admin
            if ( !$permissions_service->isDatatypeAdmin($user, $datatype) )
                throw new ODRForbiddenException();
            // --------------------

            if ( !is_null($datatype->getMetadataDatatype()) )
                throw new ODRBadRequestException('This database already has a metadata datatype');
            if ( !is_null($datatype->getMetadataFor()) )
                throw new ODRBadRequestException('Metadata datatypes are not allowed to have their own metadata');


            // The template being used has to be one the person can view
            $source = $em->getRepository('ODR\AdminBundle\Entity\DataType')->find($template_choice);
            self::checkCopySource($source, $user, true);

            return self::direct_add_datatype($template_choice, $datatype_id);

        }
        catch (\Exception $e) {
            $source = 0x7123adfe;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }
    }


    /**
     * Adds a new database from a master template where the master template
     * has an associated properties/metadata template.
     *
     * Also creates initial properties record and forwards user to
     * properties page as next step in creation sequence.
     *
     * @param $master_datatype_id
     * @param int $datatype_id
     * @param null $admin
     * @param bool $bypass_queue
     * @return RedirectResponse
     */
    public function direct_add_datatype($master_datatype_id, $datatype_id = 0, $admin = null, $bypass_queue = false)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = 'html';
        $return['d'] = [];

        // TODO - can this be removed?

        try {
            // Don't need to verify permissions, firewall won't let this action be called unless user is admin
            /** @var ODRUser $admin */
            if($admin === null) {
                $admin = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';
            }

            /** @var DatatypeCreateService $datatype_create_service */
            $datatype_create_service = $this->datatype_create_service;
            $datatype = $datatype_create_service->direct_add_datatype(
                $master_datatype_id,
                $datatype_id,
                $admin,
                $bypass_queue,
                $this->container->get('pheanstalk'),
                $this->getParameter('memcached_key_prefix'),
                $this->getParameter('beanstalk_api_key')

            );

            // ----------------------------------------
            // Both paths of $datatype_create_service->direct_add_datatype() call CloneMasterDatatypeService,
            //  so don't need to fire off a DatatypeCreated event for the new datatype here
//            try {
//                // NOTE - $dispatcher is an instance of \Symfony\Component\Event\EventDispatcher in prod mode,
//                //  and an instance of \Symfony\Component\Event\Debug\TraceableEventDispatcher in dev mode
//                /** @var EventDispatcherInterface $event_dispatcher */
//                $dispatcher = $this->container->get('event_dispatcher');
//                $event = new DatatypeCreatedEvent($datatype, $admin);
//                $dispatcher->dispatch($event, DatatypeCreatedEvent::NAME);
//            }
//            catch (\Exception $e) {
//                // ...don't want to rethrow the error since it'll interrupt everything after this
//                //  event
////                if ( $this->getParameter('kernel.environment') === 'dev' )
////                    throw $e;
//            }


            // Forward to database properties page.
            $url = $this->generateUrl(
                'odr_datatype_properties',
                [
                    'datatype_id' => $datatype->getId(),
                    'wizard' => 1
                ],
                false
            );
            $redirect = $this->redirect($url);

            return $redirect;
        }
        catch (\Exception $e) {
            $source = 0xf5ea6e9a;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }
    }


    /**
     * Whether the user may copy the structure of the given database: anyone may copy any database
     * they can VIEW (public, or private ones they're a member of), template or not.  Throws a 403
     * when they can't view it, and a 400 when the copy code can't handle it.
     *
     * @param DataType|null $source
     * @param ODRUser $user
     * @param bool $allow_metadata_datatype True when the source is supposed to be a properties (metadata) datatype
     * @throws ODRForbiddenException
     * @throws ODRBadRequestException
     * @throws ODRNotFoundException
     */
    private function checkCopySource($source, $user, $allow_metadata_datatype = false)
    {
        if ( is_null($source) || !is_null($source->getDeletedAt()) )
            throw new ODRNotFoundException('Datatype');

        /** @var PermissionsManagementService $permissions_service */
        $permissions_service = $this->permissions_management_service;
        if ( !$permissions_service->canViewDatatype($user, $source) )
            throw new ODRForbiddenException();

        // The copy code only works from a finished, top-level database, and it has to be the
        //  database itself, not the metadata datatype that stores its properties
        if ( $source->getId() !== $source->getGrandparent()->getId() )
            throw new ODRBadRequestException('Only a top-level database can be copied');
        if ( $source->getSetupStep() !== DataType::STATE_OPERATIONAL )
            throw new ODRBadRequestException('This database is not finished being created, so it can not be copied yet');
        if ( !$allow_metadata_datatype && !is_null($source->getMetadataFor()) )
            throw new ODRBadRequestException('Copy the database itself, not its properties datatype');
    }


    /**
     * Creates a new top-level DataType.
     *
     * @param Request $request
     *
     * @return Response
     */
    public function addAction(Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = 'html';
        $return['d'] = [];

        try {
            // Grab necessary objects
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var EntityCreationService $entity_create_service */
            $entity_create_service = $this->entity_creation_service;
            /** @var ODRUserGroupMangementService $usergroup_management_service */
            $usergroup_management_service = $this->user_group_management_service;
            /** @var UUIDService $uuid_service */
            $uuid_service = $this->uuid_service;
            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');


            // Don't need to verify permissions, firewall won't let this action be called unless user is admin
            /** @var ODRUser $admin */
            $admin = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            // Create new DataType form
            $submitted_data = new DataTypeMeta();
            $params = [
                'form_settings' => [
                    'is_master_type' => false,
                    'master_type_id' => 0,
                ]
            ];
            $form = $this->createForm(CreateDatatypeForm::class, $submitted_data, $params);

            $form->handleRequest($request);

            if ($form->isSubmitted()) {
                // This was a POST request

                // Can't seem to figure out why it occassionally attempts to create an empty datatype, so...guessing here
                if ($form->isEmpty())
                    $form->addError( new FormError('Form is empty?') );

                $short_name = trim($submitted_data->getShortName());
                $description = '';
                if ( !is_null($submitted_data->getDescription()) )
                    $description = $submitted_data->getDescription();

                // Need to unescape this value if it's coming from a wordpress install...
                $is_wordpress_integrated = $this->getParameter('odr_wordpress_integrated');
                if ( $is_wordpress_integrated ) {
                    $short_name = stripslashes($short_name);
                    $description = stripslashes($description);
                }

                // Set Long Name equal to Short Name
                // DEPRECATED => Long Name
                $long_name = $short_name;
                if ($short_name == '' || $long_name == '')
                    $form->addError( new FormError('New databases require a database name') );

                if ( strlen($short_name) > 128)
                    $form->addError( new FormError('Shortname has a maximum length of 128 characters') );    // underlying database column only permits 128 characters

                if ($form['is_master_type']->getData() > 0 && $form['master_type_id']->getData() > 0)
                    $form->addError( new FormError('Currently unable to copy a new Master Template from an existing Master Template') );

                if ($form->isValid()) {
                    // ----------------------------------------
                    // TODO - convert to use EntityCreationService?
                    // Create a new Datatype entity
                    $datatype = new DataType();
                    $datatype->setRevision(0);

                    $unique_id = $uuid_service->generateDatatypeUniqueId();
                    $datatype->setUniqueId($unique_id);
                    $datatype->setTemplateGroup($unique_id);

                    // Top-level datatypes exist in one of two states...in the "initial" state, they
                    //  shouldn't be viewed by users because they're lacking themes and permissions
                    // Once they have those, then they should be put into the "operational" state
                    $datatype->setSetupStep(DataType::STATE_INITIAL);

                    // Is this a Master Type?
                    $datatype->setIsMasterType(false);
                    if ($form['is_master_type']->getData() > 0)
                        $datatype->setIsMasterType(true);

                    // If the user decided to create this datatype from a master template...
                    if ($form['master_type_id']->getData() > 0) {
                        // ...locate the master template datatype and store that it's the "source" for this new datatype
                        $repo_datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType');
                        /** @var DataType $master_datatype */
                        $master_datatype = $repo_datatype->find($form['master_type_id']->getData());
                        if ($master_datatype == null)
                            throw new ODRNotFoundException('Master Datatype');
                        // ...which has to be a database the person can view
                        self::checkCopySource($master_datatype, $admin);

                        $datatype->setMasterDataType($master_datatype);
                    }

                    $datatype->setCreatedBy($admin);
                    $datatype->setUpdatedBy($admin);

                    // Save all changes made
                    $em->persist($datatype);
                    $em->flush();
                    $em->refresh($datatype);

                    // Top level datatypes are their own parent/grandparent
                    $datatype->setParent($datatype);
                    $datatype->setGrandparent($datatype);
                    $em->persist($datatype);

                    // Fill out the rest of the metadata properties for this datatype...don't need to set short/long name since they're already from the form
                    $submitted_data->setDataType($datatype);
                    $submitted_data->setShortName( mb_scrub($short_name) );
                    $submitted_data->setLongName( mb_scrub($short_name) );
                    $submitted_data->setDescription( mb_scrub($description) );

                    // Default search slug to Dataset ID
                    $submitted_data->setSearchSlug($datatype->getUniqueId());
                    $submitted_data->setXmlShortName('');

                    // Master Template Metadata
                    // Once a child database is completely created from the master template, the creation process will update the revisions appropriately.
                    $submitted_data->setMasterRevision(0);
                    $submitted_data->setMasterPublishedRevision(0);
                    $submitted_data->setTrackingMasterRevision(0);

                    if ($form['is_master_type']->getData() > 0) {
                        // Master Templates must increment revision so that data fields can reference the "to be published" revision.
                        // Whenever an update is made to any data field the revision should be updated.
                        // Master Published revision should only be updated when curators "publish" the latest revisions through the publication dialog.
                        $submitted_data->setMasterPublishedRevision(0);
                        $submitted_data->setMasterRevision(1);
                    }

                    $submitted_data->setPublicDate( new \DateTime('2200-01-01 00:00:00') );

                    $submitted_data->setNewRecordsArePublic(false);    // newly created datarecords default to not-public

                    $submitted_data->setExternalIdField(null);
                    $submitted_data->setNameField(null);
                    $submitted_data->setSortField(null);
                    $submitted_data->setBackgroundImageField(null);

                    $submitted_data->setCreatedBy($admin);
                    $submitted_data->setUpdatedBy($admin);
                    $em->persist($submitted_data);

                    // Ensure the "in-memory" version of the new datatype knows about its meta entry
                    $datatype->addDataTypeMetum($submitted_data);
                    $em->flush();


                    $datatypes_to_process = [];
                    array_push($datatypes_to_process, $datatype);

                    /*
                     * Create Datatype Metadata Object (a second datatype to store one record with the properties
                     * for the parent datatype).
                     */
                    // If is_master_type - automatically create master_type_metadata and set metadata_for_id
                    if ($datatype->getIsMasterType() && $form['is_master_type']->getData() == 1) {
                        $metadata_datatype = clone $datatype;

                        // Set this to be metadata for new datatype
                        $metadata_datatype->setParent($metadata_datatype);
                        $metadata_datatype->setGrandparent($metadata_datatype);

                        $unique_id = $uuid_service->generateDatatypeUniqueId();
                        $metadata_datatype->setUniqueId($unique_id);
                        // Should already have the correct template_group

                        // Set new datatype meta
                        $metadata_datatype_meta = clone $datatype->getDataTypeMeta();
                        $metadata_datatype_meta->setShortName($metadata_datatype_meta->getShortName() . " Properties");
                        $metadata_datatype_meta->setLongName($metadata_datatype_meta->getLongName() . " Properties");
                        $metadata_datatype_meta->setDataType($metadata_datatype);

                        // Associate the metadata
                        $metadata_datatype->addDataTypeMetum($metadata_datatype_meta);
                        $metadata_datatype->setMetadataFor($datatype);

                        // New Datatype
                        $em->persist($metadata_datatype);
                        // New Datatype Meta
                        $em->persist($metadata_datatype_meta);

                        // Write to db
                        $em->flush();

                        // Set Metadata Datatype for Datatype
                        $datatype->setMetadataDatatype($metadata_datatype);
                        $em->persist($datatype);

                        // Set search slug
                        $metadata_datatype_meta->setSearchSlug($metadata_datatype->getUniqueId());
                        $em->persist($metadata_datatype_meta);
                        $em->flush();

                        array_push($datatypes_to_process, $metadata_datatype);
                    }
                    else if($datatype->getMasterDataType()) {
                        // If is non-master datatype, clone master-related metadata type
                        $master_datatype = $datatype->getMasterDataType();
                        $master_metadata = $master_datatype->getMetadataDatatype();

                        // NOTE: the new uuid belongs on the CLONE (below), never on $master_metadata...
                        //  that is the source database's own metadata datatype

                        if ($master_metadata != null) {
                            $metadata_datatype = clone $master_metadata;
                            // Unset is master type
                            $metadata_datatype->setIsMasterType(0);
                            $metadata_datatype->setGrandparent($metadata_datatype);
                            $metadata_datatype->setParent($metadata_datatype);
                            $metadata_datatype->setMasterDataType($master_metadata);
                            // The clone is the metadata datatype for the NEW datatype, not for the
                            //  source (cloning copies the source's metadata_for, which is unique)
                            $metadata_datatype->setMetadataFor($datatype);
                            // Clone has wrong state - set to initial
                            $metadata_datatype->setSetupStep(DataType::STATE_INITIAL);

                            $unique_id = $uuid_service->generateDatatypeUniqueId();
                            $metadata_datatype->setUniqueId($unique_id);
                            // Should already have the correct template_group

                            // Set new datatype meta
                            $metadata_datatype_meta = clone $datatype->getDataTypeMeta();
                            $metadata_datatype_meta->setShortName($datatype->getDataTypeMeta()->getShortName() . " Properties");
                            $metadata_datatype_meta->setLongName($datatype->getDataTypeMeta()->getLongName() . " Properties");
                            $metadata_datatype_meta->setDataType($metadata_datatype);

                            // Associate the metadata
                            $metadata_datatype->addDataTypeMetum($metadata_datatype_meta);

                            // New Datatype
                            $em->persist($metadata_datatype);
                            // New Datatype Meta
                            $em->persist($metadata_datatype_meta);
                            // Set Metadata Datatype
                            $datatype->setMetadataDatatype($metadata_datatype);
                            $em->persist($datatype);
                            $em->flush();

                            array_push($datatypes_to_process, $metadata_datatype);

                        }
                    }
                    /*
                     * END Create Datatype Metadata Object
                     */


                    /*
                     * Clone theme or create theme as needed for new datatype(s)
                     */
                    foreach ($datatypes_to_process as $datatype) {
                        // ----------------------------------------
                        // If the datatype is being created from a master template...
                        if ($datatype->getMasterDatatype()) {
                            // Start the job to create the datatype from the template
                            $pheanstalk = $this->container->get('pheanstalk');
                            $redis_prefix = $this->getParameter('memcached_key_prefix');
                            $api_key = $this->getParameter('beanstalk_api_key');

                            // Insert the new job into the queue
                            $priority = 1024;   // should be roughly default priority
                            $payload = json_encode(
                                [
                                    "user_id" => $admin->getId(),
                                    "datatype_id" => $datatype->getId(),

                                    "redis_prefix" => $redis_prefix,    // debug purposes only
                                    "api_key" => $api_key,
                                ]
                            );

                            $delay = 0;
                            $pheanstalk->useTube('create_datatype')->put($payload, $priority, $delay);
                        }
                        else {
                            // ...otherwise, this is a new custom datatype

                            // Create a default master theme for it
                            $master_theme = $entity_create_service->createTheme($admin, $datatype, true);    // Don't flush immediately...

                            $master_theme_meta = $master_theme->getThemeMeta();
                            $master_theme_meta->setDefaultFor(0);
                            $master_theme_meta->setShared(true);
                            $em->persist($master_theme_meta);

                            // Create a default search results theme for it too...
                            $search_theme = $entity_create_service->createTheme($admin, $datatype, true);    // Don't flush immediately...
                            $search_theme->setThemeType('search_results');
                            $search_theme->setSourceTheme($master_theme);
                            $em->persist($search_theme);

                            $search_theme_meta = $search_theme->getThemeMeta();
                            $bit = array_search('search_results', ThemeInfoService::PAGE_TYPES);
                            $search_theme_meta->setDefaultFor($bit);
                            $search_theme_meta->setShared(true);
                            $em->persist($search_theme_meta);

                            // Now flush the new theme stuff
                            $em->flush();


                            // ----------------------------------------
                            // Fire off a DatatypeCreated event
                            try {
                                // NOTE - $dispatcher is an instance of \Symfony\Component\Event\EventDispatcher in prod mode,
                                //  and an instance of \Symfony\Component\Event\Debug\TraceableEventDispatcher in dev mode
                                /** @var EventDispatcherInterface $event_dispatcher */
                                $dispatcher = $this->container->get('event_dispatcher');
                                $event = new DatatypeCreatedEvent($datatype, $admin);
                                $dispatcher->dispatch($event, DatatypeCreatedEvent::NAME);
                            }
                            catch (\Exception) {
                                // ...don't want to rethrow the error since it'll interrupt everything after this
                                //  event
//                                if ( $this->getParameter('kernel.environment') === 'dev' )
//                                    throw $e;
                            }


                            // Create the groups for the new datatype here so the datatype can be viewed
                            $entity_create_service->createGroupsForDatatype($admin, $datatype);

                            // Ensure the user who created this datatype becomes a member of the new
                            //  datatype's "is_datatype_admin" group
                            if ( !$admin->hasRole('ROLE_SUPER_ADMIN') )
                                $usergroup_management_service->addUserToDefaultGroup($admin, $admin, $datatype, 'admin', true);    // true: new datatype, so the creator isn't an admin yet

                            // This dataype is now fully created
                            $datatype->setSetupStep(DataType::STATE_OPERATIONAL);
                            $em->persist($datatype);
                            $em->flush();
                        }
                    }
                    /*
                     * END Clone theme or create theme as needed for new datatype(s)
                     */


                    // Note: Since the system will always create metadata database second, this redirect will push
                    // the user edit their metadata template first as it is the last thing set to $datatype above.
                    // Perhaps this should be more explicitly chosen.
                    // TODO - This is not good.  A long copy above may not be finished by the time the time the user arrives at design system.
                    $baseurl = $this->generateUrl('odr_search', ['search_slug' => $datatype->getUniqueId()], UrlGeneratorInterface::ABSOLUTE_URL);
                    $url = $this->generateUrl('odr_design_master_theme', ['datatype_id' => $datatype->getId()]);
                    $return['d']['redirect_url'] = $baseurl.'#'.$url;
                }
                else {
                    // Return any errors encountered
                    $error_str = parent::ODR_getErrorMessages($form);
                    throw new ODRException($error_str);
                }
            }
            else {
                // Otherwise, this was a GET request
                $return['d'] = $templating->render(
                    '@ODRAdmin/Datatype/create_datatype_info_form.html.twig',
                    [
                        'form' => $form->createView()
                    ]
                );
            }
        }
        catch (\Exception $e) {
            $source = 0x6151265b;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }

        $response = new Response(json_encode($return));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }


    /**
     * Creates a new blank metadata datatype for the requested datatype.
     *
     * This can only get called from the template list on a template that does not have a metadata
     * datatype, when the user clicks "Create" in the "Metadata Layout" column.
     *
     * @param int $datatype_id
     * @param Request $request
     *
     * @return Response
     */
    public function createblankmetaAction($datatype_id, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Grab necessary objects
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var EntityCreationService $entity_create_service */
            $entity_create_service = $this->entity_creation_service;
            /** @var ODRUserGroupMangementService $usergroup_management_service */
            $usergroup_management_service = $this->user_group_management_service;


            /** @var DataType $datatype */
            $datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType')->find($datatype_id);
            if ($datatype == null)
                throw new ODRNotFoundException('Datatype');

            if ( !is_null($datatype->getMetadataDatatype()) )
                throw new ODRBadRequestException('This database already has a metadata datatype');
            if ( !is_null($datatype->getMetadataFor()) )
                throw new ODRBadRequestException('Metadata datatypes are not allowed to have their own metadata');


            // Don't need to verify permissions, firewall won't let this action be called unless user is admin
            /** @var ODRUser $admin */
            $admin = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            // ROLE_USER is enough to reach this action, so make sure they're actually an admin of
            //  the datatype before anything gets created
            /** @var PermissionsManagementService $permissions_service */
            $permissions_service = $this->permissions_management_service;
            if ( !$permissions_service->isDatatypeAdmin($admin, $datatype) )
                throw new ODRForbiddenException();

            // Create a new metadata datatype
            $new_metadata_datatype = $entity_create_service->createDatatype($admin, $datatype->getShortName()." Properties", true);    // don't flush immediately...
            $new_metadata_datatype->setTemplateGroup($datatype->getTemplateGroup());
            $new_metadata_datatype->setIsMasterType($datatype->getIsMasterType());
            $new_metadata_datatype->setMetadataFor($datatype);
            $em->persist($new_metadata_datatype);

            // Create a default master theme for the new metadata datatype
            $master_theme = $entity_create_service->createTheme($admin, $new_metadata_datatype, true);    // Don't flush immediately...

            $master_theme_meta = $master_theme->getThemeMeta();
            $master_theme_meta->setDefaultFor(0);
            $master_theme_meta->setShared(true);
            $em->persist($master_theme_meta);

            // Need to flush so createGroupsForDatatype() works
            $em->flush();


            // Create the groups for the new datatype here so the datatype can be viewed
            $entity_create_service->createGroupsForDatatype($admin, $new_metadata_datatype);

            // Ensure the user who created this datatype becomes a member of the new
            //  datatype's "is_datatype_admin" group
            if ( !$admin->hasRole('ROLE_SUPER_ADMIN') )
                $usergroup_management_service->addUserToDefaultGroup($admin, $admin, $datatype, 'admin');    // NOT a new datatype: the caller has to be an admin of it already


            // Ensure the datatype/template points to the new metadata datatype
            $datatype->setMetadataDatatype($new_metadata_datatype);
            $em->persist($datatype);
            $new_metadata_datatype->setSetupStep(DataType::STATE_OPERATIONAL);
            $em->persist($new_metadata_datatype);

            $em->flush();


            // ----------------------------------------
            // Fire off a DatatypeCreated event for the new metadata datatype
            try {
                // NOTE - $dispatcher is an instance of \Symfony\Component\Event\EventDispatcher in prod mode,
                //  and an instance of \Symfony\Component\Event\Debug\TraceableEventDispatcher in dev mode
                /** @var EventDispatcherInterface $event_dispatcher */
                $dispatcher = $this->container->get('event_dispatcher');
                $event = new DatatypeCreatedEvent($new_metadata_datatype, $admin);
                $dispatcher->dispatch($event, DatatypeCreatedEvent::NAME);
            }
            catch (\Exception $e) {
                // ...don't want to rethrow the error since it'll interrupt everything after this
                //  event
//                if ( $this->getParameter('kernel.environment') === 'dev' )
//                    throw $e;
            }

            // Mark the datatype that just got a metadata datatype as updated
            try {
                // NOTE - $dispatcher is an instance of \Symfony\Component\Event\EventDispatcher in prod mode,
                //  and an instance of \Symfony\Component\Event\Debug\TraceableEventDispatcher in dev mode
                /** @var EventDispatcherInterface $event_dispatcher */
                $dispatcher = $this->container->get('event_dispatcher');
                $event = new DatatypeModifiedEvent($datatype, $admin);
                $dispatcher->dispatch($event, DatatypeModifiedEvent::NAME);
            }
            catch (\Exception $e) {
                // ...don't want to rethrow the error since it'll interrupt everything after this
                //  event
//                if ( $this->getParameter('kernel.environment') === 'dev' )
//                    throw $e;
            }

        }
        catch (\Exception $e) {
            $source = 0x40a08257;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }

        $response = new Response(json_encode($return));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }


    /**
     * Renders and returns a list of databases that can be copied into a new database.
     *
     * @param Request $request
     *
     * @return Response
     */
    public function listcopydatabasesAction(Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var DatatreeInfoService $datatree_info_service */
            $datatree_info_service = $this->datatree_info_service;
            /** @var UserManager $user_manager */
            $user_manager = $this->container->get('fos_user.user_manager');
            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');


            // ----------------------------------------
            /** @var ODRUser $admin */
            $admin = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';
            if ( !$admin->hasRole('ROLE_SUPER_ADMIN') )
                throw new ODRForbiddenException();
            // ----------------------------------------


            // ----------------------------------------
            // Need to locate all users currently in ODR...
            $user_list = $user_manager->findUsers();    // twig filters out deleted users

            // Order by name so it's easier to locate people
            usort($user_list, function($a, $b) {
                /** @var ODRUser $a */
                /** @var ODRUser $b */
                return strcasecmp($a->getUserString(), $b->getUserString());
            });

            // Also need to load all top-level datatypes that are not templates or metadata...
            $top_level_datatypes = $datatree_info_service->getTopLevelDatatypes();

            $query = $em->createQuery(
               'SELECT dt, dtm, dt_cb,
                        master_dt, meta_dt, meta_master_dt
                FROM ODR\AdminBundle\Entity\DataType AS dt
                LEFT JOIN dt.dataTypeMeta AS dtm
                LEFT JOIN dt.createdBy AS dt_cb

                LEFT JOIN dt.masterDataType AS master_dt
                LEFT JOIN dt.metadata_datatype AS meta_dt
                LEFT JOIN meta_dt.masterDataType AS meta_master_dt

                WHERE dt.id IN (:datatypes) AND dt.is_master_type = :is_master_type
                AND dt.unique_id = dt.template_group
                AND dt.setup_step IN (:setup_steps) AND dt.metadata_for IS NULL
                AND dt.deletedAt IS NULL AND dtm.deletedAt IS NULL'
            )->setParameters(
                [
                    'datatypes' => $top_level_datatypes,
                    'is_master_type' => false,
                    'setup_steps' => DataType::STATE_VIEWABLE
                ]
            );
            $results = $query->getArrayResult();

            // Flatten the returned array slightly
            $datatypes = [];
            foreach ($results as $result) {
                $dt_id = $result['id'];

                $datatypes[$dt_id] = $result;
                $datatypes[$dt_id]['dataTypeMeta'] = $result['dataTypeMeta'][0];
                $datatypes[$dt_id]['createdBy'] = UserUtility::cleanUserData($result['createdBy']);
            }

            // Sort the datatypes by name so they're easier to locate...
            uasort($datatypes, fn($a, $b) => strnatcasecmp((string) $a['dataTypeMeta']['shortName'], (string) $b['dataTypeMeta']['shortName']));


            // ----------------------------------------
            // Generate a CSRF token from the combined data
            $token_id = 'CopyDatatypeForm_'.$admin->getId();

            // Render and return the html for the datatype list
            $return['d'] = [
                'html' => $templating->render(
                    '@ODRAdmin/Datatype/type_list_copy_databases.html.twig',
                    [
                        'admin' => $admin,

                        'user_list' => $user_list,
                        'datatypes' => $datatypes,
                        'token_id' => $token_id,
                    ]
                )
            ];

        }
        catch (\Exception $e) {
            $source = 0x5f3c0ce1;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }

        $response = new Response(json_encode($return));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }


    /**
     * Copies a non-template database.  The new database does not reference the original...datatypes
     * and datafields don't reference the original database via template_uuids, and radio/tags have
     * brand-new uuids.
     *
     * As such, copying a database that is itself derived from a template is probably not a good idea.
     *
     * @param Request $request
     *
     * @return Response
     */
    public function copynormaldatabaseAction(Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            $post = $request->request->all();

            // Need to have 'odr_tab_id', 'datatype_id', and either 'datafields' or 'public_status'
            // Otherwise, throw an exception
            if ( !isset($post['_token']) || !isset($post['datatype_id']) || !isset($post['user_id']) )
                throw new ODRBadRequestException();

            $datatype_id = $post['datatype_id'];
            $user_id = $post['user_id'];
            $csrf_token = $post['_token'];


            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var EntityCreationService $entity_create_service */
            $entity_create_service = $this->entity_creation_service;
            /** @var UserManager $user_manager */
            $user_manager = $this->container->get('fos_user.user_manager');


            /** @var DataType $source_datatype */
            $source_datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType')->find($datatype_id);
            if ( is_null($source_datatype) )
                throw new ODRNotFoundException('Datatype');

            if ( !is_null($source_datatype->getMetadataFor()) )
                throw new ODRBadRequestException('Not allowed to copy Metadata datatypes with this');
            if ( $source_datatype->getIsMasterType() )
                throw new ODRBadRequestException('Not allowed to copy master templates with this');
            if ( $source_datatype->getGrandparent()->getId() !== $source_datatype->getId() )
                throw new ODRBadRequestException('Not allowed to copy child datatypes with this');
            if ( $source_datatype->getSetupStep() !== DataType::STATE_OPERATIONAL )
                throw new ODRBadRequestException('Not allowed to copy a non-operational datatype');

            /** @var ODRUser $user */
            $user = $user_manager->findUserBy( ['id' => $user_id] );
            if ( is_null($user) )
                throw new ODRNotFoundException('User');


            // ----------------------------------------
            /** @var ODRUser $admin */
            $admin = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            // Only allow super admins to do this...
            if ( !$admin->hasRole('ROLE_SUPER_ADMIN') )
                throw new ODRForbiddenException();
            // ----------------------------------------

            $token_id = 'CopyDatatypeForm_'.$admin->getId();
            if ( !$this->isCsrfTokenValid($token_id, $csrf_token) )
                throw new ODRBadRequestException('Invalid CSRF token');

            // ----------------------------------------
            // Nothing created during the copy (datatypes, datafields, options/tags, etc) should
            //  retain any connection to the "master template" datatype afterwards
            $clone_from_template = false;


            // Create the skeletal datatype that will be copied into
            $new_dt = $entity_create_service->createDatatype($user, 'Copy of '.$source_datatype->getShortName(), true);    // don't flush immediately...
            // The new datatype needs to treat the source datatype as its "master template" in order
            //  for the copying process to work...
            $new_dt->setMasterDataType($source_datatype);
            $em->persist($new_dt);

            // If the datatype being copied has a metadata datatype...
            $new_metadata_dt = null;
            if ( !is_null($source_datatype->getMetadataDatatype()) ) {
                // ...then might as well copy that too
                $new_metadata_dt = $entity_create_service->createDatatype($user, $source_datatype->getMetadataDatatype()->getShortName(), true);    // don't flush immediately...
                $new_metadata_dt->setMasterDataType($source_datatype->getMetadataDatatype());

                // Need to ensure the skeletal datatype knows about its metadata datatype
                $new_dt->setMetadataDatatype($new_metadata_dt);
                $em->persist($new_dt);
                $new_metadata_dt->setMetadataFor($new_dt);
                $em->persist($new_metadata_dt);
            }

            // Need to flush before copying takes place
            $em->flush();

            // If a metadata datatype needs to be copied...
            if ( !is_null($new_metadata_dt) ) {
                // ...then the original datatype needs to be flushed first so it has a uuid, so
                //  the new metadata datatype can be added to the correct template group
                $new_metadata_dt->setTemplateGroup($new_dt->getUniqueId());
                $em->persist($new_metadata_dt);
                $em->flush();
            }


            // ----------------------------------------
            // Copying takes long enough that a background job is needed for this...
//            $cmd_service->createDatatypeFromMaster(
//                $new_dt->getId(),
//                $admin->getId(),
//                $new_dt->getUniqueId(),
//                $clone_from_template
//            );

            $pheanstalk = $this->container->get('pheanstalk');
            $redis_prefix = $this->getParameter('memcached_key_prefix');
            $api_key = $this->getParameter('beanstalk_api_key');
            $priority = 1024;   // should be roughly default priority
            $delay = 0;

            // If the datatype being copied has a metadata datatype...
            if ( !is_null($source_datatype->getMetadataDatatype()) ) {
                // ...then ensure it gets copied first to avoid it get cached incorrectly
                $payload = json_encode(
                    [
                        "user_id" => $user->getId(),
                        "datatype_id" => $new_metadata_dt->getId(),
                        "template_group" => $new_dt->getUniqueId(),
                        "preserve_uuids" => $clone_from_template,

                        "redis_prefix" => $redis_prefix,    // debug purposes only
                        "api_key" => $api_key,

                        "clone_and_link" => false,    // ?
                    ]
                );
                $pheanstalk->useTube('create_datatype_from_master')->put($payload, $priority, $delay);
            }

            // Copy the desired datatype
            $payload = json_encode(
                [
                    "user_id" => $user->getId(),
                    "datatype_id" => $new_dt->getId(),
                    "template_group" => $new_dt->getUniqueId(),
                    "preserve_uuids" => $clone_from_template,

                    "redis_prefix" => $redis_prefix,    // debug purposes only
                    "api_key" => $api_key,

                    "clone_and_link" => false,    // ?
                ]
            );
            $pheanstalk->useTube('create_datatype_from_master')->put($payload, $priority, $delay);


            // ----------------------------------------
            // Redirect the user to what will be the new datatype's landing page
            $url = $this->generateUrl('odr_datatype_landing', ['datatype_id' => $new_dt->getId()], false);
            $return['d'] = ['redirect_url' => $url];

        }
        catch (\Exception $e) {
            $source = 0xb16e5336;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }

        $response = new Response(json_encode($return));
        $response->headers->set('Content-Type', 'application/json');
        return $response;
    }
}
