<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignAudiences;
use App\Campaigns\CampaignReview;
use App\Delivery\VariantSplit;
use App\Generation\Content;
use App\Generation\MessageTemplate;
use App\Models\Campaign;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoRecipientSeeder;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ExampleBrief;
use Tests\Support\FakeClaude;
use Tests\Support\FakeProvider;
use Tests\Support\RunsQueue;
use Tests\Support\Texts;
use Tests\TestCase;

/**
 * A/B campaigns (DECISIONS.md §25): two contents generated together, edited and checked together, and an audience
 * split person by person when the campaign is approved. On the reference dataset the example rule reaches K1 by SMS
 * and email, K2 by SMS only and K3 by email only; the split deals K1 (both channels) A, K3 (email only) B and K2
 * (SMS only) A.
 */
class AbVariantTest extends TestCase
{
    use RefreshDatabase;
    use RunsQueue;

    private const string BRIEF = "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder.";

    private const array A = [
        'sms' => ['text' => 'A: Merhaba {{first_name}}, sepetin seni bekliyor!'],
        'email' => ['subject' => 'A: {{first_name}}, %30 indirim', 'body' => "A gövdesi, {{first_name}}.\n{{city}}"],
        'en' => [
            'sms' => ['text' => 'A: Hi {{first_name}}, your cart is waiting!'],
            'email' => ['subject' => 'A: {{first_name}}, 30% off', 'body' => "A body, {{first_name}}.\n{{city}}"],
        ],
    ];

    private const array B = [
        'sms' => ['text' => 'B: {{first_name}}, %30 indirim sepetinde ⏰'],
        'email' => ['subject' => 'B: Sepetine özel %30', 'body' => 'B gövdesi, {{first_name}} {{last_name}}.'],
        'en' => [
            'sms' => ['text' => 'B: {{first_name}}, 30% off in your cart ⏰'],
            'email' => ['subject' => 'B: 30% off for your cart', 'body' => 'B body, {{first_name}} {{last_name}}.'],
        ],
    ];

