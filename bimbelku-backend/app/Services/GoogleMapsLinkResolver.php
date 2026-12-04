<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class GoogleMapsLinkResolver
{
    public const MAX_REDIRECTS = 5;

    /**
     * Explicit allowlist of Google Maps hosts permitted for resolution.
     *
     * @var list<string>
     */
    public const ALLOWED_HOSTS = [
        'maps.app.goo.gl',
        'goo.gl',
        'maps.google.com',
        'www.google.com',
    ];

    /**
     * Resolve a Google Maps URL (including short links) into coordinates or a place search query.
     *
     * @return array{latitude: float|null, longitude: float|null, resolved_url: string, place_query: string|null}
     */
    public function resolve(string $rawUrl): array
    {
        $url = trim($rawUrl);
        $this->assertAllowedAndSafeUrl($url, checkDns: false);

        // If the submitted URL already carries explicit coordinates on a full Google Maps host,
        // extract them directly without making an unnecessary outbound request.
        $initialHost = mb_strtolower((string) parse_url($url, PHP_URL_HOST));
        if (in_array($initialHost, ['maps.google.com', 'www.google.com'], true)) {
            $directCoords = $this->extractCoordinates($url);
            if ($directCoords !== null) {
                return [
                    'latitude' => $directCoords['latitude'],
                    'longitude' => $directCoords['longitude'],
                    'resolved_url' => $url,
                    'place_query' => $this->extractPlaceQuery($url),
                ];
            }
        }

        $resolvedUrl = $this->followSafeRedirects($url);
        $coords = $this->extractCoordinates($resolvedUrl);
        $placeQuery = $this->extractPlaceQuery($resolvedUrl);

        if ($coords === null && $placeQuery === null) {
            throw ValidationException::withMessages([
                'url' => ['Koordinat tidak ditemukan dari tautan Google Maps tersebut. Pastikan tautan mengarah ke titik lokasi yang valid.'],
            ]);
        }

        return [
            'latitude' => $coords['latitude'] ?? null,
            'longitude' => $coords['longitude'] ?? null,
            'resolved_url' => $resolvedUrl,
            'place_query' => $placeQuery,
        ];
    }

    /**
     * Follow up to MAX_REDIRECTS HTTPS redirects, verifying every hop host and resolved IP.
     */
    protected function followSafeRedirects(string $startUrl): string
    {
        $currentUrl = $startUrl;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $this->assertAllowedAndSafeUrl($currentUrl, checkDns: true);

            try {
                $response = Http::withoutRedirecting()
                    ->timeout(5)
                    ->connectTimeout(3)
                    ->withHeaders([
                        'User-Agent' => 'BimbelKuMapResolver/1.0',
                        'Accept-Language' => 'id-ID,id;q=0.9,en;q=0.8',
                    ])
                    ->get($currentUrl);
            } catch (\Throwable $exception) {
                throw ValidationException::withMessages([
                    'url' => ['Tautan Google Maps tidak dapat diakses saat ini. Coba lagi atau pilih titik langsung di peta.'],
                ]);
            }

            $status = $response->status();
            if ($status >= 300 && $status < 400) {
                $location = trim((string) $response->header('Location'));
                if ($location === '') {
                    break;
                }

                if ($hop === self::MAX_REDIRECTS) {
                    throw ValidationException::withMessages([
                        'url' => ['Tautan Google Maps memiliki terlalu banyak pengalihan. Gunakan tautan lokasi yang lebih langsung.'],
                    ]);
                }

                $nextUrl = $this->resolveRedirectUrl($currentUrl, $location);
                $this->assertAllowedAndSafeUrl($nextUrl, checkDns: false);
                $currentUrl = $nextUrl;

                // Stop early as soon as a redirect target already exposes explicit coordinates.
                if ($this->extractCoordinates($currentUrl) !== null) {
                    return $currentUrl;
                }

                continue;
            }

            return $currentUrl;
        }

        return $currentUrl;
    }

    /**
     * Validate URL syntax, HTTPS scheme, allowlisted host, and SSRF IP guards.
     */
    protected function assertAllowedAndSafeUrl(string $url, bool $checkDns): void
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            throw ValidationException::withMessages([
                'url' => ['Format tautan Google Maps tidak valid.'],
            ]);
        }

        $scheme = mb_strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            throw ValidationException::withMessages([
                'url' => ['Tautan Google Maps harus menggunakan protokol HTTPS.'],
            ]);
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw ValidationException::withMessages([
                'url' => ['Tautan Google Maps tidak valid.'],
            ]);
        }

        $port = $parts['port'] ?? null;
        if ($port !== null && (int) $port !== 443) {
            throw ValidationException::withMessages([
                'url' => ['Tautan Google Maps tidak valid.'],
            ]);
        }

        $host = mb_strtolower(trim((string) ($parts['host'] ?? ''), '.'));
        if ($host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            throw ValidationException::withMessages([
                'url' => ['Hanya tautan resmi Google Maps yang diperbolehkan.'],
            ]);
        }

        if (! in_array($host, self::ALLOWED_HOSTS, true)) {
            throw ValidationException::withMessages([
                'url' => ['Hanya tautan resmi Google Maps (maps.app.goo.gl, goo.gl, maps.google.com, www.google.com) yang diperbolehkan.'],
            ]);
        }

        if ($checkDns) {
            $ips = $this->resolveHostIps($host);
            foreach ($ips as $ip) {
                if (! $this->isPublicIp($ip)) {
                    throw ValidationException::withMessages([
                        'url' => ['Tautan ditolak karena mengarah ke alamat jaringan yang tidak diperbolehkan.'],
                    ]);
                }
            }
        }
    }

    /**
     * Resolve A/AAAA records for SSRF verification.
     *
     * @return list<string>
     */
    protected function resolveHostIps(string $host): array
    {
        $ips = [];

        $ipv4 = @gethostbynamel($host);
        if (is_array($ipv4)) {
            foreach ($ipv4 as $ip) {
                if (is_string($ip) && $ip !== '') {
                    $ips[] = $ip;
                }
            }
        }

        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $record) {
                    if (is_string($record['ipv6'] ?? null) && $record['ipv6'] !== '') {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }

    protected function isPublicIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;
    }

    protected function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }

        $base = parse_url($baseUrl);
        if (! is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            return $location;
        }

        if (str_starts_with($location, '//')) {
            return $base['scheme'].':'.$location;
        }

        $origin = $base['scheme'].'://'.$base['host'];
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        return $origin.'/'.$location;
    }

    /**
     * Extract (latitude, longitude) from common Google Maps URL coordinate formats.
     *
     * @return array{latitude: float, longitude: float}|null
     */
    public function extractCoordinates(string $url): ?array
    {
        $decoded = rawurldecode($url);

        // 1. Place pin coordinates (!3dLAT!4dLNG) are more precise than viewport @LAT,LNG.
        if (preg_match('/!3d(-?\d+(?:\.\d+)?)!4d(-?\d+(?:\.\d+)?)/', $decoded, $matches) === 1) {
            $coords = $this->normalizeCoordinatePair((float) $matches[1], (float) $matches[2]);
            if ($coords !== null) {
                return $coords;
            }
        }

        // 2. Viewport/pin path coordinates (/@LAT,LNG,...).
        if (preg_match('/@(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)(?:[,\/?]|$)/', $decoded, $matches) === 1) {
            $coords = $this->normalizeCoordinatePair((float) $matches[1], (float) $matches[2]);
            if ($coords !== null) {
                return $coords;
            }
        }

        // 3. Query parameters (q=LAT,LNG, ll=LAT,LNG, query=LAT,LNG, center=LAT,LNG, destination=LAT,LNG).
        $queryString = (string) parse_url($url, PHP_URL_QUERY);
        if ($queryString !== '') {
            parse_str($queryString, $queryParams);
            foreach (['q', 'll', 'query', 'center', 'sll', 'destination'] as $param) {
                $value = $queryParams[$param] ?? null;
                if (! is_string($value)) {
                    continue;
                }
                if (preg_match('/^\s*(?:loc:)?(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*$/i', $value, $matches) === 1) {
                    $coords = $this->normalizeCoordinatePair((float) $matches[1], (float) $matches[2]);
                    if ($coords !== null) {
                        return $coords;
                    }
                }
            }
        }

        return null;
    }

    public function extractPlaceQuery(string $url): ?string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        if (preg_match('#/maps/(?:place|search)/([^/]+)#i', $path, $matches) === 1) {
            $candidate = trim(urldecode(str_replace('+', ' ', $matches[1])));
            if ($candidate !== '' && preg_match('/^-?\d+(?:\.\d+)?\s*,\s*-?\d+(?:\.\d+)?$/', $candidate) !== 1) {
                return $candidate;
            }
        }

        $queryString = (string) parse_url($url, PHP_URL_QUERY);
        if ($queryString !== '') {
            parse_str($queryString, $queryParams);
            foreach (['q', 'query'] as $param) {
                $value = $queryParams[$param] ?? null;
                if (! is_string($value)) {
                    continue;
                }
                $candidate = trim($value);
                if ($candidate !== '' && preg_match('/^(?:loc:)?-?\d+(?:\.\d+)?\s*,\s*-?\d+(?:\.\d+)?$/i', $candidate) !== 1) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * @return array{latitude: float, longitude: float}|null
     */
    private function normalizeCoordinatePair(float $lat, float $lng): ?array
    {
        if (! is_finite($lat) || ! is_finite($lng)) {
            return null;
        }
        if ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
            return null;
        }

        return [
            'latitude' => round($lat, 7),
            'longitude' => round($lng, 7),
        ];
    }
}
