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
 * Mock recipients with consents and shopping history, relative to the demo reference date: 3,000 Turkish speakers,
 * and since languages exist (DECISIONS.md §26) 300 English speakers and 30 people whose locale is blank or not a
 * supported language (they get Turkish).
 *
 * Insert-only: a recipient that already exists (matched by `external_ref`) is never changed, so consents or events
 * edited after seeding stay as they are. Every recipient comes from its own fixed random seed, so a missing one is
 * added back with exactly the data it had; the groups added later do not change the first 3,000. Mock addresses
 * only: phones start with +999, emails use example.com.
 */
final class DemoRecipientSeeder extends Seeder
{
    /**
     * Each group: its `external_ref` prefix and size, the first number of its phones, the tag in its email
     * addresses, and the locales its people have in turn, each with the Faker locale their names come from.
     *
     * @var array<string, array{prefix: string, count: int, phone: int, tag: string, seed: int, locales: array<string, string>}>
     */
    public const array GROUPS = [
        'tr' => ['prefix' => 'seed-', 'count' => 3000, 'phone' => 5_550_000_000, 'tag' => '', 'seed' => 0, 'locales' => ['tr' => 'tr_TR']],
        // The locale written the ways profiles write it: all of these are English.
        'en' => ['prefix' => 'seed-en-', 'count' => 300, 'phone' => 5_560_000_000, 'tag' => 'en', 'seed' => 100_000,
            'locales' => ['en' => 'en_US', 'en-GB' => 'en_GB', 'en-US' => 'en_US', 'EN' => 'en_US']],
        'other' => ['prefix' => 'seed-xx-', 'count' => 30, 'phone' => 5_570_000_000, 'tag' => 'xx', 'seed' => 200_000,
            'locales' => ['' => 'tr_TR', 'de' => 'de_DE', 'fr-FR' => 'fr_FR', 'es' => 'es_ES']],
    ];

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

        $added = DB::transaction(function () use ($reference): array {
            DB::select('select pg_advisory_xact_lock(?)', [self::LOCK_KEY]);

            $existing = DB::table('recipients')->where('external_ref', 'like', 'seed-%')->pluck('external_ref')->flip();
            /** @var array<string, Generator> $fakers */
            $fakers = [];
            $now = CarbonImmutable::now();
            $added = array_fill_keys(array_keys(self::GROUPS), 0);

            foreach (self::GROUPS as $key => $group) {
                $locales = array_map(fn (int|string $locale, string $faker): array => [(string) $locale, $faker], array_keys($group['locales']), $group['locales']);

                foreach (array_chunk(range(1, $group['count']), 500) as $numbers) {
                    $recipients = [];
                    $events = [];

                    foreach ($numbers as $number) {
                        $ref = sprintf('%s%05d', $group['prefix'], $number);
                        if ($existing->has($ref)) {
                            continue;
                        }

                        [$locale, $fakerLocale] = $locales[$number % count($locales)];
                        $faker = $fakers[$fakerLocale] ??= FakerFactory::create($fakerLocale);
                        $faker->seed(self::FAKER_SEED + $group['seed'] + $number);
                        $recipients[] = $this->recipient($faker, $group, $number, $ref, $locale) + ['created_at' => $now, 'updated_at' => $now];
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

                    $added[$key] += count($recipients);
                }
            }

            return $added;
        });

        foreach (self::GROUPS as $key => $group) {
            $this->command?->info(sprintf(
                'Demo recipients (%s): %d added, %d already present (reference date %s).',
                $key,
                $added[$key],
                $group['count'] - $added[$key],
                $reference->toDateString(),
            ));
        }
    }

    /**
     * @param  array{prefix: string, count: int, phone: int, tag: string, seed: int, locales: array<string, string>}  $group
     * @return array<string, mixed>
     */
    private function recipient(Generator $faker, array $group, int $number, string $ref, string $locale): array
    {
        $firstName = $faker->firstName();
        $lastName = $faker->lastName();

        return [
            'external_ref' => $ref,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $faker->boolean(95)
                ? sprintf('%s.%s%05d@example.com', Str::slug("{$firstName} {$lastName}", '.'), $group['tag'], $number)
                : null,
            'phone' => $faker->boolean(95) ? sprintf('+999%010d', $group['phone'] + $number) : null,
            'city' => $this->city($faker),
            'locale' => $locale,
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
