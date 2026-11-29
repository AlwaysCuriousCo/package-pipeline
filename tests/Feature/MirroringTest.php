<?php

namespace Tests\Feature;

use App\Enums\TokenAbility;
use App\Models\DeployToken;
use App\Models\MirroredArchive;
use App\Models\MirroredPackage;
use App\Models\Package;
use App\Models\Repository;
use App\Models\Token;
use App\Models\Upstream;
use App\Services\Mirror\MirrorService;
use App\Services\Mirror\UpstreamClient;
use App\Support\EgressPolicy;
use Composer\MetadataMinifier\MetadataMinifier;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Upstream mirroring: serving packages this registry does not publish out of
 * another Composer repository, cached here.
 *
 * Http::preventStrayRequests() is on for every test in the suite, so "makes no
 * network call" needs no mock to assert — an unstubbed request fails the test
 * by itself, and a test that stubs nothing is a test that proves nothing was
 * fetched.
 */
class MirroringTest extends TestCase
{
    use RefreshDatabase;

    private const UPSTREAM = 'https://upstream.test';

    private const REFERENCE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const ZIP = 'PK-pretend-this-is-a-zip';

    /**
     * The default repository, mirroring one upstream.
     */
    private function mirroring(string $url = self::UPSTREAM): Repository
    {
        $repository = Repository::default();

        Upstream::factory()->create([
            'repository_id' => $repository->getKey(),
            'name' => 'packagist.org',
            'url' => $url,
        ]);

        return $repository->refresh();
    }

    /**
     * Stub the upstream's root document, plus whatever the test needs. Given
     * first so a test can override the root itself.
     *
     * @param  array<string, mixed>  $routes
     */
    private function fakeUpstream(array $routes = []): void
    {
        Http::fake([
            ...$routes,
            'upstream.test/packages.json' => Http::response([
                'metadata-url' => '/p2/%package%.json',
                'security-advisories' => ['metadata' => false, 'api-url' => self::UPSTREAM.'/security-advisories'],
            ]),
        ]);
    }

    /**
     * A `/p2` document in the shape packagist.org serves one.
     *
     * @return array<string, mixed>
     */
    private function upstreamDocument(string $name = 'symfony/console', ?string $shasum = null, ?string $url = null): array
    {
        return [
            'minified' => 'composer/2.0',
            'packages' => [
                $name => [[
                    'name' => $name,
                    'version' => 'v6.0.0',
                    'version_normalized' => '6.0.0.0',
                    'type' => 'library',
                    'require' => ['php' => '>=8.1'],
                    'dist' => [
                        'type' => 'zip',
                        // Pointedly not this registry: rewriting it is the
                        // whole of what makes the archive cacheable here.
                        'url' => $url ?? 'https://cdn.upstream.test/zipball/'.self::REFERENCE,
                        'reference' => self::REFERENCE,
                        'shasum' => $shasum ?? sha1(self::ZIP),
                    ],
                ]],
            ],
        ];
    }

    /**
     * The version objects a metadata response carries, expanded.
     *
     * @param  TestResponse<Response>  $response
     * @return list<array<string, mixed>>
     */
    private function versionsOf(TestResponse $response, string $name = 'symfony/console'): array
    {
        /** @var array<string, list<array<string, mixed>>> $packages */
        $packages = $response->json('packages');

        return MetadataMinifier::expand($packages[$name] ?? []);
    }

    private function makeLocalPackage(string $name, ?Repository $repository = null): Package
    {
        $package = Package::factory()->create([
            'name' => $name,
            'repository_id' => ($repository ?? Repository::default())->getKey(),
        ]);

        $package->versions()->create([
            'version' => 'v1.0.0',
            'reference' => sha1($name),
            'is_dev' => false,
            'metadata' => ['name' => $name, 'version' => 'v1.0.0'],
        ]);

        return $package;
    }

    public function test_a_repository_without_upstreams_behaves_exactly_as_before(): void
    {
        $this->makeLocalPackage('acme/widgets');

        $this->getJson('/packages.json')
            ->assertOk()
            ->assertJsonPath('available-package-patterns', ['acme/*']);

        // No stub, so any upstream request at all would fail this outright.
        $this->getJson('/p2/symfony/console.json')->assertNotFound();
    }

    public function test_a_mirroring_repository_tells_composer_it_may_answer_for_anything(): void
    {
        $this->mirroring();
        $this->makeLocalPackage('acme/widgets');

        // The local vendor list would have told Composer never to ask about
        // symfony/*, which is every package mirroring exists to serve.
        $this->getJson('/packages.json')
            ->assertOk()
            ->assertJsonPath('available-package-patterns', ['*/*']);
    }

