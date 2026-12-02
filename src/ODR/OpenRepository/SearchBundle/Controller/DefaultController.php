<?php

/**
 * Open Data Repository Data Publisher
 * Search Controller
 * (C) 2015 by Nathan Stone (nate.stone@opendatarepository.org)
 * (C) 2015 by Alex Pires (ajpires@email.arizona.edu)
 * Released under the GPLv2
 *
 * The search controller handles rendering of search pages and
 * the actual process of searching.
 *
 * The rendering of the results from searching is handled by
 * ODRCustomController.
 */

namespace ODR\OpenRepository\SearchBundle\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\Controller;

// Controllers/Classes
use ODR\AdminBundle\Controller\ODRCustomController;
// Entities
use ODR\AdminBundle\Entity\DataType;
use ODR\AdminBundle\Entity\DataTypeMeta;
use ODR\AdminBundle\Entity\StoredSearchKey;
use ODR\AdminBundle\Entity\Theme;
use ODR\OpenRepository\UserBundle\Entity\User as ODRUser;
// Exceptions
use ODR\AdminBundle\Exception\ODRBadRequestException;
use ODR\AdminBundle\Exception\ODRException;
use ODR\AdminBundle\Exception\ODRForbiddenException;
use ODR\AdminBundle\Exception\ODRNotFoundException;
// Services
use ODR\AdminBundle\Component\Service\DatabaseInfoService;
use ODR\AdminBundle\Component\Service\RecaptchaService;
use ODR\AdminBundle\Component\Service\DatarecordInfoService;
use ODR\AdminBundle\Component\Service\ODRTabHelperService;
use ODR\AdminBundle\Component\Service\PaginationHelperService;
use ODR\AdminBundle\Component\Service\PermissionsManagementService;
use ODR\AdminBundle\Component\Service\ThemeInfoService;
use ODR\OpenRepository\SearchBundle\Component\Service\SearchAPIService;
use ODR\OpenRepository\SearchBundle\Component\Service\SearchKeyService;
use ODR\OpenRepository\SearchBundle\Component\Service\SearchRedirectService;
use ODR\OpenRepository\SearchBundle\Component\Service\SearchSidebarService;
use ODR\OpenRepository\UserBundle\Component\Service\TrackedPathService;
// Symfony
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Router;


class DefaultController extends \Symfony\Bundle\FrameworkBundle\Controller\AbstractController
{

    public function __construct(
        private readonly DatabaseInfoService $database_info_service,
        private readonly DatarecordInfoService $datarecord_info_service,
        private readonly PaginationHelperService $pagination_helper_service,
        private readonly PermissionsManagementService $permissions_management_service,
        private readonly SearchAPIService $search_api_service,
        private readonly SearchKeyService $search_key_service,
        private readonly SearchRedirectService $search_redirect_service,
        private readonly SearchSidebarService $search_sidebar_service,
        private readonly ODRTabHelperService $tab_helper_service,
        private readonly ThemeInfoService $theme_info_service,
        private readonly TrackedPathService $tracked_path_service
    ) {
    }