    private FakeProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        Sleep::fake(syncWithCarbon: true);
        $this->provider = FakeProvider::install();
    }

    public function test_an_ab_generation_streams_both_variants_checks_both_and_saves_one_ab_campaign(): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        $claude = (new FakeClaude(ExampleBrief::answer(), ['a' => self::A, 'b' => self::B]))->bind($this->app);

        $events = $this->events($this->postJson('/api/generations', ['brief' => self::BRIEF, 'ab_test' => true]));

        $this->assertSame('audience', $events[0]['type']);
        $done = array_pop($events);
        $this->assertSame('done', $done['type']);
        $this->assertSame([self::A, self::B], [$done['draft'], $done['draft_b']]);
        $this->assertSame(['problems' => []], array_intersect_key($done['checks_b'], ['problems' => 0]));

        // The pieces name their variant and add up to each variant's texts.
        $joined = [];
        foreach (array_slice($events, 1) as $delta) {
            $this->assertSame('delta', $delta['type']);
            $key = $delta['language'] === 'en' ? "en.{$delta['field']}" : $delta['field'];
            $joined[$delta['variant']][$key] = ($joined[$delta['variant']][$key] ?? '').$delta['text'];
        }
        $fields = fn (array $texts): array => [
            'sms.text' => $texts['sms']['text'], 'email.subject' => $texts['email']['subject'], 'email.body' => $texts['email']['body'],
            'en.sms.text' => $texts['en']['sms']['text'], 'en.email.subject' => $texts['en']['email']['subject'], 'en.email.body' => $texts['en']['email']['body'],
        ];
        $this->assertSame(['a' => $fields(self::A), 'b' => $fields(self::B)], $joined);

        // One content call, asking for both variants with their own schema.
        $this->assertCount(2, $claude->requests);
        $content = $claude->requests[1];
        $this->assertStringContainsString('# Task: A/B message drafts', (string) json_encode($content['system'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->assertSame(['a', 'b'], $content['output_config']['format']['schema']['required']);

        $campaign = Campaign::query()->sole();
        $this->assertTrue($campaign->ab_test);
        $revision = $campaign->currentRevision();
        $this->assertSame([self::A, self::B], [$revision->content()->toArray(), $revision->variantB()?->toArray()]);
    }

    public function test_a_generation_without_ab_test_asks_for_one_content_as_before(): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        $claude = (new FakeClaude(ExampleBrief::answer(), self::A))->bind($this->app);

        $events = $this->events($this->postJson('/api/generations', ['brief' => self::BRIEF]));

        $done = array_pop($events);
        $this->assertIsArray($done);
        $this->assertSame(['done', self::A], [$done['type'], $done['draft']]);
        $this->assertArrayNotHasKey('draft_b', $done);
        $this->assertArrayNotHasKey('variant', $events[1]);
        $this->assertStringContainsString('# Task: message drafts', (string) json_encode($claude->requests[1]['system'], JSON_UNESCAPED_UNICODE));
        $campaign = Campaign::query()->sole();
        $this->assertFalse($campaign->ab_test);
        $this->assertNull($campaign->currentRevision()->variantB());
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('invalidVariantAnswers')]
    public function test_an_ab_generation_fails_and_saves_nothing_when_either_variant_is_invalid(array $answer, string $problem): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        (new FakeClaude(ExampleBrief::answer(), $answer))->bind($this->app);

        $events = $this->events($this->postJson('/api/generations', ['brief' => self::BRIEF, 'ab_test' => true]));

        $last = $events[count($events) - 1];
        $this->assertSame(['error', 'invalid_output', 'content'], [$last['type'], $last['code'], $last['stage']]);
        $this->assertStringContainsString($problem, implode(' | ', $last['problems']));
        $this->assertDatabaseEmpty('campaigns');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidVariantAnswers(): iterable
    {
        $b = self::B;
        unset($b['email']['body']);
        yield 'variant B misses a field' => [['a' => self::A, 'b' => $b], '`b.email.body` eksik.'];
        yield 'only one content' => [self::A, '`a` eksik.'];
        yield 'variant B over the SMS limit' => [
            ['a' => self::A, 'b' => [...self::B, 'sms' => ['text' => str_repeat('x', 161)]]],
            'B varyantı · Türkçe SMS: değerler yerleşince en fazla 161 karakter',
        ];
        yield 'variant A with an unknown variable' => [
            ['a' => [...self::A, 'sms' => ['text' => '{{code}}']], 'b' => self::B],
            'A varyantı · Türkçe SMS',
        ];
        yield "variant B's English subject of an em space" => [
            ['a' => self::A, 'b' => [...self::B, 'en' => [...self::B['en'], 'email' => ['subject' => "\u{2003}", 'body' => 'Body']]]],
            '`b.en.email.subject` boş olmayan bir metin olmalı.',
        ];
        yield 'variant B without English texts' => [
            ['a' => self::A, 'b' => ['sms' => self::B['sms'], 'email' => self::B['email']]],
            '`b.en` eksik.',
        ];
    }

    public function test_an_edit_of_an_ab_campaign_names_both_variants_and_both_are_checked(): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        $campaign = $this->abCampaign();
        $url = "/api/campaigns/{$campaign->id}/revisions";

        // Without variant B: refused, nothing saved.
        $this->postJson($url, ['base_revision' => 1, ...self::A])->assertUnprocessable()->assertJsonValidationErrors(['b']);

        // Variant B over the limit: refused with the problem on B's field.
        $tooLong = [...self::B, 'sms' => ['text' => str_repeat('y', 155).' {{first_name}}']];
        $this->postJson($url, ['base_revision' => 1, ...self::A, 'b' => $tooLong])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'invalid_draft')
            ->assertJsonStructure(['errors' => ['b.sms.text']])
            ->assertJsonMissingPath('errors.sms\.text');
        $this->assertSame(1, $campaign->refresh()->current_revision);

        // A valid edit of B saves both as revision 2; sending the same texts again saves nothing.
        $edited = [...self::B, 'sms' => ['text' => 'B2: {{first_name}}, son gün!']];
        $this->postJson($url, ['base_revision' => 1, ...self::A, 'b' => $edited])->assertCreated()
            ->assertJsonPath('data.revision.number', 2)
            ->assertJsonPath('data.revision.b.sms.text', 'B2: {{first_name}}, son gün!')
            ->assertJsonPath('data.revision.sms.text', self::A['sms']['text']);
        $this->postJson($url, ['base_revision' => 2, ...self::A, 'b' => $edited])->assertOk()->assertJsonPath('data.revision.number', 2);

        // A campaign with one content takes no variant B.
        $single = app(CampaignReview::class)->create('Tek içerik', SegmentRule::fromArray(ExampleBrief::rule()), $this->draft(self::A));
        $this->postJson("/api/campaigns/{$single->id}/revisions", ['base_revision' => 1, ...self::A, 'b' => self::B])
            ->assertUnprocessable()->assertJsonValidationErrors(['b']);
    }

    /**
     * @param  array{sms: array{text: string}, email: array{subject: string, body: string}, en: array{sms: array{text: string}, email: array{subject: string, body: string}}}  $b
     * @param  array<string, string>  $k1  changes to K1's record
     */
    #[DataProvider('variantsOverTheLimit')]
    public function test_an_ab_campaign_is_approved_only_when_both_variants_pass(array $b, array $k1, string $field, string $message): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        if ($k1 !== []) {
            DB::table('recipients')->where('email', 'k1@example.com')->update($k1);
        }
        $campaign = $this->abCampaign(b: $b);

        // Variant A passes in both languages; only B's one text is reported, and it blocks the approval.
        $details = $this->getJson("/api/campaigns/{$campaign->id}")->assertOk();
        $this->assertSame([false, ['invalid_draft']], [$details->json('data.approval.allowed'), $details->json('data.approval.blockers')]);
        $this->assertSame([], $details->json('data.checks.problems'));
        $this->assertSame([['field' => $field, 'message' => $message]], $details->json('data.checks_b.problems'));

        $this->approve($campaign)->assertUnprocessable()->assertJsonPath('errors', ["b.{$field}" => [$message]]);
        $this->assertDatabaseEmpty('messages');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>, string, string}>
     */
    public static function variantsOverTheLimit(): iterable
    {
        // Fits on its own and for "Ayşe", but not once "Mehmet" is filled in.
        yield "Turkish B's SMS" => [
            [...self::B, 'sms' => ['text' => str_repeat('z', 155).' {{first_name}}']],
            [],
            'sms.text',
            'değerler yerleşince en fazla 162 karakter oluyor (sınır 160); 1 / 2 alıcıda sınırı aşıyor.',
        ];
        // Only K1 gets English, and K1's long name pushes only B's English SMS over 160: 140 + 1 + 21 = 162. The
        // other three texts, which K1's name also goes into, still fit.
        yield "English B's SMS, for one English speaker's long name" => [
            [...self::B, 'en' => [...self::B['en'], 'sms' => ['text' => str_repeat('z', 140).' {{first_name}}']]],
            ['locale' => 'en-GB', 'first_name' => 'Maximiliana-Alexandra'],
            'en.sms.text',
            'değerler yerleşince en fazla 162 karakter oluyor (sınır 160); 1 / 1 alıcıda sınırı aşıyor.',
        ];
    }

    /**
     * @param  'cut'|'max_tokens'  $ending
     */
    #[DataProvider('unfinishedAnswers')]
    public function test_an_ab_answer_that_stops_in_its_last_english_field_saves_nothing(string $ending): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        // The last field written is variant B's English email body. Cut inside it, or whole but stopped at
        // max_tokens: either way the answer is not finished.
        $answer = FakeClaude::json(['a' => self::A, 'b' => self::B]);
        if ($ending === 'cut') {
            $answer = substr($answer, 0, (int) strrpos($answer, '{{last_name}}.'));
        }
        (new FakeClaude(ExampleBrief::answer(), $answer, $ending))->bind($this->app);

        $events = $this->events($this->postJson('/api/generations', ['brief' => self::BRIEF, 'ab_test' => true]));

        // That field was already on screen, then the generation failed and nothing was saved.
        $last = array_pop($events);
        $this->assertIsArray($last);
        $this->assertSame(['error', 'incomplete'], [$last['type'], $last['code'] ?? null]);
        $deltas = array_filter($events, fn (array $event): bool => $event['type'] === 'delta'
            && [$event['variant'], $event['language'], $event['field']] === ['b', 'en', 'email.body']);
        $this->assertStringStartsWith('B body, {{first_name}}', implode('', array_column($deltas, 'text')));
        $this->assertNotContains('done', array_column($events, 'type'));
        $this->assertDatabaseEmpty('campaigns');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unfinishedAnswers(): iterable
    {
        yield 'connection cut inside the field' => ['cut'];
        yield 'whole answer, stopped at max_tokens' => ['max_tokens'];
    }

    public function test_a_single_reachable_person_gets_variant_a_on_both_channels_and_b_is_reported_empty(): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        // Only K1 (both channels, English) is left to reach.
        DB::table('recipients')->where('email', 'k1@example.com')->update(['locale' => 'en-US']);
        DB::table('recipients')->where('email', 'k2@example.com')->update(['sms_consent' => false]);
        DB::table('recipients')->where('email', 'k3@example.com')->update(['email_consent' => false]);
        $campaign = $this->abCampaign();

        $this->assertSame(
            ['a' => ['people' => 1, 'sms' => 1, 'email' => 1], 'b' => ['people' => 0, 'sms' => 0, 'email' => 0]],
            $this->getJson("/api/campaigns/{$campaign->id}")->json('data.split'),
        );
        $this->approve($campaign)->assertOk();
        $this->workUntilDelivered();

        // One person, two messages, both variant A in English.
        $this->assertSame(['en', 'en'], Message::query()->pluck('language')->all());
        $this->assertSame(['a', 'a'], Message::query()->pluck('variant')->all());
        $accepted = array_column($this->provider->accepted, 'body', 'to');
        $this->assertSame(['+9990000000001' => 'A: Hi Ayşe, your cart is waiting!', 'k1@example.com' => "A body, Ayşe.\nİstanbul"], $accepted);

        // Variant B is reported with nobody in it: zeros, not missing.
        $delivery = $this->getJson("/api/campaigns/{$campaign->id}/delivery")->json('data');
        $this->assertSame('done', $delivery['state']);
        $this->assertSame([1, 2, 2], [$delivery['variants']['a']['people'], $delivery['variants']['a']['total'], $delivery['variants']['a']['sent']]);
        $b = $delivery['variants']['b'];
        $this->assertSame([0, 0, 0, 0], [$b['people'], $b['total'], $b['sent'], $b['failed']]);
        $this->assertSame([0, 0], [$b['channels']['sms']['total'], $b['channels']['email']['total']]);
    }

    public function test_the_review_screen_shows_the_split_and_which_variant_a_previewed_person_gets(): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        $campaign = $this->abCampaign();
        [$k1, $k2, $k3] = $this->people();

        $details = $this->getJson("/api/campaigns/{$campaign->id}")->assertOk();
        $this->assertTrue($details->json('data.ab_test'));
        $this->assertSame(['a' => ['people' => 2, 'sms' => 2, 'email' => 1], 'b' => ['people' => 1, 'sms' => 0, 'email' => 1]], $details->json('data.split'));
        $this->assertSame(self::B, array_intersect_key($details->json('data.revision.b'), self::B));

        $preview = fn (int $recipient): TestResponse => $this->postJson("/api/campaigns/{$campaign->id}/preview", [
            'recipient_id' => $recipient, ...self::A, 'b' => self::B,
        ])->assertOk();
        $this->assertSame(['a', 'B: Zeynep, %30 indirim sepetinde ⏰'], [
            $preview($k1)->json('data.recipient_variant'), $preview($k3)->json('data.rendered_b.sms.text'),
        ]);
        $this->assertSame(['b', 'a'], [$preview($k3)->json('data.recipient_variant'), $preview($k2)->json('data.recipient_variant')]);

        // After approval the stored variants are shown: the same ones.
        $this->approve($campaign)->assertOk();
        $this->assertSame('b', $preview($k3)->json('data.recipient_variant'));
        $this->assertSame($details->json('data.split'), $this->getJson("/api/campaigns/{$campaign->id}")->json('data.split'));
    }

    public function test_each_person_gets_one_variant_on_every_channel_and_the_halves_are_about_equal(): void
    {
        $this->seed(DemoRecipientSeeder::class);
        $rule = SegmentRule::fromArray(['conditions' => [['type' => 'city', 'equals' => 'İstanbul']]]);
        $campaign = app(CampaignReview::class)->create('Herkese A/B', $rule, $this->draft(self::A), $this->draft(self::B));

        $this->approve($campaign)->assertOk();

        $audience = app(CampaignAudiences::class)->now($campaign->refresh());
        $reachable = array_values(array_filter($audience->members, fn (array $m): bool => $m['sms_reachable'] || $m['email_reachable']));
        $this->assertGreaterThan(500, count($reachable));

        // Every message names a variant; every reachable person has exactly one, on every channel they get.
        $this->assertSame(0, Message::query()->where('campaign_id', $campaign->id)->whereNull('variant')->count());
        $perPerson = DB::table('messages')->where('campaign_id', $campaign->id)
            ->groupBy('recipient_id')->selectRaw('recipient_id, count(distinct variant) as variants')->pluck('variants', 'recipient_id');
        $this->assertCount(count($reachable), $perPerson);
        $this->assertSame([1], $perPerson->unique()->values()->map(fn ($n): int => (int) $n)->all());

        // About half each: people differ by at most one, each channel by at most two.
        $split = $this->getJson("/api/campaigns/{$campaign->id}")->json('data.split');
        $this->assertLessThanOrEqual(1, abs($split['a']['people'] - $split['b']['people']));
        $this->assertLessThanOrEqual(2, abs($split['a']['sms'] - $split['b']['sms']));
        $this->assertLessThanOrEqual(2, abs($split['a']['email'] - $split['b']['email']));
        $this->assertSame(count($reachable), $split['a']['people'] + $split['b']['people']);

        // Each message was written from its person's variant, in their language, with that person's values.
        $members = array_column($reachable, null, 'id');
        foreach (Message::query()->where('campaign_id', $campaign->id)->get() as $message) {
            $member = $members[$message->recipient_id];
            $texts = $message->variant === 'a' ? self::A : self::B;
            $texts = $member['language'] === 'en' ? $texts['en'] : $texts;
            $this->assertSame($member['language'], $message->language);
            $values = ['first_name' => $member['first_name'], 'last_name' => $member['last_name'], 'city' => $member['city']];
            $expected = $message->channel->value === 'sms' ? $texts['sms']['text'] : $texts['email']['body'];
            $this->assertSame(MessageTemplate::render($expected, $values), $message->body);
        }

        // The split depends on the campaign and the people only: computed again, it is what was stored.
        $stored = Message::query()->where('campaign_id', $campaign->id)->pluck('variant', 'recipient_id')->all();
        ksort($stored);
        $again = VariantSplit::assign($campaign->id, $audience);
        ksort($again);
        $this->assertSame($stored, $again);

        // Another campaign deals the same people differently.
        $this->assertNotSame($again, VariantSplit::assign($campaign->id + 1, $audience));
    }

    public function test_a_retry_sends_the_same_variant_and_results_are_shown_per_variant(): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        $campaign = $this->abCampaign();
        // K1's SMS fails once, then goes through; K3's email is refused for good.
        $this->provider->sends('+9990000000001', '503')->sends('k3@example.com', '422');

        $this->approve($campaign)->assertOk();
        $before = Message::query()->orderBy('id')->get(['id', 'variant', 'body'])->toArray();
        $this->workUntilDelivered();

        // Two calls for K1's SMS, both with variant A's text; nothing about any message's variant or text changed.
        $this->assertCount(2, $this->provider->callsTo('+9990000000001'));
        $this->assertSame($before, Message::query()->orderBy('id')->get(['id', 'variant', 'body'])->toArray());
        $accepted = array_column($this->provider->accepted, 'body', 'to');
        $this->assertSame('A: Merhaba Ayşe, sepetin seni bekliyor!', $accepted['+9990000000001']);
        $this->assertSame("A gövdesi, Ayşe.\nİstanbul", $accepted['k1@example.com']);

        $delivery = $this->getJson("/api/campaigns/{$campaign->id}/delivery")->assertOk()->json('data');
        $this->assertSame(['done', true], [$delivery['state'], $delivery['campaign']['ab_test']]);
        $a = $delivery['variants']['a'];
        $b = $delivery['variants']['b'];
        $this->assertSame([2, 3, 3, 0], [$a['people'], $a['total'], $a['sent'], $a['failed']]);
        $this->assertSame([2, 1, 1], [$a['channels']['sms']['sent'], $a['channels']['email']['sent'], $a['channels']['sms']['retried']]);
        $this->assertSame([1, 1, 0, 1], [$b['people'], $b['total'], $b['sent'], $b['failed']]);
        $this->assertSame(1, $b['channels']['email']['failed']);
        $this->assertSame([self::A['sms']['text'], self::B['email']['subject']], [$a['texts']['sms']['text'], $b['texts']['email']['subject']]);
        $this->assertEqualsCanonicalizing(['a', 'a', 'a', 'b'], array_column($delivery['messages'], 'variant'));
    }

    public function test_a_campaign_with_one_content_is_reported_without_variants(): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        $campaign = app(CampaignReview::class)->create('Tek içerik', SegmentRule::fromArray(ExampleBrief::rule()), $this->draft(self::A));

        $this->approve($campaign)->assertOk();

        $this->assertSame(0, Message::query()->whereNotNull('variant')->count());
        $this->assertNull($this->getJson("/api/campaigns/{$campaign->id}")->json('data.split'));
        $delivery = $this->getJson("/api/campaigns/{$campaign->id}/delivery")->json('data');
        $this->assertSame([false, null], [$delivery['campaign']['ab_test'], $delivery['variants']]);
    }

    public function test_a_scheduled_ab_campaign_waits_and_can_be_cancelled_like_any_other(): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        $campaign = $this->abCampaign();

        $this->approve($campaign, '2026-12-02T09:00:00+03:00')->assertOk();
        $this->assertSame(0, $this->work());
        $this->assertSame('scheduled', $this->getJson("/api/campaigns/{$campaign->id}/delivery")->json('data.state'));

        $this->postJson("/api/campaigns/{$campaign->id}/schedule-cancellation")->assertOk();

        $delivery = $this->getJson("/api/campaigns/{$campaign->id}/delivery")->json('data');
        $this->assertSame(['cancelled', 3, 1], [$delivery['state'], $delivery['variants']['a']['skipped'], $delivery['variants']['b']['skipped']]);
        $this->assertSame([], $this->provider->calls);
    }

    /**
     * @param  array{sms: array{text: string}, email: array{subject: string, body: string}, en: array{sms: array{text: string}, email: array{subject: string, body: string}}}  $b
     */
    private function abCampaign(array $b = self::B): Campaign
    {
        return app(CampaignReview::class)->create(self::BRIEF, SegmentRule::fromArray(ExampleBrief::rule()), $this->draft(self::A), $this->draft($b));
    }

    /**
     * @param  array{sms: array{text: string}, email: array{subject: string, body: string}, en: array{sms: array{text: string}, email: array{subject: string, body: string}}}  $texts
     */
    private function draft(array $texts): Content
    {
        return Texts::fromArray($texts);
    }

    /**
     * @return TestResponse<Response>
     */
    private function approve(Campaign $campaign, ?string $scheduledFor = null): TestResponse
    {
        $version = $this->getJson("/api/campaigns/{$campaign->id}")->json('data.audience.version');

        return $this->postJson("/api/campaigns/{$campaign->id}/approval", [
            'revision' => $campaign->refresh()->current_revision,
            'audience_version' => $version,
            'scheduled_for' => $scheduledFor,
        ]);
    }

    /**
     * K1, K2 and K3 of the reference dataset.
     *
     * @return array{int, int, int}
     */
    private function people(): array
    {
        $ids = DB::table('recipients')->whereIn('email', ['k1@example.com', 'k2@example.com', 'k3@example.com'])->orderBy('email')->pluck('id')->all();

        return [(int) $ids[0], (int) $ids[1], (int) $ids[2]];
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return list<array<string, mixed>>
     */
    private function events(TestResponse $response): array
    {
        $response->assertOk();

        return array_values(array_map(
            fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_filter(explode("\n", (string) $response->streamedContent())),
        ));
    }
}
