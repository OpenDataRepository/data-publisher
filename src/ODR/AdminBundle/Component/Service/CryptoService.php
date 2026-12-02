<?php

/**
 * Open Data Repository Data Publisher
 * Crypto Service
 * (C) 2015 by Nathan Stone (nate.stone@opendatarepository.org)
 * (C) 2015 by Alex Pires (ajpires@email.arizona.edu)
 * Released under the GPLv2
 *
 * File encryption was originally implemented in ODR such that the encrypted pieces were stored in
 * a not-web-accessible directory at %odr_tmp_directory%/crypto_dir/File_#/*
 * If the file was public, then ODR would eventually create a decrypted version of the file in the
 * web-accessible directory at %odr_web_directory%/uploads/files/File_#.txt
 * If the file wasn't public, then requests would also temporarily decrypt the file (with a
 * randomized filename) to the web-accessible directory...and then delete the file afterwards
 *
 * In Sept/Oct 2026, this got modified so the not-web-accessible directory instead stored the
 * decrypted version of the file...if the file was public, then ODR creates a symlink in the
 * web-accessible directory pointing to the file in the not-web-accessible directory.
 */

namespace ODR\AdminBundle\Component\Service;

// Entities
use ODR\AdminBundle\Entity\File;
use ODR\AdminBundle\Entity\FileChecksum;
use ODR\AdminBundle\Entity\Image;
use ODR\AdminBundle\Entity\ImageChecksum;
// Events
use ODR\AdminBundle\Component\Event\DatafieldModifiedEvent;
use ODR\AdminBundle\Component\Event\DatarecordModifiedEvent;
use ODR\AdminBundle\Component\Event\FilePostEncryptEvent;
// Exceptions
use ODR\AdminBundle\Exception\ODRBadRequestException;
use ODR\AdminBundle\Exception\ODRException;
use ODR\AdminBundle\Exception\ODRNotFoundException;
// Other
use Doctrine\ORM\EntityManager;
use ODR\AdminBundle\Component\Crypto\CryptoAdapter;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;


class CryptoService
{