    /**
     * TODO
     *
     * @param String $search_slug Which datatype to load a search page for.
     * @param String $search_string An optional string to immediately enter into the general search field and search with.
     * @param Request $request
     * @return Response|RedirectResponse
     */
    public function homeAction($search_slug, $search_string, Request $request)
    {
        $html = '';
        $is_wordpress_integrated = $this->getParameter('odr_wordpress_integrated');

        try {
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var ODRTabHelperService $odr_tab_service */
            $odr_tab_service = $this->tab_helper_service;
            /** @var PermissionsManagementService $permissions_service */
            $permissions_service = $this->permissions_management_service;
            /** @var SearchKeyService $search_key_service */
            $search_key_service = $this->search_key_service;
            /** @var SearchSidebarService $search_sidebar_service */
            $search_sidebar_service = $this->search_sidebar_service;
            /** @var ThemeInfoService $theme_info_service */
            $theme_info_service = $this->theme_info_service;

            $cookies = $request->cookies;


            // ------------------------------
            // Grab user and their permissions if possible
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';   // <-- will return 'anon.' when nobody is logged in
            // If using Wordpress - check for Wordpress User and Log them in.
            if($this->getParameter('odr_wordpress_integrated')) {
                $odr_wordpress_user = getenv("WORDPRESS_USER");
                if($odr_wordpress_user) {
                    // print $odr_wordpress_user . ' ';
                    $user_manager = $this->container->get('fos_user.user_manager');
                    /** @var ODRUser $admin_user */
                    $admin_user = $user_manager->findUserBy(['email' => $odr_wordpress_user]);
                }
            }

            $user_permissions = $permissions_service->getUserPermissionsArray($admin_user);
            $datatype_permissions = $user_permissions['datatypes'];
            $datafield_permissions = $user_permissions['datafields'];

            // Store if logged in or not
            $logged_in = true;
            if ($admin_user === 'anon.')
                $logged_in = false;
            // ------------------------------

            // Locate the datatype referenced by the search slug, if possible...
            if ($search_slug == '') {
                if ( $cookies->has('prev_searched_datatype') ) {
                    $search_slug = $cookies->get('prev_searched_datatype');
                    return $this->redirectToRoute(
                        'odr_search',
                        [
                            'search_slug' => $search_slug
                        ]
                    );
                }
                else {
                    if ($logged_in) {
                        // Instead of displaying a "page not found", redirect to the datarecord list
                        $baseurl = $this->generateUrl('odr_admin_homepage');
                        $hash = $this->generateUrl('odr_list_types', [ 'section' => 'databases'] );

                        return $this->redirect( $baseurl.'#'.$hash );
                    }
                    else {
                        return $this->redirectToRoute('odr_admin_homepage');
                    }
                }
            }


            // ----------------------------------------
            // Now that a search slug is guaranteed to exist, locate the desired datatype

            /** @var DataType $target_datatype */
            $target_datatype = null;

            /** @var DataTypeMeta $meta_entry */
            $meta_entry = $em->getRepository('ODR\AdminBundle\Entity\DataTypeMeta')->findOneBy(
                [
                    'searchSlug' => $search_slug
                ]
            );
            if ( is_null($meta_entry) ) {
                // Couldn't find a datatypeMeta entry with that search slug, so check whether the
                //  search slug is actually a database uuid instead
                $target_datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType')->findOneBy(
                    [
                        'unique_id' => $search_slug
                    ]
                );

                if ( is_null($target_datatype) ) {
                    // $search_slug is neither a search slug nor a database uuid...give up
                    throw new ODRNotFoundException('Datatype');
                }
                else {
                    // Redirect so the page uses the search slug instead of the uuid
                    return $this->redirectToRoute(
                        'odr_search',
                        [
                            'search_slug' => $target_datatype->getSearchSlug()
                        ]
                    );
                }
            }
            else {
                // Found a matching datatypeMeta entry
                $target_datatype = $meta_entry->getDataType();
                if ( !is_null($target_datatype->getDeletedAt()) )
                    throw new ODRNotFoundException('Datatype');
            }

            // If this is a metadata datatype...
            if ( !is_null($target_datatype->getMetadataFor()) ) {
                // ...only want to run searches on "real" datatypes
                $target_datatype = $target_datatype->getMetadataFor();
                if ( !is_null($target_datatype->getDeletedAt()) )
                    throw new ODRNotFoundException('Datatype');

                // ...pretty sure redirecting to the "real" datatype is undesirable here
            }


            // ----------------------------------------
            // Check if user has permission to view datatype
            $target_datatype_id = $target_datatype->getId();
            if ( !$permissions_service->canViewDatatype($admin_user, $target_datatype) ) {
                if (!$logged_in) {
                    // Can't just throw a 401 error here...Symfony would redirect the user to the
                    //  list of datatypes, instead of back to this search page.

                    // So, need to clear existing session redirect paths...
                    /** @var TrackedPathService $tracked_path_service */
                    $tracked_path_service = $this->tracked_path_service;
                    $tracked_path_service->clearTargetPaths();

                    // ...then need to save the user's current URL into their session
                    $url = $request->getRequestUri();
                    $session = $request->getSession();
                    $session->set('_security.main.target_path', $url);

                    // ...so they can get redirected to the login page
                    return $this->redirectToRoute('fos_user_security_login');
                }
                else {
                    throw new ODRForbiddenException();
                }
            }


            // ----------------------------------------
            // If this datatype has a default search key...
            $default_search_key = $search_key_service->getDefaultSearchKeyForContext($target_datatype, StoredSearchKey::SEARCH_CONTEXT);
            $default_search_params = [];

            if ( $default_search_key !== '' ) {
                // ...then convert it into a parameter list so that the sidebar can start out with
                //  the relevant fields already filled in
                $default_search_params = $search_key_service->decodeSearchKey($default_search_key);

                // Don't need to worry if the search key refers to an invalid/deleted datafield...
                // ODR will simply ignore anything that doesn't belong to the datatype, or that
                //  the user isn't supposed to see
            }

            if ( $search_string !== '' ) {
                $immediate_search_field = $target_datatype->getImmediateSearchField();
                if ( is_null($immediate_search_field) ) {
                    // If no field is specified for this purpose, then splice the given value into
                    //  the 'general' search
                    $default_search_params['gen'] = $search_string;
                }
                else {
                    // ...otherwise, splice in the given value for that field.  This intentionally
                    //  overrides the field's value in the 'default search key', if it has one
                    $default_search_params[ $immediate_search_field->getId() ] = $search_string;
                }
            }

            // Need to build everything used by the sidebar...
            $sidebar_layout_id = $search_sidebar_service->getPreferredSidebarLayoutId($admin_user, $target_datatype->getId(), 'searching');
            $tmp = [];
            $sidebar_array = $search_sidebar_service->getSidebarDatatypeArray($admin_user, $target_datatype->getId(), $default_search_params, $tmp, 'searching', $sidebar_layout_id);
            $user_list = $search_sidebar_service->getSidebarUserList($admin_user, $sidebar_array);
            $inverse_dt_names = $search_sidebar_service->getSidebarInverseDatatypeNames($admin_user, $target_datatype->getId());


            // ----------------------------------------
            // Grab a random background image if one exists and the user is allowed to see it
            $background_image_id = null;
            // TODO - current search page doesn't have a good place to put a background image...


            // ----------------------------------------
            // Generate a random key to identify this tab
            $odr_tab_id = $odr_tab_service->createTabId();

            // TODO - modify search page to allow users to select from available themes
//            $available_themes = $theme_info_service->getAvailableThemes($admin_user, $target_datatype, 'search_results');
            $preferred_theme_id = $theme_info_service->getPreferredThemeId($admin_user, $target_datatype_id, 'search_results');
            $preferred_theme = $em->getRepository('ODR\AdminBundle\Entity\Theme')->find($preferred_theme_id);


            // ----------------------------------------
            // Render just the html for the base page and the search page...$this->render() apparently creates a full Response object
            $site_baseurl = $this->getParameter('site_baseurl');
            $wordpress_site_baseurl = $this->getParameter('wordpress_site_baseurl');

            $html = $this->renderView(
                '@ODROpenRepositorySearch/Default/index.html.twig',
                [
                    // required twig/javascript parameters
                    'user' => $admin_user,
                    'datatype_permissions' => $datatype_permissions,
                    'datafield_permissions' => $datafield_permissions,

                    'user_list' => $user_list,
                    'logged_in' => $logged_in,
                    'window_title' => $target_datatype->getShortName(),
                    'intent' => 'searching',
                    'sidebar_reload' => false,
                    'search_slug' => $search_slug,
                    'site_baseurl' => $site_baseurl,
                    'odr_tab_id' => $odr_tab_id,
                    'odr_wordpress_integrated' => $is_wordpress_integrated,
                    'wordpress_site_baseurl' => $wordpress_site_baseurl,

                    // required for background image
                    'background_image_id' => $background_image_id,

                    // datatype/datafields to search
                    'search_params' => $default_search_params,
                    'target_datatype' => $target_datatype,
                    'sidebar_array' => $sidebar_array,
                    'inverse_dt_names' => $inverse_dt_names,

                    // defaults if needed
                    'search_key' => $default_search_key,
                    'default_search_params' => $default_search_params,

                    // theme selection
//                    'available_themes' => $available_themes,
                    'preferred_theme' => $preferred_theme,
                ]
            );

            // print "WP Header: " . $request->wordpress_header; exit();
            $html = $request->wordpress_header . $html . $request->wordpress_footer;
            // $html = $request->wordpress_header . "<div style='min-height: 500px'></div>" . $request->wordpress_footer;

            // Clear the previously viewed datarecord since the user is probably pulling up a new list if he looks at this
            $session = $request->getSession();
            $session->set('scroll_target', '');
        }
        catch (\Exception $e) {
            if ( $is_wordpress_integrated ) {
                print $e; exit();
            }

            $source = 0xd75fa46d;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }

