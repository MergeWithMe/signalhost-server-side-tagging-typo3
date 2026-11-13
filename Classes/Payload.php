<?php

declare(strict_types=1);

namespace Signalhost\ServerSideTagging;

/**
 * The install payload of the SignalHost site API, read in this ONE place.
 *
 * A payload that does not validate (another apiVersion, a bad host or loader
 * path) is null and never replaces the last good one.
 */
final class Payload
{
    /**
     * Normalizes an API answer into the stored payload, or null.
     *
     * @param mixed $data The decoded `payload` of a token or sync answer.
     * @param string $apiBase The SignalHost base URL, the only host a dashboard link may point at.
     * @return array<string, mixed>|null
     */
    public static function normalize(mixed $data, string $apiBase): ?array
    {
        if (!is_array($data) || (int)($data['apiVersion'] ?? 0) !== 1) {
            return null;
        }
        $install = self::arr($data['install'] ?? null);
        $host = Validate::host($install['host'] ?? null);
        $path = Validate::loaderPath($install['loaderPath'] ?? null);
        if ($host === null || $path === null) {
            return null;
        }
        $container = self::arr($data['container'] ?? null);
        $domain = self::arr($data['customDomain'] ?? null);
        $diag = self::arr($data['diagnostics'] ?? null);
        $account = self::arr($data['account'] ?? null);
        $known = array_values(array_unique(array_filter(array_map(
            [Validate::class, 'host'],
            self::arr($install['knownHosts'] ?? null)
        ))));

        return [
            'host' => $host,
            'loader_path' => $path,
            'ready' => !empty($install['ready']),
            'done' => !empty($install['done']),
            'known_hosts' => $known,
            'container_name' => self::text($container['name'] ?? '', 120),
            'status' => self::text($container['status'] ?? '', 20),
            'over_quota' => !empty($container['overQuota']),
            'measurement_id' => Validate::googleId($container['measurementId'] ?? null),
            'gtm_public_id' => Validate::googleId($container['gtmWebPublicId'] ?? null),
            'adopted' => !empty($container['webContainerAdopted']),
            'dashboard_url' => self::signalhostUrl($container['dashboardUrl'] ?? '', $apiBase),
            'domain' => Validate::host($domain['domain'] ?? null),
            'domain_status' => self::text($domain['status'] ?? 'none', 20),
            'hits_7d' => max(0, (int)($diag['siteHits7d'] ?? 0)),
            'email_hint' => self::text($account['emailHint'] ?? '', 120),
            'refresh_after' => min(86400, max(60, (int)($data['refreshAfterSeconds'] ?? 3600))),
        ];
    }

    /**
     * @return array<mixed>
     */
    private static function arr(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * Plain text: no tags, no control characters, at most $length characters.
     */
    private static function text(mixed $value, int $length): string
    {
        if (!is_string($value)) {
            return '';
        }
        $clean = trim(preg_replace('/[[:cntrl:]]+/u', ' ', strip_tags($value)) ?? '');
        return mb_substr($clean, 0, $length);
    }

    /**
     * A link into SignalHost, only ever on SignalHost's own host.
     */
    private static function signalhostUrl(mixed $value, string $apiBase): string
    {
        $base = rtrim($apiBase, '/');
        if (is_string($value) && filter_var($value, FILTER_VALIDATE_URL)
            && parse_url($value, PHP_URL_HOST) === parse_url($base, PHP_URL_HOST)
            && in_array(parse_url($value, PHP_URL_SCHEME), ['https', 'http'], true)
        ) {
            return $value;
        }
        return $base . '/app/containers';
    }
}
