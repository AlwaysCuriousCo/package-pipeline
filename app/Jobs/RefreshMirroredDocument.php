<?php

namespace App\Jobs;

use App\Enums\Ecosystem;
use App\Models\Upstream;
use App\Services\Mirror\MirrorService;
use App\Services\Mirror\NpmMirror;
use App\Services\Mirror\PypiMirror;
use App\Support\HttpTimeouts;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Re-ask an upstream about one stale mirrored document, behind the response
 * that already served the stale copy.
 *
 * This is the second half of serve-stale-while-revalidating: the request
 * that finds a document past its TTL answers from what is held — an hour-old
 * copy of symfony/console resolves a build, which is the availability promise
 * mirroring makes — and leaves the upstream round trip here, where no client
 * is waiting on it. Only *held* documents go this way; a cold name and a
 * cached absence still refresh on the request, because there the answer
 * genuinely depends on what the upstream says now.
 */
class RefreshMirroredDocument implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /**
     * The refresh machinery converts every upstream failure into "keep what
     * is cached" rather than throwing, so a retry would never see different
     * behaviour — and the next TTL lapse re-dispatches anyway.
     */
    public int $tries = 1;

    /**
     * One conditional fetch, bounded the way the serving path bounds its own.
     */
    public int $timeout = HttpTimeouts::API + HttpTimeouts::CONNECT + 60;

    /**
     * An upstream deleted while this sat queued is nothing to refresh.
     */
    public bool $deleteWhenMissingModels = true;

    /**
     * Every stale request dispatches; this is what collapses a busy
     * package's burst of them into one fetch. Released when processing
     * starts, and after ten minutes regardless, so a lost worker cannot
     * wedge a document's refreshes for long.
     */
    public int $uniqueFor = 600;

    public function __construct(
        public readonly int $upstreamId,
        public readonly string $name,
        public readonly bool $dev = false,
    ) {}

    public function uniqueId(): string
    {
        return "{$this->upstreamId}:{$this->name}:".($this->dev ? 'dev' : 'stable');
    }

    public function handle(MirrorService $composer, NpmMirror $npm, PypiMirror $pypi): void
    {
        $upstream = Upstream::query()->find($this->upstreamId);

        if (! $upstream instanceof Upstream) {
            return;
        }

        match ($upstream->ecosystem) {
            Ecosystem::Composer => $composer->refreshStale($upstream, $this->name, $this->dev),
            Ecosystem::Npm => $npm->refreshStale($upstream, $this->name),
            Ecosystem::Pypi => $pypi->refreshStale($upstream, $this->name),
        };
    }
}
