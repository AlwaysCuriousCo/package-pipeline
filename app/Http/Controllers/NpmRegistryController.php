<?php

namespace App\Http\Controllers;

use App\Enums\Ecosystem;
use App\Events\PackageDownloaded;
use App\Models\MirroredArchive;
use App\Models\MirroredPackage;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Repository;
use App\Models\ReservedVendor;
use App\Models\Token;
use App\Services\ArchiveStore;
use App\Services\CreateNpmVersion;
use App\Services\Mirror\NpmMirror;
use App\Support\NpmName;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves the app as an npm registry, so a project can point at it with:
 *   npm config set registry <this-app's-url>/npm/
 * or scope it:
 *   npm config set @acme:registry <this-app's-url>/npm/
 * with the token as //host/npm/:_authToken, which arrives as the same bearer
 * credential the Composer endpoints already read.
 *
 * The same repository mounts, tokens, visibility scoping, archive storage and
 * download accounting as the Composer surface — only the protocol layer is
 * npm's: a packument per package, a tarball per version, and `npm publish`'s
 * PUT. Mounted under /npm inside each repository's prefix, because npm's
 * paths are relative to whatever registry URL the client was configured with
 * rather than dictated absolute paths, which Composer's are.
 *
 * @see ComposerRepositoryController the sibling surface this mirrors
 */
class NpmRegistryController extends Controller
{
    /**
     * Bumped whenever the rendered packument changes shape; folded into the
     * ETag and the payload-cache key so a deploy supersedes every entry.
     */
    private const PAYLOAD_REVISION = 1;

    /**
     * The Last-Modified floor — when PAYLOAD_REVISION last moved, for the
     * client that revalidates by date alone. @see ComposerRepositoryController
     */
    private const REVISION_EPOCH = '2026-11-29T00:00:00Z';

    public function __construct(
        private readonly ArchiveStore $archives,
        private readonly NpmMirror $mirror,
    ) {}

    /**
     * The packument — every version's manifest, the dist-tags, and the
     * tarball URLs. The one document `npm install` resolves from.
     *
     * Conditional, in the Composer surface's exact shape: one aggregate over
     * the version rows decides the validators, a 304 skips hydrating and
     * re-rendering every manifest, and a full answer is rendered at most once
     * per change because the payload cache is keyed by the ETag it was cut
     * from — superseded, never invalidated.
     */
    public function packument(Request $request, string $name): JsonResponse|Response
    {
        $repository = $this->repository($request);
        $name = $this->resolvedName($name);

        $record = $this->servedPackage($request, $repository, $name);

        // Only a name nothing local answers for falls through to the npm
        // upstreams, and the mirror refuses again on its own terms — an
        // invisible local package still 404s, and 404s without an upstream
        // having been asked anything. @see ComposerRepositoryController
        if (! $record instanceof Package) {
            return $this->mirroredPackument($request, $repository, $name);
        }

        $state = (array) $record->versions()
            ->toBase()
            ->selectRaw('count(*) as version_count, max(updated_at) as changed_at, coalesce(max(id), 0) as newest_id')
            ->first();

        abort_if((int) ($state['version_count'] ?? 0) === 0, 404, "Package {$name} has no published versions.");

        $etag = hash('xxh128', implode('|', [
            self::PAYLOAD_REVISION,
            $repository->url('/npm/'),
            $record->getKey(),
            $record->updated_at?->getTimestamp() ?? 0,
            // The body reads these off the package row; by value for the
            // reason /p2 folds the name in — timestamps are second-resolution
            // and the payload cache holds entries for days.
            (string) $record->name,
            (string) $record->description,
            (string) $record->latest_version,
            (int) ($state['version_count'] ?? 0),
            (string) ($state['changed_at'] ?? ''),
            (int) ($state['newest_id'] ?? 0),
        ]));

        $response = response('', 200, [
            'Content-Type' => 'application/json',
            // Private for the reason every Composer response is: what this
            // URL answers depends on who asked.
            'Cache-Control' => 'private, no-cache',
            'Vary' => 'Authorization',
        ]);

        $changed = $state['changed_at'] ?? null;

        $response->setLastModified(max(array_filter([
            CarbonImmutable::parse(self::REVISION_EPOCH),
            $record->updated_at,
            $repository->updated_at,
            is_string($changed) ? CarbonImmutable::parse($changed) : null,
        ])));
        $response->setEtag($etag, weak: true);

        if ($response->isNotModified($request)) {
            return $response;
        }

        return $response->setContent($this->payload($repository, $record, $etag));
    }

