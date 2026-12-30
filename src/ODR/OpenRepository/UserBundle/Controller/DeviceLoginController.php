<?php

/**
 * Open Data Repository Data Publisher
 * Device Login Controller
 *
 * "Approve in the browser" logins for API clients such as AI agents (the OAuth device flow,
 * RFC 8628), and the AI agent guide.
 *
 *   POST /api/v5/token/device        the client asks for a login: gets a secret device_code, a
 *                                    short user_code and the link for the person
 *   GET  /ai-connect?code=XXXX-XXXX  the person, logged in to the site as usual, sees what is
 *                                    asking and clicks Allow or Deny (POST, CSRF-protected)
 *   POST /api/v5/token/device/poll   the client trades the device_code for a JWT and a refresh
 *                                    token once allowed, exactly what a password login returns
 *   GET  /api/v5/ai-guide            the guide (docs/ai-agent-api/README.md), and
 *   GET  /api/v5/ai-guide/odr.py     the script it describes; public, so an AI can read them
 *
 * The password never passes through the client.  /api/v5/token/... is already public and is let
 * through the Apache gate like the rest of the API; the guide's paths have their own
 * PUBLIC_ACCESS rule in security.yml.
 */

namespace ODR\OpenRepository\UserBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Authentication\AuthenticationSuccessHandler;
use ODR\OpenRepository\UserBundle\Entity\ApiDeviceLogin;
use ODR\OpenRepository\UserBundle\Entity\User;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

