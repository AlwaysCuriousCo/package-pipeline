<?php

namespace Tests\Feature;

use App\Enums\PageDownloads;
use App\Models\Package;
use App\Models\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * What lets a CDN serve the public pages: an anonymous visitor gets no
 * session, no cookie and a `public` cache header, while anyone holding a
 * session cookie — an admin — still gets the ordinary private, stateful
 * response. @see App\Http\Middleware\PageSession
 */
class PublicPageCachingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function package(array $attributes = []): Package
    {
        Repository::default()->update(['public' => true]);

        $package = Package::factory()->create([
            'name' => 'acme/widgets',
            'repository' => 'https://github.com/acme/widgets',
            'description' => 'Widgets for Acme.',
            'latest_version' => 'v1.1.0',
            'page_enabled' => true,
            ...$attributes,
        ]);

        $package->versions()->create([
            'version' => 'v1.1.0',
            'order' => '1.1.0.0',
            'reference' => str_repeat('b', 40),
            'is_dev' => false,
            'released_at' => '2026-02-01 12:00:00',
            'metadata' => ['name' => 'acme/widgets', 'version' => 'v1.1.0', 'license' => ['MIT']],
        ]);

        return $package;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function deck(array $attributes = []): Package
    {
        return $this->package([
            'page_presentation' => true,
            'page_presentation_options' => ['source' => 'custom'],
            'page_presentation_body' => "# Widgets\n\nA deck about widgets.\n",
            ...$attributes,
        ]);
    }

    public function test_an_anonymous_page_carries_no_cookie_and_a_public_cache_header(): void
    {
        $this->package();

        $response = $this->get('/p/acme/widgets')->assertOk();

        $response->assertCookieMissing((string) config('session.cookie'));
        $response->assertCookieMissing('XSRF-TOKEN');

        $cacheControl = (string) $response->headers->get('Cache-Control');

        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('max-age=300', $cacheControl);
    }

    public function test_a_visitor_holding_a_session_cookie_gets_the_private_stateful_page(): void
    {
        $this->package();

        $response = $this->withCookie((string) config('session.cookie'), 'a-session-id')
            ->get('/p/acme/widgets')
            ->assertOk();

        // The ordinary StartSession treatment: the session cookie comes back,
        // and nothing invites a shared cache to hold this response.
        $response->assertCookie((string) config('session.cookie'));

        $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_public_header_is_a_knob_and_zero_turns_it_off(): void
    {
        config(['registry.pages.html_cache_seconds' => 0]);

        $this->package();

        $response = $this->get('/p/acme/widgets')->assertOk();

        // Still no session for an anonymous visitor — just no invitation to
        // cache either.
        $response->assertCookieMissing((string) config('session.cookie'));

        $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_deck_page_starts_the_session_livewire_needs_and_stays_private(): void
    {
        $this->deck();

        $response = $this->get('/p/acme/widgets')->assertOk();

        // Livewire's round trips need the session's CSRF token, so the deck
        // hands out a cookie — and with it, the response must stay private.
        $response->assertCookie((string) config('session.cookie'));

        $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_deck_transcript_is_publicly_cacheable(): void
    {
        $this->deck();

        $response = $this->get('/p/acme/widgets/slides.txt')->assertOk();

        $response->assertCookieMissing((string) config('session.cookie'));

        $this->assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_download_is_never_publicly_cacheable(): void
    {
        Storage::fake('dists')->put('packages/acme/widgets/v110.zip', 'zip-bytes');
        config(['filesystems.dists' => 'dists']);

        $this->package(['page_downloads' => PageDownloads::Latest])
            ->versions()->first()?->update(['archive_path' => 'packages/acme/widgets/v110.zip']);

        $response = $this->get('/p/acme/widgets/download')->assertOk();

        // Cookie-free, but a CDN holding this response would skip the
        // download accounting and pin "latest" to an old archive.
        $response->assertCookieMissing((string) config('session.cookie'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_badge_the_sitemap_and_robots_answer_without_a_cookie(): void
    {
        $this->package();

        foreach (['/p/acme/widgets/badge/version.svg', '/sitemap.xml', '/robots.txt'] as $path) {
            $response = $this->get($path)->assertOk();

            $response->assertCookieMissing((string) config('session.cookie'));
            $response->assertCookieMissing('XSRF-TOKEN');

            $this->assertStringContainsString('public', (string) $response->headers->get('Cache-Control'), $path);
        }
    }
}
