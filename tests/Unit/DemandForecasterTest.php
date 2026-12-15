<?php

namespace Tests\Unit;

use App\Support\Forecasting\DemandForecaster;
use App\Support\Forecasting\Forecast;
use PHPUnit\Framework\TestCase;

class DemandForecasterTest extends TestCase
{
    private DemandForecaster $forecaster;

    protected function setUp(): void
    {
        parent::setUp();
        $this->forecaster = new DemandForecaster;
    }

    public function test_steady_demand_is_forecast_exactly(): void
    {
        $forecast = $this->forecaster->forecast(array_fill(0, 60, 4.0));

        $this->assertTrue($forecast->isReliable());
        $this->assertEqualsWithDelta(4.0, $forecast->dailyRate(), 0.001);
        $this->assertEqualsWithDelta(28.0, $forecast->demandOver(7), 0.01);
        $this->assertEquals(100.0, $forecast->accuracy);
        $this->assertEqualsWithDelta(0.0, $forecast->errorDeviation, 0.001);
    }

    public function test_stocked_out_days_do_not_drag_the_forecast_down(): void
    {
        // Sold 5 a day, then ran out for the last 10 days: customers were turned away, not absent.
        $series = [...array_fill(0, 50, 5.0), ...array_fill(0, 10, null)];

        $forecast = $this->forecaster->forecast($series);

        $this->assertEqualsWithDelta(5.0, $forecast->dailyRate(), 0.05);
        $this->assertSame(10, $forecast->stockoutDays);
        $this->assertSame(50, $forecast->observations);
    }

    public function test_intermittent_parts_demand_gets_the_right_long_run_rate(): void
    {
        // A spare part: 3 units every fifth day, nothing in between (0.6 a day on average).
        $series = [];

        for ($day = 0; $day < 90; $day++) {
            $series[] = $day % 5 === 4 ? 3.0 : 0.0;
        }

        $forecast = $this->forecaster->forecast($series);

        $this->assertArrayHasKey('intermittent', $forecast->candidates);
        $this->assertEqualsWithDelta(0.6, $forecast->dailyRate(), 0.12);
        $this->assertEqualsWithDelta(18.0, $forecast->demandOver(30), 3.6);
    }

    public function test_weekday_pattern_is_learnt(): void
    {
        // Busy weekends (10) and quiet weekdays (2), eight weeks starting on a Sunday.
        $series = [];

        for ($day = 0; $day < 56; $day++) {
            $series[] = in_array($day % 7, [0, 6], true) ? 10.0 : 2.0;
        }

        $forecast = $this->forecaster->forecast($series, firstWeekday: 0);

        $this->assertSame('weekday_seasonal', $forecast->method);

        // The series ends on a Saturday, so tomorrow (index 0) is Sunday and index 2 a Tuesday.
        $this->assertGreaterThan(7.5, $forecast->daily[0]);
        $this->assertLessThan(3.5, $forecast->daily[2]);
        $this->assertEqualsWithDelta(4.29, $forecast->dailyRate(28), 0.3);
        $this->assertGreaterThan(90, $forecast->accuracy);
    }

    public function test_growing_demand_is_not_underestimated(): void
    {
        $series = [];

        for ($day = 0; $day < 60; $day++) {
            $series[] = 2 + $day * 0.2;
        }

        $forecast = $this->forecaster->forecast($series);

        // The last observed day was 13.8; a plain long-run average (7.9) would badly under-order.
        $this->assertGreaterThan(13.0, $forecast->daily[0]);
        $this->assertNotSame('long_run_average', $forecast->method);
    }

    public function test_random_noise_is_not_mistaken_for_a_pattern(): void
    {
        // Around 3 a day with nothing but noise: chasing it would over- and under-order in turn.
        mt_srand(7);
        $series = [];

        for ($day = 0; $day < 90; $day++) {
            $series[] = (float) mt_rand(0, 6);
        }

        $forecast = $this->forecaster->forecast($series);

        $this->assertSame('long_run_average', $forecast->method);
        $this->assertEqualsWithDelta(array_sum($series) / 90, $forecast->dailyRate(), 0.001);
    }

    public function test_short_history_is_flagged_as_unreliable(): void
    {
        $forecast = $this->forecaster->forecast([1.0, 2.0, 3.0, null, 2.0], horizon: 10);

        $this->assertSame(Forecast::INSUFFICIENT, $forecast->method);
        $this->assertFalse($forecast->isReliable());
        $this->assertEqualsWithDelta(2.0, $forecast->dailyRate(), 0.001);
        $this->assertCount(10, $forecast->daily);
    }

    public function test_service_level_maps_to_normal_quantiles(): void
    {
        $this->assertEqualsWithDelta(0.0, DemandForecaster::zScore(50), 0.0001);
        $this->assertEqualsWithDelta(1.2816, DemandForecaster::zScore(90), 0.001);
        $this->assertEqualsWithDelta(1.6449, DemandForecaster::zScore(95), 0.001);
        $this->assertEqualsWithDelta(2.3263, DemandForecaster::zScore(99), 0.001);
    }
}
