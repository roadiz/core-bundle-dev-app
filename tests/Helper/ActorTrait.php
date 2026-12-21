<?php

declare(strict_types=1);

namespace App\Tests\Helper;

use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\Actor;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Actors for application services. The test class must declare a `$prefix` property, which starts the username.
 */
trait ActorTrait
{
    /**
     * Actor of a user that is not persisted.
     *
     * @param list<string> $roles
     */
    protected function actor(array $roles, bool $readOnly = false, ?Node $chroot = null): Actor
    {
        $user = new User();
        $user->setUsername($this->prefix.'-'.uniqid().'@test.test');
        $user->setUserRoles($roles);
        if (null !== $chroot) {
            $user->setChroot($chroot);
        }
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        if ($readOnly) {
            $token->setAttribute(Actor::READ_ONLY_ATTRIBUTE, true);
        }

        return Actor::fromToken($token);
    }
}
