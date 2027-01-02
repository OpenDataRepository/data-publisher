<?php

/**
 * Open Data Repository Data Publisher
 * WordPress Authenticator
 *
 * Sites that run ODR inside WordPress (RRUFF) have no ODR login for their users: the theme's
 * page-odr.php puts the logged-in WordPress user's email in the WORDPRESS_USER environment
 * variable, and the ODR account with the same email is the person.  WPAutoLoginSubscriber used to
 * do this match at kernel.controller time, which is after the firewall has checked access_control,
 * so a protected page was already refused by then.
 *
 * This authenticator does the same match inside the "main" firewall, before access_control:
 *  - no password: WordPress has already vouched for the person (the same trust as before);
 *  - the token it creates carries the attribute "odr_wordpress", so a later request can tell a
 *    WordPress-derived login (which ends with the WordPress login) from an ODR form login (which
 *    doesn't);
 *  - when WordPress no longer names a user (logged out), a WordPress-derived token is dropped;
 *  - disabled accounts are refused by RefuseDisabledAccountsSubscriber (CheckPassportEvent).
 * Nothing here redirects or responds.  A failure drops a WordPress-derived token, or the token of
 * a disabled account, and the request goes on; an ODR form login of an enabled account is kept.
 *
 * supports() reads the token storage, which works because the "main" firewall isn't lazy: with
 * "lazy: true" the session token wouldn't be loaded yet at that point.
 */

namespace ODR\AdminBundle\Component\Security;

use ODR\OpenRepository\UserBundle\Entity\User as ODRUser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

class WordPressAuthenticator extends AbstractAuthenticator
{
    const TOKEN_ATTRIBUTE = 'odr_wordpress';

    /**
     * @param mixed $user_manager  fos_user.user_manager (ODRUserManager)
     */
    public function __construct(
        private readonly bool $wordpress_integrated,
        private readonly TokenStorageInterface $token_storage,
        private readonly object $user_manager
    ) {
    }


    /**
     * {@inheritDoc}
     */
    public function supports(Request $request): ?bool
    {
        if (!$this->wordpress_integrated)
            return false;
        // WordPress "admin actions" (creating/updating accounts) are handled by WPAutoLoginSubscriber
        if (getenv('WORDPRESS_ODR_ADMIN_ACTION') === 'true')
            return false;
        // No Authorization-header check here: API requests (JWTs) never reach the "main" firewall
        //  (^/api has its own), and WordPress's .htaccess adds an empty header to every request.

        $token = $this->token_storage->getToken();
        $email = trim((string) getenv('WORDPRESS_USER'));

        // A login of a now-disabled account ends here, however it was made; authenticate() or the
        //  disabled-account check then fails and onAuthenticationFailure() drops the token
        $current = $token?->getUser();
        if ($current instanceof ODRUser && !$current->isEnabled())
            return true;

        if ($email === '') {
            // Logged out of WordPress: only a WordPress-derived login has to end with it
            return $this->isWordPressToken($token);
        }

        // Already this user (and still allowed to be)?  Authenticating on every request would
        //  migrate the session id each time and break parallel AJAX calls
        $user = $token?->getUser();
        if ($user instanceof ODRUser && $user->isEnabled() && strcasecmp((string) $user->getEmail(), $email) === 0)
            return false;

        return true;
    }


    /**
     * {@inheritDoc}
     */
    public function authenticate(Request $request): Passport
    {
        $email = trim((string) getenv('WORDPRESS_USER'));
        if ($email === '')
            throw new CustomUserMessageAuthenticationException('The WordPress login has ended.');

        $user_manager = $this->user_manager;
        return new SelfValidatingPassport(
            new UserBadge($email, fn(string $e) => $user_manager->findUserByEmail($e))
        );
    }


    /**
     * {@inheritDoc}
     */
    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $user = $passport->getUser();
        $token = new PostAuthenticationToken($user, $firewallName, $user->getRoles());
        $token->setAttribute(self::TOKEN_ATTRIBUTE, true);

        return $token;
    }


    /**
     * {@inheritDoc}
     */
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;    // the request continues, as the user
    }


    /**
     * No ODR account, a disabled one, or WordPress logged out: the request goes on, and a
     * WordPress-derived login left in the session doesn't survive, nor does any login of a disabled
     * account.  A login of an enabled account made through ODR's own form is kept.
     *
     * {@inheritDoc}
     */
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        // Drop a WordPress-derived login, and any login of a now-disabled account (a form-login
        //  session of a disabled account would otherwise live on until its cookie expires)
        $token = $this->token_storage->getToken();
        $user = $token?->getUser();
        if ($this->isWordPressToken($token) || ($user instanceof ODRUser && !$user->isEnabled()))
            $this->token_storage->setToken(null);

        return null;
    }


    /**
     * @param TokenInterface|null $token
     */
    private function isWordPressToken(?TokenInterface $token): bool
    {
        return $token !== null && $token->hasAttribute(self::TOKEN_ATTRIBUTE);
    }
}
