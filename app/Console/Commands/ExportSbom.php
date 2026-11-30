<?php

namespace App\Console\Commands;

use App\Console\Concerns\ResolvesPackageOption;
use App\Services\SbomExport;
use Illuminate\Console\Command;
use Throwable;

/**
 * A CycloneDX bill of materials, from the shell.
 *
 * The panel's button covers "I am looking at this and need it for an audit";
 * this covers the case that actually matters in a pipeline — a scheduled
 * upload into Dependency-Track, an artifact attached to a release, a diff
 * against last month's inventory in CI.
 *
 * Unscoped, deliberately, exactly as `downloads:export` is: there is no
 * session here to narrow to, and a caller holding a shell on the app already
 * holds the database this reads. Every path a *user* can reach passes a user;
 * see SbomExport.
 *
 * @see docs/licensing.md
 */
class ExportSbom extends Command
{
    use ResolvesPackageOption;

    protected $signature = 'sbom:export
        {--package= : Only this package, by Composer name}
        {--repository= : The repository path the package is served from, when the name is ambiguous}
        {--path= : Write to this file (or directory) instead of stdout}';

    protected $description = 'Export a CycloneDX software bill of materials';

    public function handle(): int
    {
        try {
            $export = new SbomExport(package: $this->package());
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $path = $this->path($export);

        // php://stdout rather than STDOUT, so the two cases below are one
        // piece of code and `sbom:export | jq .` works as an operator expects.
        $handle = fopen($path ?? 'php://stdout', 'w');

        if ($handle === false) {
            $this->components->error("Could not open [{$path}] for writing.");

            return self::FAILURE;
        }

        try {
            $components = $export->writeTo($handle);
        } finally {
            fclose($handle);
        }

        // Only when the document is not itself on stdout, or this line would
        // be appended to the JSON somebody just piped into a tool.
        if ($path !== null) {
            $this->components->info("Wrote {$components} components to {$path}.");
        }

        return self::SUCCESS;
    }

    /**
     * Where to write, resolving a directory to the filename the export would
     * have been given in a browser.
     */
    private function path(SbomExport $export): ?string
    {
        $path = $this->option('path');

        if (! is_string($path) || $path === '') {
            return null;
        }

        return is_dir($path) ? rtrim($path, '/').'/'.$export->filename() : $path;
    }
}
