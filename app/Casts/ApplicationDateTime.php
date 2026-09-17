<?php

namespace App\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/** Business timestamps are stored as wall time in the configured application timezone. */
class ApplicationDateTime implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse($value, config('app.timezone'));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        $date = $value instanceof DateTimeInterface
            ? CarbonImmutable::instance($value)->setTimezone(config('app.timezone'))
            : CarbonImmutable::parse($value, config('app.timezone'));

        return $date->format('Y-m-d H:i:s');
    }
}
