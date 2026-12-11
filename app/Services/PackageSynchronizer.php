<?php

namespace App\Services;

use App\Models\Package;
use App\Models\PackageVersion;
use App\Sources\RepositoryClient;
use App\Support\ComposerName;
use App\Support\VersionNormalizer;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Rebuilds a package's stored versions from its repository.
 *
 * The work is cut into steps — discover, prune, import one ref, finalize — so
 * that the queued batch (app/Jobs/PackageSyncBatch.php) can run one ImportVersion
 * job per ref while sync() composes the same steps inline for the console
 * command and the tests. Either way there is exactly one implementation of
 * version building.
 */
class PackageSynchronizer
{
    /**
     * The columns finalize() writes that describe what the package publishes,
     * as against the bookkeeping it writes beside them.
     *
     * `name` and `description` are rendered into what /p2 serves; `type` is
     * what search filters on; `latest_version` is the constraint the panel
     * tells a consumer to require. A move in any of them is news.
     *
     * @var list<string>
     */
    private const PUBLISHED_COLUMNS = ['name', 'description', 'type', 'latest_version'];

    public function __construct(
        private readonly ArchiveStore $archives,
        private readonly ArchiveSubtree $subtrees = new ArchiveSubtree,
        private readonly VersionNormalizer $normalizer = new VersionNormalizer,
        private readonly PackagePage $pages = new PackagePage,
        private readonly PackagePresentation $presentations = new PackagePresentation,
        private readonly WordPressArchive $wordpress = new WordPressArchive,
        private readonly GitHubRepositoryAdvisories $advisories = new GitHubRepositoryAdvisories,
    ) {}

    /**
     * Pull tags and branches from GitHub and rebuild the package's stored
     * versions, inline. The failure reason is recorded on the package before
     * the exception bubbles up to the caller.
     *
     * A ref that fails to import does not fail the sync: the others still
     * land, and finalize() notes the failures on the package. Only a sync
     * that produces no versions at all throws.
     */
    public function sync(Package $package, bool $force = false): SyncOutcome
    {
        try {
            $known = array_map(strval(...), $package->versions()->pluck('version')->all());

            $refs = $this->discover($package);

            $this->resolveComposerName($package);
            $this->prune($package, array_map(strval(...), array_keys($refs)));

            $changed = $this->changed($package, $refs, $force);

            $failed = 0;
            $lastError = null;

            foreach ($changed as $version => $ref) {
                try {
                    $this->import($package, (string) $version, $ref, $force);
                } catch (Throwable $exception) {
                    $failed++;
                    $lastError = $exception;
                }
            }

            // When nothing survived, the sync failed for whatever reason the
            // last ref did — "no versions" would bury the actual error.
            if ($lastError !== null && $package->versions()->count() === 0) {
                throw $lastError;
            }

            return $this->finalize($package, $known, count($changed), $failed);
        } catch (Throwable $exception) {
            $package->recordBookkeeping(['sync_error' => $exception->getMessage()]);

            throw $exception;
        }
    }

    /**
     * Every version the repository currently publishes, read from its tags and
     * branches, as [version => ['reference' => sha, 'is_dev' => bool]].
     *
     * @return array<string, array{reference: string, is_dev: bool}>
     */
    public function discover(Package $package): array
    {
        $client = $package->client();

        $versions = [];

        foreach ($client->tags() as $tag => $sha) {
            if (! $this->isVersionLikeTag($tag)) {
                continue;
            }

            // Stored under its normalized spelling (v1.2.3 → 1.2.3), so the
            // registry serves one vocabulary however maintainers tag.
            $versions[$this->normalizer->version($tag)] = ['reference' => $sha, 'is_dev' => false];
        }

        foreach ($client->branches() as $branch => $sha) {
            $versions[$this->normalizer->devVersion($branch)] = ['reference' => $sha, 'is_dev' => true];
        }

        return $versions;
    }

