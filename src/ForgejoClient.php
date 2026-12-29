<?php

declare(strict_types=1);

namespace Survos\Forgejo;

use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Survos\Forgejo\Exception\ApiException;
use Survos\Forgejo\Exception\AuthenticationException;
use Survos\Forgejo\Exception\ForgejoException;
use Survos\Forgejo\Exception\NotFoundException;
use Survos\Forgejo\Model\Branch;
use Survos\Forgejo\Model\LfsAvailability;
use Survos\Forgejo\Model\LfsObject;
use Survos\Forgejo\Model\Organization;
use Survos\Forgejo\Model\Repository;
use Survos\Forgejo\Model\User;

/**
 * The Forgejo REST API (v1, shared with Gitea) over any PSR-18 client.
 *
 *     $forge = ForgejoClient::create('https://forge.example.com', $_ENV['FORGE_TOKEN']);
 *     foreach ($forge->repositories('bard') as $repo) { echo $repo->fullName(), ' ', $forge->branch('bard', $repo->name, $repo->defaultBranch)?->commit; }
 *
 * One method per endpoint. Lists are paged with Forgejo's `limit` and `page` parameters and read to the end; the
 * `Link` header is not followed, because Forgejo builds it from its configured ROOT_URL, which can differ from the
 * address the client reached it at. Lookups of a single resource return null on 404, which on Forgejo means "absent
 * or not visible to this token". Retries and caching belong to the HTTP client (see survos/forgejo-bundle).
 */
