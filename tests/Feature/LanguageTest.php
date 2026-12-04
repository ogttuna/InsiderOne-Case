<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Models\Campaign;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ExampleBrief;
use Tests\Support\FakeProvider;
use Tests\Support\RunsQueue;
use Tests\Support\Texts;
use Tests\TestCase;

/**
 * Content in the recipient's language (DECISIONS.md §26). Every campaign has Turkish and English texts; a person
 * gets the language of their locale, Turkish when it is blank or not supported. Which language each person gets is
 * part of the reviewed audience, and is written on their messages at approval.
 *
 * On the reference dataset the example rule reaches K1 (Ayşe) by SMS and email, K2 (Mehmet) by SMS and K3 (Zeynep)
 * by email. Here K1's locale is `en-GB`, K2's blank and K3's `de`: K1 gets English, K2 and K3 Turkish.
 */
class LanguageTest extends TestCase
{
    use RefreshDatabase;
    use RunsQueue;

    private const array TEXTS = [
        'sms' => ['text' => 'Merhaba {{first_name}}, sepetin seni bekliyor!'],
        'email' => ['subject' => '{{first_name}}, %30 indirim', 'body' => "Merhaba {{first_name}} {{last_name}},\n{{city}} için indirim."],
        'en' => [
            'sms' => ['text' => 'Hi {{first_name}}, your cart is waiting!'],
            'email' => ['subject' => '{{first_name}}, 30% off', 'body' => "Hi {{first_name}} {{last_name}},\na discount in {{city}}."],
        ],
    ];