    /**
     * Give a never-synced package its composer name before any archive is
     * stored, so archive paths carry the real name rather than the placeholder
     * the create form started from. Read from the default branch because no
     * ref has been imported yet; after this, a name the repository changes is
     * reported rather than applied — see nameAfterSync().
     */
    public function resolveComposerName(Package $package): void
    {
        if ($package->last_synced_at !== null) {
            return;
        }

        $name = $package->client()->composerJson(directory: $package->subdirectory)['name'] ?? null;

        // Compared against the stored name in the case it will be stored in.
        // The model normalizes on the way in either way, but a raw comparison
        // here would treat `Acme/Widgets` as different from the `acme/widgets`
        // already held and go on to ask whether the name is taken — by the very
        // package being synced.
        $name = is_string($name) ? mb_strtolower($name) : null;

        if ($name === null || $name === '' || $name === $package->name) {
            return;
        }

        $this->guardAdoption($package, $name);

        $package->forceFill(['name' => $name])->save();
    }

    /**
     * Delete stored versions the repository no longer publishes.
     *
     * Runs before the imports rather than after: the discovered ref list is
     * the authority on what exists upstream, and a version already gone should
     * not be served while the imports are still working through the batch.
     *
     * @param  list<string>  $versions  every version currently upstream
     */
    public function prune(Package $package, array $versions): void
    {
        $this->drop($package, $package->versions()->whereNotIn('version', $versions));
    }

    /**
     * Delete whatever the given query matches, and move the package's own
     * timestamp when anything actually went.
     *
     * A mass delete fires no model events, so PackageVersion's `deleted` hook
     * — which is what normally keeps the package's timestamp ahead of its
     * contents — never runs for one. Doing it here rather than deleting the
     * rows one at a time keeps a prune of a hundred stale refs at one
     * statement.
     *
     * Only when rows actually went. A sync that prunes nothing has changed
     * nothing, and a bump here would put the hourly schedule right back in
     * charge of every validator in the registry.
     *
     * @param  HasMany<PackageVersion, Package>  $versions
     */
    private function drop(Package $package, HasMany $versions): void
    {
        if ((int) $versions->delete() > 0) {
            $package->touch();
        }
    }

