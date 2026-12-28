<?php

declare(strict_types=1);

namespace App\Tests;

use App\Story\Persona;
use App\Tests\Helper\DoctrineTrait;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * Pages of Core and RoadizTwoFactorBundle are displayed in the back-office layouts when the RoadizRozierBundle
 * templates exist, in a stand-alone one otherwise.
 */
final class StandaloneLayoutTest extends WebTestCase
{
    use DoctrineTrait;
    use PersonaClientTrait;

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideRozier(): iterable
    {
        yield 'with Rozier' => [true];
        yield 'without Rozier' => [false];
    }

    /**
     * @dataProvider provideRozier
     */
    public function testCustomFormPages(bool $rozier): void
    {
        $customForm = new CustomForm();
        $customForm->setDisplayName('Stand-alone form '.uniqid());
        $customForm->setOpen(true);
        $this->em()->persist($customForm);
        $this->em()->flush();
        $rozier || $this->hideRozierTemplates();

        try {
            $url = '/custom-form/'.$customForm->getId();
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSame($customForm->getDisplayName(), $crawler->filter('h1')->text());
            self::assertCount(1, $crawler->filter('main form, #custom-form-front form'));
            self::assertCount($rozier ? 1 : 0, $crawler->filter('body#custom-form-front'));
            self::assertStringStartsWith($customForm->getDisplayName().' |', $crawler->filter('title')->text());

            $session = $this->client->getRequest()->getSession();
            self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
            $session->getFlashBag()->add('confirm', 'A <b>flash</b> message');
            $session->save();
            $this->client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));
            $crawler = $this->client->request('GET', $url.'/sent');
            self::assertResponseIsSuccessful();
            self::assertSame('A <b>flash</b> message', trim($crawler->filter($rozier ? '.uk-alert p' : '[role="status"]')->text()));
        } finally {
            $this->em()->remove($this->em()->find(CustomForm::class, $customForm->getId()) ?? $customForm);
            $this->em()->flush();
        }
    }

    /**
     * @dataProvider provideRozier
     */
    public function testTwoFactorPages(bool $rozier): void
    {
        self::loginPersona($this->client, Persona::USER_2FA);
        $rozier || $this->hideRozierTemplates();

        foreach (['', '/disable', '/backup-codes'] as $path) {
            $crawler = $this->client->request('GET', '/rz-admin/two-factor'.$path);
            self::assertResponseIsSuccessful();
            self::assertNotSame('', $crawler->filter('h1')->text());
            self::assertCount($rozier ? 0 : 1, $crawler->filter('body > main'), $path);
        }

        self::loginPersona($this->client, Persona::SUPERADMIN);
        $user = self::persona(Persona::USER_2FA);
        $crawler = $this->client->request('GET', '/rz-admin/users/edit/'.$user->getId().'/two-factor/reset');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('h1'));
        self::assertCount($rozier ? 0 : 1, $crawler->filter('body > main'));

        // First step of the activation, for a user without two-factor authentication.
        $crawler = $this->client->request('GET', '/rz-admin/two-factor');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form[name="form"] button[type="submit"]'));
    }

    /**
     * @dataProvider provideRozier
     */
    public function testTwoFactorCodeForm(bool $rozier): void
    {
        self::loginPersona($this->client, Persona::SUPERADMIN);
        $this->client->request('GET', '/rz-admin/two-factor');
        $rozier || $this->hideRozierTemplates();
        $request = $this->client->getRequest();
        static::getContainer()->get('request_stack')->push($request);

        $html = $this->twig()->render('@RoadizTwoFactor/Authentication/form.html.twig', [
            'authenticationError' => null,
            'authenticationErrorData' => [],
            'availableTwoFactorProviders' => ['roadiz_totp'],
            'checkPathUrl' => '/2fa_check',
            'checkPathRoute' => '2fa_login_check',
            'authCodeParameterName' => '_auth_code',
            'displayTrustedOption' => false,
            'isCsrfProtectionEnabled' => false,
            'logoutPath' => '/logout-path',
        ]);

        self::assertStringContainsString('name="_auth_code"', $html);
        self::assertStringContainsString('href="/logout-path"', $html);
        self::assertSame($rozier, str_contains($html, 'login-form-global'));
        self::assertSame(!$rozier, str_contains($html, '<main>'));
    }

    public function testPasswordChangedEmailWithoutLink(): void
    {
        foreach (['html', 'txt'] as $format) {
            $template = '@RoadizCore/email/users/password_changed_email.'.$format.'.twig';
            $context = ['user' => (new User())->setUsername('user')->setEmail('user@example.test')];
            self::assertStringContainsString('https://front.test/forgot', $this->twig()->render($template, [...$context, 'resetLink' => 'https://front.test/forgot']));
            $without = $this->twig()->render($template, [...$context, 'resetLink' => null]);
            self::assertStringNotContainsString('btn-primary" href', $without);
            self::assertStringNotContainsString("---\n\n---", $without);
            self::assertStringContainsString('user@example.test', $without);
        }
    }

    private function twig(): Environment
    {
        $twig = static::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return $twig;
    }

    private function hideRozierTemplates(): void
    {
        $this->twig()->setLoader(new class($this->twig()->getLoader()) implements LoaderInterface {
            public function __construct(private readonly LoaderInterface $loader)
            {
            }

            #[\Override]
            public function getSourceContext(string $name): Source
            {
                return $this->loader->getSourceContext($this->visible($name));
            }

            #[\Override]
            public function getCacheKey(string $name): string
            {
                return $this->loader->getCacheKey($this->visible($name));
            }

            #[\Override]
            public function isFresh(string $name, int $time): bool
            {
                return $this->loader->isFresh($this->visible($name), $time);
            }

            #[\Override]
            public function exists(string $name): bool
            {
                return !str_starts_with($name, '@RoadizRozier/') && $this->loader->exists($name);
            }

            private function visible(string $name): string
            {
                return $this->exists($name) ? $name : throw new LoaderError(sprintf('Template "%s" is hidden.', $name));
            }
        });
    }
}
