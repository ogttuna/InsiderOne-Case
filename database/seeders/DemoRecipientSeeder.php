<?php

namespace Database\Seeders;

use App\Support\DemoReferenceDate;
use Carbon\CarbonImmutable;
use Faker\Factory as FakerFactory;
use Faker\Generator;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 3,000 mock recipients with consents and shopping history, relative to the demo reference date.
 *
 * Insert-only: a recipient that already exists (matched by `external_ref`) is never changed, so consents or events
 * edited after seeding stay as they are. Every recipient comes from its own fixed random seed, so a missing one is
 * added back with exactly the data it had. Mock addresses only: phones start with +999, emails use example.com.
 */
final class DemoRecipientSeeder extends Seeder
{
    public const int COUNT = 3000;

    private const int FAKER_SEED = 20_261_201;

    // Arbitrary key for pg_advisory_xact_lock, so two seed runs never interleave.
    private const int LOCK_KEY = 4_012_026;

    /** @var array<string, int> City => weight (percent). */
    private const array CITIES = [
        'İstanbul' => 35, 'Ankara' => 15, 'İzmir' => 12, 'Bursa' => 8, 'Antalya' => 8,
        'Kocaeli' => 6, 'Konya' => 6, 'Adana' => 5, 'Gaziantep' => 5,
    ];

    public function run(): void
    {
        $reference = DemoReferenceDate::get();

        $added = DB::transaction(function () use ($reference): int {
            DB::select('select pg_advisory_xact_lock(?)', [self::LOCK_KEY]);

            $existing = DB::table('recipients')->where('external_ref', 'like', 'seed-%')->pluck('external_ref')->flip();
            $faker = FakerFactory::create('tr_TR');
            $now = CarbonImmutable::now();
            $added = 0;

            foreach (array_chunk(range(1, self::COUNT), 500) as $numbers) {
                $recipients = [];
                $events = [];

                foreach ($numbers as $number) {
                    $ref = sprintf('seed-%05d', $number);
                    if ($existing->has($ref)) {
                        continue;
                    }

                    $faker->seed(self::FAKER_SEED + $number);
                    $recipients[] = $this->recipient($faker, $number, $ref) + ['created_at' => $now, 'updated_at' => $now];
                    $events[$ref] = $this->events($faker, $reference);
                }

                if ($recipients === []) {
                    continue;
                }

                DB::table('recipients')->insert($recipients);
                $ids = DB::table('recipients')->whereIn('external_ref', array_keys($events))->pluck('id', 'external_ref');

                $rows = [];
                foreach ($events as $ref => $list) {
                    foreach ($list as $event) {
                        $rows[] = ['recipient_id' => $ids[$ref]] + $event;
                    }
                }
                foreach (array_chunk($rows, 1000) as $chunk) {
                    DB::table('recipient_events')->insert($chunk);
                }

                $added += count($recipients);
            }

            return $added;
        });

        $this->command?->info(sprintf(
            'Demo recipients: %d added, %d already present (reference date %s).',
            $added,
            self::COUNT - $added,
            $reference->toDateString(),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function recipient(Generator $faker, int $number, string $ref): array
    {
        $firstName = $faker->firstName();
        $lastName = $faker->lastName();

        return [
            'external_ref' => $ref,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $faker->boolean(95)
                ? sprintf('%s.%05d@example.com', Str::slug("{$firstName} {$lastName}", '.'), $number)
                : null,
            'phone' => $faker->boolean(95) ? sprintf('+999%010d', 5_550_000_000 + $number) : null,
            'city' => $this->city($faker),
            'sms_consent' => $faker->boolean(70),
            'email_consent' => $faker->boolean(80),
        ];
    }

    /**
     * Cart additions and purchases spread over the 90 days before the reference date.
     *
     * @return list<array{type: string, occurred_at: string}>
     */
    private function events(Generator $faker, CarbonImmutable $reference): array
    {
        $events = [];

        foreach ([['cart_add', 55, 4], ['purchase', 40, 3]] as [$type, $chance, $max]) {
            if (! $faker->boolean($chance)) {
                continue;
            }

            for ($count = $faker->numberBetween(1, $max); $count > 0; $count--) {
                $occurredAt = $reference
                    ->subDays($faker->numberBetween(1, 90))
                    ->addSeconds($faker->numberBetween(0, 86_399));

                $events[] = ['type' => $type, 'occurred_at' => $occurredAt->format('Y-m-d H:i:sP')];
            }
        }

        return $events;
    }

    private function city(Generator $faker): string
    {
        $roll = $faker->numberBetween(1, 100);

        foreach (self::CITIES as $city => $weight) {
            $roll -= $weight;
            if ($roll <= 0) {
                return $city;
            }
        }

        return array_key_first(self::CITIES);
    }
}
