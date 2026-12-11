<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Enums\RevisionSource;
use App\Generation\Draft;
use App\Models\Campaign;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ExampleBrief;
use Tests\Support\Texts;
use Tests\TestCase;

/**
 * Reading, editing, previewing and approving a saved campaign (DECISIONS.md §16), on the reference dataset: the
 * example rule matches K1–K4; SMS reaches K1 Ayşe Yılmaz and K2 Mehmet Demir, email reaches K1 and K3 Zeynep Şahin.
 */
class CampaignReviewTest extends TestCase
{
    use RefreshDatabase;

    private const array DRAFT = [
        'sms' => ['text' => 'Merhaba {{first_name}}! Sepetin seni bekliyor.'],
        'email' => ['subject' => '{{first_name}}, sepetin seni bekliyor', 'body' => "Merhaba {{first_name}},\n\n{{city}} için indirim."],
        'en' => [
            'sms' => ['text' => 'Hi {{first_name}}! Your cart is waiting.'],
            'email' => ['subject' => '{{first_name}}, your cart is waiting', 'body' => "Hi {{first_name}},\n\nA discount for {{city}}."],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        $this->seed(ReferenceAudienceSeeder::class);
    }

    public function test_a_campaign_is_shown_with_its_latest_revision_audience_checks_and_preview_people(): void
    {
        $campaign = $this->campaign();

        $data = $this->getJson("/api/campaigns/{$campaign->id}")->assertOk()->json('data');

        $this->assertSame(['draft', 1, 'generated'], [$data['status'], $data['revision']['number'], $data['revision']['source']]);
        $this->assertSame(self::DRAFT['sms'], $data['revision']['sms']);
        $this->assertSame(['matching' => 4, 'reachable' => 3, 'sms' => 2, 'email' => 2], array_slice($data['audience']['counts'], 0, 4));
        $this->assertSame(['allowed' => true, 'blockers' => []], $data['approval']);
        $this->assertSame([], $data['checks']['problems']);
        // Reachable people first, then the unreachable K4 Can Çelik.
        $this->assertSame(['Ayşe', 'Mehmet', 'Zeynep', 'Can'], array_column($data['samples'], 'first_name'));
    }

    public function test_the_latest_campaigns_are_listed_newest_first(): void
    {
        $first = $this->campaign();
        $second = $this->campaign();

        $this->getJson('/api/campaigns')->assertOk()->assertJsonPath('data.*.id', [$second->id, $first->id]);
        $this->getJson('/api/campaigns/999999')->assertNotFound();
    }

    public function test_an_edit_becomes_the_next_revision_and_earlier_revisions_stay_unchanged(): void
    {
        $campaign = $this->campaign();
        // "ş" written as "s" + combining cedilla is stored as one character (NFC), like the model's drafts.
        $edited = self::texts(sms: "Merhaba {{first_name}}, sepetin s\u{0327}imdi indirimde!");

        $this->save($campaign, 1, $edited)
            ->assertCreated()
            ->assertJsonPath('data.revision.number', 2)
            ->assertJsonPath('data.revision.source', 'edited')
            ->assertJsonPath('data.revision.sms.text', 'Merhaba {{first_name}}, sepetin şimdi indirimde!');

        $campaign->refresh();
        $this->assertSame(2, $campaign->current_revision);
        $this->assertSame(self::DRAFT['sms']['text'], $campaign->revision(1)->sms_text);
        $this->assertSame(RevisionSource::Generated, $campaign->revision(1)->source);
    }

    public function test_saving_unchanged_texts_creates_no_revision(): void
    {
        $campaign = $this->campaign();

        $this->save($campaign, 1, self::DRAFT)->assertOk()->assertJsonPath('data.revision.number', 1);
        $this->assertSame(1, $campaign->revisions()->count());
    }

    /**
     * @param  array<string, mixed>  $texts
     */
    #[DataProvider('invalidEdits')]
    public function test_an_invalid_edit_is_rejected_per_field_and_saves_nothing(array $texts, string $field, string $message): void
    {
        $campaign = $this->campaign();

        $response = $this->save($campaign, 1, $texts)->assertUnprocessable();

        // Error keys are field paths such as "sms.text", so they are read as keys, not as nested paths.
        $this->assertStringContainsString($message, implode(' ', $response->json('errors')[$field] ?? []));
        $this->assertSame(1, $campaign->revisions()->count());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidEdits(): iterable
    {
        // "Ayşe Yılmaz" makes 160 characters, "Mehmet Demir" 161 (ON-2).
        yield 'SMS over 160 for one recipient' => [
            self::texts(sms: '{{first_name}} {{last_name}} '.str_repeat('ş', 147).'👨‍👩‍👧'),
            'sms.text',
            'değerler yerleşince en fazla 161 karakter oluyor (sınır 160); 1 / 2 alıcıda sınırı aşıyor.',
        ];
        yield 'subject over 80' => [self::texts(subject: '{{city}} '.str_repeat('a', 72)), 'email.subject', 'en fazla 81 karakter'];
        yield 'unknown variable' => [self::texts(body: 'Kodun: {{discount_code}}'), 'email.body', 'desteklenmeyen değişken {{discount_code}}'];
        yield 'blank text' => [self::texts(subject: '   '), 'email.subject', 'boş olamaz.'];
        yield 'text of Unicode spaces' => [self::texts(subject: "\u{00A0}\u{2003}\u{2028}"), 'email.subject', 'boş olamaz.'];
        yield 'missing field' => [['sms' => self::DRAFT['sms'], 'email' => ['subject' => 'Konu'], 'en' => self::DRAFT['en']], 'email.body', 'eksik.'];
    }

    public function test_an_edit_on_an_older_revision_is_a_conflict_that_shows_the_latest_one(): void
    {
        $campaign = $this->campaign();
        $this->save($campaign, 1, self::texts(sms: 'Sekme A: {{first_name}}'))->assertCreated();

        $this->save($campaign, 1, self::texts(sms: 'Sekme B: {{first_name}}'))
            ->assertConflict()
            ->assertJsonPath('code', 'stale_revision')
            ->assertJsonPath('campaign.revision.number', 2)
            ->assertJsonPath('campaign.revision.sms.text', 'Sekme A: {{first_name}}');

        $this->assertSame(2, $campaign->revisions()->count());
    }

    public function test_the_latest_revision_can_be_approved_once(): void
    {
        $campaign = $this->campaign();
        $this->save($campaign, 1, self::texts(sms: 'Yeni metin {{first_name}}'))->assertCreated();

        $this->approve($campaign, 2)
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approved_revision', 2)
            ->assertJsonPath('data.approval.blockers', ['already_approved']);
        $approvedAt = $campaign->refresh()->approved_at;

        // A repeated request (double click, network retry) changes nothing and says so (ON-3).
        $this->travel(5)->seconds();
        $this->approve($campaign, 2)->assertConflict()->assertJsonPath('code', 'already_approved');
        $this->assertEquals($approvedAt, $campaign->refresh()->approved_at);
    }

    public function test_approving_a_revision_that_is_no_longer_the_latest_is_a_conflict(): void
    {
        $campaign = $this->campaign();
        $this->save($campaign, 1, self::texts(sms: 'Sekme A: {{first_name}}'))->assertCreated();

        // Tab B still shows revision 1 (ON-4).
        $this->approve($campaign, 1)
            ->assertConflict()
            ->assertJsonPath('code', 'stale_revision')
            ->assertJsonPath('campaign.revision.number', 2);

        $this->assertSame('draft', $campaign->refresh()->status->value);
    }

    public function test_an_approved_campaign_cannot_be_edited(): void
    {
        $campaign = $this->campaign();
        $this->approve($campaign, 1)->assertOk();

        $this->save($campaign, 1, self::texts(sms: 'Onaydan sonra {{first_name}}'))
            ->assertConflict()
            ->assertJsonPath('code', 'already_approved');
        $this->assertSame(1, $campaign->revisions()->count());
    }

    public function test_a_campaign_whose_audience_nobody_can_be_reached_in_cannot_be_approved(): void
    {
        // Nobody purchased in the last day: the rule matches no one (KT-6).
        $campaign = $this->campaign(['conditions' => [['type' => 'activity', 'event' => 'purchase', 'happened' => true, 'within_days' => 1]]]);

        $this->getJson("/api/campaigns/{$campaign->id}")
            ->assertJsonPath('data.audience.counts.matching', 0)
            ->assertJsonPath('data.approval', ['allowed' => false, 'blockers' => ['no_reachable_recipients']]);
        $this->approve($campaign, 1)->assertUnprocessable()->assertJsonPath('code', 'no_reachable_recipients');

        // Matching people who have all withdrawn consent count the same as no one.
        $withdrawn = $this->campaign();
        DB::table('recipients')->update(['sms_consent' => false, 'email_consent' => false]);
        $this->approve($withdrawn, 1)->assertUnprocessable()->assertJsonPath('code', 'no_reachable_recipients');

        $this->assertSame(0, Campaign::query()->where('status', 'approved')->count());
    }

    public function test_a_draft_that_no_longer_passes_the_checks_cannot_be_approved(): void
    {
        $campaign = $this->campaign(draft: self::texts(sms: '{{first_name}} {{last_name}} '.str_repeat('ş', 140)));
        $this->getJson("/api/campaigns/{$campaign->id}")->assertJsonPath('data.approval.allowed', true);

        // After saving, a recipient's data changed: K2's last name now pushes the SMS over 160.
        DB::table('recipients')->where('external_ref', 'ref-K2')->update(['last_name' => str_repeat('D', 20)]);

        $response = $this->approve($campaign, 1)->assertUnprocessable()->assertJsonPath('code', 'invalid_draft');
        $this->assertSame(
            ['değerler yerleşince en fazla 168 karakter oluyor (sınır 160); 1 / 2 alıcıda sınırı aşıyor.'],
            $response->json('errors')['sms.text'],
        );
        $this->assertSame('draft', $campaign->refresh()->status->value);
    }

    public function test_a_revision_whose_text_is_only_unicode_spaces_cannot_be_approved(): void
    {
        // Saved before such texts were taken as blank (a model answer of no-break spaces passed): the approval
        // checks the texts again and refuses it, as an edit with the same text is refused.
        $campaign = $this->campaign(draft: self::texts(sms: "\u{00A0}\u{2028}"));

        $details = $this->getJson("/api/campaigns/{$campaign->id}")->assertOk();
        $this->assertSame([false, ['invalid_draft']], [$details->json('data.approval.allowed'), $details->json('data.approval.blockers')]);
        $response = $this->approve($campaign, 1)->assertUnprocessable()->assertJsonPath('code', 'invalid_draft');
        $this->assertSame(['boş olamaz.'], $response->json('errors')['sms.text']);
        $this->assertSame('draft', $campaign->refresh()->status->value);
    }

    public function test_the_preview_fills_in_the_texts_on_screen_with_an_audience_members_values(): void
    {
        $campaign = $this->campaign();
        $mehmet = (int) DB::table('recipients')->where('external_ref', 'ref-K2')->value('id');
        $unsaved = self::texts(sms: 'Selam {{ first_name }} {{last_name}} 👋', subject: '{{city}} fırsatı');

        $data = $this->postJson("/api/campaigns/{$campaign->id}/preview", ['recipient_id' => $mehmet, ...$unsaved])
            ->assertOk()
            ->json('data');

        $this->assertSame(['Mehmet', true, false], [$data['recipient']['first_name'], $data['recipient']['sms_reachable'], $data['recipient']['email_reachable']]);
        $this->assertSame([
            'text' => 'Selam Mehmet Demir 👋', 'length' => 20, 'limit' => 160,
            'transport' => ['encoding' => 'UCS-2', 'units' => 21, 'segments' => 1],
        ], $data['rendered']['sms']);
        $this->assertSame('İstanbul fırsatı', $data['rendered']['email']['subject']);
        $this->assertSame(1, $campaign->revisions()->count(), 'a preview saves nothing');
    }

    public function test_the_preview_checks_the_texts_and_shows_a_blank_value_as_empty(): void
    {
        $campaign = $this->campaign();
        $ayse = (int) DB::table('recipients')->where('external_ref', 'ref-K1')->value('id');
        DB::table('recipients')->where('id', $ayse)->update(['first_name' => '']);

        $data = $this->postJson("/api/campaigns/{$campaign->id}/preview", ['recipient_id' => $ayse, ...self::texts(body: '{{coupon}}')])
            ->assertOk()
            ->json('data');

        $this->assertSame('Merhaba ! Sepetin seni bekliyor.', $data['rendered']['sms']['text']);
        $this->assertSame([['field' => 'email.body', 'message' => 'desteklenmeyen değişken {{coupon}}. Kullanılabilenler: {{first_name}}, {{last_name}}, {{city}}.']], $data['checks']['problems']);
        $this->assertContains(['channel' => 'sms', 'field' => 'first_name', 'recipients' => 1], $data['checks']['missing_values']);
    }

    public function test_the_preview_refuses_someone_outside_the_audience(): void
    {
        $campaign = $this->campaign();
        $elif = (int) DB::table('recipients')->where('external_ref', 'ref-K5')->value('id'); // Ankara

        $this->postJson("/api/campaigns/{$campaign->id}/preview", ['recipient_id' => $elif, ...self::DRAFT])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['recipient_id' => 'Bu alıcı kampanyanın kitlesinde değil.']);
    }

    public function test_requests_without_the_revision_they_refer_to_are_rejected(): void
    {
        $campaign = $this->campaign();

        $this->postJson("/api/campaigns/{$campaign->id}/approval", [])->assertUnprocessable()->assertJsonValidationErrors(['revision', 'audience_version']);
        $this->postJson("/api/campaigns/{$campaign->id}/revisions", self::DRAFT)->assertUnprocessable()->assertJsonValidationErrors('base_revision');
    }

    /**
     * @param  array{conditions: list<array<string, mixed>>}|null  $rule
     * @param  array{sms: array{text: string}, email: array{subject: string, body: string}, en: array{sms: array{text: string}, email: array{subject: string, body: string}}}|null  $draft
     */
    private function campaign(?array $rule = null, ?array $draft = null): Campaign
    {
        return app(CampaignReview::class)->create(
            'Örnek brief',
            SegmentRule::fromArray($rule ?? ExampleBrief::rule()),
            Texts::fromArray($draft ?? self::DRAFT),
        );
    }

    /**
     * The fixture's texts with some Turkish ones replaced; the English ones stay.
     *
     * @return array{sms: array{text: string}, email: array{subject: string, body: string}, en: array{sms: array{text: string}, email: array{subject: string, body: string}}}
     */
    private static function texts(?string $sms = null, ?string $subject = null, ?string $body = null): array
    {
        return [
            'sms' => ['text' => $sms ?? self::DRAFT['sms']['text']],
            'email' => ['subject' => $subject ?? self::DRAFT['email']['subject'], 'body' => $body ?? self::DRAFT['email']['body']],
            'en' => self::DRAFT['en'],
        ];
    }

    /**
     * @param  array<string, mixed>  $texts
     * @return TestResponse<Response>
     */
    private function save(Campaign $campaign, int $base, array $texts): TestResponse
    {
        return $this->postJson("/api/campaigns/{$campaign->id}/revisions", ['base_revision' => $base, ...$texts]);
    }

    /**
     * Approves for the audience as the screen shows it right now (audience changes: CampaignAudienceTest).
     *
     * @return TestResponse<Response>
     */
    private function approve(Campaign $campaign, int $revision): TestResponse
    {
        $version = $this->getJson("/api/campaigns/{$campaign->id}")->json('data.audience.version');

        return $this->postJson("/api/campaigns/{$campaign->id}/approval", ['revision' => $revision, 'audience_version' => $version]);
    }
}
