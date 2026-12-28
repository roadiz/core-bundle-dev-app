<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\DependencyInjection\Compiler;

use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\ApiBundle\Security\ApiTokenHandler;
use RZ\Roadiz\ApiBundle\Security\CliLoginFailureHandler;
use RZ\Roadiz\ApiBundle\Security\CliTokenSuccessHandler;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\UserChecker;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\ChainRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;

/**
 * Startup guard, only when the administration surface is enabled: `/api/admin/` must be served
 * by the `api_admin` firewall and `/api/cli/` by the `api_cli` firewall (both declared before
 * `api`), stateless, reloading the User entity, with Core's UserChecker; `api_admin` accepts
 * personal tokens only, `api_cli` a throttled json_login only. The container does not compile
 * otherwise.
 *
 * Inspects the firewall definitions built by SecurityBundle, before they are resolved.
 *
 * @internal
 */
final class AdminFirewallGuardPass implements CompilerPassInterface
{
    private const string ADMIN_PROBE_PATH = '/api/admin/roadiz_api_probe';
    private const string CLI_PROBE_PATH = '/api/cli/token';
    private const string HELP = 'See the security.yaml block of RoadizApiBundle in UPGRADE.md.';

    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        if (true !== $container->getParameter('roadiz_api.admin.enabled')) {
            return;
        }
        if (!$container->hasDefinition('security.firewall.map')) {
            $this->fail(AdminAuthentication::FIREWALL, 'the security firewall map is missing.');
        }

        $this->checkAdminFirewall($container);
        $this->checkCliFirewall($container);
    }

    private function checkAdminFirewall(ContainerBuilder $container): void
    {
        $name = AdminAuthentication::FIREWALL;
        $listeners = $this->checkFirewall($container, $name, self::ADMIN_PROBE_PATH, '^/api/admin/');
        if (['access_token'] !== array_values(array_diff($listeners, ['login_throttling']))) {
            $this->fail($name, 'the firewall must only use the access_token authenticator (no JWT, session, remember_me nor switch_user).');
        }

        $authenticator = $container->getDefinition('security.authenticator.access_token.'.$name);
        $handler = $this->getDefinition($container, (string) $authenticator->getArgument(0));
        if (!$handler instanceof ChildDefinition || ApiTokenHandler::class !== $handler->getParent()) {
            $this->fail($name, \sprintf('the access_token handler must be %s.', ApiTokenHandler::class));
        }
        if ('security.access_token_extractor.header' !== (string) $authenticator->getArgument(1)) {
            $this->fail($name, 'tokens must only be read from the Authorization header (token_extractors: header).');
        }
    }

    /**
     * Password login for a personal token: json_login only (no token issued from a JWT or from
     * another personal token), throttled, with the bundle success and failure handlers.
     */
    private function checkCliFirewall(ContainerBuilder $container): void
    {
        $name = CliTokenSuccessHandler::FIREWALL;
        $listeners = $this->checkFirewall($container, $name, self::CLI_PROBE_PATH, '^/api/cli/');
        sort($listeners);
        if (['json_login', 'login_throttling'] !== $listeners) {
            $this->fail($name, 'the firewall must only use json_login, with login_throttling (no JWT, access_token, session, remember_me nor switch_user).');
        }

        foreach ([
            'success_handler' => CliTokenSuccessHandler::class,
            'failure_handler' => CliLoginFailureHandler::class,
        ] as $type => $class) {
            // A ChildDefinition of the security.authentication.custom_*_handler wrapper: its
            // replaced first argument is stored as "index_0".
            $arguments = $this->getDefinition($container, 'security.authentication.'.$type.'.'.$name.'.json_login')?->getArguments() ?? [];
            $handler = $arguments['index_0'] ?? $arguments[0] ?? null;
            if (!$handler instanceof ChildDefinition || $class !== $handler->getParent()) {
                $this->fail($name, \sprintf('json_login must use %s: %s.', $type, $class));
            }
        }
    }

    /**
     * Checks shared by both firewalls: first firewall serving the probe path, enabled, stateless,
     * Core's UserChecker, provider reloading the User entity.
     *
     * @return list<string> listener keys of the firewall
     */
    private function checkFirewall(ContainerBuilder $container, string $name, string $probePath, string $pattern): array
    {
        $firewall = $this->getFirewallServing($container, $probePath);
        if ($name !== $firewall) {
            $this->fail($name, \sprintf(
                '"%s" is served by the "%s" firewall: declare the "%s" firewall (pattern: %s) before it.',
                $probePath,
                $firewall ?? 'no',
                $name,
                $pattern
            ));
        }

        $config = $container->getDefinition('security.firewall.map.config.'.$name);
        if (true !== $config->getArgument(3) || true !== $config->getArgument(4)) {
            $this->fail($name, 'the firewall must be enabled and stateless: true.');
        }
        if (UserChecker::class !== $config->getArgument(1)) {
            $this->fail($name, \sprintf('the firewall must use user_checker: %s.', UserChecker::class));
        }
        $provider = $config->getArgument(5);
        if (!\is_string($provider) || !\in_array(User::class, $this->getDefinition($container, $provider)?->getArguments() ?? [], true)) {
            $this->fail($name, \sprintf('the firewall provider must reload the %s entity (provider: roadiz_user_provider).', User::class));
        }

        // switch_user is a listener key too.
        return array_values(array_map(strval(...), (array) $config->getArgument(10)));
    }

    /**
     * First firewall whose request matcher may match the path: only path matchers are evaluated,
     * any other matcher (host, method, custom service) is assumed to match.
     */
    private function getFirewallServing(ContainerBuilder $container, string $path): ?string
    {
        $map = $container->getDefinition('security.firewall.map')->getArgument(1);
        if (!$map instanceof IteratorArgument) {
            return null;
        }

        foreach ($map->getValues() as $contextId => $matcher) {
            if ($this->mayMatch($container, $matcher, $path)) {
                return substr((string) $contextId, \strlen('security.firewall.map.context.'));
            }
        }

        return null;
    }

    private function mayMatch(ContainerBuilder $container, mixed $matcher, string $path): bool
    {
        if (!$matcher instanceof Reference) {
            return true;
        }
        $definition = $this->getDefinition($container, (string) $matcher);
        if (null === $definition || ChainRequestMatcher::class !== $definition->getClass()) {
            return true;
        }

        foreach ($definition->getArgument(0) as $reference) {
            $child = $this->getDefinition($container, (string) $reference);
            if (
                null !== $child
                && PathRequestMatcher::class === $child->getClass()
                && 1 !== preg_match('{'.$child->getArgument(0).'}', $path)
            ) {
                return false;
            }
        }

        return true;
    }

    private function getDefinition(ContainerBuilder $container, string $id): ?Definition
    {
        return $container->has($id) ? $container->findDefinition($id) : null;
    }

    private function fail(string $firewall, string $reason): never
    {
        throw new LogicException(\sprintf('roadiz_api.admin.enabled is true but the "%s" firewall is not safe: %s %s', $firewall, $reason, self::HELP));
    }
}
