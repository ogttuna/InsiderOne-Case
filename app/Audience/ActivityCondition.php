<?php

namespace App\Audience;

use App\Enums\RecipientEventType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * The recipient did (or did not) have an event of the given type in the last N days before the reference date.
 *
 * The window is [reference − N days, reference): the start is included, the end is not. It is an EXISTS check,
 * so several events in the window still count the person once.
 */
final readonly class ActivityCondition
{
    public function __construct(
        public RecipientEventType $event,
        public bool $happened,
        public int $withinDays,
    ) {}

    public function applyTo(Builder $recipients, CarbonImmutable $reference): void
    {
        $eventsInWindow = fn (Builder $events): Builder => $events
            ->selectRaw('1')
            ->from('recipient_events')
            ->whereColumn('recipient_events.recipient_id', 'recipients.id')
            ->where('recipient_events.type', '=', $this->event->value)
            ->where('recipient_events.occurred_at', '>=', $reference->subDays($this->withinDays))
            ->where('recipient_events.occurred_at', '<', $reference);

        if ($this->happened) {
            $recipients->whereExists($eventsInWindow);
        } else {
            $recipients->whereNotExists($eventsInWindow);
        }
    }
}
