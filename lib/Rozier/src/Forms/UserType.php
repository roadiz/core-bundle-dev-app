<?php

declare(strict_types=1);

namespace Themes\Rozier\Forms;

use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Form\CreatePasswordType;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Security\Core\User\UserInterface;

class UserType extends AbstractType
{
    // Not promoted: subclasses overriding the constructor keep the previous behaviour (null).
    private ?Security $security = null;
    private ?NodeChrootResolver $chrootResolver = null;

    public function __construct(
        ?Security $security = null,
        ?NodeChrootResolver $chrootResolver = null,
    ) {
        $this->security = $security;
        $this->chrootResolver = $chrootResolver;
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('email', EmailType::class, [
            'label' => 'email',
            'empty_data' => '',
        ])
            ->add('username', TextType::class, [
                'label' => 'username',
                'empty_data' => '',
            ])
        ;

        $user = $options['data'] ?? null;
        if (($user instanceof User && $this->isOwnUser($user)) || $this->canSetOtherUserPassword()) {
            $builder->add('plainPassword', CreatePasswordType::class, [
                'invalid_message' => 'password.must.match',
            ]);
        }
    }

    /**
     * A chrooted user manager does not choose other users' passwords: they are invited to set their own.
     */
    private function canSetOtherUserPassword(): bool
    {
        return null === $this->security
            || null === $this->chrootResolver
            || $this->security->isGranted('ROLE_SUPERADMIN')
            || null === $this->chrootResolver->getChroot($this->security->getUser());
    }

    private function isOwnUser(User $user): bool
    {
        $currentUser = $this->security?->getUser();
        if (!$currentUser instanceof UserInterface || null === $user->getId()) {
            return false;
        }
        $identifier = $currentUser->getUserIdentifier();

        // OpenID accounts are identified by email
        return $identifier === $user->getUsername() || $identifier === $user->getEmail();
    }

    public function getBlockPrefix(): string
    {
        return 'user';
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'compound' => true,
            'label' => false,
            'email' => '',
            'username' => '',
            'data_class' => User::class,
            'attr' => [
                'class' => 'uk-form user-form',
            ],
        ]);
    }
}
