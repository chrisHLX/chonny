<?php

namespace App\Http\Services;

use App\Models\GameClass;
use App\Models\SpellChange;
use App\Models\SpellDataUpdate;
use Illuminate\Support\Facades\DB;

/**
 * The Latest updates page (/wow/updates, 2026-12-16): what each spell-data import changed in the
 * game, by class. Read from SpellChangeRecorder's rows, nothing else.
 *
 * Per class, a spell's changes are listed as numbers: cooldown, charges, duration, its effects'
 * values and coefficients (a damage or healing change), and the numbers that moved in its tooltip.
 * Each is marked stronger or weaker where that can be said (SpellChange::isBuff()). A tooltip whose
 * words changed but whose numbers did not is counted, not shown: wording is rarely what a player
 * needs, and a parser change here can reword thousands without the game changing (GuideFeed).
 */
class GameUpdatesService
{
    /** More reworded tooltips than this in one import is this codebase's parser, not the game. */
    private const PARSER_REWRITE = 100;

    /** @return list<array{update: SpellDataUpdate, classes: list<array>, spells: int, buffs: int, nerfs: int, reworded: int}> */
    public function updates(int $limit = 12): array
    {
        $classNames = GameClass::pluck('name', 'id')->all();

        return SpellDataUpdate::query()
            ->latest()
            ->limit($limit)
            ->with(['changes.spell'])
            ->get()
            ->map(fn (SpellDataUpdate $u) => $this->read($u, $classNames))
            ->filter(fn ($u) => $u['spells'] > 0 || $u['reworded'] > 0)
            ->values()
            ->all();
    }

    private function read(SpellDataUpdate $update, array $classNames): array
    {
        $changes = $update->changes->filter(fn (SpellChange $c) => $c->spell !== null);
        $rewordedAll = $changes->where('field', 'description')->count();
        $parserRun = $rewordedAll > self::PARSER_REWRITE;

        // Each spell's class: its availability rows (a spell shared by classes goes under each).
        $classOf = [];
        foreach (DB::table('spell_class_availability')->whereIn('spell_id', $changes->pluck('spell_id')->unique())
            ->select('spell_id', 'class_id')->distinct()->get() as $row) {
            $classOf[$row->spell_id][] = (int) $row->class_id;
        }

        $bySpell = [];
        $reworded = 0;
        foreach ($changes->groupBy('spell_id') as $spellId => $list) {
            $rows = [];
            foreach ($list as $c) {
                if ($c->field === 'description') {
                    if ($parserRun) {
                        continue;
                    }
                    $moved = $this->numbersMoved((string) $c->old_value, (string) $c->new_value);
                    if (! $moved) {
                        $reworded++;

                        continue;
                    }
                    foreach ($moved as [$old, $new, $around]) {
                        $rows[] = ['label' => 'Tooltip', 'old' => $old, 'new' => $new,
                            'pct' => $this->pct($old, $new), 'buff' => $this->tooltipDirection($old, $new, $around)];
                    }

                    continue;
                }
                $rows[] = ['label' => $c->label(), 'old' => $c->display($c->old_value), 'new' => $c->display($c->new_value),
                    'pct' => $c->percent(), 'buff' => $c->isBuff()];
            }
            if ($rows) {
                $bySpell[$spellId] = ['spell' => $list->first()->spell, 'rows' => $rows,
                    'buff' => $this->direction($rows)];
            }
        }

        $classes = [];
        foreach ($bySpell as $spellId => $entry) {
            foreach (array_unique($classOf[$spellId] ?? [0]) as $classId) {
                $classes[$classId]['name'] = $classNames[$classId] ?? 'Other';
                $classes[$classId]['spells'][] = $entry;
            }
        }
        uasort($classes, fn ($a, $b) => [$a['name'] === 'Other', $a['name']] <=> [$b['name'] === 'Other', $b['name']]);
        foreach ($classes as &$class) {
            usort($class['spells'], fn ($a, $b) => strcmp($a['spell']->display_name, $b['spell']->display_name));
            $class['buffs'] = count(array_filter($class['spells'], fn ($s) => $s['buff'] === true));
            $class['nerfs'] = count(array_filter($class['spells'], fn ($s) => $s['buff'] === false));
        }
        unset($class);

        return [
            'update' => $update,
            'classes' => array_values($classes),
            'spells' => count($bySpell),
            'buffs' => count(array_filter($bySpell, fn ($s) => $s['buff'] === true)),
            'nerfs' => count(array_filter($bySpell, fn ($s) => $s['buff'] === false)),
            'reworded' => $reworded,
        ];
    }

    /**
     * The numbers that changed between two tooltips with the same words: [["336", "340"], ...].
     * Empty when the words changed too (the numbers can't be paired then) or nothing moved.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function numbersMoved(string $old, string $new): array
    {
        $pattern = '/\d+(?:[.,]\d+)?/';
        if (preg_replace($pattern, '#', $old) !== preg_replace($pattern, '#', $new)) {
            return [];
        }
        preg_match_all($pattern, $old, $a);
        preg_match_all($pattern, $new, $b, PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($a[0] as $i => $x) {
            if (isset($b[0][$i]) && $b[0][$i][0] !== $x) {
                [$y, $at] = $b[0][$i];
                $out[] = [$x, $y, [substr($new, max(0, $at - 40), min(40, $at)), substr($new, $at + strlen($y), 30)]];
            }
        }

        return $out;
    }

    /**
     * Whether a tooltip number moving made the spell stronger. Only said for an amount of damage,
     * healing or absorption, where more is plainly stronger; a cost, a cooldown, a duration or
     * "damage taken" can go either way, so those stay without a direction (shown neutral, counted
     * as neither) rather than guessed.
     */
    public function tooltipDirection(string $old, string $new, array $around): ?bool
    {
        [$before, $after] = array_map('strtolower', $around);
        $text = $before.' # '.$after;
        if (! preg_match('/damage|heal|absorb/', $text)
            || preg_match('/taken|takes|cost|cooldown|reduc/', $text)
            || preg_match('/^\s*(?:sec|min|yd|yard|charge|stack|target|enem|all)/', $after)) {
            return null;
        }
        $o = abs((float) str_replace(',', '', $old));
        $n = abs((float) str_replace(',', '', $new));

        return $n === $o ? null : $n > $o;
    }

    private function pct(string $old, string $new): ?string
    {
        $o = (float) str_replace(',', '', $old);
        if ($o == 0.0) {
            return null;
        }
        $p = ((float) str_replace(',', '', $new) - $o) / abs($o) * 100;

        return ($p >= 0 ? '+' : '').rtrim(rtrim(number_format($p, 1, '.', ''), '0'), '.').'%';
    }

    /** True when every change that has a direction made the spell stronger, false when all weaker, else null. */
    private function direction(array $rows): ?bool
    {
        $dirs = array_unique(array_filter(array_column($rows, 'buff'), fn ($d) => $d !== null), SORT_REGULAR);

        return count($dirs) === 1 ? reset($dirs) : null;
    }
}
