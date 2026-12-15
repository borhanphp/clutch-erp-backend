<?php

namespace App\Support\Forecasting;

/**
 * Forecasts daily demand for one product at one branch.
 *
 *  - long_run_average         mean of every trading day on record: the default
 *  - moving_average           mean of the last 28 or 56 trading days
 *  - exponential_smoothing    simple exponential smoothing (level only)
 *  - intermittent             Croston's method with the Syntetos–Boylan correction,
 *                             for slow, lumpy movers such as spare parts
 *  - damped_trend             Holt's linear method with a damped trend
 *  - weekday_seasonal         exponential smoothing on weekday-adjusted demand,
 *                             for items that sell most days
 *
 * Each model's smoothing parameters are tuned on the older part of the history, then every
 * model is scored on the most recent days it was not tuned on. The long-run average stays
 * unless another model's errors there are lower by more than chance would explain (a paired
 * test on daily squared errors at 95%). Backtests on noisy shop data showed that simply taking
 * the lowest error lets reactive models win by luck and over-order; with the test, a real
 * trend, weekday pattern or stock-out run is still picked up, and noise is not.
 *
 * Errors are squared, not absolute: absolute error is minimised by the median day, which for
 * a part that sells on one day in five is zero, so it would favour forecasting almost nothing
 * and leave the shop short. The winner's error spread then sizes safety stock, so an item
 * that is hard to predict carries more buffer.
 *
 * A series value of null marks a day the product was out of stock with no sales: true demand
 * that day is unknown (customers were turned away), so it is skipped rather than counted as
 * zero, which would drag the forecast down after every stock-out.
 */
class DemandForecaster
{
    public const MIN_OBSERVATIONS = 14;

    private const WARM_UP = 3;

    private const LEVEL_WARM_UP = 7;

    private const DAMPING = 0.9;

    /** A more complex model must have at least this much lower error to replace a simpler one. */
    /**
     * One-sided z a model must reach against the long-run average to replace it (95%).
     * Strict on purpose: several models are compared at once, so a looser bar lets one win by luck.
     */
    private const SIGNIFICANCE = 1.645;

    /** Fraction of zero-demand days from which the intermittent-demand model is also tried. */
    private const INTERMITTENT_THRESHOLD = 0.25;

