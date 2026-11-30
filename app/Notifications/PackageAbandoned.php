<?php

namespace App\Notifications;

use App\Enums\WebhookEvent;
use App\Models\Package;
use App\Notifications\Concerns\AboutOnePackage;
use App\Notifications\Concerns\AnnouncedOnEveryChannel;
use App\Notifications\Concerns\RoutedByAdminNotifier;
use App\Notifications\Contracts\SendsWebhook;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A package was marked abandoned.
 *
 * Composer surfaces this to every consumer that resolves the package, so it is
 * the one metadata change here that reaches out and asks other teams to do
 * something. Sent once, when the flag is raised — not on the syncs afterwards,
 * which would say the same thing hourly forever.
 */
class PackageAbandoned extends Notification implements SendsWebhook, ShouldQueue
{
    use AboutOnePackage, AnnouncedOnEveryChannel, Queueable, RoutedByAdminNotifier;

    public function __construct(public readonly Package $package) {}

    public function webhookEvent(): WebhookEvent
    {
        return WebhookEvent::PackageAbandoned;
    }

    /**
     * `replacement` is null when the package was abandoned without naming one,
     * which is a different thing from "not stated": Composer prints a bare
     * "abandoned, no replacement suggested" for that case, and a receiver
     * opening tickets wants to know which of the two it is looking at.
     *
     * @return array<string, mixed>
     */
    public function toWebhook(): array
    {
        return [
            'package' => $this->package->name,
            'repository' => $this->package->composerRepository->path,
            'source_url' => $this->package->repository,
            'replacement' => $this->package->replacement_package,
            'latest' => $this->package->latest_version,
        ];
    }

    protected function icon(): string
    {
        return 'heroicon-o-archive-box-x-mark';
    }

    protected function mailTone(): string
    {
        return 'warning';
    }

    protected function title(): string
    {
        return "Abandoned {$this->package->name}";
    }

    protected function body(): string
    {
        return filled($this->package->replacement_package)
            ? "Consumers are now told to use {$this->package->replacement_package} instead."
            : 'Consumers are now told it is abandoned, with no replacement suggested.';
    }
}
