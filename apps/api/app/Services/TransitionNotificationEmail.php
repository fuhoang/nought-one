<?php

namespace App\Services;

use App\Support\AppliedTransition;
use App\Support\ApprovedTransitionWindow;
use App\Support\TransitionMilestone;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Markdown;
use InvalidArgumentException;

final class TransitionNotificationEmail
{
    public function __construct(private Markdown $markdown) {}

    /** @return array{subject: string, html: string, text: string} */
    public function render(
        TransitionMilestone $milestone,
        ApprovedTransitionWindow $window,
        CarbonImmutable $at,
        ?AppliedTransition $applied = null,
    ): array {
        $isApplied = $milestone === TransitionMilestone::Applied;
        if ($isApplied && ! $applied?->confirms($window, $at)) {
            throw new InvalidArgumentException('An authoritative applied-transition record is required.');
        }

        $subject = $isApplied
            ? 'nought.one: Your account transition was completed'
            : 'nought.one: Your account transition ends on '.$window->expiresAt->utc()->format('j M Y').' (UTC)';
        $data = [
            'heading' => $isApplied ? 'Account transition completed' : 'Upcoming account transition deadline',
            'startsAt' => $this->utcLabel($window->startsAt),
            'expiresAt' => $this->utcLabel($window->expiresAt),
            'appliedAt' => $isApplied ? $this->utcLabel($applied->appliedAt) : null,
            'dashboardUrl' => rtrim(config('app.frontend_url'), '/').'/dashboard',
        ];

        return [
            'subject' => $subject,
            'html' => (string) $this->markdown->render('mail.account-transition', $data),
            'text' => (string) $this->markdown->renderText('mail.account-transition', $data),
        ];
    }

    private function utcLabel(CarbonImmutable $date): string
    {
        return $date->utc()->format('j F Y, H:i:s').' UTC';
    }
}
