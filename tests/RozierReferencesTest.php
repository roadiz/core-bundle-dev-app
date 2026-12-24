<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Routing\RouterInterface;

/**
 * The other packages work without RoadizRozierBundle: they use neither its routes nor its templates, except through
 * OPTIONAL_REFERENCES. Deptrac does the same check for classes.
 */
final class RozierReferencesTest extends KernelTestCase
{
    /**
     * References which work without the back-office: defaults of settings with a fallback, checked templates, and links
     * of its own pages. Add one only with its fallback.
     */
    private const array KNOWN = [
        'RoadizApiBundle/templates/tokens/list.html.twig' => ['@RoadizRozier/users/navBar.html.twig', 'usersHomePage'],
        'RoadizCoreBundle/src/CustomForm/CustomFormAnswerSerializer.php' => ['documentsDownloadPage'],
        'RoadizCoreBundle/src/DependencyInjection/Configuration.php' => ['adminHomePage', 'loginRequestPage', 'loginResetPage'],
        'RoadizCoreBundle/src/EventSubscriber/UserPasswordChangedNotificationSubscriber.php' => ['loginRequestPage'],
        'RoadizCoreBundle/src/Security/Authentication/BackofficeAuthenticationSuccessHandler.php' => ['adminHomePage'],
        'RoadizCoreBundle/src/Security/User/UserViewer.php' => ['loginResetPage'],
        'RoadizCoreBundle/src/Traits/LoginRequestTrait.php' => ['loginResetPage'],
        'RoadizCoreBundle/src/TwigExtension/LogExtension.php' => [
            'customFormsEditPage', 'documentsEditPage', 'nodesEditSourcePage', 'settingsEditPage', 'tagsEditPage',
            'translationsEditPage', 'usersEditPage',
        ],
        // Configuration to copy in projects using the back-office.
        'RoadizCoreBundle/config/packages/security.yaml' => ['login_link_check', 'logoutPage'],
        'RoadizTwoFactorBundle/templates/admin/backup_codes.html.twig' => ['@RoadizRozier/forms.html.twig'],
        'RoadizTwoFactorBundle/templates/admin/disable_two_factor.html.twig' => ['@RoadizRozier/forms.html.twig'],
        'RoadizTwoFactorBundle/templates/admin/reset_two_factor.html.twig' => ['@RoadizRozier/forms.html.twig'],
        'RoadizTwoFactorBundle/templates/admin/two_factor.html.twig' => ['@RoadizRozier/forms.html.twig'],
        'RoadizUserBundle/config/packages/roadiz_user.yaml' => ['loginResetPage'],
        'RoadizUserBundle/config/services.yaml' => ['loginResetPage'],
        'RoadizUserBundle/src/DependencyInjection/Configuration.php' => ['loginResetPage'],
    ];

    /**
     * Each one handles a missing route or template.
     */
    private const array OPTIONAL_REFERENCES = [
        '#\[\s*([\'"])@RoadizRozier/[^\'"]+\1\s*,\s*[\'"]@#',
        '#[\'"]@RoadizRozier/[^\'"]+[\'"]\s+ignore missing\b#',
        '#\boptional_path\(\s*[\'"]\w+[\'"]#',
        '#\bLinkTarget::resolve\(\s*\$this->urlGenerator,\s*[\'"]\w+[\'"]#',
    ];

    public function testNoNewReference(): void
    {
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $routes = [];
        foreach ($router->getRouteCollection() as $name => $route) {
            $controller = $route->getDefault('_controller');
            if (\is_string($controller) && str_starts_with($controller, 'RZ\Roadiz\RozierBundle\\')) {
                $routes[$name] = true;
            }
        }
        self::assertArrayHasKey('loginPage', $routes);

        $lib = \dirname(__DIR__).'/lib';
        $files = (new Finder())->files()->name(['*.php', '*.twig', '*.yaml', '*.yml'])
            ->in(array_filter(glob($lib.'/*/{src,config,templates}', \GLOB_BRACE) ?: [], static fn (string $dir): bool => !str_contains($dir, '/lib/RoadizRozierBundle/') && !str_contains($dir, '/lib/Rozier/')));
        $new = [];
        foreach ($files as $file) {
            $path = substr($file->getPathname(), \strlen($lib) + 1);
            $content = preg_replace(self::OPTIONAL_REFERENCES, '', $file->getContents()) ?? '';
            preg_match_all('#[\'"]([\w.]+|@!?RoadizRozier/[^\'"]+)[\'"]#', $content, $matches);
            foreach (array_unique($matches[1]) as $literal) {
                if ((isset($routes[$literal]) || str_starts_with($literal, '@')) && !\in_array($literal, self::KNOWN[$path] ?? [], true)) {
                    $new[] = $path.': '.$literal;
                }
            }
        }

        self::assertSame([], $new, 'A package other than RoadizRozierBundle must not need its routes nor its templates.');
    }
}