    private FakeProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        Sleep::fake(syncWithCarbon: true);
        $this->provider = FakeProvider::install();
        $this->seed(ReferenceAudienceSeeder::class);
        $this->locale('K1', 'en-GB');
        $this->locale('K2', '');
        $this->locale('K3', 'de');
    }

    public function test_each_person_gets_the_language_of_their_locale_and_turkish_when_it_is_blank_or_unsupported(): void
    {
        $campaign = $this->campaign();
        [$k1, $k2, $k3, $k4] = [$this->id('K1'), $this->id('K2'), $this->id('K3'), $this->id('K4')];

        // The review screen: who gets which language, the checks of each language against its own people, and a
        // sample with an English speaker and the people who get Turkish by default.
        $details = $this->getJson("/api/campaigns/{$campaign->id}")->assertOk();
        $this->assertSame(['tr' => 2, 'en' => 1, 'fallback' => 2], $details->json('data.audience.languages'));
        $this->assertSame([1, 1], [$details->json('data.checks.lengths.sms.recipients'), $details->json('data.checks.en.lengths.sms.recipients')]);
        $this->assertSame(self::TEXTS['en'], $details->json('data.revision.en'));
        $this->assertSame([$k1, $k2, $k3, $k4], $details->json('data.samples.*.id'));
        $this->assertSame(['en-GB', 'en'], [$details->json('data.samples.0.locale'), $details->json('data.samples.0.language')]);

        // The preview says which language goes, and why.
        $this->assertSame(
            [['code' => 'en', 'label' => 'İngilizce', 'locale' => 'en-GB', 'fallback' => false], 'Hi Ayşe, your cart is waiting!'],
            [$this->preview($campaign, $k1)->json('data.language'), $this->preview($campaign, $k1)->json('data.rendered.sms.text')],
        );
        $this->assertSame(
            [['code' => 'tr', 'label' => 'Türkçe', 'locale' => 'de', 'fallback' => true], 'Zeynep, %30 indirim'],
            [$this->preview($campaign, $k3)->json('data.language'), $this->preview($campaign, $k3)->json('data.rendered.email.subject')],
        );
        $this->assertSame(['tr', '', true], [
            $this->preview($campaign, $k2)->json('data.language.code'),
            $this->preview($campaign, $k2)->json('data.language.locale'),
            $this->preview($campaign, $k2)->json('data.language.fallback'),
        ]);

        $this->approve($campaign)->assertOk();
        $this->workUntilDelivered();

        // Each message was written and sent in its person's language.
        $this->assertSame([
            [$k1, 'email', 'en'], [$k1, 'sms', 'en'], [$k2, 'sms', 'tr'], [$k3, 'email', 'tr'],
        ], Message::query()->orderBy('recipient_id')->orderBy('channel')->get()
            ->map(fn (Message $m): array => [$m->recipient_id, $m->channel->value, $m->language])->all());
        $this->assertSame([
            '+9990000000001' => [null, 'Hi Ayşe, your cart is waiting!'],
            'k1@example.com' => ['Ayşe, 30% off', "Hi Ayşe Yılmaz,\na discount in İstanbul."],
            '+9990000000002' => [null, 'Merhaba Mehmet, sepetin seni bekliyor!'],
            'k3@example.com' => ['Zeynep, %30 indirim', "Merhaba Zeynep Şahin,\nİstanbul için indirim."],
        ], $this->sent());
        $this->assertEqualsCanonicalizing(['en', 'en', 'tr', 'tr'], $this->getJson("/api/campaigns/{$campaign->id}/delivery")->json('data.messages.*.language'));
    }

    public function test_a_changed_language_changes_the_audience_until_approval_and_no_message_after_it(): void
    {
        $campaign = $this->campaign();
        $k1 = $this->id('K1');
        $reviewed = $this->version($campaign);

        // K1 now gets Turkish: another audience, and the change says so.
        $this->locale('K1', 'tr');
        $this->assertNotSame($reviewed, $this->version($campaign));
        $changes = $this->getJson("/api/campaigns/{$campaign->id}?audience_since={$reviewed}")->json('data.audience.changes.changed');
        $this->assertSame([1, $k1, ['language'], 'en', 'tr'], [
            $changes['total'], $changes['members'][0]['after']['id'], $changes['members'][0]['fields'],
            $changes['members'][0]['before']['language'], $changes['members'][0]['after']['language'],
        ]);
        $this->approve($campaign, $reviewed)->assertConflict()->assertJsonPath('code', 'audience_changed');

        // Another way of writing English: the same messages, so the same audience as reviewed.
        $this->locale('K1', 'EN');
        $this->assertSame($reviewed, $this->version($campaign));

        // Approved for later (§24); every message is written now, in the language the reviewed audience says.
        $this->approve($campaign, $reviewed, '2026-12-02T09:00:00+03:00')->assertOk();
        $written = Message::query()->orderBy('id')->get(['id', 'language', 'subject', 'body'])->toArray();

        // A locale changed after the approval changes nothing: not the preview, not the messages, not what is sent.
        $this->locale('K1', 'tr');
        $this->assertSame(['en', 'Hi Ayşe, your cart is waiting!'], [
            $this->preview($campaign, $k1)->json('data.language.code'),
            $this->preview($campaign, $k1)->json('data.rendered.sms.text'),
        ]);
        $this->assertSame(0, $this->work());
        $this->travelTo(CarbonImmutable::parse('2026-12-02 06:00:00', 'UTC'));
        $this->workUntilDelivered();

        $this->assertSame($written, Message::query()->orderBy('id')->get(['id', 'language', 'subject', 'body'])->toArray());
        $this->assertSame([null, 'Hi Ayşe, your cart is waiting!'], $this->sent()['+9990000000001']);
        $this->assertSame('Ayşe, 30% off', $this->sent()['k1@example.com'][0]);
    }

    public function test_each_language_is_checked_against_the_people_who_get_it(): void
    {
        DB::table('recipients')->where('external_ref', 'ref-K1')->update(['last_name' => ' ']);
        $campaign = $this->campaign();
        $url = "/api/campaigns/{$campaign->id}/revisions";

        // K1's blank last name is reported for the English email only: nobody else gets English.
        $details = $this->getJson("/api/campaigns/{$campaign->id}")->json('data');
        $this->assertSame([], $details['checks']['missing_values']);
        $this->assertSame([['channel' => 'email', 'field' => 'last_name', 'recipients' => 1]], $details['checks']['en']['missing_values']);

        // 154 characters and a name: 159 with "Ayşe", who gets English; 161 with "Mehmet", who gets Turkish. The
        // same text passes in English and is refused in Turkish.
        $long = str_repeat('a', 154).' {{first_name}}';
        $english = [...self::TEXTS, 'en' => [...self::TEXTS['en'], 'sms' => ['text' => $long]]];
        $this->postJson($url, ['base_revision' => 1, ...$english])->assertCreated()
            ->assertJsonPath('data.checks.en.lengths.sms', ['limit' => 160, 'longest' => 159, 'over' => 0, 'recipients' => 1]);
        $this->postJson($url, ['base_revision' => 2, ...$english, 'sms' => ['text' => $long]])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'invalid_draft')
            ->assertJsonPath('errors', ['sms.text' => ['değerler yerleşince en fazla 161 karakter oluyor (sınır 160); 1 / 1 alıcıda sınırı aşıyor.']]);

        // Both languages are always sent, and a blank English text is refused on its own field.
        $this->postJson($url, ['base_revision' => 2, 'sms' => self::TEXTS['sms'], 'email' => self::TEXTS['email']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['en' => 'İngilizce metinler (en) de gönderilmeli; her kampanya iki dilde yazılır.']);
        $blank = [...self::TEXTS, 'en' => [...self::TEXTS['en'], 'email' => ['subject' => '', 'body' => 'Body']]];
        $this->postJson($url, ['base_revision' => 2, ...$blank])
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['en.email.subject' => ['boş olamaz.']]);
        $this->assertSame(2, $campaign->refresh()->current_revision);
    }

    public function test_a_revision_saved_before_languages_existed_is_approved_only_once_its_english_texts_are_written(): void
    {
        $campaign = $this->campaign();
        DB::table('campaign_revisions')->where('campaign_id', $campaign->id)
            ->update(['en_sms_text' => null, 'en_email_subject' => null, 'en_email_body' => null]);

        $details = $this->getJson("/api/campaigns/{$campaign->id}")->json('data');
        $this->assertSame(['sms' => ['text' => ''], 'email' => ['subject' => '', 'body' => '']], $details['revision']['en']);
        $this->assertSame(['en.sms.text', 'en.email.subject', 'en.email.body'], array_column($details['checks']['problems'], 'field'));
        $this->assertSame(['invalid_draft'], $details['approval']['blockers']);
        $this->approve($campaign)->assertUnprocessable()->assertJsonPath('code', 'invalid_draft');

        $this->postJson("/api/campaigns/{$campaign->id}/revisions", ['base_revision' => 1, ...self::TEXTS])->assertCreated();
        $this->approve($campaign)->assertOk();
        $this->assertSame(['en', 'en', 'tr', 'tr'], Message::query()->orderBy('language')->pluck('language')->all());
    }

    public function test_an_ab_campaign_gives_each_person_their_variant_in_their_language(): void
    {
        $b = [
            'sms' => ['text' => 'B: {{first_name}}, %30 indirim sepetinde'],
            'email' => ['subject' => 'B: Sepetine özel %30', 'body' => 'B gövdesi, {{first_name}}.'],
            'en' => [
                'sms' => ['text' => 'B: {{first_name}}, 30% off in your cart'],
                'email' => ['subject' => 'B: 30% off for your cart', 'body' => 'B body, {{first_name}}.'],
            ],
        ];
        $campaign = app(CampaignReview::class)->create('A/B, iki dil', SegmentRule::fromArray(ExampleBrief::rule()), Texts::fromArray(self::TEXTS), Texts::fromArray($b));
        $k1 = $this->id('K1');

        // K1 (both channels) is dealt A, K3 (email only) B, K2 (SMS only) A; the preview shows K1 both variants in
        // English.
        $preview = $this->postJson("/api/campaigns/{$campaign->id}/preview", ['recipient_id' => $k1, ...self::TEXTS, 'b' => $b])->assertOk();
        $this->assertSame(['a', 'en', 'Hi Ayşe, your cart is waiting!', 'B: Ayşe, 30% off in your cart'], [
            $preview->json('data.recipient_variant'), $preview->json('data.language.code'),
            $preview->json('data.rendered.sms.text'), $preview->json('data.rendered_b.sms.text'),
        ]);

        $this->approve($campaign)->assertOk();
        $this->workUntilDelivered();

        $this->assertSame([
            '+9990000000001' => [null, 'Hi Ayşe, your cart is waiting!'],
            'k1@example.com' => ['Ayşe, 30% off', "Hi Ayşe Yılmaz,\na discount in İstanbul."],
            '+9990000000002' => [null, 'Merhaba Mehmet, sepetin seni bekliyor!'],
            'k3@example.com' => ['B: Sepetine özel %30', 'B gövdesi, Zeynep.'],
        ], $this->sent());
        $this->assertSame([['a', 'en'], ['a', 'tr'], ['b', 'tr']], Message::query()->distinct()->orderBy('variant')->orderBy('language')
            ->get(['variant', 'language'])->map(fn (Message $m): array => [$m->variant, $m->language])->all());
        // The report shows each variant's approved texts in both languages.
        $this->assertSame($b['en'], $this->getJson("/api/campaigns/{$campaign->id}/delivery")->json('data.variants.b.texts.en'));
    }

    private function campaign(): Campaign
    {
        return app(CampaignReview::class)->create('İki dil', SegmentRule::fromArray(ExampleBrief::rule()), Texts::fromArray(self::TEXTS));
    }

    private function locale(string $key, string $locale): void
    {
        DB::table('recipients')->where('external_ref', "ref-{$key}")->update(['locale' => $locale]);
    }

    private function id(string $key): int
    {
        return (int) DB::table('recipients')->where('external_ref', "ref-{$key}")->value('id');
    }

    private function version(Campaign $campaign): string
    {
        return (string) $this->getJson("/api/campaigns/{$campaign->id}")->json('data.audience.version');
    }

    /**
     * @return TestResponse<Response>
     */
    private function preview(Campaign $campaign, int $recipient): TestResponse
    {
        return $this->postJson("/api/campaigns/{$campaign->id}/preview", ['recipient_id' => $recipient, ...self::TEXTS])->assertOk();
    }

    /**
     * @return TestResponse<Response>
     */
    private function approve(Campaign $campaign, ?string $version = null, ?string $scheduledFor = null): TestResponse
    {
        return $this->postJson("/api/campaigns/{$campaign->id}/approval", [
            'revision' => $campaign->refresh()->current_revision,
            'audience_version' => $version ?? $this->version($campaign),
            'scheduled_for' => $scheduledFor,
        ]);
    }

    /**
     * What the provider accepted, by address: subject (email only) and text.
     *
     * @return array<string, array{string|null, string}>
     */
    private function sent(): array
    {
        $sent = [];
        foreach ($this->provider->accepted as $message) {
            $sent[$message['to']] = [$message['subject'], $message['body']];
        }

        return $sent;
    }
}
