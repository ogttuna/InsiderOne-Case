<?php

namespace Tests\Feature;

use App\Enums\RevisionSource;
use App\Models\Campaign;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ExampleBrief;
use Tests\Support\FakeClaude;
use Tests\TestCase;

/**
 * POST /api/generations with the mock LLM at the SDK's HTTP layer, on the reference dataset (KT-9: 4, 3, 2, 2;
 * SMS reaches K1 Ayşe Yılmaz and K2 Mehmet Demir, email reaches K1 and K3 Zeynep Şahin, all in İstanbul).
 */
class GenerationEndpointTest extends TestCase
{
    use RefreshDatabase;

    private const string BRIEF = "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder.";

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        $this->seed(ReferenceAudienceSeeder::class);
    }

    public function test_a_valid_generation_streams_the_audience_then_the_drafts_and_ends_with_done(): void
    {
        $draft = self::draft(
            sms: 'Merhaba {{first_name}}! Sepetin seni bekliyor 🛒 "%30" indirim şimdi.',
            subject: '{{first_name}}, sepetin seni bekliyor',
            body: "Merhaba {{first_name}},\n\n{{city}} için %30 indirim.",
            en: self::english('Hi {{first_name}}! Your cart is waiting 🛒 "30%" off now.', '{{first_name}}, your cart is waiting', "Hi {{first_name}},\n\n30% off in {{city}}."),
        );
        $claude = (new FakeClaude(ExampleBrief::answer(), $draft))->bind($this->app);

        $events = $this->events($this->generate());

        $this->assertSame('audience', $events[0]['type']);
        $this->assertSame(
            ['matching' => 4, 'reachable' => 3, 'sms' => 2, 'email' => 2, 'reference_date' => '2026-12-01'],
            $events[0]['counts'],
        );
        $this->assertSame(
            ['Şehir: İstanbul', 'Son 30 günde sepete ürün ekledi', 'Son 30 günde alışveriş yapmadı'],
            $events[0]['summary'],
        );

        $done = array_pop($events);
        $this->assertSame('done', $done['type']);
        $this->assertSame($draft, $done['draft']);

        // The pieces shown while streaming name their language and add up to the final draft: Turkish, then English.
        $deltas = array_slice($events, 1);
        $this->assertNotEmpty($deltas);
        $this->assertSame(['delta'], array_values(array_unique(array_column($deltas, 'type'))));
        $this->assertSame(['tr', 'en'], array_values(array_unique(array_column($deltas, 'language'))));
        $this->assertSame([
            'tr' => ['sms.text' => $draft['sms']['text'], 'email.subject' => $draft['email']['subject'], 'email.body' => $draft['email']['body']],
            'en' => ['sms.text' => $draft['en']['sms']['text'], 'email.subject' => $draft['en']['email']['subject'], 'email.body' => $draft['en']['email']['body']],
        ], $this->joined($deltas));

        // Measured after the values are filled in: "Mehmet" makes the longest SMS, "Zeynep" the longest subject.
        $this->assertSame(['limit' => 160, 'longest' => 60, 'over' => 0, 'recipients' => 2], $done['checks']['lengths']['sms']);
        $this->assertSame(['limit' => 80, 'longest' => 29, 'over' => 0, 'recipients' => 2], $done['checks']['lengths']['email_subject']);
        $this->assertSame([], $done['checks']['missing_values']);
        // Nobody in this audience speaks English: the English texts are checked without recipients.
        $this->assertSame(['limit' => 160, 'longest' => 42, 'over' => 0, 'recipients' => 0], $done['checks']['en']['lengths']['sms']);

        $this->assertCount(2, $claude->requests);
        $this->assertStringContainsString(self::BRIEF, (string) json_encode($claude->requests[1], JSON_UNESCAPED_UNICODE));

        // The checked draft is saved as revision 1 of a new campaign, with the validated rule.
        $campaign = Campaign::query()->sole();
        $this->assertSame(['id' => $campaign->id, 'revision' => 1], $done['campaign']);
        $this->assertSame([self::BRIEF, ExampleBrief::rule(), 'draft'], [$campaign->brief, $campaign->rule, $campaign->status->value]);
        $revision = $campaign->currentRevision();
        $this->assertSame([1, RevisionSource::Generated, $draft], [$revision->number, $revision->source, $revision->content()->toArray()]);
    }

    public function test_an_unsupported_or_unclear_brief_stops_before_any_rule_audience_or_content(): void
    {
        $unsupported = [['request' => '30 yaş üstü', 'reason' => 'Yaş bilgisi tutulmuyor.']];
        $unclear = [['part' => 'offer', 'request' => 'yeni sezon', 'missing' => 'Ne duyurulduğu: indirim mi, ürün mü?']];
        $claude = (new FakeClaude([
            'status' => 'needs_changes', 'rule' => null, 'unsupported' => $unsupported, 'unclear' => $unclear,
        ]))->bind($this->app);

        $events = $this->events($this->generate());

        $this->assertCount(1, $events);
        $this->assertSame(['error', 'needs_changes', 'segment'], [$events[0]['type'], $events[0]['code'], $events[0]['stage']]);
        $this->assertSame([$unsupported, $unclear], [$events[0]['unsupported'], $events[0]['unclear']]);
        $this->assertStringContainsString('desteklenmeyen ve belirsiz', $events[0]['message']);
        $this->assertCount(1, $claude->requests, 'no content call is made');
        $this->assertDatabaseEmpty('campaigns');
    }

    /**
     * @param  array<string, mixed>|string  $answer
     */
    #[DataProvider('invalidSegmentAnswers')]
    public function test_an_invalid_audience_answer_stops_before_the_content_call(array|string $answer, string $problem, int $calls): void
    {
        $claude = (new FakeClaude($answer))->bind($this->app);

        $events = $this->events($this->generate());

        $this->assertCount($calls, $events);
        $last = self::last($events);
        $this->assertSame(['error', 'invalid_output', 'segment'], [$last['type'], $last['code'], $last['stage']]);
        $this->assertStringContainsString($problem, implode(' ', $last['problems']));
        $this->assertCount($calls, $claude->requests, 'only permitted segment corrections, no content call');
        $this->assertDatabaseEmpty('campaigns');
    }

    /**
     * @return iterable<string, array{array<string, mixed>|string, string, int}>
     */
    public static function invalidSegmentAnswers(): iterable
    {
        $rule = ExampleBrief::rule();
        $rule['conditions'][] = ['type' => 'age', 'greater_than' => 30];
        $problem = [['request' => 'x', 'reason' => 'y']];

        yield 'rule with an unsupported condition' => [ExampleBrief::answer($rule), 'rule.conditions.3.type', 3];
        yield 'needs changes but also carries a rule' => [
            [...ExampleBrief::answer(), 'status' => 'needs_changes', 'unsupported' => $problem],
            '"needs_changes" yanıtında `rule` null olmalı', 1,
        ];
        yield 'needs changes without naming a problem' => [
            ['status' => 'needs_changes', 'rule' => null, 'unsupported' => [], 'unclear' => []],
            'en az bir sorun listelenmeli', 1,
        ];
        yield 'ok, but a problem is listed: a condition would be dropped' => [
            [...ExampleBrief::answer(), 'unsupported' => $problem],
            '"ok" yanıtında `rule` dolu, `unsupported` ve `unclear` boş olmalı', 1,
        ];
        yield 'unclear item about something else' => [
            ['status' => 'needs_changes', 'rule' => null, 'unsupported' => [], 'unclear' => [['part' => 'tone', 'request' => 'x', 'missing' => 'y']]],
            '`unclear.0.part` "audience" ya da "offer" olmalı', 1,
        ];
        yield 'a field missing' => [['status' => 'ok', 'rule' => ExampleBrief::rule(), 'unsupported' => []], '`unclear` eksik', 3];
        yield 'unknown status' => [[...ExampleBrief::answer(), 'status' => 'unsupported'], '`status` "ok" ya da "needs_changes" olmalı', 3];
        yield 'not JSON' => ['Tabii! İşte kural: {', 'geçerli bir JSON değil', 3];
    }

    /**
     * @param  array<string, mixed>|string  $draft
     */
    #[DataProvider('invalidDrafts')]
    public function test_an_invalid_draft_ends_with_an_error_and_never_with_done(array|string $draft, string $problem): void
    {
        (new FakeClaude(ExampleBrief::answer(), $draft))->bind($this->app);

        $events = $this->events($this->generate());
        $last = self::last($events);

        $this->assertNotContains('done', array_column($events, 'type'));
        $this->assertSame(['error', 'invalid_output', 'content'], [$last['type'], $last['code'], $last['stage']]);
        $this->assertStringContainsString($problem, implode(' ', $last['problems']));
        $this->assertDatabaseEmpty('campaigns');
    }

    /**
     * @return iterable<string, array{array<string, mixed>|string, string}>
     */
    public static function invalidDrafts(): iterable
    {
        $valid = self::draft('Merhaba {{first_name}}!', 'Konu', 'Gövde');

        yield 'broken JSON' => [substr(FakeClaude::json($valid), 0, -3), 'geçerli bir JSON değil'];
        yield 'missing field' => [['sms' => $valid['sms'], 'email' => ['subject' => 'Konu'], 'en' => $valid['en']], '`email.body` eksik'];
        yield 'wrong type' => [['sms' => ['text' => 160], 'email' => $valid['email'], 'en' => $valid['en']], '`sms.text` boş olmayan bir metin olmalı'];
        yield 'no English texts' => [['sms' => $valid['sms'], 'email' => $valid['email']], '`en` eksik'];
        yield 'English field missing' => [[...$valid, 'en' => ['sms' => $valid['en']['sms'], 'email' => ['body' => 'Body']]], '`en.email.subject` eksik'];
        yield 'blank English SMS' => [self::draft('Merhaba', 'Konu', 'Gövde', self::english(' ', 'Subject', 'Body')), '`en.sms.text` boş olmayan bir metin olmalı'];
        // Blank as the request trimming sees it (Str::trim): Unicode spaces and invisible characters too, so a text
        // the edit screen could never save is never saved from the model either.
        yield 'SMS of no-break spaces' => [self::draft("\u{00A0}\u{00A0}", 'Konu', 'Gövde'), '`sms.text` boş olmayan bir metin olmalı'];
        yield 'English body of a line separator and a zero-width space' => [
            self::draft('Merhaba', 'Konu', 'Gövde', self::english('Hi', 'Subject', "\u{2028}\u{200B}")),
            '`en.email.body` boş olmayan bir metin olmalı',
        ];
        yield 'unknown variable' => [self::draft('Merhaba {{first_name}}, kodun {{discount_code}}', 'Konu', 'Gövde'), '{{discount_code}}'];

        // 148 more characters after the names: "Ayşe Yılmaz" gives 160, "Mehmet Demir" 161. The family emoji is five
        // code points but one character, so counting code points instead of characters would fail both.
        $padding = str_repeat('ş', 147).'👨‍👩‍👧';
        yield 'SMS over 160 for one of two recipients' => [
            self::draft("{{first_name}} {{last_name}} {$padding}", 'Konu', 'Gövde'),
            'Türkçe SMS: değerler yerleşince en fazla 161 karakter oluyor (sınır 160); 1 / 2 alıcıda sınırı aşıyor.',
        ];
        yield 'subject over 80' => [
            self::draft('Merhaba', '{{city}} '.str_repeat('a', 72), 'Gövde'),
            'Türkçe E-posta konusu: değerler yerleşince en fazla 81 karakter oluyor (sınır 80); 2 / 2 alıcıda sınırı aşıyor.',
        ];
        // English texts are measured too; with no English speaker in the audience, as written.
        yield 'English SMS over 160' => [
            self::draft('Merhaba', 'Konu', 'Gövde', self::english(str_repeat('a', 161), 'Subject', 'Body')),
            'İngilizce SMS: 161 karakter (sınır 160).',
        ];
    }

    #[DataProvider('blankValues')]
    public function test_a_blank_value_is_reported_with_a_count_and_left_empty_not_an_error(string $blank): void
    {
        DB::table('recipients')->where('external_ref', 'ref-K1')->update(['first_name' => $blank]);
        (new FakeClaude(
            ExampleBrief::answer(),
            self::draft('Merhaba {{first_name}}!', '{{first_name}}, sepetin seni bekliyor', 'Merhaba {{last_name}}'),
        ))->bind($this->app);

        $events = $this->events($this->generate());
        $done = self::last($events);

        $this->assertSame('done', $done['type']);
        $this->assertSame([
            ['channel' => 'sms', 'field' => 'first_name', 'recipients' => 1],
            ['channel' => 'email', 'field' => 'first_name', 'recipients' => 1],
        ], $done['checks']['missing_values']);
        $this->assertSame('Merhaba {{first_name}}!', $done['draft']['sms']['text'], 'no fallback text is put in');
    }

    /**
     * Blank by the same definition as the texts (Str::trim); the value is still put in as it is, never replaced.
     *
     * @return iterable<string, array{string}>
     */
    public static function blankValues(): iterable
    {
        yield 'ASCII spaces' => ['  '];
        yield 'a no-break space' => ["\u{00A0}"];
        yield 'an em space and a zero-width space' => ["\u{2003}\u{200B}"];
    }

    /**
     * @param  'cut'|'max_tokens'  $ending
     */
    #[DataProvider('unfinishedStreams')]
    public function test_an_unfinished_draft_stream_ends_with_incomplete_even_after_text_was_shown(string $ending): void
    {
        $claude = (new FakeClaude(
            ExampleBrief::answer(),
            self::draft('Merhaba {{first_name}}!', 'Konu', 'Gövde'),
            $ending,
        ))->bind($this->app);

        $events = $this->events($this->generate());
        $types = array_column($events, 'type');

        $this->assertContains('delta', $types);
        $this->assertNotContains('done', $types);
        $this->assertNotContains('repairing', $types);
        $this->assertCount(2, $claude->requests, 'an unfinished answer is not corrected');
        $this->assertSame(['error', 'incomplete'], [self::last($events)['type'], self::last($events)['code']]);
        $this->assertDatabaseEmpty('campaigns');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unfinishedStreams(): iterable
    {
        yield 'connection cut before message_stop' => ['cut'];
        yield 'model stopped at max_tokens' => ['max_tokens'];
    }

    public function test_an_unreachable_model_ends_with_unavailable(): void
    {
        Sleep::fake();
        (new FakeClaude(new ConnectException('Connection refused', new Request('POST', 'http://fake-claude.test'))))->bind($this->app);

        $events = $this->events($this->generate());

        $this->assertSame([['error', 'unavailable', 'segment']], array_map(
            fn (array $event): array => [$event['type'], $event['code'], $event['stage']],
            $events,
        ));
        $this->assertDatabaseEmpty('campaigns');
    }

    public function test_the_brief_is_validated(): void
    {
        $this->postJson('/api/generations', ['brief' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['brief' => 'Brief boş olamaz.']);
        $this->postJson('/api/generations', ['brief' => str_repeat('a', 2001)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('brief');
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    private static function last(array $events): array
    {
        self::assertNotEmpty($events);

        return $events[count($events) - 1];
    }

    /**
     * The model's answer: Turkish texts, and English ones under `en` (plain ones unless given).
     *
     * @param  array{sms: array{text: string}, email: array{subject: string, body: string}}|null  $en
     * @return array{sms: array{text: string}, email: array{subject: string, body: string}, en: array{sms: array{text: string}, email: array{subject: string, body: string}}}
     */
    private static function draft(string $sms, string $subject, string $body, ?array $en = null): array
    {
        return ['sms' => ['text' => $sms], 'email' => ['subject' => $subject, 'body' => $body], 'en' => $en ?? self::english('Hi {{first_name}}!', 'Subject', 'Body')];
    }

    /**
     * @return array{sms: array{text: string}, email: array{subject: string, body: string}}
     */
    private static function english(string $sms, string $subject, string $body): array
    {
        return ['sms' => ['text' => $sms], 'email' => ['subject' => $subject, 'body' => $body]];
    }

    /**
     * @return TestResponse<Response>
     */
    private function generate(): TestResponse
    {
        return $this->postJson('/api/generations', ['brief' => self::BRIEF])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/x-ndjson');
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return list<array<string, mixed>>
     */
    private function events(TestResponse $response): array
    {
        $lines = array_filter(explode("\n", (string) $response->streamedContent()));

        return array_values(array_map(
            fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            $lines,
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $deltas
     * @return array<string, array<string, string>> language => field => text
     */
    private function joined(array $deltas): array
    {
        $empty = ['sms.text' => '', 'email.subject' => '', 'email.body' => ''];
        $joined = ['tr' => $empty, 'en' => $empty];

        foreach ($deltas as $delta) {
            $joined[(string) $delta['language']][(string) $delta['field']] .= (string) $delta['text'];
        }

        return $joined;
    }
}