class DeviceLoginController
{
    const LIFETIME = 600;               // seconds a login request stays open
    const INTERVAL = 5;                 // seconds the client waits between polls
    const MAX_OPEN = 500;               // open requests across the site before new ones are refused
    const MAX_FAILURES = 10;            // wrong codes one browser session may enter
    const CODE_LETTERS = 'BCDFGHJKLMNPQRSTVWXZ';   // no vowels, so no words; no look-alikes
    const CSRF_ID = 'odr_ai_connect';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Environment $twig,
        private readonly RouterInterface $router,
        private readonly TokenStorageInterface $token_storage,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly AuthenticationSuccessHandler $success_handler,
        private readonly ParameterBagInterface $params,
        private readonly string $project_dir
    ) {
    }


    // ---------------------------------------------------------------- API: start and poll

    public function startAction(Request $request): JsonResponse
    {
        $body = json_decode((string) $request->getContent(), true);
        $client_name = is_array($body) && isset($body['client_name']) ? $this->cleanClientName($body['client_name']) : null;

        // Old requests go; too many open ones means something is flooding this
        $now = new \DateTimeImmutable();
        $this->em->createQuery('DELETE FROM ' . ApiDeviceLogin::class . ' d WHERE d.expires < :cutoff')
            ->setParameter('cutoff', $now->modify('-1 hour'))
            ->execute();
        $open = (int) $this->em->createQuery('SELECT COUNT(d.id) FROM ' . ApiDeviceLogin::class . ' d WHERE d.expires > :now')
            ->setParameter('now', $now)
            ->getSingleScalarResult();
        if ($open >= self::MAX_OPEN)
            return $this->error('temporarily_unavailable', 'Too many logins are in progress. Try again in a few minutes.', 503);

        $device_code = bin2hex(random_bytes(32));
        do {
            $user_code = $this->newUserCode();
        } while ($this->findOpenByUserCode($user_code) !== null);

        $login = new ApiDeviceLogin(hash('sha256', $device_code), $user_code, $client_name, self::LIFETIME);
        $this->em->persist($login);
        $this->em->flush();

        $verification_uri = $this->webUrl($request, 'odr_ai_connect');
        return new JsonResponse([
            'device_code' => $device_code,
            'user_code' => $user_code,
            'verification_uri' => $verification_uri,
            'verification_uri_complete' => $verification_uri . '?code=' . $user_code,
            'expires_in' => self::LIFETIME,
            'interval' => self::INTERVAL,
        ]);
    }

    public function pollAction(Request $request): Response
    {
        $body = json_decode((string) $request->getContent(), true);
        $device_code = is_array($body) && is_string($body['device_code'] ?? null) ? $body['device_code'] : '';
        if (!preg_match('/^[0-9a-f]{64}$/', $device_code))
            return $this->error('invalid_request', 'Send {"device_code": "..."} from POST /api/v5/token/device.');

        /** @var ApiDeviceLogin|null $login */
        $login = $this->em->getRepository(ApiDeviceLogin::class)->findOneBy(['deviceCodeHash' => hash('sha256', $device_code)]);
        if ($login === null)
            return $this->error('invalid_grant', 'Unknown or already used login. Start a new one.');

        if ($login->isExpired()) {
            $this->em->remove($login);
            $this->em->flush();
            return $this->error('expired_token', 'Nobody allowed this login in time. Start a new one.');
        }

        if ($login->getStatus() === ApiDeviceLogin::STATUS_DENIED) {
            $this->em->remove($login);
            $this->em->flush();
            return $this->error('access_denied', 'The person clicked Deny.');
        }

        if ($login->getStatus() === ApiDeviceLogin::STATUS_PENDING) {
            $now = new \DateTimeImmutable();
            $last = $login->getLastPoll();
            $login->setLastPoll($now);
            $this->em->flush();
            if ($last !== null && $now->getTimestamp() - $last->getTimestamp() < self::INTERVAL - 1)
                return $this->error('slow_down', 'Polling too fast: wait ' . self::INTERVAL . ' seconds between tries.');
            return $this->error('authorization_pending', 'Waiting for the person to click Allow.');
        }

        // Allowed: use it up first, so two polls at once can't both get tokens
        $used = $this->em->createQuery('DELETE FROM ' . ApiDeviceLogin::class . ' d WHERE d.id = :id AND d.status = :approved')
            ->setParameter('id', $login->getId())
            ->setParameter('approved', ApiDeviceLogin::STATUS_APPROVED)
            ->execute();
        if ($used !== 1)
            return $this->error('invalid_grant', 'Unknown or already used login. Start a new one.');

        /** @var User|null $user */
        $user = $this->em->find(User::class, $login->getUserId());
        if ($user === null || !$user->isEnabled())
            return $this->error('access_denied', 'This account has been disabled.');

        // The same response as a password login: the JWT, plus the refresh token that
        //  gesdinet/jwt-refresh-token-bundle attaches to every login success
        return $this->success_handler->handleAuthenticationSuccess($user);
    }


    // ---------------------------------------------------------------- the person's page

    public function approveAction(Request $request): Response
    {
        $user = $this->token_storage->getToken()?->getUser();
        if (!$user instanceof User) {
            $integrated = $this->isIntegrated();
            if ($integrated && getenv('WORDPRESS_USER')) {
                // Logged in to WordPress, but WPAutoLoginSubscriber found no usable ODR account
                return $this->render(['user' => null, 'code' => '', 'login' => null, 'result' => null,
                    'error' => 'You are logged in to ' . $request->getHost() . ', but your login has no active '
                        . 'database account behind it. Please ask the site\'s team to set one up, then ask your AI to try again.']);
            }

            // Log in first, then come back here: through WordPress's own login page on a
            //  WordPress site (WPAutoLoginSubscriber then logs the person in to ODR), otherwise
            //  through ODR's (UtilityController::redirectAction returns here)
            if ($integrated)
                return new RedirectResponse($request->getSchemeAndHttpHost() . '/wp-login.php?redirect_to=' . rawurlencode($request->getUri()));
            $session = $request->getSession();
            $session->remove('_security.url_fragment');
            $session->set('_security.main.target_path', $request->getUri());
            return new RedirectResponse($this->router->generate('fos_user_security_login'));
        }

        $session = $request->getSession();
        $failures = (int) $session->get('odr_ai_connect_failures', 0);
        $code = $this->normalizeUserCode((string) ($request->isMethod('POST') ? $request->request->get('code', '') : $request->query->get('code', '')));
        $vars = ['user' => $user, 'code' => $code, 'login' => null, 'result' => null, 'error' => null];

        if ($failures >= self::MAX_FAILURES) {
            $vars['error'] = 'Too many wrong codes. Close this page and ask your AI to start again.';
            return $this->render($vars);
        }

        $login = $code !== '' ? $this->findOpenByUserCode($code) : null;
        if ($code !== '' && $login === null) {
            $session->set('odr_ai_connect_failures', $failures + 1);
            $vars['error'] = 'That code has expired or was already used. Ask your AI to start again; codes last 10 minutes.';
            $vars['code'] = '';
            return $this->render($vars);
        }

        if ($request->isMethod('POST') && $login !== null) {
            if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_ID, (string) $request->request->get('_token'))))
                $vars['error'] = 'The page was open too long. Reload it and try again.';
            elseif ($request->request->get('decision') === 'allow') {
                $login->approve($user->getId());
                $this->em->flush();
                $vars['result'] = 'allowed';
            }
            else {
                $login->deny();
                $this->em->flush();
                $vars['result'] = 'denied';
            }
            if ($vars['result'] !== null)
                return $this->render($vars);
        }

        $vars['login'] = $login;
        $vars['csrf_token'] = $this->csrf->getToken(self::CSRF_ID)->getValue();
        return $this->render($vars);
    }


    // ---------------------------------------------------------------- the guide

    public function guideAction(): Response
    {
        return $this->guideFile('README.md', 'text/markdown; charset=UTF-8');
    }

    public function scriptAction(): Response
    {
        return $this->guideFile('odr.py', 'text/plain; charset=UTF-8');
    }

    private function guideFile(string $name, string $type): Response
    {
        $path = $this->project_dir . '/docs/ai-agent-api/' . $name;
        if (!is_file($path))
            return new Response("Not found\n", 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        return new Response((string) file_get_contents($path), 200, [
            'Content-Type' => $type,
            'Cache-Control' => 'public, max-age=300',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }


    // ---------------------------------------------------------------- helpers

    private function render(array $vars): Response
    {
        // ODR's logo on ODR's own sites, built into the page like its styles (no other files to
        //  load).  A WordPress-integrated site has a name of its own, so it gets only its host.
        $vars['logo'] = null;
        $logo = $this->project_dir . '/web/images/ODR_Logo_Final.png';
        if (!$this->isIntegrated() && is_file($logo))
            $vars['logo'] = 'data:image/png;base64,' . base64_encode((string) file_get_contents($logo));

        $response = new Response($this->twig->render('@ODROpenRepositoryUser/DeviceLogin/approve.html.twig', $vars));
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Frame-Options', 'DENY');     // no clickjacking the Allow button
        return $response;
    }

    private function error(string $code, string $description, int $status = 400): JsonResponse
    {
        return new JsonResponse(['error' => $code, 'error_description' => $description], $status);
    }

    private function newUserCode(): string
    {
        $letters = self::CODE_LETTERS;
        $code = '';
        for ($i = 0; $i < 8; $i++)
            $code .= $letters[random_int(0, strlen($letters) - 1)];
        return substr($code, 0, 4) . '-' . substr($code, 4);
    }

    /** "bcdf ghjk", "BCDFGHJK" and "BCDF-GHJK" are the same code; anything else is no code */
    private function normalizeUserCode(string $code): string
    {
        $letters = preg_replace('/[^A-Z]/', '', strtoupper($code));
        if (strlen($letters) !== 8 || strspn($letters, self::CODE_LETTERS) !== 8)
            return '';
        return substr($letters, 0, 4) . '-' . substr($letters, 4);
    }

    private function findOpenByUserCode(string $code): ?ApiDeviceLogin
    {
        return $this->em->createQuery(
            'SELECT d FROM ' . ApiDeviceLogin::class . ' d WHERE d.userCode = :code AND d.status = :pending AND d.expires > :now'
        )
            ->setParameter('code', $code)
            ->setParameter('pending', ApiDeviceLogin::STATUS_PENDING)
            ->setParameter('now', new \DateTimeImmutable())
            ->setMaxResults(1)
            ->getOneOrNullResult();
    }

    /** Letters, digits, spaces and a little punctuation, at most 60 characters */
    private function cleanClientName(mixed $name): ?string
    {
        if (!is_string($name))
            return null;
        $name = trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N} .,:()\'\/_-]/u', '', $name)));
        return $name === '' ? null : mb_substr($name, 0, 60);
    }

    /** Whether this site runs inside WordPress (the RRUFF sites), with its pages under /odr. */
    private function isIntegrated(): bool
    {
        return $this->params->has('odr_wordpress_integrated') && (bool) $this->params->get('odr_wordpress_integrated');
    }

    /**
     * The person's address for a web page, on the same scheme and host the client called, so the
     * client can check that the link really belongs to the site it is logging in to.  The client
     * reached the API through one mount (on the RRUFF sites, /odr_rruff), but the pages live
     * elsewhere: inside WordPress under /odr when the site is WordPress-integrated (the route
     * carries that prefix), otherwise under the same mount as the API.
     */
    private function webUrl(Request $request, string $route): string
    {
        $base = $request->getBaseUrl();
        $path = $this->router->generate($route, [], UrlGeneratorInterface::ABSOLUTE_PATH);
        if ($base !== '' && str_starts_with($path, $base))
            $path = substr($path, strlen($base));

        return $request->getSchemeAndHttpHost() . ($this->isIntegrated() ? '' : $base) . $path;
    }
}