        $response = new Response($html);
        $response->headers->set('Content-Type', 'text/html');
        $response->headers->setCookie(\Symfony\Component\HttpFoundation\Cookie::create('prev_searched_datatype', $search_slug));
        return $response;
    }


    /**
     * The tiny 404 used to refuse a search url.
     *
     * No template, no assets: these urls cost almost nothing to refuse, and the X-Robots-Tag
     * works on clients that ignore the visible page.
     *
     * @return Response
     */
    private static function searchRefusedResponse()
    {
        $response = new Response(
            '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            .'<title>404 Not Found</title></head>'
            .'<body><h1>404 Not Found</h1>'
            .'<p>This page is not available. <a href="/">Return to the homepage</a>.</p>'
            .'</body></html>',
            404
        );
        $response->headers->set('Content-Type', 'text/html; charset=utf-8');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }


    /**
     * Renders the base page for searching purposes
     *
     * @param String $search_slug   Which datatype to load a search page for.
     * @param String $search_string An optional string to immediately enter into the general search field and search with.
     * @param Request $request
     *
     * @return Response
     */
    public function searchpageAction($search_slug, $search_string, Request $request)
    {
        $html = '';
        $is_wordpress_integrated = $this->getParameter('odr_wordpress_integrated');

        // ----------------------------------------
        // When a search string is given in the url (the route 'odr_search_immediate'), the page
        //  runs that search as soon as it loads...which means bots were triggering a search for
        //  every url they felt like guessing at.  This route is reserved for users that are
        //  logged in, and eventually for anonymous users who have proven they're human.
        // NOTE: search engine crawlers are NOT an exception here, verified or not.  No bot gets
        //  to spend a search on a url it guessed at, so these urls aren't indexable.
        //  CrawlerVerificationService still exists for anything else that needs to tell a real
        //  crawler from a bot...it just doesn't apply to this route.
        // NOTE: deliberately outside the try/catch below...that block prints the exception when
        //  this instance is integrated with wordpress, and a 404 page is wanted here instead
        if ( $search_string !== null && $search_string !== '' ) {
            // NOTE: on wordpress-integrated instances, WPAutoLoginSubscriber has already stuffed
            //  the wordpress user into the token storage by this point
            $current_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';   // <-- will return 'anon.' when nobody is logged in
            // The Apache gate (docs/server/bot-bans/apache/odr-gate.conf) already showed this
            //  visitor a reCAPTCHA before ODR started, or recognised them as an approved crawler or
            //  this server...challenging again would be a second reCAPTCHA for the same person.
            //  Apache sets this variable, not the visitor; after the internal re-dispatch to
            //  app.php it's called REDIRECT_odr_gate_via.
            // NOTE: a solved reCAPTCHA is 'passed', or 'passed_shared' on *.odr.io; a logged-in
            //  user's member pass is 'member' / 'member_shared'.  Any new value for a visitor the
            //  Apache gate has cleared goes here, and in the wordpress theme's odr_search_gate.php.
            $apache_gate = (string)$request->server->get('odr_gate_via', $request->server->get('REDIRECT_odr_gate_via', ''));
            $cleared_by_apache = in_array(
                $apache_gate,
                array('passed', 'passed_shared', 'member', 'member_shared', 'crawler', 'trusted'),
                true
            );

            if ( $current_user === 'anon.' && !$cleared_by_apache ) {
                /** @var RecaptchaService $recaptcha_service */
                $recaptcha_service = $this->container->get('odr.recaptcha_service');

                // NOTE: getClientIp() only believes a forwarding header when symfony is
                //  configured to trust the proxy, so this can't be spoofed by sending one
                $client_ip = $request->getClientIp();

                // Only the hosts named in background_services/.env get a chance to prove
                //  themselves...everything else (notably the wordpress-integrated sites, which
                //  have their own gate in the astra child theme) is refused as before
                if ( !$recaptcha_service->isEnabledForHost($request->getHost()) )
                    return self::searchRefusedResponse();

                // a verified search crawler, when that's switched on
                if ( $recaptcha_service->isAllowedCrawler($client_ip) ) {
                    // fall through to the search
                }
                else if ( $recaptcha_service->isBlocked($client_ip) ) {
                    // failed recently...refusing costs nothing, which is the point
                    return self::searchRefusedResponse();
                }
                else if ( $recaptcha_service->hasPassed($client_ip) ) {
                    // fall through to the search
                }
                else {
                    $passed = false;
                    $failed = false;

                    // NOTE: the route has no method requirement, so the challenge can post back
                    //  to the same url
                    if ( $request->request->has('odr_recaptcha') ) {
                        $token = (string)$request->request->get('g-recaptcha-response', '');
                        $verdict = $recaptcha_service->verify($token, $client_ip);

                        if ( $verdict === true ) {
                            $recaptcha_service->markPassed($client_ip);
                            $passed = true;
                        }
                        else if ( $verdict === null ) {
                            // couldn't reach google, or our own secret is wrong...don't punish
                            //  the visitor for our problem, just ask again
                            $failed = true;
                        }
                        else {
                            $recaptcha_service->blockClient($client_ip);
                            return self::searchRefusedResponse();
                        }
                    }

                    if ( !$passed ) {
                        $html = $this->renderView(
                            '@ODROpenRepositorySearch/Default/recaptcha_challenge.html.twig',
                            array(
                                'search_string' => $search_string,
                                'site_key' => $recaptcha_service->getSiteKey(),
                                'form_action' => $request->getRequestUri(),
                                'failed' => $failed,
                            )
                        );

                        $response = new Response($html, 200);
                        $response->headers->set('Content-Type', 'text/html; charset=utf-8');
                        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
                        $response->headers->set('Cache-Control', 'no-store, private');
                        return $response;
                    }
                }
            }
        }

        try {
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var ODRTabHelperService $odr_tab_service */
            $odr_tab_service = $this->tab_helper_service;
            /** @var PermissionsManagementService $permissions_service */
            $permissions_service = $this->permissions_management_service;
            /** @var SearchKeyService $search_key_service */
            $search_key_service = $this->search_key_service;
            /** @var SearchSidebarService $search_sidebar_service */
            $search_sidebar_service = $this->search_sidebar_service;
            /** @var ThemeInfoService $theme_info_service */
            $theme_info_service = $this->theme_info_service;

            $cookies = $request->cookies;


            // ------------------------------
            // Grab user and their permissions if possible
            /** @var ODRUser $admin_user */
            $admin_user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';   // <-- will return 'anon.' when nobody is logged in

            $user_permissions = $permissions_service->getUserPermissionsArray($admin_user);
            $datatype_permissions = $user_permissions['datatypes'];
            $datafield_permissions = $user_permissions['datafields'];

            // Store if logged in or not
            $logged_in = true;
            if ($admin_user === 'anon.')
                $logged_in = false;
            // ------------------------------

            // Locate the datatype referenced by the search slug, if possible...
            if ($search_slug == '') {
                if ( $cookies->has('prev_searched_datatype') ) {
                    $search_slug = $cookies->get('prev_searched_datatype');
                    return $this->redirectToRoute(
                        'odr_search',
                        [
                            'search_slug' => $search_slug
                        ]
                    );
                }
                else {
                    if ($logged_in) {
                        // Instead of displaying a "page not found", redirect to the datarecord list
                        $baseurl = $this->generateUrl('odr_admin_homepage');
                        $hash = $this->generateUrl('odr_list_types', [ 'section' => 'databases'] );

                        return $this->redirect( $baseurl.'#'.$hash );
                    }
                    else {
                        return $this->redirectToRoute('odr_admin_homepage');
                    }
                }
            }


            // ----------------------------------------
            // Now that a search slug is guaranteed to exist, locate the desired datatype

            /** @var DataType $target_datatype */
            $target_datatype = null;

            /** @var DataTypeMeta $meta_entry */
            $meta_entry = $em->getRepository('ODR\AdminBundle\Entity\DataTypeMeta')->findOneBy(
                [
                    'searchSlug' => $search_slug
                ]
            );
            if ( is_null($meta_entry) ) {
                // Couldn't find a datatypeMeta entry with that search slug, so check whether the
                //  search slug is actually a database uuid instead
                $target_datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType')->findOneBy(
                    [
                        'unique_id' => $search_slug
                    ]
                );

                if ( is_null($target_datatype) ) {
                    // $search_slug is neither a search slug nor a database uuid...give up
                    throw new ODRNotFoundException('Datatype');
                }
                else {
                    // Redirect so the page uses the search slug instead of the uuid
                    return $this->redirectToRoute(
                        'odr_search',
                        [
                            'search_slug' => $target_datatype->getSearchSlug()
                        ]
                    );
                }
            }
            else {
                // Found a matching datatypeMeta entry
                $target_datatype = $meta_entry->getDataType();
                if ( !is_null($target_datatype->getDeletedAt()) )
                    throw new ODRNotFoundException('Datatype');
            }

            // If this is a metadata datatype...
            if ( !is_null($target_datatype->getMetadataFor()) ) {
                // ...only want to run searches on "real" datatypes
                $target_datatype = $target_datatype->getMetadataFor();
                if ( !is_null($target_datatype->getDeletedAt()) )
                    throw new ODRNotFoundException('Datatype');

                // ...pretty sure redirecting to the "real" datatype is undesirable here
            }


            // ----------------------------------------
            // Check if user has permission to view datatype
            $target_datatype_id = $target_datatype->getId();
            if ( !$permissions_service->canViewDatatype($admin_user, $target_datatype) ) {
                if (!$logged_in) {
                    // Can't just throw a 401 error here...Symfony would redirect the user to the
                    //  list of datatypes, instead of back to this search page.

                    // So, need to clear existing session redirect paths...
                    /** @var TrackedPathService $tracked_path_service */
                    $tracked_path_service = $this->tracked_path_service;
                    $tracked_path_service->clearTargetPaths();

                    // ...then need to save the user's current URL into their session
                    $url = $request->getRequestUri();
                    $session = $request->getSession();
                    $session->set('_security.main.target_path', $url);

                    // ...so they can get redirected to the login page
                    return $this->redirectToRoute('fos_user_security_login');
                }
                else {
                    throw new ODRForbiddenException();
                }
            }


            // ----------------------------------------
            // If this datatype has a default search key...
            $default_search_key = $search_key_service->getDefaultSearchKeyForContext($target_datatype, StoredSearchKey::SEARCH_CONTEXT);
            $default_search_params = [];

            if ( $default_search_key !== '' ) {
                // ...then convert it into a parameter list so that the sidebar can start out with
                //  the relevant fields already filled in
                $default_search_params = $search_key_service->decodeSearchKey($default_search_key);

                // Don't need to worry if the search key refers to an invalid/deleted datafield...
                // ODR will simply ignore anything that doesn't belong to the datatype, or that
                //  the user isn't supposed to see
            }

            if ( $search_string !== '' ) {
                $immediate_search_field = $target_datatype->getImmediateSearchField();
                if ( is_null($immediate_search_field) ) {
                    // If no field is specified for this purpose, then splice the given value into
                    //  the 'general' search
                    $default_search_params['gen'] = $search_string;
                }
                else {
                    // ...otherwise, splice in the given value for that field.  This intentionally
                    //  overrides the field's value in the 'default search key', if it has one
                    $default_search_params[ $immediate_search_field->getId() ] = $search_string;
                }
            }


            // Need to build everything used by the sidebar...
            $sidebar_layout_id = $search_sidebar_service->getPreferredSidebarLayoutId($admin_user, $target_datatype->getId(), 'searching');
            $tmp = [];
            $sidebar_array = $search_sidebar_service->getSidebarDatatypeArray($admin_user, $target_datatype->getId(), $default_search_params, $tmp, 'searching', $sidebar_layout_id);
            $user_list = $search_sidebar_service->getSidebarUserList($admin_user, $sidebar_array);
            $inverse_dt_names = $search_sidebar_service->getSidebarInverseDatatypeNames($admin_user, $target_datatype->getId());


            // ----------------------------------------
            // Grab a random background image if one exists and the user is allowed to see it
            $background_image_id = null;
            // TODO - current search page doesn't have a good place to put a background image...


            // ----------------------------------------
            // Generate a random key to identify this tab
            $odr_tab_id = $odr_tab_service->createTabId();

            // TODO - modify search page to allow users to select from available themes
//            $available_themes = $theme_info_service->getAvailableThemes($admin_user, $target_datatype, 'search_results');
            $preferred_theme_id = $theme_info_service->getPreferredThemeId($admin_user, $target_datatype_id, 'search_results');
            $preferred_theme = $em->getRepository('ODR\AdminBundle\Entity\Theme')->find($preferred_theme_id);


            // ----------------------------------------
            // Render just the html for the base page and the search page...$this->render() apparently creates a full Response object
            // Wordpress Integrated - use full & body
            $site_baseurl = $this->getParameter('site_baseurl');
            $wordpress_site_baseurl = $this->getParameter('wordpress_site_baseurl');
            // print "WP Header: " . $request->wordpress_header; exit();

            if ( $is_wordpress_integrated ) {
                // WPNonce Should exist
                $logout_url = wp_logout_url();

                $html = $this->renderView(
                    '@ODROpenRepositorySearch/Default/home.html.twig',
                    [
                        // required twig/javascript parameters
                        'user' => $admin_user,
                        'datatype_permissions' => $datatype_permissions,
                        'datafield_permissions' => $datafield_permissions,
                        'odr_wordpress_integrated' => $is_wordpress_integrated,
                        'wordpress_site_baseurl' => $wordpress_site_baseurl,
                        'logout_url' => $logout_url,

                        'user_list' => $user_list,
                        'logged_in' => $logged_in,
                        'window_title' => $target_datatype->getShortName(),
                        'intent' => 'searching',
                        'sidebar_reload' => false,
                        'search_slug' => $search_slug,
                        'site_baseurl' => $site_baseurl,
                        'odr_tab_id' => $odr_tab_id,

                        // required for background image
                        'background_image_id' => $background_image_id,

                        // datatype/datafields to search
                        'search_params' => $default_search_params,
                        'target_datatype' => $target_datatype,
                        'sidebar_array' => $sidebar_array,
                        'inverse_dt_names' => $inverse_dt_names,

                        // defaults if needed
                        'search_key' => $default_search_key,
                        'default_search_params' => $default_search_params,

                        // theme selection
//                        'available_themes' => $available_themes,
                        'preferred_theme' => $preferred_theme,
                    ]
                );
                // Prepend/append the wordpress header and footer
                $html = $request->wordpress_header . $html . $request->wordpress_footer;
            }
            else {
                $html = $this->renderView(
                    '@ODROpenRepositorySearch/Default/index.html.twig',
                    [
                        // required twig/javascript parameters
                        'user' => $admin_user,
                        'datatype_permissions' => $datatype_permissions,
                        'datafield_permissions' => $datafield_permissions,

                        'user_list' => $user_list,
                        'logged_in' => $logged_in,
                        'window_title' => $target_datatype->getShortName(),
                        'intent' => 'searching',
                        'sidebar_reload' => false,
                        'search_slug' => $search_slug,
                        'site_baseurl' => $site_baseurl,
                        'odr_tab_id' => $odr_tab_id,
                        'odr_wordpress_integrated' => $is_wordpress_integrated,
                        'wordpress_site_baseurl' => $wordpress_site_baseurl,

                        // required for background image
                        'background_image_id' => $background_image_id,

                        // datatype/datafields to search
                        'search_params' => $default_search_params,
                        'target_datatype' => $target_datatype,
                        'sidebar_array' => $sidebar_array,
                        'inverse_dt_names' => $inverse_dt_names,

                        // defaults if needed
                        'search_key' => $default_search_key,
                        'default_search_params' => $default_search_params,

                        // theme selection
//                    'available_themes' => $available_themes,
                        'preferred_theme' => $preferred_theme,
                    ]
                );
            }


            // Clear the previously viewed datarecord since the user is probably pulling up a new list if he looks at this
            $session = $request->getSession();
            $session->set('scroll_target', '');
        }
        catch (\Exception $e) {
            if ( $is_wordpress_integrated ) {
                print $e; exit();
            }

            $source = 0xd75fa46d;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }

        $response = new Response($html);
        $response->headers->set('Content-Type', 'text/html');
        $response->headers->setCookie(\Symfony\Component\HttpFoundation\Cookie::create('prev_searched_datatype', $search_slug));
        return $response;
    }


    /**
     * Fixes searches to follow the new URL system and redirects the user.
     *
     * @param $search_key
     * @param Request $request
     *
     * @return Response
     */
    public function legacy_searchAction($search_key, Request $request)
    {
        // Convert legacy render to new render and run
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            /** @var SearchKeyService $search_key_service */
            $search_key_service = $this->search_key_service;
            /** @var SearchRedirectService $search_redirect_service */
            $search_redirect_service = $this->search_redirect_service;

            // Need to reformat to create proper search key and forward internally to view controller

            $search_param_elements = preg_split("/\|/",(string) $search_key);
            $search_params = [];
            foreach($search_param_elements as $search_param_element) {
                $search_param_data = preg_split("/\=/",$search_param_element);
                $search_params[$search_param_data[0]] = $search_param_data[1];
            }
            $new_search_key = $search_key_service->encodeSearchKey($search_params);

            $user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';   // <-- will return 'anon.' when nobody is logged in

            // use whatever default theme this datatype has
            $search_theme_id = 0;

            return $search_redirect_service->redirectToFilteredSearchResult($user, $new_search_key, $search_theme_id);
        }
        catch (\Exception $e) {
            $source = 0x11286399;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }
    }


    /**
     * This function converts a POST of search parameters...either from the sidebar or JSON...into
     * an ODR search key, and returns it so the caller can trigger a search results page render.
     *
     * Usually the search key is just a base64 encoded version of the JSON version of the parameters
     * ...but if that ends up being longer than the length configured in parameters.yml, then ODR
     * will instead return a JSON array with a single UUID in it...this UUID will point to a redis
     * cache entry that holds the full search key.
     *
     * @param Request $request
     *
     * @return Response
     */
    public function searchAction(Request $request)
    {
//        $return = array();
//        $return['r'] = 0;
//        $return['t'] = '';
//        $return['d'] = '';

        try {
            // ----------------------------------------
            // Going to use the data in the POST request to build a new search key
            $search_params = $request->request->all();
            if ( !isset($search_params['dt_id']) && count($search_params) === 1 ) {
                // JSON requests appear to get submitted as a key/value pair, but the json string
                //  is the key and the value is empty

                // Instead of messing with the POST, attempt to decode the request's content
                $content = $request->getContent();
                $search_params = json_decode($content, true);
            }

            if ( !isset($search_params['dt_id']) )
                throw new ODRBadRequestException();

            $search_theme_id = 0;
            if ( isset($search_params['search_theme_id']) ) {
                $search_theme_id = intval($search_params['search_theme_id']);
                unset( $search_params['search_theme_id'] );
            }

            $intent = 'searching';
            if ( isset($search_params['intent']) ) {
                $intent = $search_params['intent'];
                unset( $search_params['intent'] );

                if ( $intent !== 'searching' && $intent !== 'linking' )
                    throw new ODRBadRequestException();
            }

            // This parameter shows up when an "inline search" is made from edit_ajax.html.twig
            // It doesn't do anything here anymore, but keeping this around just in case...
            if ( isset($search_params['ajax_request']) )
                unset( $search_params['ajax_request'] );


            // ----------------------------------------
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var PermissionsManagementService $permissions_service */
            $permissions_service = $this->permissions_management_service;
//            /** @var SearchAPIService $search_api_service */
//            $search_api_service = $this->search_api_service;
            /** @var SearchKeyService $search_key_service */
            $search_key_service = $this->search_key_service;

            /** @var Router $router */
            $router = $this->container->get('router');


            /** @var DataType $datatype */
            $dt_id = $search_params['dt_id'];
            $datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType')->find($dt_id);
            if ( is_null($datatype) )
                throw new ODRNotFoundException('Datatype');

            $user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';   // <-- will return 'anon.' when nobody is logged in
            if ( !$permissions_service->canViewDatatype($user, $datatype) )
                throw new ODRForbiddenException();


            // ----------------------------------------
            // NOTE: DisplaytemplateController::converttostoredsearchkeyAction() also parses a form
            //  to generate a search key, and thus is vaguely similar
            // However, that location intentionally ignores any existing "default parameters"
            $default_search_key = '';
            if ( $intent === 'searching' )
                $default_search_key = $search_key_service->getDefaultSearchKeyForContext($datatype, StoredSearchKey::SEARCH_CONTEXT);
            else if ( $intent === 'linking' )
                $default_search_key = $search_key_service->getDefaultSearchKeyForContext($datatype, StoredSearchKey::LINK_CONTEXT);

            $default_search_params = [];
            if ($default_search_key !== '')
                $default_search_params = $search_key_service->decodeSearchKey($default_search_key);

            // Convert the POST request into a search key and validate it
            $is_wordpress_integrated = $this->getParameter('odr_wordpress_integrated');
            $search_key = $search_key_service->convertPOSTtoSearchKey($search_params, $is_wordpress_integrated, $default_search_params);
            $search_key_service->validateSearchKey($search_key);

            // Don't need to filter out the stuff that the user isn't allowed to see...everywhere
            //  that actually uses the search key has to do it anyways
//            $user_permissions = $permissions_service->getUserPermissionsArray($user);
//            $filtered_search_key = $search_api_service->filterSearchKeyForUser($datatype, $search_key, $user_permissions);

            // If the coverted POST request generates a search key that is considered to be too long...
            if ( strlen($search_key) > intval($this->getParameter('search_key_char_limit')) ) {
                // ...then shunt the generated key behind a different uuid
                $search_key = $search_key_service->handleOversizedSearchKey($search_key);
            }

            // Need at least these two properties to create the 'odr_search_render' route
            $props = [
                'search_theme_id' => $search_theme_id,    // semi-intentionally not validating this...
                'search_key' => $search_key,
            ];
            if ($intent !== 'searching')
                $props['intent'] = $intent;

            // Don't want ABSOLUTE_URL, because the generated route won't work in a browser
            $hash = $router->generate(
                'odr_search_render',
                $props,
//                UrlGeneratorInterface::ABSOLUTE_URL
            );

            $new_url = '';
            if ( $intent === 'searching' ) {
                // For a search results page, "manually" create the baseurl...
                $baseurl = 'https:'.$this->getParameter('site_baseurl');
                if ($is_wordpress_integrated)
                    $baseurl = 'https:'.$this->getParameter('wordpress_site_baseurl');
                if ( $this->getParameter('kernel.environment') === 'dev' )
                    $baseurl .= '/app_dev.php';
                $baseurl .= '/'.$datatype->getSearchSlug();

                // ...and splice the two parts together to create a full url
                $new_url = $baseurl.'#'.$hash;
            }
            else {
                // Linking results pages can't replace the entire page, so only return the hash
                $new_url = $hash;
            }

            // NOTE: can't use a RedirectResponse or "manually" create a 303, because the result
            //  won't work in a browser
            $response = new Response( json_encode(['url' => $new_url]) );
            $response->headers->set('Content-Type', 'application/json');
            return $response;
        }
        catch (\Exception $e) {
            $source = 0xd809c18a;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }

//        $response = new Response(json_encode($return));
//        $response->headers->set('Content-Type', 'application/json');
//        return $response;
    }


    /**
     * Fixes searches to follow the new URL system and redirects the user.
     *
     * @param $search_key
     * @param $offset
     * @param string $source
     * @param Request $request
     *
     * @return Response
     */
    public function legacy_renderAction($search_key, $offset, $source = "searching", ?Request $request = null)
    {
        // Convert legacy render to new render and run
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            /** @var SearchKeyService $search_key_service */
            $search_key_service = $this->search_key_service;
            // Need to reformat to create proper search key and forward internally to view controller

            $search_param_elements = preg_split("/\|/",(string) $search_key);
            $search_params = [];
            foreach($search_param_elements as $search_param_element) {
                $search_param_data = preg_split("/\=/",$search_param_element);
                $search_params[$search_param_data[0]] = $search_param_data[1];
            }
            $new_search_key = $search_key_service->encodeSearchKey($search_params);

            // Generate new style search key from passed search key
            return $this->redirectToRoute(
                "odr_search_render",
                [
                    'search_key' => $new_search_key,
                    'search_theme_id' => 0,    // Use whatever default search_theme the datatype has
                    'offset' => $offset,
                    'source' => $source
                ]
            );
        }
        catch (\Exception $e) {
            $source = 0xb1c117ba;
            if ($e instanceof ODRException)
                throw new ODRException($e->getMessage(), $e->getStatusCode(), $e->getSourceCode($source), $e);
            else
                throw new ODRException($e->getMessage(), 500, $source, $e);
        }
    }


    /**
     * Renders a Short/Textresults list of all datarecords that match the given search key
     *
     * @param integer $search_theme_id If non-zero, which theme to use to render this list
     * @param string $search_key The terms the user is searching on
     * @param integer $offset Which page of the search results to render
     * @param string $intent "searching" if searching from frontpage, or "linking" if searching for datarecords to link
     * @param Request $request
     *
     * @return Response
     */
    public function renderAction($search_theme_id, $search_key, $offset, $intent, Request $request)
    {
        $start = microtime(true);
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            // Grab default objects
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var ODRTabHelperService $odr_tab_service */
            $odr_tab_service = $this->tab_helper_service;
            /** @var PaginationHelperService $pagination_helper_service */
            $pagination_helper_service = $this->pagination_helper_service;
            /** @var PermissionsManagementService $permissions_service */
            $permissions_service = $this->permissions_management_service;
            /** @var SearchKeyService $search_key_service */
            $search_key_service = $this->search_key_service;
            /** @var SearchRedirectService $search_redirect_service */
            $search_redirect_service = $this->search_redirect_service;
            /** @var ThemeInfoService $theme_info_service */
            $theme_info_service = $this->theme_info_service;
            /** @var LoggerInterface $logger */
            $logger = $this->container->get('logger');


            /** @var ODRCustomController $odrcc */
            $odrcc = $this->container->get('odr_custom_controller');
            $odrcc->setContainer($this->container);


            // ----------------------------------------
            // Check whether the search key is valid first...
            $search_params = $search_key_service->validateSearchKey($search_key);
            // Grab the datatype id from the cached search result
            if ( !isset($search_params['dt_id']) )
                throw new \Exception('Invalid search string');

            $datatype_id = $search_params['dt_id'];
            if ( $datatype_id == '' || !is_numeric($datatype_id) )
                throw new \Exception('Invalid search string');
            $datatype_id = intval($datatype_id);


            /** @var DataType $datatype */
            $datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType')->find($datatype_id);
            if ($datatype == null)
                throw new ODRNotFoundException('Datatype');


            /** @var ODRUser $user */
            $user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';
            $user_permissions = $permissions_service->getUserPermissionsArray($user);
            if ( !$permissions_service->canViewDatatype($user, $datatype) )
                throw new ODRForbiddenException();


            // ----------------------------------------
            // TODO - better error handling, likely need more options as well...going to need a way to get which theme the user wants to use too
            // Grab the desired theme to use for rendering search results
            $theme_type = null;

            // If a theme isn't specified and the user wants a search results page...
            $search_theme_id = intval($search_theme_id);
            if ($search_theme_id == 0) {
                // ...attempt to get the user's preferred theme for this datatype
                $search_theme_id = $theme_info_service->getPreferredThemeId($user, $datatype->getId(), 'search_results');

                // Don't immediately redirect to force the URL to have the preferred theme id
//                if ($intent === 'searching')
//                    return $search_redirect_service->redirectToSearchResult($search_key, $search_theme_id);

                // NOTE: the URL will still "end up with" the preferred theme id when they navigate
                //  away from this specific page
            }

            // Ensure the theme exists before attempting to use it
            /** @var Theme $theme */
            $theme = $em->getRepository('ODR\AdminBundle\Entity\Theme')->find($search_theme_id);
            if ($theme == null)
                throw new ODRNotFoundException('Theme');

            if ($theme->getDataType()->getId() !== $datatype->getId())
                throw new ODRBadRequestException('The specified Theme does not belong to this Datatype');

            // NOTE - pretending that both of these aren't issues here...renderList() will take care of it
//            if (!$theme->isShared() && $theme->getCreatedBy()->getId() !== $user->getId())
//                throw new ODRForbiddenException('Theme is non-public');

            // Set the currently selected theme as the user's preferred theme for this session
//            $theme_info_service->setSessionTheme($datatype->getId(), $theme);


            // ----------------------------------------
            // Grab the tab's id, if it exists
            $params = $request->query->all();
            $odr_tab_id = '';
            if ( isset($params['odr_tab_id']) )
                $odr_tab_id = $params['odr_tab_id'];
            else
                $odr_tab_id = $odr_tab_service->createTabId();

            // This could be a search key from a 3rd-party source...as such, it needs to be merged
            //  with whatever the datatype has stored for default search parameters
            $merged_search_key = '';
            if ($intent === 'searching')
                $merged_search_key = $pagination_helper_service->mergeWithDefaultSearchKey($search_key, $datatype, StoredSearchKey::SEARCH_CONTEXT);
            else
                $merged_search_key = $pagination_helper_service->mergeWithDefaultSearchKey($search_key, $datatype, StoredSearchKey::LINK_CONTEXT);

            // Update the tab's search key, sort criteria, and datarecord list for pagination purposes
            $grandparent_datarecord_list = $pagination_helper_service->updateTabSearchCriteria($odr_tab_id, $datatype, $theme, $user_permissions, $merged_search_key, true);

            // Bypass search results list entirely if only one datarecord...
            if ( count($grandparent_datarecord_list) == 1 && $intent === 'searching') {
                $datarecord_id = $grandparent_datarecord_list[0];
                // ...but also send the search_theme_id and the search key so the search sidebar
                //  doesn't disappear on users
//                return $search_redirect_service->redirectToSingleDatarecord($datarecord_id, $search_theme_id, $merged_search_key);

                // ...actually, don't want to trigger a secondary redirect.  Apparently this particular
                //  controller action actually does what's desired here, unlike everywhere else in ODR...
                //  (ported from develop 8fd3d7d7; forward target converted to SF7 FQCN notation)
                return $this->forward(
                    'ODR\AdminBundle\Controller\DisplayController::viewAction',
                    array(
                        'datarecord_id' => $datarecord_id,
                        'search_theme_id' => 0,
                        'search_key' => $merged_search_key,
                        'offset' => 0
                    )
                );
            }


            // ----------------------------------------
            // Render and return the page
            $path_str = $this->generateUrl(
                'odr_search_render',
                [
                    'search_theme_id' => $search_theme_id,
                    'search_key' => $search_key,
                ]
            );

            // print  count($datarecords) . " -- ";
            // print microtime(true) - $start; exit();

            $html = $odrcc->renderList(
                $grandparent_datarecord_list,
                $datatype,
                $theme,
                $user,
                $path_str,
                $intent,
                $merged_search_key,
                $offset,
                $odr_tab_id,
                $request
            );
            $return['d'] = [
                'html' => $html,
                'search_key' => $merged_search_key,
            ];
        }
        catch (\Exception $e) {
            $source = 0x66d3804b;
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
     * Redirects to the default search results page for the given datatype
     *
     * @param integer $datatype_id
     * @param Request $request
     *
     * @return Response
     */
    public function defaultrenderAction($datatype_id, Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        try {
            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var SearchKeyService $search_key_service */
            $search_key_service = $this->search_key_service;

            /** @var DataType $datatype */
            $datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType')->find($datatype_id);
            if ($datatype == null)
                throw new ODRNotFoundException('Datatype');


            // TODO - change to use search_redirect_service?
            // Encode the default search key for this datatype, and generate a route for it
            $search_key = $search_key_service->encodeSearchKey(['dt_id' => $datatype_id]);
            $url = $this->generateUrl(
                'odr_search_render',
                [
                    'search_theme_id' => 0,     // use whatever default theme this datatype has
                    'search_key' => $search_key
                ]
            );

            // Return the URL to redirect to
            $return['d'] = ['search_slug' => $datatype->getSearchSlug(), 'url' => $url];
        }
        catch (\Exception $e) {
            $source = 0xc49e75eb;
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
     * Handles an "inline" linking request...takes search values from fields on the page, and then
     * returns an array so that a jQuery autocomplete plugin can render an abbreviated view of the
     * datarecords that matched the search.
     *
     * @param Request $request
     *
     * @return Response
     */
    public function inlinelinksearchAction(Request $request)
    {
        $return = [];
        $return['r'] = 0;
        $return['t'] = '';
        $return['d'] = '';

        // The max number of results this function should return
        $max_results = 10;

        try {
            $post = $request->request->all();
//print_r($post);  exit();

            if ( !isset($post['dt_id']) || !is_numeric($post['dt_id']) ) {
                throw new ODRBadRequestException();
            }

            $datatype_id = intval($post['dt_id']);

            /** @var \Doctrine\ORM\EntityManager $em */
            $em = $this->container->get('doctrine')->getManager();

            /** @var DatarecordInfoService $datarecord_info_service */
            $datarecord_info_service = $this->datarecord_info_service;
            /** @var DatabaseInfoService $database_info_service */
            $database_info_service = $this->database_info_service;
            /** @var PermissionsManagementService $permissions_service */
            $permissions_service = $this->permissions_management_service;
            /** @var SearchAPIService $search_api_service */
            $search_api_service = $this->search_api_service;
            /** @var SearchKeyService $search_key_service */
            $search_key_service = $this->search_key_service;


            /** @var DataType $datatype */
            $datatype = $em->getRepository('ODR\AdminBundle\Entity\DataType')->find($datatype_id);
            if ($datatype == null)
                throw new ODRNotFoundException('Datatype');

            // Find the first/single datafield in the post
            $search_params = ['dt_id' => $datatype_id];
            foreach ($post as $key => $value) {
                if ( $key === 'dt_id' || $key === 'ajax_request' )
                    continue;

                if ( !is_numeric($key) )
                    throw new ODRBadRequestException();

                // TODO - modify so the search can handle radio options and tags?
                $search_params[ intval($key) ] = trim((string) $value);
            }

            // Need to unescape these values if they're coming from a wordpress install...
            $is_wordpress_integrated = $this->getParameter('odr_wordpress_integrated');
            if ( $is_wordpress_integrated ) {
                foreach ($search_params as $key => $value)
                    $search_params[$key] = stripslashes((string) $value);
            }

            // Verify the posted search request
            $search_key = $search_key_service->encodeSearchKey($search_params);
            $search_key_service->validateSearchKey($search_key);


            // ----------------------------------------
            /** @var ODRUser $user */
            $user = $this->container->get('security.token_storage')->getToken()?->getUser() ?? 'anon.';
            $user_permissions = $permissions_service->getUserPermissionsArray($user);

            if ( !$permissions_service->canViewDatatype($user, $datatype) )
                throw new ODRForbiddenException();

            $can_view_datarecords = $permissions_service->canViewNonPublicDatarecords($user, $datatype);
            $can_add_datarecord = $permissions_service->canAddDatarecord($user, $datatype);
            // ----------------------------------------


            // Run a search on the given parameters
            $grandparent_datarecord_list = $search_api_service->performSearch(
                $datatype,
                $search_key,
                $user_permissions,
                false,   // only return top-level records
                array(), // do not sort the results
                array(),
                false,   // do not search as super admin
                true     // ...all just to ignore the searchable status of datafields
            );

            // Load the cached versions of the first couple datarecords matching the search
            $dr_array = [];
            $output = [];
            foreach ($grandparent_datarecord_list as $num => $dr_id) {
                $dr = $datarecord_info_service->getDatarecordArray($dr_id, false);

                // Only store the cached datarecord if the user can view it
                $public_date = $dr[$dr_id]['dataRecordMeta']['publicDate'];
                if ( $can_view_datarecords || $public_date->format('Y-m-d H:i:s') !== '2200-01-01 00:00:00' ) {
                    $dr_array[$dr_id] = $dr[$dr_id];

                    // Also initialize an output container for each datarecord
                    $output[$dr_id] = [];
                }

                // Continue loading datarecord entries until the limit is reached
                if ( count($dr_array) >= $max_results)
                    break;
            }

            // Filter out all datafields from the datarecord arrays that the user isn't allowed to see
            // Need to have the actual cached datatype array, otherwise it won't work properly
            $dt_array = $database_info_service->getDatatypeArray($datatype_id, false);
            $permissions_service->filterByGroupPermissions($dt_array, $dr_array, $user_permissions);


            // ----------------------------------------
            // Only interested in these typeclasses...
            $typeclasses = [
                'IntegerValue' => 1,
                'DecimalValue' => 1,
                'ShortVarchar' => 1,
                'MediumVarchar' => 1,
                'LongVarchar' => 1,
                'LongText' => 1,
            ];

            // datarecordFields use the same typeclass name, but the first character is lowercase
            foreach ($typeclasses as $typeclass => $num)
                $typeclasses[$typeclass] = lcfirst($typeclass);


            // Need to display all fields of these typeclasses in the same order...
            foreach ($dt_array as $dt_id => $dt) {
                // ...so for each datafield in the datatype...
                foreach ($dt['dataFields'] as $df_id => $df) {
                    // ...if it's one of the correct typeclasses...
                    $field_typeclass = $df['dataFieldMeta']['fieldType']['typeClass'];
                    if ( isset($typeclasses[$field_typeclass]) ) {
                        // ...then locate the value for this field in each of the datarecords
                        $drf_typeclass = $typeclasses[$field_typeclass];

                        foreach ($dr_array as $dr_id => $dr) {
                            // Entries for each datafield aren't guaranteed to exist in the array...
                            if ( isset($dr['dataRecordFields'][$df_id]) ) {
                                $field_value = trim((string) $dr['dataRecordFields'][$df_id][$drf_typeclass][0]['value']);
                                if ($field_value !== '')
                                    $output[$dr_id][$df_id] = $field_value;
                            }
                        }
                    }
                }
            }


            // ----------------------------------------
            // TODO - convert $output into a string here so .autocomplete( "instance" )._renderItem
            // TODO -  in edit_ajax.html.twig doesn't have to?
            $final_output = [];
            foreach ($output as $dr_id => $data) {
                $final_output[$dr_id] = [
                    'record_id' => $dr_id,
                    'fields' => []
                ];

                foreach ($data as $df_id => $value) {
                    $final_output[$dr_id]['fields'][] = [
                        'field_id' => $df_id,
                        'field_value' => $value,
                    ];
                }
            }

            if ( $can_add_datarecord ) {
                // Always want the ability to make a new datarecord even if other records were found
                $dr_id = -1;
                $final_output[$dr_id] = [
                    'record_id' => $dr_id,
                    'fields' => [],
                ];
            }
            else if ( empty($output) ) {
                // If the user can't make new records, then they need a message when their search
                //  didn't match anything
                $dr_id = -2;
                $final_output[$dr_id] = [
                    'record_id' => $dr_id,
                    'fields' => [],
                ];
            }

            $return['d'] = $final_output;
        }
        catch (\Exception $e) {
            $source = 0x76b670c0;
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
