<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A machine — Oven 1, Flow Wrap 3 … — of one station type, with its own rate
 * (per hour or minute, in the basic unit of what its stage makes: packets,
 * cans …, or kg for the dough stages — or, with rate_in_stage_unit, in the
 * unit the stage counts, as a box sealer's boxes), in a department
 * and its factory (department_id / factory_id: the parent's department and
 * warehouse of type factory, as on a production line). A line is made of
 * the machines attached to it, from its own department; its rate at a stage
 * is the sum of its machines of that stage's type.
 */
class Station extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected $casts = [
        'rate'               => 'float',
        'rate_in_stage_unit' => 'boolean',
        'department_id'      => 'integer',
        'factory_id'         => 'integer',
    ];

    public function type()
    {
        return $this->belongsTo(StationType::class, 'station_type_id')->withTrashed();
    }

    public function lines()
    {
        return $this->belongsToMany(Line::class, 'line_station')->withPivot('sequence')->withTimestamps();
    }

    /** Per hour; null when no rate is set. */
    public function hourlyRate(): ?float
    {
        if (!$this->rate || $this->rate <= 0) {
            return null;
        }

        return $this->rate * ($this->rate_period === 'minute' ? 60 : 1);
    }

    /**
     * Per hour in the basic unit of a stage that counts in a unit of
     * $formula basic units (a box of 48 packets: 48; kg and the basic unit:
     * 1) — a rate in the stage's own unit is multiplied by it. Null when no
     * rate is set.
     */
    public function basicHourlyRate(float $formula): ?float
    {
        $hourly = $this->hourlyRate();

        return $hourly !== null && $this->rate_in_stage_unit ? $hourly * $formula : $hourly;
    }

    /**
     * "360/min"; a rate in its stage's unit says so — "19/min in 48X40GR"
     * when the unit is given, "19/min in its stage's unit" when not. Null
     * when no rate is set.
     */
    public function rateLabel(?string $stageUnit = null): ?string
    {
        if (!$this->rate || $this->rate <= 0) {
            return null;
        }

        $rate  = rtrim(rtrim(number_format($this->rate, 4), '0'), '.');
        $label = $rate . '/' . ($this->rate_period === 'minute' ? 'min' : 'h');

        return $this->rate_in_stage_unit ? $label . ' in ' . ($stageUnit ?? "its stage's unit") : $label;
    }
}
