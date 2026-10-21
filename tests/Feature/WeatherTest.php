<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Farm;
use App\Models\User;
use App\Services\Weather\FarmAdvice;
use App\Services\Weather\NullWeatherProvider;
use App\Services\Weather\OpenWeatherProvider;
use App\Services\Weather\WeatherDay;
use App\Services\Weather\WeatherProvider;
use App\Services\Weather\WeatherReport;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The forecast for the member's own land: their first farm, else the account's
 * coordinates, else nothing. Always 200, because a home page must not fail over
 * decoration.
 */
class WeatherTest extends TestCase
{
    use RefreshDatabase;

    protected User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Cache::flush();
        // An unfaked URL would otherwise go to the real API, on the real key.
        Http::preventStrayRequests();

        config()->set('weather.driver', 'openweather');
        config()->set('weather.openweather.api_key', 'test-key');
        $this->app->bind(WeatherProvider::class, fn () => new OpenWeatherProvider(
            apiKey: 'test-key',
            baseUrl: 'https://api.openweathermap.org/data/2.5',
            timeout: 5,
        ));

        $this->member = User::factory()->create(['home_lat' => null, 'home_lng' => null]);
        $this->member->assignRole(UserRole::Member->value);
    }

    /** A calm day unless a test asks for something else. */
    private function fakeWeather(array $now = [], array $days = []): void
    {
        $current = array_replace_recursive([
            'main' => ['temp' => 18.2, 'feels_like' => 17.4, 'humidity' => 55],
            'wind' => ['speed' => 2.0], // 7.2 km/h
            'weather' => [['id' => 800]],
            'name' => 'Gəncə',
        ], $now);

        $slots = $days ?: [
            ['dt_txt' => '2026-09-14 12:00:00', 'main' => ['temp' => 20], 'wind' => ['speed' => 2.0], 'pop' => 0.1, 'weather' => [['id' => 800]]],
            ['dt_txt' => '2026-09-15 12:00:00', 'main' => ['temp' => 21], 'wind' => ['speed' => 2.0], 'pop' => 0.1, 'weather' => [['id' => 800]]],
        ];

        Http::fake([
            '*/geo/1.0/reverse*' => Http::response([['name' => 'Gəncə', 'local_names' => ['az' => 'Gəncə']]], 200),
            '*/weather*' => Http::response($current, 200),
            '*/forecast*' => Http::response(['list' => $slots], 200),
        ]);
    }

    public function test_the_forecast_is_for_the_members_farm(): void
    {
        $this->fakeWeather();
        Farm::factory()->for($this->member, 'owner')->create([
            'name' => 'Gəncə təsərrüfatı', 'latitude' => 40.6828, 'longitude' => 46.3606,
        ]);
        Sanctum::actingAs($this->member);

        $this->getJson('/api/weather', ['X-Locale' => 'az'])
            ->assertOk()
            ->assertJsonPath('data.source', 'farm')
            // The member named the farm, so they recognise it faster than the
            // provider's nearest settlement.
            ->assertJsonPath('data.place', 'Gəncə təsərrüfatı')
            // The home chip's short label is the settlement, not the farm.
            ->assertJsonPath('data.town', 'Gəncə')
            ->assertJsonPath('data.temperature_c', 18);
    }

    public function test_the_oldest_farm_wins_and_a_newer_one_does_not_move_it(): void
    {
        $this->fakeWeather();
        $first = Farm::factory()->for($this->member, 'owner')
            ->create(['name' => 'Birinci', 'created_at' => now()->subYear()]);
        Farm::factory()->for($this->member, 'owner')
            ->create(['name' => 'İkinci', 'created_at' => now()]);
        Sanctum::actingAs($this->member);

        $this->getJson('/api/weather')->assertOk()->assertJsonPath('data.place', $first->name);
    }

    public function test_it_falls_back_to_the_account_location_without_a_farm(): void
    {
        $this->fakeWeather();
        $this->member->update(['home_lat' => 40.4093, 'home_lng' => 49.8671]);
        Sanctum::actingAs($this->member);

        $this->getJson('/api/weather', ['X-Locale' => 'az'])
            ->assertOk()
            ->assertJsonPath('data.source', 'home')
            // No farm to name it after, so the nearest place on our own list
            // stands in (the home is in Baku), not the provider's name.
            ->assertJsonPath('data.place', 'Bakı');
    }

    /** OpenWeather names Lankaran "Lankaran District"; the chip reads our own name. */
    public function test_the_town_is_our_own_azerbaijani_name(): void
    {
        $this->fakeWeather();
        $this->member->update(['home_lat' => 38.754, 'home_lng' => 48.851]);
        Sanctum::actingAs($this->member);

        $this->getJson('/api/weather', ['X-Locale' => 'az'])->assertOk()->assertJsonPath('data.town', 'Lənkəran');
        $this->getJson('/api/weather', ['X-Locale' => 'ru'])->assertOk()->assertJsonPath('data.town', 'Ленкорань');
    }

    public function test_no_farm_and_no_location_is_null_rather_than_an_error(): void
    {
        $this->fakeWeather();
        Sanctum::actingAs($this->member);

        $this->getJson('/api/weather')->assertOk()->assertJsonPath('data', null);
        Http::assertNothingSent();
    }

    public function test_the_device_stands_in_when_the_account_knows_of_no_land(): void
    {
        $this->fakeWeather();
        Sanctum::actingAs($this->member);

        $this->getJson('/api/weather?lat=40.4093&lng=49.8671')
            ->assertOk()
            ->assertJsonPath('data.source', 'device')
            ->assertJsonPath('data.temperature_c', 18);
    }

    public function test_the_farm_still_wins_over_the_device(): void
    {
        $this->fakeWeather();
        Farm::factory()->for($this->member, 'owner')
            ->create(['name' => 'Tarla', 'latitude' => 40.6828, 'longitude' => 46.3606]);
        Sanctum::actingAs($this->member);

        // Standing in town does not move the forecast off the field.
        $this->getJson('/api/weather?lat=40.4093&lng=49.8671')
            ->assertOk()
            ->assertJsonPath('data.source', 'farm')
            ->assertJsonPath('data.place', 'Tarla');
    }

    public function test_nonsense_coordinates_are_refused(): void
    {
        Sanctum::actingAs($this->member);

        $this->getJson('/api/weather?lat=999&lng=0')->assertStatus(422);
        // One without the other says nothing about where anybody is.
        $this->getJson('/api/weather?lat=40.4')->assertStatus(422);
    }

    public function test_a_district_shares_one_upstream_call(): void
    {
        $this->fakeWeather();
        // Roughly 400m apart: the same weather, and the same cache key.
        Farm::factory()->for($this->member, 'owner')->create(['latitude' => 40.6828, 'longitude' => 46.3606]);
        $neighbour = User::factory()->create();
        $neighbour->assignRole(UserRole::Member->value);
        Farm::factory()->for($neighbour, 'owner')->create(['latitude' => 40.6831, 'longitude' => 46.3609]);

        Sanctum::actingAs($this->member);
        $this->getJson('/api/weather')->assertOk();
        Sanctum::actingAs($neighbour);
        $this->getJson('/api/weather')->assertOk();

        // Two members, two farms in the same district: one round of calls
        // (conditions, forecast, and the settlement's name) serves both.
        Http::assertSentCount(3);

    }

    public function test_a_provider_failure_shows_no_card_rather_than_a_500(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        Farm::factory()->for($this->member, 'owner')->create();
        Sanctum::actingAs($this->member);

        $this->getJson('/api/weather')->assertOk()->assertJsonPath('data', null);
    }

    public function test_a_failure_is_not_cached(): void
    {
        // One stub that recovers partway: Http::fake merges, so a later call
        // cannot replace an earlier catch-all.
        $down = true;
        Http::fake(function ($request) use (&$down) {
            if ($down) {
                return Http::response('', 500);
            }

            return str_contains($request->url(), '/forecast')
                ? Http::response(['list' => [
                    ['dt_txt' => '2026-09-14 12:00:00', 'main' => ['temp' => 20], 'wind' => ['speed' => 2.0], 'pop' => 0.1, 'weather' => [['id' => 800]]],
                ]], 200)
                : Http::response([
                    'main' => ['temp' => 18.2, 'feels_like' => 17.4, 'humidity' => 55],
                    'wind' => ['speed' => 2.0],
                    'weather' => [['id' => 800]],
                    'name' => 'Gəncə',
                ], 200);
        });

        Farm::factory()->for($this->member, 'owner')->create(['latitude' => 40.68, 'longitude' => 46.36]);
        Sanctum::actingAs($this->member);
        $this->getJson('/api/weather')->assertOk()->assertJsonPath('data', null);

        // The next view tries again instead of inheriting half an hour of nothing.
        $down = false;
        $this->getJson('/api/weather')->assertOk()->assertJsonPath('data.temperature_c', 18);
    }

    public function test_without_a_key_there_is_simply_no_weather(): void
    {
        config()->set('weather.openweather.api_key', '');
        $this->app->bind(WeatherProvider::class, fn () => new NullWeatherProvider);
        Farm::factory()->for($this->member, 'owner')->create();
        Sanctum::actingAs($this->member);

        $this->getJson('/api/weather')->assertOk()->assertJsonPath('data', null);
    }

    public function test_it_needs_an_account(): void
    {
        $this->getJson('/api/weather')->assertUnauthorized();
    }

    /** Build a report whose numbers trip whichever rule a test is after. */
    private function report(float $wind, float $min, float $max, int $rainTomorrow): WeatherReport
    {
        return new WeatherReport(
            temperatureC: 18, feelsLikeC: 18, windKmh: $wind, humidity: 50,
            condition: 'clear', place: 'Gəncə',
            days: [
                new WeatherDay('2026-09-14', $min, $max, $wind, 10, 'clear'),
                new WeatherDay('2026-09-15', 10, 20, $wind, $rainTomorrow, 'rain'),
            ],
        );
    }

    public static function adviceCases(): array
    {
        //          wind, tonight min, today max, rain tomorrow => expected
        return [
            'calm' => [5.0, 12.0, 24.0, 10, 'calm'],
            'frost' => [5.0, 1.0, 24.0, 10, 'frost'],
            'rain' => [5.0, 12.0, 24.0, 80, 'rain'],
            'wind' => [22.0, 12.0, 24.0, 10, 'wind'],
            'heat' => [5.0, 12.0, 38.0, 10, 'heat'],
        ];
    }

    #[DataProvider('adviceCases')]
    public function test_each_rule_fires_at_its_threshold(float $wind, float $min, float $max, int $rain, string $expected): void
    {
        $advice = app(FarmAdvice::class)->for($this->report($wind, $min, $max, $rain));

        $this->assertSame($expected, $advice['key']);
        $this->assertNotSame('', $advice['message']);
    }

    public function test_frost_outranks_everything_else(): void
    {
        // A night that could cost the crop, on a day that is also windy, hot and
        // about to rain. Only one of those cannot be undone in the morning.
        $advice = app(FarmAdvice::class)->for($this->report(30.0, -1.0, 40.0, 95));

        $this->assertSame('frost', $advice['key']);
    }

    public function test_rain_outranks_wind(): void
    {
        $advice = app(FarmAdvice::class)->for($this->report(30.0, 12.0, 24.0, 95));

        $this->assertSame('rain', $advice['key']);
    }

    public function test_the_advice_reaches_the_endpoint_and_is_localized(): void
    {
        $this->fakeWeather(
            now: ['wind' => ['speed' => 8.0]], // 28.8 km/h
            days: [
                ['dt_txt' => '2026-09-14 12:00:00', 'main' => ['temp' => 20], 'wind' => ['speed' => 8.0], 'pop' => 0.1, 'weather' => [['id' => 800]]],
            ],
        );
        Farm::factory()->for($this->member, 'owner')->create();
        Sanctum::actingAs($this->member);

        $this->getJson('/api/weather', ['X-Locale' => 'az'])
            ->assertOk()
            ->assertJsonPath('data.advice.key', 'wind')
            ->assertJsonPath('data.advice.message', 'Külək 29 km/s. Çiləmə üçün əlverişsizdir.');
    }

    public function test_the_place_is_named_in_the_readers_language(): void
    {
        // No fakeWeather() here: Http::fake merges, so its geocode stub would
        // win over this one.
        Http::fake([
            '*/geo/1.0/reverse*' => Http::response([[
                'name' => 'Baku City',
                'local_names' => ['az' => 'Bakı', 'ru' => 'Баку', 'en' => 'Baku City'],
            ]], 200),
            '*/weather*' => Http::response([
                'main' => ['temp' => 18.2, 'feels_like' => 17.4, 'humidity' => 55],
                'wind' => ['speed' => 2.0], 'weather' => [['id' => 800]], 'name' => 'Baku City',
            ], 200),
            '*/forecast*' => Http::response(['list' => [
                ['dt_txt' => '2026-09-14 12:00:00', 'main' => ['temp' => 20], 'wind' => ['speed' => 2.0], 'pop' => 0.1, 'weather' => [['id' => 800]]],
            ]], 200),
        ]);
        $this->member->update(['home_lat' => 40.3777, 'home_lng' => 49.892]);
        Sanctum::actingAs($this->member);

        // The provider only ever says "Baku City"; an Azerbaijani page must not.
        $this->getJson('/api/weather', ['X-Locale' => 'az'])->assertOk()->assertJsonPath('data.place', 'Bakı');
        $this->getJson('/api/weather', ['X-Locale' => 'ru'])->assertOk()->assertJsonPath('data.place', 'Баку');
    }

    public function test_a_farms_own_name_still_wins_over_any_settlement(): void
    {
        $this->fakeWeather();
        Farm::factory()->for($this->member, 'owner')->create(['name' => 'Qax bağı']);
        Sanctum::actingAs($this->member);

        $this->getJson('/api/weather', ['X-Locale' => 'az'])->assertOk()->assertJsonPath('data.place', 'Qax bağı');
    }
}
