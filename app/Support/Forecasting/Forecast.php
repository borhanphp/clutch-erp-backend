<?php

namespace App\Support\Forecasting;

/**
 * The outcome of forecasting one demand series: the winning model, its projected
 * daily demand, and how accurate it proved on days it had not seen.
 */
final readonly class Forecast
{
    public const INSUFFICIENT = 'insufficient_data';

    /**
     * @param  list<float>  $daily  Projected demand for each of the next days, starting tomorrow.
     * @param  array<string, float>  $parameters  Tuned smoothing parameters of the chosen model.
     * @param  array<string, float|null>  $candidates  Out-of-sample RMSE of every model that was tried, keyed by method.
     */
    public function __construct(
        public string $method,
        public array $daily,
        public float $errorDeviation,
        public ?float $meanAbsoluteError,
        public ?float $accuracy,
        public ?float $bias,
        public int $observations,
        public int $stockoutDays,
        public float $zeroDemandShare,
        public array $parameters = [],
        public array $candidates = [],
    ) {}

    /**
     * Too little history to fit and validate a model: carry the plain average forward
     * so the planner can still show something, but flag it as unreliable.
     */
    public static function insufficient(float $averageDemand, int $observations, int $stockoutDays, int $horizon): self
    {
        return new self(
            method: self::INSUFFICIENT,
            daily: array_fill(0, $horizon, max(0.0, $averageDemand)),
            errorDeviation: 0.0,
            meanAbsoluteError: null,
            accuracy: null,
            bias: null,
            observations: $observations,
            stockoutDays: $stockoutDays,
            zeroDemandShare: 0.0,
        );
    }

    public function isReliable(): bool
    {
        return $this->method !== self::INSUFFICIENT;
    }

    /**
     * Average projected demand per day over the first $days days.
     */
    public function dailyRate(int $days = 30): float
    {
        $window = array_slice($this->daily, 0, max(1, $days));

        return $window === [] ? 0.0 : array_sum($window) / count($window);
    }

    /**
     * Total projected demand over a (possibly fractional) number of days.
     */
    public function demandOver(float $days): float
    {
        $days = max(0.0, $days);
        $whole = (int) floor($days);
        $total = 0.0;
        $last = $this->daily === [] ? 0.0 : $this->daily[count($this->daily) - 1];

        for ($i = 0; $i < $whole; $i++) {
            $total += $this->daily[$i] ?? $last;
        }

        $fraction = $days - $whole;

        if ($fraction > 0) {
            $total += $fraction * ($this->daily[$whole] ?? $last);
        }

        return $total;
    }
}
