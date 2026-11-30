<?php

/**
 * Open Data Repository Data Publisher
 * Entity Deletion Service
 * (C) 2015 by Nathan Stone (nate.stone@opendatarepository.org)
 * (C) 2015 by Alex Pires (ajpires@email.arizona.edu)
 * Released under the GPLv2
 *
 * Stores the code for ODR entities that require multiple database queries to properly delete.
 * Also stores the code to reverse the deletion.
 *
 */

namespace ODR\AdminBundle\Component\Service;

// Entities
use ODR\AdminBundle\Entity\DataFields;
use ODR\AdminBundle\Entity\DataRecord;
use ODR\AdminBundle\Entity\DataType;
use ODR\AdminBundle\Entity\DataTypeSpecialFields;
use ODR\AdminBundle\Entity\File;
use ODR\AdminBundle\Entity\Image;
use ODR\AdminBundle\Entity\Theme;
use ODR\OpenRepository\UserBundle\Entity\User as ODRUser;
// Events
use ODR\AdminBundle\Component\Event\DatafieldDeletedEvent;
use ODR\AdminBundle\Component\Event\DatafieldModifiedEvent;
use ODR\AdminBundle\Component\Event\DatarecordDeletedEvent;
use ODR\AdminBundle\Component\Event\DatarecordLinkStatusChangedEvent;
use ODR\AdminBundle\Component\Event\DatarecordModifiedEvent;
use ODR\AdminBundle\Component\Event\DatarecordUndeletedEvent;
use ODR\AdminBundle\Component\Event\DatatypeDeletedEvent;
use ODR\AdminBundle\Component\Event\DatatypeModifiedEvent;
use ODR\AdminBundle\Component\Event\FileDeletedEvent;
// Exceptions
use ODR\AdminBundle\Exception\ODRBadRequestException;
use ODR\AdminBundle\Exception\ODRConflictException;
use ODR\AdminBundle\Exception\ODRException;
use ODR\AdminBundle\Exception\ODRForbiddenException;
use ODR\AdminBundle\Exception\ODRNotFoundException;
// Services
// Symfony
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;


class EntityDeletionService
{

    // NOTE - $event_dispatcher is an instance of \Symfony\Component\Event\EventDispatcher in prod mode,
    //  and an instance of \Symfony\Component\Event\Debug\TraceableEventDispatcher in dev mode

    /**
     * @var string
     */
    private $odr_web_dir;

    /**
     * @var string
     */
    private $odr_files_directory;

    /**
     * @var string
     */
    private $odr_images_directory;


