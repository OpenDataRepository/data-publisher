<?php

/**
 * Open Data Repository Data Publisher
 * Refuse Disabled Accounts Subscriber
 *
 * An admin "deleting" a user only disables the account (User::setEnabled(false)), and nothing
 * else checked that flag: a deleted user could still log in on the web and get API tokens.
 * This refuses every authentication of a disabled account -- web login, remember-me, WordPress
 * auto-login, API login, refresh-token renewal and every request carrying a JWT.
 *
 * It listens to CheckPassportEvent on the global dispatcher, which Symfony passes on to every
 * firewall (RegisterGlobalSecurityEventListenersPass), so no firewall needs a user_checker.  It
 * runs after the password check (priority 0), so a wrong password still only gets "Invalid
 * credentials" and nobody learns which accounts exist but are disabled.
 */

namespace ODR\OpenRepository\UserBundle\Security;

use ODR\OpenRepository\UserBundle\Entity\User;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

class RefuseDisabledAccountsSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [CheckPassportEvent::class => ['onCheckPassport', -10]];
    }

    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $user = $event->getPassport()->getUser();
        if ($user instanceof User && !$user->isEnabled())
            throw new CustomUserMessageAccountStatusException('This account has been disabled.');
    }
}
