<?php

namespace App\Http\Services;

use App\Models\PlaystyleResult;
use App\Quiz\Playstyle;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The one thing an AI does for "How do you play?": a short paragraph that reads the player's answers
 * against each other. Everything else on the result is worked out by App\Quiz\Playstyle, so a note that
 * fails, runs late or comes back wrong is left off and nothing is missing.
 *
 * It gets the questions and the answers picked, never a name, an email or an account. An answer the player
 * typed is given only as what it was read to mean (Playstyle::own), never as they wrote it: this call writes
 * text we print, so nobody's typing may reach it. (The diagnostic this
 * replaced sent only trait totals, so what came back could have been about anyone.) It may not give advice
 * or state facts about the game: those would be the model's own, with nothing behind them.
 */
class PlaystyleNoteService
{
    /** Notes one visitor can ask for in a day, and everyone together: each is a paid call anybody can trigger. */
    public const PER_VISITOR = 8;

    public const PER_DAY = 400;

    public function for(PlaystyleResult $result, string $visitor): ?string
    {
        if ($result->note !== null) {
            return $result->note;
        }
        $key = config('services.gemini.key');
        if (! $key || RateLimiter::tooManyAttempts("playstyle-note:{$visitor}", self::PER_VISITOR) || RateLimiter::tooManyAttempts('playstyle-note', self::PER_DAY)) {
            return null;
        }
        RateLimiter::hit("playstyle-note:{$visitor}", 86400);
        RateLimiter::hit('playstyle-note', 86400);

        try {
            $model = config('services.gemini.note_model');
            $response = Http::withHeaders(['x-goog-api-key' => $key])->connectTimeout(4)->timeout(12)
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                    'contents' => [['parts' => [['text' => $this->prompt($result)]]]],
                    // Minimal thinking: about two seconds, where the default can take fifteen (tried on four models, 2026-12-29).
                    'generationConfig' => ['temperature' => 0.4, 'thinkingConfig' => ['thinkingLevel' => 'minimal']],
                ]);
            if ($response->failed()) {
                Log::warning('Playstyle note: the AI answered '.$response->status(), ['model' => $model]);

                return null;
            }
            $note = self::clean((string) $response->json('candidates.0.content.parts.0.text', ''));
        } catch (\Throwable $e) {
            Log::warning('Playstyle note failed: '.class_basename($e));

            return null;
        }

        if ($note !== null) {
            $result->update(['note' => $note]);
        }

        return $note;
    }

    /** The paragraph when it is one we would print, or null. */
    public static function clean(string $text): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text), " \t\n\"");
        // Dashes used as punctuation read as machine writing; a comma says the same.
        $text = preg_replace('/\s*—\s*|\s+–\s+/u', ', ', $text);
        $length = mb_strlen($text);

        return $length < 60 || $length > 520 || preg_match('/[*#`{}<>\[\]]|https?:|\b(as an AI|elo|mmr)\b/i', $text) || ! preg_match('/[.!?]$/', $text) ? null : $text;
    }

    public function prompt(PlaystyleResult $result): string
    {
        $data = Playstyle::for($result->game);
        $game = config("platform.games.{$result->game}.name");
        $style = $data['styles'][$result->style];
        $own = Playstyle::own($result->game, $result->role, $result->answers, $result->readings ?? []);
        $picked = collect(Playstyle::questions($result->game, $result->role))
            ->map(function ($q, $i) use ($result, $own) {
                $option = $own[$i]['pick'] ?? (is_int($result->answers[$i]) ? $result->answers[$i] : null);
                if ($option !== null) {
                    return "- {$q['q']}\n  Picked: {$q['options'][$option][0]}";
                }

                return $own[$i]['means'] ? "- {$q['q']}\n  Gave an answer of their own, which leans toward: ".mb_strtolower(implode(', ', $own[$i]['means'])) : null;
            })->filter()->implode("\n");

        return <<<PROMPT
        A {$game} player ({$data['roles'][$result->role]['name']}) answered ten questions about the choices they make. Their answers came out as "{$style['name']}": {$style['line']} They have already read that line.

        {$picked}

        Write two or three short sentences to them, 60 words at most, about what their answers say when you put them side by side. Choose two answers and say how they fit together or pull against each other. A pull is more interesting than a match, so look for one first.

        Rules:
        - Say "you". Describe the choices in your own words, close to theirs.
        - Only use what is in the answers. No facts about the game, no advice, no praise, no guess at how good they are.
        - They told you what they would do. You haven't seen them play, so don't say you have.
        - Plain everyday English, the way a friend who plays would say it. No dashes, no lists, no quotes, no headings, no "it's not X, it's Y".
        - Be fair about it. Doing two different things in two different spots is normal, so don't call it hiding, panicking or a contradiction, and don't write "tension" or "pull against each other".
        - If nothing pulls against anything, say what stays the same across them.

        Reply with the sentences only.
        PROMPT;
    }
}
