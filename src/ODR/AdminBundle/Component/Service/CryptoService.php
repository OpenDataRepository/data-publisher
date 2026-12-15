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
use ODR\AdminBundle\Entity\Image;
// Events
// Exceptions
use ODR\AdminBundle\Exception\ODRBadRequestException;
use ODR\AdminBundle\Exception\ODRException;
use ODR\AdminBundle\Exception\ODRNotFoundException;
// Services
use ODR\AdminBundle\Component\Crypto\CryptoAdapter;
// Other
use Doctrine\ORM\EntityManager;
use Psr\Log\LoggerInterface;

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
     * @param EntityManager $em
     * @param LockService $lock_service
     * @param CryptoAdapter $crypto_adapter
     * @param string $odr_crypto_dir
     * @param string $odr_web_dir
     * @param string $odr_files_directory
     * @param string $odr_images_directory
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly EntityManager $em,
        private readonly LockService $lock_service,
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
     * Ensures the given segregation directories exist.
     *
     * @param File|Image $file
     */
    private function ensureDirectoriesExist($basepath, $file)
    {
        $filepath = $file->getLocalFileName();
        $pieces = explode('/', $filepath);
        $dir_1 = $pieces[0];
        $dir_2 = $pieces[1];
        $dir_3 = $pieces[2];

        $basedir = $basepath.'/'.$dir_1;
        if ( !file_exists($basedir) )
            mkdir($basedir);
        $basedir .= '/'.$dir_2;
        if ( !file_exists($basedir) )
            mkdir($basedir);
        $basedir .= '/'.$dir_3;
        if ( !file_exists($basedir) )
            mkdir($basedir);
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

//        if ($target_filename == '')
//            $target_filename = 'File_'.$file->getId().'.'.$file->getExt();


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


        // Ensure the file is decrypted into the proper format/filename
        $filename = $file->getLocalFileName();
        if ( !file_exists($this->odr_crypto_dir.'/'.$filename) ) {
            $this->logger->debug('CryptoService::decryptFile()...attempting to decrypt file '.$file_id.'...');
            self::ensureDirectoriesExist($this->odr_crypto_dir, $file);

            // Eventually, this should no longer be needed
            $crypto_chunk_dir = $this->odr_crypto_dir.'/File_'.$file_id;
            self::decryptworker($crypto_chunk_dir, $file->getEncryptKey(), $this->odr_crypto_dir, $filename);
            $this->logger->debug('CryptoService::decryptFile()...decryption of file '.$file_id.' to "'.$this->odr_crypto_dir.'/'.$filename.'" complete');
        }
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

//        if ($target_filename == '')
//            $target_filename = 'Image_'.$image->getId().'.'.$image->getExt();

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


        // Ensure the image is decrypted into the proper format/filename
        $filename = $image->getLocalFileName();
        if ( !file_exists($this->odr_crypto_dir.'/'.$filename) ) {
            $this->logger->debug('CryptoService::decryptImage()...attempting to decrypt image '.$image_id.'...');
            self::ensureDirectoriesExist($this->odr_crypto_dir, $image);

            // Eventually, this should no longer be needed
            $crypto_chunk_dir = $this->odr_crypto_dir.'/Image_'.$image_id;
            self::decryptworker($crypto_chunk_dir, $image->getEncryptKey(), $this->odr_crypto_dir, $filename);
            $this->logger->debug('CryptoService::decryptImage()...decryption of image '.$image_id.' to "'.$this->odr_crypto_dir.'/'.$filename.'" complete');
        }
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
        if ( is_array($file) ) {
            $file_id = $file['id'];
            $file = $this->em->getRepository('ODR\AdminBundle\Entity\File')->find($file_id);
            if ($file == null)
                throw new ODRNotFoundException('File', 0xb167ee58);
        }

        $file_id = $file->getId();
        $filename = $file->getFilename();
        $filepath = $file->getLocalFileName();
        $is_public = $file->isPublic();

        $protected_filepath = $this->odr_crypto_dir.'/'.$filepath;
        $accessible_filepath = $this->odr_files_directory.'/'.$filepath;
        $encrypted_filepath = $this->odr_crypto_dir.'/File_'.$file_id;

        // If the file still only exists in encrypted format, then fix that
        if ( file_exists($encrypted_filepath) ) {
            if ( !file_exists($protected_filepath) )
                self::decryptFile($file_id, $filename);
        }

        if ( !$is_public ) {
            // If the file isn't public, then might as well ensure the symlink does not exist
            if ( file_exists($accessible_filepath) ) {
                unlink($accessible_filepath);
                $this->logger->debug('CryptoService::getFileDownloadPath()...deleting symlink for file '.$file_id.' at "'.$accessible_filepath.'"');
            }
        }
        else {
            // If the file is public, then might as well ensure the symlink exists
            if ( !file_exists($accessible_filepath) && file_exists($protected_filepath) ) {
                self::ensureDirectoriesExist($this->odr_files_directory, $file);
                symlink($protected_filepath, $accessible_filepath);
                $this->logger->debug('CryptoService::getFileDownloadPath()...creating symlink for file '.$file_id.' at "'.$accessible_filepath.'"');
            }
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
        if ( is_array($image) ) {
            $image_id = $image['id'];
            $image = $this->em->getRepository('ODR\AdminBundle\Entity\Image')->find($image_id);
            if ($image == null)
                throw new ODRNotFoundException('Image', 0x93373a4d);
        }

        $image_id = $image->getId();
        $filename = $image->getFilename();
        $filepath = $image->getLocalFileName();
        $is_public = $image->isPublic();

        $protected_filepath = $this->odr_crypto_dir.'/'.$filepath;
        $accessible_filepath = $this->odr_images_directory.'/'.$filepath;
        $encrypted_filepath = $this->odr_crypto_dir.'/Image_'.$image_id;

        // If the file still only exists in encrypted format, then fix that
        if ( file_exists($encrypted_filepath) ) {
            if ( !file_exists($protected_filepath) )
                self::decryptImage($image_id, $filename);
        }

        if ( !$is_public ) {
            // If the file isn't public, then might as well ensure the symlink does not exist
            if ( file_exists($accessible_filepath) ) {
                unlink($accessible_filepath);
                $this->logger->debug('CryptoService::getImageDownloadPath()...deleting symlink for image '.$image_id.' at "'.$accessible_filepath.'"');
            }
        }
        else {
            // If the file is public, then might as well ensure the symlink exists
            if ( !file_exists($accessible_filepath) && file_exists($protected_filepath) ) {
                self::ensureDirectoriesExist($this->odr_images_directory, $image);
                symlink($protected_filepath, $accessible_filepath);
                $this->logger->debug('CryptoService::getImageDownloadPath()...creating symlink for image '.$image_id.' at "'.$accessible_filepath.'"');
            }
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