    /**
     * The packument's bytes, rendered at most once per change — the key
     * carries the validator, so an entry is superseded rather than busted.
     */
    private function payload(Repository $repository, Package $record, string $etag): string
    {
        $key = 'npm:packument:'.$record->getKey().":{$etag}";

        $cached = cache()->get($key);

        if (is_string($cached)) {
            return $cached;
        }

        $versions = [];
        $time = [];

        foreach ($record->versions()->orderedByVersion('asc')->get() as $version) {
            $versions[$version->version] = $this->manifest($repository, $record, $version);

            if ($version->released_at !== null) {
                $time[$version->version] = $version->released_at->utc()->toIso8601String();
            }
        }

        // The stored name, not the URL's spelling, for the reason /p2 serves
        // it: the body must be a function of what is stored.
        $stored = (string) $record->name;

        // `latest` is what a bare `npm install` resolves, so it must always
        // exist: the recorded latest release, or the highest version stored.
        $latest = $record->latest_version !== null && isset($versions[$record->latest_version])
            ? $record->latest_version
            : (string) array_key_last($versions);

        $json = json_encode([
            'name' => $stored,
            'description' => (string) $record->description,
            'dist-tags' => ['latest' => $latest],
            'versions' => $versions,
            'time' => (object) $time,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        if (strlen($json) <= (int) config('registry.metadata_cache.max_kilobytes') * 1024) {
            cache()->put($key, $json, now()->addDays((int) config('registry.metadata_cache.days')));
        }

        return $json;
    }

    /**
     * One version's manifest as the packument serves it: what was published,
     * plus a `dist` built fresh for the mount the request came through.
     *
     * @return array<string, mixed>
     */
    private function manifest(Repository $repository, Package $package, PackageVersion $version): array
    {
        $manifest = $version->metadata;

        // Stored beside the manifest at publish; served inside dist, where
        // npm reads it. @see CreateNpmVersion
        $integrity = $manifest['_integrity'] ?? null;
        unset($manifest['_integrity']);

        return [
            ...$manifest,
            'name' => (string) $package->name,
            'version' => $version->version,
            'dist' => [
                'tarball' => $repository->url($this->tarballPath($package, $version)),
                ...($version->shasum ? ['shasum' => $version->shasum] : []),
                ...(is_string($integrity) ? ['integrity' => $integrity] : []),
            ],
        ];
    }

    /**
     * The path a version's tarball is served at, inside the repository's
     * mount. npm's convention — /{name}/-/{basename}-{version}.tgz — which
     * tarball() below parses back apart.
     */
    private function tarballPath(Package $package, PackageVersion $version): string
    {
        return "/npm/{$package->name}/-/".ArchiveStore::slug((string) $package->name)."-{$version->version}.tgz";
    }

    /**
     * Serve a version's stored tarball, exactly as the Composer dist endpoint
     * serves a zip: visibility first, the download counted only for a GET,
     * and the transfer handed to the disk when it can sign URLs of its own.
     */
    public function tarball(Request $request, string $name, string $filename): StreamedResponse|RedirectResponse
    {
        $repository = $this->repository($request);
        $name = $this->resolvedName($name);

        $record = $this->servedPackage($request, $repository, $name);

        if (! $record instanceof Package) {
            return $this->mirroredTarball($request, $repository, $name, $filename);
        }

        // The filename is {basename}-{version}.tgz; the basename is known, so
        // what is left between it and the suffix is the version asked for.
        $stem = Str::beforeLast($filename, '.tgz');
        $prefix = ArchiveStore::slug((string) $record->name).'-';

        abort_unless(str_starts_with($stem, $prefix), 404, "No tarball named {$filename} belongs to {$record->name}.");

        $versionString = substr($stem, strlen($prefix));

        $version = $record->versions()
            ->where('version', $versionString)
            ->whereNotNull('archive_path')
            ->first();

        abort_unless(
            $version instanceof PackageVersion && $this->archives->disk()->exists((string) $version->archive_path),
            404,
            "No archive is stored for {$record->name}@{$versionString}.",
        );

        if ($request->isMethod('GET')) {
            PackageDownloaded::dispatch(
                $record->id,
                $version->id,
                $version->version,
                $this->token($request)?->token_prefix,
            );
        }

        $download = ArchiveStore::downloadFilename((string) $record->name, $version->version, 'tgz');

        $url = $this->archives->temporaryUrl((string) $version->archive_path, $download);

        if ($url !== null) {
            return redirect()->away($url, headers: ['Cache-Control' => 'no-store']);
        }

        return $this->archives->disk()->download((string) $version->archive_path, $download, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    }

    /**
     * `npm publish` — a PUT of one document carrying the version manifest and
     * the tarball as a base64 attachment.
     *
     * Requires a token with the write ability; the middleware never lets an
     * unauthenticated request through to here. The same scope rules as the
     * Composer upload: an existing package is a write to that package, a new
     * name is a write to the repository.
     */
    public function publish(Request $request, CreateNpmVersion $creator, string $name): JsonResponse
    {
        $name = $this->resolvedName($name);

        abort_unless(NpmName::valid($name), 400, "\"{$name}\" is not a valid npm package name.");

        $document = $request->json()->all();

        if (($document['name'] ?? null) !== $name) {
            throw ValidationException::withMessages([
                'name' => 'The published document names "'.($document['name'] ?? '')."\", but the publish is addressed to \"{$name}\".",
            ]);
        }

        $versions = is_array($document['versions'] ?? null) ? $document['versions'] : [];

        // npm publishes exactly one version per request; refusing more is not
        // a lost feature, it is the protocol.
        if (count($versions) !== 1 || ! is_array(reset($versions))) {
            throw ValidationException::withMessages([
                'versions' => 'A publish must carry exactly one version manifest.',
            ]);
        }

        $repository = $this->repository($request);

        $existing = $repository->packages()->where('packages.name', $name)->first();

        // ponytail: names are unique per repository across ecosystems — an
        // unscoped npm name can collide with a PyPI project's — so the wrong
        // ecosystem's package refuses the name rather than tripping the
        // unique index; scope the indexes by ecosystem if that bites.
        abort_if(
            $existing instanceof Package && $existing->ecosystem !== Ecosystem::Npm,
            409,
            "\"{$name}\" is already served by this repository as a {$existing?->ecosystem->value} package; one repository answers for one package per name.",
        );

        abort_unless(
            $this->mayPublishTo($request, $repository, $existing),
            403,
            'This token may not publish into this repository.',
        );

        // A scoped name's @scope is its vendor, and a reservation governs
        // what may be introduced under one — only for a name nothing here
        // serves yet, exactly as the Composer upload has it.
        if (! $existing instanceof Package) {
            $conflict = ReservedVendor::conflictFor($name, (int) $repository->id);

            abort_if($conflict instanceof ReservedVendor, 403, $conflict?->refusal($name) ?? '');
        }

        $tarball = $this->attachedTarball($document);

        try {
            $version = $creator->create($repository, $name, (array) reset($versions), $tarball);
        } finally {
            @unlink($tarball);
        }

        return response()->json([
            'name' => $name,
            'version' => $version->version,
            'shasum' => $version->shasum,
        ], 201);
    }

    /**
     * The publish document's tarball, decoded onto local disk — returning the
     * path, which the caller owns and unlinks.
     *
     * @param  array<string, mixed>  $document
     */
    private function attachedTarball(array $document): string
    {
        $attachments = is_array($document['_attachments'] ?? null) ? $document['_attachments'] : [];
        $attachment = reset($attachments);

        $data = is_array($attachment) ? ($attachment['data'] ?? null) : null;

        // Strict, because a tarball that silently dropped invalid characters
        // would store bytes whose shasum matches nothing the client sent.
        $bytes = is_string($data) ? base64_decode($data, true) : false;

        if ($bytes === false || $bytes === '') {
            throw ValidationException::withMessages([
                '_attachments' => 'The publish carries no readable tarball attachment.',
            ]);
        }

        // The same ceiling the Composer upload enforces, applied to the
        // decoded size — the base64 wrapper is a third bigger and not what
        // an operator sizing a package thinks in.
        $ceiling = (int) config('registry.upload_max_megabytes') * 1024 * 1024;

        if (strlen($bytes) > $ceiling) {
            throw ValidationException::withMessages([
                '_attachments' => 'The tarball exceeds the '.((int) config('registry.upload_max_megabytes')).' MB upload ceiling.',
            ]);
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'npm-publish-');

        file_put_contents($path, $bytes);

        return $path;
    }

    /**
     * Whether the authenticated principal's scope reaches this publish —
     * the same two rules the Composer upload applies.
     *
     * @see Token::mayWriteTo() where both live
     */
    private function mayPublishTo(Request $request, Repository $repository, ?Package $existing): bool
    {
        $token = $this->token($request);

        if (! $token instanceof Token) {
            return false;
        }

        return $existing instanceof Package
            ? $token->mayWriteToPackage($existing)
            : $token->mayWriteTo($repository);
    }

    /**
     * The one spelling this registry answers a URL's name under. Lowercased
     * for the reason the Composer endpoints fold their URLs — the stored
     * name is canonical and the lookup is an indexed equality — and
     * rawurldecode()d for the client that sends a scoped name with its slash
     * still encoded after the router declined to decode it.
     */
    private function resolvedName(string $name): string
    {
        return mb_strtolower(rawurldecode($name));
    }

    /**
     * The npm package this repository serves under the name, or null — which
     * the caller answers with the mirror, whose own refusals cover the rest.
     */
    private function servedPackage(Request $request, Repository $repository, string $name): ?Package
    {
        return $repository->packages()
            ->ofEcosystem(Ecosystem::Npm)
            ->visibleTo($this->token($request), $repository)
            ->where('name', $name)
            ->first();
    }

    /**
     * A packument this repository does not publish, served from an npm
     * upstream with its tarballs pointed back here.
     *
     * Word for word what a package that is simply not here says: nothing
     * distinguishes "no upstream has it", "mirroring is off" and "the name
     * is local but invisible to you".
     */
    private function mirroredPackument(Request $request, Repository $repository, string $name): Response
    {
        $mirrored = $this->mayReadMirrored($request, $repository)
            ? $this->mirror->packument($repository, $name)
            : null;

        abort_unless($mirrored instanceof MirroredPackage, 404, "Package {$name} is not served by this registry.");

        // Conditional on the digest of the upstream bytes, as the mirrored
        // /p2 endpoint is: a 304 skips even the render-cache read.
        $response = response('', 200, [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'private, no-cache',
            'Vary' => 'Authorization',
        ]);

        $response->setLastModified(max(array_filter([
            CarbonImmutable::parse(self::REVISION_EPOCH),
            $mirrored->changed_at,
            $repository->updated_at,
        ])));
        $response->setEtag(hash('xxh128', implode('|', [
            self::PAYLOAD_REVISION,
            $repository->url('/npm/'),
            (string) $mirrored->name,
            (string) $mirrored->digest,
        ])), weak: true);

        if ($response->isNotModified($request)) {
            return $response;
        }

        return $response->setContent($this->mirror->render($repository, $mirrored));
    }

    /**
     * An upstream tarball, served from this registry's own disk — fetched,
     * verified and stored on first request, exactly as the Composer mirror
     * serves a dist. Downloads are not counted, for the reason the Composer
     * mirror's are not: `total_downloads` is a statement about packages this
     * registry publishes.
     */
    private function mirroredTarball(Request $request, Repository $repository, string $name, string $filename): StreamedResponse|RedirectResponse
    {
        $archive = $this->mayReadMirrored($request, $repository)
            ? $this->mirror->tarball($repository, $name, $filename)
            : null;

        abort_unless($archive instanceof MirroredArchive, 404, "No tarball is stored for {$name}, and none could be mirrored.");

        $path = (string) $archive->path;

        $url = $this->archives->temporaryUrl($path, $filename);

        if ($url !== null) {
            return redirect()->away($url, headers: ['Cache-Control' => 'no-store']);
        }

        return $this->archives->disk()->download($path, $filename, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    }

    /**
     * Whether this request's principal may be served mirrored content at all
     * — the repository is the unit, for the reasons the Composer controller
     * spells out on its own copy of this check.
     *
     * @see ComposerRepositoryController::mayReadMirrored()
     */
    private function mayReadMirrored(Request $request, Repository $repository): bool
    {
        return Repository::query()
            ->whereKey($repository->getKey())
            ->visibleTo($this->token($request))
            ->exists();
    }

    /**
     * The repository this request is addressed to, resolved by the middleware.
     */
    private function repository(Request $request): Repository
    {
        return $request->attributes->get('composerRepository');
    }

    /**
     * The access token the request authenticated with, if any.
     */
    private function token(Request $request): ?Token
    {
        return $request->attributes->get('composerToken');
    }
}