    /**
     * @var string
     */
    private $odr_crypto_dir;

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
     * CryptoService constructor
     *
     * @param string $env
     * @param EntityManager $em
     * @param LockService $lock_service
     * @param EventDispatcherInterface $event_dispatcher
     * @param CryptoAdapter $crypto_adapter
     * @param string $odr_crypto_dir
     * @param string $odr_web_dir
     * @param string $odr_files_directory
     * @param string $odr_images_directory
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly string $env,
        private readonly EntityManager $em,
        private readonly LockService $lock_service,
        private readonly EventDispatcherInterface $event_dispatcher,
        private readonly CryptoAdapter $crypto_adapter,
        string $odr_crypto_dir,
        string $odr_web_dir,
        string $odr_files_directory,
        string $odr_images_directory,
        private readonly LoggerInterface $logger
    ) {
        // TODO - needed?
        $this->odr_crypto_dir = realpath($odr_crypto_dir);
        $this->odr_web_dir = realpath($odr_web_dir);
        $this->odr_files_directory = $this->odr_web_dir.$odr_files_directory;
        $this->odr_images_directory = $this->odr_web_dir.$odr_images_directory;
    }


    /**
     * @deprecated
     * Wrapper function to set up decryption of a specific File.  The caller is responsible for
     * deleting decrypted versions of non-public Files off the server afterwards.
     *
     * @param int $file_id
     * @param string $target_filename If provided, then the filename in the web-accessible space is
     *                                set to this
     *
     * @throws ODRNotFoundException
     *
     * @return string The path to the web-accessible File
     */
    public function decryptFile($file_id, $target_filename = '')
    {
        // Load the file that needs decrypting
        /** @var File $file */
        $file = $this->em->getRepository('ODR\AdminBundle\Entity\File')->find($file_id);
        if ($file == null)
            throw new ODRNotFoundException('File');
        if ($file->getEncryptKey() === '')  // NOTE: now that encryption isn't used, this won't actually do anything
            throw new ODRNotFoundException('File');

        if ($target_filename == '')
            $target_filename = 'File_'.$file->getId().'.'.$file->getExt();


//        // Determine where the encrypted file is stored
//        $crypto_chunk_dir = $this->odr_crypto_dir.'/File_'.$file_id;
//
//        // Determine where the decrypted file is supposed to go
//        $base_filepath = $this->odr_web_dir.'/'.$file->getUploadDir();
//
//        // NOTE - this will put non-public files in the web-accessible directory...in theory, it
//        //  could put the file into ODR's tmp directory to guarantee nobody without permissions can
//        //  download it, but then phantomJS wouldn't be able to access non-public files used for
//        //  building graphs...
//
//        // Decrypt the file
////        $this->logger->debug('CryptoService.php: Attempting to decrypt file '.$file_id.' to "'.$base_filepath.'/'.$target_filename.'"');
//        return self::decryptworker($crypto_chunk_dir, $file->getEncryptKey(), $base_filepath, $target_filename);


        // The decrypted file in the not-web-accessible directory should always be named with the file id
        $protected_filename = 'File_'.$file->getId().'.'.$file->getExt();
        $protected_filepath = $this->odr_crypto_dir.'/'.$protected_filename;
        // The symlink in the web-accessible directory might need a different filename
        $accessible_filepath = $this->odr_files_directory.'/'.$target_filename;

        // If the file in the web-accessible directory is not a symlink, then delete it
        if ( file_exists($accessible_filepath) && !is_link($accessible_filepath) )
            unlink($accessible_filepath);

        // If the file does not exist in the web-accessible directory...
        if ( !file_exists($accessible_filepath) ) {
            if ( !file_exists($protected_filepath) ) {
                // Eventually, this should no longer be needed
                $crypto_chunk_dir = $this->odr_crypto_dir.'/File_'.$file_id;
                self::decryptworker($crypto_chunk_dir, $file->getEncryptKey(), $this->odr_crypto_dir, $protected_filename);
            }

            if ( file_exists($protected_filepath) ) {
                // ...create a symlink in the web-accessible directory to the image in the not-web-accessible directory
                symlink($protected_filepath, $accessible_filepath);
            }
            else if ( $this->env !== 'dev' ) {
                throw new ODRException('Unable to decrypt file '.$file_id);
            }
        }

        // At this point, a path to the web-accessible directory is guarateed to exist
        return $accessible_filepath;
    }


    /**
     * @deprecated
     * Wrapper function to set up decryption of a specific Image.  The caller is responsible for
     * deleting decrypted versions of non-public Images off the server afterwards.
     *
     * @param int $image_id
     * @param string $target_filename If provided, then the filename in the web-accessible space is
     *                                 set to this
     *
     * @throws ODRNotFoundException
     *
     * @return string The path to the web-accessible Image
     */
    public function decryptImage($image_id, $target_filename = '')
    {
        // Load the image that needs decrypting
        /** @var Image $image */
        $image = $this->em->getRepository('ODR\AdminBundle\Entity\Image')->find($image_id);
        if ($image == null)
            throw new ODRNotFoundException('Image');
        if ($image->getEncryptKey() === '')
            throw new ODRNotFoundException('Image');

        if ($target_filename == '')
            $target_filename = 'Image_'.$image->getId().'.'.$image->getExt();

//        // Determine where the encrypted file is stored
//        $crypto_chunk_dir = $this->odr_crypto_dir.'/Image_'.$image_id;
//
//        // Determine where the decrypted file is supposed to go
//        $base_filepath = $this->odr_web_dir.'/'.$image->getUploadDir();
//
//        // NOTE - this will put non-public images in the web-accessible directory...in theory, it
//        //  could put the image into ODR's tmp directory to guarantee nobody without permissions can
//        //  download it...but doing it this way to match file decryption
//
//        // Decrypt the image
////        $this->logger->debug('CryptoService.php: Attempting to decrypt image '.$image_id.' to "'.$base_filepath.'/'.$target_filename.'"');
//        return self::decryptworker($crypto_chunk_dir, $image->getEncryptKey(), $base_filepath, $target_filename);


        // The decrypted image in the not-web-accessible directory should always be named with the image id
        $protected_filename = 'Image_'.$image->getId().'.'.$image->getExt();
        $protected_filepath = $this->odr_crypto_dir.'/'.$protected_filename;
        // The symlink in the web-accessible directory might need a different filename
        $accessible_filepath = $this->odr_images_directory.'/'.$target_filename;

        // If the image in the web-accessible directory is not a symlink, then delete it
        if ( file_exists($accessible_filepath) && !is_link($accessible_filepath) )
            unlink($accessible_filepath);

        // If the image does not exist in the web-accessible directory...
        if ( !file_exists($accessible_filepath) ) {
            if ( !file_exists($protected_filepath) ) {
                // Eventually, this should no longer be needed
                $crypto_chunk_dir = $this->odr_crypto_dir.'/Image_'.$image_id;
                self::decryptworker($crypto_chunk_dir, $image->getEncryptKey(), $this->odr_crypto_dir, $protected_filename);
            }

            if ( file_exists($protected_filepath) ) {
                // ...create a symlink in the web-accessible directory to the image in the not-web-accessible directory
                symlink($protected_filepath, $accessible_filepath);
            }
            else if ( $this->env !== 'dev' ) {
                throw new ODRException('Unable to decrypt image '.$image_id);
            }
        }

        // At this point, a path to the web-accessible directory is guarateed to exist
        return $accessible_filepath;
    }


    /**
     * @deprecated
     * Decrypts a File/Image and stores it in the specified zip archive.
     *
     * @param string $object_type Either 'file' or 'image'
     * @param int $object_id
     * @param string $local_filename The name the decrypted file/image should have on the server
     * @param string $desired_filename The name the file/image should have in the archive
     * @param string $archive_filepath The full path to the archive to store this file in
     *
     * @throws ODRException
     */
    public function decryptObjectForArchive($object_type, $object_id, $local_filename, $desired_filename, $archive_filepath)
    {
        // Sanity check...
        $object_type = strtolower($object_type);
        if ( $object_type !== 'file' && $object_type !== 'image')
            throw new ODRBadRequestException('Invalid object_type');

        // Attempt to open the specified zip archive
        // IMPORTANT: the following lines exist to fix a bug in like libzip 1.6 and earlier, where \ZipArchive::CREATE would whine that the archive doesn't exist
        // IMPORTANT: however, prod is using libzip 1.7.x, and the following lines instead cause \ZipArchive::CREATE to complain the archive is invalid or unintialized
        // IMPORTANT: this behavior, obviously is contradictory
//        $handle = fopen($archive_filepath, 'c');    // create file if it doesn't exist, otherwise do not fail and position pointer at beginning of file
//        if (!$handle)
//            throw new ODRException('unable to open "'.$archive_filepath.'" for writing');

        // Infer whether the specified file/image is public or not based on the fielename it's being
        //  decrypted to, and then ensure the file/image is decrypted prior to acquiring a lock on
        //  the archive
        $is_public = true;
        $local_filepath = '';
        if ($object_type === 'file') {
            if ( !str_contains($local_filename, 'File_'.$object_id) )    // TODO - better way of doing this?
                $is_public = false;

            $local_filepath = self::decryptFile($object_id, $local_filename);
        }
        else if ($object_type === 'image') {
            if ( !str_contains($local_filename, 'Image_'.$object_id) )    // TODO - better way of doing this?
                $is_public = false;

            $local_filepath = self::decryptImage($object_id, $local_filename);
        }


        // Acquire a lock on this zip archive so that multiple processes don't clobber each other
        $offset = strrpos($archive_filepath, '/') + 1;
        $lockpath = substr($archive_filepath, $offset);

        $lockHandler = $this->lock_service->createLock($lockpath.'.lock', 15);    // 15 second ttl
        if ( !$lockHandler->acquire() ) {
            // Another process is in the mix...block until it finishes
            $lockHandler->acquire(true);
        }

        // Open the archive for appending, or create if it doesn't exist
        $zip_archive = new \ZipArchive();
        $zip_archive->open($archive_filepath, \ZipArchive::CREATE);

        // Add the specified file to the zip archive
        $zip_archive->addFile($local_filepath, $desired_filename);
        $zip_archive->close();

        // Delete decrypted version of non-public files off the server
//        if ( !$is_public )
//            unlink($local_filepath);


        // Release the previously acquired lock
        $lockHandler->release();
    }


    /**
     * @deprecated
     * Does the work of decrypting a File or Image.
     *
     * @param string $crypto_chunk_dir The directory containing the encoded chunk files
     * @param string $key The hex string representation that the file was encrypted with
     * @param string $base_filepath The directory to store the decrypted file in
     * @param string $target_filename The filename of the decrypted file
     *
     * @throws ODRException
     *
     * @return string
     */
    private function decryptworker($crypto_chunk_dir, $key, $base_filepath, $target_filename)
    {
        // Store where to decrypt the File/Image to
        $local_filepath = $base_filepath.'/'.$target_filename;

        // Don't decrypt the file if it already exists on the server
        if ( file_exists($local_filepath) )
            return $local_filepath;

//        // Prevent any attempt to decrypt a file...theta has issues with repeated lock creations stacking to the point where they don't let a page load
//        return '';


        // Otherwise, try to only allow one process to decrypt the file at a time
        $object_key = pathinfo($crypto_chunk_dir, PATHINFO_BASENAME);
        $lockHandler = $this->lock_service->createLock($object_key.'_decryption', 10.0);
        if ( !$lockHandler->acquire() ) {
            // Another process is attempting to decrypt this file...block until it finishes
            $lockHandler->acquire(true);
        }
        else {
            // Convert the hex string representation of the file's encryption key into binary
            $key = hex2bin($key);

            $handle = null;

            // Decrypt each chunk and write to target file
            $chunk_id = 0;
            while ( file_exists($crypto_chunk_dir.'/'.'enc.'.$chunk_id) ) {
                if ( !file_exists($crypto_chunk_dir.'/'.'enc.'.$chunk_id) ) {
                    // Chunk does not exist...the file can't get decrypted
                    // Delete any partially decrypted data
                    if ( !is_null($handle) && get_resource_type($handle) !== 'Unknown' )
                        fclose($handle);
                    if ( file_exists($local_filepath) )
                        unlink($local_filepath);

                    // Ensure the lock is released too
                    $lockHandler->release();
//                    throw new ODRException('Encrypted chunk not found: '.$crypto_chunk_dir.'/'.'enc.'.$chunk_id);
                }

                $data = file_get_contents($crypto_chunk_dir.'/'.'enc.'.$chunk_id);
                $decrypted_data = $this->crypto_adapter->decrypt($data, $key);
                if ( $decrypted_data === false ) {
                    // Error encoutered while decrypting...delete any partially decrypted data
                    if ( !is_null($handle) && get_resource_type($handle) !== 'Unknown' )
                        fclose($handle);

                    if ( file_exists($local_filepath) )
                        unlink($local_filepath);

                    // Ensure the lock is released too
                    $lockHandler->release();
//                    throw new ODRException('Unable to decrypt chunk: '.$crypto_chunk_dir.'/'.'enc.'.$chunk_id);
                }

                if ( is_null($handle) ) {
                    // Open the target file
                    $handle = fopen($local_filepath, "wb");
                    if (!$handle) {
                        $lockHandler->release();
                        throw new ODRException('Unable to open "'.$local_filepath.'" for writing');
                    }
                }

                fwrite($handle, (string) $decrypted_data);
                $chunk_id++;
            }

            // Now that the file is decrypted, stop writing and release the lock on it
            if ( !is_null($handle) )
                fclose($handle);
            $lockHandler->release();
        }

        return $local_filepath;
    }


    /**
     * @deprecated
     * Wrapper function to set up the encryption of a specific File.
     *
     * IMPORTANT: Unlike images, this function marks the datarecord as updated...this typically gets
     * called at the end of a beanstalk job, so the caller can't really fire off the event itself.
     *
     * @param int $file_id The id of the ODR File entity that will store info about this file
     * @param string $current_filepath The path to the un-encrypted file on the server
     */
    public function encryptFile($file_id, $current_filepath)
    {
        // Load the file that needs encrypting
        /** @var File $file */
        $file = $this->em->getRepository('ODR\AdminBundle\Entity\File')->find($file_id);
        if ($file == null)
            throw new ODRNotFoundException('File');

        // Only encrypt a File if it hasn't been encrypted yet
        if ( $file->getOriginalChecksum() !== '' )
            throw new ODRBadRequestException('The File is already encrypted');

        // Ensure the file exists on the server before trying to encrypt it
        if ( !file_exists($current_filepath) )
            throw new ODRNotFoundException('The uploaded file does not exist', true);


        // Ensure the file is named in "File_<id>.<ext>" format, so that the crypto bundle uses that
        //  same format inside the encryption directory
        $new_filename = 'File_'.$file->getId().'.'.$file->getExt();

        $dirname = pathinfo($current_filepath, PATHINFO_DIRNAME);
        rename($current_filepath, $dirname.'/'.$new_filename);
        // Convert the renamed file into an absolute path for the crypto bundle
        $absolute_filepath = realpath($dirname.'/'.$new_filename);

        // Might as well set the correct localFilename here
        $file->setLocalFileName( $file->getUploadDir().'/'.$new_filename );
        // Also should set the checksum of the File before the encryption process deletes it
        $file->setOriginalChecksum( md5_file($absolute_filepath) );

        $this->em->persist($file);


        // ----------------------------------------
        // Encrypt the file
        self::encryptworker($file, $absolute_filepath);

        // If the file is supposed to be public...
        if ( $file->isPublic() ) {
            // ...then ensure it's decrypted after the encryption process
            self::decryptFile($file_id);
        }

        // Update the cached version of the datarecord so whichever controller is handling the
        //  "are you done encrypting yet?" javascript requests can return the correct HTML
        // TODO - ...I'm pretty sure this javascript request no longer exists?  regardless, datarecord should be updated here
        $datarecord = $file->getDataRecord();
        $datafield = $file->getDataField();
        $user = $file->getCreatedBy();

        try {
            $event = new DatafieldModifiedEvent($datafield, $user);
            $this->event_dispatcher->dispatch($event, DatafieldModifiedEvent::NAME);
        }
        catch (\Exception $e) {
            // ...don't want to rethrow the error since it'll interrupt everything after this
            //  event
//            if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                throw $e;
        }

        try {
            // Do NOT mark the record as updated in the database after encryption finished...stuff
            //  was already marked as updated when the initial upload was completed
            $event = new DatarecordModifiedEvent($datarecord, $user, false);
            $this->event_dispatcher->dispatch($event, DatarecordModifiedEvent::NAME);
        }
        catch (\Exception $e) {
            // ...don't want to rethrow the error since it'll interrupt everything after this
            //  event
//            if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                throw $e;
        }

        // Need this event to be after DatarecordModified, to ensure that cache entries aren't stale...
        try {
            $event = new FilePostEncryptEvent($file, $datafield);
            $this->event_dispatcher->dispatch($event, FilePostEncryptEvent::NAME);
        }
        catch (\Exception) {
            // ...don't want to rethrow the error since it'll interrupt everything after this
            //  event
//            if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                throw $e;
        }
    }


    /**
     * @deprecated
     * Wrapper function to set up the encryption of a specific Image.
     *
     * IMPORTANT: unlike files, this function does not mark the datarecord as updated when done.
     * If this function fired off a DatarecordModified event, then there would always be at least
     * two of those events fired...one for the "original" image, and another for the "thumbnail".
     * More than one event is undesirable, so whatever calls this function needs to fire off the
     * event instead.
     *
     * @param int $image_id The id of the ODR Image entity that will store info about this image
     * @param string $current_filepath The path to the un-encrypted image on the server
     */
    public function encryptImage($image_id, $current_filepath)
    {
        // Load the image that needs encrypting
        /** @var Image $image */
        $image = $this->em->getRepository('ODR\AdminBundle\Entity\Image')->find($image_id);
        if ($image == null)
            throw new ODRNotFoundException('Image');

        // Only encrypt an Image if it hasn't been encrypted yet
        if ( $image->getOriginalChecksum() !== '' )
            throw new ODRBadRequestException('The Image is already encrypted');

        // Ensure the image exists on the server before trying to encrypt it
        if ( !file_exists($current_filepath) )
            throw new ODRNotFoundException('The uploaded image does not exist', true);


        // Ensure the image is named in "Image_<id>.<ext>" format, so that the crypto bundle uses that
        //  same format inside the encryption directory
        $new_filename = 'Image_'.$image->getId().'.'.$image->getExt();

        $dirname = pathinfo($current_filepath, PATHINFO_DIRNAME);
        rename($current_filepath, $dirname.'/'.$new_filename);
        // Convert the renamed file into an absolute path for the crypto bundle
        $absolute_filepath = realpath($dirname.'/'.$new_filename);

        // Might as well set the correct localFilename here
        $image->setLocalFileName( $image->getUploadDir().'/'.$new_filename );
        // Also should set the checksum of the Image before the encryption process deletes it
        $image->setOriginalChecksum( md5_file($absolute_filepath) );

        $this->em->persist($image);


        // ----------------------------------------
        // Encrypt the image
        self::encryptworker($image, $absolute_filepath);

        // If image is supposed to be public...
        if ( $image->isPublic() ) {
            // ...then ensure it's decrypted after the encryption process
            self::decryptImage($image_id);
        }
    }


    /**
     * @deprecated
     * Does the work of encrypting the given File/Image.
     *
     * @param File|Image $obj The database object for the File/Image that's being encrypted
     * @param string $filepath The absolute path to the unencrypted file/image on the server
     */
    private function encryptworker($obj, $filepath)
    {
        // Generate a random number for encryption purposes
        $bytes = random_bytes(16); // 128-bit random number
        // Convert the binary key into a hex string for db storage
        $hexEncoded_num = bin2hex($bytes);
        // Save the encryption key
        $obj->setEncryptKey($hexEncoded_num);

        // Locate the directory where the encrypted files exist
        $encrypted_basedir = $this->odr_crypto_dir;
        if ($obj instanceof File)
            $encrypted_basedir .= '/File_'.$obj->getId().'/';
        else if ($obj instanceof Image)
            $encrypted_basedir .= '/Image_'.$obj->getId().'/';

        // Remove all previously encrypted chunks of this object if the directory exists
        if ( file_exists($encrypted_basedir) )
            self::deleteEncryptionDir($encrypted_basedir);

        // Persist the new information prior to encryption
        $this->em->persist($obj);


        // ----------------------------------------
        // Encrypt the file/image...this will delete the unencrypted version off the server
        $this->crypto_adapter->encryptFile($filepath, $bytes);


        // ----------------------------------------
        // Also want to create checksums of each piece of the encrypted file/image
        $results = [];
        if ($obj instanceof File) {
            $results = $this->em->getRepository('ODR\AdminBundle\Entity\FileChecksum')->findBy(
                [ 'file' => $obj->getId() ]
            );
        }
        else if ($obj instanceof Image) {
            $results = $this->em->getRepository('ODR\AdminBundle\Entity\ImageChecksum')->findBy(
                [ 'image' => $obj->getId() ]
            );
        }
        /** @var FileChecksum[]|ImageChecksum[] $results */

        $existing_checksums = [];
        foreach ($results as $result) {
            $existing_checksums[ $result->getChunkId() ] = $result;
        }

        // For each of the encrypted chunks of the file/image...
        $chunk_id = 0;
        while ( file_exists($encrypted_basedir.'enc.'.$chunk_id) ) {
            // ...ensure a File/Image Checksum entity exists...
            $checksum_entity = null;
            if ( isset($existing_checksums[$chunk_id]) )
                $checksum_entity = $existing_checksums[$chunk_id];

            if ( is_null($checksum_entity) ) {
                if ($obj instanceof File) {
                    $checksum_entity = new FileChecksum();
                    $checksum_entity->setFile($obj);
                    $checksum_entity->setChunkId($chunk_id);
                }
                else if ($obj instanceof Image) {
                    $checksum_entity = new ImageChecksum();
                    $checksum_entity->setImage($obj);
                    $checksum_entity->setChunkId($chunk_id);
                }
            }

            // ...so the checksum of this chunk of the encrypted file/image can be stored
            $checksum = md5_file($encrypted_basedir.'enc.'.$chunk_id);
            $checksum_entity->setChecksum($checksum);

            // Continue looking for chunk of the encrypted file/image
            $this->em->persist($checksum_entity);
            $chunk_id++;
        }

        // Save all changes made
        $this->em->flush();
    }


    /**
     * @deprecated
     * Since calling mkdir() when a directory already exists apparently causes a warning, and
     * because the dterranova Crypto bundle doesn't automatically handle it...this function deletes
     * the specified directory and all its contents off the server.
     *
     * @param string $basedir
     */
    private function deleteEncryptionDir($basedir)
    {
        if ( !file_exists($basedir) )
            return;

        $file_list = scandir($basedir);
        foreach ($file_list as $file) {
            if ($file != '.' && $file !== '..')
                unlink($basedir.$file);
        }

        rmdir($basedir);
    }


    /**
     * ...rather than force the server down for hours while it decrypts nearly 300k files/images, I'm
     * going to instead give it the ability to silently decrypt files/images into their newer
     * locations.
     *
     * Once all files/images are guaranteed to be decrypted, then this function can probably get moved
     * into ODRFileService instead.
     *
     * @param File|array $file
     * @param null|string $type either 'protected' or 'accessible'
     * @return string
     */
    public function getFileDownloadPath($file, $type = null)
    {
        $file_id = $filename = $filepath = $is_public = null;
        if ( $file instanceof File ) {
            $file_id = $file->getId();
            $filename = $file->getFilename();
            $filepath = $file->getLocalFileName();
            $is_public = $file->isPublic();
        }
        else if ( is_array($file) ){
            $file_id = $file['id'];
            $filepath = $file['localFileName'];
            $filename = substr($filepath, 6);

            $public_date = ($file['fileMeta']['publicDate'])->format('Y-m-d H:i:s');
            $is_public = false;
            if ( $public_date !== '2200-01-01 00:00:00' )
                $is_public = true;
        }

        if ( is_null($file_id) || is_null($filename) || is_null($filepath) || is_null($is_public) )
            throw new ODRBadRequestException('CryptoService::getFileDownloadPath() called with bad argument');

        $protected_filepath = $this->odr_crypto_dir.'/'.$filepath;
        $accessible_filepath = $this->odr_files_directory.'/'.$filepath;

        // If the file still only exists in encrypted format, then fix that
        if ( !file_exists($protected_filepath) )
            self::decryptFile($file_id, $filename);

        if ( !$is_public ) {
            // If the file isn't public, then might as well ensure the symlink does not exist
            if ( file_exists($accessible_filepath) )
                unlink($accessible_filepath);
        }
        else {
            // If the file is public, then might as well ensure the symlink exists
            if ( !file_exists($accessible_filepath) )
                symlink($protected_filepath, $accessible_filepath);
        }

        // If the caller wants a specific type of path, then return that...even if it might not
        //  necessarily exist
        if ( $type === 'protected' ) {
            return $protected_filepath;
        }
        else if ( $type === 'accessible' ) {
            return $accessible_filepath;
        }
        else if ( !$is_public ) {
            // Non-public files should be read from the non-web-accessible directory
            return $protected_filepath;
        }
        else {
            // Public files can use the symlink in the web-accessible directory
            return $accessible_filepath;
        }
    }


    /**
     * ...rather than force the server down for hours while it decrypts nearly 300k files/images, I'm
     * going to instead give it the ability to silently decrypt files/images into their newer
     * locations.
     *
     * Once all files/images are guaranteed to be decrypted, then this function can probably get moved
     * into ODRFileService instead.
     *
     * @param Image|array $image
     * @param null|string $type either 'protected' or 'accessible'
     * @return string
     */
    public function getImageDownloadPath($image, $type = null)
    {
        $image_id = $filename = $filepath = $is_public = null;
        if ( $image instanceof Image ) {
            $image_id = $image->getId();
            $filename = $image->getFilename();
            $filepath = $image->getLocalFileName();
            $is_public = $image->isPublic();
        }
        else if ( is_array($image) ) {
            $image_id = $image['id'];
            $filepath = $image['localFileName'];
            $filename = substr($filepath, 6);

            $public_date = ($image['parent']['imageMeta']['publicDate'])->format('Y-m-d H:i:s');
            $is_public = false;
            if ( $public_date !== '2200-01-01 00:00:00' )
                $is_public = true;
        }

        if ( is_null($image_id) || is_null($filename) || is_null($filepath) || is_null($is_public) )
            throw new ODRBadRequestException('CryptoService::getImageDownloadPath() called with bad argument');

        $protected_filepath = $this->odr_crypto_dir.'/'.$filepath;
        $accessible_filepath = $this->odr_images_directory.'/'.$filepath;

        // If the file still only exists in encrypted format, then fix that
        if ( !file_exists($protected_filepath) )
            self::decryptImage($image_id, $filename);

        if ( !$is_public ) {
            // If the file isn't public, then might as well ensure the symlink does not exist
            if ( file_exists($accessible_filepath) )
                unlink($accessible_filepath);
        }
        else {
            // If the file is public, then might as well ensure the symlink exists
            if ( !file_exists($accessible_filepath) )
                symlink($protected_filepath, $accessible_filepath);
        }

        // If the caller wants a specific type of path, then return that...even if it might not
        //  necessarily exist
        if ( $type === 'protected' ) {
            return $protected_filepath;
        }
        else if ( $type === 'accessible' ) {
            return $accessible_filepath;
        }
        else if ( !$is_public ) {
            // Non-public files should be read from the non-web-accessible directory
            return $protected_filepath;
        }
        else {
            // Public files can use the symlink in the web-accessible directory
            return $accessible_filepath;
        }
    }
}
