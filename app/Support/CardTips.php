<?php

namespace App\Support;

/**
 * Hover or tap an ability on a game card or the Improve page and read what it does (2027-01-02, Chriso: "a way to
 * hover an ability or click it to show the tooltip", if it costs little). Every ability icon says its name in `data-sp`;
 * this puts the descriptions of the ones on the page (SpellTips, the site's own text) at its end, once each, and
 * desktop.partials.tips shows them. The page carries them, so a hover asks the server for nothing.
 */
class CardTips
{
    public static function into(string $html): string
    {
        $end = strripos($html, '</body>');
        if ($end === false || ! preg_match_all('/ data-sp="([^"]+)"/', $html, $m)) {
            return $html;
        }

        $tips = app(SpellTips::class);
        $out = [];
        foreach (array_unique($m[1]) as $name) {
            $name = html_entity_decode($name, ENT_QUOTES | ENT_HTML5);
            // "Garrote - Silence" and "Dread Plague (Erupt)" are the log's names for a spell the data calls Garrote, Dread Plague.
            $tip = $tips->for($name) ?? $tips->for(trim(preg_replace('/( - .+|\s*\([^)]*\))$/', '', $name)));
            if ($tip) {
                $out[$name] = [$tip['text'], $tip['facts']];
            }
        }
        if ($out === []) {
            return $html;
        }

        return substr_replace($html, '<script>window.mcTips='.json_encode($out, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE).'</script>'."\n", $end, 0);
    }
}