    /**
     * @param  list<float|null>  $series  Daily demand, oldest first; null marks a stocked-out day.
     * @param  int  $firstWeekday  Weekday of $series[0], 0 (Sunday) to 6 (Saturday).
     */
    public function forecast(array $series, int $firstWeekday = 0, int $horizon = 60): Forecast
    {
        $series = array_values($series);
        $available = array_keys(array_filter($series, fn (?float $value): bool => $value !== null));
        $observations = count($available);
        $stockoutDays = count($series) - $observations;
        $observed = array_map(fn (int $t): float => $series[$t], $available);

        if ($observations < self::MIN_OBSERVATIONS) {
            $average = $observations > 0 ? array_sum($observed) / $observations : 0.0;

            return Forecast::insufficient($average, $observations, $stockoutDays, $horizon);
        }

        $evaluationSize = max(7, min(28, intdiv($observations, 2)));
        $evaluation = array_slice($available, -$evaluationSize);
        $fitting = array_slice($available, self::WARM_UP, $observations - $evaluationSize - self::WARM_UP);
        $evaluationStart = $evaluation[0];
        $zeroShare = count(array_filter($observed, fn (float $value): bool => $value <= 0)) / $observations;
        $nonZero = count(array_filter($observed, fn (float $value): bool => $value > 0));

        // The long-run average is the default. Every other model must prove itself against it.
        $families = [
            'long_run_average' => ['grid' => [['window' => PHP_INT_MAX]]],
            'moving_average' => ['grid' => [['window' => 28], ['window' => 56]]],
            'exponential_smoothing' => ['grid' => $this->grid(['alpha' => [0.02, 0.05, 0.1, 0.15]])],
        ];

        if ($zeroShare >= self::INTERMITTENT_THRESHOLD && $nonZero >= 2) {
            $families['intermittent'] = ['grid' => $this->grid(['alpha' => [0.05, 0.1, 0.15]])];
        }

        $families['damped_trend'] = ['grid' => $this->grid(['alpha' => [0.05, 0.1, 0.2], 'beta' => [0.01, 0.03, 0.05]])];

        // A weekday pattern needs four weeks of history and an item that sells most days; for
        // lumpy items the weekday averages are noise.
        if ($observations >= 28 && $zeroShare < self::INTERMITTENT_THRESHOLD) {
            $families['weekday_seasonal'] = ['grid' => $this->grid(['alpha' => [0.02, 0.05, 0.1, 0.15]])];
        }

        $best = null;
        $baselineErrors = [];
        $candidates = [];

        foreach ($families as $method => $family) {
            // Weekday factors used for scoring come only from data before the evaluation window.
            $scoringSeason = $method === 'weekday_seasonal'
                ? $this->weekdayIndex(array_slice($series, 0, $evaluationStart), $firstWeekday)
                : null;

            $tuned = null;

            foreach ($family['grid'] as $parameters) {
                $run = $this->run($method, $series, $parameters, $firstWeekday, $scoringSeason, $horizon);
                $error = $this->rootMeanSquaredError($series, $run['predictions'], $fitting);

                if ($tuned === null || $error < $tuned['error'] - 1e-9) {
                    $tuned = ['error' => $error, 'parameters' => $parameters, 'run' => $run];
                }
            }

            $errors = $this->errors($series, $tuned['run']['predictions'], $evaluation);
            $score = $this->rootMeanSquaredError($series, $tuned['run']['predictions'], $evaluation);
            $candidates[$method] = round($score, 4);
            $contender = ['method' => $method, 'score' => $score, 'parameters' => $tuned['parameters'], 'run' => $tuned['run']];

            if ($method === 'long_run_average') {
                $best = $contender;
                $baselineErrors = $errors;
            } elseif ($score < $best['score'] && $this->significantlyBetter($baselineErrors, $errors)) {
                $best = $contender;
            }
        }

        // Refit the winner on the full history (weekday factors from every day) for the projection.
        $finalSeason = $best['method'] === 'weekday_seasonal' ? $this->weekdayIndex($series, $firstWeekday) : null;
        $final = $this->run($best['method'], $series, $best['parameters'], $firstWeekday, $finalSeason, $horizon);

        $errors = [];

        foreach ($evaluation as $t) {
            $errors[] = $best['run']['predictions'][$t] - $series[$t];
        }

        $deviation = sqrt(array_sum(array_map(fn (float $e): float => $e * $e, $errors)) / count($errors));

        return new Forecast(
            method: $best['method'],
            daily: array_map(fn (float $value): float => round(max(0.0, $value), 4), $final['path']),
            errorDeviation: round($deviation, 4),
            meanAbsoluteError: round(array_sum(array_map(abs(...), $errors)) / count($errors), 4),
            accuracy: $this->weeklyAccuracy($errors, array_map(fn (int $t): float => $series[$t], $evaluation)),
            bias: round(array_sum($errors) / count($errors), 4),
            observations: $observations,
            stockoutDays: $stockoutDays,
            zeroDemandShare: round($zeroShare, 3),
            parameters: $best['parameters'],
            candidates: $candidates,
        );
    }

