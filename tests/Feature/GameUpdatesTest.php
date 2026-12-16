<?php

use App\Http\Services\GameUpdatesService;
use App\Http\Services\SpellChangeRecorder;
use App\Models\Game;
use App\Models\GameClass;
use App\Models\Patch;
use App\Models\Spell;
use App\Models\SpellChange;
use App\Models\SpellDataUpdate;
use App\Models\SpellEffect;
use Illuminate\Support\Facades\DB;

/**
 * Latest updates (/wow/updates): each spell-data import's changes by class, and the effect changes
 * (damage and healing numbers) SpellChangeRecorder records for it.
 */
function updatesWorld(): array
{
    $game = Game::create(['slug' => 'wow', 'name' => 'World of Warcraft']);
    $patch = Patch::create(['game_id' => $game->id, 'build_version' => '12.1.7.71000', 'is_current' => true]);
    $class = GameClass::create(['game_id' => $game->id, 'name' => 'Priest', 'slug' => 'priest']);

    return ['patch' => $patch, 'class' => $class];
}

function updatesOwn(Spell $spell, GameClass $class, string $source = 'baseline'): void
{
    DB::table('spell_class_availability')->insert([
        'spell_id' => $spell->id, 'class_id' => $class->id, 'spec_id' => null,
        'source' => $source, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

test('the page lists an update by class, with each number, its direction and its percentage', function () {
    $w = updatesWorld();
    $blast = Spell::create(['patch_id' => $w['patch']->id, 'spell_id' => 8092, 'name' => 'Mind Blast']);
    $supp = Spell::create(['patch_id' => $w['patch']->id, 'spell_id' => 33206, 'name' => 'Pain Suppression']);
    updatesOwn($blast, $w['class']);
    updatesOwn($supp, $w['class']);
    $u = SpellDataUpdate::create(['patch_id' => $w['patch']->id, 'build_version' => '12.1.7.71000', 'changed_spell_count' => 2]);
    SpellChange::create(['spell_data_update_id' => $u->id, 'spell_id' => $blast->id, 'field' => 'e1.sp_coefficient', 'old_value' => '0.8', 'new_value' => '0.88']);
    SpellChange::create(['spell_data_update_id' => $u->id, 'spell_id' => $supp->id, 'field' => 'cooldown_seconds', 'old_value' => '180', 'new_value' => '210']);

    $this->get(route('wow.updates'))
        ->assertOk()
        ->assertSee('Latest updates')
        ->assertSee('build 12.1.7.71000')
        ->assertSee('Priest')
        ->assertSee('Mind Blast')
        ->assertSee('Effect 1 spell power coefficient')
        ->assertSee('+10%')
        ->assertSee('1 stronger')
        ->assertSee('1 weaker')
        ->assertSee('+16.7%');
});

test('a tooltip whose words are the same shows the numbers that moved; reworded ones are only counted', function () {
    $s = new GameUpdatesService;

    expect(array_map(fn ($m) => [$m[0], $m[1]], $s->numbersMoved('Deals 336 Physical damage over 4 sec.', 'Deals 340 Physical damage over 4 sec.')))->toBe([['336', '340']])
        ->and($s->numbersMoved('Deals 336 damage.', 'Now deals 340 damage.'))->toBe([])
        ->and($s->numbersMoved('Deals 336 damage.', 'Deals 336 damage.'))->toBe([]);
});

test('the recorder keeps effect changes on any spell a class owns, such as a spec aura, and not on unowned ones', function () {
    $w = updatesWorld();
    $aura = Spell::create(['patch_id' => $w['patch']->id, 'spell_id' => 137032, 'name' => 'Discipline Priest']);
    $loose = Spell::create(['patch_id' => $w['patch']->id, 'spell_id' => 999, 'name' => 'Some proc']);
    updatesOwn($aura, $w['class']);
    $tuned = SpellEffect::create(['spell_id' => $aura->id, 'effect_index' => 11, 'type' => 'Apply Aura', 'base_value' => 10]);
    $other = SpellEffect::create(['spell_id' => $loose->id, 'effect_index' => 1, 'type' => 'Apply Aura', 'base_value' => 5]);

    $recorder = new SpellChangeRecorder;
    $tuned->fill(['base_value' => 15]);
    $recorder->captureEffect($tuned);
    $other->fill(['base_value' => 6]);
    $recorder->captureEffect($other);

    $update = $recorder->flush($w['patch']->id, 'x');

    expect($update->changes)->toHaveCount(1)
        ->and($update->changes->first()->field)->toBe('e11.base_value')
        ->and($update->changes->first()->isBuff())->toBeTrue()
        ->and($update->changes->first()->isNumeric())->toBeFalse();
});

test('a weaker reduction and a longer cooldown read as weaker', function () {
    $c = fn (string $field, string $old, string $new) => new SpellChange(['field' => $field, 'old_value' => $old, 'new_value' => $new]);

    expect($c('e2.base_value', '-25', '-20')->isBuff())->toBeFalse()
        ->and($c('e2.base_value', '-20', '-25')->isBuff())->toBeTrue()
        ->and($c('cooldown_seconds', '30', '45')->isBuff())->toBeFalse()
        ->and($c('charges', '1', '2')->isBuff())->toBeTrue();
});

test('a tooltip number gets a direction only when it is plainly an amount of damage, healing or absorption', function () {
    $s = new GameUpdatesService;
    $dir = function (string $old, string $new) use ($s) {
        $m = $s->numbersMoved($old, $new)[0];

        return $s->tooltipDirection($m[0], $m[1], $m[2]);
    };

    expect($dir('Heals for 3,715 over 6 sec.', 'Heals for 3,789 over 6 sec.'))->toBeTrue()
        ->and($dir('dealing 62.6 Shadow damage', 'dealing 60.7 Shadow damage'))->toBeFalse()
        ->and($dir('Deals 336 Physical damage over 4 sec.', 'Deals 336 Physical damage over 5 sec.'))->toBeNull()
        ->and($dir('The target takes 10% increased damage.', 'The target takes 12% increased damage.'))->toBeNull()
        ->and($dir('Costs 2% of base mana to deal damage.', 'Costs 3% of base mana to deal damage.'))->toBeNull();
});
