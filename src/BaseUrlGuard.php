<?php

declare(strict_types=1);

namespace IndianOpinion\MetaWriter;

/**
 * Decides whether the generic provider's base URL may receive requests
 * (issue #26). The API key travels with every request, so the default is
 * public addresses only, over https. A private, loopback, link-local or
 * reserved address, given as a literal or reached through a host name that
 * resolves to one, is refused unless the site owner opts in with the
 * META_WRITER_ALLOW_LOCAL_BASE_URL constant (or the
 * meta_writer_allow_local_base_url filter). With the opt-in, plain http is
 * also allowed, but only to a local or private address.
 *
 * The check runs when the setting is saved and again each time the client
 * is built. It cannot stop a host name whose DNS answer changes between the
 * check and the request; requests never follow redirects.
 */
final class BaseUrlGuard
{
    public const CONSTANT = 'META_WRITER_ALLOW_LOCAL_BASE_URL';

    public const OK = '';
    public const MALFORMED = 'malformed';
    public const PLAIN_HTTP = 'plain_http';
    public const LOCAL = 'local';
    public const UNRESOLVED = 'unresolved';

    /** @var (\Closure(string): list<string>)|null */
    private static ?\Closure $resolver = null;

    /**
     * Replace DNS resolution (for tests). Null restores the default.
     *
     * @param (\Closure(string): list<string>)|null $resolver
     */
    public static function resolveWith(?\Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    public static function allowLocal(): bool
    {
        $default = defined(self::CONSTANT) && constant(self::CONSTANT) === true;

        return apply_filters('meta_writer_allow_local_base_url', $default) === true;
    }

    /** One of the class constants; OK (empty string) when the URL may be used. */
    public static function check(string $url): string
    {
        if (preg_match('#^https?://[^\s]+$#i', $url) !== 1) {
            return self::MALFORMED;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return self::MALFORMED;
        }
        $host = strtolower(trim($parts['host'], '[]'));
        $https = strtolower($parts['scheme']) === 'https';
        $allowLocal = self::allowLocal();

        $ips = self::addresses($host);
        if ($ips === []) {
            return self::UNRESOLVED;
        }
        $local = false;
        foreach ($ips as $ip) {
            if (!self::isPublic($ip)) {
                $local = true;
            }
        }
        if ($local && !$allowLocal) {
            return self::LOCAL;
        }
        if (!$https && !$local) {
            // The key never crosses a network in clear text.
            return self::PLAIN_HTTP;
        }
        if (!$https && !$allowLocal) {
            return self::LOCAL;
        }

        return self::OK;
    }

    public static function message(string $reason): string
    {
        return match ($reason) {
            self::PLAIN_HTTP => 'base_url must be an https URL (plain http only to a local address, with META_WRITER_ALLOW_LOCAL_BASE_URL), because the API key travels with every request.',
            self::LOCAL => 'base_url points at a private, loopback or link-local address. A self-hosted model on the local network needs define(\'META_WRITER_ALLOW_LOCAL_BASE_URL\', true); in wp-config.php.',
            self::UNRESOLVED => 'base_url: the host name does not resolve, so the address cannot be checked.',
            default => 'base_url must be an http or https URL.',
        };
    }

    /** @return list<string> */
    private static function addresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return ['127.0.0.1'];
        }
        if (self::$resolver !== null) {
            return array_values(array_filter((self::$resolver)($host), static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false));
        }
        $ips = [];
        $v4 = gethostbynamel($host);
        if (is_array($v4)) {
            $ips = $v4;
        }
        if (function_exists('dns_get_record')) {
            // A failed lookup raises a warning; it means "no AAAA records" here.
            set_error_handler(static fn (): bool => true);
            try {
                $v6 = dns_get_record($host, DNS_AAAA);
            } finally {
                restore_error_handler();
            }
            foreach (is_array($v6) ? $v6 : [] as $record) {
                if (is_array($record) && isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_filter($ips, static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false));
    }

    /** True for a globally routable address; false for private, loopback, link-local, shared or reserved ranges. */
    public static function isPublic(string $ip): bool
    {
        // An IPv4 address written as IPv6 (::ffff:a.b.c.d) is judged as IPv4.
        $packed = inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $ip = (string) inet_ntop(substr($packed, 12));
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $n = (int) ip2long($ip);
            // Shared address space 100.64.0.0/10 (carrier-grade NAT) and
            // multicast 224.0.0.0/4, which the reserved-range flag leaves out.
            if (($n & 0xFFC00000) === (100 << 24 | 64 << 16) || ($n >> 28) === 0xE) {
                return false;
            }
        }

        return true;
    }
}
