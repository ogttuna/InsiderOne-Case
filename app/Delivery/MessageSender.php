<?php

namespace App\Delivery;

use App\Audience\AudienceCounter;
use App\Enums\Channel;
use App\Enums\MessageStatus;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use LogicException;

/**
 * One attempt to deliver one approved message (DECISIONS.md §17-§19). A job may run more than once (T-15), even on
 * two workers at the same time; every step here is safe to repeat:
 *
 * 1. A message in a final state is left alone, so a repeated or late job changes nothing.
 * 2. One call at a time per message, and never more than `max_attempts` calls. A run claims an attempt by its
 *    number; a run that finds the message being sent by another one, or loses the claim, comes back later instead
 *    of calling beside it. A message being sent by a run that stopped has its last call looked up, not repeated,
 *    once its attempts are used up.
 * 3. Never before the delivery's start (the approval, or the time it was scheduled for), the message's backoff or the
 *    provider's Retry-After, and only with a slot of the channel's shared rate limit.
 * 4. Right before the call, after any wait, the person's current consent and address are checked. If the channel may
 *    no longer be used, or the address is not the approved one, the message is skipped. Nobody is ever added.
 * 5. The call carries the message's idempotency key: the provider accepts a key once, so a repeated call can never
 *    deliver the message twice. A call without a usable answer is followed by a status lookup by that key.
 * 6. Temporary failures are retried with exponential backoff. A 429, from a call or a lookup, pauses the whole
 *    channel for the provider's Retry-After, which is never shortened. A wait that would end after the delivery
 *    deadline (counted from the delivery's start) ends the message now instead, and so does a run that starts after
 *    it. Permanent failures are not retried.
 *
 * "Failed" and "skipped" claim the provider never accepted the message. Once a call went unanswered that claim
 * cannot be made any more: the call may still be under way at the provider (a lookup right after a timeout can miss
 * it) or may have been accepted by a run that died. Such a message ends as "unknown" instead, unless a later call
 * learns that it was accepted. Acceptance always wins: any run that learns it records it. Any other result is
 * recorded only by the run of the latest attempt.
 */
