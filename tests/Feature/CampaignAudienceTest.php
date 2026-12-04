<?php

namespace Tests\Feature;

use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Generation\Draft;
use App\Models\Campaign;
use App\Models\CampaignAudience;
use App\Support\DemoReferenceDate;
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
 * An approval is bound to the audience the marketer reviewed: the same people, channels, addresses and message
 * values (DECISIONS.md §16). On the reference dataset the example rule matches K1–K4; SMS reaches K1 and K2, email
 * reaches K1 and K3, K4 is unreachable.
 */
class CampaignAudienceTest extends TestCase
{
    use RefreshDatabase;

    private Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        $this->seed(ReferenceAudienceSeeder::class);
        $this->campaign = app(CampaignReview::class)->create(
            'Örnek brief',
            SegmentRule::fromArray(ExampleBrief::rule()),
            Texts::same(Draft::normalized('Merhaba {{first_name}}', '{{city}} fırsatı', 'Merhaba {{first_name}} {{last_name}}')),
        );
    }

    public function test_the_approval_stores_the_reviewed_audience_person_by_person(): void
    {
        $reviewed = $this->reviewed();

        $data = $this->approve($reviewed)->assertOk()->json('data');

        $this->assertSame($reviewed, $data['approved_audience']['version']);
        $this->assertSame(['matching' => 4, 'reachable' => 3, 'sms' => 2, 'email' => 2], array_slice($data['approved_audience']['counts'], 0, 4));

        // Who, on which channel, at which address, with which values. An address a channel cannot use is not kept.
        $stored = $this->campaign->refresh()->approvedAudience;
        $this->assertNotNull($stored);
        $this->assertSame([
            ['Ayşe', 'Yılmaz', 'İstanbul', true, '+9990000000001', true, 'k1@example.com'],
            ['Mehmet', 'Demir', 'İstanbul', true, '+9990000000002', false, null],
            ['Zeynep', 'Şahin', 'İstanbul', false, null, true, 'k3@example.com'],
            ['Can', 'Çelik', 'İstanbul', false, null, false, null],
        ], array_map(fn (array $m): array => [
            $m['first_name'], $m['last_name'], $m['city'], $m['sms_reachable'], $m['phone'], $m['email_reachable'], $m['email'],
        ], $stored->members));

        // Later changes never touch the approved audience (KT-3): K1 withdraws SMS consent, K2 gives email consent.
        // The approved campaign keeps showing the stored audience, and no changes are offered for review: sending
        // checks consent again for every message instead (DECISIONS.md §17).
        DB::table('recipients')->where('external_ref', 'ref-K1')->update(['sms_consent' => false]);
        DB::table('recipients')->where('external_ref', 'ref-K2')->update(['email_consent' => true]);
        $after = $this->getJson($this->url().'?audience_since='.$reviewed)->assertOk()->json('data');
        $this->assertSame([$reviewed, $reviewed], [$after['audience']['version'], $after['approved_audience']['version']]);
        $this->assertNull($after['audience']['changes']);
        $this->assertSame($stored->members, CampaignAudience::query()->findOrFail($stored->id)->members);
    }

    public function test_the_same_count_with_different_people_is_refused_until_the_new_audience_is_reviewed(): void
    {
        $reviewed = $this->reviewed();

        // K1 buys and drops out; a new İstanbul shopper with the same channels takes her place. Every count stays.
        $this->purchase('ref-K1');
        $this->newShopper('ref-K7', 'Deniz');

        $rejected = $this->approve($reviewed)
            ->assertConflict()
            ->assertJsonPath('code', 'audience_changed')
            ->json('campaign');

        $changes = $rejected['audience']['changes'];
        $this->assertSame($changes['counts']['before'], $changes['counts']['after'], 'the counts alone show no change');
        $this->assertSame(['Deniz'], array_column($changes['added']['members'], 'first_name'));
        $this->assertSame(['Ayşe'], array_column($changes['removed']['members'], 'first_name'));
        $this->assertSame(0, $changes['changed']['total']);
        $this->assertSame([$reviewed, $rejected['audience']['version']], [$changes['since'], $changes['version']]);
        $this->assertSame('draft', $this->campaign->refresh()->status->value);
        $this->assertNull($this->campaign->approved_audience_id);

        // Having reviewed the new audience, the marketer can approve it, and that is the audience stored.
        $this->approve($rejected['audience']['version'])->assertOk()->assertJsonPath('data.status', 'approved');
        $approved = $this->campaign->refresh()->approvedAudience;
        $this->assertNotNull($approved);
        $this->assertSame(['Mehmet', 'Zeynep', 'Can', 'Deniz'], array_column($approved->members, 'first_name'));
    }

    /**
     * @param  array<string, mixed>  $update
     * @param  list<string>  $fields
     */
    #[DataProvider('changesThatMatter')]
    public function test_a_change_in_a_channel_an_address_or_a_message_value_is_refused(string $ref, array $update, array $fields): void
    {
        $reviewed = $this->reviewed();
        DB::table('recipients')->where('external_ref', $ref)->update($update);

        $changes = $this->approve($reviewed)
            ->assertConflict()
            ->assertJsonPath('code', 'audience_changed')
            ->json('campaign.audience.changes');

        $this->assertSame([0, 0, 1], [$changes['added']['total'], $changes['removed']['total'], $changes['changed']['total']]);
        $this->assertSame($fields, $changes['changed']['members'][0]['fields']);
        $this->assertSame('draft', $this->campaign->refresh()->status->value);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, list<string>}>
     */
    public static function changesThatMatter(): iterable
    {
        yield 'SMS consent withdrawn' => ['ref-K2', ['sms_consent' => false], ['sms_reachable', 'phone']];
        yield 'email consent given' => ['ref-K2', ['email_consent' => true], ['email_reachable', 'email']];
        yield 'phone number changed' => ['ref-K1', ['phone' => '+9990000000099'], ['phone']];
        yield 'phone number removed' => ['ref-K2', ['phone' => null], ['sms_reachable', 'phone']];
        yield 'email address changed' => ['ref-K3', ['email' => 'zeynep@example.com'], ['email']];
        yield 'first name changed' => ['ref-K2', ['first_name' => 'Memo'], ['first_name']];
        yield 'last name changed' => ['ref-K1', ['last_name' => 'Kaya'], ['last_name']];
        // K4 cannot be reached at all, but his values and channels are still part of what was reviewed.
        yield 'unreachable member gets a phone' => ['ref-K4', ['phone' => '+9990000000004'], ['sms_reachable', 'phone']];
    }

    public function test_changes_that_affect_no_message_keep_the_reviewed_audience(): void
    {
        $reviewed = $this->reviewed();

        DB::table('recipients')->where('external_ref', 'ref-K3')->update(['phone' => '+9990000000033']); // no SMS consent
        DB::table('recipients')->where('external_ref', 'ref-K2')->update(['email' => 'mehmet@example.com']); // no email consent
        DB::table('recipients')->where('external_ref', 'ref-K5')->update(['first_name' => 'Ela']); // outside the audience
        $this->event('ref-K1', 'cart_add'); // still matches the rule

        $this->assertSame($reviewed, $this->getJson($this->url())->json('data.audience.version'));
        $this->approve($reviewed)->assertOk();
    }

    public function test_the_screen_gets_what_changed_since_the_audience_it_reviewed(): void
    {
        $reviewed = $this->reviewed();
        DB::table('recipients')->where('external_ref', 'ref-K1')->update(['email_consent' => false]);

        $data = $this->getJson($this->url()."?audience_since={$reviewed}")->assertOk()->json('data');
        $current = $data['audience']['version'];
        $this->assertSame($reviewed, $data['audience']['changes']['since']);
        $this->assertSame(['Ayşe'], array_column(array_column($data['audience']['changes']['changed']['members'], 'after'), 'first_name'));
        $this->assertSame([2, 1], [$data['audience']['changes']['counts']['before']['email'], $data['audience']['counts']['email']]);

        // Nothing to show for the current version or for a version this campaign was never shown.
        $this->assertNull($this->getJson($this->url()."?audience_since={$current}")->json('data.audience.changes'));
        $this->assertNull($this->getJson($this->url().'?audience_since='.str_repeat('0', 64))->json('data.audience.changes'));

        // The preview says which audience it was computed with, so the screen notices a change while editing.
        $this->postJson($this->url('preview'), [
            'recipient_id' => null,
            'sms' => ['text' => 'Merhaba'],
            'email' => ['subject' => 'Konu', 'body' => 'Gövde'],
            'en' => ['sms' => ['text' => 'Hi'], 'email' => ['subject' => 'Subject', 'body' => 'Body']],
        ])->assertOk()->assertJsonPath('data.audience_version', $current);
    }

    public function test_an_approval_without_the_reviewed_audience_is_rejected(): void
    {
        $this->postJson($this->url('approval'), ['revision' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['audience_version' => 'İncelenen kitlenin sürümü (audience_version) eksik ya da geçersiz.']);
        $this->approve(str_repeat('0', 64))->assertConflict()->assertJsonPath('code', 'audience_changed');

        $this->assertSame('draft', $this->campaign->refresh()->status->value);
    }

    /** The audience version the review screen shows now. */
    private function reviewed(): string
    {
        return (string) $this->getJson($this->url())->assertOk()->json('data.audience.version');
    }

    /**
     * @return TestResponse<Response>
     */
    private function approve(string $audienceVersion): TestResponse
    {
        return $this->postJson($this->url('approval'), ['revision' => 1, 'audience_version' => $audienceVersion]);
    }

    private function url(?string $action = null): string
    {
        return "/api/campaigns/{$this->campaign->id}".($action === null ? '' : "/{$action}");
    }

    private function purchase(string $ref): void
    {
        $this->event($ref, 'purchase');
    }

    private function event(string $ref, string $type): void
    {
        DB::table('recipient_events')->insert([
            'recipient_id' => DB::table('recipients')->where('external_ref', $ref)->value('id'),
            'type' => $type,
            'occurred_at' => DemoReferenceDate::get()->subDay(),
        ]);
    }

    private function newShopper(string $ref, string $firstName): void
    {
        DB::table('recipients')->insert([
            'external_ref' => $ref,
            'first_name' => $firstName,
            'last_name' => 'Kurt',
            'email' => "{$ref}@example.com",
            'phone' => '+9990000000007',
            'city' => 'İstanbul',
            'sms_consent' => true,
            'email_consent' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->event($ref, 'cart_add');
    }
}
