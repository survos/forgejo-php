<?php

declare(strict_types=1);

namespace Survos\Forgejo;

/**
 * Verify a Forgejo (or Gitea) webhook. Forgejo signs the raw body with HMAC-SHA256 under the hook's secret and sends
 * the hex digest as X-Forgejo-Signature (Gitea: X-Gitea-Signature); the event name comes as X-Forgejo-Event.
 *
 *     if (!Webhook::verify($request->getContent(), Webhook::signature($request->headers->all()), $secret)) { 403 }
 */
final class Webhook
{
    public const array SIGNATURE_HEADERS = ['x-forgejo-signature', 'x-gitea-signature'];
    public const array EVENT_HEADERS = ['x-forgejo-event', 'x-gitea-event'];

    /** An empty secret or signature never verifies: an unsigned hook must not be mistaken for a signed one. */
    public static function verify(string $body, ?string $signature, #[\SensitiveParameter] ?string $secret): bool
    {
        if (null === $secret || '' === $secret || null === $signature || '' === $signature) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $body, $secret), strtolower(trim($signature)));
    }

    /** @param array<string, string|list<string|null>|null> $headers any casing, as Symfony's HeaderBag::all() or PSR-7 getHeaders() give them */
    public static function signature(array $headers): ?string
    {
        return self::header($headers, self::SIGNATURE_HEADERS);
    }

    /** @param array<string, string|list<string|null>|null> $headers */
    public static function event(array $headers): ?string
    {
        return self::header($headers, self::EVENT_HEADERS);
    }

    /** The signature header value for a body, for tests and for services that send Forgejo-shaped hooks. */
    public static function sign(string $body, #[\SensitiveParameter] string $secret): string
    {
        return hash_hmac('sha256', $body, $secret);
    }

    /**
     * @param array<string, string|list<string|null>|null> $headers
     * @param list<string>                                 $names
     */
    private static function header(array $headers, array $names): ?string
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        foreach ($names as $name) {
            $value = $headers[$name] ?? null;
            $value = is_array($value) ? ($value[0] ?? null) : $value;
            if (is_string($value) && '' !== $value) {
                return $value;
            }
        }

        return null;
    }
}
