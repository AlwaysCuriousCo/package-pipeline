<?php

namespace App\Notifications\Concerns;

use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Slack\BlockKit\Blocks\ContextBlock;
use Illuminate\Notifications\Slack\BlockKit\Blocks\SectionBlock;
use Illuminate\Notifications\Slack\SlackMessage;
use Joaopaulolndev\FilamentEditProfile\Pages\EditProfilePage;

/**
 * An announcement on every channel it is routed to — the bell, email and
 * Slack — written once for all five of them.
 *
 * Each states its headline and its detail once, and all three channels say
 * exactly those two strings rather than three phrasings of the same event.
 * What a channel adds is only what that channel needs: the bell an icon and
 * a link, Slack a line of context, and email a subject, an absolute link back
 * into the panel, and the footer explaining why the message arrived and where
 * to stop it.
 *
 * The email is a hand-written table of inline styles, in the same shape as
 * the welcome email and for the same reasons — resources/views/mail/welcome
 * explains why Laravel's markdown mail components are not used here.
 *
 * Implementors supply `mailAction()` and `slackContext()`; the three package
 * announcements get both from AboutOnePackage, which already knows the record
 * they are about.
 *
 * @see AboutOnePackage
 */
trait AnnouncedOnEveryChannel
{
    abstract protected function title(): string;

    abstract protected function body(): string;

    /**
     * Where the button goes — the email's and the bell's alike — and what it
     * says on it.
     *
     * @return array{label: string, url: string}
     */
    abstract protected function mailAction(): array;

    /** The heroicon the bell draws beside the title. */
    abstract protected function icon(): string;

    /**
     * Slack's small print under the message — the repository a package
     * announcement is about — or null when there is nothing to add.
     */
    abstract protected function slackContext(): ?string;

    /**
     * Which of the four accents the message is drawn in, in the email and in
     * the bell both. A failed sync that arrives looking like a release is a
     * failed sync somebody skims past.
     */
    protected function mailTone(): string
    {
        return 'info';
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $action = $this->mailAction();

        return FilamentNotification::make()
            ->status($this->mailTone())
            ->icon($this->icon())
            ->title($this->title())
            ->body($this->body())
            ->actions([
                Action::make('view')
                    ->label($action['label'])
                    ->url($action['url'])
                    ->markAsRead(),
            ])
            ->getDatabaseMessage();
    }

    public function toSlack(object $notifiable): SlackMessage
    {
        $message = (new SlackMessage)
            // Also the notification preview, which is all a muted channel shows.
            ->text("{$this->title()} — {$this->body()}")
            ->headerBlock($this->title())
            ->sectionBlock(fn (SectionBlock $block) => $block->text($this->body())->markdown());

        $context = $this->slackContext();

        return blank($context)
            ? $message
            : $message->contextBlock(fn (ContextBlock $block) => $block->text($context));
    }

    public function toMail(object $notifiable): MailMessage
    {
        $appName = (string) config('app.name');
        $action = $this->mailAction();

        return (new MailMessage)
            // The event, not the app: an inbox already shows who sent it, and
            // a subject line prefixed with the registry's name spends the only
            // part of the message a phone shows on something the reader knows.
            ->subject($this->title())
            ->view('mail.announcement', [
                'appName' => $appName,
                'title' => $this->title(),
                'body' => $this->body(),
                'actionLabel' => $action['label'],
                'actionUrl' => $action['url'],
                'tone' => $this->mailTone(),
                'email' => $notifiable instanceof User ? $notifiable->email : null,
                'preferencesUrl' => EditProfilePage::getUrl(),
            ]);
    }
}