    /**
     * The subset of discovered refs that actually need an import: new ones,
     * moved ones, and rows missing a piece a previous sync should have stored.
     *
     * @param  array<string, array{reference: string, is_dev: bool}>  $refs
     * @return array<string, array{reference: string, is_dev: bool}>
     */
    public function changed(Package $package, array $refs, bool $force = false): array
    {
        // A rebuild trusts nothing stored: every ref imports fresh, which is
        // the recovery hammer for corrupted archives and metadata drift.
        if ($force) {
            return $refs;
        }

        $known = $this->imported($package)->get()->keyBy('version');

        return array_filter(
            $refs,
            fn (array $ref, string|int $version): bool => ! $this->unchanged($known->get((string) $version), $ref)
                || ! $this->servesWordPress($package, $known->get((string) $version)),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Import one ref: read its composer.json and commit date, store the row,
     * and download and store its archive. Returns whether a version is now
     * stored — a ref without an installable composer.json is not an error,
     * but any row it used to have is removed rather than served stale.
     *
     * Safe to run twice: an already-imported, unmoved ref returns without
     * touching GitHub, which is what makes duplicate jobs from overlapping
     * syncs harmless.
     *
     * @param  array{reference: string, is_dev: bool}  $ref
     */
    public function import(Package $package, string $version, array $ref, bool $force = false): bool
    {
        $known = $this->imported($package)->where('version', $version)->first();

        if (! $force && $this->unchanged($known, $ref)) {
            if (! $this->servesWordPress($package, $known)) {
                $this->backfillWordPress($package, $known, $package->client(), $ref['reference'], $version);
            }

            return true;
        }

        $client = $package->client();

        $composerJson = $client->composerJson($ref['reference'], $package->subdirectory);

        if (! isset($composerJson['name'])) {
            $this->drop($package, $package->versions()->where('version', $version));

            return false;
        }

        $releasedAt = $client->commitDate($ref['reference']);

        $data = [
            ...$ref,
            'order' => $this->normalizer->order($version),
            'released_at' => $releasedAt,
            // A provider with no date for a commit has answered, and no later
            // sync will get a different answer. Recorded, the row is complete
            // without one; left to the null alone it reads as unfinished and
            // is re-imported — zipball and all — on every sync forever.
            'released_at_unknown' => $releasedAt === null,
            'metadata' => [...$composerJson, 'version' => $version],
        ];

        $zip = $this->downloadArchive($package, $client, $ref['reference'], $version);

        try {
            // Row and archive columns land together, so a version is never
            // visible without the archive Composer will ask for.
            DB::transaction(function () use ($package, $version, $data, $zip): void {
                $model = $package->versions()->updateOrCreate(['version' => $version], $data);

                $this->archives->store($model->setRelation('package', $package), $zip);

                $this->storeWordPress($package, $model, $zip);
            });
        } finally {
            File::delete($zip);
        }

        return true;
    }

    /**
     * Close out a sync: refresh the package's own columns from what is now
     * stored and report what changed against what was known before.
     *
     * @param  list<string>  $known  the versions the package had before the sync
     * @param  int  $attempted  how many refs the sync tried to import
     * @param  int  $failed  how many of those imports failed
     */
    public function finalize(Package $package, array $known, int $attempted = 0, int $failed = 0): SyncOutcome
    {
        // Three columns rather than the whole row: what follows counts these
        // versions and sorts their names, and every one of them carries a
        // composer.json in `metadata` that would be decoded to be ignored.
        $versions = $package->versions()->orderBy('id')->get(['id', 'version', 'is_dev', 'wordpress']);

        if ($versions->isEmpty()) {
            throw new \RuntimeException($failed > 0
                ? "All {$failed} version imports failed."
                : 'No installable versions found: no tag or branch contains a composer.json with a "name".');
        }

        $latest = $this->latestStableVersion(
            $versions->reject(fn (PackageVersion $v): bool => $v->is_dev)->pluck('version')->map(strval(...))->all(),
        );

        // The latest release describes the package; a repository without one
        // is described by whatever version arrived last. Only that one row's
        // metadata is read, so only that one is fetched.
        $describes = $latest ?? (string) $versions->last()->version;

        $describing = $package->versions()->where('version', $describes)->first(['metadata', 'reference']);

        $newest = is_array($describing?->metadata) ? $describing->metadata : [];

        $declared = $newest['name'] ?? null;

        [$name, $refused] = $this->nameAfterSync($package, is_string($declared) ? $declared : null);

        $package->forceFill([
            'name' => $name,
            'description' => $newest['description'] ?? $package->description,
            'type' => $newest['type'] ?? $package->type,
            'latest_version' => $latest,
        ]);

        // Split so that a sync which resolved nothing new stays quiet. The two
        // columns below are bookkeeping — when the sync ran and what it had to
        // say for itself — and the hourly schedule writes them for every
        // package in the registry whether or not a ref moved. Loud, they alone
        // would move every metadata validator on the hour; see
        // Package::recordBookkeeping. The four above are what this registry
        // publishes, so a change to any of them is a change clients must see.
        $bookkeeping = [
            'last_synced_at' => now(),
            'sync_error' => $this->syncError($package, $attempted, $failed, $refused, $this->headerMismatches($package, $versions)),
        ];

        $package->isClean(self::PUBLISHED_COLUMNS)
            ? $package->recordBookkeeping($bookkeeping)
            : $package->forceFill($bookkeeping)->save();

        // The public page's body, read at the same ref that described the
        // package above — so the page and the metadata beside it are the same
        // release talking, rather than a README from the default branch
        // describing a version that has not shipped.
        //
        // Only for a package that publishes a page: this is up to five
        // provider requests per package per sync, and a registry serving
        // thousands of packages with no pages should spend none of them.
        if ($package->page_enabled) {
            $this->pages->refresh($package, $describing?->reference);
        }

        // The Presentation Mode deck, at the same ref and for the same reason.
        if ($package->hasPresentation()) {
            $this->presentations->refresh($package, $describing?->reference);
        }

        // Advisories the maintainer published on the repository itself. Every
        // sync, not only ones that moved a ref: GitHub sends no event when an
        // advisory is edited or withdrawn, so the hourly sync is what notices.
        $this->advisories->refresh($package);

        return $this->outcome($known, $versions->pluck('is_dev', 'version')->all());
    }

    /**
     * The name to store after a sync, and the reason a rename was refused.
     *
     * A package's name is its identity here: it is what a consumer requires,
     * what every dist URL and archive path is built from, and what a lockfile
     * pins. So a composer.json that starts declaring a different one is not a
     * metadata update to be applied like `description` beside it. A tag
     * pointing at a fork, or one mistaken manifest, would otherwise move this
     * package's identity onto whatever the newest ref happens to claim — and a
     * registry silently reassigning who publishes a name is exactly the shape
     * of a dependency-confusion attack. The upload path already refuses the
     * same mismatch outright (CreateVersionFromZip::create), and a sync has
     * less reason to trust its input than an authenticated upload, not more.
     *
     * A rename is therefore only adopted before the package has ever been
     * synced, where it is not a rename at all but the first name this registry
     * has had for it. resolveComposerName() has usually settled that from the
     * default branch already, so reaching it here means the default branch
     * carried no readable composer.json and a ref did.
     *
     * Afterwards the stored name stands and the discrepancy is reported.
     * Upstream packages do genuinely get renamed, but only a human can tell
     * that from a hijack, and accepting it is then one edit in the panel —
     * after which the two agree and the notice stops. Refusing also keeps the
     * rename off the (repository_id, name) unique index, which finalize() used
     * to walk straight into: colliding with a name another package in the same
     * Composer repository publishes stored a raw SQL error as `sync_error`.
     *
     * @return array{string, ?string}
     */
    private function nameAfterSync(Package $package, ?string $declared): array
    {
        $current = (string) $package->name;

        // Both sides lowercased before anything is compared or refused, so a
        // manifest that spells the stored name in another case is the same name
        // rather than a rename this registry declines — which would otherwise
        // re-report the same non-difference in `sync_error` on every hourly sync
        // forever. The stored side needs it too: a registry migrated from before
        // names were normalized can still hold a mixed-case one, and that row's
        // manifest matches it in every way except the case nothing here cares
        // about. What is wrong with such a package is that it is unserveable,
        // which syncError() says plainly; telling its owner to accept a rename
        // that would collide on the unique index is not a second problem.
        $declared = $declared === null ? null : mb_strtolower($declared);

        if ($declared === null || $declared === '' || $declared === mb_strtolower($current)) {
            return [$current, null];
        }

        if ($package->last_synced_at === null) {
            $this->guardAdoption($package, $declared);

            return [$declared, null];
        }

        return [$current, "The repository's composer.json now names \"{$declared}\", but this package"
            ." publishes as \"{$current}\". The name was left alone: rename the package here to"
            .' accept it, or fix the composer.json.'];
    }

    /**
     * What the sync has to say for itself, or null when it has nothing.
     *
     * A partial sync is not a silent one — the versions that failed are simply
     * still missing — and neither is a rename this registry declined to make.
     *
     * The unserveable name is the odd one out: it is not something this run did
     * or found, it is a standing fact about the row, and it is here precisely
     * because this column is written unconditionally. The migration that
     * discovers such a package writes the same notice, and a clean sync would
     * otherwise erase it within the hour — leaving a package that answers 404
     * on both of its endpoints with nothing anywhere to say so. Re-asserted
     * instead, it holds until somebody fixes the name, and every reader of
     * `sync_error` — the red timestamp, the "Sync failing" filter, the
     * navigation badge — points at it for free.
     */
    private function syncError(Package $package, int $attempted, int $failed, ?string $refusedRename, ?string $headerMismatches = null): ?string
    {
        $notes = array_filter([
            $package->hasUnserveableName() ? Package::unserveableNameNotice((string) $package->name) : null,
            $failed > 0
                ? "{$failed} of {$attempted} version imports failed; the next sync will retry them."
                : null,
            $refusedRename,
            $headerMismatches,
        ]);

        return $notes === [] ? null : implode(' ', $notes);
    }

    /**
     * Refuse a declared name this registry must not take as its own.
     *
     * Both places a composer.json's name is ever adopted come through here,
     * because adoption is the moment the string stops being data read from a
     * repository and becomes this package's identity: what a consumer
     * requires, what every dist URL is built from, and — the reason the
     * grammar check is not cosmetic — a path segment on the dist disk.
     *
     * The grammar was previously nobody's job on this path, on the reasoning
     * that a name out of a composer.json is a name Composer had already
     * validated. It is not: nothing makes a repository's composer.json pass
     * through Composer before this registry reads it, and the file is written
     * by whoever controls the repository. A package declaring
     * `../mirror/9/evil/pkg` stored its archive outside the published prefix,
     * where archives:clean cannot see it, mirror:prune reads it as an orphan
     * and deletes it, and archives:audit then clears the row — a nightly loop
     * that needed no more privilege than pushing a tag.
     *
     * ArchiveStore refuses to write outside its prefix as well, and both are
     * wanted: this one keeps the bad name out of the registry, and that one
     * holds whether or not every future caller remembers to ask.
     *
     * @throws \RuntimeException
     */
    private function guardAdoption(Package $package, string $name): void
    {
        throw_unless(ComposerName::valid($name), new \RuntimeException(
            "The repository's composer.json is named \"{$name}\", which is not a Composer package name"
            .' — a vendor and a package, lowercase, separated by one slash. Nothing can require it, so'
            .' this registry will not publish under it. Fix the composer.json name.'
        ));

        throw_if($this->nameTaken($package, $name), new \RuntimeException($this->nameConflict($name)));
    }

    /**
     * Whether any repository serving this package already serves the given
     * name from another package.
     *
     * The serving pivot's (repository_id, package_name) unique index would
     * reject the rename with a bare query error; asked first, the conflict
     * reads as what it is — one Composer repository cannot serve two packages
     * under one name. Every repository this package answers under is checked,
     * not only the one it lives in: a rename moves the name under all of them
     * at once, and one of them refusing is the whole rename refused.
     */
    private function nameTaken(Package $package, string $name): bool
    {
        return DB::table('package_repository')
            ->whereIn('repository_id', $package->servingRepositoryIds())
            ->where('package_name', $name)
            ->where('package_id', '!=', $package->getKey())
            ->exists();
    }

    private function nameConflict(string $name): string
    {
        return "The repository's composer.json is named \"{$name}\", which another package"
            .' a Composer repository serving this one already publishes. Move one of them to a'
            .' different repository, or fix the composer.json name.';
    }

    /**
     * What changed, read off the versions that were known before the sync and
     * the ones it settled on.
     *
     * Tagged and dev versions are reported apart because they mean different
     * things to whoever is watching: a tag is a release, a branch moving is
     * Tuesday.
     *
     * @param  list<string>  $known  the versions the package had before
     * @param  array<string, bool>  $current  version => is_dev, as stored now
     */
    private function outcome(array $known, array $current): SyncOutcome
    {
        // A version like "1" is an integer once it is an array key, and every
        // comparison below reads better with the strings they started as.
        $isDev = array_combine(array_map(strval(...), array_keys($current)), array_values($current));
        $known = array_map(strval(...), $known);

        $added = array_diff(array_keys($isDev), $known);

        $releases = array_values(array_filter($added, fn (string $v): bool => ! $isDev[$v]));

        usort($releases, fn (string $a, string $b): int => version_compare(ltrim($a, 'vV'), ltrim($b, 'vV')));

        return new SyncOutcome(
            releases: $releases,
            devVersions: array_values(array_filter($added, fn (string $v): bool => $isDev[$v])),
            removed: array_values(array_diff($known, array_keys($isDev))),
            initialImport: $known === [],
            total: count($isDev),
        );
    }

    /**
     * Whether the stored row for a ref is complete and the ref has not moved,
     * meaning the import can be skipped entirely.
     *
     * A commit sha names an immutable tree, so a version still pointing at the
     * same sha cannot have a different composer.json or commit date than the
     * one already stored. Skipping it saves two API calls and an archive
     * download per version, which for a repository of any age is nearly the
     * whole sync. A row missing any piece — date, metadata, or archive — is
     * treated as changed so it is backfilled.
     *
     * Every test here is a column already in hand, which is the point: this
     * runs for every stored version of every package on every sync, and the
     * schedule now makes that hourly whether or not anything was pushed. The
     * archive check used to ask the dist disk instead of the column, which on
     * S3 is one HEAD request per stored version per sync — 200 round trips to
     * learn that nothing moved. That check is now `archives:audit`, which
     * answers the same question for the whole registry with one listing and
     * clears the column when a file is gone, putting the repair back on the
     * path below rather than in front of it.
     *
     * A missing `metadata.name` is not tested here either: imported() asks it
     * as a query condition, so such a row never appears among the known ones
     * and reads as changed by its absence.
     *
     * @param  array{reference: string, is_dev: bool}  $ref
     */
    private function unchanged(?PackageVersion $known, array $ref): bool
    {
        return $known instanceof PackageVersion
            && $known->reference === $ref['reference']
            && $known->is_dev === $ref['is_dev']
            && ($known->released_at !== null || $known->released_at_unknown)
            && $known->archive_path !== null
            && $known->shasum !== null;
    }

    /**
     * The stored versions unchanged() judges a ref against, carrying the
     * columns it reads and nothing else.
     *
     * `metadata` is the ref's whole composer.json — requirements, autoload
     * maps, scripts — and hydrating one per stored version was the bulk of
     * the work a sync did to discover it had nothing to do. It is asked about
     * rather than selected: a row whose metadata never got a name has to be
     * re-imported, and dropping it from this result says exactly that.
     *
     * @return HasMany<PackageVersion, Package>
     */
    private function imported(Package $package): HasMany
    {
        return $package->versions()
            ->whereNotNull('metadata->name')
            ->select([
                'id', 'package_id', 'version', 'reference', 'is_dev',
                'released_at', 'released_at_unknown', 'archive_path', 'shasum', 'wordpress',
            ]);
    }

    /**
     * Whether a stored version already has the WordPress zip its package
     * needs — trivially, for a package WordPress is not served. The slug is
     * compared because it is the zip's top-level directory, and the kind
     * because it decides which header was read: changing either makes every
     * stored zip wrong.
     */
    private function servesWordPress(Package $package, ?PackageVersion $known): bool
    {
        return ! $package->isWordPress()
            || (($known?->wordpress['slug'] ?? null) === $package->wordpress_slug
                && ($known?->wordpress['kind'] ?? null) === $package->wordpress_kind?->value);
    }

    /**
     * Build and store the WordPress zip from a version's Composer-shaped zip,
     * when the package is served to WordPress at all.
     */
    private function storeWordPress(Package $package, PackageVersion $version, string $zip): void
    {
        if (! $package->isWordPress()) {
            return;
        }

        [$wordpress, $header] = $this->wordpress->build($zip, (string) $package->wordpress_slug, $package->wordpress_kind);

        try {
            $this->archives->storeWordPress($version->setRelation('package', $package), $wordpress, $header);
        } finally {
            File::delete($wordpress);
        }
    }

    /**
     * Give an otherwise complete version the WordPress zip it lacks — a
     * package newly marked as a plugin or theme, or one whose slug changed.
     *
     * Only the WordPress zip is written. Re-importing the version would store
     * a new Composer archive too, and a provider's zipball is not promised to
     * be byte-identical twice: the sha1 consumers' lockfiles pin would move.
     */
    private function backfillWordPress(Package $package, PackageVersion $version, RepositoryClient $client, string $reference, string $versionString): void
    {
        $zip = $this->downloadArchive($package, $client, $reference, $versionString);

        try {
            $this->storeWordPress($package, $version, $zip);
        } finally {
            File::delete($zip);
        }
    }

    /**
     * The tagged versions whose WordPress header disagrees with the tag, said
     * as a sync warning: the release is still served, but a site told about
     * 1.3.0 that installs a header saying 1.2.9 is offered the update again.
     *
     * @param  Collection<int, PackageVersion>  $versions
     */
    private function headerMismatches(Package $package, Collection $versions): ?string
    {
        if (! $package->isWordPress()) {
            return null;
        }

        $mismatched = $versions
            ->reject(fn (PackageVersion $version): bool => $version->is_dev || ! is_array($version->wordpress))
            ->filter(function (PackageVersion $version): bool {
                $header = $version->wordpress['version'] ?? null;

                return $header === null || $this->normalizer->order($header) !== $this->normalizer->order((string) $version->version);
            })
            ->map(fn (PackageVersion $version): string => "{$version->version} (header: ".($version->wordpress['version'] ?? 'none').')');

        return $mismatched->isEmpty()
            ? null
            : 'WordPress header Version disagrees with the tag for '.$mismatched->implode(', ').'.';
    }

    /**
     * Download the zipball for a ref to a temporary file, as the dist this
     * package should serve, returning its path.
     *
     * A provider archives whole repositories, which is exactly the dist for a
     * package published from the repository root and is not the dist for one
     * published from a subdirectory — so a monorepo package's download is cut
     * down to its own tree before it goes any further. That happens here, on
     * the temporary file, rather than in ArchiveStore: what is stored is what
     * Composer downloads, and the shasum recorded beside it has to be the
     * hash of the bytes actually served.
     *
     * The caller owns the file's lifetime; import() deletes the download once
     * the archive is stored or abandoned.
     */
    private function downloadArchive(Package $package, RepositoryClient $client, string $reference, string $version): string
    {
        $temporary = tempnam(sys_get_temp_dir(), 'package-archive-');

        throw_if($temporary === false, new \RuntimeException('Unable to create a temporary file for the archive.'));

        try {
            $client->downloadZipball($reference, $temporary);

            $this->subtrees->reroot($temporary, (string) $package->subdirectory, $this->archiveRoot($package));
        } catch (Throwable $exception) {
            File::delete($temporary);

            throw $exception;
        }

        return $temporary;
    }

    /**
     * What to call the single directory a re-rooted archive is wrapped in.
     *
     * Composer discards this name, so it only has to be legible to whoever
     * opens the zip: the package, as its own page and its download filename
     * call it. Not the vendor as well, and not the version — the archive is
     * already named for both — and not the provider's `owner-repo-sha`, which
     * names a download of a commit rather than the package published from it.
     */
    private function archiveRoot(Package $package): string
    {
        $root = preg_replace('#[^A-Za-z0-9._-]+#', '-', ArchiveStore::slug((string) $package->name));

        return trim((string) $root, '-.') ?: 'package';
    }

    /**
     * Whether a tag name reads as a Composer version (1.2.3, v2.0.0-beta.1, ...).
     */
    private function isVersionLikeTag(string $tag): bool
    {
        return (bool) preg_match('/^v?\d+(\.\d+){0,3}([._-]?(alpha|beta|rc|dev|patch|pl|p)\.?\d*)?$/i', $tag);
    }

    /**
     * The highest non-prerelease tag, or null when only prereleases exist.
     *
     * @param  list<string>  $tags
     */
    private function latestStableVersion(array $tags): ?string
    {
        $stable = array_filter(
            $tags,
            fn (string $tag): bool => ! preg_match('/(alpha|beta|rc|dev)/i', $tag),
        );

        usort($stable, fn (string $a, string $b): int => version_compare(ltrim($a, 'vV'), ltrim($b, 'vV')));

        return $stable === [] ? null : end($stable);
    }
}
