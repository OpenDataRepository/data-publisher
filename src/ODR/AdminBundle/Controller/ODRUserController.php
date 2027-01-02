<?php

/**
 * Open Data Repository Data Publisher
 * ODRUser Controller
 * (C) 2015 by Nathan Stone (nate.stone@opendatarepository.org)
 * (C) 2015 by Alex Pires (ajpires@email.arizona.edu)
 * Released under the GPLv2
 *
 * The user controller handles setting user roles/permissions, and
 * completely replaces the default FoS functionality for creating,
 * editing, and deleting users.
 *
 * Password resetting is handled by the ODR UserBundle by overriding
 * the relevant section of the FoSUserBundle.
 *
 */

namespace ODR\AdminBundle\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\Controller;

// ODR
use ODR\AdminBundle\Entity\DataType;
use ODR\AdminBundle\Entity\Theme;
use ODR\OpenRepository\UserBundle\Entity\User as ODRUser;
// Exceptions
use ODR\AdminBundle\Exception\ODRBadRequestException;
use ODR\AdminBundle\Exception\ODRException;
use ODR\AdminBundle\Exception\ODRForbiddenException;
use ODR\AdminBundle\Exception\ODRNotFoundException;
// Forms
use ODR\AdminBundle\Form\ODRAdminChangeEmailForm;
use ODR\AdminBundle\Form\ODRAdminChangePasswordForm;
use ODR\AdminBundle\Form\ODRUserProfileForm;
// OAuth
// Services
use ODR\AdminBundle\Component\Service\CacheService;
use ODR\AdminBundle\Component\Service\DatatreeInfoService;
use ODR\AdminBundle\Component\Service\ODRRenderService;
use ODR\AdminBundle\Component\Service\PermissionsManagementService;
use ODR\AdminBundle\Component\Service\ThemeInfoService;
// Symfony
use ODR\OpenRepository\UserBundle\Component\Service\ODRUserManager as UserManager;
use Symfony\Bundle\FrameworkBundle\Routing\Router;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;


