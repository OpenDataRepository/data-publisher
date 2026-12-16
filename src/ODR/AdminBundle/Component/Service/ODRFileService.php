<?php

/**
 * Open Data Repository Data Publisher
 * ODR File Service
 * (C) 2015 by Nathan Stone (nate.stone@opendatarepository.org)
 * (C) 2015 by Alex Pires (ajpires@email.arizona.edu)
 * Released under the GPLv2
 *
 * ODR was originally designed to encrypt uploaded Files/Images in a non-web-accessible directory,
 * and create decrypted versions of public Files/Images in a web-accessible directory.  This required
 * the use of a background process, which caused a pile of timing issues when encrypting/decrypting.
 * This also made interactions with Events and RenderPlugins tricky.
 *
 * ODR was eventually modified to remove the encryption...uploaded Files/Images are still stored in
 * a non-web-accessible space, but they're now named by UUID and are longer encrypted.  They're also
 * segregated into a series of directories based on the first three letters of their UUID.
 * "Public" Files/Images have a symlink in the web-accessible space (with the same segregation rules)
 * that points back to the full file/image in the non-web-accessible space.
 */

namespace ODR\AdminBundle\Component\Service;

// Entities
use ODR\AdminBundle\Entity\DataRecordFields;
use ODR\AdminBundle\Entity\File;
use ODR\AdminBundle\Entity\Image;
use ODR\OpenRepository\UserBundle\Entity\User as ODRUser;
// Events
use ODR\AdminBundle\Component\Event\DatafieldModifiedEvent;
use ODR\AdminBundle\Component\Event\DatarecordModifiedEvent;
use ODR\AdminBundle\Component\Event\FilePostUploadEvent;
// Exceptions
use ODR\AdminBundle\Exception\ODRException;
use ODR\AdminBundle\Exception\ODRNotFoundException;
// Other
use Doctrine\ORM\EntityManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ODRFileService
{

    /**
     * ODRFileService constructor
     *
     * @param string $odr_crypto_dir
     * @param string $odr_web_dir
     * @param string $odr_files_directory
     * @param string $odr_images_directory
     * @param EntityManager $em
     * @param EntityCreationService $entity_creation_service
     * @param EventDispatcherInterface $event_dispatcher
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly string $odr_crypto_dir,
        private readonly string $odr_web_dir,
        private readonly string $odr_files_directory,
        private readonly string $odr_images_directory,
        private readonly EntityManager $em,
        private readonly EntityCreationService $entity_creation_service,
        private readonly EventDispatcherInterface $event_dispatcher,
        private readonly LoggerInterface $logger
    ) {

    }


    /**
     * Ensures the given segregation directories exist.
     *
     * @param string $basepath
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
     * If a file needs to have its extension changed, then that also requires renaming the file in
     * the non-web-accessible space...and also updating the symlink if the file is public.
     *
     * This looks simple enough on the surface, but it's actually somewhat dangerous...the filesystem
     * changes can't be made atomic with the database update, so if an exception gets thrown at the
     * wrong time then the uploaded file becomes completely inaccessible from inside ODR.
     *
     * @param File $file
     * @param string $old_ext
     * @param string $new_ext
     * @return void
     */
    public function changeExistingFileExtension($file, $old_ext, $new_ext)
    {
        // Refuse to operate on an Image, or when there's no difference in extensions
        if ( $old_ext === $new_ext || $file instanceof Image )
            return;

        // At this point, the database entry for the file probably has $new_ext while the filesystem
        //  should still have $old_ext...but can't necessarily guarantee that
        $local_filename = $file->getLocalFileName();
        $local_filename = substr($local_filename, 0, strrpos($local_filename, '.'));

        $old_filename = $local_filename.'.'.$old_ext;
        $new_filename = $local_filename.'.'.$new_ext;

        $old_protected_filepath = $this->odr_crypto_dir.'/'.$old_filename;
        $new_protected_filepath = $this->odr_crypto_dir.'/'.$new_filename;
        if ( !file_exists($old_protected_filepath) ) {
            if ( !file_exists($new_protected_filepath) )
                throw new ODRNotFoundException('The file at "'.$old_protected_filepath.'" does not exist on the server', true, 0x86b00b5e);
            // Otherwise, the file already has $new_ext...don't have to do anything here
        }
        else {
            if ( !file_exists($new_protected_filepath) ) {
                // Perform the change
                rename($old_protected_filepath, $new_protected_filepath);
            }
            else {
                // Apparently there's a file on the server with the old extension, and another file
                //  with the new extension???
                unlink($old_protected_filepath);
            }
        }

        if ( $file->isPublic() ) {
            // If the file is public, then have to also manage the same symlink in the web-accessible
            //  directory
            $old_accessible_filepath = $this->odr_web_dir.$this->odr_files_directory.'/'.$old_filename;
            $new_accessible_filepath = $this->odr_web_dir.$this->odr_files_directory.'/'.$new_filename;
            if ( file_exists($old_accessible_filepath) || is_link($old_accessible_filepath) )
                unlink($old_accessible_filepath);
            if ( !file_exists($new_accessible_filepath) )
                symlink($new_protected_filepath, $new_accessible_filepath);
        }
    }


    /**
     * Given a path to a file that exists on the server, and some information about where its info
     * is supposed to be stored in the database...this function creates the required supporting ODR
     * entities and moves it into the correct location in the non-web-accessible space.
     *
     * If the File is supposed to be public upon upload, then the corresponding symlink in the
     * web-accessible is also created.
     *
     * @param string $current_filepath The path to the uploaded file on the server
     * @param ODRUser $user
     * @param DataRecordFields $drf
     * @param \DateTime|null $created If provided, then the created/updated dates are set to this
     * @param \DateTime|null $public_date If provided, then the public date is set to this
     * @param int $quality If provided, then the quality property is set to this
     *
     * @return File The new File entity
     */
    public function uploadNewFile($current_filepath, $user, $drf, $created = null, $public_date = null, $quality = null)
    {
        // Ensure the filepath is valid
        if ( !file_exists($current_filepath) )
            throw new ODRNotFoundException('The file at "'.$current_filepath.'" does not exist on the server', true, 0x6fe6e25d);

        // The user uploaded a File...create a database entry with as much info as possible
        $file = $this->entity_creation_service->createFile($user, $drf, $current_filepath, $created, $public_date, $quality);


        // ----------------------------------------
        // Originally, ODR used the CryptoService to encrypt the uploaded files into %odr_tmp_directory%/crypto_dir/*
        // Nowadays, it just directly moves the uploaded file into there
        $filepath = $file->getLocalFileName();
        $new_filename = pathinfo($filepath, PATHINFO_BASENAME);
        $protected_filepath = $this->odr_crypto_dir.'/'.$filepath;

        // Need to ensure the segregation directories exist first...
        self::ensureDirectoriesExist($this->odr_crypto_dir, $file);

        // ...after which the uploaded file can get moved into its new home
        $dirname = pathinfo($protected_filepath, PATHINFO_DIRNAME);
        rename($current_filepath, $dirname.'/'.$new_filename);

        // Can now set the correct filesize/checksum
        $upload_filepath = realpath($protected_filepath);
        $file->setFilesize( filesize($upload_filepath) );
        $file->setOriginalChecksum( md5_file($upload_filepath) );

        $this->em->persist($file);
        $this->em->flush();

        // If the file is supposed to be public, then might as well create the symlink immediately
        if ( $file->isPublic() ) {
            // Need to check whether the segregation directories for the file exist...
            self::ensureDirectoriesExist($this->odr_web_dir.$this->odr_files_directory, $file);

            // ...now that they're guaranteed to exist, create the symlink
            $accessible_filepath = $this->odr_web_dir.$this->odr_files_directory.'/'.$filepath;
            if ( !file_exists($accessible_filepath) )
                symlink($protected_filepath, $accessible_filepath);
        }


        // ----------------------------------------
        // Fire off the required events before returning the newly created file
        self::fireEvents($file, $user);

        return $file;
    }


    /**
     * Given a path to an image that exists on the server, and some information about where its info
     * is supposed to be stored in the database...this function creates the required supporting ODR
     * entities, any required thumbnail images, and then moves everything into the correct location
     * in the non-web-accessible space.
     *
     * If the Image is supposed to be public upon upload, then the corresponding symlink in the
     * web-accessible is also created.
     *
     * @param string $current_filepath The path to the uploaded image on the server
     * @param ODRUser $user
     * @param DataRecordFields $drf
     * @param \DateTime|null $created If provided, then the created/updated dates are set to this
     * @param \DateTime|null $public_date If provided, then the public date is set to this
     * @param int|null $display_order If provided, then the display_order is set to this
     * @param int $quality If provided, then the quality property is set to this
     *
     * @return Image
     */
    public function uploadNewImage($current_filepath, $user, $drf, $created = null, $public_date = null, $display_order = null, $quality = null)
    {
        // Ensure the filepath is valid
        if ( !file_exists($current_filepath) )
            throw new ODRNotFoundException('The image at "'.$current_filepath.'" does not exist on the server', true, 0x5a301f18);

        // The user uplaoded an Image...create a database entry with as much info as possible
        $image = $this->entity_creation_service->createImage($user, $drf, $current_filepath, $created, $public_date, $display_order, $quality);

        // Because the original image is going to have at least one resized (thumbnail) image,
        //  it's slightly easier if the original image is renamed into "Image_<uuid>.<ext>" format
        //  at this point
        $dirname = pathinfo($current_filepath, PATHINFO_DIRNAME);
        $new_filepath = $dirname.'/'.$image->getFilename();
        rename($current_filepath, $new_filepath);


        // ----------------------------------------
        // Create thumbnails (and any other reiszed versions) of the original image before anything
        //  happens
        $all_images = $this->entity_creation_service->createResizedImages($image, $new_filepath);
        // The thumbnails and the original image all need the same steps performed...
        $all_images[] = $image;

        foreach ($all_images as $i) {
            // Originally, ODR used the CryptoService to encrypt the uploaded files into %odr_tmp_directory%/crypto_dir/*
            // Nowadays, it just directly moves the uploaded file into there
            $filepath = $i->getLocalFileName();
            $image_filename = pathinfo($filepath, PATHINFO_BASENAME);
            $protected_filepath = $this->odr_crypto_dir.'/'.$filepath;

            // Need to ensure the segregation directories exist first...
            self::ensureDirectoriesExist($this->odr_crypto_dir, $i);

            // ...after which the image can get moved into its new home
            $protected_dirname = pathinfo($protected_filepath, PATHINFO_DIRNAME);
            rename($dirname.'/'.$image_filename, $protected_dirname.'/'.$image_filename);

            // Can now set the correct checksum
            $upload_filepath = realpath($protected_filepath);
            $i->setOriginalChecksum( md5_file($upload_filepath) );

            $this->em->persist($i);

            // If the image is supposed to be public, then might as well create the symlink immediately
            if ( $i->isPublic() ) {
                // Need to check whether the segregation directories for the image exist...
                self::ensureDirectoriesExist($this->odr_web_dir.$this->odr_images_directory, $i);

                // ...now that they're guaranteed to exist, create the symlink
                $accessible_filepath = $this->odr_web_dir.$this->odr_images_directory.'/'.$filepath;
                if ( !file_exists($accessible_filepath) )
                    symlink($protected_filepath, $accessible_filepath);
            }
        }

        $this->em->flush();


        // ----------------------------------------
        // Fire off the required events before returning the newly created image
        self::fireEvents($image, $user);

        return $image;
    }


    /**
     * Replaces the given File entity with the file that exists at the given path.  Since the UUID
     * does not change, there doesn't need to be any directory/symlink nonsense.
     *
     * @param File $existing_file
     * @param string $filepath The path to an unencrypted file on the server
     * @param ODRUser $user
     */
    public function replaceExistingFile($existing_file, $filepath, $user)
    {
        // Ensure the path to the new file is valid
        if ( !file_exists($filepath) )
            throw new ODRNotFoundException('The file at "'.$filepath.'" does not exist on the server', true, 0x77ac3ca5);


        // ----------------------------------------
        // In order to overwrite this File, several of its properties need to be reset
        $new_filepath = realpath($filepath);
        $existing_file->setFilesize( filesize($new_filepath) );
        $existing_file->setOriginalChecksum( md5_file($new_filepath) );

        $existing_file_meta = $existing_file->getFileMeta();
        $existing_file_meta->setUpdatedBy($user);
        $existing_file_meta->setUpdated(new \DateTime());

        $this->em->persist($existing_file);
        $this->em->persist($existing_file_meta);
        $this->em->flush();

        // Move the uploaded file into the not-web-accessible directory
        $existing_filepath = $existing_file->getLocalFileName();
        $protected_filepath = $this->odr_crypto_dir.'/'.$existing_filepath;
        rename($new_filepath, $protected_filepath);

        // Don't need to delete symlinks or ensure directories exist, because neither the uuid nor
        //  the public status changed


        // ----------------------------------------
        // Fire off the required events
        self::fireEvents($existing_file, $user);
    }


    /**
     * Replaces the given Image entity with the image that exists at the given path.
     *
     * @param Image $existing_image
     * @param string $filepath The path to the uploaded file on the server
     * @param ODRUser $user
     */
    public function replaceExistingImage($existing_image, $filepath, $user)
    {
        // Ensure the filepath is valid
        if ( !file_exists($filepath) )
            throw new ODRNotFoundException('The image at "'.$filepath.'" does not exist on the server', true, 0xedbb893c);

        // ----------------------------------------
        // Create thumbnails (and any other reiszed versions) of the original image before anything
        //  happens
        $resized_images = $this->entity_creation_service->createResizedImages($existing_image, $filepath, true);


        // ----------------------------------------
        // The original image entity should have its height/width updated to match the image file on
        //  the server
        $sizes = getimagesize($filepath);
        $existing_image->setimageWidth($sizes[0]);
        $existing_image->setimageHeight($sizes[1]);
        $existing_image->setOriginalChecksum( md5_file($filepath) );
        $this->em->persist($existing_image);

        // Mark the meta entry as updated
        $im_meta = $existing_image->getImageMeta();
        $im_meta->setUpdatedBy($user);
        $im_meta->setUpdated(new \DateTime());
        $this->em->persist($im_meta);

        // Move the uploaded image into the not-web-accessible directory
        $existing_filepath = $existing_image->getLocalFileName();
        $protected_filepath = $this->odr_crypto_dir.'/'.$existing_filepath;
        rename($filepath, $protected_filepath);


        // ----------------------------------------
        // The resized images should all be in the upload directory
        $dirname = pathinfo($filepath, PATHINFO_DIRNAME);
        foreach ($resized_images as $i) {
            // Set the correct checksum prior to moving it back into the non-web-accessible space
            $filename = $i->getFilename();
            $new_filepath = $dirname.'/'.$filename;
            $i->setOriginalChecksum( md5_file($new_filepath) );
            $this->em->persist($i);

            // Move the uploaded image into the not-web-accessible directory
            $existing_filepath = $i->getLocalFileName();
            $protected_filepath = $this->odr_crypto_dir.'/'.$existing_filepath;
            rename($new_filepath, $protected_filepath);
        }

        // Don't need to delete symlinks or ensure directories exist, because neither the uuid
        //  nor the public status changed

        $this->em->flush();


        // ----------------------------------------
        // Fire off the required events before returning the newly created file
        self::fireEvents($existing_image, $user);
    }


    /**
     * All of these upload operations require multiple events to be fired...
     *
     * @param File|Image $file
     * @param ODRUser $user
     */
    private function fireEvents($file, $user)
    {
        $datarecord = $file->getDataRecord();
        $datafield = $file->getDataField();

        // This are all wrapped in a try/catch block because any uncaught exceptions thrown by the
        //  event subscribers will prevent file encryption otherwise...
        try {
            $event = new FilePostUploadEvent($file, $datafield);
            $this->event_dispatcher->dispatch($event, FilePostUploadEvent::NAME);
        }
        catch (\Exception) {
            // ...don't particularly want to rethrow the error since it'll interrupt
            //  everything downstream of the event...having file encryption interrupted is not
            //  acceptable though, so any errors need to disappear
//            if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                throw $e;
        }

        try {
            $event = new DatafieldModifiedEvent($datafield, $user);
            $this->event_dispatcher->dispatch($event, DatafieldModifiedEvent::NAME);
        }
        catch (\Exception $e) {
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
//            if ( $this->container->getParameter('kernel.environment') === 'dev' )
//                throw $e;
        }
    }


    /**
     * Creates (but does not start) a Symfony StreamedResponse to permit downloading of any size of file.
     *
     * @param File|Image $file
     * @param string $absolute_filepath
     *
     * @throws \Exception
     *
     * @return StreamedResponse
     */
    public function createDownloadResponse($file, $absolute_filepath)
    {
        $response = new StreamedResponse();

        // If the File/Image doesn't exist, then this function can't continue
        if ( !file_exists($absolute_filepath) )
            throw new ODRNotFoundException('"'.$absolute_filepath.'" does not exist', true);

        $handle = fopen($absolute_filepath, 'r');
        if ($handle === false)
            throw new ODRException('Unable to open existing file at "'.$absolute_filepath.'"', true);

        // Attach the original filename to the download
        $display_filename = $file->getOriginalFileName();  // NOTE: thumbnail images return their parent's name
        if ($display_filename == null) {
            $default_filename = 'File_'.$file->getUniqueId().'.'.$file->getExt();
            if ( $file instanceof Image )
                $default_filename = 'Image_'.$file->getUniqueId().'.'.$file->getExt();

            $display_filename = $default_filename;
        }

        // Set up a response to send the file/image back
        $response->setPrivate();
        $response->headers->set('Content-Type', mime_content_type($absolute_filepath));
        $response->headers->set('Content-Length', filesize($absolute_filepath));
//        $response->headers->set('Content-Disposition', 'attachment; filename="'.$display_filename.'";');
        $type = 'attachment;';
        if ( $file instanceof Image )
            $type = 'inline;';
        $response->headers->set('Content-Disposition', $type.' filename="'.$display_filename.'";');

        // Have to specify all these properties just so that the last one can be false...otherwise Flow.js can't keep track of the progress
        $response->headers->setCookie(
            \Symfony\Component\HttpFoundation\Cookie::create(
                'fileDownload',  // name
                'true',          // value
                0,               // duration set to 'session'
                '/',             // default path
                null,            // default domain
                false,           // don't require HTTPS
                false
            )
        );

        //$response->sendHeaders();

        // Use symfony's StreamedResponse to send the decrypted file back in chunks to the user
        $response->setCallback(function () use ($handle): void {
            while (!feof($handle)) {
                $buffer = fread($handle, 65536);    // attempt to send 64Kb at a time
                echo $buffer;
                flush();
            }
            fclose($handle);
        });

        return $response;
    }
}
