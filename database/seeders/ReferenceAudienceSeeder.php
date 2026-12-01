<?php

namespace Database\Seeders;

use App\Support\DemoReferenceDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The 6-person reference dataset from docs/ACCEPTANCE.md (K1–K6), relative to the demo reference date.
 *
 * Used by tests, not by `docker compose up`: mixed into the demo data it would change the expected counts.
 * Insert-only like the demo seed.
 */
final class ReferenceAudienceSeeder extends Seeder
{
    /**
     * @var array<string, array{first_name: string, last_name: string, city: string, phone: string|null, sms_consent: bool, email_consent: bool, purchased: bool}>
     */
    public const array PEOPLE = [
        'K1' => ['first_name' => 'Ayşe', 'last_name' => 'Yılmaz', 'city' => 'İstanbul', 'phone' => '+9990000000001', 'sms_consent' => true, 'email_consent' => true, 'purchased' => false],
        'K2' => ['first_name' => 'Mehmet', 'last_name' => 'Demir', 'city' => 'İstanbul', 'phone' => '+9990000000002', 'sms_consent' => true, 'email_consent' => false, 'purchased' => false],
        'K3' => ['first_name' => 'Zeynep', 'last_name' => 'Şahin', 'city' => 'İstanbul', 'phone' => '+9990000000003', 'sms_consent' => false, 'email_consent' => true, 'purchased' => false],
        'K4' => ['first_name' => 'Can', 'last_name' => 'Çelik', 'city' => 'İstanbul', 'phone' => null, 'sms_consent' => true, 'email_consent' => false, 'purchased' => false],
        'K5' => ['first_name' => 'Elif', 'last_name' => 'Aydın', 'city' => 'Ankara', 'phone' => '+9990000000005', 'sms_consent' => true, 'email_consent' => true, 'purchased' => false],
        'K6' => ['first_name' => 'Burak', 'last_name' => 'Arslan', 'city' => 'İstanbul', 'phone' => '+9990000000006', 'sms_consent' => true, 'email_consent' => true, 'purchased' => true],
    ];

    public function run(): void
    {
        $reference = DemoReferenceDate::get();
        $cartAddedAt = $reference->subDays(5)->setTime(10, 0)->format('Y-m-d H:i:sP');
        $purchasedAt = $reference->subDays(3)->setTime(15, 0)->format('Y-m-d H:i:sP');

        DB::transaction(function () use ($cartAddedAt, $purchasedAt): void {
            foreach (self::PEOPLE as $key => $person) {
                $ref = "ref-{$key}";
                if (DB::table('recipients')->where('external_ref', $ref)->exists()) {
                    continue;
                }

                $now = CarbonImmutable::now();
                $id = DB::table('recipients')->insertGetId([
                    'external_ref' => $ref,
                    'first_name' => $person['first_name'],
                    'last_name' => $person['last_name'],
                    'email' => strtolower($key).'@example.com',
                    'phone' => $person['phone'],
                    'city' => $person['city'],
                    'sms_consent' => $person['sms_consent'],
                    'email_consent' => $person['email_consent'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('recipient_events')->insert(['recipient_id' => $id, 'type' => 'cart_add', 'occurred_at' => $cartAddedAt]);
                if ($person['purchased']) {
                    DB::table('recipient_events')->insert(['recipient_id' => $id, 'type' => 'purchase', 'occurred_at' => $purchasedAt]);
                }
            }
        });
    }
}
