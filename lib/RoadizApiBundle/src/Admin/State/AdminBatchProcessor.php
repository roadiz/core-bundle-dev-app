<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\Persistence\ManagerRegistry;
use RZ\Roadiz\ApiBundle\Http\ProblemJsonResponse;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\ApiBundle\Security\ReadOnlyTokenListener;
use RZ\Roadiz\CoreBundle\Effect\TransactionRunner;
use RZ\Roadiz\CoreBundle\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Http\AccessMapInterface;

/**
 * `POST /api/admin/batch`: runs admin write operations in order, all or nothing.
 *
 * Each operation `{method, path, body?, headers?}` (POST, PUT, PATCH or DELETE on an admin operation under
 * `/api/admin/`, a batch and operations declaring `roadiz_api.batch: false` excepted; `headers` limited to `If-Match`) is handled as a sub-request of the kernel, with
 * the security token of the request: its own security, voters, providers, validation, `dryRun` and `If-Match` apply
 * as if it were sent alone. They all run in one TransactionRunner transaction: effects deferred by the operations
 * only leave once it commits. The first response with a status of 400 or more rolls everything back, and the batch
 * answers its status with a problem locating it (`operationIndex`) and holding its own `problem`. Otherwise:
 * `{results: [{status, body, etag?, location?}]}`.
 *
 * `{{n.property}}` in a path or a body string is replaced by the top-level property of the response body of
 * operation n, a former one (`{{0.id}}`); a string made of one reference only gets the value with its JSON type.
 *
 * The firewall only runs for the batch request: the project's `access_control` rules are applied to each operation
 * (403 when one is not granted or its channel differs). The token listeners (ReadOnlyTokenListener,
 * AdminRateLimitListener) only see the batch request too: a read-only token must send `?dryRun=1` (403 otherwise),
 * which replaces the `dryRun` parameters of every operation; each one must then support it (`roadiz_api.dry_run` or
 * `roadiz_api.safe`), and references are refused (422): a dry run creates nothing to refer to. A path cannot hold a
 * fragment. A dry run is rolled back whatever the operations did. A batch counts as one write per operation.
 *
 * @implements ProcessorInterface<null, JsonResponse>
 *
 * @internal
 */
