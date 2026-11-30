<?php

namespace App\Console\Concerns;

use App\Models\Package;
use RuntimeException;

/**
 * The --package / --repository pair, read the same way by every command that
 * exports one package's records.
 */
trait ResolvesPackageOption
{
    /**
     * The package named by --package, or null for the whole registry.
     *
     * A name that matches nothing is an error rather than an empty export: a
     * typo would otherwise produce a valid, well-formed file with nothing in
     * it, which reads exactly like a package with nothing to report.
     *
     * A name is only unique *within* a Composer repository, so two registries
     * served from one installation may each publish acme/widgets. Guessing
     * between them would silently export the wrong package's records, so an
     * ambiguous name is refused and --repository is what settles it.
     */
    private function package(): ?Package
    {
        $name = $this->option('package');

        if (! is_string($name) || $name === '') {
            return null;
        }

        $repository = $this->option('repository');
        $inRepository = is_string($repository) && $repository !== '';

        $matches = Package::query()
            ->where('name', mb_strtolower($name))
            ->when($inRepository, fn ($query) => $query->whereHas(
                'composerRepository',
                fn ($repositories) => $repositories->where('path', $repository),
            ))
            ->with('composerRepository')
            ->get();

        throw_if($matches->isEmpty(), new RuntimeException(
            "No package is named \"{$name}\"".($inRepository ? " in /r/{$repository}" : '')
                .'. Names are the Composer name, like "acme/widgets".',
        ));

        throw_if($matches->count() > 1, new RuntimeException(
            "\"{$name}\" is published by more than one Composer repository (".$matches
                ->map(fn (Package $package): string => $package->composerRepository->path ?? '(root)')
                ->implode(', ').'). Name one with --repository.',
        ));

        return $matches->first();
    }
}