    /**
     * Standard normal quantile for a service level given in percent (Acklam's approximation).
     * 95 → 1.645: enough safety stock to avoid running out in 95% of replenishment cycles.
     */
    public static function zScore(float $serviceLevel): float
    {
        $p = min(0.9999, max(0.5, $serviceLevel / 100));

        $a = [-39.69683028665376, 220.9460984245205, -275.9285104469687, 138.3577518672690, -30.66479806614716, 2.506628277459239];
        $b = [-54.47609879822406, 161.5858368580409, -155.6989798598866, 66.80131188771972, -13.28068155288572];
        $c = [-0.007784894002430293, -0.3223964580411365, -2.400758277161838, -2.549732539343734, 4.374664141464968, 2.938163982698783];
        $d = [0.007784695709041462, 0.3224671290700398, 2.445134137142996, 3.754408661907416];

        if ($p > 0.97575) {
            $q = sqrt(-2 * log(1 - $p));

            return -((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
                / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1);
        }

        $q = $p - 0.5;
        $r = $q * $q;

        return ((((($a[0] * $r + $a[1]) * $r + $a[2]) * $r + $a[3]) * $r + $a[4]) * $r + $a[5]) * $q
            / ((((($b[0] * $r + $b[1]) * $r + $b[2]) * $r + $b[3]) * $r + $b[4]) * $r + 1);
    }

    /**
     * Run one model through the series. Every prediction at day t uses only days before t.
     *
     * @param  list<float|null>  $series
     * @param  array<string, float|int>  $parameters
     * @param  array<int, float>|null  $season
     * @return array{predictions: array<int, float>, path: list<float>}
     */
    private function run(string $method, array $series, array $parameters, int $firstWeekday, ?array $season, int $horizon): array
    {
        return match ($method) {
            'long_run_average', 'moving_average' => $this->movingAverage($series, (int) $parameters['window'], $horizon),
            'exponential_smoothing' => $this->exponentialSmoothing($series, (float) $parameters['alpha'], $horizon),
            'damped_trend' => $this->dampedTrend($series, (float) $parameters['alpha'], (float) $parameters['beta'], $horizon),
            'intermittent' => $this->croston($series, (float) $parameters['alpha'], $horizon),
            'weekday_seasonal' => $this->weekdaySeasonal($series, (float) $parameters['alpha'], $firstWeekday, $season ?? array_fill(0, 7, 1.0), $horizon),
        };
    }

    /**
     * @param  list<float|null>  $series
     * @return array{predictions: array<int, float>, path: list<float>}
     */
    private function movingAverage(array $series, int $window, int $horizon): array
    {
        $predictions = [];
        $recent = [];

        foreach ($series as $t => $value) {
            if ($recent !== []) {
                $predictions[$t] = array_sum($recent) / count($recent);
            }

            if ($value !== null) {
                $recent[] = $value;

                if (count($recent) > $window) {
                    array_shift($recent);
                }
            }
        }

        $level = $recent === [] ? 0.0 : array_sum($recent) / count($recent);

        return ['predictions' => $predictions, 'path' => array_fill(0, $horizon, $level)];
    }

    /**
     * @param  list<float|null>  $series
     * @return array{predictions: array<int, float>, path: list<float>}
     */
    private function exponentialSmoothing(array $series, float $alpha, int $horizon): array
    {
        $predictions = [];
        $level = null;
        $seen = 0;

        foreach ($series as $t => $value) {
            if ($level !== null) {
                $predictions[$t] = $level;
            }

            if ($value !== null) {
                $seen++;
                $level = $this->smoothLevel($level, $value, $alpha, $seen);
            }
        }

        return ['predictions' => $predictions, 'path' => array_fill(0, $horizon, $level ?? 0.0)];
    }

    /**
     * @param  list<float|null>  $series
     * @return array{predictions: array<int, float>, path: list<float>}
     */
    private function dampedTrend(array $series, float $alpha, float $beta, int $horizon): array
    {
        $predictions = [];
        $level = null;
        $trend = 0.0;
        $seen = 0;

        foreach ($series as $t => $value) {
            if ($level !== null) {
                $predictions[$t] = max(0.0, $level + self::DAMPING * $trend);
            }

            if ($value === null) {
                continue;
            }

            $seen++;

            if ($seen <= self::LEVEL_WARM_UP) {
                $level = $this->smoothLevel($level, $value, $alpha, $seen);

                continue;
            }

            $previous = $level;
            $level = $alpha * $value + (1 - $alpha) * ($level + self::DAMPING * $trend);
            $trend = $beta * ($level - $previous) + (1 - $beta) * self::DAMPING * $trend;
        }

        $path = [];
        $damping = 0.0;

        for ($h = 1; $h <= $horizon; $h++) {
            $damping += self::DAMPING ** $h;
            $path[] = max(0.0, ($level ?? 0.0) + $damping * $trend);
        }

        return ['predictions' => $predictions, 'path' => $path];
    }

    /**
     * Croston's method with the Syntetos–Boylan approximation: smooth the size of
     * non-zero demands and the interval between them separately.
     *
     * @param  list<float|null>  $series
     * @return array{predictions: array<int, float>, path: list<float>}
     */
    private function croston(array $series, float $alpha, int $horizon): array
    {
        $predictions = [];
        $size = null;
        $interval = null;
        $sinceLast = 0;
        $seen = 0;
        $total = 0.0;

        $rate = function () use (&$size, &$interval, &$seen, &$total, $alpha): ?float {
            if ($size !== null) {
                return (1 - $alpha / 2) * $size / $interval;
            }

            return $seen > 0 ? $total / $seen : null;
        };

        foreach ($series as $t => $value) {
            $current = $rate();

            if ($current !== null) {
                $predictions[$t] = $current;
            }

            if ($value === null) {
                continue;
            }

            $seen++;
            $total += $value;
            $sinceLast++;

            if ($value > 0) {
                if ($size === null) {
                    $size = $value;
                    $interval = (float) $sinceLast;
                } else {
                    $size = $alpha * $value + (1 - $alpha) * $size;
                    $interval = $alpha * $sinceLast + (1 - $alpha) * $interval;
                }

                $sinceLast = 0;
            }
        }

        return ['predictions' => $predictions, 'path' => array_fill(0, $horizon, $rate() ?? 0.0)];
    }

    /**
     * Exponential smoothing on demand divided by its weekday factor, re-multiplied for each day predicted.
     *
     * @param  list<float|null>  $series
     * @param  array<int, float>  $season
     * @return array{predictions: array<int, float>, path: list<float>}
     */
    private function weekdaySeasonal(array $series, float $alpha, int $firstWeekday, array $season, int $horizon): array
    {
        $predictions = [];
        $level = null;
        $seen = 0;

        foreach ($series as $t => $value) {
            $factor = $season[($firstWeekday + $t) % 7];

            if ($level !== null) {
                $predictions[$t] = $level * $factor;
            }

            if ($value !== null) {
                $seen++;
                $level = $this->smoothLevel($level, $value / $factor, $alpha, $seen);
            }
        }

        $length = count($series);
        $path = [];

        for ($h = 1; $h <= $horizon; $h++) {
            $path[] = ($level ?? 0.0) * $season[($firstWeekday + $length - 1 + $h) % 7];
        }

        return ['predictions' => $predictions, 'path' => $path];
    }

    /**
     * Multiplicative weekday factors: mean demand on that weekday over the overall mean.
     * Noisy factors are not damped here; a pattern that does not hold up simply loses the
     * out-of-sample comparison to the non-seasonal models.
     *
     * @param  list<float|null>  $series
     * @return array<int, float>
     */
    private function weekdayIndex(array $series, int $firstWeekday): array
    {
        $sums = array_fill(0, 7, 0.0);
        $counts = array_fill(0, 7, 0);

        foreach ($series as $t => $value) {
            if ($value !== null) {
                $weekday = ($firstWeekday + $t) % 7;
                $sums[$weekday] += $value;
                $counts[$weekday]++;
            }
        }

        $totalCount = array_sum($counts);
        $mean = $totalCount > 0 ? array_sum($sums) / $totalCount : 0.0;

        if ($mean <= 0) {
            return array_fill(0, 7, 1.0);
        }

        $index = [];

        for ($weekday = 0; $weekday < 7; $weekday++) {
            // Clamped, so one busy or dead weekday cannot blow the de-seasonalised level up.
            $index[$weekday] = $counts[$weekday] > 0 ? min(4.0, max(0.25, ($sums[$weekday] / $counts[$weekday]) / $mean)) : 1.0;
        }

        // Normalise so the factors average 1 and the weekly total is preserved.
        $average = array_sum($index) / 7;

        return array_map(fn (float $factor): float => $factor / $average, $index);
    }

    /**
     * Accuracy of weekly totals over the held-out days, in percent: 1 − Σ|forecast − actual| / Σ actual,
     * taken over consecutive 7-day blocks. Purchasing depends on how much sells over a week or a
     * lead time, not on which exact day a lumpy item sells, so daily misses that cancel out within
     * a week are not counted against the model.
     *
     * @param  list<float>  $errors  Daily forecast minus actual.
     * @param  list<float>  $actuals
     */
    private function weeklyAccuracy(array $errors, array $actuals): ?float
    {
        $actualTotal = array_sum($actuals);

        if ($actualTotal <= 0) {
            return null;
        }

        $missed = 0.0;

        foreach (array_chunk($errors, 7) as $week) {
            $missed += abs(array_sum($week));
        }

        return round(max(0.0, 1 - $missed / $actualTotal) * 100, 1);
    }

    /**
     * The level starts as the running mean of the first few observations, then smooths.
     */
    private function smoothLevel(?float $level, float $value, float $alpha, int $seen): float
    {
        if ($level === null) {
            return $value;
        }

        if ($seen <= self::LEVEL_WARM_UP) {
            return $level + ($value - $level) / $seen;
        }

        return $alpha * $value + (1 - $alpha) * $level;
    }

    /**
     * @param  list<float|null>  $series
     * @param  array<int, float>  $predictions
     * @param  list<int>  $days
     */
    private function rootMeanSquaredError(array $series, array $predictions, array $days): float
    {
        $total = 0.0;
        $count = 0;

        foreach ($days as $t) {
            if (isset($predictions[$t])) {
                $total += ($predictions[$t] - $series[$t]) ** 2;
                $count++;
            }
        }

        return $count > 0 ? sqrt($total / $count) : INF;
    }

    /**
     * Forecast minus actual on the given days, keyed by day.
     *
     * @param  list<float|null>  $series
     * @param  array<int, float>  $predictions
     * @param  list<int>  $days
     * @return array<int, float>
     */
    private function errors(array $series, array $predictions, array $days): array
    {
        $errors = [];

        foreach ($days as $t) {
            if (isset($predictions[$t])) {
                $errors[$t] = $predictions[$t] - $series[$t];
            }
        }

        return $errors;
    }

    /**
     * Whether a model's squared errors are lower than the baseline's by more than chance would
     * explain (a one-sided paired test on the daily loss differences, Diebold–Mariano style).
     *
     * @param  array<int, float>  $baseline
     * @param  array<int, float>  $model
     */
    private function significantlyBetter(array $baseline, array $model): bool
    {
        $differences = [];

        foreach ($model as $t => $error) {
            if (isset($baseline[$t])) {
                $differences[] = $baseline[$t] ** 2 - $error ** 2;
            }
        }

        $count = count($differences);

        if ($count < 7) {
            return false;
        }

        $mean = array_sum($differences) / $count;
        $variance = array_sum(array_map(fn (float $d): float => ($d - $mean) ** 2, $differences)) / ($count - 1);

        if ($variance <= 1e-12) {
            return $mean > 1e-9;
        }

        return $mean / sqrt($variance / $count) >= self::SIGNIFICANCE;
    }

    /**
     * Every combination of the given parameter values.
     *
     * @param  array<string, list<float>>  $values
     * @return list<array<string, float>>
     */
    private function grid(array $values): array
    {
        $combinations = [[]];

        foreach ($values as $name => $options) {
            $next = [];

            foreach ($combinations as $combination) {
                foreach ($options as $option) {
                    $next[] = [...$combination, $name => $option];
                }
            }

            $combinations = $next;
        }

        return $combinations;
    }
}