final readonly class AdminBatchProcessor implements ProcessorInterface
{
    /** `false` on an admin operation keeps it out of batches (422), e.g. a slow download holding the transaction. */
    public const string EXTRA_PROPERTY = 'roadiz_api.batch';
    private const array METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];
    /** Headers an operation may set, by lowercase name. */
    private const array HEADERS = ['if-match'];
    private const string PATH_PREFIX = '/api/admin/';
    private const string REFERENCE = '\{\{(\d+)\.(\w+)\}\}';

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private TransactionRunner $transactionRunner,
        private ManagerRegistry $managerRegistry,
        private HttpKernelInterface $httpKernel,
        private RouterInterface $router,
        private ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory,
        #[Autowire(service: 'security.access_map')]
        private AccessMapInterface $accessMap,
        private AuthorizationCheckerInterface $authorizationChecker,
        #[Autowire(param: 'roadiz_api.admin.batch_max_operations')]
        private int $maxOperations,
        private ?RateLimiterFactoryInterface $writeLimiter = null,
    ) {
    }

    #[\Override]
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $user = $this->adminAuthentication->getUser();
        $request = $context['request'] ?? null;
        if (!$request instanceof Request) {
            throw new \LogicException('A batch is only processed for an HTTP request.');
        }
        $dryRun = AdminDryRun::isDryRun($context);
        // Already refused by ReadOnlyTokenListener.
        if (!$dryRun && $this->adminAuthentication->isReadOnly()) {
            throw new AccessDeniedHttpException('This API token is read-only.');
        }
        $operations = $this->parse($request->getContent(), $dryRun);
        $this->consumeWrites($user, \count($operations));

        // Response to send once the transaction is rolled back.
        $rollback = null;
        try {
            return $this->transactionRunner->run(function () use ($request, $operations, $dryRun, &$rollback): JsonResponse {
                $results = [];
                $bodies = [];
                foreach ($operations as $index => $batchOperation) {
                    try {
                        $response = $this->handle($request, $batchOperation, $index, $bodies, $dryRun);
                    } catch (HttpExceptionInterface $exception) {
                        $response = new ProblemJsonResponse($exception->getStatusCode(), $exception->getMessage());
                    }
                    $status = $response->getStatusCode();
                    $body = self::decode($response);
                    if ($status >= 400) {
                        $rollback = $this->failure($index, $status, $body, $response->headers->get('Retry-After'));
                        throw new \RuntimeException('Batch operation failed.');
                    }
                    $bodies[$index] = $body;
                    $result = ['status' => $status, 'body' => $body];
                    foreach (['etag' => 'ETag', 'location' => 'Location'] as $key => $header) {
                        if ($response->headers->has($header)) {
                            $result[$key] = $response->headers->get($header);
                        }
                    }
                    $results[] = $result;
                }
                $response = new JsonResponse(['results' => $results]);
                if ($dryRun) {
                    $rollback = $response;
                    throw new \RuntimeException('Batch dry run.');
                }

                return $response;
            });
        } catch (\Throwable $exception) {
            if (!$rollback instanceof JsonResponse) {
                throw $exception;
            }
            // TransactionRunner closed the entity manager on rollback: reopen it for the rest of the request.
            $this->managerRegistry->resetManager();

            return $rollback;
        }
    }

    /**
     * @return list<\stdClass> operations with a valid method, path and headers
     */
    private function parse(string $content, bool $dryRun): array
    {
        try {
            $input = json_decode($content, false, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('The body must be a JSON object.');
        }
        $operations = $input instanceof \stdClass ? $input->operations ?? null : null;
        if (!\is_array($operations) || !array_is_list($operations) || [] === $operations) {
            throw new UnprocessableEntityHttpException('Send {"operations": […]}, a non-empty list.');
        }
        if (\count($operations) > $this->maxOperations) {
            throw new UnprocessableEntityHttpException(\sprintf('%d operations are sent, more than the maximum of %d per batch.', \count($operations), $this->maxOperations));
        }

        foreach ($operations as $index => $operation) {
            if (!$operation instanceof \stdClass || !\in_array($operation->method ?? null, self::METHODS, true)) {
                throw new UnprocessableEntityHttpException(\sprintf('operations[%d].method must be one of %s.', $index, implode(', ', self::METHODS)));
            }
            $path = $operation->path ?? null;
            if (!\is_string($path) || !str_starts_with($path, self::PATH_PREFIX)) {
                throw new UnprocessableEntityHttpException(\sprintf('operations[%d].path must start with %s.', $index, self::PATH_PREFIX));
            }
            // A fragment would swallow the query appended to the path (dryRun).
            if (str_contains($path, '#')) {
                throw new UnprocessableEntityHttpException(\sprintf('operations[%d].path cannot hold a fragment (#).', $index));
            }
            $headers = $operation->headers ?? new \stdClass();
            if (!$headers instanceof \stdClass) {
                throw new UnprocessableEntityHttpException(\sprintf('operations[%d].headers must be an object.', $index));
            }
            foreach (get_object_vars($headers) as $name => $value) {
                if (!\in_array(strtolower((string) $name), self::HEADERS, true) || !\is_string($value)) {
                    throw new UnprocessableEntityHttpException(\sprintf('operations[%d].headers may only set If-Match, as a string.', $index));
                }
            }
            if ($dryRun && 1 === preg_match('/'.self::REFERENCE.'/', json_encode([$path, $operation->body ?? null], \JSON_THROW_ON_ERROR))) {
                throw new UnprocessableEntityHttpException(\sprintf('operations[%d] refers to the response of another operation: a dry run creates nothing to refer to.', $index));
            }
        }

        return $operations;
    }

    /**
     * The write limiter has already counted the batch request itself.
     */
    private function consumeWrites(User $user, int $count): void
    {
        if (null === $this->writeLimiter || $count < 2) {
            return;
        }
        try {
            $limit = $this->writeLimiter->create('user_'.$user->getUserIdentifier())->consume($count - 1);
        } catch (\InvalidArgumentException) {
            throw new UnprocessableEntityHttpException('This batch has more operations than the write rate limit allows.');
        }
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many requests, retry later.');
        }
    }

    /**
     * @param array<int, mixed> $bodies decoded response bodies of the former operations
     *
     * @throws HttpExceptionInterface when the operation is refused before being handled
     */
    private function handle(Request $request, \stdClass $operation, int $index, array $bodies, bool $dryRun): Response
    {
        $path = $this->resolve($operation->path, $bodies, $index, true);
        \assert(\is_string($path));
        $server = [
            'CONTENT_TYPE' => 'PATCH' === $operation->method ? 'application/merge-patch+json' : 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'REMOTE_ADDR' => $request->server->get('REMOTE_ADDR', '127.0.0.1'),
        ];
        foreach (get_object_vars($operation->headers ?? new \stdClass()) as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', (string) $name))] = $value;
        }
        $content = property_exists($operation, 'body')
            ? json_encode($this->resolve($operation->body, $bodies, $index), \JSON_THROW_ON_ERROR)
            : null;
        $subRequest = Request::create($request->getSchemeAndHttpHost().self::withDryRun($path, $dryRun), $operation->method, [], [], [], $server, $content);
        $this->guard($subRequest, $dryRun);

        // Sub-request: the firewall does not run again, the security token of the batch stays in the token storage.
        return $this->httpKernel->handle($subRequest, HttpKernelInterface::SUB_REQUEST);
    }

    /**
     * Path and query of the operation; for a dry run, its own `dryRun` parameters replaced by `dryRun=1`. Other
     * parameters are kept as sent.
     */
    private static function withDryRun(string $path, bool $dryRun): string
    {
        [$path, $query] = explode('?', $path, 2) + [1 => ''];
        $pairs = array_filter(explode('&', $query), fn (string $pair) => '' !== $pair);
        if ($dryRun) {
            $pairs = array_filter($pairs, fn (string $pair) => 'dryRun' !== strtok(urldecode(explode('=', $pair, 2)[0]), '['));
            $pairs[] = 'dryRun=1';
        }

        return $path.([] === $pairs ? '' : '?'.implode('&', $pairs));
    }

    /**
     * The rules the firewall, the token listeners and the batch request would apply to the operation if it were sent
     * alone.
     */
    private function guard(Request $subRequest, bool $dryRun): void
    {
        // Whatever the path holds, a dry run batch never runs a write.
        if ($dryRun && '1' !== ($subRequest->query->all()['dryRun'] ?? null)) {
            throw new UnprocessableEntityHttpException('This operation cannot be dry run with this path.');
        }

        // The access_control rules of the project, which the firewall applies to main requests only.
        [$attributes, $channel] = $this->accessMap->getPatterns($subRequest);
        if (null !== $channel && $channel !== $subRequest->getScheme()) {
            throw new AccessDeniedHttpException(\sprintf('This path requires %s.', $channel));
        }
        foreach ($attributes ?? [] as $attribute) {
            if (!$this->authorizationChecker->isGranted($attribute, $subRequest)) {
                throw new AccessDeniedHttpException('Access denied to this path.');
            }
        }

        \assert($this->router instanceof RequestMatcherInterface);
        try {
            $parameters = $this->router->matchRequest($subRequest);
        } catch (MethodNotAllowedException) {
            throw new HttpException(405, 'This path does not accept this method.');
        } catch (ResourceNotFoundException) {
            throw new NotFoundHttpException('No admin operation matches this path.');
        }

        $operation = $this->getOperation($parameters);
        $extraProperties = $operation?->getExtraProperties() ?? [];
        if (true !== ($extraProperties['roadiz_api.admin'] ?? null)) {
            throw new UnprocessableEntityHttpException('This path is not an admin operation.');
        }
        if (self::class === $operation?->getProcessor()) {
            throw new UnprocessableEntityHttpException('A batch cannot contain a batch.');
        }
        if (false === ($extraProperties[self::EXTRA_PROPERTY] ?? null)) {
            throw new UnprocessableEntityHttpException('This operation cannot be part of a batch: send it alone.');
        }
        if (
            $dryRun
            && true !== ($extraProperties[ReadOnlyTokenListener::SAFE] ?? null)
            && true !== ($extraProperties[ReadOnlyTokenListener::DRY_RUN] ?? null)
        ) {
            throw new UnprocessableEntityHttpException('This operation does not support dryRun.');
        }
    }

    /**
     * @param array<string, mixed> $parameters route parameters
     */
    private function getOperation(array $parameters): ?HttpOperation
    {
        $resourceClass = $parameters['_api_resource_class'] ?? null;
        $operationName = $parameters['_api_operation_name'] ?? null;
        if (!\is_string($resourceClass) || !\is_string($operationName) || !class_exists($resourceClass)) {
            return null;
        }
        try {
            $operation = $this->resourceMetadataCollectionFactory->create($resourceClass)->getOperation($operationName);
        } catch (\Exception) {
            return null;
        }

        return $operation instanceof HttpOperation ? $operation : null;
    }

    /**
     * Replaces the references of a path (URL-encoded) or of the strings of a body.
     *
     * @param array<int, mixed> $bodies
     *
     * @throws UnprocessableEntityHttpException on a reference to a missing value
     */
    private function resolve(mixed $value, array $bodies, int $index, bool $path = false): mixed
    {
        if (\is_string($value)) {
            if (!$path && 1 === preg_match('/^'.self::REFERENCE.'$/', $value, $matches)) {
                return $this->reference($matches, $bodies, $index);
            }

            return preg_replace_callback('/'.self::REFERENCE.'/', function (array $matches) use ($bodies, $index, $path): string {
                $reference = (string) $this->reference($matches, $bodies, $index);

                return $path ? rawurlencode($reference) : $reference;
            }, $value);
        }
        if (\is_array($value)) {
            return array_map(fn (mixed $item) => $this->resolve($item, $bodies, $index), $value);
        }
        if ($value instanceof \stdClass) {
            $resolved = new \stdClass();
            foreach (get_object_vars($value) as $key => $item) {
                $resolved->{$key} = $this->resolve($item, $bodies, $index);
            }

            return $resolved;
        }

        return $value;
    }

    /**
     * @param array<array-key, string> $matches reference, operation index, property
     * @param array<int, mixed>        $bodies
     */
    private function reference(array $matches, array $bodies, int $index): int|float|string
    {
        $operation = (int) $matches[1];
        if ($operation >= $index) {
            throw new UnprocessableEntityHttpException(\sprintf('%s refers to an operation that has not run yet.', $matches[0]));
        }
        $body = $bodies[$operation] ?? null;
        $value = $body instanceof \stdClass ? get_object_vars($body)[$matches[2]] ?? null : null;
        if (!\is_int($value) && !\is_float($value) && !\is_string($value)) {
            throw new UnprocessableEntityHttpException(\sprintf('%s: the response of operation %d has no such scalar property.', $matches[0], $operation));
        }

        return $value;
    }

    private function failure(int $index, int $status, mixed $problem, ?string $retryAfter): ProblemJsonResponse
    {
        $detail = $problem instanceof \stdClass && \is_string($problem->detail ?? null) ? $problem->detail : (Response::$statusTexts[$status] ?? 'Error');

        return new ProblemJsonResponse(
            $status,
            \sprintf('Operation %d failed, the batch was rolled back: %s', $index, $detail),
            null !== $retryAfter ? ['Retry-After' => $retryAfter] : [],
            ['operationIndex' => $index, 'problem' => $problem],
        );
    }

    /**
     * Response body, as sent: JSON objects stay objects, so they are encoded again unchanged.
     */
    private static function decode(Response $response): mixed
    {
        $content = (string) $response->getContent();
        if ('' === $content) {
            return null;
        }

        return json_validate($content) ? json_decode($content) : $content;
    }
}
