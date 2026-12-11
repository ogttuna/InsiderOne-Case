<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Delivery\MessageSender;
use App\Enums\CampaignStatus;
use App\Enums\MessageStatus;
use App\Generation\Draft;
use App\Jobs\SendMessage;
use App\Models\Campaign;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ExampleBrief;
use Tests\Support\FakeProvider;
use Tests\Support\RunsQueue;
use Tests\Support\Texts;
use Tests\TestCase;

/**
 * Sending an approved campaign (DECISIONS.md §17, §18) on the reference dataset, with the provider faked in-process.
 * The example rule matches K1–K4: SMS goes to K1 Ayşe (+…01) and K2 Mehmet (+…02), email to K1 (k1@) and K3 Zeynep
 * (k3@); K4 Can has no phone and no email consent.
 */
class DeliveryTest extends TestCase
{
    use RefreshDatabase;
    use RunsQueue;

    private const string K1_SMS = '+9990000000001';

    private const string K2_SMS = '+9990000000002';

    private const string K1_EMAIL = 'k1@example.com';

    private const string K3_EMAIL = 'k3@example.com';

    private FakeProvider $provider;

    private Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        Sleep::fake(syncWithCarbon: true);
        $this->seed(ReferenceAudienceSeeder::class);
        $this->provider = FakeProvider::install();
        $this->campaign = app(CampaignReview::class)->create(
            'Örnek brief',
            SegmentRule::fromArray(ExampleBrief::rule()),
            Texts::same(Draft::normalized('Merhaba {{first_name}}, sepetin seni bekliyor!', '{{first_name}}, %30 indirim', "Merhaba {{first_name}} {{last_name}},\n{{city}} için indirim.")),
        );
    }

    public function test_an_approval_writes_one_message_and_one_job_per_reachable_person_and_channel(): void
    {
        $this->approve()->assertOk();

        // K3 has no SMS consent, K2 no email consent, K4 neither a phone nor email consent (KT-1, KT-4).
        $this->assertSame([
            ['sms', self::K1_SMS, 'Ayşe Yılmaz', null, 'Merhaba Ayşe, sepetin seni bekliyor!'],
            ['email', self::K1_EMAIL, 'Ayşe Yılmaz', 'Ayşe, %30 indirim', "Merhaba Ayşe Yılmaz,\nİstanbul için indirim."],
            ['sms', self::K2_SMS, 'Mehmet Demir', null, 'Merhaba Mehmet, sepetin seni bekliyor!'],
            ['email', self::K3_EMAIL, 'Zeynep Şahin', 'Zeynep, %30 indirim', "Merhaba Zeynep Şahin,\nİstanbul için indirim."],
        ], Message::query()->orderBy('id')->get()->map(fn (Message $m): array => [
            $m->channel->value, $m->address, $m->recipient_name, $m->subject, $m->body,
        ])->all());
        $this->assertSame(4, DB::table('jobs')->count());
        $this->assertSame(['queued'], Message::query()->distinct()->pluck('status')->map(fn ($s) => $s->value)->all());

        // As many messages per channel as the approved audience reaches (KT-7, KT-9); nothing reached the provider yet.
        $counts = $this->campaign->refresh()->approvedAudience?->counts();
        $delivery = $this->delivery();
        $this->assertSame(['sending', 2, 2], [$delivery['state'], $delivery['channels']['sms']['total'], $delivery['channels']['email']['total']]);
        $this->assertSame([$counts?->sms, $counts?->email], [2, 2]);
        $this->assertSame([], $this->provider->calls);
    }

    public function test_the_provider_gets_each_message_once_with_the_approved_text_that_the_preview_showed(): void
    {
        $this->approve()->assertOk();
        // Later data changes do not touch the approved campaign: its preview uses the approved audience (ON-7).
        DB::table('recipients')->where('external_ref', 'ref-K2')->update(['first_name' => 'Memo']);

        $this->work();

        $this->assertCount(4, $this->provider->accepted);
        $this->assertSame(
            [[self::K1_SMS, 'Merhaba Ayşe, sepetin seni bekliyor!'], [self::K2_SMS, 'Merhaba Mehmet, sepetin seni bekliyor!']],
            array_values(array_map(fn (array $m): array => [$m['to'], $m['body']], array_filter($this->provider->accepted, fn (array $m): bool => $m['channel'] === 'sms'))),
        );
        $mehmet = (int) DB::table('recipients')->where('external_ref', 'ref-K2')->value('id');
        $preview = $this->postJson("/api/campaigns/{$this->campaign->id}/preview", [
            'recipient_id' => $mehmet,
            'sms' => ['text' => 'Merhaba {{first_name}}, sepetin seni bekliyor!'],
            'email' => ['subject' => 'x', 'body' => 'y'],
            'en' => ['sms' => ['text' => 'Hi'], 'email' => ['subject' => 'Subject', 'body' => 'Body']],
        ])->assertOk()->json('data.rendered.sms.text');
        $this->assertSame('Merhaba Mehmet, sepetin seni bekliyor!', $preview);

        $delivery = $this->delivery();
        $this->assertSame(['done', 0], [$delivery['state'], $delivery['pending']]);
        $this->assertSame([2, 2, 0], [$delivery['channels']['sms']['sent'], $delivery['channels']['email']['sent'], $delivery['channels']['sms']['failed']]);
        $this->assertNotNull($delivery['finished_at']);
    }

    public function test_unicode_blank_addresses_are_excluded_from_approval_and_delivery(): void
    {
        DB::table('recipients')->where('external_ref', 'ref-K1')->update(['phone' => "\u{00A0}"]);
        DB::table('recipients')->where('external_ref', 'ref-K2')->update(['phone' => "\u{202F}"]);
        DB::table('recipients')->where('external_ref', 'ref-K3')->update(['email' => "\u{200B}\u{FEFF}"]);

        $this->approve()->assertOk();

        $counts = $this->campaign->refresh()->approvedAudience?->counts();
        $this->assertSame([4, 1, 0, 1], [$counts?->matching, $counts?->reachable, $counts?->sms, $counts?->email]);
        $this->assertSame([self::K1_EMAIL], Message::query()->pluck('address')->all());

        $this->work();

        $this->assertSame([self::K1_EMAIL], array_column($this->provider->accepted, 'to'));
        $this->assertCount(1, $this->provider->calls);
    }

    public function test_a_blank_value_is_sent_blank_never_as_a_raw_variable_or_a_made_up_fallback(): void
    {
        // KT-5: Ayşe's first name is blank; the approval reports it but goes through.
        DB::table('recipients')->where('external_ref', 'ref-K1')->update(['first_name' => ' ']);
        $this->approve()->assertOk()->assertJsonPath('data.checks.missing_values.0.recipients', 1);

        $this->work();

        $k1 = collect($this->provider->accepted)->firstWhere('to', self::K1_SMS);
        $this->assertSame('Merhaba  , sepetin seni bekliyor!', $k1['body'] ?? null);
    }

    public function test_a_failure_while_approving_leaves_no_approval_no_message_and_no_job(): void
    {
        // The last write of an approval is its jobs; make it fail there.
        DB::unprepared(<<<'SQL'
            create function refuse_job() returns trigger language plpgsql as $$ begin raise exception 'queue unavailable'; end $$;
            create trigger refuse_job before insert on jobs for each row execute function refuse_job();
        SQL);

        $this->approve()->assertServerError();

        $campaign = $this->campaign->refresh();
        $this->assertSame([CampaignStatus::Draft, null, null], [$campaign->status, $campaign->approved_revision, $campaign->approved_audience_id]);
        $this->assertSame([0, 0], [Message::query()->count(), DB::table('jobs')->count()]);
    }

    public function test_a_repeated_approval_or_a_repeated_job_never_sends_a_message_twice(): void
    {
        $this->approve()->assertOk();
        $this->approve()->assertConflict()->assertJsonPath('code', 'already_approved');
        $this->assertSame([4, 4], [Message::query()->count(), DB::table('jobs')->count()]);

        $this->work();
        $calls = count($this->provider->calls);

        // The same jobs once more (a repeated delivery): nothing is sent again.
        Message::query()->pluck('id')->each(fn (int $id) => Queue::connection('database')->push(new SendMessage($id)));
        $this->work();
        $this->assertSame($calls, count($this->provider->calls));

        // A worker that died during its call leaves "sending"; once the queue's retry_after has passed, the repeated
        // job calls again with the same key and the provider answers with the first acceptance (GN-2).
        $message = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        $message->forceFill(['status' => MessageStatus::Sending, 'finished_at' => null])->save();
        Queue::connection('database')->push(new SendMessage($message->id));
        $this->travel((int) config('queue.connections.database.retry_after'))->seconds();
        $this->work();

        $this->assertSame(MessageStatus::Sent, $message->refresh()->status);
        $this->assertCount(4, $this->provider->accepted);
        $this->assertSame(2, count(array_filter($this->provider->callsTo(self::K1_SMS), fn (array $c): bool => $c['kind'] === 'send')));
    }

    public function test_consent_or_address_changes_after_approval_skip_the_channel_and_nobody_is_added(): void
    {
        $this->approve()->assertOk();

        DB::table('recipients')->where('external_ref', 'ref-K1')->update(['sms_consent' => false, 'email' => "\u{00A0}\u{2003}"]);
        DB::table('recipients')->where('external_ref', 'ref-K2')->delete();
        DB::table('recipients')->where('external_ref', 'ref-K3')->update(['email' => 'zeynep@example.com']);
        // K5 moves to İstanbul and could now match; she was not approved, so she gets nothing (KT-3).
        DB::table('recipients')->where('external_ref', 'ref-K5')->update(['city' => 'İstanbul']);

        $this->work();

        $this->assertSame([
            [self::K1_SMS, 'skipped', 'consent_withdrawn'],
            [self::K1_EMAIL, 'skipped', 'address_missing'],
            [self::K2_SMS, 'skipped', 'recipient_deleted'],
            [self::K3_EMAIL, 'skipped', 'address_changed'],
        ], Message::query()->orderBy('id')->get()->map(fn (Message $m): array => [$m->address, $m->status->value, $m->skip_reason])->all());
        $this->assertSame([], $this->provider->calls);
        $this->assertSame(4, Message::query()->count());
        $delivery = $this->delivery();
        $this->assertSame(['done', 2, 2, 0], [$delivery['state'], $delivery['channels']['sms']['skipped'], $delivery['channels']['email']['skipped'], $delivery['channels']['sms']['failed']]);
    }

    public function test_temporary_failures_are_retried_with_backoff_and_permanent_ones_are_not(): void
    {
        $this->provider->sends(self::K1_SMS, '503', '503')->sends(self::K2_SMS, '422');
        $this->approve()->assertOk();

        $this->work();
        $k1 = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        $this->assertSame([MessageStatus::Retrying, 1, 'HTTP 503: Geçici hata'], [$k1->status, $k1->attempts, $k1->last_error]);
        $this->assertSame([MessageStatus::Failed, 1, 'HTTP 422: Alıcı reddedildi'], [
            Message::query()->where('address', self::K2_SMS)->value('status'),
            (int) Message::query()->where('address', self::K2_SMS)->value('attempts'),
            Message::query()->where('address', self::K2_SMS)->value('last_error'),
        ]);

        // Backoff: 1 s after the first failure, 1–2 s after the second.
        $this->travel(1)->seconds();
        $this->work();
        $this->assertSame([MessageStatus::Retrying, 2], [$k1->refresh()->status, $k1->attempts]);
        $this->travel(2)->seconds();
        $this->work();

        $this->assertSame([MessageStatus::Sent, 3], [$k1->refresh()->status, $k1->attempts]);
        $this->assertCount(1, $this->provider->callsTo(self::K2_SMS), 'a permanent refusal is not retried');
        $this->assertSame([1, 1], [$this->delivery()['channels']['sms']['sent'], $this->delivery()['channels']['sms']['failed']]);
    }

    public function test_a_429_holds_every_call_on_the_channel_for_the_requested_time(): void
    {
        $this->provider->sends(self::K1_SMS, '429:3');
        $this->approve()->assertOk();

        $this->work();

        // K1's SMS waits 3 s; K2's SMS is not even tried meanwhile, and that wait is not an attempt. Email goes on.
        $sms = Message::query()->where('channel', 'sms')->orderBy('id')->get();
        $this->assertSame([[MessageStatus::Retrying, 1], [MessageStatus::Queued, 0]], $sms->map(fn (Message $m): array => [$m->status, $m->attempts])->all());
        $this->assertSame(1, count(array_filter($this->provider->calls, fn (array $c): bool => $c['channel'] === 'sms')));
        $this->assertSame(2, Message::query()->where('channel', 'email')->where('status', 'sent')->count());

        $this->travel(2)->seconds();
        $this->assertSame(0, $this->work(), 'nothing is due before Retry-After has passed');
        $this->travel(1)->seconds();
        $this->work();

        $this->assertSame([MessageStatus::Sent, MessageStatus::Sent], Message::query()->where('channel', 'sms')->orderBy('id')->pluck('status')->all());
    }

    public function test_a_lost_answer_is_checked_by_key_and_the_message_is_delivered_once(): void
    {
        // K1's SMS is stored by the provider but the answer is lost; K2's SMS times out before arriving.
        $this->provider->sends(self::K1_SMS, 'lose')->sends(self::K2_SMS, 'timeout');
        $this->approve()->assertOk();

        $this->work();

        $k1 = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        $this->assertSame([MessageStatus::Sent, 1, false], [$k1->status, $k1->attempts, $k1->outcome_unknown]);
        $this->assertSame(['send', 'lookup'], array_column($this->provider->callsTo(self::K1_SMS), 'kind'));

        // The lookup does not find K2's message. That is not proof (the call may still be under way), so the
        // outcome stays unknown until the retry, with the same key, is accepted.
        $k2 = Message::query()->where('address', self::K2_SMS)->firstOrFail();
        $this->assertSame([MessageStatus::Retrying, true], [$k2->status, $k2->outcome_unknown]);
        $this->workUntilDelivered();
        $this->assertSame([MessageStatus::Sent, 2, false], [$k2->refresh()->status, $k2->attempts, $k2->outcome_unknown]);
        $this->assertSame(['send', 'lookup', 'send'], array_column($this->provider->callsTo(self::K2_SMS), 'kind'));
        $this->assertCount(4, $this->provider->accepted, 'every message accepted exactly once');
    }

    public function test_more_than_six_rate_limits_leave_the_send_budget_available_and_accept_once(): void
    {
        $this->provider->sends(self::K1_SMS, ...array_fill(0, 8, '429:2'));
        $this->approve()->assertOk();

        $this->workUntilDelivered();

        $message = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        $this->assertSame(MessageStatus::Sent, $message->status);
        $this->assertSame([9, 8, 1], [$message->attempts, $message->rate_limited_attempts, $message->countedAttempts()]);
        $calls = $this->provider->callsTo(self::K1_SMS);
        $this->assertCount(9, $calls);
        $this->assertCount(1, array_unique(array_column($calls, 'key')));
        $this->assertCount(1, array_filter($this->provider->accepted, fn (array $row): bool => $row['to'] === self::K1_SMS));
        $this->getJson("/api/campaigns/{$this->campaign->id}/delivery")->assertOk()->assertJsonFragment([
            'id' => $message->id,
            'attempts' => 9,
            'rate_limited_attempts' => 8,
            'counted_attempts' => 1,
        ]);
        $this->assertSame(8, $this->delivery()['channels']['sms']['rate_limited']);
    }

    public function test_rate_limits_neither_advance_error_backoff_nor_reset_the_error_budget(): void
    {
        config(['delivery.max_attempts' => 3]);
        $this->provider->sends(self::K1_SMS, '503', '429:2', '429:2', '503', '503');
        $this->approve()->assertOk();
        $message = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        $sender = app(MessageSender::class);

        $this->assertSame(1, $sender->attempt($message->id));
        $this->travel(1)->seconds();
        $this->assertSame(2, $sender->attempt($message->id));
        $this->travel(2)->seconds();
        $this->assertSame(2, $sender->attempt($message->id), '429 must not spend the third and last attempt');
        $this->travel(2)->seconds();
        $delay = $sender->attempt($message->id);
        $this->assertContains($delay, [1, 2], 'this is the second actual error, not the fourth');
        $this->travel(2)->seconds();
        $this->assertNull($sender->attempt($message->id));

        $message->refresh();
        $this->assertSame([MessageStatus::Failed, 5, 2, 3], [$message->status, $message->attempts, $message->rate_limited_attempts, $message->countedAttempts()]);
        $this->assertStringStartsWith('3 denemeden sonra:', (string) $message->last_error);
        $this->assertCount(5, $this->provider->callsTo(self::K1_SMS));
        $this->assertNull($sender->attempt($message->id));
        $this->assertCount(5, $this->provider->callsTo(self::K1_SMS), 'a final message is never sent again');
    }

    public function test_a_lookup_429_does_not_refund_an_unanswered_send(): void
    {
        config(['delivery.max_attempts' => 2]);
        $this->provider->sends(self::K1_SMS, 'timeout', 'timeout')->lookups(self::K1_SMS, '429:2', '429:2');
        $this->approve()->assertOk();

        $this->workUntilDelivered();

        $message = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        $this->assertSame([MessageStatus::Unknown, 2, 0, 2], [$message->status, $message->attempts, $message->rate_limited_attempts, $message->countedAttempts()]);
        $this->assertSame(['send', 'lookup', 'send', 'lookup'], array_column($this->provider->callsTo(self::K1_SMS), 'kind'));
        $this->assertSame(2, $this->delivery()['channels']['sms']['rate_limited'], 'lookup throttles still appear in provider metrics');
    }

    public function test_a_rate_limit_past_the_deadline_keeps_an_earlier_unanswered_outcome_unknown(): void
    {
        $this->provider->sends(self::K1_SMS, 'lose', '429:7200')->lookups(self::K1_SMS, '503');
        $this->approve()->assertOk();
        $message = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        $sender = app(MessageSender::class);
        $this->assertSame(1, $sender->attempt($message->id));
        $this->travel(1)->seconds();
        $this->assertNull($sender->attempt($message->id));

        $message->refresh();
        $this->assertSame([MessageStatus::Unknown, 2, 1, 1], [$message->status, $message->attempts, $message->rate_limited_attempts, $message->countedAttempts()]);
        $this->assertTrue($message->outcome_unknown);
        $this->assertStringContainsString('gönderim süresi o zamana kadar doluyor', (string) $message->last_error);
        $this->assertCount(1, $this->provider->accepted);
        $this->assertCount(3, $this->provider->callsTo(self::K1_SMS));
    }

    public function test_when_the_outcome_cannot_be_learned_the_message_is_reported_as_unknown(): void
    {
        $attempts = (int) config('delivery.max_attempts');
        // K1: every answer is lost and every lookup fails. K2: every call fails before reaching the provider.
        $this->provider->sends(self::K1_SMS, ...array_fill(0, $attempts, 'lose'))->lookups(self::K1_SMS, ...array_fill(0, $attempts, '503'));
        $this->provider->sends(self::K2_SMS, ...array_fill(0, $attempts, '503'));
        $this->approve()->assertOk();

        $this->workUntilDelivered();

        $k1 = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        $k2 = Message::query()->where('address', self::K2_SMS)->firstOrFail();
        $this->assertSame([MessageStatus::Unknown, $attempts, true], [$k1->status, $k1->attempts, $k1->outcome_unknown]);
        $this->assertStringStartsWith("{$attempts} denemeden sonra: Yanıt alınamadı", (string) $k1->last_error);
        $this->assertSame([MessageStatus::Failed, $attempts, false], [$k2->status, $k2->attempts, $k2->outcome_unknown]);
        $this->assertCount(3, $this->provider->accepted, 'K1 was accepted once; the report does not claim it was');

        $delivery = $this->delivery();
        $this->assertSame(['done', 1, 1, 0], [$delivery['state'], $delivery['channels']['sms']['unknown'], $delivery['channels']['sms']['failed'], $delivery['channels']['sms']['sent']]);
        $this->assertSame(['unknown', 'failed'], array_slice(array_column($delivery['messages'], 'status'), 0, 2), 'problems are listed first');
    }

    public function test_after_an_unanswered_call_a_message_is_never_reported_as_certainly_failed_or_skipped(): void
    {
        $attempts = (int) config('delivery.max_attempts');
        // Each first call is still under way when the lookup asks, and arrives only after the next call was answered.
        // K1: then only temporary failures. K2: then a permanent refusal.
        $this->provider->sends(self::K1_SMS, 'late', ...array_fill(0, $attempts - 1, '503'))->sends(self::K2_SMS, 'late', '422');
        $this->approve()->assertOk();

        $this->workUntilDelivered();

        // Both were in fact accepted, once; neither is reported as failed.
        $this->assertSame(1, count(array_filter($this->provider->accepted, fn (array $m): bool => $m['to'] === self::K1_SMS)));
        $this->assertSame(1, count(array_filter($this->provider->accepted, fn (array $m): bool => $m['to'] === self::K2_SMS)));
        $this->assertSame([MessageStatus::Unknown, MessageStatus::Unknown], [
            Message::query()->where('address', self::K1_SMS)->value('status'),
            Message::query()->where('address', self::K2_SMS)->value('status'),
        ]);
        $this->assertSame('HTTP 422: Alıcı reddedildi', Message::query()->where('address', self::K2_SMS)->value('last_error'));
    }

    public function test_a_run_that_died_during_its_call_leaves_the_outcome_unknown_even_if_the_channel_is_then_skipped(): void
    {
        $this->approve()->assertOk();
        $message = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        // Its worker died during the call; then Ayşe withdraws SMS consent before the job runs again, after the
        // queue's retry_after.
        $message->forceFill(['status' => MessageStatus::Sending, 'attempts' => 1])->save();
        DB::table('recipients')->where('external_ref', 'ref-K1')->update(['sms_consent' => false]);
        $this->travel((int) config('queue.connections.database.retry_after'))->seconds();

        $this->work();

        $message->refresh();
        $this->assertSame([MessageStatus::Unknown, 'consent_withdrawn', true], [$message->status, $message->skip_reason, $message->outcome_unknown]);
        $this->assertSame([], $this->provider->callsTo(self::K1_SMS), 'not sent again');
    }

    public function test_a_job_that_gives_up_settles_its_message_and_a_late_run_changes_nothing(): void
    {
        $this->approve()->assertOk();
        [$queued, $sending] = Message::query()->where('channel', 'sms')->orderBy('id')->get()->all();
        $sending->forceFill(['status' => MessageStatus::Sending, 'attempts' => 1])->save();

        app(MessageSender::class)->giveUp($queued->id, 'Gönderim işi sonlandı: süre doldu.');
        app(MessageSender::class)->giveUp($sending->id, 'Gönderim işi sonlandı: süre doldu.');
        $this->assertSame([MessageStatus::Failed, MessageStatus::Unknown], $this->statuses($queued->id, $sending->id));

        // Their jobs still run later: a final message is left alone.
        $this->work();
        $this->assertSame([MessageStatus::Failed, MessageStatus::Unknown], $this->statuses($queued->id, $sending->id));
        $this->assertSame([], $this->provider->callsTo(self::K1_SMS));
    }

    public function test_a_run_after_the_delivery_deadline_ends_the_message_without_a_call(): void
    {
        $this->approve()->assertOk();
        [$queued, $sending] = Message::query()->where('channel', 'sms')->orderBy('id')->get()->all();
        // K2's last run stopped during its call.
        $sending->forceFill(['status' => MessageStatus::Sending, 'attempts' => 1])->save();

        // The queue was stuck for longer than the deadline, an hour after the approval.
        $this->travel((int) config('delivery.job_deadline_minutes') + 1)->minutes();
        $this->work();

        // Never sent: failed. K2's call may have arrived: unknown, never "failed". The emails were never sent either.
        $this->assertSame([MessageStatus::Failed, MessageStatus::Unknown], $this->statuses($queued->id, $sending->id));
        $this->assertSame('Gönderim süresi doldu.', $queued->refresh()->last_error);
        $this->assertSame(['failed'], Message::query()->where('channel', 'email')->distinct()->pluck('status')->map(fn ($s) => $s->value)->all());
        $this->assertSame([], $this->provider->calls, 'no call after the deadline');
        $this->assertSame(0, DB::table('jobs')->count(), 'every job ended with its message');
    }

    #[DataProvider('rateLimitsBeforeFinalAttempt')]
    public function test_a_run_that_stops_during_the_last_attempt_is_looked_up_and_never_spends_a_seventh_counted_attempt(int $rateLimits): void
    {
        $attempts = (int) config('delivery.max_attempts');
        // Temporary failures, then the worker stops during the last allowed call. K1's provider had already stored
        // the message, K2's had not.
        $prefix = [...array_fill(0, $rateLimits, '429:1'), ...array_fill(0, $attempts - 1, '503')];
        $this->provider->sends(self::K1_SMS, ...[...$prefix, 'crash:stored']);
        $this->provider->sends(self::K2_SMS, ...[...$prefix, 'crash']);
        $this->approve()->assertOk();

        $this->workUntilDelivered();

        $k1 = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        $k2 = Message::query()->where('address', self::K2_SMS)->firstOrFail();
        $this->assertSame([MessageStatus::Sent, $attempts], [$k1->status, $k1->countedAttempts()]);
        // K2's last call may have arrived as far as anyone can tell: unknown, never "failed".
        $this->assertSame([MessageStatus::Unknown, $attempts, true], [$k2->status, $k2->countedAttempts(), $k2->outcome_unknown]);
        $this->assertSame([$rateLimits, $rateLimits], [$k1->rate_limited_attempts, $k2->rate_limited_attempts]);
        foreach ([self::K1_SMS, self::K2_SMS] as $to) {
            $kinds = array_column($this->provider->callsTo($to), 'kind');
            $this->assertSame($attempts + $rateLimits, count(array_keys($kinds, 'send', true)), "{$to}: at most {$attempts} counted calls plus recorded 429s");
            $this->assertSame('lookup', end($kinds), "{$to}: the last call's outcome is looked up instead");
        }
        $this->assertCount(3, $this->provider->accepted, 'K2 never arrived, the others once each');
    }

    /** @return array<string, array{int}> */
    public static function rateLimitsBeforeFinalAttempt(): array
    {
        return ['no rate limits' => [0], 'three rate limits before errors' => [3]];
    }

    public function test_the_rate_limit_counter_migration_preserves_old_messages_and_jobs(): void
    {
        $this->approve()->assertOk();
        $this->workUntilDelivered();
        $snapshot = fn (): array => DB::table('messages')->orderBy('id')->get()
            ->map(fn (object $row): array => array_diff_key((array) $row, ['rate_limited_attempts' => 0]))->all();
        $before = $snapshot();
        $jobs = DB::table('jobs')->orderBy('id')->get()->toArray();
        $migration = require database_path('migrations/2026_12_10_000002_add_rate_limited_attempts_to_messages.php');
        $migration->down();
        $migration->up();

        $this->assertSame($before, $snapshot());
        $this->assertSame($jobs, DB::table('jobs')->orderBy('id')->get()->toArray());
        $this->assertSame([0], Message::query()->distinct()->pluck('rate_limited_attempts')->all());
        $this->assertSame(['sent'], DB::table('messages')->distinct()->pluck('status')->all(), 'no old message is reopened');
    }

    public function test_a_second_run_never_calls_beside_a_run_that_is_sending_the_message(): void
    {
        $this->approve()->assertOk();
        $message = Message::query()->where('address', self::K1_SMS)->firstOrFail();
        // The same message reaches a second worker while the first one's call is under way.
        $second = 0;
        $this->provider->during(self::K1_SMS, function () use ($message, &$second): void {
            $second = app(MessageSender::class)->attempt($message->id);
        });

        $this->assertNull(app(MessageSender::class)->attempt($message->id));

        // The second run made no call; it comes back once the first run is surely over (the queue's retry_after).
        $this->assertSame((int) config('queue.connections.database.retry_after'), $second);
        $this->assertCount(1, $this->provider->callsTo(self::K1_SMS));
        $this->assertSame([MessageStatus::Sent, 1, false], [$message->refresh()->status, $message->attempts, $message->outcome_unknown]);
        $this->assertNull(app(MessageSender::class)->attempt($message->id), 'when it comes back the message is final');
        $this->assertCount(1, $this->provider->callsTo(self::K1_SMS));
    }

    public function test_consent_withdrawn_while_a_message_waits_stops_it_before_the_call(): void
    {
        $this->provider->sends(self::K2_SMS, '429:5');
        $this->approve()->assertOk();
        [$k1, $k2] = Message::query()->where('channel', 'sms')->orderBy('id')->get()->all();

        // K1 waits half a second for its slot of the SMS limit; meanwhile Ayşe withdraws SMS consent.
        DB::table('channel_rate_limits')->upsert([['channel' => 'sms', 'next_slot_us' => (int) now()->getPreciseTimestamp(6) + 500_000]], ['channel'], ['next_slot_us']);
        Sleep::whenFakingSleep(fn () => DB::table('recipients')->where('external_ref', 'ref-K1')->update(['sms_consent' => false]));

        $this->assertNull(app(MessageSender::class)->attempt($k1->id));
        $this->assertSame([MessageStatus::Skipped, 'consent_withdrawn', 0], [$k1->refresh()->status, $k1->skip_reason, $k1->attempts]);
        $this->assertSame([], $this->provider->callsTo(self::K1_SMS));

        // K2's call gets a 429; while it waits, Mehmet withdraws SMS consent: it is not called again.
        $this->assertSame(5, app(MessageSender::class)->attempt($k2->id));
        DB::table('recipients')->where('external_ref', 'ref-K2')->update(['sms_consent' => false]);
        $this->travel(5)->seconds();
        $this->assertNull(app(MessageSender::class)->attempt($k2->id));
        $this->assertSame([MessageStatus::Skipped, 'consent_withdrawn', 1], [$k2->refresh()->status, $k2->skip_reason, $k2->attempts]);
        $this->assertCount(1, $this->provider->callsTo(self::K2_SMS));
    }

    public function test_the_providers_retry_after_is_never_shortened_also_when_a_status_lookup_gets_it(): void
    {
        // K1's SMS gets a 429 asking for 600 s. K1's email goes unanswered, and its status lookup gets a 429 asking
        // for 7 s.
        $this->provider->sends(self::K1_SMS, '429:600')->sends(self::K1_EMAIL, 'timeout')->lookups(self::K1_EMAIL, '429:7');
        $this->approve()->assertOk();

        $this->workUntilDelivered();

        $sms = array_values(array_filter($this->provider->calls, fn (array $c): bool => $c['channel'] === 'sms'));
        $email = array_values(array_filter($this->provider->calls, fn (array $c): bool => $c['channel'] === 'email'));
        $this->assertSame(['send', 'send', 'lookup', 'send', 'send'], [$sms[0]['kind'], ...array_column($email, 'kind')]);
        // Every later call on the channel, from any message, waits the full time from the answer that asked for it.
        $this->assertCount(3, $sms);
        foreach (array_slice($sms, 1) as $call) {
            $this->assertGreaterThanOrEqual($sms[0]['clock'] + 600_000_000, $call['clock']);
        }
        foreach (array_slice($email, 2) as $call) {
            $this->assertGreaterThanOrEqual($email[1]['clock'] + 7_000_000, $call['clock']);
        }
        $this->assertSame(['sent'], Message::query()->distinct()->pluck('status')->map(fn ($s) => $s->value)->all());
    }

    public function test_a_wait_that_would_end_after_the_delivery_deadline_ends_the_message_instead_of_leaving_it_waiting(): void
    {
        // Two hours, past the deadline of an hour after approval: no call is made earlier, and nothing hangs.
        $this->provider->sends(self::K1_SMS, '429:7200');
        $this->approve()->assertOk();

        $this->work();

        [$k1, $k2] = Message::query()->where('channel', 'sms')->orderBy('id')->get()->all();
        $this->assertSame([[MessageStatus::Failed, 1], [MessageStatus::Failed, 0]], [[$k1->status, $k1->attempts], [$k2->status, $k2->attempts]]);
        $this->assertStringContainsString('gönderim süresi o zamana kadar doluyor', (string) $k1->last_error);
        $this->assertStringContainsString('Kanal 7200 sn daha kapalı', (string) $k2->last_error);
        $this->assertSame(1, count(array_filter($this->provider->calls, fn (array $c): bool => $c['channel'] === 'sms')));
        $this->assertSame('done', $this->delivery()['state']);
    }

    public function test_an_empty_200_is_not_taken_for_an_acceptance(): void
    {
        // K1's call is answered 200 with an empty body, and nothing was stored. K2's message was stored, but the
        // answer was lost and its status lookup is answered 200 with an empty body.
        $this->provider->sends(self::K1_SMS, 'empty')->sends(self::K2_SMS, 'lose')->lookups(self::K2_SMS, 'empty');
        $this->approve()->assertOk();

        $this->work();

        [$k1, $k2] = Message::query()->where('channel', 'sms')->orderBy('id')->get()->all();
        $this->assertSame([[MessageStatus::Retrying, true], [MessageStatus::Retrying, true]], [[$k1->status, $k1->outcome_unknown], [$k2->status, $k2->outcome_unknown]]);
        $this->assertStringContainsString('mesaj kimliği yok', (string) $k1->last_error);

        $this->workUntilDelivered();

        foreach ([$k1->refresh(), $k2->refresh()] as $message) {
            $this->assertSame(MessageStatus::Sent, $message->status);
            $this->assertSame($this->provider->accepted[$message->idempotency_key]['id'], $message->provider_message_id);
        }
        $this->assertCount(4, $this->provider->accepted, 'each message accepted once');
    }

    public function test_the_longest_texts_the_screen_accepts_are_approved_and_arrive_whole(): void
    {
        // 40 family emoji: 40 characters on screen (the subject allows 80), but 280 code points. 12,000 "ğ" in the body.
        $subject = str_repeat('👨‍👩‍👧‍👦', 40);
        $body = str_repeat('ğ', 12000);
        $campaign = app(CampaignReview::class)->create('Uzun', SegmentRule::fromArray(ExampleBrief::rule()), Texts::same(Draft::normalized('Merhaba {{first_name}}', $subject, $body)));
        $version = $this->getJson("/api/campaigns/{$campaign->id}")->assertJsonPath('data.checks.problems', [])->json('data.audience.version');

        $this->postJson("/api/campaigns/{$campaign->id}/approval", ['revision' => 1, 'audience_version' => $version])->assertOk();
        $this->work();

        $emails = array_values(array_filter($this->provider->accepted, fn (array $m): bool => $m['channel'] === 'email'));
        $this->assertCount(2, $emails);
        foreach ($emails as $email) {
            $this->assertTrue($email['subject'] === $subject && $email['body'] === $body, 'subject and body arrive unchanged');
        }
        $this->assertSame(['sent'], Message::query()->where('campaign_id', $campaign->id)->distinct()->pluck('status')->map(fn ($s) => $s->value)->all());
    }

    public function test_campaigns_approved_before_sending_existed_are_never_sent(): void
    {
        // Approved without messages, as campaigns approved in stage 7 were.
        $this->campaign->forceFill(['status' => CampaignStatus::Approved, 'approved_revision' => 1, 'approved_at' => now()])->save();

        $this->assertSame('not_sent', $this->delivery()['state']);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->getJson('/api/campaigns/'.$this->campaign->id.'/delivery')->assertJsonPath('data.total', 0);
        $this->assertSame('draft', $this->getJson('/api/campaigns/'.app(CampaignReview::class)->create(
            'Taslak',
            SegmentRule::fromArray(ExampleBrief::rule()),
            Texts::same(Draft::normalized('a', 'b', 'c')),
        )->id.'/delivery')->json('data.state'));
    }

    /**
     * @return TestResponse<Response>
     */
    private function approve(): TestResponse
    {
        $version = $this->getJson("/api/campaigns/{$this->campaign->id}")->json('data.audience.version');

        return $this->postJson("/api/campaigns/{$this->campaign->id}/approval", ['revision' => 1, 'audience_version' => $version]);
    }

    /**
     * Read from the database on every call.
     *
     * @return list<MessageStatus>
     *
     * @phpstan-impure
     */
    private function statuses(int ...$ids): array
    {
        return array_values(Message::query()->whereKey($ids)->orderBy('id')->get()->map(fn (Message $m): MessageStatus => $m->status)->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function delivery(): array
    {
        return $this->getJson("/api/campaigns/{$this->campaign->id}/delivery")->assertOk()->json('data');
    }
}
