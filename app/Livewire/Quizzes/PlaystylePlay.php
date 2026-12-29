<?php

namespace App\Livewire\Quizzes;

use App\Http\Services\PlaystyleNoteService;
use App\Models\PageViewEvent;
use App\Models\PlaystyleResult;
use App\Quiz\Playstyle;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * /sc2/diagnostic and /lol/diagnostic: "How do you play?" (App\Quiz\Playstyle). The questions run in the
 * browser, so an answer moves on at once, and the ten answers are sent together at the end. The result is
 * kept for the session, or on the account when signed in, so a refresh shows it again.
 */
class PlaystylePlay extends Component
{
    #[Locked]
    public string $game;

    #[Locked]
    public ?int $resultId = null;

    public function mount(string $game): void
    {
        Playstyle::for($game);   // 404 for a game with no questions
        $this->game = $game;
        PageViewEvent::log("{$game}_diagnostic");

        $kept = session("playstyle.{$game}");
        $result = $kept ? PlaystyleResult::find($kept) : null;
        if ($result && $result->user_id === null && auth()->check()) {
            $result->update(['user_id' => auth()->id()]);   // finished as a visitor, then signed in
        }
        if ($result && $result->user_id !== null && $result->user_id !== auth()->id()) {
            $result = null;
        }
        $result ??= auth()->check() ? PlaystyleResult::where('game', $game)->where('user_id', auth()->id())->latest('id')->first() : null;
        $this->resultId = $result?->id;
    }

    /** The race or role picked: the first sign of a person, and what the page counts as a start. */
    public function begin(string $role): void
    {
        if (isset(Playstyle::for($this->game)['roles'][$role])) {
            PageViewEvent::log("{$this->game}_diagnostic", null, null, "start:{$role}");
        }
        $this->skipRender();
    }

    public function finish(string $role, array $answers): void
    {
        $answers = Playstyle::clean($this->game, $role, $answers);
        if ($answers === null || ! RateLimiter::attempt('playstyle:'.request()->ip(), 60, fn () => true, 86400)) {
            return;
        }
        $scales = Playstyle::scales($this->game, $role, $answers);
        $result = PlaystyleResult::create([
            'game' => $this->game,
            'role' => $role,
            'answers' => $answers,
            'scales' => $scales,
            'style' => Playstyle::style($scales),
            'user_id' => auth()->id(),
            'session_id' => session()->getId(),
        ]);
        session(["playstyle.{$this->game}" => $result->id]);
        $this->resultId = $result->id;
        PageViewEvent::log("{$this->game}_diagnostic", null, null, "done:{$result->style}");
    }

    /** Asked for by the page once the result is showing, so the AI is never waited on. */
    public function note(PlaystyleNoteService $notes): ?string
    {
        $this->skipRender();
        $result = $this->result();

        return $result ? $notes->for($result, (string) (auth()->id() ?? request()->ip())) : null;
    }

    /** "Does this sound like you?" */
    public function fits(string $answer): void
    {
        if (in_array($answer, ['yes', 'partly', 'no'], true)) {
            $this->result()?->update(['fits' => $answer]);
        }
    }

    public function again(): void
    {
        session()->forget("playstyle.{$this->game}");
        $this->resultId = null;
    }

    private function result(): ?PlaystyleResult
    {
        return $this->resultId ? PlaystyleResult::find($this->resultId) : null;
    }

    public function render()
    {
        $data = Playstyle::for($this->game);
        $info = config("platform.games.{$this->game}");
        $result = $this->result();

        return view('livewire.quizzes.playstyle-play', [
            'info' => $info,
            'data' => $data,
            'questions' => $result ? null : Playstyle::forPage($this->game),
            'result' => $result,
            'style' => $result ? $data['styles'][$result->style] : null,
            'because' => $result ? Playstyle::because($this->game, $result->role, $result->answers) : [],
        ])->layout('layouts.app', [
            'title' => "How Do You Play {$info['name']}? | MindCollector",
            'description' => "Ten questions about the choices you make in {$info['name']}, and what they say about your style.",
        ]);
    }
}
