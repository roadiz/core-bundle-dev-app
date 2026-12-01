<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\DependencyInjection\Compiler;

use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\ApiBundle\Security\ApiTokenHandler;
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
 * by the `api_admin` firewall (declared before `api`), stateless, reloading the User entity,
 * with Core's UserChecker and personal tokens only. The container does not compile otherwise.
 *
 * Inspects the firewall definitions built by SecurityBundle, before they are resolved.
 */
final class AdminFirewallGuardPass implements CompilerPassInterface
{
    private const string PROBE_PATH = '/api/admin/roadiz_api_probe';
    private const string HELP = 'See the security.yaml block of RoadizApiBundle in UPGRADE.md.';

    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        if (true !== $container->getParameter('roadiz_api.admin.enabled')) {
            return;
        }
        if (!$container->hasDefinition('security.firewall.map')) {
            $this->fail('the security firewall map is missing.');
        }

        $firewall = $this->getFirewallServing($container, self::PROBE_PATH);
        if (AdminAuthentication::FIREWALL !== $firewall) {
            $this->fail(\sprintf(
                '"%s" is served by the "%s" firewall: declare the "%s" firewall (pattern: ^/api/admin/) before it.',
                self::PROBE_PATH,
                $firewall ?? 'no',
                AdminAuthentication::FIREWALL
            ));
        }

        $config = $container->getDefinition('security.firewall.map.config.'.AdminAuthentication::FIREWALL);
        if (true !== $config->getArgument(3) || true !== $config->getArgument(4)) {
            $this->fail('the firewall must be enabled and stateless: true.');
        }
        if (UserChecker::class !== $config->getArgument(1)) {
            $this->fail(\sprintf('the firewall must use user_checker: %s.', UserChecker::class));
        }
        $provider = $config->getArgument(5);
        if (!\is_string($provider) || !\in_array(User::class, $this->getDefinition($container, $provider)?->getArguments() ?? [], true)) {
            $this->fail(\sprintf('the firewall provider must reload the %s entity (provider: roadiz_user_provider).', User::class));
        }
        $listeners = array_values(array_diff((array) $config->getArgument(10), ['login_throttling']));
        if (['access_token'] !== $listeners || null !== $config->getArgument(11)) {
            $this->fail('the firewall must only use the access_token authenticator (no JWT, session, remember_me nor switch_user).');
        }

        $authenticator = $container->getDefinition('security.authenticator.access_token.'.AdminAuthentication::FIREWALL);
        $handler = $this->getDefinition($container, (string) $authenticator->getArgument(0));
        if (!$handler instanceof ChildDefinition || ApiTokenHandler::class !== $handler->getParent()) {
            $this->fail(\sprintf('the access_token handler must be %s.', ApiTokenHandler::class));
        }
        if ('security.access_token_extractor.header' !== (string) $authenticator->getArgument(1)) {
            $this->fail('tokens must only be read from the Authorization header (token_extractors: header).');
        }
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

    private function fail(string $reason): never
    {
        throw new LogicException(\sprintf('roadiz_api.admin.enabled is true but the "%s" firewall is not safe: %s %s', AdminAuthentication::FIREWALL, $reason, self::HELP));
    }
}
