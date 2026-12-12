<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The CS and Tech Support team, managed on the CS Pusat page "CS & Tech Support".
 * The Telegram bot reads its CS from here, and the balance report page names the CS by phone number.
 */
class BotPersonnel extends Model
{
    public const DEPARTMENTS = ['cs' => 'CS', 'tech' => 'Tech Support'];

    /** The choices of the "Posisi" dropdown, as Koh Michael listed them. */
    public const POSITIONS = ['CS Staff', 'Tech Staff', 'CS Lead', 'Tech Lead', 'CS Manager', 'Tech Manager', 'OFF Manager', 'OFF Admin'];

    protected $connection = 'bottele';

    protected $table = 'bot_personnel';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_leader' => 'boolean', 'joined_at' => 'date', 'shift' => 'integer'];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    /** "CS001" or "TS012": derived from the id, so it needs no column of its own. */
    public function employeeId(): string
    {
        return ($this->department === 'tech' ? 'TS' : 'CS').str_pad((string) $this->id, 3, '0', STR_PAD_LEFT);
    }

    /** Digits only, with the country code: "0819-5202-3038" and "+62 819 5202 3038" both become 6281952023038. */
    public static function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if ($digits === '') {
            return null;
        }

        return str_starts_with($digits, '0') ? '62'.substr($digits, 1) : $digits;
    }

    /**
     * Who works which shift on a date: the day's own entry when there is one (0 = day off), else the usual shift.
     *
     * @return array<int, int|null> personnel id => shift 1-3, 0 for off, null for nobody's shift
     */
    public static function shiftsOn(CarbonInterface $date): array
    {
        $own = DB::connection('bottele')->table('bot_personnel_schedule')->where('date', $date->toDateString())->pluck('shift', 'personnel_id');

        return static::query()->active()->get()->mapWithKeys(fn (self $person): array => [
            $person->id => $own->has($person->id) ? (int) $own[$person->id] : $person->shift,
        ])->all();
    }
}
