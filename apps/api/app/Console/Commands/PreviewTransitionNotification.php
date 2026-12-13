<?php

namespace App\Console\Commands;

use App\Services\TransitionNotificationEmail;
use App\Support\AppliedTransition;
use App\Support\ApprovedTransitionWindow;
use App\Support\TransitionMilestone;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

final class PreviewTransitionNotification extends Command
{
    protected $signature = 'accounts:transition-email-preview {milestone} {--html : Output HTML instead of plain text}';

    protected $description = 'Render a fictional account-transition email locally without sending it';

    public function handle(TransitionNotificationEmail $email): int
    {
        if (! app()->environment('local')) {
            $this->error('Transition email previews are available only in the local environment.');

            return self::FAILURE;
        }

        $milestone = TransitionMilestone::tryFrom($this->argument('milestone'));
        if ($milestone === null) {
            $this->error('Unknown transition milestone.');

            return self::INVALID;
        }

        $start = CarbonImmutable::parse('2030-06-01T09:00:00Z');
        $end = $start->addDays(45);
        $window = new ApprovedTransitionWindow('preview-account', 'preview-v1', $start, $end, $start);
        $evidence = new AppliedTransition($window->fingerprint(), 'preview-operation', $end);
        $message = $email->render($milestone, $window, $end, $evidence);

        $this->output->writeln($message[$this->option('html') ? 'html' : 'text'], OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
