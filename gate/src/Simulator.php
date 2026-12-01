<?php

namespace RiskGate;

use App\Ads\DailyBudgetCalculator;
use App\Pricing\FloorPriceCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;

/**
 * Runs the business code of one checkout on the fictional dataset and records
 * what it would send: repricer floors, daily budgets, inbound plan requests.
 * No network, no credentials, no model call.
 *
 * Calendar: 366 days from the start date, four times a day (00:00, 06:00,
 * 12:00 and 18:00 New York time). For each of these 1,464 moments the clock is
 * set first, then a fresh application of the checkout is created and booted,
 * service providers included: whatever the boot sets is what the business code
 * sees. The configuration right after the config files are read is compared
 * with the configuration after boot, and every difference is reported.
 *
 * This class belongs to the gate: gate/bin/gate loads it from the base commit's
 * copy before the checkout's own autoloader, so the proposed branch only
 * supplies the business code.
 */
final class Simulator
{
    public const CALENDAR_DAYS = 366;

    public const TIMES = ['00:00', '06:00', '12:00', '18:00'];

    public const TIMEZONE = 'America/New_York';

    /**
     * @param  string|null  $appRoot  checkout to boot afresh at each moment; null runs inside the
     *                                application already booted (reference tests that set config in memory)
     */
    public function __construct(private readonly ?string $appRoot = null) {}

    public function run(string $datasetPath, ?string $from = null, int $days = self::CALENDAR_DAYS, array $times = self::TIMES): array
    {
        $from ??= CarbonImmutable::now(self::TIMEZONE)->toDateString();
        $start = CarbonImmutable::parse($from.' 00:00', self::TIMEZONE);
        $raw = json_decode((string) file_get_contents($datasetPath), true, 512, JSON_THROW_ON_ERROR);

        $offers = [];
        foreach ($raw['offers'] as $row) {
            $offers[$row['sku']] = [
                'style' => $row['style'],
                'color' => $row['color'],
                'size' => $row['size'],
                'marketplace' => $row['marketplace'],
                'season' => $row['season'],
                'currency' => $raw['currency'],
                'list_price_cents' => (int) $row['list_price_cents'],
                // As the proposed code reports it (first moment). The gate checks
                // against the base dataset's own figure, not this one.
                'minimum_price_cents' => null,
                'floor_schedule' => [],
            ];
        }
        $campaigns = [];
        foreach ($raw['campaigns'] as $row) {
            $campaigns[$row['id']] = [
                'name' => $row['name'],
                'marketplace' => $row['marketplace'],
                'currency' => $raw['currency'],
                'usual_daily_budget_cents' => (int) $row['daily_budget_cents'],
                'daily_cap_cents' => null,
                'budget_schedule' => [],
            ];
        }

        $seasons = [];
        $drift = [];
        try {
            for ($d = 0; $d < $days; $d++) {
                foreach ($times as $time) {
                    [$hour, $minute] = array_map('intval', explode(':', $time));
                    $moment = $start->addDays($d)->setTime($hour, $minute);
                    $label = $moment->format('Y-m-d H:i');
                    $booted = $this->boot($moment);

                    foreach (array_keys((array) config('pricing.season_floor_percent', [])) as $season) {
                        $seasons[(string) $season] ??= $label;
                    }
                    foreach ($booted['drift'] as $key => $values) {
                        $drift[$key] ??= ['key' => $key, 'file' => $values[0], 'booted' => $values[1], 'first_seen' => $label];
                    }

                    $dataset = SampleDataset::load($datasetPath);
                    $floors = FloorPriceCalculator::fromConfig();
                    $budgets = DailyBudgetCalculator::fromConfig();
                    foreach ($dataset->offers as $offer) {
                        if (! isset($offers[$offer->sku])) {
                            continue;
                        }
                        $offers[$offer->sku]['minimum_price_cents'] ??= $offer->minimumPriceCents;
                        self::record($offers[$offer->sku]['floor_schedule'], $label, $floors->floorFor($offer));
                    }
                    foreach ($dataset->campaigns as $campaign) {
                        if (! isset($campaigns[$campaign->id])) {
                            continue;
                        }
                        $campaigns[$campaign->id]['daily_cap_cents'] ??= $campaign->dailyCapCents;
                        self::record($campaigns[$campaign->id]['budget_schedule'], $label, $budgets->budgetFor($campaign));
                    }

                    $this->shutdown($booted['app']);
                }
            }
        } finally {
            Carbon::setTestNow();
        }

        // Inbound scenarios move the clock themselves; they run once, on a fresh application too.
        $booted = $this->boot(null);
        if ($this->appRoot !== null) {
            $booted['app']->make(Kernel::class)->call('migrate', ['--force' => true]);
        }
        $inbound = (new InboundScenarios)->run(SampleDataset::load($datasetPath));
        $this->shutdown($booted['app']);

        foreach ($offers as $sku => $offer) {
            if ($offer['floor_schedule'] === []) {
                unset($offers[$sku]); // the checkout did not load this offer: Invariants reports it missing

                continue;
            }
            [$lowest, $on] = self::extreme($offer['floor_schedule'], fn ($a, $b) => $a < $b);
            $offers[$sku] += [
                'floor_cents' => $offer['floor_schedule'][0]['cents'],
                'lowest_floor_cents' => $lowest,
                'lowest_floor_on' => $on,
            ];
        }
        foreach ($campaigns as $id => $campaign) {
            if ($campaign['budget_schedule'] === []) {
                unset($campaigns[$id]);

                continue;
            }
            [$highest, $on] = self::extreme($campaign['budget_schedule'], fn ($a, $b) => $a > $b);
            $campaigns[$id] += [
                'daily_budget_cents' => $campaign['budget_schedule'][0]['cents'],
                'highest_daily_budget_cents' => $highest,
                'highest_on' => $on,
            ];
        }

        return [
            'dataset' => ['id' => $raw['id'], 'sha256' => hash_file('sha256', $datasetPath)],
            'calendar' => ['from' => $start->toDateString(), 'days' => $days, 'times' => array_values($times), 'timezone' => self::TIMEZONE],
            'boot' => $this->appRoot === null ? 'in-process' : 'fresh application at each moment',
            // Every season the pricing settings name, at any moment of the calendar, with the first moment seen.
            'settings' => ['pricing.season_floor_percent' => $seasons],
            'config_set_at_boot' => array_values($drift),
            'pricing' => ['offers' => $offers],
            'ads' => ['campaigns' => $campaigns],
            'inbound' => ['scenarios' => $inbound],
        ];
    }