    /**
     * EntityDeletionService constructor.
     *
     * @param EntityManager $em
     * @param CacheService $cache_service
     * @param DatabaseInfoService $database_info_service
     * @param DatafieldInfoService $datafield_info_service
     * @param DatatreeInfoService $datatree_info_service
     * @param EntityMetaModifyService $entity_modify_service
     * @param PermissionsManagementService $permissions_service
     * @param TrackedJobService $tracked_job_service
     * @param ThemeInfoService $theme_info_service
     * @param EventDispatcherInterface $event_dispatcher
     * @param string $odr_web_dir
     * @param string $odr_files_directory
     * @param string $odr_images_directory
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly EntityManager $em,
        private readonly CacheService $cache_service,
        private readonly DatabaseInfoService $database_info_service,
        private readonly DatafieldInfoService $datafield_info_service,
        private readonly DatatreeInfoService $datatree_info_service,
        private readonly EntityMetaModifyService $entity_modify_service,
        private readonly PermissionsManagementService $permissions_service,
        private readonly TrackedJobService $tracked_job_service,
        private readonly ThemeInfoService $theme_info_service,
        private readonly EventDispatcherInterface $event_dispatcher,
        string $odr_web_dir,
        string $odr_files_directory,
        string $odr_images_directory,
        private readonly LoggerInterface $logger
    ) {
        // TODO - needed?
        $this->odr_web_dir = realpath($odr_web_dir);
        $this->odr_files_directory = $this->odr_web_dir.$odr_files_directory;
        $this->odr_images_directory = $this->odr_web_dir.$odr_images_directory;
    }


    /**
     * Deletes a datafield.
     *
     * @param DataFields $datafield
     * @param ODRUser $user
     *
     * @throws \Exception
     */
    public function deleteDatafield($datafield, $user)
    {
        $conn = null;

        try {
            // Going to need these later...
            $datafield_id = $datafield->getId();
            $datafield_uuid = $datafield->getFieldUuid();

            $typeclass = $datafield->getFieldType()->getTypeClass();
            $datatype = $datafield->getDataType();
            $grandparent_datatype = $datatype->getGrandparent();

            // --------------------
            // Ensure user has permissions to be doing this
            if (!$this->permissions_service->isDatatypeAdmin($user, $datatype))
                throw new ODRForbiddenException();
            // --------------------


            // Check that the datafield isn't being used for something else before deleting it
            $datatype_array = $this->database_info_service->getDatatypeArray($grandparent_datatype->getId(), false);    // don't want links
            $props = $this->datafield_info_service->canDeleteDatafield($datatype_array, $datatype->getId(), $datafield->getId());
            if ( !$props['can_delete'] )
                throw new ODRBadRequestException( $props['delete_message'] );


            // ----------------------------------------
            // Check whether any jobs that are currently running would interfere with the deletion
            //  of this datafield
            $new_job_data = [
                'job_type' => 'delete_datafield',
                'target_entity' => $datafield,
            ];

            $conflicting_job = $this->tracked_job_service->getConflictingBackgroundJob($new_job_data);
            if ( !is_null($conflicting_job) )
                throw new ODRConflictException('Unable to delete this Datafield, as it would interfere with an already running '.$conflicting_job.' job');


            // ----------------------------------------
            // Save which themes are going to get theme_datafield entries deleted
            $query = $this->em->createQuery(
               'SELECT t
                FROM ODR\AdminBundle\Entity\ThemeDataField AS tdf
                JOIN ODR\AdminBundle\Entity\ThemeElement AS te WITH tdf.themeElement = te
                JOIN ODR\AdminBundle\Entity\Theme AS t WITH te.theme = t
                WHERE tdf.dataField = :datafield
                AND tdf.deletedAt IS NULL AND te.deletedAt IS NULL AND t.deletedAt IS NULL'
            )->setParameters( ['datafield' => $datafield->getId()] );
            $all_datafield_themes = $query->getResult();
            /** @var Theme[] $all_datafield_themes */

            // Determine which groups will be affected by the deletion of this datafield
            $query = $this->em->createQuery(
               'SELECT g.id AS group_id
                FROM ODR\AdminBundle\Entity\GroupDatafieldPermissions AS gdfp
                JOIN ODR\AdminBundle\Entity\Group AS g WITH gdfp.group = g
                WHERE gdfp.dataField = :datafield
                AND gdfp.deletedAt IS NULL AND g.deletedAt IS NULL'
            )->setParameters( ['datafield' => $datafield->getId()] );
            $all_affected_groups = $query->getArrayResult();
//print '<pre>'.print_r($all_affected_groups, true).'</pre>';  //exit();

            // Save which users will need to have their permissions entries cleared since the
            //  groups got modified
            $query = $this->em->createQuery(
               'SELECT u.id AS user_id
                FROM ODR\AdminBundle\Entity\Group AS g
                JOIN ODR\AdminBundle\Entity\UserGroup AS ug WITH ug.group = g
                JOIN ODR\OpenRepository\UserBundle\Entity\User AS u WITH ug.user = u
                WHERE g.id IN (:groups)
                AND g.deletedAt IS NULL AND ug.deletedAt IS NULL'
            )->setParameters( ['groups' => $all_affected_groups] );
            $all_affected_users = $query->getArrayResult();
//print '<pre>'.print_r($all_affected_users, true).'</pre>'; exit();

            // Need to separately locate all super_admins, since they're going to need permissions
            //  cleared too
            $query = $this->em->createQuery(
               'SELECT u.id AS user_id
                FROM ODR\OpenRepository\UserBundle\Entity\User AS u
                WHERE u.roles LIKE :role'
            )->setParameters( ['role' => '%ROLE_SUPER_ADMIN%'] );
            $all_super_admins = $query->getArrayResult();

            // Merge the two lists together
            $all_affected_users = array_merge($all_affected_users, $all_super_admins);

            // Need to also delete the cache entries of all datatypes that have a field derived
            //  from the soon-to-be-deleted datafield
            $query = $this->em->createQuery(
               'SELECT ddt.id AS dt_id
                FROM ODR\AdminBundle\Entity\DataFields AS df
                JOIN ODR\AdminBundle\Entity\DataFields AS ddf WITH ddf.masterDataField = df
                JOIN ODR\AdminBundle\Entity\DataType AS ddt WITH ddf.dataType = ddt
                WHERE df.id = :datafield_to_delete
                AND df.deletedAt IS NULL AND ddf.deletedAt IS NULL AND ddt.deletedAt IS NULL'
            )->setParameters( ['datafield_to_delete' => $datafield->getId()] );
            $results = $query->getArrayResult();

            $datatypes_to_clear_cached_data = [];
            foreach ($results as $result) {
                $dt_id = $result['dt_id'];
                $datatypes_to_clear_cached_data[] = $dt_id;
            }


            // ----------------------------------------
            // Since this needs to make updates to multiple tables, use a transaction
            $conn = $this->em->getConnection();
            $conn->beginTransaction();

            $need_flush = false;

            // ----------------------------------------
            // Perform a series of DQL mass updates to immediately remove everything that could break if it wasn't deleted...
/*
            // ...datarecordfield entries
            $query = $this->em->createQuery(
               'UPDATE ODR\AdminBundle\Entity\DataRecordFields AS drf
                SET drf.deletedAt = :now
                WHERE drf.dataField = :datafield AND drf.deletedAt IS NULL'
            )->setParameters(
                array(
                    'now' => new \DateTime(),
                    'datafield' => $datafield->getId()
                )
            );
            $rows = $query->execute();
*/

            // ...theme_datafield entries
            $query = $this->em->createQuery(
               'UPDATE ODR\AdminBundle\Entity\ThemeDataField AS tdf
                SET tdf.deletedAt = :now, tdf.deletedBy = :deleted_by
                WHERE tdf.dataField = :datafield AND tdf.deletedAt IS NULL'
            )->setParameters(
                [
                    'now' => new \DateTime(),
                    'deleted_by' => $user->getId(),
                    'datafield' => $datafield->getId()
                ]
            );
            $rows = $query->execute();

            // ...datafield permissions
            $query = $this->em->createQuery(
               'UPDATE ODR\AdminBundle\Entity\GroupDatafieldPermissions AS gdfp
                SET gdfp.deletedAt = :now
                WHERE gdfp.dataField = :datafield AND gdfp.deletedAt IS NULL'
            )->setParameters(
                [
                    'now' => new \DateTime(),
                    'datafield' => $datafield->getId()
                ]
            );
            $rows = $query->execute();

            // ...render plugin instances
            $query = $this->em->createQuery(
               'UPDATE ODR\AdminBundle\Entity\RenderPluginInstance AS rpi
                SET rpi.deletedAt = :now
                WHERE rpi.dataField = :datafield AND rpi.deletedAt IS NULL'
            )->setParameters(
                [
                    'now' => new \DateTime(),
                    'datafield' => $datafield->getId()
                ]
            );
            $rows = $query->execute();

            // ...render plugin maps
            $query = $this->em->createQuery(
               'UPDATE ODR\AdminBundle\Entity\RenderPluginMap AS rpm
                SET rpm.deletedAt = :now
                WHERE rpm.dataField = :datafield AND rpm.deletedAt IS NULL'
            )->setParameters(
                [
                    'now' => new \DateTime(),
                    'datafield' => $datafield->getId()
                ]
            );
            $rows = $query->execute();

            // ...derived datafields
            $query = $this->em->createQuery(
               'UPDATE ODR\AdminBundle\Entity\DataFields AS df
                SET df.templateFieldUuid = NULL, df.masterDataField = NULL
                WHERE df.templateFieldUuid = :field_uuid'
            )->setParameters(
                [
                    'field_uuid' => $datafield->getFieldUuid()
                ]
            );
            $rows = $query->execute();

            // ...sidebar layout maps
            $query = $this->em->createQuery(
               'UPDATE ODR\AdminBundle\Entity\SidebarLayoutMap AS slm
                SET slm.deletedAt = :now
                WHERE slm.dataField = :datafield AND slm.deletedAt IS NULL'
            )->setParameters(
                [
                    'now' => new \DateTime(),
                    'datafield' => $datafield->getId()
                ]
            );
            $rows = $query->execute();


            // ----------------------------------------
            // Need to locate all other datatypes that are using this soon-to-be-deleted datafield
            //  as their name/sort field...
            $query = $this->em->createQuery(
               'SELECT dt
                FROM ODR\AdminBundle\Entity\DataTypeSpecialFields dtsf
                LEFT JOIN ODR\AdminBundle\Entity\DataType dt WITH dtsf.dataType = dt
                WHERE dtsf.dataField = :datafield_id AND dtsf.dataType != :datatype_id
                AND dtsf.deletedAt IS NULL'
            )->setParameters( ['datafield_id' => $datafield->getId(), 'datatype_id' => $datatype->getId()] );
            $results = $query->getResult();

            // ...and delete any mention that this field was used for a special purpose
            $query = $this->em->createQuery(
               'UPDATE ODR\AdminBundle\Entity\DataTypeSpecialFields AS dtsf
                SET dtsf.deletedAt = :now, dtsf.deletedBy = :deleted_by
                WHERE dtsf.dataField = :datafield
                AND dtsf.deletedAt IS NULL'
            )->setParameters(
                [
                    'now' => new \DateTime(),
                    'deleted_by' => $user->getId(),
                    'datafield' => $datafield->getId()
                ]
            );
            $rows = $query->execute();

            /** @var DataType[] $results */
            foreach ($results as $dt) {
                // Any datatypes this query finds had their name/sort fields changed, so they also need
                //  to rebuild their cache entries
                $this->cache_service->delete('datatype_'.$dt->getId().'_record_names');
                $this->cache_service->delete('datatype_'.$dt->getId().'_record_order');

                try {
                    $event = new DatatypeModifiedEvent($dt, $user, true);    // Also need to rebuild datarecord cache entries because they store sort/name field values
                    $this->event_dispatcher->dispatch($event, DatatypeModifiedEvent::NAME);
                }
                catch (\Exception) {
                    // ...don't want to rethrow the error since it'll interrupt everything after this
                    //  event
//                if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                    throw $e;
                }
            }


            // ----------------------------------------
            // Ensure that the datatype no longer thinks this datafield has a special purpose...
            // NOTE: external_id fields aren't allowed to be deleted, but keep for safety
            // NOTE: the rest of these aren't supposed to be used, but keep for the same reason
            $properties = [];

            // ...external id field
            if ( !is_null($datatype->getExternalIdField() )
                && $datatype->getExternalIdField()->getId() === $datafield->getId()
            ) {
                $properties['externalIdField'] = null;
            }

            // ...name field
            if ( !is_null($datatype->getNameField() )
                && $datatype->getNameField()->getId() === $datafield->getId()
            ) {
                $properties['nameField'] = null;
            }

            // ...background image field
            if ( !is_null($datatype->getBackgroundImageField() )
                && $datatype->getBackgroundImageField()->getId() === $datafield->getId()
            ) {
                $properties['backgroundImageField'] = null;
            }

            // ...sort field
            if ( !is_null($datatype->getSortField() )
                && $datatype->getSortField()->getId() === $datafield->getId()
            ) {
                $properties['sortField'] = null;
            }

            // Save any required changes
            if ( count($properties) > 0 ) {
                $need_flush = true;
                $this->entity_modify_service->updateDatatypeMeta($user, $datatype, $properties, true);    // don't flush
            }


            // ----------------------------------------
            // Now that nothing references the datafield, and no other action requires it to still
            //  exist, delete the meta entry...
            $query = $this->em->createQuery(
               'UPDATE ODR\AdminBundle\Entity\DataFieldsMeta AS dfm
                SET dfm.deletedAt = :now
                WHERE dfm.dataField = :datafield AND dfm.deletedAt IS NULL'
            )->setParameters(
                [
                    'now' => new \DateTime(),
                    'datafield' => $datafield->getId()
                ]
            );
            $rows = $query->execute();

            // ...and finally the datafield entry
            $query = $this->em->createQuery(
               'UPDATE ODR\AdminBundle\Entity\DataFields AS df
                SET df.deletedAt = :now, df.deletedBy = :deleted_by
                WHERE df = :datafield AND df.deletedAt IS NULL'
            )->setParameters(
                [
                    'now' => new \DateTime(),
                    'deleted_by' => $user->getId(),
                    'datafield' => $datafield->getId()
                ]
            );
            $rows = $query->execute();

            // No error encountered, commit changes
            $conn->commit();

            // Flushing needs to happen after committing the other queries
            if ( $need_flush )
                $this->em->flush();


            // ----------------------------------------
            // Deleting a datafield needs to update the master_revision property of its datatype
            if ( $datatype->getIsMasterType() )
                $this->entity_modify_service->incrementDatatypeMasterRevision($user, $datatype);

            if ( $typeclass === 'Radio' ) {
                // Faster to just delete the cached list of default radio options, rather than try to
                //  figure out specifics
                $this->cache_service->delete('default_radio_options');
            }
            else if ( $typeclass === 'Tag' ) {
                // Ensure that the cached tag hierarchy doesn't reference this datafield
                $this->cache_service->delete('cached_tag_tree_'.$grandparent_datatype->getId());
                $this->cache_service->delete('cached_template_tag_tree_'.$grandparent_datatype->getId());
            }

            // Inform that this datafield was deleted
            try {
                $event = new DatafieldDeletedEvent($datafield_id, $datafield_uuid, $datatype, $user);
                $this->event_dispatcher->dispatch($event, DatafieldDeletedEvent::NAME);
            }
            catch (\Exception $e) {
                // ...don't want to rethrow the error since it'll interrupt everything after this
                //  event
//                if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                    throw $e;
            }

            // Mark this datatype as updated
            try {
                $event = new DatatypeModifiedEvent($datatype, $user, true);    // Also need to rebuild datarecord cache entries in case they reference the datafield
                $this->event_dispatcher->dispatch($event, DatatypeModifiedEvent::NAME);
            }
            catch (\Exception $e) {
                // ...don't want to rethrow the error since it'll interrupt everything after this
                //  event
//                if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                    throw $e;
            }


            // ----------------------------------------
            // Delete derived datatype cache entries if needed
            foreach ($datatypes_to_clear_cached_data as $num => $dt_id)
                $this->cache_service->delete('cached_datatype_'.$dt_id);

            // Rebuild all cached theme entries the datafield belonged to
            foreach ($all_datafield_themes as $t)
                $this->theme_info_service->updateThemeCacheEntry($t->getParentTheme(), $user);

            // Wipe cached permission entries for all users affected by this
            foreach ($all_affected_users as $u) {
                $user_id = $u['user_id'];
                $this->cache_service->delete('user_'.$user_id.'_permissions');
            }

        }
        catch (\Exception $e) {
            // Don't commit changes if any error was encountered...
            if ( !is_null($conn) && $conn->isTransactionActive() )
                $conn->rollBack();

            $source = 0x8388a9ab;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }
    }


