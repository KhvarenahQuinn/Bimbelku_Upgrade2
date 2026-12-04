<?php

namespace Tests\Feature;

use App\Services\GoogleMapsLinkResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MapsLinkResolverTest extends TestCase
{
    use RefreshDatabase;

    private function bindResolverWithIps(array $ips): void
    {
        $this->app->bind(GoogleMapsLinkResolver::class, fn () => new class($ips) extends GoogleMapsLinkResolver
        {
            /** @param list<string> $ips */
            public function __construct(private readonly array $ips) {}

            protected function resolveHostIps(string $host): array
            {
                return $this->ips;
            }
        });
    }

    public function test_extracts_coordinates_from_expanded_google_maps_urls(): void
    {
        // 1. Place URL with both @viewport and !3d!4d pin coordinates (!3d!4d takes precedence).
        $this->postJson('/api/public/resolve-maps-link', [
            'url' => 'https://www.google.com/maps/place/Tugu+Yogyakarta/@-7.782889,110.367083,17z/data=!3m1!4b1!4m6!3m5!1s0x0:0x0!8m2!3d-7.7829218!4d110.3670757!16s%2Fg%2F123',
        ])->assertOk()
            ->assertJson([
                'latitude' => -7.7829218,
                'longitude' => 110.3670757,
                'place_query' => 'Tugu Yogyakarta',
            ]);

        // 2. Viewport @lat,lng URL.
        $this->postJson('/api/public/resolve-maps-link', [
            'url' => 'https://www.google.com/maps/@-7.79558,110.36949,17z',
        ])->assertOk()
            ->assertJson([
                'latitude' => -7.79558,
                'longitude' => 110.36949,
            ]);

        // 3. Query q=lat,lng and ll=lat,lng formats.
        $this->postJson('/api/public/resolve-maps-link', [
            'url' => 'https://maps.google.com/?q=-6.2088,106.8456',
        ])->assertOk()
            ->assertJson([
                'latitude' => -6.2088,
                'longitude' => 106.8456,
            ]);

        $this->postJson('/api/public/resolve-maps-link', [
            'url' => 'https://maps.google.com/?ll=-6.9175,107.6191',
        ])->assertOk()
            ->assertJson([
                'latitude' => -6.9175,
                'longitude' => 107.6191,
            ]);
    }

    public function test_follows_google_maps_short_link_redirects_and_returns_coordinates_or_place_query(): void
    {
        $this->bindResolverWithIps(['142.250.190.14']);

        Http::fake([
            'https://maps.app.goo.gl/yogya123' => Http::response('', 302, [
                'Location' => 'https://www.google.com/maps/place/Alun-Alun+Kidul/@-7.8118,110.3632,17z',
            ]),
            'https://maps.app.goo.gl/placeonly' => Http::response('', 302, [
                'Location' => 'https://www.google.com/maps/place/Stasiun+Tugu+Yogyakarta',
            ]),
            'https://www.google.com/maps/place/Stasiun+Tugu+Yogyakarta' => Http::response('<html></html>', 200),
        ]);

        $this->postJson('/api/public/resolve-maps-link', [
            'url' => 'https://maps.app.goo.gl/yogya123',
        ])->assertOk()
            ->assertJson([
                'latitude' => -7.8118,
                'longitude' => 110.3632,
                'place_query' => 'Alun-Alun Kidul',
            ]);

        $this->postJson('/api/public/resolve-maps-link', [
            'url' => 'https://maps.app.goo.gl/placeonly',
        ])->assertOk()
            ->assertJson([
                'latitude' => null,
                'longitude' => null,
                'place_query' => 'Stasiun Tugu Yogyakarta',
            ]);
    }

    public function test_rejects_non_google_hosts_private_ips_and_unsafe_redirects_with_422(): void
    {
        $unsafeUrls = [
            'https://evil.example.com/maps/@-7.79,110.36,15z',
            'https://127.0.0.1/maps/@-7.79,110.36,15z',
            'https://169.254.169.254/latest/meta-data/',
            'https://10.0.0.1/internal',
            'http://maps.google.com/?q=-7.79,110.36',
            'https://maps.google.com:8443/?q=-7.79,110.36',
        ];

        foreach ($unsafeUrls as $url) {
            $this->postJson('/api/public/resolve-maps-link', ['url' => $url])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('url');
        }

        // Redirect escaping to a private IP or non-Google host must be blocked.
        $this->bindResolverWithIps(['142.250.190.14']);
        Http::fake([
            'https://maps.app.goo.gl/ssrf' => Http::response('', 302, [
                'Location' => 'https://169.254.169.254/latest/meta-data/',
            ]),
        ]);

        $this->postJson('/api/public/resolve-maps-link', [
            'url' => 'https://maps.app.goo.gl/ssrf',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('url');

        // DNS resolving to loopback/private IP must be blocked.
        $this->bindResolverWithIps(['127.0.0.1']);
        $this->postJson('/api/public/resolve-maps-link', [
            'url' => 'https://maps.app.goo.gl/dns-rebind',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('url');
    }
}
