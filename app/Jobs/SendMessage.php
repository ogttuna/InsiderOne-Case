<?php

namespace App\Jobs;

use App\Delivery\MessageSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Delivers one approved message (DECISIONS.md §17-§18). Queued in the approval's transaction. It may run more than
 * once (a crashed worker, a repeated delivery); MessageSender makes every run safe.
 *
 * The job leaves the queue only once its message is final: it never gives up on its own. Attempts are counted on
 * the message, and MessageSender ends a message whose delivery deadline has passed. A run that throws (the database
 * failing while a result is written) comes back after a backoff, however often, until the result can be recorded.
 * So a message never stays open without a job, and nothing has to look for such messages.
 */
final class SendMessage implements ShouldQueue
{
    use Queueable;

    /** Unlimited: `queue:work` would otherwise allow a single try. */
    public int $tries = 0;

    public function __construct(public readonly int $messageId) {}

    /**
     * Seconds before running again after an unexpected exception (the last one repeats).
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 15, 30];
    }

    public function handle(MessageSender $sender): void
    {
        $retryIn = $sender->attempt($this->messageId);

        if ($retryIn !== null) {
            $this->release($retryIn);
        }
    }

    /**
     * Not reached with the settings above. Should the job be failed anyway (by hand, for example), its message is
     * ended so that it does not stay open.
     */
    public function failed(?Throwable $exception): void
    {
        app(MessageSender::class)->giveUp($this->messageId, 'Gönderim işi sonlandı: '.($exception?->getMessage() ?? 'neden bilinmiyor'));
    }
}