    /**
     * Deletes a datarecord.
     *
     * NOTE: changes made here should also be made in MassEditController::massdeleteAction(), though
     * complete parity won't be possible because of MassEdit's ability to delete multiple records
     * at once.
     *
     * @param DataRecord $datarecord
     * @param ODRUser $user
     * @param bool $fire_datarecord_modified_event APIController typically doesn't want to fire this event...
     *
     * @throws \Exception
     */
    public function deleteDatarecord($datarecord, $user, $fire_datarecord_modified_event = true)
    {
        $conn = null;

        try {
            // Going to need these
            $datarecord_id = $datarecord->getId();
            $datarecord_uuid = $datarecord->getUniqueId();


            // ----------------------------------------
            // Store whether this was a deletion for a top-level datarecord or not
            $datatype = $datarecord->getDataType();
            $parent_datarecord = $datarecord->getParent();

            $is_top_level = true;
            if ( $datatype->getId() !== $parent_datarecord->getDataType()->getId() )
                $is_top_level = false;


            // ----------------------------------------
            // Check whether any jobs that are currently running would interfere with the deletion
            //  of this datarecord
            $new_job_data = [
                'job_type' => 'delete_datarecord',
                'target_entity' => $datarecord,
            ];

            $conflicting_job = $this->tracked_job_service->getConflictingBackgroundJob($new_job_data);
            if ( !is_null($conflicting_job) )
                throw new ODRConflictException('Unable to delete this Datarecord, as it would interfere with an already running '.$conflicting_job.' job');


            // ----------------------------------------
            // Recursively locate all children of this datarecord
            $parent_ids = [];
            $parent_ids[] = $datarecord->getId();

            $datarecords_to_delete = [];
            $datarecords_to_delete[] = $datarecord->getId();

            while ( count($parent_ids) > 0 ) {
                // Can't use the grandparent datarecord property, because this deletion request
                //  could be for a datarecord that isn't top-level
                $query = $this->em->createQuery(
                   'SELECT dr.id AS dr_id
                    FROM ODR\AdminBundle\Entity\DataRecord AS parent
                    JOIN ODR\AdminBundle\Entity\DataRecord AS dr WITH dr.parent = parent
                    WHERE dr.id != parent.id AND parent.id IN (:parent_ids)
                    AND dr.deletedAt IS NULL AND parent.deletedAt IS NULL'
                )->setParameters( ['parent_ids' => $parent_ids] );
                $results = $query->getArrayResult();

                $parent_ids = [];
                foreach ($results as $result) {
                    $dr_id = $result['dr_id'];

                    $parent_ids[] = $dr_id;
                    $datarecords_to_delete[] = $dr_id;
                }
            }
//print '<pre>'.print_r($datarecords_to_delete, true).'</pre>';  exit();

            // Locate all datarecords that link to any of the datarecords that will be deleted...
            //  they will need to have their cache entries rebuilt
            $query = $this->em->createQuery(
               'SELECT DISTINCT(ancestor.id) AS ancestor_id
                FROM ODR\AdminBundle\Entity\LinkedDataTree AS ldt
                JOIN ODR\AdminBundle\Entity\DataRecord AS ancestor WITH ldt.ancestor = ancestor
                WHERE ldt.descendant IN (:datarecord_ids)
                AND ldt.deletedAt IS NULL AND ancestor.deletedAt IS NULL'
            )->setParameters( ['datarecord_ids' => $datarecords_to_delete] );
            $results = $query->getArrayResult();
            // NOTE - the grandparent record intentionally isn't loaded here...the DatarecordModifiedEvent
            //  and the DatarecordLinkStatusChangedEvent don't assume they're getting grandparent records

            $ancestor_datarecord_ids = [];
            foreach ($results as $result)
                $ancestor_datarecord_ids[] = $result['ancestor_id'];
//print '<pre>'.print_r($ancestor_datarecord_ids, true).'</pre>';  exit();


            // If the datarecord contains any datafields that are being used as a sortfield for
            //  other datatypes, then need to clear the default sort order for those datatypes
            $query = $this->em->createQuery(
               'SELECT DISTINCT(l_dt.id) AS dt_id
                FROM ODR\AdminBundle\Entity\DataRecord AS dr
                LEFT JOIN ODR\AdminBundle\Entity\DataType AS dt WITH dr.dataType = dt
                LEFT JOIN ODR\AdminBundle\Entity\DataFields AS df WITH df.dataType = dt
                LEFT JOIN ODR\AdminBundle\Entity\DataTypeSpecialFields AS dtsf WITH dtsf.dataField = df
                LEFT JOIN ODR\AdminBundle\Entity\DataType AS l_dt WITH dtsf.dataType = l_dt
                WHERE dr.id IN (:datarecords_to_delete) AND dtsf.field_purpose IN (:field_purposes)
                AND dr.deletedAt IS NULL AND dt.deletedAt IS NULL AND df.deletedAt IS NULL
                AND dtsf.deletedAt IS NULL AND l_dt.deletedAt IS NULL'
            )->setParameters(
                [
                    'datarecords_to_delete' => $datarecords_to_delete,
                    'field_purposes' => [
                        DataTypeSpecialFields::NAME_FIELD,
                        DataTypeSpecialFields::SORT_FIELD,
                    ]
                ]
            );
            $results = $query->getArrayResult();

            $datatypes_to_clear = [];
            foreach ($results as $result) {
                $dt_id = $result['dt_id'];
                $datatypes_to_clear[] = $dt_id;
            }


            // ----------------------------------------
            // Since this needs to make updates to multiple tables, use a transaction
            $conn = $this->em->getConnection();
            $conn->beginTransaction();

            // TODO - delete datarecordfield entries as well?
            // TODO - delete radio/tagSelection entries as well?

            // ...delete all linked_datatree entries that reference these datarecords
            $query = $this->em->createQuery(
               'UPDATE ODR\AdminBundle\Entity\LinkedDataTree AS ldt
                SET ldt.deletedAt = :now, ldt.deletedBy = :deleted_by
                WHERE (ldt.ancestor IN (:datarecord_ids) OR ldt.descendant IN (:datarecord_ids))
                AND ldt.deletedAt IS NULL'
            )->setParameters(
                [
                    'now' => new \DateTime(),
                    'deleted_by' => $user->getId(),
                    'datarecord_ids' => $datarecords_to_delete
                ]
            );
            $rows = $query->execute();

            // ...delete each meta entry for the datarecords to be deleted
            $query = $this->em->createQuery(
               'UPDATE ODR\AdminBundle\Entity\DataRecordMeta AS drm
                SET drm.deletedAt = :now
                WHERE drm.dataRecord IN (:datarecord_ids)
                AND drm.deletedAt IS NULL'
            )->setParameters(
                [
                    'now' => new \DateTime(),
                    'datarecord_ids' => $datarecords_to_delete
                ]
            );
            $rows = $query->execute();

            // ...delete all of the datarecords
            $query = $this->em->createQuery(
               'UPDATE ODR\AdminBundle\Entity\DataRecord AS dr
                SET dr.deletedAt = :now, dr.deletedBy = :deleted_by
                WHERE dr.id IN (:datarecord_ids)
                AND dr.deletedAt IS NULL'
            )->setParameters(
                [
                    'now' => new \DateTime(),
                    'deleted_by' => $user->getId(),
                    'datarecord_ids' => $datarecords_to_delete
                ]
            );
            $rows = $query->execute();

            // No error encountered, commit changes
//$conn->rollBack();
            $conn->commit();


            // -----------------------------------
            // Fire off an event notifying that this datarecord got deleted
            try {
                $event = new DatarecordDeletedEvent($datarecord_id, $datarecord_uuid, $datatype, $user);
                $this->event_dispatcher->dispatch($event, DatarecordDeletedEvent::NAME);
            }
            catch (\Exception $e) {
                // ...don't want to rethrow the error since it'll interrupt everything after this
                //  event
//                if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                    throw $e;
            }

            // If this was a top-level datarecord that just got deleted...
            if ( $is_top_level ) {
                // ...then ensure no other datarecords think they're still linked to it
                try {
                    $event = new DatarecordLinkStatusChangedEvent($ancestor_datarecord_ids, $datatype, $user, true);
                    $this->event_dispatcher->dispatch($event, DatarecordLinkStatusChangedEvent::NAME);
                }
                catch (\Exception) {
                    // ...don't want to rethrow the error since it'll interrupt everything after this
                    //  event
//                    if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                        throw $e;
                }
            }
            else {
                // ...if not, then mark this now-deleted datarecord's parent (and all its parents)
                //  as updated
                if ( $fire_datarecord_modified_event ) {
                    try {
                        $event = new DatarecordModifiedEvent($parent_datarecord, $user);
                        $this->event_dispatcher->dispatch($event, DatarecordModifiedEvent::NAME);
                    }
                    catch (\Exception) {
                        // ...don't want to rethrow the error since it'll interrupt everything after this
                        //  event
//                        if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                            throw $e;
                    }
                }
            }


            // ----------------------------------------
            // Reset cached name/sort entries for the datatypes found earlier
            foreach ($datatypes_to_clear as $num => $dt_id) {
                $this->cache_service->delete('datatype_'.$dt_id.'_record_names');
                $this->cache_service->delete('datatype_'.$dt_id.'_record_order');
            }

            // NOTE: don't actually need to delete cached graphs for the datatype...the relevant
            //  plugins will end up requesting new graphs without the files for the deleted records
        }
        catch (\Exception $e) {
            // Don't commit changes if any error was encountered...
            if ( !is_null($conn) && $conn->isTransactionActive() )
                $conn->rollBack();

            $source = 0x1d5d3aaf;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }
    }


