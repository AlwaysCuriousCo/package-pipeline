<?php

namespace App\Notifications\Billing;

use App\Notifications\Concerns\AnnouncedOnEveryChannel;
use App\Notifications\Concerns\RoutedByAdminNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * An admin-side billing event that needs a person: a dispute opened, a
 * merchant event that failed processing, reconcile drift.
 *
 * One class rather than one per event because these differ only in their
 * words and their urgency — the routing (bell, mail, Slack) is identical,
 * and each carries a link to the record that needs looking at.
 */
class BillingAlert extends Notification implements ShouldQueue
{
    use AnnouncedOnEveryChannel, Queueable, RoutedByAdminNotifier;

    public function __construct(
        private readonly string $alertTitle,
        private readonly string $alertBody,
        private readonly string $url,
        private readonly string $tone = 'danger',
    ) {}

    protected function icon(): string
    {
        return 'heroicon-o-credit-card';
    }

    protected function slackContext(): ?string
    {
        return null;
    }

    protected function mailTone(): string
    {
        return $this->tone;
    }

    /**
     * @return array{label: string, url: string}
     */
    protected function mailAction(): array
    {
        return ['label' => 'View', 'url' => $this->url];
    }

    protected function title(): string
    {
        return $this->alertTitle;
    }

    protected function body(): string
    {
        return $this->alertBody;
    }
}
