<?php

declare(strict_types=1);

namespace Survos\Forgejo\Tests;

use PHPUnit\Framework\TestCase;
use Survos\Forgejo\Exception\AuthenticationException;
use Survos\Forgejo\ForgejoClient;
use Survos\Forgejo\Model\LfsObject;
use Survos\Forgejo\Webhook;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ForgejoClientTest extends TestCase
{
    private const string TOKEN = 's3cret-token';

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    private array $calls = [];

    /** @param callable(string, string, array<string, string>): MockResponse $answer */
    private function forge(callable $answer, int $pageSize = 50, ?string $token = self::TOKEN): ForgejoClient
    {
        $mock = new MockHttpClient(function (string $method, string $url, array $options) use ($answer): MockResponse {
            $headers = [];
            foreach ($options['headers'] as $line) {
                [$name, $value] = explode(': ', $line, 2);
                $headers[strtolower($name)] = $value;
            }
            $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => (string) ($options['body'] ?? '')];

            return $answer($method, $url, $headers);
        });

        return new ForgejoClient(new Psr18Client($mock), 'https://forge.test/api/v1/', $token, pageSize: $pageSize);
    }

    public function testPagesWithLimitAndTotalCountWithoutFollowingLink(): void
    {
        $orgs = [['username' => 'bard'], ['username' => 'cheztac'], ['username' => 'kpa']];
        $forge = $this->forge(static function (string $method, string $url) use ($orgs): MockResponse {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            if (str_ends_with((string) parse_url($url, PHP_URL_PATH), '/user')) {
                return new MockResponse('{"id":1,"login":"tac","is_admin":true}');
            }

            return new MockResponse(json_encode(array_slice($orgs, ((int) $q['page'] - 1) * (int) $q['limit'], (int) $q['limit'])), ['response_headers' => [
                'X-Total-Count' => '3', 'Link' => '<http://localhost:3300/api/v1/admin/orgs?page=2>; rel="next"',
            ]]);
        }, pageSize: 2);

        self::assertSame(['bard', 'cheztac', 'kpa'], array_map(static fn ($o) => $o->name, $forge->organizations()));
        self::assertSame([
            'https://forge.test/api/v1/user',
            'https://forge.test/api/v1/admin/orgs?limit=2&page=1',
            'https://forge.test/api/v1/admin/orgs?limit=2&page=2',
        ], array_column($this->calls, 'url'), 'stops at X-Total-Count and never calls the Link host');
        self::assertSame('token '.self::TOKEN, $this->calls[1]['headers']['authorization']);
    }

    public function testMembersListTheirOwnOrganizations(): void
    {
        $forge = $this->forge(static fn (): MockResponse => new MockResponse('[]'));
        $forge->organizations(admin: false);
        self::assertSame('https://forge.test/api/v1/user/orgs?limit=50&page=1', $this->calls[0]['url']);
    }

    public function testLookupsReturnNullOn404AndErrorsNeverCarryTheToken(): void
    {
        $forge = $this->forge(static fn (string $m, string $url): MockResponse => str_contains($url, '/repos/')
            ? new MockResponse('{"message":"not found"}', ['http_code' => 404])
            : new MockResponse('{"message":"token is required"}', ['http_code' => 401]));

        self::assertNull($forge->repository('bard', 'missing'));
        self::assertNull($forge->branch('bard', 'missing', 'main'));
        self::assertNull($forge->file('bard', 'missing', 'production.json', 'main'));
        try {
            $forge->currentUser();
            self::fail('401 must throw');
        } catch (AuthenticationException $e) {
            self::assertSame(401, $e->status);
            self::assertStringContainsString('token is required', $e->getMessage());
            self::assertStringNotContainsString(self::TOKEN, $e->getMessage().$e->body);
        }
    }

    public function testRepositoryBranchAndFile(): void
    {
        $forge = $this->forge(static fn (string $m, string $url): MockResponse => match (true) {
            str_contains($url, '/branches/') => new MockResponse('{"name":"main","commit":{"id":"abc123"},"protected":true}'),
            str_contains($url, '/raw/') => new MockResponse('{"id":"twins"}'),
            default => new MockResponse('{"id":7,"full_name":"bard/twins","private":true,"archived":false,"empty":false,"default_branch":"main","updated_at":"2026-12-27T18:48:16-05:00"}'),
        });

        $repo = $forge->repository('bard', 'twins');
        self::assertSame('bard/twins', $repo?->fullName());
        self::assertSame('abc123', $forge->branch('bard', 'twins', 'main')?->commit);
        self::assertSame('{"id":"twins"}', $forge->file('bard', 'twins', 'production.json', 'main'));
        self::assertSame('https://forge.test/api/v1/repos/bard/twins/raw/production.json?ref=main', $this->calls[2]['url']);
    }

    public function testWritesSendJsonBodies(): void
    {
        $forge = $this->forge(static fn (string $m, string $url): MockResponse => match (true) {
            'GET' === $m => new MockResponse('[{"rule_name":"main"}]'),
            str_contains($url, '/hooks') => new MockResponse('{"id":1}', ['http_code' => 201]),
            str_contains($url, '/repos/bard/twins') => new MockResponse('{"full_name":"bard/twins","archived":true,"default_branch":"archive"}'),
            default => new MockResponse('{"id":2,"full_name":"rutado/capitol","default_branch":"main"}', ['http_code' => 201]),
        });

        $forge->createRepository('rutado', 'capitol');
        self::assertSame(['name' => 'capitol', 'private' => true, 'default_branch' => 'main'], json_decode($this->calls[0]['body'], true));
        self::assertTrue($forge->editRepository('bard', 'twins', ['archived' => true])->archived);
        $forge->protectBranch('bard', 'twins', 'main', ['enable_push' => true]);
        self::assertSame(['GET', 'PATCH'], [$this->calls[2]['method'], $this->calls[3]['method']], 'an existing rule is updated, not duplicated');
        $forge->createOrganizationHook('bard', 'https://rph.test/forge/hook', 'hook-secret');
        self::assertSame('hook-secret', json_decode($this->calls[4]['body'], true)['config']['secret']);

        $this->expectException(\InvalidArgumentException::class);
        $forge->createOrganizationHook('bard', 'https://rph.test/forge/hook', '');
    }

    public function testLfsAvailabilityUsesBasicAuthAndDownloadsNothing(): void
    {
        $a = str_repeat('a', 64);
        $b = str_repeat('b', 64);
        $forge = $this->forge(static fn (): MockResponse => new MockResponse(json_encode(['objects' => [
            ['oid' => $a, 'size' => 1, 'actions' => ['download' => ['href' => 'https://forge.test/x']]],
            ['oid' => $b, 'size' => 2, 'error' => ['code' => 404, 'message' => 'Not Found']],
        ]])));

        $lfs = $forge->lfsAvailability('kpa', 'song', [new LfsObject($a, 1), new LfsObject($b, 2)]);
        self::assertSame([$a], $lfs->present);
        self::assertSame([$b], $lfs->missing);
        self::assertFalse($lfs->complete());
        self::assertSame('https://forge.test/kpa/song.git/info/lfs/objects/batch', $this->calls[0]['url']);
        self::assertSame('Basic '.base64_encode('token:'.self::TOKEN), $this->calls[0]['headers']['authorization']);
        self::assertSame('download', json_decode($this->calls[0]['body'], true)['operation']);
    }

    public function testPublicOrganizationsAndRepositorySearch(): void
    {
        $forge = $this->forge(static function (string $m, string $url): MockResponse {
            if (str_contains($url, '/repos/search')) {
                return new MockResponse('{"ok":true,"data":[{"full_name":"museado/rapp-cemeteries"},{"full_name":"museado/ra-016"},{"full_name":"museado/rappahannock-service"}]}', ['response_headers' => ['X-Total-Count' => '9']]);
            }

            return new MockResponse('[{"username":"bard"},{"username":"museado"}]');
        }, pageSize: 3, token: null);

        self::assertSame(['bard', 'museado'], array_map(static fn ($o) => $o->name, $forge->publicOrganizations()));
        self::assertSame(['museado/rapp-cemeteries', 'museado/ra-016'], array_map(static fn ($r) => $r->fullName(), $forge->searchRepositories('rapp', topic: true, archived: false, sort: 'updated', order: 'desc', max: 2)));
        self::assertSame('https://forge.test/api/v1/orgs?limit=3&page=1', $this->calls[0]['url']);
        self::assertSame('https://forge.test/api/v1/repos/search?q=rapp&topic=true&sort=updated&order=desc&archived=false&limit=3&page=1', $this->calls[1]['url']);
        self::assertCount(2, $this->calls, 'max stops paging');
        self::assertArrayNotHasKey('authorization', $this->calls[0]['headers'], 'anonymous reads send no token');
    }

    public function testRejectsUnsafePathSegments(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->forge(static fn (): MockResponse => new MockResponse('{}'))->repository('..', 'x');
    }

    public function testWebhookSignatures(): void
    {
        $body = '{"ref":"refs/heads/main"}';
        $headers = ['X-Forgejo-Signature' => [Webhook::sign($body, 'k')], 'X-Forgejo-Event' => ['push']];

        self::assertTrue(Webhook::verify($body, Webhook::signature($headers), 'k'));
        self::assertSame('push', Webhook::event($headers));
        self::assertTrue(Webhook::verify($body, Webhook::signature(['x-gitea-signature' => Webhook::sign($body, 'k')]), 'k'));
        self::assertFalse(Webhook::verify($body.' ', Webhook::signature($headers), 'k'));
        self::assertFalse(Webhook::verify($body, Webhook::signature($headers), ''), 'no secret, no trust');
        self::assertFalse(Webhook::verify($body, null, 'k'));
    }
}
