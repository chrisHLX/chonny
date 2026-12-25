<?php

/*
 * The game data that mechanics.py reads beside the raw logs: every current-patch spell with a
 * crowd-control kind (spells.dr_category, plus control-auras.json), each spell's cooldown and
 * charges from the spell data, and spec ids to names. Game data only: no hand-written lists of what
 * answers what. That is what mechanics.py learns from the logs.
 *
 *   php tools/match-review/mechanics-export.php [OUT_DIR=E:/MindCollector/research/mechanics]
 */

use App\Http\Services\ArenaMomentService;
use App\Models\Patch;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$out = rtrim($argv[1] ?? 'E:/MindCollector/research/mechanics', '/');
@mkdir($out, 0777, true);

$patch = Patch::where('is_current', true)->first();
$cc = app(ArenaMomentService::class)->crowdControl(); // external spell id => kind

$rows = DB::table('spells')->where('patch_id', $patch->id)
    ->get(['spell_id', 'name', 'dr_category', 'cooldown_seconds', 'charges', 'cast_type']);
$f = fopen("{$out}/spells.tsv", 'w');
fwrite($f, "spell_id\tname\tcc_kind\tcooldown\tcharges\tcast_type\n");
$seen = [];
foreach ($rows as $r) {
    if (isset($seen[$r->spell_id])) {
        continue;
    }
    $seen[$r->spell_id] = true;
    $kind = $cc[$r->spell_id] ?? '';
    fwrite($f, implode("\t", [$r->spell_id, str_replace("\t", ' ', $r->name), $kind, $r->cooldown_seconds ?? '', $r->charges ?? '', $r->cast_type ?? ''])."\n");
}
// Control auras that are not spell rows (control-auras.json).
foreach ($cc as $id => $kind) {
    if (! isset($seen[$id])) {
        fwrite($f, "{$id}\t\t{$kind}\t\t\t\n");
    }
}
fclose($f);

$f = fopen("{$out}/specs.tsv", 'w');
fwrite($f, "spec_id\tspec\tclass\n");
foreach (DB::table('specializations')->join('classes', 'classes.id', '=', 'specializations.class_id')
    ->get(['specializations.external_spec_id', 'specializations.name', 'classes.name as class']) as $s) {
    fwrite($f, "{$s->external_spec_id}\t{$s->name}\t{$s->class}\n");
}
fclose($f);

echo "patch {$patch->build_version}: ".count($seen).' spells, '.count($cc)." with a control kind -> {$out}\n";
