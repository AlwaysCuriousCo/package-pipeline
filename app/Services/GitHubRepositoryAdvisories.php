<?php

namespace App\Services;

use App\Enums\SourceProvider;
use App\Models\Package;
use App\Models\PackageAdvisory;
use App\Services\GitHub\GitHubClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Imports the security advisories a maintainer publishes on the package's own
 * GitHub repository, so `composer audit` sees them the moment they are
 * published rather than after GitHub reviews them into its global database.
 *
 * Runs at the end of every sync — so on every push, on the `repository_advisory`
 * webhook, and on the hourly schedule, which is what catches edits and
 * withdrawals (GitHub sends no event for either). Only advisories naming this
 * package, in the Composer ecosystem, with a version range, are taken: a
 * repository cannot speak for a package it does not publish.
 */
class GitHubRepositoryAdvisories
{
    /** The source name Packagist's advisory API uses for the same thing. */
    public const SOURCE = 'GitHubRepository';

    /**
     * Never throws: an advisory list that could not be read is not a reason
     * to fail the sync that published a release. The rows from last time stay.
     */
    public function refresh(Package $package): void
    {
        if (blank($package->repository) || blank($package->name)) {
            return;
        }

        try {
            if ($package->provider() !== SourceProvider::Github
                || ($advisories = GitHubClient::for($package)->repositoryAdvisories()) === null) {
                return;
            }

            $this->store($package, $advisories);
        } catch (Throwable $exception) {
            Log::warning("Could not import GitHub repository advisories for {$package->name}: {$exception->getMessage()}");
        }
    }

    /**
     * @param  list<array<string, mixed>>  $advisories
     */
    public function store(Package $package, array $advisories): void
    {
        $wanted = collect($advisories)
            ->filter(fn (array $advisory): bool => filled($advisory['ghsa_id'] ?? null) && blank($advisory['withdrawn_at'] ?? null))
            ->mapWithKeys(fn (array $advisory): array => [$advisory['ghsa_id'] => $this->attributes($package, $advisory)])
            ->filter(fn (?array $attributes): bool => $attributes !== null);

        DB::transaction(function () use ($package, $wanted): void {
            // One at a time rather than in bulk, so each change lands in the
            // audit log like any other claim about a package's safety.
            $existing = $package->advisories()->where('source', self::SOURCE)->get()->keyBy('remote_id');

            foreach ($existing as $remoteId => $row) {
                if (! $wanted->has($remoteId)) {
                    $row->delete();
                }
            }

            foreach ($wanted as $remoteId => $attributes) {
                ($existing->get($remoteId) ?? new PackageAdvisory(['source' => self::SOURCE, 'remote_id' => $remoteId]))
                    ->package()->associate($package)
                    ->fill($attributes)
                    ->save();
            }
        });
    }

    /**
     * The row for one GitHub advisory, or null when it says nothing about this
     * package that Composer could match.
     *
     * @param  array<string, mixed>  $advisory
     * @return array<string, mixed>|null
     */
    private function attributes(Package $package, array $advisory): ?array
    {
        $vulnerabilities = is_array($advisory['vulnerabilities'] ?? null) ? $advisory['vulnerabilities'] : [];

        $ranges = collect($vulnerabilities)
            ->filter(fn ($v): bool => is_array($v)
                && strtolower((string) data_get($v, 'package.ecosystem')) === 'composer'
                && strtolower((string) data_get($v, 'package.name')) === strtolower((string) $package->name))
            ->map(fn (array $v): string => $this->constraint((string) ($v['vulnerable_version_range'] ?? '')))
            ->filter()
            ->unique();

        if ($ranges->isEmpty()) {
            return null;
        }

        $severity = $advisory['severity'] ?? null;

        return [
            'title' => mb_substr((string) ($advisory['summary'] ?? $advisory['ghsa_id']), 0, 255),
            'affected_versions' => $ranges->implode('|'),
            'cve' => $advisory['cve_id'] ?? null,
            'link' => $advisory['html_url'] ?? null,
            'severity' => in_array($severity, ['low', 'medium', 'high', 'critical'], true) ? $severity : null,
            'reported_at' => Carbon::parse($advisory['published_at'] ?? 'now'),
        ];
    }

    /**
     * GitHub writes ranges as ">= 1.0, < 1.2.3"; stored as ">=1.0,<1.2.3",
     * the spelling Composer and hand-entered rows use.
     */
    private function constraint(string $range): string
    {
        return trim((string) preg_replace(['/([<>=!]+)\s+/', '/\s*,\s*/'], ['$1', ','], $range));
    }
}