    public function test_a_mirrored_package_resolves_and_is_then_served_from_cache(): void
    {
        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument()),
        ]);

        $versions = $this->versionsOf($this->getJson('/p2/symfony/console.json')->assertOk());

        $this->assertSame('symfony/console', $versions[0]['name']);
        $this->assertSame('v6.0.0', $versions[0]['version']);

        // Pointed back here, carrying the upstream's own sha1 — which is what
        // the dist endpoint will check the bytes against before serving them.
        $this->assertSame(url('/dist/symfony/console/'.self::REFERENCE.'.zip'), $versions[0]['dist']['url']);
        $this->assertSame(sha1(self::ZIP), $versions[0]['dist']['shasum']);

        $this->assertDatabaseHas('mirrored_packages', ['name' => 'symfony/console', 'is_dev' => false]);

        // One root discovery and one metadata fetch, and then never again
        // inside the TTL: the second request is answered entirely from here.
        Http::assertSentCount(2);

        $this->getJson('/p2/symfony/console.json')->assertOk();

        Http::assertSentCount(2);
    }

    public function test_branches_are_mirrored_as_their_own_document(): void
    {
        $this->mirroring();

        $document = $this->upstreamDocument();
        $document['packages']['symfony/console'][0]['version'] = 'dev-main';

        $this->fakeUpstream([
            // Composer asks for releases and branches separately, and an
            // upstream may have one and not the other — so they are cached and
            // revalidated as two independent documents, keyed by the plain
            // name the upstream answers under.
            'upstream.test/p2/symfony/console~dev.json' => Http::response($document),
        ]);

        $versions = $this->versionsOf($this->getJson('/p2/symfony/console~dev.json')->assertOk());

        $this->assertSame('dev-main', $versions[0]['version']);
        $this->assertDatabaseHas('mirrored_packages', ['name' => 'symfony/console', 'is_dev' => true]);
    }

    public function test_an_upstream_that_does_not_cover_a_name_is_not_reported_as_covering_it(): void
    {
        $this->mirroring();

        $this->fakeUpstream([
            'upstream.test/security-advisories' => Http::response(['advisories' => []]),
        ]);

        // Absent, not empty. An empty list is how Composer is told a
        // repository covers a name and found nothing, which would stop it
        // looking anywhere else for a package nobody here vouched for.
        $advisories = (array) $this->postJson('/security-advisories', ['packages' => ['symfony/console']])
            ->assertOk()
            ->json('advisories');

        $this->assertSame([], $advisories);

        $this->postJson('/security-advisories', ['packages' => ['symfony/console']])->assertOk();

        // And the answer is remembered, so an audit per build does not become
        // an upstream request per build.
        Http::assertSentCount(2);
    }

    public function test_a_local_package_always_wins_over_an_upstream(): void
    {
        $this->mirroring();
        $this->makeLocalPackage('symfony/console');

        // Nothing is stubbed. If the local package did not win unconditionally
        // this would reach for the upstream and fail as a stray request.
        $versions = $this->versionsOf($this->getJson('/p2/symfony/console.json')->assertOk());

        $this->assertSame('v1.0.0', $versions[0]['version']);
    }

    public function test_a_name_published_anywhere_in_this_installation_is_never_mirrored(): void
    {
        $this->mirroring();

        // Published in another repository, so the mount being asked cannot
        // serve it — and must not answer with somebody else's package of the
        // same name either. A 404 is the correct answer to "give me the
        // acme/secret you do not have".
        $internal = Repository::factory()->create(['path' => 'internal', 'public' => false]);
        $this->makeLocalPackage('acme/secret', $internal);

        $this->getJson('/p2/acme/secret.json')->assertNotFound();
    }

    public function test_a_published_name_stored_in_mixed_case_still_beats_an_upstream(): void
    {
        $this->mirroring();

        // Package::normalizeName() lowercases on the way in, so this row can
        // only be one written around the model — a registry that predates that
        // hook, a `saveQuietly()`, a backfill. The guard is deliberately not
        // allowed to assume otherwise: Composer asks in lowercase, and on
        // SQLite or PostgreSQL an equality against the column would miss such a
        // row entirely and hand the name to packagist.org, where an attacker
        // would have put one.
        //
        // Published in another repository, so the mount being asked has no
        // local answer of its own and genuinely reaches the mirror.
        $internal = Repository::factory()->create(['path' => 'internal', 'public' => false]);

        $package = $this->makeLocalPackage('acme/secret', $internal);

        DB::table('packages')->where('id', $package->getKey())->update(['name' => 'Acme/Secret']);

        $this->getJson('/p2/acme/secret.json')->assertNotFound();
        $this->get('/dist/acme/secret/'.self::REFERENCE.'.zip')->assertNotFound();

        $this->postJson('/security-advisories', ['packages' => ['acme/secret']])->assertOk();
    }

    public function test_the_published_name_guard_is_answered_from_an_index(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('The plan is read in the engine the suite runs on.');
        }

        $repository = $this->mirroring();

        $queries = [];

        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query;
        });

        app(MirrorService::class)->mirrorable($repository, ['symfony/console', 'symfony/finder']);

        $guard = collect($queries)->first(fn (QueryExecuted $query): bool => str_contains($query->sql, 'lower(name)'));

        $this->assertInstanceOf(QueryExecuted::class, $guard);

        $plan = collect(DB::select('explain query plan '.$guard->sql, $guard->bindings))
            ->map(fn (object $row): string => (string) $row->detail)
            ->implode(' ');

        // The comparison is case-insensitive on purpose and is never going to
        // stop being; what must not come back is its cost. This runs twice per
        // mirrored dependency, so a scan here is linear in the size of the
        // registry on the hottest path the app has.
        $this->assertStringContainsString('packages_lower_name_index', $plan);
        $this->assertStringNotContainsString('SCAN', $plan);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function decoratedNames(): array
    {
        return [
            'trailing newline' => ['acme/private%0A'],
            'trailing carriage return' => ['acme/private%0D'],
            'trailing tab' => ['acme/private%09'],
            'leading space' => ['%20acme/private'],
            // Cyrillic а, U+0430. Indistinguishable from the published name in
            // every terminal, and a different string in every comparison.
            'Cyrillic homoglyph' => ['%D0%B0cme/private'],
        ];
    }

    #[DataProvider('decoratedNames')]
    public function test_a_published_name_cannot_be_decorated_into_a_mirrorable_one(string $requested): void
    {
        $this->mirroring();
        $this->fakeUpstream();

        // Published elsewhere, and its vendor deliberately *not* reserved: the
        // reservation limb would refuse all of these on its own, and what is
        // under test is the other limb — that a name this installation
        // publishes cannot be dressed up into one it does not.
        //
        // A route parameter arrives rawurldecoded and `{package}` is `[^/]+`,
        // so every one of these reaches the mirror as a distinct string. Each
        // then has to fail the name grammar, because each *would* miss the
        // published `acme/private` in the comparison that follows it.
        $internal = Repository::factory()->create(['path' => 'internal', 'public' => false]);
        $this->makeLocalPackage('acme/private', $internal);

        $this->getJson("/p2/{$requested}.json")->assertNotFound();
        $this->get("/dist/{$requested}/".self::REFERENCE.'.zip')->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_an_archive_reference_cannot_carry_a_trailing_newline(): void
    {
        Storage::fake(config('filesystems.dists'));

        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument()),
            'cdn.upstream.test/*' => Http::response(self::ZIP),
        ]);

        $this->getJson('/p2/symfony/console.json')->assertOk();

        // The reference becomes a path on the dist disk and a segment of an
        // outbound URL, and one pattern is where that is decided — the lookup
        // that follows compares it to what the upstream published and would
        // refuse this too, but only by accident of the newline being part of
        // the string it compares.
        $this->get('/dist/symfony/console/'.self::REFERENCE.'%0A.zip')->assertNotFound();

        $this->assertDatabaseCount('mirrored_archives', 0);
    }

    public function test_a_reserved_vendor_is_never_served_from_an_upstream(): void
    {
        $repository = $this->mirroring();
        $repository->reservedVendors()->create(['vendor' => 'acme']);

        // The reservation says this installation owns the whole prefix, which
        // has to mean an upstream's acme/anything is refused — that package is
        // exactly the one the reservation exists to keep out.
        $this->getJson('/p2/acme/not-published-yet.json')->assertNotFound();
    }

    public function test_a_private_package_stays_installable_while_the_upstream_is_down(): void
    {
        $this->mirroring();
        $this->makeLocalPackage('acme/widgets');

        Http::fake(fn () => throw new ConnectionException('Upstream is unreachable.'));

        $this->getJson('/packages.json')->assertOk();
        $versions = $this->versionsOf($this->getJson('/p2/acme/widgets.json')->assertOk(), 'acme/widgets');

        $this->assertSame('v1.0.0', $versions[0]['version']);

        // The local path never consults an upstream, so the outage is not
        // merely survived — it is never met.
        Http::assertNothingSent();
    }

    public function test_a_stale_cached_document_is_served_when_the_upstream_is_unreachable(): void
    {
        $repository = $this->mirroring();

        $payload = json_encode($this->upstreamDocument(), JSON_THROW_ON_ERROR);

        MirroredPackage::factory()->stale()->create([
            'upstream_id' => $repository->upstreams->first()?->getKey(),
            'name' => 'symfony/console',
            'is_dev' => false,
            'payload' => $payload,
            'digest' => hash('xxh128', $payload),
        ]);

        Http::fake(fn () => throw new ConnectionException('Upstream is unreachable.'));

        // Past its TTL, so this request tried to revalidate and could not. An
        // hour-old copy of symfony/console resolves a build; an error does not.
        $versions = $this->versionsOf($this->getJson('/p2/symfony/console.json')->assertOk());

        $this->assertSame('v6.0.0', $versions[0]['version']);
    }

    public function test_a_stale_document_is_served_as_held_and_refreshed_behind_the_response(): void
    {
        $repository = $this->mirroring();

        $payload = json_encode($this->upstreamDocument(), JSON_THROW_ON_ERROR);

        $mirrored = MirroredPackage::factory()->stale()->create([
            'upstream_id' => $repository->upstreams->first()?->getKey(),
            'name' => 'symfony/console',
            'is_dev' => false,
            'payload' => $payload,
            'digest' => hash('xxh128', $payload),
        ]);

        $newer = $this->upstreamDocument();
        $newer['packages']['symfony/console'][0]['version'] = 'v7.0.0';
        $newer['packages']['symfony/console'][0]['version_normalized'] = '7.0.0.0';

        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($newer),
        ]);

        // The response is built from the held copy: nobody waits on an
        // upstream for a document this registry already has.
        $versions = $this->versionsOf($this->getJson('/p2/symfony/console.json')->assertOk());

        $this->assertSame('v6.0.0', $versions[0]['version']);

        // The refresh ran behind the response (inline here, on the sync
        // queue): the row is fresh again and holds the upstream's new
        // document, so the next request serves it.
        $this->assertTrue($mirrored->refresh()->isFresh());

        $versions = $this->versionsOf($this->getJson('/p2/symfony/console.json')->assertOk());

        $this->assertSame('v7.0.0', $versions[0]['version']);
    }

    public function test_a_stale_absence_is_refreshed_on_the_request_rather_than_behind_it(): void
    {
        $repository = $this->mirroring();

        // The upstream said no ten days ago; somebody has published the
        // package since. The person hitting a stale 404 is usually the one
        // who just published, so this is the one staleness worth a blocking
        // round trip: the request asks now and answers with the package.
        MirroredPackage::factory()->missing()->stale()->create([
            'upstream_id' => $repository->upstreams->first()?->getKey(),
            'name' => 'symfony/console',
            'is_dev' => false,
        ]);

        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument()),
        ]);

        $versions = $this->versionsOf($this->getJson('/p2/symfony/console.json')->assertOk());

        $this->assertSame('v6.0.0', $versions[0]['version']);
    }

    public function test_a_missing_package_is_remembered_rather_than_asked_about_twice(): void
    {
        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/nope/nothing.json' => Http::response('', 404),
        ]);

        $this->getJson('/p2/nope/nothing.json')->assertNotFound();
        $this->getJson('/p2/nope/nothing.json')->assertNotFound();

        $this->assertDatabaseHas('mirrored_packages', ['name' => 'nope/nothing', 'payload' => null]);

        Http::assertSentCount(2);
    }

    public function test_an_upstream_failure_is_never_recorded_as_a_missing_package(): void
    {
        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response('', 503),
        ]);

        $this->getJson('/p2/symfony/console.json')->assertNotFound();

        // A negative entry here would hide the package for the whole missing
        // TTL, and hide the outage entirely.
        $this->assertDatabaseCount('mirrored_packages', 0);
    }

    public function test_revalidation_replays_the_upstreams_validators_and_a_304_leaves_the_etag_alone(): void
    {
        $repository = $this->mirroring();

        $payload = json_encode($this->upstreamDocument(), JSON_THROW_ON_ERROR);

        $mirrored = MirroredPackage::factory()->stale()->create([
            'upstream_id' => $repository->upstreams->first()?->getKey(),
            'name' => 'symfony/console',
            'is_dev' => false,
            'payload' => $payload,
            'digest' => hash('xxh128', $payload),
            'upstream_etag' => '"upstream-tag"',
        ]);

        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response('', 304),
        ]);

        $etag = $this->getJson('/p2/symfony/console.json')->assertOk()->headers->get('ETag');

        Http::assertSent(fn ($request): bool => $request->hasHeader('If-None-Match', '"upstream-tag"'));

        // The freshness clock moved; the bytes did not, so neither did the
        // validator every client is holding.
        $this->assertTrue($mirrored->refresh()->isFresh());

        $this->assertSame($etag, $this->getJson('/p2/symfony/console.json')->assertOk()->headers->get('ETag'));

        $this->getJson('/p2/symfony/console.json', ['If-None-Match' => (string) $etag])
            ->assertStatus(304);
    }

    public function test_an_upstream_cannot_smuggle_another_package_into_a_document(): void
    {
        $this->mirroring();

        $document = $this->upstreamDocument();
        // An upstream answering the question it was asked, plus one it was
        // not — and a version claiming a different name inside the entry it
        // was asked for.
        $document['packages']['acme/internal'] = [['name' => 'acme/internal', 'version' => 'v9.9.9']];
        $document['packages']['symfony/console'][0]['name'] = 'acme/internal';

        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($document),
        ]);

        $served = $this->getJson('/p2/symfony/console.json')->assertOk()->json('packages');

        $this->assertSame(['symfony/console'], array_keys((array) $served));
        $this->assertSame('symfony/console', $this->versionsOf($this->getJson('/p2/symfony/console.json'))[0]['name']);
    }

    public function test_mirrored_content_is_refused_to_a_token_that_cannot_see_the_repository(): void
    {
        $internal = Repository::factory()->create(['path' => 'internal', 'public' => false]);
        Upstream::factory()->create(['repository_id' => $internal->getKey(), 'url' => self::UPSTREAM]);

        $granted = Repository::factory()->create(['path' => 'granted', 'public' => false]);

        $deployToken = DeployToken::factory()->create();
        $deployToken->repositories()->attach($granted);

        $new = Token::issue($deployToken, $deployToken->name, [TokenAbility::RepositoryRead]);

        // The credential is live and the middleware lets it through, but it
        // was never granted this mount. Mirrored packages have no rows of
        // their own for per-package scoping to narrow, so without the
        // repository-level check this would serve a private upstream's
        // packages to a token that was granted somewhere else entirely.
        $this->withBasicAuth('token', $new->plainText)
            ->getJson('/r/internal/p2/symfony/console.json')
            ->assertNotFound();
    }

    public function test_a_mirrored_archive_is_fetched_verified_stored_and_then_served_from_disk(): void
    {
        Storage::fake(config('filesystems.dists'));

        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument()),
            'cdn.upstream.test/*' => Http::response(self::ZIP),
        ]);

        $this->getJson('/p2/symfony/console.json')->assertOk();

        $download = $this->get('/dist/symfony/console/'.self::REFERENCE.'.zip')->assertOk();

        $this->assertSame(self::ZIP, $download->streamedContent());

        $archive = MirroredArchive::query()->sole();

        $this->assertSame(sha1(self::ZIP), $archive->shasum);
        $this->assertStringStartsWith('mirror/', (string) $archive->path);
        Storage::disk(config('filesystems.dists'))->assertExists((string) $archive->path);

        $sent = count(Http::recorded());

        // The whole point: the second install touches nothing outside this
        // installation.
        $this->get('/dist/symfony/console/'.self::REFERENCE.'.zip')->assertOk();

        Http::assertSentCount($sent);
    }

    public function test_an_upstreams_credential_is_never_sent_to_the_host_it_names(): void
    {
        Storage::fake(config('filesystems.dists'));

        $repository = Repository::default();
        Upstream::factory()->create([
            'repository_id' => $repository->getKey(),
            'url' => self::UPSTREAM,
            'token' => 'upstream-secret',
        ]);

        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument()),
            'cdn.upstream.test/*' => Http::response(self::ZIP),
        ]);

        $this->getJson('/p2/symfony/console.json')->assertOk();
        $this->get('/dist/symfony/console/'.self::REFERENCE.'.zip')->assertOk();

        // The upstream chooses the host its archives live on. Spending the
        // operator's credential against whatever third party it names would
        // hand a private registry's token to a CDN — and an object store
        // refuses a request carrying both a signature and an Authorization
        // header, so it would break signed dist URLs besides.
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'upstream.test/p2/')
            && $request->hasHeader('Authorization'));

        Http::assertSent(fn ($request): bool => ! str_contains($request->url(), 'cdn.upstream.test')
            || ! $request->hasHeader('Authorization'));
    }

    public function test_a_shasum_less_dist_on_the_upstreams_own_origin_is_mirrored_and_hashed_on_fetch(): void
    {
        Storage::fake(config('filesystems.dists'));

        // A licence server: no shasum, archive on the same host as the API.
        $document = $this->upstreamDocument(shasum: '', url: self::UPSTREAM.'/composer/10/125/download');
        unset($document['packages']['symfony/console'][0]['dist']['shasum']);

        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($document),
            'upstream.test/composer/*' => Http::response(self::ZIP),
        ]);

        $versions = $this->versionsOf($this->getJson('/p2/symfony/console.json')->assertOk());

        $this->assertSame(url('/dist/symfony/console/'.self::REFERENCE.'.zip'), $versions[0]['dist']['url']);

        $download = $this->get('/dist/symfony/console/'.self::REFERENCE.'.zip')->assertOk();

        $this->assertSame(self::ZIP, $download->streamedContent());
        $this->assertSame(sha1(self::ZIP), MirroredArchive::query()->sole()->shasum);
    }

    public function test_a_dist_with_no_reference_on_the_upstreams_own_origin_is_named_by_its_version(): void
    {
        Storage::fake(config('filesystems.dists'));

        // Filament's licence server: a dist with a URL and nothing else.
        $document = $this->upstreamDocument(url: self::UPSTREAM.'/composer/10/989/download');
        unset($document['packages']['symfony/console'][0]['dist']['shasum'], $document['packages']['symfony/console'][0]['dist']['reference']);

        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($document),
            'upstream.test/composer/*' => Http::response(self::ZIP),
        ]);

        $versions = $this->versionsOf($this->getJson('/p2/symfony/console.json')->assertOk());

        $this->assertSame(url('/dist/symfony/console/v6.0.0.zip'), $versions[0]['dist']['url']);

        $download = $this->get('/dist/symfony/console/v6.0.0.zip')->assertOk();

        $this->assertSame(self::ZIP, $download->streamedContent());
        $this->assertSame('v6.0.0', MirroredArchive::query()->sole()->reference);
    }

    public function test_a_shasum_less_dist_on_a_third_party_host_keeps_the_upstreams_url(): void
    {
        $document = $this->upstreamDocument();
        unset($document['packages']['symfony/console'][0]['dist']['shasum']);

        $this->mirroring();
        $this->fakeUpstream(['upstream.test/p2/symfony/console.json' => Http::response($document)]);

        $versions = $this->versionsOf($this->getJson('/p2/symfony/console.json')->assertOk());

        $this->assertSame('https://cdn.upstream.test/zipball/'.self::REFERENCE, $versions[0]['dist']['url']);
        $this->get('/dist/symfony/console/'.self::REFERENCE.'.zip')->assertNotFound();
    }

    public function test_an_archive_that_does_not_match_the_published_shasum_is_refused(): void
    {
        Storage::fake(config('filesystems.dists'));

        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument()),
            'cdn.upstream.test/*' => Http::response('not the bytes that were promised'),
        ]);

        $this->getJson('/p2/symfony/console.json')->assertOk();

        // Composer would have caught this itself — it checks the same sha1 —
        // but only after this registry had already stored the bytes and served
        // them under a hash it was vouching for.
        $this->get('/dist/symfony/console/'.self::REFERENCE.'.zip')->assertNotFound();

        $this->assertDatabaseCount('mirrored_archives', 0);
        $this->assertSame([], Storage::disk(config('filesystems.dists'))->allFiles('mirror'));
    }

    public function test_a_failed_archive_download_does_not_take_the_upstream_offline(): void
    {
        Storage::fake(config('filesystems.dists'));

        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument()),
            'upstream.test/p2/symfony/finder.json' => Http::response($this->upstreamDocument('symfony/finder')),
            // A zipball whose GitHub repository was deleted or renamed. The
            // archive host is not the upstream's API, and a 404 from it says
            // nothing about whether the upstream is answering.
            'cdn.upstream.test/*' => Http::response('', 404),
        ]);

        $this->getJson('/p2/symfony/console.json')->assertOk();
        $this->get('/dist/symfony/console/'.self::REFERENCE.'.zip')->assertNotFound();

        // Otherwise one anonymous request for a broken reference switches
        // mirroring off for everyone for the length of the backoff.
        $this->getJson('/p2/symfony/finder.json')->assertOk();
    }

    public function test_a_dist_url_pointing_off_the_public_internet_is_never_fetched(): void
    {
        Storage::fake(config('filesystems.dists'));

        $this->mirroring();
        $this->fakeUpstream([
            // The URL an upstream publishes for a package is written by
            // whoever published the package. On a repository mirroring
            // packagist.org that is the general public, and the trigger is one
            // anonymous GET — so without a policy on where this app may go,
            // `/dist/…` is a server-side request forgery with a stranger
            // holding the pen. The reply never comes back (the sha1 sees to
            // that), which makes it blind, not harmless.
            'upstream.test/p2/evil/pkg.json' => Http::response(
                $this->upstreamDocument('evil/pkg', url: 'http://169.254.169.254/latest/meta-data/iam/'),
            ),
            '169.254.169.254/*' => Http::response('temporary credentials, in every cloud there is'),
        ]);

        $this->getJson('/p2/evil/pkg.json')->assertOk();

        $this->get('/dist/evil/pkg/'.self::REFERENCE.'.zip')->assertNotFound();

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '169.254.169.254'));
        $this->assertDatabaseCount('mirrored_archives', 0);
    }

    public function test_a_dist_host_that_resolves_to_a_private_address_is_never_fetched(): void
    {
        Storage::fake(config('filesystems.dists'));

        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument()),
            'cdn.upstream.test/*' => Http::response(self::ZIP),
        ]);

        // A public name is not a public address, and the name is the half an
        // attacker controls for free.
        $this->resolver()->answer('cdn.upstream.test', '127.0.0.1');

        $this->getJson('/p2/symfony/console.json')->assertOk();

        $sent = count(Http::recorded());

        $this->get('/dist/symfony/console/'.self::REFERENCE.'.zip')->assertNotFound();

        $this->assertCount($sent, Http::recorded());
    }

    public function test_a_redirect_into_a_private_address_is_refused_at_the_hop_that_makes_it(): void
    {
        Storage::fake(config('filesystems.dists'));

        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument()),
            // The first hop is an honest CDN on a public address, and every
            // check that only ever looks at the URL it was handed passes it.
            'cdn.upstream.test/*' => Http::response('', 302, ['Location' => 'http://10.0.0.1:9200/_cluster/health']),
            '10.0.0.1:9200/*' => Http::response('should never be reached'),
        ]);

        $this->getJson('/p2/symfony/console.json')->assertOk();

        $this->get('/dist/symfony/console/'.self::REFERENCE.'.zip')->assertNotFound();

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '10.0.0.1'));
        $this->assertDatabaseCount('mirrored_archives', 0);
    }

    public function test_an_upstream_may_serve_its_archives_from_its_own_internal_origin(): void
    {
        Storage::fake(config('filesystems.dists'));

        // The ordinary self-hosted shape: an operator typed this into the
        // admin panel, which is them saying this app may reach it. Nothing
        // about it needs configuring twice, and the same origin comparison
        // that lets the credential travel is the one that says so.
        $this->mirroring('http://nexus.internal:8081');

        Http::fake([
            'nexus.internal:8081/packages.json' => Http::response(['metadata-url' => '/p2/%package%.json']),
            'nexus.internal:8081/p2/symfony/console.json' => Http::response($this->upstreamDocument(
                url: 'http://nexus.internal:8081/repository/zipball/'.self::REFERENCE,
            )),
            'nexus.internal:8081/repository/*' => Http::response(self::ZIP),
        ]);

        $this->getJson('/p2/symfony/console.json')->assertOk();
        $this->get('/dist/symfony/console/'.self::REFERENCE.'.zip')->assertOk();

        $this->assertDatabaseCount('mirrored_archives', 1);
    }

    public function test_an_operator_can_name_the_internal_object_store_their_upstream_uses(): void
    {
        Storage::fake(config('filesystems.dists'));

        // A separate host from the upstream itself — an object store the
        // upstream signs URLs for — which no comparison against the upstream's
        // own origin can vouch for. This is what the escape hatch is for, and
        // it is a host at a time rather than a blanket.
        config()->set('registry.mirror.egress.allowed_hosts', ['objects.internal']);

        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument(
                url: 'http://objects.internal/zipball/'.self::REFERENCE,
            )),
            'objects.internal/*' => Http::response(self::ZIP),
        ]);

        $this->getJson('/p2/symfony/console.json')->assertOk();
        $this->get('/dist/symfony/console/'.self::REFERENCE.'.zip')->assertOk();

        $this->assertDatabaseCount('mirrored_archives', 1);
    }

    public function test_a_metadata_url_template_cannot_point_the_registry_anywhere_it_likes(): void
    {
        $this->mirroring();

        Http::fake([
            // A repository's root document states where its metadata lives,
            // and it is allowed to state an absolute URL — packagist.org's own
            // advisory endpoint is one. That makes the template a second place
            // an upstream chooses a destination, and it is held to the same
            // rule as the first.
            'upstream.test/packages.json' => Http::response(['metadata-url' => 'http://127.0.0.1:6379/p2/%package%.json']),
            '127.0.0.1:6379/*' => Http::response('should never be reached'),
        ]);

        $this->getJson('/p2/symfony/console.json')->assertNotFound();

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '127.0.0.1'));
    }

    public function test_an_archive_over_the_ceiling_is_cut_off_rather_than_measured_afterwards(): void
    {
        Storage::fake(config('filesystems.dists'));

        config()->set('registry.mirror.max_archive_megabytes', 1);

        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument()),
            'cdn.upstream.test/*' => Http::response(str_repeat('a', 2 * 1024 * 1024)),
        ]);

        $this->getJson('/p2/symfony/console.json')->assertOk();

        $this->get('/dist/symfony/console/'.self::REFERENCE.'.zip')->assertNotFound();

        // Nothing kept, and — the part a `filesize()` after the fact could
        // never claim — nothing beyond the ceiling was ever accepted. The
        // transfer is bounded by the sink refusing bytes, not by the archive
        // timeout running out four minutes later.
        $this->assertDatabaseCount('mirrored_archives', 0);
        $this->assertSame([], Storage::disk(config('filesystems.dists'))->allFiles('mirror'));
    }

    public function test_an_oversized_metadata_document_is_refused_without_taking_the_upstream_down(): void
    {
        config()->set('registry.mirror.max_metadata_kilobytes', 1);

        $document = $this->upstreamDocument();
        $document['packages']['symfony/console'][0]['description'] = str_repeat('x', 4096);

        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($document),
            'upstream.test/p2/symfony/finder.json' => Http::response($this->upstreamDocument('symfony/finder')),
        ]);

        $this->getJson('/p2/symfony/console.json')->assertNotFound();

        $this->assertDatabaseCount('mirrored_packages', 0);

        // An upstream that answers with more than this registry will hold is
        // answering. Treating that as an outage would put every *other*
        // package behind the failure backoff on the strength of one fat
        // document.
        $this->getJson('/p2/symfony/finder.json')->assertOk();
    }

    public function test_only_one_request_fetches_a_stale_document_while_the_others_are_served_what_is_cached(): void
    {
        // What the waiting request does when the wait runs out is the part
        // worth pinning down; that it waits at all is Cache::lock's business.
        config()->set('registry.mirror.lock_wait_seconds', 0);

        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument()),
        ]);

        $upstream = Upstream::query()->sole();

        MirroredPackage::factory()->create([
            'upstream_id' => $upstream->getKey(),
            'name' => 'symfony/console',
            'is_dev' => false,
            'payload' => json_encode($this->upstreamDocument()),
            'digest' => 'whatever',
            'fetched_at' => now()->subDay(),
            'changed_at' => now()->subDay(),
            'used_at' => now()->subDay(),
        ]);

        // Somebody else is already asking the upstream about this exact
        // document. Fifty CI builds starting at once is the ordinary case, not
        // an exotic interleaving, and every one of them finding the row stale
        // is fifty identical requests to one upstream.
        Cache::lock("mirror:refresh:{$upstream->getKey()}:symfony/console:stable", 60)->get();

        $this->getJson('/p2/symfony/console.json')->assertOk();

        // Served from the stale copy rather than queued behind the fetch —
        // the same answer this class gives while an upstream is down, and for
        // the same reason.
        Http::assertNothingSent();
    }

    public function test_a_request_for_an_archive_somebody_else_is_downloading_would_rather_download_it_twice(): void
    {
        Storage::fake(config('filesystems.dists'));

        config()->set('registry.mirror.lock_wait_seconds', 0);

        $this->mirroring();
        $this->fakeUpstream([
            'upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument()),
            'cdn.upstream.test/*' => Http::response(self::ZIP),
        ]);

        $this->getJson('/p2/symfony/console.json')->assertOk();

        Cache::lock('mirror:archive:symfony/console:'.self::REFERENCE, 300)->get();

        // Waste, and the alternative is worse: the other two options are
        // 404ing a package a build needs and holding a PHP worker open for as
        // long as somebody else's transfer takes.
        $this->get('/dist/symfony/console/'.self::REFERENCE.'.zip')->assertOk();
    }

    public function test_a_cold_cache_does_not_expire_all_at_once(): void
    {
        config()->set('registry.mirror.metadata_ttl_minutes', 60);

        $this->mirroring();

        $upstream = Upstream::query()->sole();

        // What a single `composer update` leaves behind: a few hundred rows
        // fetched inside the same second. Without a spread they lapse in the
        // same second too, and the next build revalidates the whole dependency
        // graph in one burst against one upstream.
        $names = [
            'symfony/console', 'symfony/finder', 'laravel/framework', 'monolog/monolog',
            'guzzlehttp/guzzle', 'psr/log', 'nesbot/carbon', 'doctrine/dbal',
        ];

        $fresh = [];

        foreach ($names as $name) {
            $mirrored = MirroredPackage::factory()->create([
                'upstream_id' => $upstream->getKey(),
                'name' => $name,
                'is_dev' => false,
                'payload' => json_encode($this->upstreamDocument($name)),
                'fetched_at' => now()->subMinutes(57),
            ]);

            $fresh[$name] = $mirrored->isFresh();

            // Asked twice on purpose: a spread drawn at random would let one
            // document be fresh when it is looked up and stale when it is
            // checked again, which is a bug rather than a spread.
            $this->assertSame($fresh[$name], $mirrored->isFresh());
        }

        $this->assertContains(true, $fresh);
        $this->assertContains(false, $fresh);
    }

    public function test_advisories_are_passed_through_for_mirrored_packages(): void
    {
        $this->mirroring();
        $this->makeLocalPackage('acme/widgets');

        $this->fakeUpstream([
            'upstream.test/security-advisories' => Http::response([
                'advisories' => [
                    'symfony/console' => [[
                        'advisoryId' => 'PKSA-upstream-1',
                        'packageName' => 'symfony/console',
                        'affectedVersions' => '<6.0.1',
                        'title' => 'Something upstream knows about',
                        'sources' => [],
                        'reportedAt' => '2026-01-01 00:00:00',
                    ]],
                ],
            ]),
        ]);

        $response = $this->postJson('/security-advisories', [
            'packages' => ['symfony/console', 'acme/widgets'],
        ])->assertOk();

        $advisories = (array) $response->json('advisories');

        // Without the passthrough, `composer audit` — which now runs inside
        // every `composer update` — would report nothing for the mirrored
        // majority of a project's graph, indistinguishably from nobody having
        // checked.
        $this->assertSame('PKSA-upstream-1', $advisories['symfony/console'][0]['advisoryId']);

        // The local package is still answered locally, and answered even
        // though it is clean: an empty list is how Composer is told this
        // repository covers the name.
        $this->assertSame([], $advisories['acme/widgets']);
    }

    public function test_a_local_packages_advisories_are_never_asked_of_an_upstream(): void
    {
        $this->mirroring();
        $this->makeLocalPackage('acme/widgets');

        // Nothing stubbed at all: asking the upstream about a name this
        // registry publishes would be a stray request, and would also invite
        // an upstream to make claims about our own packages.
        $this->postJson('/security-advisories', ['packages' => ['acme/widgets']])
            ->assertOk()
            ->assertJsonPath('advisories.acme/widgets', []);
    }

    public function test_the_basic_username_defaults_to_token_and_can_be_named(): void
    {
        $repository = Repository::default();
        $upstream = Upstream::factory()->create([
            'repository_id' => $repository->getKey(),
            'url' => self::UPSTREAM,
            'token' => 'licence-key',
        ]);

        $this->fakeUpstream([
            // A fresh response each time: a faked body is a stream, read once.
            'upstream.test/p2/*' => fn () => Http::response($this->upstreamDocument()),
        ]);

        $this->getJson('/p2/symfony/console.json')->assertOk();

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/p2/')
            && $request->header('Authorization') === ['Basic '.base64_encode('token:licence-key')]);

        // A licence server such as Flux checks the username against the key.
        $upstream->update(['username' => 'me@example.com']);
        MirroredPackage::query()->delete();

        $this->getJson('/p2/symfony/console.json')->assertOk();

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/p2/')
            && $request->header('Authorization') === ['Basic '.base64_encode('me@example.com:licence-key')]);
    }

    /**
     * A repository mirroring one upstream that keeps its versions, already
     * holding a stale copy of v6.0.0.
     */
    private function keeping(): Repository
    {
        $repository = $this->mirroring();
        $repository->upstreams->first()?->update(['keep_versions' => true]);

        $payload = json_encode($this->upstreamDocument(), JSON_THROW_ON_ERROR);

        MirroredPackage::factory()->stale()->create([
            'upstream_id' => $repository->upstreams->first()?->getKey(),
            'name' => 'symfony/console',
            'is_dev' => false,
            'payload' => $payload,
            'digest' => hash('xxh128', $payload),
        ]);

        return $repository;
    }

    public function test_a_kept_release_survives_the_upstream_withdrawing_or_retagging_it(): void
    {
        $this->keeping();

        $next = $this->upstreamDocument();
        $retagged = $next['packages']['symfony/console'][0];
        $retagged['dist']['reference'] = str_repeat('b', 40);
        $next['packages']['symfony/console'] = [
            ['version' => 'v7.0.0', 'version_normalized' => '7.0.0.0', 'name' => 'symfony/console',
                'dist' => ['type' => 'zip', 'url' => 'https://cdn.upstream.test/zipball/'.str_repeat('c', 40), 'reference' => str_repeat('c', 40), 'shasum' => sha1('seven')]],
            $retagged,
        ];
        $next['minified'] = null;

        $this->fakeUpstream(['upstream.test/p2/symfony/console.json' => Http::response($next)]);

        // The stale copy answers the first request; the refresh it queued
        // runs behind the response (inline here, on the sync queue), so the
        // merged document is what the next request serves.
        $this->getJson('/p2/symfony/console.json')->assertOk();

        $versions = collect($this->versionsOf($this->getJson('/p2/symfony/console.json')->assertOk()))->keyBy('version');

        $this->assertTrue($versions->has('v7.0.0'));
        // The re-tag is refused: v6.0.0 still points at what was first cached.
        $this->assertSame(self::REFERENCE, $versions['v6.0.0']['dist']['reference']);
    }

    public function test_a_kept_package_outlives_the_upstream_deleting_it(): void
    {
        $this->keeping();

        $this->fakeUpstream(['upstream.test/p2/symfony/console.json' => Http::response('', 404)]);

        $versions = $this->versionsOf($this->getJson('/p2/symfony/console.json')->assertOk());

        $this->assertSame('v6.0.0', $versions[0]['version']);
    }

    public function test_forgetting_a_kept_release_lets_the_upstream_supply_it_again(): void
    {
        $this->keeping();

        $retagged = $this->upstreamDocument();
        $retagged['packages']['symfony/console'][0]['dist']['reference'] = str_repeat('b', 40);

        $this->fakeUpstream(['upstream.test/p2/symfony/console.json' => Http::response($retagged)]);

        $this->artisan('mirror:forget', ['package' => 'symfony/console', 'version' => '6.0.0'])->assertSuccessful();

        // The forgotten release is gone from the very next response — the
        // stored document was cut, and that is what the stale-serving first
        // request answers with while the upstream is re-read behind it.
        $this->getJson('/p2/symfony/console.json')->assertOk();

        $versions = $this->versionsOf($this->getJson('/p2/symfony/console.json')->assertOk());

        $this->assertSame(str_repeat('b', 40), $versions[0]['dist']['reference']);
    }

    public function test_a_kept_upstream_is_left_alone_by_pruning(): void
    {
        $repository = $this->keeping();
        MirroredPackage::query()->update(['used_at' => now()->subDays(365)]);

        $this->artisan('mirror:prune')->assertSuccessful();

        $this->assertDatabaseCount('mirrored_packages', 1);

        $this->artisan('mirror:forget', ['package' => 'symfony/console'])->assertSuccessful();

        $this->assertDatabaseCount('mirrored_packages', 0);
    }

    /**
     * One v1 version entry: keyed by version in the document, dist included.
     *
     * @return array<string, mixed>
     */
    private function v1Version(string $version, string $reference = self::REFERENCE): array
    {
        return [
            'name' => 'livewire/flux-pro',
            'version' => $version,
            'dist' => ['type' => 'zip', 'url' => self::UPSTREAM.'/dist/'.$reference.'.zip', 'reference' => $reference, 'shasum' => sha1(self::ZIP)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function v1Packages(): array
    {
        return ['packages' => ['livewire/flux-pro' => [
            '2.1.0' => $this->v1Version('2.1.0'),
            'dev-main' => $this->v1Version('dev-main', str_repeat('d', 40)),
        ]]];
    }

    public function test_a_v1_repository_listing_its_packages_inline_is_mirrored_split_into_releases_and_branches(): void
    {
        $this->mirroring();
        Http::fake(['upstream.test/packages.json' => fn () => Http::response($this->v1Packages())]);

        $releases = $this->versionsOf($this->getJson('/p2/livewire/flux-pro.json')->assertOk(), 'livewire/flux-pro');
        $branches = $this->versionsOf($this->getJson('/p2/livewire/flux-pro~dev.json')->assertOk(), 'livewire/flux-pro');

        $this->assertSame(['2.1.0'], array_column($releases, 'version'));
        $this->assertSame(['dev-main'], array_column($branches, 'version'));
        $this->assertSame(url('/dist/livewire/flux-pro/'.self::REFERENCE.'.zip'), $releases[0]['dist']['url']);

        $this->getJson('/p2/livewire/nothing.json')->assertNotFound();
    }

    public function test_a_satis_style_v1_repository_is_read_through_its_verified_includes(): void
    {
        $this->mirroring();

        $include = json_encode($this->v1Packages(), JSON_THROW_ON_ERROR);

        Http::fake([
            'upstream.test/packages.json' => fn () => Http::response(['packages' => [], 'includes' => ['include/all$abc.json' => ['sha1' => sha1($include)]]]),
            'upstream.test/include/*' => Http::response($include),
        ]);

        $releases = $this->versionsOf($this->getJson('/p2/livewire/flux-pro.json')->assertOk(), 'livewire/flux-pro');

        $this->assertSame('2.1.0', $releases[0]['version']);
    }

    public function test_a_v1_include_that_does_not_match_its_sha1_is_refused(): void
    {
        $this->mirroring();

        Http::fake([
            'upstream.test/packages.json' => fn () => Http::response(['includes' => ['include/all$abc.json' => ['sha1' => sha1('something else')]]]),
            'upstream.test/include/*' => Http::response($this->v1Packages()),
        ]);

        $this->getJson('/p2/livewire/flux-pro.json')->assertNotFound();

        // Treated as the upstream being broken, never as the package being absent.
        $this->assertDatabaseCount('mirrored_packages', 0);
    }

    public function test_a_v1_repository_with_lazy_providers_is_asked_one_package_at_a_time(): void
    {
        $this->mirroring();

        Http::fake([
            'upstream.test/packages.json' => fn () => Http::response(['packages' => [], 'providers-lazy-url' => '/p/%package%.json']),
            'upstream.test/p/livewire/flux-pro.json' => Http::response($this->v1Packages()),
            'upstream.test/p/*' => Http::response('', 404),
        ]);

        $this->assertSame('2.1.0', $this->versionsOf($this->getJson('/p2/livewire/flux-pro.json')->assertOk(), 'livewire/flux-pro')[0]['version']);
        $this->getJson('/p2/livewire/nothing.json')->assertNotFound();
    }

    public function test_a_v1_repository_with_hashed_providers_is_read_and_verified(): void
    {
        $this->mirroring();

        $document = json_encode($this->v1Packages(), JSON_THROW_ON_ERROR);
        $providers = json_encode(['providers' => ['livewire/flux-pro' => ['sha256' => hash('sha256', $document)]]], JSON_THROW_ON_ERROR);

        Http::fake([
            'upstream.test/packages.json' => fn () => Http::response([
                'packages' => [],
                'providers-url' => '/p/%package%$%hash%.json',
                'provider-includes' => ['p/provider-all$%hash%.json' => ['sha256' => hash('sha256', $providers)]],
            ]),
            'upstream.test/p/provider-all*' => Http::response($providers),
            'upstream.test/p/livewire/flux-pro*' => Http::response($document),
        ]);

        $this->assertSame('2.1.0', $this->versionsOf($this->getJson('/p2/livewire/flux-pro.json')->assertOk(), 'livewire/flux-pro')[0]['version']);
    }

    public function test_the_protocol_is_detected_preferring_v2_and_can_be_forced_to_v1(): void
    {
        $repository = $this->mirroring();

        $include = json_encode($this->v1Packages(), JSON_THROW_ON_ERROR);
        $v2 = $this->upstreamDocument('livewire/flux-pro');
        $v2['packages']['livewire/flux-pro'][0]['version'] = '9.9.9';

        Http::fake([
            // Satis serves both.
            'upstream.test/packages.json' => fn () => Http::response(['metadata-url' => '/p2/%package%.json', 'includes' => ['include/all.json' => ['sha1' => sha1($include)]]]),
            'upstream.test/p2/*' => fn () => Http::response($v2),
            'upstream.test/include/*' => fn () => Http::response($include),
        ]);

        $this->assertSame('9.9.9', $this->versionsOf($this->getJson('/p2/livewire/flux-pro.json')->assertOk(), 'livewire/flux-pro')[0]['version']);

        $repository->upstreams->first()?->update(['protocol' => 'v1']);
        MirroredPackage::query()->delete();

        $this->assertSame('2.1.0', $this->versionsOf($this->getJson('/p2/livewire/flux-pro.json')->assertOk(), 'livewire/flux-pro')[0]['version']);
    }

    public function test_probing_an_upstream_recommends_a_protocol_and_explains_a_refusal(): void
    {
        $upstream = new Upstream(['url' => self::UPSTREAM]);
        $probe = fn (): array => (new UpstreamClient($upstream, app(EgressPolicy::class)))->probe();

        Http::fakeSequence('upstream.test/packages.json')
            ->push(['metadata-url' => '/p2/%package%.json', 'includes' => ['a.json' => []]])
            ->push(['includes' => ['a.json' => []]])
            ->push('Unauthorized', 401)
            ->push('<html>', 200);

        $this->assertSame(['v2', true, true], [($r = $probe())['recommended'], $r['v2'], $r['v1']]);
        $this->assertSame('v1', $probe()['recommended']);
        $this->assertStringContainsString('refused the credentials', (string) $probe()['error']);
        $this->assertNotNull($probe()['error']);
    }

    public function test_forgetting_a_release_from_a_v1_upstream_rereads_its_index(): void
    {
        $repository = $this->mirroring();
        $repository->upstreams->first()?->update(['keep_versions' => true]);

        $retagged = $this->v1Packages();
        $retagged['packages']['livewire/flux-pro']['2.1.0']['dist']['reference'] = str_repeat('b', 40);

        $index = $this->v1Packages();
        Http::fake(['upstream.test/packages.json' => function () use (&$index) {
            return Http::response($index);
        }]);

        $this->getJson('/p2/livewire/flux-pro.json')->assertOk();

        // The upstream re-tags 2.1.0; the operator forgets the pinned copy to take it.
        $index = $retagged;
        $this->artisan('mirror:forget', ['package' => 'livewire/flux-pro', 'version' => '2.1.0'])->assertSuccessful();

        // First request serves the cut document and re-reads the index
        // behind the response; the next one has the upstream's re-tag.
        $this->getJson('/p2/livewire/flux-pro.json')->assertOk();

        $versions = $this->versionsOf($this->getJson('/p2/livewire/flux-pro.json')->assertOk(), 'livewire/flux-pro');

        $this->assertSame(str_repeat('b', 40), $versions[0]['dist']['reference']);
    }

    public function test_a_guessed_layout_never_records_a_package_as_missing(): void
    {
        $this->mirroring();

        Http::fake([
            // A v1-only upstream whose root is briefly down: the /p2 guess 404s.
            'upstream.test/packages.json' => Http::response('', 503),
            'upstream.test/p2/*' => Http::response('', 404),
        ]);

        $this->getJson('/p2/livewire/flux-pro.json')->assertNotFound();

        $this->assertDatabaseCount('mirrored_packages', 0);
    }

    public function test_a_guessed_404_does_not_stop_other_packages_resolving_through_the_guess(): void
    {
        $this->mirroring();

        Http::fake([
            'upstream.test/packages.json' => Http::response('', 503),
            'upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument()),
            'upstream.test/p2/*' => Http::response('', 404),
        ]);

        $this->getJson('/p2/nope/nothing.json')->assertNotFound();

        // The upstream answered, so it is not in backoff: the next name is asked.
        $this->getJson('/p2/symfony/console.json')->assertOk();
    }

    public function test_a_v1_upstream_whose_root_is_down_is_never_asked_a_v2_question(): void
    {
        $repository = $this->mirroring();
        $repository->upstreams->first()?->update(['protocol' => 'v1']);

        Http::fake([
            'upstream.test/packages.json' => Http::response('', 503),
            'upstream.test/p2/*' => Http::response('', 404),
        ]);

        $this->getJson('/p2/livewire/flux-pro.json')->assertNotFound();

        $this->assertDatabaseCount('mirrored_packages', 0);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/p2/'));
    }

    public function test_an_upstream_limited_to_named_packages_is_never_asked_about_anything_else(): void
    {
        $repository = $this->mirroring();
        $repository->upstreams->first()?->update(['packages' => ['symfony/*']]);

        // Nothing stubbed for this name: a request to the upstream would fail the test.
        $this->getJson('/p2/livewire/flux-pro.json')->assertNotFound();
        Http::assertNothingSent();

        $this->fakeUpstream(['upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument())]);

        $this->getJson('/p2/symfony/console.json')->assertOk();
    }

    public function test_each_name_is_routed_only_to_the_upstreams_that_cover_it(): void
    {
        $repository = Repository::default();

        Upstream::factory()->create([
            'repository_id' => $repository->getKey(),
            'name' => 'flux',
            'url' => 'https://flux.test',
            'packages' => ['livewire/flux*'],
            'position' => 0,
        ]);
        Upstream::factory()->create([
            'repository_id' => $repository->getKey(),
            'name' => 'symfony mirror',
            'url' => self::UPSTREAM,
            'packages' => ['symfony/*'],
            'position' => 1,
        ]);

        $this->fakeUpstream(['upstream.test/p2/symfony/console.json' => Http::response($this->upstreamDocument())]);

        $this->getJson('/p2/symfony/console.json')->assertOk();

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'flux.test'));
    }

    public function test_packages_json_advertises_upstream_patterns_when_every_upstream_names_its_packages(): void
    {
        $repository = $this->mirroring();
        $this->makeLocalPackage('acme/widgets');

        $repository->upstreams->first()?->update(['packages' => ['Livewire/Flux*', 'ralphjsmit/*', '']]);

        $this->getJson('/packages.json')
            ->assertOk()
            ->assertJsonPath('available-package-patterns', ['acme/*', 'livewire/flux*', 'ralphjsmit/*']);

        // One unrestricted upstream may have anything, so nothing narrower is true.
        Upstream::factory()->create(['repository_id' => $repository->getKey(), 'url' => 'https://other.test']);

        $this->getJson('/packages.json')
            ->assertOk()
            ->assertJsonPath('available-package-patterns', ['*/*']);
    }

    public function test_an_empty_package_list_answers_for_anything(): void
    {
        $repository = $this->mirroring();
        $upstream = $repository->upstreams->first();
        $upstream?->update(['packages' => ['', ' ']]);

        $this->assertNull($upstream?->refresh()->packages);
        $this->assertTrue((bool) $upstream?->covers('symfony/console'));
    }
}
