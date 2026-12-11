<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Delivery\MessageSender;
use App\Enums\MessageStatus;
use App\Generation\Draft;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ExampleBrief;
use Tests\Support\FakeProvider;
use Tests\Support\Race;
use Tests\Support\Texts;
use Tests\TestCase;

/** Committed data and separate PostgreSQL sessions: consent changes at the claim boundary, not just before a job. */
class DeliveryClaimTest extends TestCase
{
    use DatabaseTruncation;

    private FakeProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        $this->seed(ReferenceAudienceSeeder::class);
        $this->provider = FakeProvider::install();
        $campaign = app(CampaignReview::class)->create('Örnek brief', SegmentRule::fromArray(ExampleBrief::rule()), Texts::same(Draft::normalized('Merhaba {{first_name}}', 'Konu', 'Gövde')));
        $version = $this->getJson("/api/campaigns/{$campaign->id}")->json('data.audience.version');
        $this->postJson("/api/campaigns/{$campaign->id}/approval", ['revision' => 1, 'audience_version' => $version])->assertOk();
        $default = (string) config('database.default');
        config(['database.connections.consent_writer' => config("database.connections.{$default}")]);
        // The old code waits on a held message row; keep a failing regression test bounded too.
        DB::statement("set lock_timeout = '150ms'");
    }

    protected function tearDown(): void
    {
        $writer = DB::connection('consent_writer');
        while ($writer->transactionLevel() > 0) {
            $writer->rollBack();
        }
        DB::purge('consent_writer');
        DB::statement('set lock_timeout = 0');
        DB::unprepared('drop trigger if exists reject_claim on messages; drop function if exists reject_claim();');
        DB::statement('truncate provider_reconciliations, provider_calls, queue_job_errors, messages, jobs, failed_jobs, campaign_audiences, campaign_revisions, campaigns, recipient_events, recipients, demo_settings restart identity cascade');
        DB::table('channel_rate_limits')->delete();
        parent::tearDown();
    }

    /** @return array<string, array{string, string|null, bool|string|null, string, bool}> */
    public static function eligibilityChanges(): array
    {
        return [
            'SMS consent' => ['sms', 'sms_consent', false, 'consent_withdrawn', false],
            'email consent' => ['email', 'email_consent', false, 'consent_withdrawn', false],
            'Unicode blank phone' => ['sms', 'phone', "\u{00A0}\u{2003}", 'address_missing', false],
            'changed email' => ['email', 'email', 'changed@example.com', 'address_changed', false],
            'deleted recipient' => ['sms', null, null, 'recipient_deleted', false],
            'earlier unknown outcome' => ['sms', 'sms_consent', false, 'consent_withdrawn', true],
        ];
    }

    #[DataProvider('eligibilityChanges')]
    public function test_a_change_committed_at_the_claim_boundary_prevents_the_send(string $channel, ?string $field, bool|string|null $value, string $reason, bool $unknown): void
    {
        $message = $this->message($channel);
        if ($unknown) {
            $message->forceFill(['outcome_unknown' => true, 'attempts' => 1, 'status' => MessageStatus::Retrying])->save();
        }
        $attempts = $message->attempts;
        $race = Race::atQuery(Race::MESSAGE_CLAIM_QUERY, [function () use ($message): array {
            $again = app(MessageSender::class)->attempt($message->id);

            return ['calls' => count($this->provider->calls), 'again' => $again];
        }], function () use ($message, $field, $value): void {
            $recipient = DB::connection('consent_writer')->table('recipients')->where('id', $message->recipient_id);
            $field === null ? $recipient->delete() : $recipient->update([$field => $value]);
        });

        $this->assertTrue($race['raced'], 'the worker reached its claim before the other session changed eligibility');
        $this->assertSame(0, $race['results'][0]['calls'], 'no call after the committed eligibility change');
        $message->refresh();
        $this->assertSame([$unknown ? MessageStatus::Unknown : MessageStatus::Skipped, $reason, $attempts, 0], [$message->status, $message->skip_reason, $message->attempts, $message->rate_limited_attempts]);
        if ($channel === 'sms' && $field === 'sms_consent' && ! $unknown) {
            $email = $this->message('email');
            $this->assertNull(app(MessageSender::class)->attempt($email->id));
            $this->assertSame(MessageStatus::Sent, $email->refresh()->status, 'SMS consent does not block email');
        }
    }

    /** @return array<string, array{bool}> */
    public static function transactionEndings(): array
    {
        return ['committed revocation' => [true], 'rolled back revocation' => [false]];
    }

    #[DataProvider('transactionEndings')]
    public function test_a_locked_recipient_defers_without_spending_an_attempt_then_uses_the_committed_state(bool $commit): void
    {
        $message = $this->message('sms');
        $writer = DB::connection('consent_writer');
        $writer->beginTransaction();
        $writer->table('recipients')->where('id', $message->recipient_id)->update(['sms_consent' => false]);

        $this->assertGreaterThan(0, app(MessageSender::class)->attempt($message->id));
        $this->assertSame([], $this->provider->calls);
        $this->assertSame([MessageStatus::Queued, 0, 0], [$message->refresh()->status, $message->attempts, $message->rate_limited_attempts]);
        $this->assertSame(0, DB::transactionLevel(), 'the failed claim releases its transaction');
        $commit ? $writer->commit() : $writer->rollBack();

        $this->travel(1)->seconds();
        $this->assertNull(app(MessageSender::class)->attempt($message->id));
        $this->assertSame($commit ? MessageStatus::Skipped : MessageStatus::Sent, $message->refresh()->status);
        $this->assertCount($commit ? 0 : 1, $this->provider->calls);
        $this->assertSame($commit ? 0 : 1, $message->attempts);
    }

    public function test_a_locked_message_defers_without_sending_or_spending_an_attempt(): void
    {
        $message = $this->message('sms');
        $writer = DB::connection('consent_writer');
        $writer->beginTransaction();
        $writer->table('messages')->where('id', $message->id)->lockForUpdate()->first();

        $this->assertGreaterThan(0, app(MessageSender::class)->attempt($message->id));
        $this->assertSame([], $this->provider->calls);
        $this->assertSame([MessageStatus::Queued, 0, 0], [$message->refresh()->status, $message->attempts, $message->rate_limited_attempts]);
        $writer->rollBack();
        $this->travel(1)->seconds();
        $this->assertNull(app(MessageSender::class)->attempt($message->id));
        $this->assertSame(MessageStatus::Sent, $message->refresh()->status);
    }

    public function test_provider_io_has_no_claim_locks_and_a_later_revocation_does_not_hide_acceptance(): void
    {
        $message = $this->message('sms');
        $this->provider->during($message->address, function () use ($message): void {
            $this->assertSame(0, DB::transactionLevel(), 'HTTP is outside the claim transaction');
            DB::connection('consent_writer')->transaction(function () use ($message): void {
                $writer = DB::connection('consent_writer');
                $writer->table('messages')->where('id', $message->id)->lock('for update nowait')->first();
                $writer->table('recipients')->where('id', $message->recipient_id)->lock('for update nowait')->first();
                $writer->table('recipients')->where('id', $message->recipient_id)->update(['sms_consent' => false]);
            });
            $this->assertGreaterThan(0, app(MessageSender::class)->attempt($message->id));
            $this->assertSame(MessageStatus::Sending, $message->refresh()->status, 'a second worker must not skip the active send');
        });

        $this->assertNull(app(MessageSender::class)->attempt($message->id));
        $this->assertSame([MessageStatus::Sent, 1], [$message->refresh()->status, $message->attempts]);
        $this->assertCount(1, $this->provider->calls);
        $this->assertCount(1, $this->provider->accepted);
    }

    public function test_an_unrelated_database_error_is_not_treated_as_lock_contention(): void
    {
        DB::unprepared(<<<'SQL'
            create function reject_claim() returns trigger language plpgsql as $$
            begin
                if new.status = 'sending' then raise exception 'claim write unavailable'; end if;
                return new;
            end $$;
            create trigger reject_claim before update on messages for each row execute function reject_claim();
        SQL);
        $message = $this->message('sms');
        try {
            app(MessageSender::class)->attempt($message->id);
            $this->fail('the database error must reach the queue retry handler');
        } catch (QueryException $exception) {
            $this->assertSame('P0001', $exception->getCode());
        }
        $this->assertSame([], $this->provider->calls);
        $this->assertSame([MessageStatus::Queued, 0], [$message->refresh()->status, $message->attempts]);
    }

    private function message(string $channel): Message
    {
        return Message::query()->where('channel', $channel)->orderBy('id')->firstOrFail();
    }
}