final readonly class ForgejoClient
{
    public const int MAX_PAGE_SIZE = 50;   // Forgejo's default [api] MAX_RESPONSE_ITEMS

    private RequestFactoryInterface $requests;
    private StreamFactoryInterface $streams;
    private string $baseUri;

    /**
     * @param string                       $baseUri        the forge's root, such as https://forge.example.com (without /api/v1)
     * @param string|null                  $token          an access token; null for anonymous reads of public resources
     * @param RequestFactoryInterface|null $requestFactory defaults to $http when it is one (Symfony's Psr18Client is)
     * @param StreamFactoryInterface|null  $streamFactory  likewise
     */
    public function __construct(
        private ClientInterface $http,
        string $baseUri,
        #[\SensitiveParameter] private ?string $token = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        private int $pageSize = self::MAX_PAGE_SIZE,
    ) {
        if (!preg_match('#^https?://[^/]+#i', $baseUri)) {
            throw new \InvalidArgumentException('The Forgejo base URI must be an http(s) URL.');
        }
        if ($pageSize < 1 || $pageSize > self::MAX_PAGE_SIZE) {
            throw new \InvalidArgumentException('Page size must be between 1 and '.self::MAX_PAGE_SIZE.'.');
        }
        $this->baseUri = preg_replace('#/(api/v1)?/?$#', '', $baseUri);
        $this->requests = $requestFactory ?? ($http instanceof RequestFactoryInterface ? $http : throw new \InvalidArgumentException('Pass a PSR-17 request factory (the client is not one).'));
        $this->streams = $streamFactory ?? ($http instanceof StreamFactoryInterface ? $http : throw new \InvalidArgumentException('Pass a PSR-17 stream factory (the client is not one).'));
    }

    /** A client over the PSR-18 client and PSR-17 factories installed in the project, found by php-http/discovery. */
    public static function create(string $baseUri, #[\SensitiveParameter] ?string $token = null, ?ClientInterface $http = null): self
    {
        return new self($http ?? Psr18ClientDiscovery::find(), $baseUri, $token, Psr17FactoryDiscovery::findRequestFactory(), Psr17FactoryDiscovery::findStreamFactory());
    }

    public function baseUri(): string
    {
        return $this->baseUri;
    }

    public function hasToken(): bool
    {
        return null !== $this->token && '' !== $this->token;
    }

    /** GET /user: who the token belongs to. */
    public function currentUser(): User
    {
        return User::fromArray($this->json('GET', '/user'));
    }

    /**
     * Every organization the token can see: all of them for a site administrator (GET /admin/orgs), otherwise the
     * ones the user belongs to (GET /user/orgs).
     *
     * @return list<Organization>
     */
    public function organizations(?bool $admin = null): array
    {
        $admin ??= $this->currentUser()->isAdmin;

        return array_map(Organization::fromArray(...), $this->all($admin ? '/admin/orgs' : '/user/orgs'));
    }

    public function organization(string $name): ?Organization
    {
        return $this->find(fn (): Organization => Organization::fromArray($this->json('GET', '/orgs/'.self::segment($name))));
    }

    /** POST /orgs */
    public function createOrganization(string $name, ?string $fullName = null, string $visibility = 'private'): Organization
    {
        if (!in_array($visibility, ['public', 'limited', 'private'], true)) {
            throw new \InvalidArgumentException('Visibility is public, limited or private.');
        }

        return Organization::fromArray($this->json('POST', '/orgs', ['username' => $name, 'full_name' => $fullName ?? $name, 'visibility' => $visibility]));
    }

    /** @return list<Repository> GET /orgs/{org}/repos, every page */
    public function repositories(string $org): array
    {
        return array_map(Repository::fromArray(...), $this->all('/orgs/'.self::segment($org).'/repos'));
    }

    /**
     * GET /orgs: the organizations this client may see without being a member. That means public ones, plus
     * "limited" ones when signed in. Unlike organizations(), it needs no admin token and no membership: it is how
     * one forge (or an anonymous reader) learns what another forge holds.
     * A forge that requires sign-in for everything (REQUIRE_SIGNIN_VIEW) answers an anonymous client with 403.
     *
     * @param int|null $max stop after this many; a large public forge has thousands
     *
     * @return list<Organization>
     */
    public function publicOrganizations(?int $max = null): array
    {
        return array_map(Organization::fromArray(...), $this->all('/orgs', max: $max));
    }

    /**
     * GET /repos/search: repositories visible to this client whose name (or description, or topics) matches.
     * Pass $max on a forge you do not run: an empty query lists every public repository.
     *
     * @param string      $query              text to match; empty matches all
     * @param bool        $topic              match $query against topics only, such as "symfony-bundle"
     * @param bool        $includeDescription also match descriptions
     * @param bool|null   $archived           true or false to filter; null for both
     * @param string|null $sort               alpha, created, updated, size, git_size, lfs_size, stars, forks or id
     * @param string|null $order              asc or desc
     * @param int|null    $max                stop after this many
     *
     * @return list<Repository>
     */
    public function searchRepositories(string $query = '', bool $topic = false, bool $includeDescription = false, ?bool $archived = null, ?string $sort = null, ?string $order = null, ?int $max = null): array
    {
        if (null !== $order && !in_array($order, ['asc', 'desc'], true)) {
            throw new \InvalidArgumentException('Order is asc or desc.');
        }
        $params = array_filter(['q' => $query, 'topic' => $topic, 'includeDesc' => $includeDescription, 'sort' => $sort, 'order' => $order],
            static fn ($v): bool => null !== $v && '' !== $v && false !== $v);
        if (null !== $archived) {
            $params['archived'] = $archived;
        }

        return array_map(Repository::fromArray(...), $this->all('/repos/search', array_map(static fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, $params), 'data', $max));
    }

    /** @return list<Repository> GET /user/repos: the token owner's own and collaborative repositories */
    public function userRepositories(): array
    {
        return array_map(Repository::fromArray(...), $this->all('/user/repos'));
    }

    public function repository(string $owner, string $name): ?Repository
    {
        return $this->find(fn (): Repository => Repository::fromArray($this->json('GET', $this->repo($owner, $name))));
    }

    /** POST /orgs/{org}/repos: a new, empty repository. */
    public function createRepository(string $org, string $name, bool $private = true, string $defaultBranch = 'main', ?string $description = null): Repository
    {
        return Repository::fromArray($this->json('POST', '/orgs/'.self::segment($org).'/repos', array_filter([
            'name' => $name, 'private' => $private, 'default_branch' => $defaultBranch, 'description' => $description,
        ], static fn ($v): bool => null !== $v)));
    }

    /**
     * PATCH /repos/{owner}/{repo}, such as ['archived' => true] or ['default_branch' => 'archive'].
     *
     * @param array<string, mixed> $changes
     */
    public function editRepository(string $owner, string $name, array $changes): Repository
    {
        return Repository::fromArray($this->json('PATCH', $this->repo($owner, $name), $changes));
    }

    public function branch(string $owner, string $repo, string $branch): ?Branch
    {
        return $this->find(fn (): Branch => Branch::fromArray($this->json('GET', $this->repo($owner, $repo).'/branches/'.self::segment($branch))));
    }

    /** @return list<Branch> */
    public function branches(string $owner, string $repo): array
    {
        return array_map(Branch::fromArray(...), $this->all($this->repo($owner, $repo).'/branches'));
    }

    /** GET /repos/{owner}/{repo}/raw/{path}: a file's bytes at a ref (default branch when null), or null when absent. */
    public function file(string $owner, string $repo, string $path, ?string $ref = null): ?string
    {
        $path = implode('/', array_map(self::segment(...), explode('/', ltrim($path, '/'))));

        return $this->find(fn (): string => (string) $this->send('GET', $this->repo($owner, $repo).'/raw/'.$path, query: null === $ref ? [] : ['ref' => $ref])->getBody());
    }

    /** @return list<array<string, mixed>> GET /repos/{owner}/{repo}/branch_protections */
    public function branchProtections(string $owner, string $repo): array
    {
        return array_values($this->json('GET', $this->repo($owner, $repo).'/branch_protections'));
    }

    /**
     * POST, or PATCH when a rule of that name exists: /repos/{owner}/{repo}/branch_protections[/{name}].
     *
     * @param array<string, mixed> $rule Forgejo's CreateBranchProtectionOption fields, such as enable_push_whitelist
     *
     * @return array<string, mixed>
     */
    public function protectBranch(string $owner, string $repo, string $ruleName, array $rule): array
    {
        $existing = array_column($this->branchProtections($owner, $repo), null, 'rule_name');

        return isset($existing[$ruleName])
            ? $this->json('PATCH', $this->repo($owner, $repo).'/branch_protections/'.self::segment($ruleName), $rule)
            : $this->json('POST', $this->repo($owner, $repo).'/branch_protections', ['rule_name' => $ruleName] + $rule);
    }

    /** @return list<array<string, mixed>> GET /orgs/{org}/hooks */
    public function organizationHooks(string $org): array
    {
        return $this->all('/orgs/'.self::segment($org).'/hooks');
    }

    /**
     * POST /orgs/{org}/hooks: a JSON webhook signed with $secret (see {@see Webhook::verify()}).
     *
     * @param list<string> $events such as ['push'] or ['push', 'issues']
     *
     * @return array<string, mixed>
     */
    public function createOrganizationHook(string $org, string $url, #[\SensitiveParameter] string $secret, array $events = ['push'], string $branchFilter = '*'): array
    {
        if ('' === $secret) {
            throw new \InvalidArgumentException('A webhook needs a secret, or anyone could forge its requests.');
        }

        return $this->json('POST', '/orgs/'.self::segment($org).'/hooks', ['type' => 'forgejo', 'active' => true, 'events' => $events,
            'branch_filter' => $branchFilter, 'config' => ['url' => $url, 'content_type' => 'json', 'secret' => $secret]]);
    }

    /**
     * Which LFS objects the server holds, through the LFS batch API's "download" operation. It returns download
     * actions without transferring anything. LFS authenticates with HTTP basic auth (username `token`), not the API
     * header.
     *
     * @param list<LfsObject> $objects
     */
    public function lfsAvailability(string $owner, string $repo, array $objects): LfsAvailability
    {
        $present = $missing = [];
        foreach (array_chunk($objects, 100) as $chunk) {
            $request = $this->requests->createRequest('POST', $this->baseUri.'/'.self::segment($owner).'/'.self::segment($repo).'.git/info/lfs/objects/batch')
                ->withHeader('Accept', 'application/vnd.git-lfs+json')
                ->withHeader('Content-Type', 'application/vnd.git-lfs+json')
                ->withBody($this->streams->createStream(json_encode(['operation' => 'download', 'transfers' => ['basic'],
                    'objects' => array_map(static fn (LfsObject $o): array => ['oid' => $o->oid, 'size' => $o->size], $chunk)], JSON_THROW_ON_ERROR)));
            if ($this->hasToken()) {
                $request = $request->withHeader('Authorization', 'Basic '.base64_encode('token:'.$this->token));
            }
            $data = $this->decode($this->check($request, $this->http->sendRequest($request)));
            foreach ((array) ($data['objects'] ?? []) as $o) {
                isset($o['actions']) && !isset($o['error']) ? $present[] = (string) $o['oid'] : $missing[] = (string) $o['oid'];
            }
        }

        return new LfsAvailability($present, $missing);
    }

    /** @return list<array<string, mixed>> */
    /**
     * Read a list to the end, or to $max items.
     *
     * @param array<string, string|int|bool> $query    extra parameters, sent with every page
     * @param string|null                    $envelope the key holding the list when the endpoint wraps it ({"ok":true,"data":[...]})
     *
     * @return list<array<string, mixed>>
     */
    private function all(string $path, array $query = [], ?string $envelope = null, ?int $max = null): array
    {
        $rows = [];
        for ($page = 1;; ++$page) {
            $response = $this->send('GET', $path, query: $query + ['limit' => $this->pageSize, 'page' => $page]);
            $batch = $this->decode($response);
            $batch = null === $envelope ? $batch : ($batch[$envelope] ?? null);
            if (!is_array($batch) || !array_is_list($batch)) {
                throw new ForgejoException("Forgejo GET $path did not return a list.");
            }
            array_push($rows, ...$batch);
            $total = $response->getHeaderLine('X-Total-Count');
            if (null !== $max && count($rows) >= $max) {
                return array_slice($rows, 0, $max);
            }
            if (count($batch) < $this->pageSize || ('' !== $total && count($rows) >= (int) $total) || $page >= 1000) {
                return $rows;
            }
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $lookup
     *
     * @return T|null
     */
    private function find(callable $lookup): mixed
    {
        try {
            return $lookup();
        } catch (NotFoundException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<mixed>
     */
    private function json(string $method, string $path, ?array $body = null): array
    {
        $response = $this->send($method, $path, $body);

        return 204 === $response->getStatusCode() ? [] : $this->decode($response);
    }

    /**
     * @param array<string, mixed>|null      $body
     * @param array<string, string|int|bool> $query
     */
    private function send(string $method, string $path, ?array $body = null, array $query = []): ResponseInterface
    {
        $request = $this->requests->createRequest($method, $this->baseUri.'/api/v1'.$path.([] === $query ? '' : '?'.http_build_query($query)))
            ->withHeader('Accept', 'application/json');
        if ($this->hasToken()) {
            $request = $request->withHeader('Authorization', 'token '.$this->token);
        }
        if (null !== $body) {
            $request = $request->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams->createStream(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        }

        return $this->check($request, $this->http->sendRequest($request));
    }

    private function check(RequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $status = $response->getStatusCode();
        if ($status < 400) {
            return $response;
        }
        $path = $request->getUri()->getPath();
        $body = substr((string) $response->getBody(), 0, 2000);

        throw match (true) {
            401 === $status, 403 === $status => new AuthenticationException($status, $request->getMethod(), $path, $body),
            404 === $status => new NotFoundException($status, $request->getMethod(), $path, $body),
            default => new ApiException($status, $request->getMethod(), $path, $body),
        };
    }

    /** @return array<mixed> */
    private function decode(ResponseInterface $response): array
    {
        $data = json_decode((string) $response->getBody(), true);
        if (!is_array($data)) {
            throw new ForgejoException(sprintf('Forgejo returned a %d response that is not JSON.', $response->getStatusCode()));
        }

        return $data;
    }

    private function repo(string $owner, string $name): string
    {
        return '/repos/'.self::segment($owner).'/'.self::segment($name);
    }

    private static function segment(string $part): string
    {
        if ('' === $part || '.' === $part || '..' === $part) {
            throw new \InvalidArgumentException('Empty or relative path segment.');
        }

        return rawurlencode($part);
    }
}
