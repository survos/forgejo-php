# survos/forgejo-php

A PHP client for the [Forgejo](https://forgejo.org) REST API (v1, shared with Gitea). It covers organizations,
repositories, branches, raw files, branch protection, organization webhooks and LFS availability.

- **Any PSR-18 HTTP client.** Symfony HttpClient is the reference. `ForgejoClient::create()` finds an installed one.
- **Typed models and errors.** `Repository`, `Branch`, `Organization`, `User` and `LfsAvailability`, plus
  `AuthenticationException` (401 and 403), `NotFoundException` and `ApiException`. Messages never contain the token.
- **Paging done right.** Lists are read to the end with Forgejo's `limit` and `page` parameters and its
  `X-Total-Count` header. The client never follows `Link`, which Forgejo builds from its configured `ROOT_URL`. That
  URL can name a different host than the one you reached, such as `localhost` behind a proxy.
- **Webhook signatures.** `Webhook::verify()` checks `X-Forgejo-Signature` (or `X-Gitea-Signature`) in constant
  time and refuses an empty secret.

For Symfony connections from environment variables, response caching and a `forgejo:status` command, see
[survos/forgejo-bundle](https://github.com/survos/forgejo-bundle).

```bash
composer require survos/forgejo-php symfony/http-client nyholm/psr7
```

## Quick start

```php
use Survos\Forgejo\ForgejoClient;

$forge = ForgejoClient::create('https://forge.example.com', $_ENV['FORGE_TOKEN']);

foreach ($forge->repositories('bard') as $repo) {
    $head = $forge->branch($repo->owner, $repo->name, $repo->defaultBranch)?->commit;
    echo $repo->fullName(), ' ', $head ?? '(empty)', PHP_EOL;
}

$manifest = $forge->file('bard', 'twins', 'production.json', ref: 'main');   // bytes, or null when absent
```

Single-resource lookups return `null` on 404. On Forgejo a 404 also covers a private resource the token cannot
see, so read `null` as "absent or hidden".

## Organizations and repositories

```php
$forge->organizations();               // every organization for a site admin, otherwise the user's own
$forge->createOrganization('rutado', 'Rutado', visibility: 'private');
$forge->createRepository('rutado', 'desmoines-iowa-state-capitol', private: true, defaultBranch: 'main');
$forge->editRepository('cheztac', 'xmas-facing-west', ['default_branch' => 'archive', 'archived' => true]);
$forge->protectBranch('rutado', 'desmoines-iowa-state-capitol', 'main', ['enable_push' => true, 'enable_push_whitelist' => true, 'push_whitelist_teams' => ['Owners']]);
$forge->createOrganizationHook('rutado', 'https://app.example.com/forge/hook', $secret, events: ['push']);
```

`protectBranch()` updates a rule that exists and creates it otherwise. Repository `empty` is Forgejo's own flag.
It can stay `true` for a while after the first push into a repository created empty, so ask `branch()` when the
answer matters.

## Discovering what a forge holds

```php
$forge->publicOrganizations();                           // GET /orgs: no admin token or membership needed
$forge->searchRepositories('rapp', max: 20);             // GET /repos/search on names
$forge->searchRepositories('symfony-bundle', topic: true, sort: 'updated', order: 'desc', max: 100);
```

Both return what the client may see: public items anonymously, plus private ones the token can read. A forge
that requires sign-in for everything (`REQUIRE_SIGNIN_VIEW`) answers anonymous reads with 403. Pass `max` on a
forge you do not run: an empty search lists every public repository there.

## LFS

```php
use Survos\Forgejo\Model\LfsObject;

$lfs = $forge->lfsAvailability('kpa', 'song', [new LfsObject($oid, $size)]);   // from `git lfs ls-files --json`
$lfs->complete();   // false when any object is missing
$lfs->missing;      // their oids
```

This uses the LFS batch API's `download` operation, which answers with download links and transfers nothing. LFS
authenticates with HTTP basic auth: the client sends username `token` and the access token as the password.

## Webhooks

```php
use Survos\Forgejo\Webhook;

if (!Webhook::verify($request->getContent(), Webhook::signature($request->headers->all()), $secret)) {
    return new Response('', 403);
}
$event = Webhook::event($request->headers->all());   // push, issues, …
```