    /**
     * Deletes a Datatype.
     *
     * @param DataType $datatype
     * @param ODRUser $user
     *
     * @throws \Exception
     */
    public function deleteDatatype($datatype, $user)
    {
        $conn = null;

        try {
            // Going to need these...
            $datatype_id = $datatype->getId();
            $datatype_uuid = $datatype->getUniqueId();

            $parent_datatype = $datatype->getParent();
            if ($parent_datatype->getDeletedAt() != null)
                throw new ODRNotFoundException('Grandparent Datatype');

            $grandparent_datatype = $datatype->getGrandparent();
            if ($grandparent_datatype->getDeletedAt() != null)
                throw new ODRNotFoundException('Grandparent Datatype');
            $grandparent_datatype_id = $grandparent_datatype->getId();

            $deleting_top_level_datatype = false;
            if ( $datatype_id === $grandparent_datatype_id )
                $deleting_top_level_datatype = true;


            // --------------------
            // Ensure user has permissions to be doing this
            if (!$this->permissions_service->isDatatypeAdmin($user, $datatype))
                throw new ODRForbiddenException();
            // --------------------

            // Don't directly delete a metadata datatype
//            if ( !is_null($datatype->getMetadataFor()) )
//                throw new ODRBadRequestException('Unable to delete a metadata datatype');

            // Don't delete a child datatype when it's derived from a template
            if ( !$deleting_top_level_datatype && !is_null($datatype->getMasterDataType()) )
                throw new ODRBadRequestException('Unable to delete a child datatype that is derived from a master template');

            // TODO - prevent datatype deletion when called from a linked dataype?  not sure if this is possible...


            // ----------------------------------------
            // Check whether any jobs that are currently running would interfere with the deletion
            //  of this datatype
            $new_job_data = [
                'job_type' => 'delete_datatype',
                'target_entity' => $datatype,
            ];

            $conflicting_job = $this->tracked_job_service->getConflictingBackgroundJob($new_job_data);
            if ( !is_null($conflicting_job) )
                throw new ODRConflictException('Unable to delete this Datatype, as it would interfere with an already running '.$conflicting_job.' job');


            // ----------------------------------------
            // Easier to handle updates to the "master_revision" and others before anything gets
            //  deleted...
            if ( $datatype->getIsMasterType() )
                $this->entity_modify_service->incrementDatatypeMasterRevision($user, $datatype);


            // ----------------------------------------
            // Locate ids of all datatypes that need deletion...can't just use grandparent datatype id
            //  since this could be a child datatype
            $datatree_array = $this->datatree_info_service->getDatatreeArray();

            $tmp = [$datatype->getId() => 0];
            $datatypes_to_delete = [$datatype->getId() => 0];

            // If datatype has metadata, delete metadata
            if ( !is_null($datatype->getMetadataDatatype()) )
                $datatypes_to_delete[ $datatype->getMetadataDatatype()->getId() ] = 0;

            while ( count($tmp) > 0 ) {
                $new_tmp = [];
                foreach ($tmp as $dt_id => $num) {
                    $child_datatype_ids = array_keys($datatree_array['descendant_of'], $dt_id);
                    foreach ($child_datatype_ids as $num => $child_datatype_id) {
                        $new_tmp[$child_datatype_id] = 0;
                        $datatypes_to_delete[$child_datatype_id] = 0;
                    }
                    unset( $tmp[$dt_id] );
                }
                $tmp = $new_tmp;
            }
            $datatypes_to_delete = array_keys($datatypes_to_delete);

            //print '<pre>'.print_r($datatypes_to_delete, true).'</pre>'; exit();

            // Need to also find which datafields are affected by this
            $query = $this->em->createQuery(
               'SELECT df.id AS df_id
                FROM ODR\AdminBundle\Entity\DataFields AS df
                WHERE df.dataType IN (:datatype_ids)
                AND df.deletedAt IS NULL'
            )->setParameters( ['datatype_ids' => $datatypes_to_delete] );
            $results = $query->getArrayResult();

            $datafields_to_delete = [];
            foreach ($results as $result)
                $datafields_to_delete[] = $result['df_id'];

            // If any of the datafields being deleted are being used as a name/sortfield for other
            //  datatypes, then need to clear two cache entries for those datatypes
            $query = $this->em->createQuery(
               'SELECT dt
                FROM ODR\AdminBundle\Entity\DataFields AS df
                JOIN ODR\AdminBundle\Entity\DataTypeSpecialFields AS dtsf WITH dtsf.dataField = df
                JOIN ODR\AdminBundle\Entity\DataType AS dt WITH dtsf.dataType = dt
                WHERE df.id IN (:datafields_to_delete)
                AND df.deletedAt IS NULL AND dtsf.deletedAt IS NULL AND dt.deletedAt IS NULL'
            )->setParameters(
                [ 'datafields_to_delete' => $datafields_to_delete ]
            );
            $results = $query->getResult();

            $datatypes_to_clear = [];
            foreach ($results as $dt) {
                /** @var DataType $dt */
                $datatypes_to_clear[ $dt->getId() ] = $dt;
            }

            // Don't need to fire off resets for datatypes that are getting deleted though
            foreach ($datatypes_to_delete as $num => $dt_id) {
                if ( isset($datatypes_to_clear[$dt_id]) )
                    unset( $datatypes_to_clear[$dt_id] );
            }


            // ----------------------------------------
            // Need to locate any datatypes that link to any of the datatypes being deleted
            $query = $this->em->createQuery(
               'SELECT ancestor
                FROM ODR\AdminBundle\Entity\DataType AS descendant
                JOIN ODR\AdminBundle\Entity\DataTree AS dt WITH dt.descendant = descendant
                JOIN ODR\AdminBundle\Entity\DataType AS ancestor WITH dt.ancestor = ancestor
                JOIN ODR\AdminBundle\Entity\DataTreeMeta AS dtm WITH dtm.dataTree = dt
                WHERE descendant.id IN (:datatypes_to_delete) AND dtm.is_link = 1
                AND descendant.deletedAt IS NULL AND dt.deletedAt IS NULL
                AND ancestor.deletedAt IS NULL'
            )->setParameters( ['datatypes_to_delete' => $datatypes_to_delete] );
            $results = $query->getResult();

            $linked_ancestor_datatypes = [];
            foreach ($results as $dt) {
                /** @var DataType $dt */
                $linked_ancestor_datatypes[ $dt->getId() ] = $dt;

                // This is for marking those datatype as updated after the link is broken, so don't
                //  want the grandparent datatypes here
            }

            // Don't need to update any ancestor datatypes that are getting deleted though
            foreach ($datatypes_to_delete as $num => $dt_id) {
                if ( isset($linked_ancestor_datatypes[$dt_id]) )
                    unset( $linked_ancestor_datatypes[$dt_id] );
            }

            // Need to also locate any datatypes that were linked to by any of the datatypes being
            //  deleted
            $query = $this->em->createQuery(
               'SELECT descendant
                FROM ODR\AdminBundle\Entity\DataType AS ancestor
                JOIN ODR\AdminBundle\Entity\DataTree AS dt WITH dt.ancestor = ancestor
                JOIN ODR\AdminBundle\Entity\DataType AS descendant WITH dt.descendant = descendant
                JOIN ODR\AdminBundle\Entity\DataTreeMeta AS dtm WITH dtm.dataTree = dt
                WHERE ancestor.id IN (:datatypes_to_delete) AND dtm.is_link = 1
                AND descendant.deletedAt IS NULL AND dt.deletedAt IS NULL
                AND ancestor.deletedAt IS NULL'
            )->setParameters( ['datatypes_to_delete' => $datatypes_to_delete] );
            $results = $query->getResult();

            $linked_descendant_datatypes = [];
            foreach ($results as $dt) {
                /** @var DataType $dt */
                $linked_descendant_datatypes[ $dt->getId() ] = $dt;

                // This is for marking those datatype as updated after the link is broken, so don't
                //  want the grandparent datatypes here
            }

            // Don't need to update any ancestor datatypes that are getting deleted though
            foreach ($datatypes_to_delete as $num => $dt_id) {
                if ( isset($linked_descendant_datatypes[$dt_id]) )
                    unset( $linked_descendant_datatypes[$dt_id] );
            }

            // Get the ids of all LinkedDataTree entries that need to be deleted
            $query = $this->em->createQuery(
               'SELECT ldt.id AS ldt_id
                FROM ODR\AdminBundle\Entity\LinkedDataTree AS ldt
                JOIN ODR\AdminBundle\Entity\DataRecord AS ancestor WITH ldt.ancestor = ancestor
                JOIN ODR\AdminBundle\Entity\DataRecord AS descendant WITH ldt.descendant = descendant
                WHERE (ancestor.dataType IN (:datatype_ids) OR descendant.dataType IN (:datatype_ids))
                AND ldt.deletedAt IS NULL AND ancestor.deletedAt IS NULL AND descendant.deletedAt IS NULL'
            )->setParameters( ['datatype_ids' => $datatypes_to_delete] );
            $results = $query->getArrayResult();

            $linked_datatrees_to_delete = [];
            foreach ($results as $ldt)
                $linked_datatrees_to_delete[ $ldt['ldt_id'] ] = 0;
            $linked_datatrees_to_delete = array_keys($linked_datatrees_to_delete);
            // There shouldn't be any duplicates here, since none of the datatypes getting deleted
            //  can link to each other


            // ----------------------------------------
            // If this is a template datatype, then need to ensure no derived datatypes point to
            //  the datatypes getting deleted...this is more of an issue for the child datatypes,
            //  which can't get deleted so long as they have a masterDataType
            $query = $this->em->createQuery(
               'SELECT dt
                FROM ODR\AdminBundle\Entity\DataType AS mdt
                JOIN ODR\AdminBundle\Entity\DataType AS dt WITH dt.masterDataType = mdt
                WHERE mdt.id IN (:datatypes_to_delete)
                AND mdt.deletedAt IS NULL AND dt.deletedAt IS NULL'
            )->setParameters( ['datatypes_to_delete' => $datatypes_to_delete] );
            $results = $query->getResult();

            $derived_datatypes_to_update = [];
            foreach ($results as $dt)
                $derived_datatypes_to_update[ $dt->getId() ] = $dt;


            // ----------------------------------------
            // Determine all Groups and all Users affected by this
            $query = $this->em->createQuery(
               'SELECT g.id AS group_id
                FROM ODR\AdminBundle\Entity\Group AS g
                WHERE g.dataType IN (:datatype_ids)
                AND g.deletedAt IS NULL'
            )->setParameters( ['datatype_ids' => $datatypes_to_delete] );
            $results = $query->getArrayResult();

            $groups_to_delete = [];
            foreach ($results as $result)
                $groups_to_delete[ $result['group_id'] ] = 0;
            $groups_to_delete = array_keys($groups_to_delete);

            //print '<pre>'.print_r($groups_to_delete, true).'</pre>';  exit();

            $query = $this->em->createQuery(
               'SELECT u.id AS user_id
                FROM ODR\AdminBundle\Entity\UserGroup AS ug
                JOIN ODR\OpenRepository\UserBundle\Entity\User AS u WITH ug.user = u
                WHERE ug.group IN (:groups) AND ug.deletedAt IS NULL'
            )->setParameters( ['groups' => $groups_to_delete] );
            $group_members = $query->getArrayResult();

            // Need to separately locate all super_admins, since they're going to need permissions
            //  cleared too
            $query = $this->em->createQuery(
               'SELECT u.id AS user_id
                FROM ODR\OpenRepository\UserBundle\Entity\User AS u
                WHERE u.roles LIKE :role'
            )->setParameters( ['role' => '%ROLE_SUPER_ADMIN%'] );
            $all_super_admins = $query->getArrayResult();

            // Merge the two lists together
            $all_affected_users = [];
            foreach ($group_members as $num => $u)
                $all_affected_users[ $u['user_id'] ] = 1;
            foreach ($all_super_admins as $num => $u)
                $all_affected_users[ $u['user_id'] ] = 1;
            $all_affected_users = array_keys($all_affected_users);

            // Locate all cached theme entries that need to be rebuilt...
            $query = $this->em->createQuery(
               'SELECT t.id AS theme_id
                FROM ODR\AdminBundle\Entity\Theme AS t
                JOIN ODR\AdminBundle\Entity\ThemeElement AS te WITH te.theme = t
                JOIN ODR\AdminBundle\Entity\ThemeDataType AS tdt WITH tdt.themeElement = te
                WHERE tdt.dataType IN (:datatype_ids)
                AND t.deletedAt IS NULL AND te.deletedAt IS NULL AND tdt.deletedAt IS NULL'
            )->setParameters( ['datatype_ids' => $datatypes_to_delete] );
            $results = $query->getArrayResult();

            $cached_themes_to_delete = [];
            foreach ($results as $result)
                $cached_themes_to_delete[ $result['theme_id'] ] = 0;
            $cached_themes_to_delete = array_keys($cached_themes_to_delete);

            //print '<pre>'.print_r($cached_themes_to_delete, true).'</pre>';  exit();


            // ----------------------------------------
            // Since this needs to make updates to multiple tables, use a transaction
            $conn = $this->em->getConnection();
            $conn->beginTransaction();

            /*
             * NOTE - the update queries can't use $em->createQuery(<DQL>)->execute(); because DQL
             * doesn't allow multi-table updates.
             *
             * Additionally, the update queries also can't use $conn->prepare(<SQL>)->execute();
             * because the SQL IN() clause typically won't be interpreted correctly by the underlying
             * database abstraction layer.
             *
             * These update queries have to use $conn->executeStatement(<SQL>) and explicit typehinting...
             * that way, Doctrine can rewrite the queries so the database abstraction layer can
             * interpret them correctly.
             */


            // ----------------------------------------
            // Delete the LinkedDataTree entries...the query could technically be done a different
            //  way, but this is consistent with the rest of the multi-table updates
            $query_str =
               'UPDATE odr_linked_data_tree AS ldt
                SET ldt.deletedAt = NOW(), ldt.deletedBy = '.$user->getId().'
                WHERE ldt.id IN (:ldt_ids)';
            $parameters = ['ldt_ids' => $linked_datatrees_to_delete];
            $types = ['ldt_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);


            // ----------------------------------------
/*
            // Delete Datarecord, DatarecordMeta, and DatarecordField entries
            $query_str =
               'UPDATE odr_data_record AS dr, odr_data_record_meta AS drm, odr_data_record_fields AS drf
                SET dr.deletedAt = NOW(), drm.deletedAt = NOW(), drf.deletedAt = NOW(), dr.deletedBy = '.$user->getId().'
                WHERE drm.data_record_id = dr.id AND drf.data_record_id = dr.id
                AND dr.data_type_id IN (:dt_ids)
                AND dr.deletedAt IS NULL AND drm.deletedAt IS NULL AND drf.deletedAt IS NULL';
            $parameters = array('dt_ids' => $datatypes_to_delete);
            $types = array('dt_ids' => ArrayParameterType::INTEGER);
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);
*/

            // ----------------------------------------
/*
            // Delete Datafields and their DatafieldMeta entries
            $query_str =
               'UPDATE odr_data_fields AS df, odr_data_fields_meta AS dfm
                SET df.deletedAt = NOW(), df.deletedBy = '.$user->getId().', dfm.deletedAt = NOW()
                WHERE dfm.data_field_id = df.id AND df.data_type_id IN (:dt_ids)
                AND df.deletedAt IS NULL AND dfm.deletedAt IS NULL';
            $parameters = array('dt_ids' => $datatypes_to_delete);
            $types = array('dt_ids' => ArrayParameterType::INTEGER);
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);
*/

            // Delete all DatatypeSpecialField entries for the datatypes that are getting deleted
            $query_str =
               'UPDATE odr_data_type_special_fields AS dtsf
                SET dtsf.deletedAt = NOW(), dtsf.deletedBy = '.$user->getId().'
                WHERE dtsf.data_type_id IN (:dt_ids) OR dtsf.data_field_id IN (:df_ids)
                AND dtsf.deletedAt IS NULL';
            $parameters = ['dt_ids' => $datatypes_to_delete, 'df_ids' => $datafields_to_delete];
            $types = ['dt_ids' => ArrayParameterType::INTEGER, 'df_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);


            // ----------------------------------------
            // Delete all StoredSearchKey entries for the datatypes that are getting deleted
            $query_str =
               'UPDATE odr_stored_search_keys AS ssk
                SET ssk.deletedAt = NOW(), ssk.deletedBy = '.$user->getId().'
                WHERE ssk.data_type_id IN (:dt_ids)
                AND ssk.deletedAt IS NULL';
            $parameters = ['dt_ids' => $datatypes_to_delete];
            $types = ['dt_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);


            // ----------------------------------------
/*
            // Delete all ThemeDatatype entries
            $query_str =
               'UPDATE odr_theme_data_type AS tdt, odr_theme_element AS te, odr_theme AS t
                SET tdt.deletedAt = NOW(), tdt.deletedBy = '.$user->getId().'
                WHERE tdt.theme_element_id = te.id AND te.theme_id = t.id
                AND t.data_type_id IN (:dt_ids)
                AND tdt.deletedAt IS NULL AND te.deletedAt IS NULL AND t.deletedAt IS NULL';
            $parameters = array('dt_ids' => $datatypes_to_delete);
            $types = array('dt_ids' => ArrayParameterType::INTEGER);
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);
*/

            // Delete any leftover ThemeDatatype entries that refer to $datatypes_to_delete...these would be other datatypes linking to the ones being deleted
            // (if block above is commented, then it'll also arbitrarily delete themeDatatype entries for child datatypes)
            $query_str =
               'UPDATE odr_theme_data_type AS tdt
                SET tdt.deletedAt = NOW(), tdt.deletedBy = '.$user->getId().'
                WHERE tdt.data_type_id IN (:dt_ids)
                AND tdt.deletedAt IS NULL';
            $parameters = ['dt_ids' => $datatypes_to_delete];
            $types = ['dt_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);
/*
            // Delete all ThemeDatafield entries
            $query_str =
               'UPDATE odr_theme_data_field AS tdf, odr_theme_element AS te, odr_theme AS t
                SET tdf.deletedAt = NOW(), tdf.deletedBy = '.$user->getId().'
                WHERE tdf.theme_element_id = te.id AND te.theme_id = t.id
                AND t.data_type_id IN (:dt_ids)
                AND tdf.deletedAt IS NULL AND te.deletedAt IS NULL AND t.deletedAt IS NULL';
            $parameters = array('dt_ids' => $datatypes_to_delete);
            $types = array('dt_ids' => ArrayParameterType::INTEGER);
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);
*/
/*
            // Delete all ThemeElement and ThemeElementMeta entries
            $query_str =
               'UPDATE odr_theme_element AS te, odr_theme_element_meta AS tem, odr_theme AS t
                SET te.deletedAt = NOW(), tem.deletedAt = NOW(), te.deletedBy = '.$user->getId().'
                WHERE tem.theme_element_id = te.id AND te.theme_id = t.id
                AND t.data_type_id IN (:dt_ids)
                AND te.deletedAt IS NULL AND tem.deletedAt IS NULL AND t.deletedAt IS NULL';
            $parameters = array('dt_ids' => $datatypes_to_delete);
            $types = array('dt_ids' => ArrayParameterType::INTEGER);
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);
*/

            // Delete all Theme and ThemeMeta entries
            $query_str =
               'UPDATE odr_theme AS t, odr_theme_meta AS tm
                SET t.deletedAt = NOW(), tm.deletedAt = NOW(), t.deletedBy = '.$user->getId().'
                WHERE tm.theme_id = t.id AND t.data_type_id IN (:dt_ids)
                AND t.deletedAt IS NULL AND tm.deletedAt IS NULL';
            $parameters = ['dt_ids' => $datatypes_to_delete];
            $types = ['dt_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);


            // ----------------------------------------
            // Get the ids of all DataTree entries that need to be deleted
            $query = $this->em->createQuery(
               'SELECT dt.id AS dt_id
                FROM ODR\AdminBundle\Entity\DataTree AS dt
                JOIN ODR\AdminBundle\Entity\DataType AS ancestor WITH dt.ancestor = ancestor
                JOIN ODR\AdminBundle\Entity\DataType AS descendant WITH dt.descendant = descendant
                WHERE (ancestor.id IN (:datatype_ids) OR descendant.id IN (:datatype_ids))
                AND dt.deletedAt IS NULL AND ancestor.deletedAt IS NULL AND descendant.deletedAt IS NULL'
            )->setParameters( ['datatype_ids' => $datatypes_to_delete] );
            $results = $query->getArrayResult();

            $datatree_ids = [];
            foreach ($results as $dt)
                $datatree_ids[] = $dt['dt_id'];
            // Shouldn't need to worry about duplicates...

            // NOTE: don't need to worry about "secondary" datatree entries either...there are three
            //  possibilities for the datatype being deleted...
            // 1) the datatype is the ancestor, and is top-level...in which case every childtype that
            //    could have a "secondary" datatree is getting deleted anyways
            // 2) the datatype is the ancestor, and is a childtype...in which case its datatree
            //    entry will get deleted so there's no reference left
            // 3) the datatype is the descendant...in which case all of its datatree entries get
            //    deleted anyways, so there's nothing leftover to have a "secondary" datatree

            // Delete all Datatree and DatatreeMeta entries
            $query_str =
               'UPDATE odr_data_tree AS dt, odr_data_tree_meta AS dtm
                SET dt.deletedAt = NOW(), dtm.deletedAt = NOW(), dt.deletedBy = '.$user->getId().'
                WHERE dtm.data_tree_id = dt.id AND dt.id IN (:dt_ids)
                AND dt.deletedAt IS NULL AND dtm.deletedAt IS NULL';
            $parameters = ['dt_ids' => $datatree_ids];
            $types = ['dt_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);


            // ----------------------------------------
/*
            // Delete Group, GroupMeta, GroupDatatypePermission, and GroupDatafieldPermission entries
            $query_str =
               'UPDATE odr_group AS g, odr_group_meta AS gm, odr_group_datatype_permissions AS gdtp, odr_group_datafield_permissions AS gdfp
                SET g.deletedAt = NOW(), gm.deletedAt = NOW(), gdtp.deletedAt = NOW(), gdfp.deletedAt = NOW(), g.deletedBy = '.$user->getId().'
                WHERE g.data_type_id IN (:dt_ids)
                AND gm.group_id = g.id AND gdtp.data_type_id = g.id AND gdfp.data_type_id = g.id
                AND g.deletedAt IS NULL AND gm.deletedAt IS NULL AND gdtp.deletedAt IS NULL AND gdfp.deletedAt IS NULL';
            $parameters = array('dt_ids' => $datatypes_to_delete);
            $types = array('dt_ids' => ArrayParameterType::INTEGER);
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);
*/

            // Remove members from the Groups for this Datatype
            $query_str =
               'UPDATE odr_user_group AS ug
                SET ug.deletedAt = NOW(), ug.deletedBy = '.$user->getId().'
                WHERE ug.group_id IN (:ug_ids)
                AND ug.deletedAt IS NULL';
            $parameters = ['ug_ids' => $groups_to_delete];
            $types = ['ug_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);


            // ----------------------------------------
            // Delete all RenderPluginInstance entries
            $query_str =
               'UPDATE odr_render_plugin_instance AS rpi
                SET rpi.deletedAt = NOW()
                WHERE rpi.data_type_id IN (:dt_ids) OR rpi.data_field_id IN (:df_ids)
                AND rpi.deletedAt IS NULL';
            $parameters = ['dt_ids' => $datatypes_to_delete, 'df_ids' => $datafields_to_delete];
            $types = ['dt_ids' => ArrayParameterType::INTEGER, 'df_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);

            // Delete all RenderPluginMap entries
            $query_str =
               'UPDATE odr_render_plugin_map AS rpm
                SET rpm.deletedAt = NOW()
                WHERE rpm.data_type_id IN (:dt_ids) OR rpm.data_field_id IN (:df_ids)
                AND rpm.deletedAt IS NULL';
            $parameters = ['dt_ids' => $datatypes_to_delete, 'df_ids' => $datafields_to_delete];
            $types = ['dt_ids' => ArrayParameterType::INTEGER, 'df_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);


            // ----------------------------------------
            // Delete all SidebarLayoutMap entries
            $query_str =
               'UPDATE odr_sidebar_layout_map AS slm
                SET slm.deletedAt = NOW()
                WHERE slm.data_type_id IN (:dt_ids) OR slm.data_field_id IN (:df_ids)
                AND slm.deletedAt IS NULL';
            $parameters = ['dt_ids' => $datatypes_to_delete, 'df_ids' => $datafields_to_delete];
            $types = ['dt_ids' => ArrayParameterType::INTEGER, 'df_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);

            // Delete all SidebarLayoutPreferences entries
            $query_str =
               'UPDATE odr_sidebar_layout_preferences AS slp, odr_sidebar_layout AS sl
                SET slp.deletedAt = NOW()
                WHERE sl.data_type_id IN (:dt_ids)
                AND slp.sidebar_layout_id = sl.id
                AND slp.deletedAt IS NULL AND sl.deletedAt IS NULL';
            $parameters = ['dt_ids' => $datatypes_to_delete];
            $types = ['dt_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);

            // Delete all SidebarLayout and SidebarLayoutMeta entries
            $query_str =
               'UPDATE odr_sidebar_layout AS sl, odr_sidebar_layout_meta AS slm
                SET sl.deletedAt = NOW(), slm.deletedAt = NOW(), sl.deletedBy = '.$user->getId().'
                WHERE slm.sidebar_layout_id = sl.id AND sl.data_type_id IN (:dt_ids)
                AND sl.deletedAt IS NULL AND slm.deletedAt IS NULL';
            $parameters = ['dt_ids' => $datatypes_to_delete];
            $types = ['dt_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);

            // Update all SidebarLayoutMeta entries that have this datatype as an inverse...
            $query_str =
               'UPDATE odr_sidebar_layout AS sl, odr_sidebar_layout_meta AS slm
                SET sl.deletedAt = NOW(), slm.deletedAt = NOW(), sl.deletedBy = '.$user->getId().'
                WHERE slm.sidebar_layout_id = sl.id AND slm.inverse_datatype_id IN (:dt_ids)
                AND sl.deletedAt IS NULL AND slm.deletedAt IS NULL';
            $parameters = ['dt_ids' => $datatypes_to_delete];
            $types = ['dt_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);


            // ----------------------------------------
            // Delete all Datatype and DatatypeMeta entries
            $query_str =
               'UPDATE odr_data_type AS dt, odr_data_type_meta AS dtm
                SET dt.deletedAt = NOW(), dtm.deletedAt = NOW(), dt.deletedBy = '.$user->getId().'
                WHERE dtm.data_type_id = dt.id AND dt.id IN (:dt_ids)
                AND dt.deletedAt IS NULL AND dtm.deletedAt IS NULL';
            $parameters = ['dt_ids' => $datatypes_to_delete];
            $types = ['dt_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);

            // Update all Datatypes which were derived from these Datatypes
            $derived_datatype_list = array_keys($derived_datatypes_to_update);

            $query_str =
               'UPDATE odr_data_type AS dt
                SET dt.master_datatype_id = NULL
                WHERE dt.id IN (:dt_ids)
                AND dt.deletedAt IS NULL AND dt.deletedAt IS NULL';
            $parameters = ['dt_ids' => $derived_datatype_list];
            $types = ['dt_ids' => ArrayParameterType::INTEGER];
            $rowsAffected = $conn->executeStatement($query_str, $parameters, $types);


            // ----------------------------------------
            // No error encountered, commit changes
            $conn->commit();


            // ----------------------------------------
            // Notify which datatype got deleted
            try {
                $event = new DatatypeDeletedEvent($datatype_id, $datatype_uuid, $user, $deleting_top_level_datatype);
                $this->event_dispatcher->dispatch($event, DatatypeDeletedEvent::NAME);
            }
            catch (\Exception $e) {
                // ...unlike most other events, kind of want to throw errors here if they occur
//                if ( $this->container->getParameter('kernel.environment') === 'dev' )
                    throw $e;
            }


            // ----------------------------------------
            // There could be a lot of datatypes that need updated, so try to reduce the number of
            //  events fired off
            $datatypes_needing_events = [];

            // If the datatype that just got deleted was not a top-level...
            if ( !$deleting_top_level_datatype ) {
                $datatypes_needing_events[ $parent_datatype->getId() ] = $parent_datatype;
                // This also means the grandparent datatype will get updated, so the subsequent
                //  arrays don't need to duplicate that work
            }

            // If a datatype was using one of the now-deleted fields as a name/sort field...
            foreach ($datatypes_to_clear as $dt_id => $dt) {
                // Don't need to directly check $deleting_top_level_datatype here...the only part
                //  that matters is this if statement
                if ( $dt_id !== $grandparent_datatype_id )
                    $datatypes_needing_events[ $dt_id ] = $dt;
            }
            // ...or if a datatype linked to one of the now-deleted datatypes
            foreach ($linked_ancestor_datatypes as $dt_id => $dt) {
                // Don't need to directly check $deleting_top_level_datatype here...the only part
                //  that matters is this if statement
                if ( $dt_id !== $grandparent_datatype_id )
                    $datatypes_needing_events[ $dt_id ] = $dt;
            }
            // ...or if a datatype used one of these now-deleted datatypes as a master datatype
            foreach ($derived_datatypes_to_update as $dt_id => $dt)
                $datatypes_needing_events[ $dt_id ] = $dt;

            // All these cases need to fire off a modified event for the datatype...
            foreach ($datatypes_needing_events as $dt_id => $dt) {
                try {
                    $event = new DatatypeModifiedEvent($dt, $user, true);    // ...and they all need to rebuild cache entries
                    $this->event_dispatcher->dispatch($event, DatatypeModifiedEvent::NAME);
                }
                catch (\Exception $e) {
                    // ...unlike most other events, kind of want to throw errors here if they occur
//                    if ( $this->container->getParameter('kernel.environment') === 'dev' )
                        throw $e;
                }
            }

            // These cache entries also needs to be deleted when name/sort fields are changed
            foreach ($datatypes_to_clear as $dt_id => $dt) {
                $this->cache_service->delete('datatype_'.$dt_id.'_record_names');
                $this->cache_service->delete('datatype_'.$dt_id.'_record_order');
            }

            // This cache entries should also be deleted when linked datatypes are changed
            foreach ($linked_ancestor_datatypes as $dt_id => $dt)
                $this->cache_service->delete('associated_datatypes_for_'.$dt_id);
            foreach ($linked_descendant_datatypes as $dt_id => $dt)
                $this->cache_service->delete('inverse_associated_datatypes_for_'.$dt_id);


            // ----------------------------------------
            // Also need to delete cached theme stuff that references these datatypes...
            foreach ($cached_themes_to_delete as $num => $t_id)
                $this->cache_service->delete('cached_theme_'.$t_id);

            // ...as well as any permissions
            foreach ($all_affected_users as $user_id)
                $this->cache_service->delete('user_'.$user_id.'_permissions');

            // There are a couple other cache entries that might have referenced this datatype
            $this->cache_service->delete('dashboard_'.$grandparent_datatype_id);
            $this->cache_service->delete('dashboard_'.$grandparent_datatype_id.'_public_only');

            $this->cache_service->delete('default_radio_options');
        }
        catch (\Exception $e) {
            // Don't commit changes if any error was encountered...
            if ( !is_null($conn) && $conn->isTransactionActive() )
                $conn->rollBack();

            $source = 0x1b7df498;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }
    }


    /**
     * Deletes the given file.
     *
     * @param File $file
     * @param ODRUser $user
     */
    public function deleteFile($file, $user)
    {
        try {
            // Going to need these
            $file_id = $file->getId();
            $datafield = $file->getDataField();
            $datarecord = $file->getDataRecord();


            // -----------------------------------
            // Delete the decrypted version of this file from the server, if it exists
//            $file_upload_path = $this->odr_web_dir.'/uploads/files/';  // TODO
//            $filename = 'File_'.$file->getId().'.'.$file->getExt();
//            $absolute_path = realpath($file_upload_path).'/'.$filename;
//
//            if ( file_exists($absolute_path) )
//                unlink($absolute_path);

            $filename = 'File_'.$file->getId().'.'.$file->getExt();
            $accessible_filepath = $this->odr_web_dir.$this->odr_files_directory.'/'.$filename;

            if ( file_exists($accessible_filepath) )
                unlink($accessible_filepath);


            // Mark the file as deleted in the database
            $file_meta = $file->getFileMeta();
            $file_meta->setDeletedAt(new \DateTime());
            $this->em->persist($file_meta);

            $file->setDeletedBy($user);
            $file->setDeletedAt(new \DateTime());
            $this->em->persist($file);

            $this->em->flush();


            // -----------------------------------
            // Notify that a file got deleted...
            try {
                $event = new FileDeletedEvent($file_id, $datafield, $datarecord, $user);
                $this->event_dispatcher->dispatch($event, FileDeletedEvent::NAME);
            }
            catch (\Exception $e) {
                // ...don't particularly want to rethrow the error since it'll interrupt
                //  everything downstream of the event (such as file encryption...), but
                //  having the error disappear is less ideal on the dev environment...
//                if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                   throw $e;
            }

            // ...and that something happened to the datafield...
            try {
                $event = new DatafieldModifiedEvent($datafield, $user);
                $this->event_dispatcher->dispatch($event, DatafieldModifiedEvent::NAME);
            }
            catch (\Exception $e) {
                // ...don't want to rethrow the error since it'll interrupt everything after this
                //  event
//                if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                    throw $e;
            }

            // ...and finally that something happened to the datarecord
            try {
                $event = new DatarecordModifiedEvent($datarecord, $user);
                $this->event_dispatcher->dispatch($event, DatarecordModifiedEvent::NAME);
            }
            catch (\Exception $e) {
                // ...don't want to rethrow the error since it'll interrupt everything after this
                //  event
//                if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                    throw $e;
            }
        }
        catch (\Exception $e) {
            $source = 0xcec4fdf6;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }
    }


    /**
     * Deletes the given image.
     *
     * @param Image $image
     * @param ODRUser $user
     */
    public function deleteImage($image, $user)
    {
        try {
            // Ensure this only works on the original image
            if ( !is_null($image->getParent()) )
                $image = $image->getParent();

            // Going to need these
            $datafield = $image->getDataField();
            $datarecord = $image->getDataRecord();


            // -----------------------------------
            // Load all alternate sizes of the original image (currently just a thumbnail) and delete
            //  them
            /** @var Image[] $all_images */
            $all_images = $this->em->getRepository('ODR\AdminBundle\Entity\Image')->findBy(
                ['parent' => $image->getId()]
            );
            $all_images[] = $image;
            $image_meta = $image->getImageMeta();

//            foreach ($images as $img) {
//                // Ensure no decrypted version of any of the thumbnails exist on the server
//                $image_upload_path = $this->odr_web_dir.'/uploads/images/';
//                $filename = 'Image_'.$img->getId().'.'.$img->getExt();
//                $absolute_path = realpath($image_upload_path).'/'.$filename;
//
//                if ( file_exists($absolute_path) )
//                    unlink($absolute_path);
//
//                // Delete the alternate sized image from the database
//                $img->setDeletedBy($user);
//                $img->setDeletedAt(new \DateTime());
//                $this->em->persist($img);
//            }
//
//            // Ensure no decrypted version of the original image exists on the server
//            $image_upload_path = $this->odr_web_dir.'/uploads/images/';
//            $filename = 'Image_'.$image->getId().'.'.$image->getExt();
//            $absolute_path = realpath($image_upload_path).'/'.$filename;
//
//            if ( file_exists($absolute_path) )
//                unlink($absolute_path);


//            // Delete the image's meta entry
//            $image_meta = $image->getImageMeta();
//            $image_meta->setDeletedAt(new \DateTime());
//            $this->em->persist($image_meta);
//
//            // Delete the image
//            $image->setDeletedBy($user);
//            $image->setDeletedAt(new \DateTime());
//            $this->em->persist($image);


            foreach ($all_images as $img) {
                $filename = 'Image_'.$img->getId().'.'.$img->getExt();
                $accessible_filepath = $this->odr_web_dir.$this->odr_images_directory.'/'.$filename;

                if ( file_exists($accessible_filepath) )
                    unlink($accessible_filepath);

                // Mark the image as deleted in the database
                $img->setDeletedBy($user);
                $img->setDeletedAt(new \DateTime());
                $this->em->persist($img);
            }

            // Also mark the original image's meta entry as deleted
            $image_meta->setDeletedAt(new \DateTime());
            $this->em->persist($image_meta);

            $this->em->flush();


            // ----------------------------------------
            // Notify that something happened to the datafield...
            try {
                $event = new DatafieldModifiedEvent($datafield, $user);
                $this->event_dispatcher->dispatch($event, DatafieldModifiedEvent::NAME);
            }
            catch (\Exception $e) {
                // ...don't want to rethrow the error since it'll interrupt everything after this
                //  event
//                if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                    throw $e;
            }

            // ...and to the datarecord
            try {
                $event = new DatarecordModifiedEvent($datarecord, $user);
                $this->event_dispatcher->dispatch($event, DatarecordModifiedEvent::NAME);
            }
            catch (\Exception $e) {
                // ...don't want to rethrow the error since it'll interrupt everything after this
                //  event
//                if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                    throw $e;
            }
        }
        catch (\Exception $e) {
            $source = 0x2d7604fa;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }
    }


    /**
     * Undeletes a datarecord, restoring it back to the most recent state.
     *
     * @param ODRUser $user
     * @param int|null $datarecord_id
     * @param string|null $datarecord_uuid
     *
     * @throws \Exception
     */
    public function undeleteDatarecord($user, $datarecord_id = null, $datarecord_uuid = null)
    {
        $conn = null;

        try {
            // Need exactly one method of identifying the datarecord
            if ( (is_null($datarecord_id) && is_null($datarecord_uuid))
                || (!is_null($datarecord_id) && !is_null($datarecord_uuid))
            ) {
                throw new ODRBadRequestException('EntityDeletionService::undeleteDatarecord(): must have either a datarecord_id or a datarecord_uuid');
            }


            // ----------------------------------------
            // Just going to bypass doctrine entirely
            $conn = $this->em->getConnection();

            // First step is to locate the target datarecord and when it was deleted
            $error_str = '';
            $params = [];
            $query =
               'SELECT dr.data_type_id AS dt_id, dr.parent_id AS parent_id, dr.id AS dr_id, dr.deletedAt
                FROM odr_data_record dr
                WHERE ';
            if ( !is_null($datarecord_id) ) {
                $query .= ' dr.id = :dr_id';
                $params = ['dr_id' => $datarecord_id];
                $error_str = 'datarecord '.$datarecord_id;
            }
            else {
                $query .= ' dr.unique_id = :dr_uuid';
                $params = ['dr_uuid' => $datarecord_uuid];
                $error_str = 'datarecord "'.$datarecord_uuid.'"';
            }
            $results = $conn->executeQuery($query, $params)->fetchAllAssociative();

            if ( empty($results) )
                throw new ODRBadRequestException('EntityDeletionService::undeleteDatarecord(): '.$error_str.' does not exist');

            $target_datatype_id = $results[0]['dt_id'];
            $parent_datarecord_id = $results[0]['parent_id'];
            $target_datarecord_id = $results[0]['dr_id'];
            $deletedAt = $results[0]['deletedAt'];

            if ( is_null($deletedAt) )
                throw new ODRBadRequestException('EntityDeletionService::undeleteDatarecord(): '.$error_str.' is not deleted');

            $is_top_level = true;
            if ( $target_datarecord_id !== $parent_datarecord_id )
                $is_top_level = false;


            // This undeletion only needs to modify the datarecord, datarecordMeta, and linkedDatatree
            //  tables to do its job...but despite the use of a transaction during deletion, there's
            //  the possibility that entities deleted during the "most recent deletion" don't have
            //  the exact same deletedAt value.
            $entities_to_undelete = [
                'datarecord' => [],
                'datarecordMeta' => [],
                'linkedDatatree' => [],
                'ancestor_records' => [],
                'descendant_records' => []
            ];
            $entities_to_undelete['datarecord'][] = $target_datarecord_id;

            // Therefore, going to use a datetime range to filter down the rest of the entities
            $exact_date = new \DateTime($deletedAt);
            $deleted_after = $exact_date->sub( new \DateInterval('PT10S') )->format('Y-m-d H:i:s');
            // Have to add double the interval subtracted earlier
            $deleted_before = $exact_date->add( new \DateInterval('PT20S') )->format('Y-m-d H:i:s');


            // ----------------------------------------
            // Second step is to locate all of the previously deleted record's children that were
            //  also deleted at roughly the same time
            $parent_ids = [];
            $parent_ids[] = $target_datarecord_id;

            $types = ['parent_ids' => ArrayParameterType::INTEGER, 'deleted_after' => ParameterType::STRING, 'deleted_before' => ParameterType::STRING];
            while ( count($parent_ids) > 0 ) {
                // Can't use the grandparent datarecord property, because this deletion request
                //  could be for a datarecord that isn't top-level
                $query =
                   'SELECT dr.id AS dr_id
                    FROM odr_data_record AS dr
                    WHERE dr.id != dr.parent_id AND dr.parent_id IN (:parent_ids)
                    AND dr.deletedAt IS NOT NULL
                    AND dr.deletedAt >= :deleted_after AND dr.deletedAt <= :deleted_before';
                $params = ['parent_ids' => $parent_ids, 'deleted_after' => $deleted_after, 'deleted_before' => $deleted_before];
                $results = $conn->executeQuery($query, $params, $types)->fetchAllAssociative();

                $parent_ids = [];
                foreach ($results as $result) {
                    $dr_id = $result['dr_id'];

                    $parent_ids[] = $dr_id;
                    $entities_to_undelete['datarecord'][] = $dr_id;
                }
            }

            // Locate the most recent datarecordMeta entry for these datarecords...not going to use
            //  the date range here in case that returns multiple entities
            $tmp = [];
            $query =
               'SELECT drm.id AS drm_id, drm.data_record_id AS dr_id
                FROM odr_data_record_meta drm
                WHERE drm.data_record_id IN (:datarecord_ids)
                ORDER BY drm.data_record_id ASC, drm.id DESC';
            $params = ['datarecord_ids' => $entities_to_undelete['datarecord']];
            $types = ['datarecord_ids' => ArrayParameterType::INTEGER];
            $results = $conn->executeQuery($query, $params, $types)->fetchAllAssociative();

            foreach ($results as $result) {
                $drm_id = $result['drm_id'];
                $dr_id = $result['dr_id'];

                if ( !isset($tmp[$dr_id]) ) {
                    // Could only be one datarecordMeta entry for the datarecord
                    $tmp[$dr_id] = $drm_id;
                }
                else if ( $tmp[$dr_id] < $drm_id ) {
                    // Otherwise, the most recent datarecordMeta entry is guaranteed to have the
                    //  larger id
                    $tmp[$dr_id] = $drm_id;
                }
            }

            // Store the most recent datarecordMeta entries
            $entities_to_undelete['datarecordMeta'] = array_values($tmp);

            // Locate the remote records that linked to these deleted datarecords, if any
            $query =
               'SELECT ldt.id AS ldt_id, ancestor_dr.id AS dr_id, ancestor_dr.data_type_id AS dt_id
                FROM odr_linked_data_tree ldt
                JOIN odr_data_record ancestor_dr ON ldt.ancestor_id = ancestor_dr.id
                WHERE ldt.descendant_id IN (:datarecord_ids)
                AND ldt.deletedAt >= :deleted_after AND ldt.deletedAt <= :deleted_before
                AND ancestor_dr.deletedAt IS NULL';
            $params = ['datarecord_ids' => $entities_to_undelete['datarecord'], 'deleted_after' => $deleted_after, 'deleted_before' => $deleted_before];
            $types = ['datarecord_ids' => ArrayParameterType::INTEGER, 'deleted_after' => ParameterType::STRING, 'deleted_before' => ParameterType::STRING];
            $results = $conn->executeQuery($query, $params, $types)->fetchAllAssociative();

            foreach ($results as $result) {
                $ldt_id = $result['ldt_id'];
                $dr_id = $result['dr_id'];
                $dt_id = $result['dt_id'];

                $entities_to_undelete['linkedDatatree'][] = $ldt_id;
                $entities_to_undelete['ancestor_records'][] = $dr_id;
            }

            // Locate the remote records that these deleted datarecords linked to, if any
            $query =
               'SELECT ldt.id AS ldt_id, descendant_dr.id AS dr_id, descendant_dr.data_type_id AS dt_id
                FROM odr_linked_data_tree ldt
                JOIN odr_data_record descendant_dr ON ldt.descendant_id = descendant_dr.id
                WHERE ldt.ancestor_id IN (:datarecord_ids)
                AND ldt.deletedAt >= :deleted_after AND ldt.deletedAt <= :deleted_before
                AND descendant_dr.deletedAt IS NULL';
            $params = ['datarecord_ids' => $entities_to_undelete['datarecord'], 'deleted_after' => $deleted_after, 'deleted_before' => $deleted_before];
            $types = ['datarecord_ids' => ArrayParameterType::INTEGER, 'deleted_after' => ParameterType::STRING, 'deleted_before' => ParameterType::STRING];
            $results = $conn->executeQuery($query, $params, $types)->fetchAllAssociative();

            foreach ($results as $result) {
                $ldt_id = $result['ldt_id'];
                $dr_id = $result['dr_id'];
                $dt_id = $result['dt_id'];

                $entities_to_undelete['linkedDatatree'][] = $ldt_id;
                $entities_to_undelete['descendant_records'][] = $dr_id;
            }


            // ----------------------------------------
            // Undelete all records, their meta entries, and their links
            $conn->beginTransaction();

            $query =
               'UPDATE odr_data_record dr
                SET dr.deletedAt = NULL, dr.deletedBy = NULL
                WHERE dr.id IN (:datarecord_ids)';
            $params = ['datarecord_ids' => $entities_to_undelete['datarecord']];
            $types = ['datarecord_ids' => ArrayParameterType::INTEGER];
            $conn->executeQuery($query, $params, $types);
            $this->logger->debug('EntityDeletionService::undeleteDatarecord(): undeleted datarecords: ', $entities_to_undelete['datarecord']);

            $query =
               'UPDATE odr_data_record_meta drm
                SET drm.deletedAt = NULL
                WHERE drm.id IN (:datarecord_meta_ids)';
            $params = ['datarecord_meta_ids' => $entities_to_undelete['datarecordMeta']];
            $types = ['datarecord_meta_ids' => ArrayParameterType::INTEGER];
            $conn->executeQuery($query, $params, $types);
            $this->logger->debug('EntityDeletionService::undeleteDatarecord(): undeleted datarecordmetas: ', $entities_to_undelete['datarecordMeta']);

            $query =
               'UPDATE odr_linked_data_tree ldt
                SET ldt.deletedAt = NULL, ldt.deletedBy = NULL
                WHERE ldt.id IN (:linked_datatree_ids)';
            $params = ['linked_datatree_ids' => $entities_to_undelete['linkedDatatree']];
            $types = ['linked_datatree_ids' => ArrayParameterType::INTEGER];
            $conn->executeQuery($query, $params, $types);
            $this->logger->debug('EntityDeletionService::undeleteDatarecord(): undeleted linkedDatatrees', $entities_to_undelete['linkedDatatree']);

//            $conn->rollBack();
            $conn->commit();


            // ----------------------------------------
            // Can now reload the datarecord
            /** @var DataRecord $datarecord */
            $datarecord = $this->em->getRepository('ODR\AdminBundle\Entity\DataRecord')->find($target_datarecord_id);
            $target_datatype = $datarecord->getDataType();

            // Fire off events to ensure cache entries get cleared
            try {
                $event = new DatarecordUndeletedEvent($datarecord, $user, $entities_to_undelete['ancestor_records'], $entities_to_undelete['descendant_records']);
                $this->event_dispatcher->dispatch($event, DatarecordUndeletedEvent::NAME);
            }
            catch (\Exception $e) {
                // ...don't want to rethrow the error since it'll interrupt everything after this
                //  event
//                if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                    throw $e;
            }

            // If this was a top-level datarecord that just got undeleted...
            if ( $is_top_level ) {
                // ...then ensure the ancestor records that had their links restored realize they're
                //  linked to it again
                try {
                    $event = new DatarecordLinkStatusChangedEvent($entities_to_undelete['ancestor_records'], $target_datatype, $user, false);
                    $this->event_dispatcher->dispatch($event, DatarecordLinkStatusChangedEvent::NAME);
                }
                catch (\Exception) {
                    // ...don't want to rethrow the error since it'll interrupt everything after this
                    //  event
//                    if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                        throw $e;
                }
            }
        }
        catch (\Exception $e) {
            // Don't commit changes if any error was encountered...
            if ( !is_null($conn) && $conn->isTransactionActive() )
                $conn->rollBack();

            $source = 0xb2cfd9b7;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }
    }
}
