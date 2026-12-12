<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\PackageAdvisory;
use App\Services\GitHubRepositoryAdvisories;
use App\Services\PackageSynchronizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Zipball;
use Tests\TestCase;

/**
 * Advisories a maintainer publishes on the package's own GitHub repository,
 * imported at the end of each sync and served to `composer audit`.
 */
class GitHubRepositoryAdvisoriesTest extends TestCase
{
    use RefreshDatabase;

    private const ADVISORIES = 'api.github.com/repos/acme/widgets/security-advisories*';

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function advisory(array $overrides = []): array
    {
        return $overrides + [
            'ghsa_id' => 'GHSA-xxxx-yyyy-zzzz',
            'cve_id' => 'CVE-2026-0001',
            'html_url' => 'https://github.com/acme/widgets/security/advisories/GHSA-xxxx-yyyy-zzzz',
            'summary' => 'Widgets leak secrets',
            'severity' => 'high',
            'published_at' => '2026-12-01T10:00:00Z',
            'withdrawn_at' => null,
            'vulnerabilities' => [
                ['package' => ['ecosystem' => 'composer', 'name' => 'Acme/Widgets'], 'vulnerable_version_range' => '>= 1.0.0, < 1.1.0'],
                // Another vendor's package: a repository cannot speak for it.
                ['package' => ['ecosystem' => 'composer', 'name' => 'evil/other'], 'vulnerable_version_range' => '< 9'],
            ],
        ];
    }

    private function package(): Package
    {
        return Package::factory()->create([
            'name' => 'acme/widgets',
            'repository' => 'https://github.com/acme/widgets',
            'token' => 'ghp_secret',
        ]);
    }

    public function test_a_sync_imports_the_repositorys_advisories_and_composer_audit_sees_them(): void
    {
        Storage::fake(config('filesystems.dists'));

        Http::fake([
            self::ADVISORIES => Http::response([
                $this->advisory(),
                // No range for this package: nothing Composer could match.
                $this->advisory(['ghsa_id' => 'GHSA-none', 'vulnerabilities' => [['package' => ['ecosystem' => 'npm', 'name' => 'acme/widgets'], 'vulnerable_version_range' => '< 2']]]),
            ]),
            'api.github.com/repos/acme/widgets/tags*' => Http::response([['name' => 'v1.0.0', 'commit' => ['sha' => str_repeat('a', 40)]]]),
            'api.github.com/repos/acme/widgets/branches*' => Http::response([]),
            'api.github.com/repos/acme/widgets/contents/composer.json*' => Http::response(['name' => 'acme/widgets']),
            'api.github.com/repos/acme/widgets/commits/*' => Http::response(['commit' => ['committer' => ['date' => '2026-02-01T12:00:00Z']]]),
            'api.github.com/repos/acme/widgets/zipball/*' => fn () => Http::response(Zipball::bytes(), 200, ['Content-Type' => 'application/zip']),
        ]);

        $package = $this->package();

        app(PackageSynchronizer::class)->sync($package);

        $advisory = $package->advisories()->sole();

        $this->assertSame(GitHubRepositoryAdvisories::SOURCE, $advisory->source);
        $this->assertSame('GHSA-xxxx-yyyy-zzzz', $advisory->remote_id);
        $this->assertSame('>=1.0.0,<1.1.0', $advisory->affected_versions);
        $this->assertSame('high', $advisory->severity);
        $this->assertSame('CVE-2026-0001', $advisory->cve);
        $this->assertStringStartsWith('PPSA-', $advisory->advisory_id);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'security-advisories') && str_contains($request->url(), 'state=published'));

        $this->post('/security-advisories', ['packages' => ['acme/widgets']])
            ->assertOk()
            ->assertJsonPath('advisories.acme/widgets.0.sources.0.name', 'GitHubRepository')
            ->assertJsonPath('advisories.acme/widgets.0.sources.0.remoteId', 'GHSA-xxxx-yyyy-zzzz');
    }

    public function test_an_edited_advisory_is_updated_and_a_withdrawn_one_removed(): void
    {
        $package = $this->package();
        $handmade = PackageAdvisory::factory()->create(['package_id' => $package->id, 'source' => null]);
        $importer = app(GitHubRepositoryAdvisories::class);

        $importer->store($package, [$this->advisory(), $this->advisory(['ghsa_id' => 'GHSA-gone'])]);
        $this->assertSame(2, $package->advisories()->where('source', 'GitHubRepository')->count());

        $id = $package->advisories()->where('remote_id', 'GHSA-xxxx-yyyy-zzzz')->value('advisory_id');

        $importer->store($package, [
            $this->advisory(['summary' => 'Corrected', 'severity' => 'unknown']),
            $this->advisory(['ghsa_id' => 'GHSA-gone', 'withdrawn_at' => '2026-12-05T00:00:00Z']),
        ]);

        $row = $package->advisories()->where('source', 'GitHubRepository')->sole();
        $this->assertSame('Corrected', $row->title);
        $this->assertNull($row->severity);
        // Same row, same id consumers may have on their ignore lists.
        $this->assertSame($id, $row->advisory_id);
        // An advisory recorded by hand is never the importer's to touch.
        $this->assertTrue($handmade->fresh()->exists);
    }

    public function test_an_unreadable_advisory_list_keeps_what_was_imported(): void
    {
        $package = $this->package();
        app(GitHubRepositoryAdvisories::class)->store($package, [$this->advisory()]);

        // A token or app installation without the repository_advisories scope.
        Http::fake([self::ADVISORIES => Http::response(['message' => 'Resource not accessible by integration'], 403)]);

        app(GitHubRepositoryAdvisories::class)->refresh($package);

        $this->assertSame(1, $package->advisories()->count());
    }

    public function test_every_page_of_advisories_is_read(): void
    {
        $next = 'https://api.github.com/repos/acme/widgets/security-advisories?state=published&per_page=100&after=CURSOR';

        Http::fake(function ($request) use ($next) {
            return str_contains($request->url(), 'after=CURSOR')
                ? Http::response([$this->advisory(['ghsa_id' => 'GHSA-page-two'])])
                : Http::response([$this->advisory()], 200, ['Link' => "<{$next}>; rel=\"next\""]);
        });

        $package = $this->package();

        app(GitHubRepositoryAdvisories::class)->refresh($package);

        $this->assertEqualsCanonicalizing(
            ['GHSA-xxxx-yyyy-zzzz', 'GHSA-page-two'],
            $package->advisories()->pluck('remote_id')->all(),
        );
    }

    public function test_one_ghsa_covering_two_packages_of_a_monorepo_gives_each_its_own_row(): void
    {
        $widgets = $this->package();
        $gadgets = Package::factory()->create(['name' => 'acme/gadgets', 'repository' => 'https://github.com/acme/widgets', 'subdirectory' => 'gadgets']);

        $advisory = $this->advisory(['vulnerabilities' => [
            ['package' => ['ecosystem' => 'composer', 'name' => 'acme/widgets'], 'vulnerable_version_range' => '< 1.1.0'],
            ['package' => ['ecosystem' => 'composer', 'name' => 'acme/gadgets'], 'vulnerable_version_range' => '< 2.0.0'],
        ]]);

        app(GitHubRepositoryAdvisories::class)->store($widgets, [$advisory]);
        app(GitHubRepositoryAdvisories::class)->store($gadgets, [$advisory]);

        $this->assertSame('<1.1.0', $widgets->advisories()->sole()->affected_versions);
        $this->assertSame('<2.0.0', $gadgets->advisories()->sole()->affected_versions);
    }
}