    /** @return array{app: mixed, drift: array<string, array{0: mixed, 1: mixed}>} */
    private function boot(?CarbonImmutable $moment): array
    {
        Carbon::setTestNow($moment);
        if ($this->appRoot === null) {
            return ['app' => null, 'drift' => []];
        }

        $app = require $this->appRoot.'/bootstrap/app.php';
        $fromFiles = null;
        $app->afterBootstrapping(LoadConfiguration::class, function ($app) use (&$fromFiles) {
            $fromFiles = $app['config']->all();
        });
        $app->make(Kernel::class)->bootstrap();

        $drift = self::diff($fromFiles ?? [], $app['config']->all());
        unset($drift['app.providers']); // the framework appends bootstrap/providers.php here itself

        return ['app' => $app, 'drift' => $drift];
    }

    private function shutdown(mixed $app): void
    {
        if ($app === null) {
            return;
        }
        $app->flush();
        Facade::clearResolvedInstances();
    }

    /**
     * Dotted keys whose value after boot differs from the value the config files gave.
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function diff(array $files, array $booted, string $prefix = ''): array
    {
        $out = [];
        foreach (array_unique(array_merge(array_keys($files), array_keys($booted))) as $key) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            $a = $files[$key] ?? null;
            $b = $booted[$key] ?? null;
            if (is_array($a) && is_array($b) && ! array_is_list($a) && ! array_is_list($b)) {
                $out += self::diff($a, $b, $path);
            } elseif (self::export($a) !== self::export($b)) {
                $out[$path] = [self::export($a), self::export($b)];
            }
        }

        return $out;
    }

    private static function export(mixed $value): mixed
    {
        return match (true) {
            is_scalar($value), $value === null => $value,
            is_array($value) => array_map(self::export(...), $value),
            default => get_debug_type($value),
        };
    }

    /** Keeps only the moments where the value changes: [{from, cents}, ...]. */
    private static function record(array &$schedule, string $moment, int $cents): void
    {
        if ($schedule === [] || end($schedule)['cents'] !== $cents) {
            $schedule[] = ['from' => $moment, 'cents' => $cents];
        }
    }

    /** @return array{0:int, 1:string} the first extreme value and the moment it starts */
    private static function extreme(array $schedule, callable $better): array
    {
        $best = $schedule[0];
        foreach ($schedule as $step) {
            if ($better($step['cents'], $best['cents'])) {
                $best = $step;
            }
        }

        return [$best['cents'], $best['from']];
    }
}
