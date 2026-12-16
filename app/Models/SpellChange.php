<?php

namespace App\Models;

use App\Http\Services\SpellChangeRecorder;
use Illuminate\Database\Eloquent\Model;

/** One field of one spell that an import changed. See SpellChangeRecorder. */
class SpellChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['spell_data_update_id', 'spell_id', 'field', 'old_value', 'new_value'];

    public function dataUpdate()
    {
        return $this->belongsTo(SpellDataUpdate::class, 'spell_data_update_id');
    }

    public function spell()
    {
        return $this->belongsTo(Spell::class);
    }

    /** True for the numeric fields a player reads as a balance change (cooldown, charges, duration). */
    public function isNumeric(): bool
    {
        return isset(SpellChangeRecorder::TRACKED_FIELDS[$this->field]) && $this->field !== 'description';
    }

    /** A change to one of a spell's effects ("e1.sp_coefficient"): SpellChangeRecorder::captureEffect(). */
    public static function isEffectField(string $field): bool
    {
        return (bool) preg_match('/^e\d+\./', $field);
    }

    public function isEffect(): bool
    {
        return self::isEffectField($this->field);
    }

    /** The effect's number (1 in "e1.base_value"), or null. */
    public function effectIndex(): ?int
    {
        return preg_match('/^e(\d+)\./', $this->field, $m) ? (int) $m[1] : null;
    }

    /** "Cooldown", "Charges", "Duration", "Effect 1 spell power coefficient". */
    public function label(): string
    {
        if ($this->isEffect()) {
            $column = substr($this->field, strpos($this->field, '.') + 1);

            return 'Effect '.$this->effectIndex().' '.lcfirst(SpellChangeRecorder::EFFECT_FIELDS[$column] ?? $column);
        }

        return SpellChangeRecorder::TRACKED_FIELDS[$this->field] ?? $this->field;
    }

    /** How far a number moved, as a signed percentage ("+10%"), or null when it can't be said. */
    public function percent(): ?string
    {
        if (! is_numeric($this->old_value) || ! is_numeric($this->new_value) || (float) $this->old_value == 0.0) {
            return null;
        }
        $pct = ((float) $this->new_value - (float) $this->old_value) / abs((float) $this->old_value) * 100;

        return ($pct >= 0 ? '+' : '').rtrim(rtrim(number_format($pct, 1, '.', ''), '0'), '.').'%';
    }

    /**
     * Whether the spell got stronger for its owner: a shorter cooldown, or a bigger number either side
     * of zero (a reduction from -20 to -25 is stronger too). Null when it can't be said.
     */
    public function isBuff(): ?bool
    {
        if (! is_numeric($this->old_value) || ! is_numeric($this->new_value) || (float) $this->old_value === (float) $this->new_value) {
            return null;
        }
        if ($this->field === 'cooldown_seconds') {
            return (float) $this->new_value < (float) $this->old_value;
        }

        return abs((float) $this->new_value) > abs((float) $this->old_value);
    }

    /** A value as a player reads it: 30 → "30s" for seconds fields, "none" for a removed value. */
    public function display(?string $value): string
    {
        if ($value === null || $value === '') {
            return 'none';
        }

        $number = rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');

        return str_ends_with($this->field, '_seconds') ? $number.'s' : $number;
    }
}