class ODRUserController extends ODRCustomController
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
        private readonly CacheService $cache_service
    ) {
        parent::__construct($clone_theme_service, $database_info_service, $datarecord_info_service, $datatree_info_service, $entity_meta_modify_service, $render_service, $tab_helper_service, $permissions_management_service, $table_theme_helper_service, $theme_info_service, $search_service, $search_key_service);
    }

    /**
     * Renders a form to allow admins to create a new user
     *
     * @param Request $request
     *
     * @return Response
     */
    public function createnewuserAction(Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Grab necessary objects
            /** @var PermissionsManagementService $pm_service */
            $pm_service = $this->permissions_management_service;
            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');


            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';
            $datatype_permissions = $pm_service->getDatatypePermissions($admin_user);

            // User has to be an admin of at least one datatype to do this
            $is_datatype_admin = false;
            foreach ($datatype_permissions as $dt_id => $dt_permission) {
                if ( isset($dt_permission['dt_admin']) && $dt_permission['dt_admin'] == 1 ) {
                    $is_datatype_admin = true;
                    break;
                }
            }

            if ( !$is_datatype_admin )
                throw new ODRForbiddenException();
            // --------------------

            // Create the form that will be used
            $new_user = new ODRUser();
            $form = $this->createForm(ODRUserProfileForm::class, $new_user);

            // Render and return the form
            $return['d'] = [
                'html' => $templating->render(
                    '@ODRAdmin/ODRUser/create_user.html.twig',
                    [
                        'profile_form' => $form->createView(),
                    ]
                )
            ];

        }
        catch (\Exception $e) {
            $source = 0xeaa9d56a;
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
     * Checks whether a given email address is already in use.
     *
     * Returns a -1 if the user checked their own email or that of a super admin
     * Returns a 0 if the email is not in use
     * Otherwise, returns the ID of the user that owns the email address
     *
     * @param Request $request
     *
     * @return Response
     */
    public function checkemailexistenceAction(Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Ensure request is properly formed first
            $post = $request->request->all();
            if ( !isset($post['email']) )
                throw new ODRBadRequestException();

            /** @var PermissionsManagementService $pm_service */
            $pm_service = $this->permissions_management_service;
            /** @var UserManager $user_manager */
            $user_manager = $this->container->get('fos_user.user_manager');


            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';
            $datatype_permissions = $pm_service->getDatatypePermissions($admin_user);

            // User has to be an admin of at least one datatype to do this
            $is_datatype_admin = false;
            foreach ($datatype_permissions as $dt_id => $dt_permission) {
                if ( isset($dt_permission['dt_admin']) && $dt_permission['dt_admin'] == 1 ) {
                    $is_datatype_admin = true;
                    break;
                }
            }

            if ( !$is_datatype_admin )
                throw new ODRForbiddenException();
            // --------------------

            // Attempt to find a user with this email address
            $email = $post['email'];
            /** @var ODRUser $target_user */
            $target_user = $user_manager->findUserByEmail($email);

            // If found, return their user id
            if ($target_user !== null) {
                if ( $target_user->getId() === $admin_user->getId() || $target_user->hasRole('ROLE_SUPER_ADMIN') ) {
                    // Don't "find" super admins, or the user calling this function
                    $return['d'] = -1;
                }
                else {
                    // A user with this email already exists, return their user id
                    $return['d'] = $target_user->getId();

                    // TODO - this also returns "success" with the ids of deleted users...is this a problem?
                    // TODO - should non-super-admins be able to undelete users?
                }
            }
            else {
                // No user with this email exists
                $return['d'] = 0;
            }
        }
        catch (\Exception $e) {
            $source = 0x4a78400f;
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
     * Uses the provided form to create a new user
     *
     * @param Request $request
     *
     * @return Response
     */
    public function savenewuserAction(Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Ensure request is properly formed first
            $post = $request->request->all();
            if ( !isset($post['ODRUserProfileForm']) )
                throw new ODRBadRequestException();
            $post = $post['ODRUserProfileForm'];


            // Grab necessary objects
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();
            /** @var Router $router */
            $router = $this->container->get('router');

            /** @var PermissionsManagementService $pm_service */
            $pm_service = $this->permissions_management_service;
            /** @var UserManager $user_manager */
            $user_manager = $this->container->get('fos_user.user_manager');


            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';
            $datatype_permissions = $pm_service->getDatatypePermissions($admin_user);

            // User has to be an admin of at least one datatype to do this
            $is_datatype_admin = false;
            foreach ($datatype_permissions as $dt_id => $dt_permission) {
                if ( isset($dt_permission['dt_admin']) && $dt_permission['dt_admin'] == 1 ) {
                    $is_datatype_admin = true;
                    break;
                }
            }

            if ( !$is_datatype_admin )
                throw new ODRForbiddenException();
            // --------------------


            // Ensure a user with the specified email doesn't already exist...
            $email = $post['email'];
            /** @var ODRUser $target_user */
            $target_user = $user_manager->findUserByEmail($email);
            if ($target_user !== null) {
                // If user already exists, just return the url to their permissions page
                $url = $router->generate( 'odr_manage_user_groups', ['user_id' => $target_user->getId()] );
                $return['d'] = ['url' => $url];
            }
            else {
                // Create a new user and bind the form to it
                $new_user = new ODRUser();
                $form = $this->createForm(ODRUserProfileForm::class, $new_user);

                $form->handleRequest($request);

                if ($form->isSubmitted()) {

                    // Password fields matching is handled by the Symfony Form 'repeated' field
                    // Password length and complexity is handled by the isPasswordValid() callback function in ODR\OpenRepository\UserBundle\Entity\User

                    // TODO - check for additional errors to throw?

//$form->addError( new FormError("don't save form...") );

                    // If no errors...
                    if ($form->isValid()) {
                        // Only a super-admin creates an account that can log in right away...for
                        //  anybody else the account is created DISABLED, and a super-admin has to
                        //  enable it (user list -> un-delete), which keeps the human approval step
                        $enabled = $admin_user->hasRole('ROLE_SUPER_ADMIN');
                        $new_user->setEnabled($enabled);
                        $new_user->addRole('ROLE_USER');

                        // Save changes to the user
                        $user_manager->updateUser($new_user);
                        $em->refresh($new_user);

                        // Enabled accounts go on to the permissions page.  That page doesn't exist
                        //  for a disabled account, so the creator goes back to the user list instead
                        if ($enabled)
                            $url = $router->generate( 'odr_manage_user_groups', ['user_id' => $new_user->getId()] );
                        else
                            $url = $router->generate( 'odr_user_list' );
                        $return['d'] = ['url' => $url, 'enabled' => $enabled];
                    }
                    else {
                        // Form validation failed
                        $error_str = parent::ODR_getErrorMessages($form);
                        throw new ODRException($error_str);
                    }
                }
            }
        }
        catch (\Exception $e) {
            $source = 0xc5f96e25;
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
     * Returns the profile editing HTML for a non-admin user
     * 
     * @param Request $request
     * 
     * @return Response
     */
    public function selfeditprofileAction(Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');

            // ----------------------------------------
            // Grab the specified user
            /** @var ODRUser $user */
            $user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            // Don't need to check permissions...this only returns the page to edit the user's own profile

            // User is doing this to his own profile, by definition
            $self_edit = true;

            $can_change_email = self::canChangeEmail($user, $user);
            $can_change_password = self::canChangePassword($user, $user);


            // ----------------------------------------
            // OAuth client (HWIOAuthBundle, GitHub/Google login) removed in the Symfony 5 upgrade -- was unused
            $connected_oauth_resources = [];
            $has_oauth_providers = false;


            // ----------------------------------------
            // OAuth server (FOSOAuthServerBundle) removed in the Symfony 5 upgrade -- feature was unused
            $has_oauth_clients = false;
            $owned_clients = [];
            $site_baseurl = $this->getParameter('site_baseurl');


            // ----------------------------------------
            // Create a new form to edit the user
            $form = $this->createForm(ODRUserProfileForm::class, $user, ['target_user_id' => $user->getId()]);

            // Render them in a list
            $return['d'] = [
                'html' => $templating->render(
                    '@ODRAdmin/ODRUser/user_profile.html.twig',
                    [
                        'profile_form' => $form->createView(),
                        'current_user' => $user,
                        'target_user' => $user,
                        'self_edit' => $self_edit,
                        'can_change_email' => $can_change_email,
                        'can_change_password' => $can_change_password,

                        'has_oauth_providers' => $has_oauth_providers,
                        'connected_oauth_resources' => $connected_oauth_resources,

                        'has_oauth_clients' => $has_oauth_clients,
                        'owned_clients' => $owned_clients,
                        'site_baseurl' => $site_baseurl,
                    ]
                )
            ];

        }
        catch (\Exception $e) {
            $source = 0x97f688bd;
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
     * Returns the HTML for an admin user to modify profile information for any other user
     * 
     * @param integer $user_id The database id of the user to edit.
     * @param Request $request
     * 
     * @return Response
     */
    public function editprofileAction($user_id, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Grab the specified user
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');


            /** @var ODRUser $target_user */
            $target_user = $em->getRepository('ODR\OpenRepository\UserBundle\Entity\User')->find($user_id);
            if ($target_user == null || !$target_user->isEnabled())
                throw new ODRNotFoundException('User');

            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            // If the user is a super admin, or the user is doing this action to his own profile
            //  for some reason...
            if ( $admin_user->hasRole('ROLE_SUPER_ADMIN') || $admin_user->getId() == $target_user->getId() ) {
                // ...then permissions aren't an issue
            }
            else {
                // ...otherwise, don't allow a user to see/edit another user's profile
                throw new ODRForbiddenException();
            }
            // --------------------

            // Store whether the user is doing this to his own profile or not
            $self_edit = false;
            if ($admin_user->getId() == $target_user->getId())
                $self_edit = true;

            $can_change_email = self::canChangeEmail($admin_user, $target_user);
            $can_change_password = self::canChangePassword($admin_user, $target_user);


            // ----------------------------------------
            // OAuth client (HWIOAuthBundle, GitHub/Google login) removed in the Symfony 5 upgrade -- was unused
            $connected_oauth_resources = [];
            $has_oauth_providers = false;


            // ----------------------------------------
            // OAuth server (FOSOAuthServerBundle) removed in the Symfony 5 upgrade -- feature was unused
            $has_oauth_clients = false;
            $owned_clients = [];
            $site_baseurl = $this->getParameter('site_baseurl');


            // ----------------------------------------
            // Create a new form to edit the user
            $form = $this->createForm(
                ODRUserProfileForm::class,
                $target_user,
                [
                    'target_user_id' => $target_user->getId()
                ]
            );

            // Render them in a list
            $return['d'] = [
                'html' => $templating->render(
                    '@ODRAdmin/ODRUser/user_profile.html.twig',
                    [
                        'profile_form' => $form->createView(),
                        'current_user' => $admin_user,
                        'target_user' => $target_user,
                        'self_edit' => $self_edit,
                        'can_change_email' => $can_change_email,
                        'can_change_password' => $can_change_password,

                        'has_oauth_providers' => $has_oauth_providers,
                        'connected_oauth_resources' => $connected_oauth_resources,

                        'has_oauth_clients' => $has_oauth_clients,
                        'owned_clients' => $owned_clients,
                        'site_baseurl' => $site_baseurl,
                    ]
                )
            ];

        }
        catch (\Exception $e) {
            $source = 0xb6a03520;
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
     * Returns whether the given admin user can change the target user's email.
     *
     * @param ODRUser $admin_user
     * @param ODRUser $target_user
     * @return bool
     */
    private function canChangeEmail($admin_user, $target_user)
    {
        if ( $admin_user->hasRole('ROLE_SUPER_ADMIN') ) {
            if ( $admin_user->getId() == $target_user->getId() || !$target_user->hasRole('ROLE_SUPER_ADMIN') ) {
                // Super-admins can change their own email, or the email of other non-super-admin users
                return true;
            }
        }

        return false;
    }


    /**
     * Returns whether the given admin user can change the target user's password.
     *
     * @param ODRUser $admin_user
     * @param ODRUser $target_user
     * @return bool
     */
    private function canChangePassword($admin_user, $target_user)
    {
        if ( $admin_user->hasRole('ROLE_SUPER_ADMIN') || $admin_user->getId() == $target_user->getId() ) {
            // A user's password can be changed by themself or by a super admin
            return true;
        }

        return false;
    }


    /**
     * Wrapper function that allows a non-admin user to save changes to his own profile.
     * 
     * @param Request $request
     * 
     * @return Response
     */
    public function selfsaveprofileAction(Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Need to get the user id out of the form to check permissions...
            $post = $request->request->all();
            if ( !isset($post['ODRUserProfileForm']) )
                throw new ODRBadRequestException();
            if ( !isset($post['ODRUserProfileForm']['user_id']) )
                throw new ODRBadRequestException();

            $user_id = intval( $post['ODRUserProfileForm']['user_id'] );

            // --------------------
            // Grab the current user
            /** @var ODRUser $user */
            $user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            // Only allow this if the user is modifying their own profile
            if ($user->getId() !== $user_id)
                throw new ODRBadRequestException();
            // --------------------


            // Save any changes to the profile
            $username = self::saveProfile($user_id, $request);

            if ( !is_null($username) ) {
                $return['d'] = [
                    'username' => $username
                ];
            }
        }
        catch (\Exception $e) {
            $source = 0x4c69f197;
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
     * Wrapper function that allows an admin user to save changes to any user's profile
     * 
     * @param Request $request
     * 
     * @return Response
     */
    public function saveprofileAction(Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Need to get the user id out of the form to check permissions...
            $post = $request->request->all();
            if ( !isset($post['ODRUserProfileForm']) )
                throw new ODRBadRequestException();
            if ( !isset($post['ODRUserProfileForm']['user_id']) )
                throw new ODRBadRequestException();

            $user_id = intval( $post['ODRUserProfileForm']['user_id'] );

            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var ODRUser $target_user */
            $target_user = $em->getRepository('ODR\OpenRepository\UserBundle\Entity\User')->find($user_id);
            if ($target_user == null || !$target_user->isEnabled())
                throw new ODRNotFoundException('User');

            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            // If the user is a super admin, or the user is doing this action to his own profile
            //  for some reason...
            if ( $admin_user->hasRole('ROLE_SUPER_ADMIN') || $admin_user->getId() == $target_user->getId() ) {
                // ...then permissions aren't an issue
            }
            else {
                // ...otherwise, don't allow a user to see/edit another user's profile
                throw new ODRForbiddenException();
            }
            // --------------------

            // Save any changes to the profile
            $username = self::saveProfile($user_id, $request);

            if ( !is_null($username) ) {
                $return['d'] = [
                    'username' => $username
                ];
            }
        }
        catch (\Exception $e) {
            $source = 0xc6125a86;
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
     * Saves modifications to user profiles to the database.
     *
     * @param integer $target_user_id
     * @param Request $request
     *
     * @return string|null the (possibly new) name of the user, or null if the form didn't save
     * 
     * @throws ODRException
     */
    private function saveProfile($target_user_id, Request $request)
    {
        // Get required objects
        /** @var \Doctrine\ORM\EntityManager $em */
        $em = $this->container->get('doctrine')->getManager();

        /** @var UserManager $user_manager */
        $user_manager = $this->container->get('fos_user.user_manager');

        /** @var ODRUser $target_user */
        $target_user = $em->getRepository('ODR\OpenRepository\UserBundle\Entity\User')->find($target_user_id);
        if ($target_user == null)
            throw new ODRNotFoundException('User');     // theoretically shouldn't happen

        // ----------------------------------------
        $email = $target_user->getEmail();

        // Bind the request to a form
        $form = $this->createForm(
            ODRUserProfileForm::class,
            $target_user,
            [
                'target_user_id' => $target_user->getId()
            ]
        );
        $form->handleRequest($request);

        if ($form->isSubmitted()) {

            // TODO - check for additional non-password errors to throw?
            //$form->addError( new FormError('do not save') );

            // If no errors...
            if ($form->isValid()) {
                // Save changes to the user
                $target_user->setEmail($email);     // as of right now, binding the form will clear the user's email/username because that field is disabled...set the email/username back to what it was originally
                $user_manager->updateUser($target_user);

                // Return the most up-to-date version of the user's first/last name
                $em->refresh($target_user);
                return $target_user->getUserString();
            }
            else {
                // Form validation failed
                $error_str = parent::ODR_getErrorMessages($form);
                throw new ODRException($error_str);
            }
        }

        return null;
    }


    /**
     * Returns the HTML for an admin user to change another user's email
     *
     * @param integer $user_id The database id of the user to edit.
     * @param Request $request
     *
     * @return Response
     */
    public function changeemailAction($user_id, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Grab the specified user
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');


            /** @var ODRUser $target_user */
            $target_user = $em->getRepository('ODR\OpenRepository\UserBundle\Entity\User')->find($user_id);
            if ($target_user == null || !$target_user->isEnabled())
                throw new ODRNotFoundException('User');

            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            if ( self::canChangeEmail($admin_user, $target_user) ) {
                // User is allowed to change this (other) user's email
            }
            else {
                throw new ODRForbiddenException();
            }
            // --------------------

            // Create a new form to edit the user
            $form = $this->createForm(
                ODRAdminChangeEmailForm::class,
                $target_user,
                [
                    'target_user_id' => $target_user->getId()
                ]
            );

            // Render them in a list
            $return['d'] = [
                'html' => $templating->render(
                    '@ODRAdmin/ODRUser/change_email.html.twig',
                    [
                        'form' => $form->createView(),
                        'current_user' => $admin_user,
                        'target_user' => $target_user,
                    ]
                )
            ];

        }
        catch (\Exception $e) {
            $source = 0x10f2f148;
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
     * Saves changes an admin makes to another user's email
     *
     * @param Request $request
     *
     * @return Response
     */
    public function saveemailAction(Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Need to get the user id out of the form to check permissions...
            $post = $request->request->all();
            if ( !isset($post['ODRAdminChangeEmailForm']['user_id']) )
                throw new ODRBadRequestException();

            $target_user_id = intval( $post['ODRAdminChangeEmailForm']['user_id'] );


            // Grab necessary objects
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var UserManager $user_manager */
            $user_manager = $this->container->get('fos_user.user_manager');

            /** @var ODRUser $target_user */
            $target_user = $em->getRepository('ODR\OpenRepository\UserBundle\Entity\User')->find($target_user_id);
            if ($target_user == null)
                throw new ODRNotFoundException('User');


            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            if ( self::canChangeEmail($admin_user, $target_user) ) {
                // User is allowed to change this (other) user's email
            }
            else {
                throw new ODRForbiddenException();
            }
            // --------------------

            // Bind form to user
            $submitted_data = new ODRUser();
            $form = $this->createForm(
                ODRAdminChangeEmailForm::class,
                $submitted_data,
                [
                    'target_user_id' => $target_user->getId()
                ]
            );
            $form->handleRequest($request);

            if ($form->isSubmitted()) {
                // Need to prevent duplicate email addresses...
                $new_email = $submitted_data->getEmail();
                $existing_user = $user_manager->findUserByEmail($new_email);

                // ...so throw an error if this email address belongs to a different user
                if ( !is_null($existing_user) && $existing_user->getId() !== $target_user->getId() )
                    $form->addError( new FormError('duplicate email') );

                // TODO - check for additional errors to throw?
                //$form->addError( new FormError('do not save') );

                // If no errors...
                if ($form->isValid()) {
                    // Update the user's email and save the change
                    $target_user->setEmail($new_email);
                    $user_manager->updateUser($target_user);
                }
                else {
                    // Form validation failed
                    $error_str = parent::ODR_getErrorMessages($form);
                    throw new ODRException($error_str);
                }
            }
        }
        catch (\Exception $e) {
            $source = 0xa0fa26f1;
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
     * Returns the HTML for an admin user to change another user's password
     * TODO - this is seriously bad...password changing should be handled over email, not by admins
     * 
     * @param integer $user_id The database id of the user to edit.
     * @param Request $request
     * 
     * @return Response
     */
    public function changepasswordAction($user_id, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Grab the specified user
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');


            /** @var ODRUser $target_user */
            $target_user = $em->getRepository('ODR\OpenRepository\UserBundle\Entity\User')->find($user_id);
            if ($target_user == null || !$target_user->isEnabled())
                throw new ODRNotFoundException('User');

            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            if ( self::canChangePassword($admin_user, $target_user) ) {
                // User is allowed to change this (other) user's password
            }
            else {
                throw new ODRForbiddenException();
            }
            // --------------------

            // Create a new form to edit the user
            $form = $this->createForm(
                ODRAdminChangePasswordForm::class,
                $target_user,
                [
                    'target_user_id' => $target_user->getId()
                ]
            );

            // Render them in a list
            $return['d'] = [
                'html' => $templating->render(
                    '@ODRAdmin/ODRUser/change_password.html.twig',
                    [
                        'form' => $form->createView(),
                        'current_user' => $admin_user,
                        'target_user' => $target_user,
                    ]
                )
            ];

        }
        catch (\Exception $e) {
            $source = 0x6c1fc667;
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
     * Saves changes an admin makes to another user's password
     * TODO - this is seriously bad...password changing should be handled over email, not by admins
     *
     * @param Request $request
     *
     * @return Response
     */
    public function savepasswordAction(Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Need to get the user id out of the form to check permissions...
            $post = $request->request->all();
            if ( !isset($post['ODRAdminChangePasswordForm']) )
                throw new ODRBadRequestException();
            if ( !isset($post['ODRAdminChangePasswordForm']['user_id']) )
                throw new ODRBadRequestException();

            $target_user_id = intval( $post['ODRAdminChangePasswordForm']['user_id'] );


            // Grab necessary objects
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var UserManager $user_manager */
            $user_manager = $this->container->get('fos_user.user_manager');

            /** @var ODRUser $target_user */
            $target_user = $em->getRepository('ODR\OpenRepository\UserBundle\Entity\User')->find($target_user_id);
            if ($target_user == null)
                throw new ODRNotFoundException('User');


            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            if ( self::canChangePassword($admin_user, $target_user) ) {
                // User is allowed to change this (other) user's password
            }
            else {
                throw new ODRForbiddenException();
            }
            // --------------------

            // Bind form to user
            $form = $this->createForm(
                ODRAdminChangePasswordForm::class,
                $target_user,
                [
                    'target_user_id' => $target_user->getId()
                ]
            );
            $form->handleRequest($request);

            if ($form->isSubmitted()) {
                // Password fields matching is handled by the Symfony Form 'repeated' field
                // Password length and complexity is handled by the isPasswordValid() callback function in ODR\OpenRepository\UserBundle\Entity\User

                // TODO - check for additional errors to throw?
                //$form->addError( new FormError('do not save') );

                // If no errors...
                if ($form->isValid()) {
                    // Save changes to the user
                    $user_manager->updateUser($target_user);
                }
                else {
                    // Form validation failed
                    $error_str = parent::ODR_getErrorMessages($form);
                    throw new ODRException($error_str);
                }
            }
        }
        catch (\Exception $e) {
            $source = 0x482172cc;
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
     * Renders and returns a list of all registered users.
     * 
     * @param Request $request
     * 
     * @return Response
     */
    public function listusersAction(Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {

            /** @var PermissionsManagementService $pm_service */
            $pm_service = $this->permissions_management_service;
            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');


            // --------------------
            // All users have permissions to view the user list
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';
            $datatype_permissions = $pm_service->getDatatypePermissions($admin_user);
            // --------------------


            // Determine whether the user is an admin for any datatype
            $is_datatype_admin = false;
            foreach ($datatype_permissions as $dt_id => $dt_permission) {
                if ( isset($dt_permission['dt_admin']) && $dt_permission['dt_admin'] == 1 ) {
                    $is_datatype_admin = true;
                    break;
                }
            }

            // Determine whether the user can edit any datatype
            $can_edit_datatype = false;
            foreach ($datatype_permissions as $dt_id => $dt_permission) {
                if ( isset($dt_permission['dr_edit']) && $dt_permission['dr_edit'] == 1 ) {
                    $can_edit_datatype = true;
                    break;
                }
            }


            // ----------------------------------------
            // Grab all the users
            /** @var UserManager $user_manager */
            $user_manager = $this->container->get('fos_user.user_manager');
            /** @var ODRUser[] $user_list */
            $user_list = $user_manager->findUsers();    // twig will filter out deleted users, if needed

            // Render the list of users
            $return['d'] = [
                'html' => $templating->render(
                    '@ODRAdmin/ODRUser/user_list.html.twig',
                    [
                        'users' => $user_list,

                        'admin_user' => $admin_user,
                        'is_datatype_admin' => $is_datatype_admin,
                        'can_edit_datatype' => $can_edit_datatype,
                    ]
                )
            ];

        }
        catch (\Exception $e) {
            $source = 0x4f9fcf8c;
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
     * Renders and returns HTML for modifying security roles (USER, DESIGNER, ADMIN) for a user.
     * 
     * @param Request $request
     * 
     * @return Response
     */
    public function managerolesAction(Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {

            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');
            /** @var UserManager $user_manager */
            $user_manager = $this->container->get('fos_user.user_manager');


            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            if ( !$admin_user->hasRole('ROLE_SUPER_ADMIN') )
                throw new ODRForbiddenException();
            // --------------------

            // Grab all the users
            $users = $user_manager->findUsers();    // twig will filter out deleted users

            // Determine whether the Jupyterhub role needs to be displayed
            $using_jupyterhub = false;
//            if ( $this->container->hasParameter('jupyterhub_config') ) {
//                $jupyterhub_config = $this->getParameter('jupyterhub_config');
//
//                $using_jupyterhub = $jupyterhub_config['use_jupyterhub'];
//            }

            // Render them in a list
            $return['d'] = [
                'html' => $templating->render(
                    '@ODRAdmin/ODRUser/manage_roles.html.twig',
                    [
                        'users' => $users,
                        'admin_user' => $admin_user,
                        'using_jupyterhub' => $using_jupyterhub,
                    ]
                )
            ];

        }
        catch (\Exception $e) {
            $source = 0xaa351c38;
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
     * Saves changes made to a user's role (user/editor/designer/admin)
     *
     * @param integer $user_id The database id of the user being modified.
     * @param string $role     Which role to grant the user.
     * @param Request $request
     * 
     * @return Response
     */
    public function setroleAction($user_id, $role, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var CacheService $cache_service*/
            $cache_service = $this->cache_service;
            /** @var UserManager $user_manager */
            $user_manager = $this->container->get('fos_user.user_manager');

            /** @var ODRUser $target_user */
            $target_user = $em->getRepository('ODR\OpenRepository\UserBundle\Entity\User')->find($user_id);
            if ($target_user == null || !$target_user->isEnabled())
                throw new ODRNotFoundException('User');


            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            if ( !$admin_user->hasRole('ROLE_SUPER_ADMIN') )
                throw new ODRForbiddenException();
            // --------------------

            if ( $target_user->getId() == $admin_user->getId() && $role !== 'jupyterhub' )
                throw new ODRBadRequestException('Unable to change own role');
//            if ( $target_user->hasRole('ROLE_SUPER_ADMIN') )
//                throw new ODRBadRequestException('Unable to change role of another Super-Admin');

/*
            // ----------------------------------------
            // Determine whether the Jupyterhub role needs to be dealt with
            $using_jupyterhub = false;
            if ( $this->container->hasParameter('jupyterhub_config') ) {
                $jupyterhub_config = $this->getParameter('jupyterhub_config');

                $using_jupyterhub = $jupyterhub_config['use_jupyterhub'];
            }

            if ($using_jupyterhub && $role == 'jupyterhub') {
                // Unlike the other roles, this one is a toggle
                if ( $target_user->hasRole('ROLE_JUPYTERHUB_USER') )
                    $target_user->removeRole('ROLE_JUPYTERHUB_USER');
                else
                    $target_user->addRole('ROLE_JUPYTERHUB_USER');
            }
*/

            // ----------------------------------------
            // Users are only allowed to have one of the ODR-specific roles at once
            if ($role == 'user') {
                // User got demoted to the regular user group
                $target_user->addRole('ROLE_USER');
                $target_user->removeRole('ROLE_SUPER_ADMIN');
            }
            else if ($role == 'sadmin') {
                // User got added to the super-admin group
                $target_user->addRole('ROLE_USER');
                $target_user->addRole('ROLE_SUPER_ADMIN');

                // ----------------------------------------
                // Since the user is now a super-admin, they'll be treated as being members of every
                //  datatype's admin group...this makes membership in other groups pointless, so
                //  remove them from all the groups they're currently a member of
                // NOTE - doing it this way because doctrine doesn't support multi-table updates
                $query_str =
                   'UPDATE odr_user_group AS ug, odr_group AS g
                    SET ug.deletedAt = NOW(), ug.deletedBy = :admin_user_id
                    WHERE ug.group_id = g.id
                    AND ug.user_id = :user_id
                    AND ug.deletedAt IS NULL AND g.deletedAt IS NULL';
                $parameters = [
                    'admin_user_id' => $admin_user->getId(),
                    'user_id' => $target_user->getId()
                ];

                $conn = $em->getConnection();
                $rowsAffected = $conn->executeStatement($query_str, $parameters);
            }

            $user_manager->updateUser($target_user);

            // Delete the cached permissions for this user
            $cache_service->delete('user_'.$user_id.'_permissions');
        }
        catch (\Exception $e) {
            $source = 0xee335a24;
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
     * Deletes a User.
     * 
     * @param integer $user_id The database id of the user being deleted.
     * @param Request $request
     * 
     * @return Response
     */
    public function deleteuserAction($user_id, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';
            if ( !$admin_user->hasRole('ROLE_SUPER_ADMIN') )
                throw new ODRForbiddenException();
            // --------------------

            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var CacheService $cache_service*/
            $cache_service = $this->cache_service;
            /** @var UserManager $user_manager */
            $user_manager = $this->container->get('fos_user.user_manager');

            /** @var ODRUser $target_user */
            $target_user = $em->getRepository('ODR\OpenRepository\UserBundle\Entity\User')->find($user_id);
            if ( $target_user == null )
                throw new ODRNotFoundException('User');
            if ( !$target_user->isEnabled() )
                throw new ODRBadRequestException();

            // Prevent super-admins from being deleted?
//            if ( $target_user->hasRole('ROLE_SUPER_ADMIN') )
//                throw new ODRException('Unable to delete another Super-Admin user');

            // Remove user from all the groups they're currently a member of
            // NOTE - using $em->getConnection()->executeStatement(...) because
            //  $em->createQuery(...)->execute() doesn't support multi-table updates
            $query_str =
               'UPDATE odr_user_group AS ug, odr_group AS g
                SET ug.deletedAt = NOW(), ug.deletedBy = :admin_user_id
                WHERE ug.group_id = g.id AND ug.user_id = :user_id
                AND ug.deletedAt IS NULL AND g.deletedAt IS NULL';
            $parameters = [
                'admin_user_id' => $admin_user->getId(),
                'user_id' => $target_user->getId()
            ];

            $conn = $em->getConnection();
            $rowsAffected = $conn->executeStatement($query_str, $parameters);

            // Demote the user to the regular user group
            $target_user->addRole('ROLE_USER');
            $target_user->removeRole('ROLE_SUPER_ADMIN');

            // Delete the user's cached permissions
            $cache_service->delete('user_'.$user_id.'_permissions');


            // This may not be the right way to do it...
            $target_user->setEnabled(0);
            $user_manager->updateUser($target_user);


            // ----------------------------------------
            // Update the user list
            $user_manager->findUsers();

            // Generate a redirect to the user list
            /** @var Router $router */
            $router = $this->container->get('router');
            $return['d'] = [
                'url' => $router->generate('odr_user_list')
            ];
        }
        catch (\Exception $e) {
            $source = 0x750059fa;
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
     * Undeletes a User.
     * 
     * @param integer $user_id The database id of the user being reinstated.
     * @param Request $request
     * 
     * @return Response
     */
    public function undeleteuserAction($user_id, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';
            if ( !$admin_user->hasRole('ROLE_SUPER_ADMIN') )
                throw new ODRForbiddenException();


            // TODO - should non-super-admins be able to undelete users?
            // --------------------

            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var UserManager $user_manager */
            $user_manager = $this->container->get('fos_user.user_manager');

            /** @var ODRUser $target_user */
            $target_user = $em->getRepository('ODR\OpenRepository\UserBundle\Entity\User')->find($user_id);
            if ( $target_user == null )
                throw new ODRNotFoundException('User');
            if ( $target_user->isEnabled() )
                throw new ODRBadRequestException();

            // This may not be the right way to do it...
            $target_user->setEnabled(1);
            $user_manager->updateUser($target_user);


            // ----------------------------------------
            // Update the user list
            $user_manager->findUsers();

            // Generate a redirect to the user list
            /** @var Router $router */
            $router = $this->container->get('router');
            $return['d'] = [
                'url' => $router->generate('odr_user_list')
            ];
        }
        catch (\Exception $e) {
            $source = 0x79443334;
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
     * Loads the wrapper for selecting which theme the admin user wants to view through the eyes of the given user.
     *
     * @param integer $user_id
     * @param integer $datatype_id
     * @param Request $request
     *
     * @return Response
     */
    public function vieweffectivepermissionsAction($user_id, $datatype_id, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Required objects
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var DatatreeInfoService $dti_service */
            $dti_service = $this->datatree_info_service;
            /** @var PermissionsManagementService $pm_service */
            $pm_service = $this->permissions_management_service;
            /** @var ThemeInfoService $theme_info_service */
            $theme_info_service = $this->theme_info_service;
            /** @var \Twig\Environment $templating */
            $templating = $this->container->get('twig');


            /** @var DataType $datatype */
            $datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType')->find($datatype_id);
            if ($datatype == null)
                throw new ODRNotFoundException('Datatype');

            /** @var ODRUser $target_user */
            $target_user = $em->getRepository('ODR\OpenRepository\UserBundle\Entity\User')->find($user_id);
            if ($target_user == null || !$target_user->isEnabled())
                throw new ODRNotFoundException('User');

            $top_level_datatypes = $dti_service->getTopLevelDatatypes();
            if ( !in_array($datatype_id, $top_level_datatypes) )
                throw new ODRBadRequestException('Only available for top-level Datatypes');


            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            if ( !$pm_service->isDatatypeAdmin($admin_user, $datatype) )
                throw new ODRForbiddenException();
            // --------------------


            // Load permissions of target user
            $datatype_permissions = $pm_service->getDatatypePermissions($target_user);
//print '<pre>'.print_r($datatype_permissions, true).'</pre>'; exit();

            /*
            // Also want all themes for this datatype
            $master_themes = $theme_info_service->getAvailableThemes($admin_user, $datatype);
            $search_result_themes = $theme_info_service->getAvailableThemes($admin_user, $datatype, 'search_results');

            $theme_list = array();
            foreach ($master_themes as $t)
                $theme_list[] = $t;
            foreach ($search_result_themes as $t)
                $theme_list[] = $t;
            */

            // ...though since displaying all themes seems excessive and/or pointless for the moment,
            //  only do the master theme right now
            $master_theme = $theme_info_service->getDatatypeMasterTheme($datatype->getId());


            // Render and return the required HTML
            $return['d'] = [
                'html' => $templating->render(
                    '@ODRAdmin/ODRUser/view_wrapper.html.twig',
                    [
                        'target_user' => $target_user,
                        'datatype_permissions' => $datatype_permissions,

                        'datatype' => $datatype,
                        'master_theme' => $master_theme,
                    ]
                )
            ];
        }
        catch (\Exception $e) {
            $source = 0x8f12f6cb;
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
     * Loads the specified theme and filters by the specified user's permissions.
     *
     * @param integer $user_id
     * @param integer $theme_id
     * @param Request $request
     *
     * @return Response
     */
    public function viewpermissionsresultAction($user_id, $theme_id, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Required objects
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var DatatreeInfoService $dti_service */
            $dti_service = $this->datatree_info_service;
            /** @var PermissionsManagementService $pm_service */
            $pm_service = $this->permissions_management_service;
            /** @var ThemeInfoService $theme_service */
            $theme_service = $this->theme_info_service;


            /** @var ODRUser $target_user */
            $target_user = $em->getRepository('ODR\OpenRepository\UserBundle\Entity\User')->find($user_id);
            if ($target_user == null || !$target_user->isEnabled())
                throw new ODRNotFoundException('User');

            /** @var Theme $theme */
            $theme = $em->getRepository('ODR\AdminBundle\Entity\Theme')->find($theme_id);
            if ($theme == null)
                throw new ODRNotFoundException('Theme');

            $datatype = $theme->getDataType();
            if ($datatype->getDeletedAt() != null)
                throw new ODRNotFoundException('Datatype');
            $datatype_id = $datatype->getId();

            $top_level_datatypes = $dti_service->getTopLevelDatatypes();
            if ( !in_array($datatype_id, $top_level_datatypes) )
                throw new ODRBadRequestException('Only available for top-level Datatypes');

            $top_level_themes = $theme_service->getTopLevelThemes();
            if ( !in_array($theme_id, $top_level_themes) )
                throw new ODRBadRequestException('Only available for top-level Themes');


            // --------------------
            // Ensure user has permissions to be doing this
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';

            if ( !$pm_service->isDatatypeAdmin($admin_user, $datatype) )
                throw new ODRForbiddenException();
            if ( !$pm_service->canViewDatatype($target_user, $datatype) )
                throw new ODRForbiddenException('The requested user is unable to view this datatype.');
            // --------------------


            // ----------------------------------------
            // Render the datatype from the target user's point of view
            /** @var ODRRenderService $odr_render_service */
            $odr_render_service = $this->render_service;
            $page_html = $odr_render_service->getViewAsUserHTML($admin_user, $target_user, $theme);

            $return['d'] = [
                'html' => $page_html
            ];
        }
        catch (\Exception $e) {
            $source = 0x1206f648;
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