final readonly class MessageSender
{
    public const string SKIP_CONSENT = 'consent_withdrawn';

    public const string SKIP_NO_ADDRESS = 'address_missing';

    public const string SKIP_ADDRESS_CHANGED = 'address_changed';

    public const string SKIP_DELETED = 'recipient_deleted';

    public const string SKIP_SCHEDULE_CANCELLED = 'schedule_cancelled';

    public function __construct(
        private ProviderClient $provider,
        private ChannelRateLimiter $limiter,
    ) {}

    /**
     * @return int|null seconds until the job should run again; null when nothing is left to do
     */
    public function attempt(int $messageId): ?int
    {
        $message = Message::query()->find($messageId);

        if ($message === null || $message->status->isFinal()) {
            return null;
        }

        if ($message->status === MessageStatus::Sending) {
            // Another run may be calling the provider for this message right now: never call beside it.
            $busy = $this->busyFor($message);

            if ($busy > 0) {
                return $busy;
            }

            // That run stopped during its call (its worker died, or recording the answer failed): the call may have
            // reached the provider.
            if (! $message->outcome_unknown) {
                if (! $this->change($message->id, $message->attempts, ['outcome_unknown' => true])) {
                    return $this->leaseSeconds();
                }
                $message->outcome_unknown = true;
            }
        }

        // The delivery deadline has passed (a long queue, an outage): no further call.
        if ($this->pastDeadline($message, 0)) {
            return $this->settle($message->id, $message->attempts, $this->unsent($message), ['last_error' => 'Gönderim süresi doldu.']);
        }

        // A repeated job may come back early: never before the backoff or the provider's Retry-After.
        $early = $this->untilDue($message);

        if ($early !== null) {
            return $early;
        }

        if ($message->attempts >= (int) config('delivery.max_attempts')) {
            return $this->settleLastAttempt($message);
        }

        $wait = $this->limiter->acquire($message->channel);

        if ($wait !== null) {
            // The channel is paused (a 429) or full: wait without counting an attempt.
            if ($this->pastDeadline($message, $wait)) {
                return $this->settle($message->id, $message->attempts, $this->unsent($message), [
                    'last_error' => "Kanal {$wait} sn daha kapalı (sağlayıcının istediği bekleme); gönderim süresi o zamana kadar doluyor.",
                ]);
            }
            $this->change($message->id, $message->attempts, ['next_attempt_at' => self::after($wait)]);

            return $wait;
        }

        // Checked after any wait, right before the call: consent or the address may have changed meanwhile.
        $skip = $this->skipReason($message);

        if ($skip !== null) {
            // Never sent again; but if an earlier call may have arrived, it is not known to have been skipped.
            return $this->settle($message->id, $message->attempts, $message->outcome_unknown ? MessageStatus::Unknown : MessageStatus::Skipped, [
                'skip_reason' => $skip,
                'last_error' => $message->outcome_unknown ? 'Gönderim durduruldu; önceki denemenin sonucu bilinmiyor.' : $message->last_error,
            ]);
        }

        $attempt = $message->attempts + 1;

        if (! $this->change($message->id, $message->attempts, ['status' => MessageStatus::Sending, 'attempts' => $attempt, 'next_attempt_at' => null])) {
            // Another run claimed this attempt first and decides; come back in case it stops.
            return $this->leaseSeconds();
        }

        $answer = $this->provider->send($message);

        if ($answer->kind === ProviderAnswer::NO_ANSWER) {
            // From now on the message cannot be reported as certainly not sent, even if this run stops.
            $this->change($message->id, $attempt, ['outcome_unknown' => true]);
            $answer = $this->lookUp($message, $answer);
        }

        return $this->record($message->refresh(), $attempt, $answer);
    }

    /**
     * The marketer cancelled a scheduled delivery before its time (DECISIONS.md §24): every message of the campaign
     * ends as skipped, never tried. All or nothing: false when any message was already tried or changed, and then the
     * caller rolls back. Runs in the caller's transaction, which holds the campaign's lock.
     *
     * A run that claims an attempt at the same moment races on the same rows: if its claim commits first, this
     * update misses that message and the cancellation is refused; if this update comes first, the claim finds the
     * message final and calls nobody. Jobs that run later find their message final and leave.
     */
    public function cancelUnstarted(int $campaignId): bool
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A cancellation must run in the transaction that holds the campaign.');
        }

        $total = Message::query()->where('campaign_id', $campaignId)->count();
        $cancelled = Message::query()
            ->where('campaign_id', $campaignId)
            ->where('status', MessageStatus::Queued)
            ->where('attempts', 0)
            ->update([
                'status' => MessageStatus::Skipped,
                'skip_reason' => self::SKIP_SCHEDULE_CANCELLED,
                'finished_at' => now(),
                'next_attempt_at' => null,
                'updated_at' => now(),
            ]);

        return $total > 0 && $cancelled === $total;
    }

    /**
     * The job was ended from outside (SendMessage::failed()): settle the message.
     */
    public function giveUp(int $messageId, string $reason): void
    {
        $message = Message::query()->find($messageId);

        if ($message === null || $message->status->isFinal()) {
            return;
        }

        // A worker that stopped during a call leaves "sending": that call's outcome is unknown too.
        $unknown = $message->outcome_unknown || $message->status === MessageStatus::Sending;
        $this->settle($message->id, $message->attempts, $unknown ? MessageStatus::Unknown : MessageStatus::Failed, [
            'last_error' => $reason,
            'outcome_unknown' => $unknown,
        ]);
    }

    /**
     * A call that got no usable answer may still have been accepted. Ask the provider by key: also a call, so it
     * takes a slot too.
     */
    private function lookUp(Message $message, ProviderAnswer $noAnswer): ProviderAnswer
    {
        if ($this->limiter->acquire($message->channel) !== null) {
            return ProviderAnswer::noAnswer($noAnswer->error.' Durum sorgusu hız sınırı yüzünden yapılamadı.');
        }

        $lookup = $this->provider->lookup($message);

        // Not found is not proof: the unanswered call may still be under way at the provider.
        return match ($lookup->kind) {
            ProviderAnswer::ACCEPTED => $lookup,
            // Like any 429: the channel waits as long as the provider asked.
            ProviderAnswer::RATE_LIMITED => ProviderAnswer::rateLimited($lookup->retryAfterSeconds, $noAnswer->error.' Durum sorgusu: '.$lookup->error),
            ProviderAnswer::NOT_ACCEPTED => ProviderAnswer::noAnswer($noAnswer->error.' Sorgu: mesaj henüz alınmamış.'),
            default => ProviderAnswer::noAnswer($noAnswer->error.' '.$lookup->error),
        };
    }

    /**
     * The run of the last allowed attempt stopped during its call. Its outcome is asked for; no further call is made.
     */
    private function settleLastAttempt(Message $message): ?int
    {
        $wait = $this->limiter->acquire($message->channel);

        if ($wait !== null) {
            return $wait;
        }

        $lookup = $this->provider->lookup($message);

        if ($lookup->kind === ProviderAnswer::ACCEPTED) {
            $this->finishSent($message->id, (string) $lookup->providerId);

            return null;
        }

        if ($lookup->kind === ProviderAnswer::RATE_LIMITED) {
            $this->limiter->pause($message->channel, $lookup->retryAfterSeconds);
        }

        return $this->settle($message->id, $message->attempts, $this->unsent($message), [
            'last_error' => "{$message->attempts} denemeden sonra: son denemenin sonucu öğrenilemedi. Durum sorgusu: {$lookup->error}",
        ]);
    }

    private function record(Message $message, int $attempt, ProviderAnswer $answer): ?int
    {
        if ($answer->kind === ProviderAnswer::ACCEPTED) {
            $this->finishSent($message->id, (string) $answer->providerId);

            return null;
        }

        // An answered call was not accepted; an earlier unanswered one still may have been.
        $unknown = $answer->kind === ProviderAnswer::NO_ANSWER || $message->outcome_unknown;
        $status = $unknown ? MessageStatus::Unknown : MessageStatus::Failed;

        if ($answer->kind === ProviderAnswer::RATE_LIMITED) {
            $this->limiter->pause($message->channel, $answer->retryAfterSeconds);
        }

        if ($answer->kind === ProviderAnswer::PERMANENT) {
            return $this->settle($message->id, $attempt, $status, ['last_error' => $answer->error, 'outcome_unknown' => $unknown]);
        }

        if ($attempt >= (int) config('delivery.max_attempts')) {
            return $this->settle($message->id, $attempt, $status, ['last_error' => "{$attempt} denemeden sonra: {$answer->error}", 'outcome_unknown' => $unknown]);
        }

        $delay = $answer->kind === ProviderAnswer::RATE_LIMITED ? $answer->retryAfterSeconds : self::backoff($attempt);

        if ($this->pastDeadline($message, $delay)) {
            return $this->settle($message->id, $attempt, $status, [
                'last_error' => "{$answer->error} Sonraki deneme {$delay} sn sonra olabilirdi; gönderim süresi o zamana kadar doluyor.",
                'outcome_unknown' => $unknown,
            ]);
        }

        $this->change($message->id, $attempt, [
            'status' => MessageStatus::Retrying,
            'last_error' => $answer->error,
            'outcome_unknown' => $unknown,
            'next_attempt_at' => self::after($delay),
        ]);

        return $delay;
    }

    /**
     * Exponential, with jitter so that messages failing together do not all come back at the same moment.
     */
    public static function backoff(int $attempt): int
    {
        $ceiling = min((int) config('delivery.backoff_max_seconds'), (int) config('delivery.backoff_base_seconds') * 2 ** ($attempt - 1));

        return random_int((int) ceil($ceiling / 2), max(1, $ceiling));
    }

    private function skipReason(Message $message): ?string
    {
        $sms = $message->channel === Channel::Sms;
        $row = DB::table('recipients')
            ->where('id', $message->recipient_id)
            ->select([$sms ? 'sms_consent as consent' : 'email_consent as consent', $sms ? 'phone as address' : 'email as address'])
            ->selectRaw(($sms ? AudienceCounter::SMS_REACHABLE : AudienceCounter::EMAIL_REACHABLE).' as reachable')
            ->first();

        return match (true) {
            $row === null => self::SKIP_DELETED,
            ! (bool) $row->consent => self::SKIP_CONSENT,
            ! (bool) $row->reachable => self::SKIP_NO_ADDRESS,
            $row->address !== $message->address => self::SKIP_ADDRESS_CHANGED,
            default => null,
        };
    }

    /**
     * Seconds until a run that marked the message as being sent is surely over. The worker's timeout stops a run
     * well before the queue's retry_after, after which the queue hands a job to another worker.
     */
    private function busyFor(Message $message): int
    {
        return max(0, $message->updated_at->getTimestamp() + $this->leaseSeconds() - now()->getTimestamp());
    }

    private function leaseSeconds(): int
    {
        return (int) config('queue.connections.database.retry_after');
    }

    /**
     * Seconds until the message may be tried: not before the delivery's start, nor before its backoff or Retry-After.
     * Null when it may be now. A wait under `max_slot_wait_ms` is slept here instead.
     */
    private function untilDue(Message $message): ?int
    {
        $due = $message->next_attempt_at === null || $message->next_attempt_at->lessThan($message->not_before)
            ? $message->not_before
            : $message->next_attempt_at;

        $left = (int) $due->getPreciseTimestamp(6) - (int) now()->getPreciseTimestamp(6);

        if ($left <= 0) {
            return null;
        }

        if ($left > (int) config('delivery.max_slot_wait_ms') * 1000) {
            return (int) ceil($left / 1_000_000);
        }

        Sleep::usleep($left);

        return null;
    }

    /**
     * Whether $seconds from now is past the delivery deadline, `job_deadline_minutes` after the delivery's start: the
     * approval, or the time it was scheduled for (§24). A delivery waiting for its time is never late.
     */
    private function pastDeadline(Message $message, int $seconds): bool
    {
        return now()->addSeconds($seconds)->greaterThan($message->not_before->addMinutes((int) config('delivery.job_deadline_minutes')));
    }

    /**
     * Never earlier than $seconds from now; the column keeps whole seconds.
     */
    private static function after(int $seconds): CarbonImmutable
    {
        return now()->toImmutable()->addSeconds($seconds)->ceilSecond();
    }

    private function unsent(Message $message): MessageStatus
    {
        return $message->outcome_unknown ? MessageStatus::Unknown : MessageStatus::Failed;
    }

    /**
     * Acceptance always wins: whichever run learns it records it, unless the message is already final.
     */
    private function finishSent(int $id, string $providerId): void
    {
        Message::query()->whereKey($id)->whereNotIn('status', MessageStatus::finalValues())->update([
            'status' => MessageStatus::Sent,
            'provider_message_id' => $providerId,
            'outcome_unknown' => false,
            'finished_at' => now(),
            'next_attempt_at' => null,
            'updated_at' => now(),
        ]);
    }

    /**
     * Ends the message. Only the run of the latest attempt may: otherwise the run of the newer attempt decides, and
     * this job comes back in case that run stops.
     *
     * @param  array<string, mixed>  $values
     */
    private function settle(int $id, int $attempts, MessageStatus $status, array $values): ?int
    {
        return $this->change($id, $attempts, ['status' => $status, 'finished_at' => now(), 'next_attempt_at' => null, ...$values])
            ? null
            : $this->leaseSeconds();
    }

    /**
     * Changes a message that is not final and still has $attempts attempts; false when another run got there first
     * (claimed a newer attempt, or finished the message).
     *
     * @param  array<string, mixed>  $values
     */
    private function change(int $id, int $attempts, array $values): bool
    {
        return Message::query()
            ->whereKey($id)
            ->where('attempts', $attempts)
            ->whereNotIn('status', MessageStatus::finalValues())
            ->update([...$values, 'updated_at' => now()]) > 0;
    }
}
