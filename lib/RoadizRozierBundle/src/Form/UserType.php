<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Form\CreatePasswordType;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\User\UserInput;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Binds a UserInput, checked by UserManager. The `user` option is the edited user (null at creation): it decides
 * which fields are shown, the service still refusing what this form hides.
 */
class UserType extends AbstractType
{
    public function __construct(
        private readonly Security $security,
        private readonly ?NodeChrootResolver $chrootResolver = null,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $user = $options['user'];
        $isOwnUser = $user instanceof User && $this->isOwnUser($user);
        $isOtherExistingUser = $user instanceof User && null !== $user->getId() && !$isOwnUser;

        $builder
            ->add('email', EmailType::class, [
                'label' => 'email',
                'empty_data' => '',
                // The email receives password reset links: same rule as the password.
                'disabled' => $isOtherExistingUser && !$this->canSetOtherUserCredentials(),
            ])
            ->add('username', TextType::class, [
                'label' => 'username',
                'empty_data' => '',
                // Login identifier, looked up before the email (OpenID identifier claim included).
                'disabled' => $isOtherExistingUser && !$this->canSetOtherUserCredentials(),
            ]);

        if ($isOwnUser && '' !== $user->getPassword()) {
            // Changing its own email, username or password requires its current password, even with SSO sessions.
            $builder->add('currentPassword', PasswordType::class, [
                'label' => 'current.password',
                'required' => false,
            ]);
        }

        if ($isOwnUser || $this->canSetOtherUserCredentials()) {
            $builder->add('plainPassword', CreatePasswordType::class, [
                'invalid_message' => 'password.must.match',
            ]);
        }

        $builder
            ->add('locale', ChoiceType::class, [
                'label' => 'user.backoffice.language',
                'required' => false,
                'choices' => [
                    'English' => 'en',
                    'Français' => 'fr',
                ],
                'placeholder' => 'use.website.default_language',
            ])
        ;
    }

    /**
     * A chrooted user manager does not choose other users' passwords nor emails: they are invited to set their own.
     */
    private function canSetOtherUserCredentials(): bool
    {
        return null === $this->chrootResolver
            || $this->security->isGranted('ROLE_SUPERADMIN')
            || null === $this->chrootResolver->getChroot($this->security->getUser());
    }

    private function isOwnUser(User $user): bool
    {
        $currentUser = $this->security->getUser();
        if (!$currentUser instanceof UserInterface || null === $user->getId()) {
            return false;
        }
        if ($currentUser instanceof User) {
            return $currentUser->getId() === $user->getId();
        }
        $identifier = $currentUser->getUserIdentifier();

        // OpenID accounts are identified by email
        return $identifier === $user->getUsername() || $identifier === $user->getEmail();
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'user';
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'compound' => true,
            'label' => false,
            'email' => '',
            'username' => '',
            'user' => null,
            'data_class' => UserInput::class,
            'attr' => [
                'class' => 'uk-form user-form',
            ],
        ]);
        $resolver->setAllowedTypes('user', ['null', User::class]);
    }
}
