<?php

namespace App\Livewire;

use Livewire\Attributes\Locked;
use Livewire\Component;
use App\Models\Module;
use App\Models\UserAxisMastery;
use App\Models\PlayerTrait;
use App\Models\UserConceptMastery;
use App\Models\UserTraitEvidence;
use App\Models\UserProfileEvidence;
use App\Models\DiagnosticAttempt;
use App\Models\FunnelEvent;
use App\Models\SubjectContextDimension;
use App\Http\Services\DiagnosticProfileService;
use App\Http\Services\NextStepService;
use App\Http\Services\RoadmapService;
use App\Http\Services\SubjectContextService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DiagnosticQuizRunner extends Component
{
    protected $listeners = ['subject-context-saved' => 'handleContextDeclared'];

    public bool $guestMode = false;
    public bool $introShown = false;
    public string $moduleName = '';

    public $moduleId;
    public ?int $subjectId = null;
    // True while the "tell us how you play" declare-context step is the thing being shown —
    // folded into the question sequence (see the blade) rather than a separate gated screen, so
    // it doesn't add friction in front of an already-leaky funnel.
    public bool $showContextStep = false;
    // In-memory only for guests — SubjectContextService::declare() requires a real user_id, so a
    // guest's declaration can't be persisted until they register. Populated by
    // handleContextDeclared(), read by applyContextRouting() and claimed for real by
    // RegisteredUserController::claimGuestQuizResults() on signup. Always empty for auth users,
    // who declare straight to UserSubjectContext via SubjectContextForm.
    #[Locked]
    public array $guestDeclaredContext = [];
    public $questions;
    public $currentIndex = 0;
    public $answer = [];
    public $elapsed = 0;
    public $questionTimes = [];
    public $completed = false;
    public $quizFullyComplete = false;
    public $status;
    public $proficiency;
    public $difficulty = 'diagnostic';

    public $questionResults = [];
    public $userCredits = null;
    public $feedback;

    // Diagnostic-specific. Locked (2026-09-13): accumulated server-side from submitted answers
    // and, for a guest, written to the database on sign-up — so a crafted /livewire/update must
    // not be able to write them directly. See App\Support\LivewireTampering.
    #[Locked]
    public array $traitScores = [];
    #[Locked]
    public array $surveyAnswers = [];   // keyed by question_key — context facts, not trait signals
    #[Locked]
    public array $guestEvidenceLog = [];
    #[Locked]
    public ?array $diagnosticProfile = null;
    public bool $retakingDiagnostic = false;
    public ?string $retakeStartedAt = null;
    public ?int $diagnosticAttemptId = null;

    public function mount($moduleId): void
    {
        $this->moduleId  = $moduleId;
        $this->guestMode = auth()->guest();
        $this->startQuizInternal();
    }

    public function startAssessment(): void
    {
        $this->introShown = true;

        // Distinguishes "never clicked Start Assessment" from "clicked it, then abandoned
        // before answering Q1" — both previously looked identical in DiagnosticAttempt
        // (last_question_index stays 0 either way, since that column only advances on a
        // successful submit). See Admin\DiagnosticStats::getDropOffProperty().
        FunnelEvent::log('assessment_started', session()->getId(), (int) $this->moduleId, auth()->id());
    }

    public function startQuizInternal(): void
    {
        if ($this->guestMode) {
            $module = Module::with(['questions', 'proficiencies'])->find($this->moduleId);
            if (!$module) return;

            $this->moduleName = $module->name ?? '';

            // Reload stored profile on page refresh — skipped while a retake is in progress
            $stored = session('guest_quiz_results.' . $this->moduleId);
            if ($stored && isset($stored['diagnostic_profile']) && !$this->retakingDiagnostic) {
                $this->diagnosticProfile    = $stored['diagnostic_profile'];
                $this->traitScores          = $stored['trait_scores'] ?? [];
                $this->surveyAnswers        = $stored['survey_answers'] ?? [];
                $this->guestDeclaredContext = $stored['declared_context'] ?? [];
                $this->quizFullyComplete    = true;
                $this->completed          = true;
                $this->status             = 'completed';
                $this->introShown         = true;
                $this->retakingDiagnostic = false;
                return;
            }

            $this->proficiency = $module->proficiencies()->first()->name ?? '—';
            $this->subjectId   = $module->subject_id;
            $this->recordAttemptStarted($module);
            $this->showContextStep = $this->shouldShowContextStep($module->subject_id);

            if (!$this->showContextStep) {
                $this->questions = $this->loadQuestions($module);
            }

            $this->initState();
            return;
        }

        $user              = auth()->user();
        $this->userCredits = $user->credits()->firstOrCreate([]);

        if ($this->userCredits->ai_credits <= 5) {
            $this->feedback = "You've reached your alpha credit limit. Submit feedback or contact Christian if you'd like more credits while testing.";
            return;
        }

        $module = $user->modules()->with('questions')->find($this->moduleId);
        if (!$module) return;

        $this->moduleName = $module->name ?? '';

        $retakeAt              = $module->pivot->retake_started_at;
        $this->retakeStartedAt = $retakeAt
            ? \Carbon\Carbon::parse($retakeAt)->toDateTimeString()
            : null;

        $this->proficiency = $module->proficiencies()->first()->name ?? '—';
        $this->status      = $module->pivot->status ?? 'in_progress';
        $this->subjectId   = $module->subject_id;

        // Reload completed profile on page refresh without re-running AI
        if ($module->pivot->status === 'completed') {
            $this->completed         = true;
            $this->quizFullyComplete = true;
            $this->questions         = $this->questions ?? collect();
            $this->status            = 'completed';
            $this->introShown        = true;
            $storedProfile           = $module->pivot->diagnostic_profile;
            $this->diagnosticProfile = $storedProfile ? json_decode($storedProfile, true) : null;
            return;
        }

        $this->recordAttemptStarted($module);
        $this->showContextStep = $this->shouldShowContextStep($module->subject_id);

        if (!$this->showContextStep) {
            $this->questions = $this->loadQuestions($module);
        }

        $this->initState();
    }

    /**
     * Whether to show the "tell us how you play" declare-context step before scenario questions.
     * False whenever the subject has no seeded context dimensions at all (e.g. Poker), or every
     * required dimension is already covered — from UserSubjectContext for an auth user (e.g. a
     * retake, or a prior declaration via the standalone Progress-page form), or from
     * $guestDeclaredContext for a guest (never persisted mid-quiz, so this is only ever true
     * again after a fresh mount/retake).
     */
    private function shouldShowContextStep(?int $subjectId): bool
    {
        if (!$subjectId) {
            return false;
        }

        $requiredDimensionIds = SubjectContextDimension::where('subject_id', $subjectId)
            ->where('required', true)
            ->pluck('id');

        if ($requiredDimensionIds->isEmpty()) {
            return false;
        }

        if ($this->guestMode) {
            return $requiredDimensionIds->diff(array_keys($this->guestDeclaredContext))->isNotEmpty();
        }

        return !app(SubjectContextService::class)->hasDeclaredAllRequiredDimensions(auth()->id(), $subjectId);
    }

    /**
     * Fired by SubjectContextForm's own subject-context-saved event once the user has declared.
     * For auth users SubjectContextForm::save() already persisted it — nothing more to write
     * here. For a guest (SubjectContextForm::guestMode = true), the event carries the raw
     * selections instead, since there's no user_id yet to persist against — captured in-memory
     * and later written into the guest_quiz_results session payload by completeModule(), then
     * claimed for real by RegisteredUserController::claimGuestQuizResults() on signup.
     * Loading questions only now, not at mount, means Phase 3's context routing sees the
     * declaration that was just made, not stale/absent state from before this step ran.
     */
    public function handleContextDeclared($selections = null): void
    {
        $this->showContextStep = false;

        // Specifically the diagnostic's own declare step, not every SubjectContextForm save
        // (e.g. edits from the standalone Progress-page form) — this funnel event exists to
        // answer "does declaring context during the diagnostic correlate with completing it,"
        // see Admin\DiagnosticStats.
        FunnelEvent::log('context_declared', session()->getId(), (int) $this->moduleId, auth()->id());

        if ($this->guestMode) {
            $this->guestDeclaredContext = collect($selections ?? [])
                ->filter()
                ->map(fn ($optionId) => (int) $optionId)
                ->all();

            $module = Module::with('questions')->find($this->moduleId);
        } else {
            $module = auth()->user()->modules()->with('questions')->find($this->moduleId);
        }

        if (!$module) {
            return;
        }

        $this->questions = $this->loadQuestions($module);
    }

    public function submit($params = []): void
    {
        if (!isset($this->questions[$this->currentIndex])) {
            return;
        }

        $question = $this->questions[$this->currentIndex];

        // Guard against submitting with no option selected — mirrors the client-side
        // `required` radio validation, but also covers a direct Livewire call that
        // bypasses the DOM (stale request, JS disabled, etc).
        if (is_array($this->answer) || trim((string) $this->answer) === '') {
            return;
        }

        $this->elapsed = isset($params['elapsed']) ? (int) $params['elapsed'] : 0;

        $selectedOption = null;

        // Accumulate trait signals — diagnostic questions have no correct/incorrect
        if ($question->type === 'diagnostic_mcq') {
            $options        = $question->answer['options'] ?? [];
            $selectedOption = collect($options)->first(function ($opt) {
                $text = is_array($opt) ? ($opt['text'] ?? null) : $opt;
                return $text === $this->answer;
            });
            if (is_array($selectedOption) && !empty($selectedOption['diagnostic_payload'])) {
                // Derive option index once for evidence logging
                $logOptionIndex = null;
                foreach ($options as $i => $opt) {
                    $optText = is_array($opt) ? ($opt['text'] ?? null) : $opt;
                    if ($optText === $this->answer) {
                        $logOptionIndex = $i;
                        break;
                    }
                }

                foreach ($selectedOption['diagnostic_payload']['traits'] ?? [] as $traitKey => $points) {
                    $this->traitScores[$traitKey] = ($this->traitScores[$traitKey] ?? 0) + $points;

                    if ($this->guestMode) {
                        $this->guestEvidenceLog[] = [
                            'question_id'           => $question->id,
                            'trait_key'             => $traitKey,
                            'points'                => $points,
                            'selected_answer'       => is_array($this->answer) ? json_encode($this->answer) : $this->answer,
                            'selected_option_index' => $logOptionIndex,
                        ];
                    }
                }
            }
        }

        // Survey questions collect self-reported context — not trait signals
        if ($question->type === 'survey_mcq') {
            $options        = $question->answer['options'] ?? [];
            $selectedOption = collect($options)->first(fn($opt) => ($opt['text'] ?? null) === $this->answer);

            if ($selectedOption) {
                $questionKey                       = $question->answer['question_key'] ?? "survey_{$question->id}";
                $this->surveyAnswers[$questionKey] = [
                    'text'  => $selectedOption['text'],
                    'value' => $selectedOption['value'] ?? null,
                ];

                if ($this->guestMode) {
                    $this->guestEvidenceLog[] = [
                        'type'         => 'survey',
                        'question_id'  => $question->id,
                        'question_key' => $questionKey,
                        'answer_text'  => $selectedOption['text'],
                        'answer_value' => $selectedOption['value'] ?? null,
                    ];
                } elseif (auth()->check()) {
                    $module     = Module::with('subject')->find($this->moduleId);
                    $categoryId = $module?->subject?->category_id;
                    $subjectId  = $module?->subject_id;

                    UserProfileEvidence::updateOrCreate(
                        ['user_id' => auth()->id(), 'question_id' => $question->id],
                        [
                            'module_id'    => $this->moduleId,
                            'category_id'  => $categoryId,
                            'subject_id'   => $subjectId,
                            'question_key' => $questionKey,
                            'answer_text'  => $selectedOption['text'],
                            'answer_value' => $selectedOption['value'] ?? null,
                            'metadata'     => null,
                            'answered_at'  => now(),
                        ]
                    );
                }
            }
        }

        $this->questionResults[$question->id] = true; // all answers accepted
        $this->questionTimes[]                = $this->elapsed;

        // Record the selected answer without a correctness or mastery signal
        if (auth()->check()) {
            $user     = auth()->user();
            $existing = $user->answeredQuestions()->where('question_id', $question->id)->first();

            if ($existing) {
                $user->answeredQuestions()->updateExistingPivot($question->id, [
                    'attempts'            => $existing->pivot->attempts + 1,
                    'correct_count'       => 0,
                    'last_answered_at'    => now(),
                    'last_time_spent'     => $this->elapsed,
                    'total_time_spent'    => $existing->pivot->total_time_spent + $this->elapsed,
                    'last_answer'         => is_array($this->answer) ? json_encode($this->answer) : $this->answer,
                    'last_answer_correct' => null,
                    'consecutive_fails'   => 0,
                ]);
            } else {
                $user->answeredQuestions()->attach($question->id, [
                    'attempts'            => 1,
                    'correct_count'       => 0,
                    'last_answered_at'    => now(),
                    'last_time_spent'     => $this->elapsed,
                    'total_time_spent'    => $this->elapsed,
                    'last_answer'         => is_array($this->answer) ? json_encode($this->answer) : $this->answer,
                    'last_answer_correct' => null,
                    'consecutive_fails'   => 0,
                ]);
            }

            // Persist per-question trait evidence for auth users
            if ($question->type === 'diagnostic_mcq'
                && is_array($selectedOption)
                && !empty($selectedOption['diagnostic_payload']['traits'])) {

                $options     = $question->answer['options'] ?? [];
                $optionIndex = null;
                foreach ($options as $i => $opt) {
                    $text = is_array($opt) ? ($opt['text'] ?? null) : $opt;
                    if ($text === $this->answer) {
                        $optionIndex = $i;
                        break;
                    }
                }

                foreach ($selectedOption['diagnostic_payload']['traits'] as $traitKey => $points) {
                    $trait = PlayerTrait::where('key', $traitKey)->first();
                    if (!$trait) {
                        Log::warning("DiagnosticQuizRunner: unknown trait key '{$traitKey}' on question {$question->id}");
                        continue;
                    }

                    UserTraitEvidence::updateOrCreate(
                        [
                            'user_id'     => $user->id,
                            'question_id' => $question->id,
                            'trait_id'    => $trait->id,
                        ],
                        [
                            'module_id'             => $this->moduleId,
                            'selected_answer'       => is_array($this->answer) ? json_encode($this->answer) : $this->answer,
                            'selected_option_index' => $optionIndex,
                            'points'                => $points,
                            'answered_at'           => now(),
                        ]
                    );
                }
            }
        }

        $this->nextQuestion();
    }

    public function nextQuestion(): void
    {
        $this->answer  = [];
        $this->elapsed = 0;
        $this->currentIndex++;
        $this->recordAttemptProgress();

        if ($this->currentIndex < $this->questions->count()) {
            return;
        }

        $this->completeModule();
    }

    public function retake(): void
    {
        $this->completed         = false;
        $this->quizFullyComplete = false;
        $this->questionResults   = [];
        $this->traitScores       = [];
        $this->surveyAnswers     = [];
        $this->guestEvidenceLog  = [];
        $this->diagnosticProfile = null;
        $this->currentIndex      = 0;
        $this->questions         = collect();
        $this->feedback          = null;
        $this->introShown        = false;

        if ($this->guestMode) {
            $this->retakingDiagnostic = true;
            session()->forget('guest_quiz_results.' . $this->moduleId);
            $this->startQuizInternal();
            return;
        }

        $user = auth()->user();
        if (!$user) return;

        $user->modules()->updateExistingPivot($this->moduleId, [
            'retake_started_at'  => now(),
            'retake_count'       => DB::raw('retake_count + 1'),
            'status'             => 'in_progress',
            'completed_at'       => null,
            'diagnostic_profile' => null,
        ]);

        $this->startQuizInternal();
    }

    public function getTotalTimeProperty(): int
    {
        return array_sum($this->questionTimes);
    }

    private function loadQuestions($module): \Illuminate\Support\Collection
    {
        $questions = $module->questions()
            ->with('contextOptions')
            ->get()
            ->transform(function ($q) {
                $q         = clone $q;
                $q->answer = array_merge([], $q->answer);
                return $q;
            });

        $questions = $this->applyContextRouting($questions, $module->subject_id);

        $surveyQuestions     = $questions->where('type', 'survey_mcq')->shuffle()->values();
        $diagnosticQuestions = $questions->where('type', '!=', 'survey_mcq')->shuffle()->values();

        return $this->interleaveSurveyQuestions($surveyQuestions, $diagnosticQuestions);
    }

    /**
     * Two distinct context behaviours, both driven by the same question_context_option tags:
     *
     * 1. Substitution — for a root diagnostic_mcq question with tagged variants (diagnostic_variant_of
     *    pointing back to it), the most context-specific eligible variant replaces the root, falling
     *    back to the generic root when nothing matches (or nothing was declared) — never an addition,
     *    so trait coverage stays constant regardless of how much variant content exists yet.
     * 2. Eligibility — any root question (diagnostic_mcq or survey_mcq) that is *itself* tagged is
     *    dropped entirely unless a declared option matches — e.g. a Warrior-only survey question
     *    never appears for a non-Warrior. An untagged root is always eligible (the same "no tags =
     *    universal" convention already used for module_context_option).
     *
     * Mirrors SubjectContextService::isContextEligible()/contextSpecificity()'s logic at Question
     * scale rather than sharing it directly — see the "three near-copies" note in the
     * implementation plan for why that's deliberate for now.
     */
    private function applyContextRouting(\Illuminate\Support\Collection $questions, ?int $subjectId): \Illuminate\Support\Collection
    {
        if (!$subjectId) {
            return $questions;
        }

        $userId = $this->guestMode ? null : auth()->id();

        $declaredOptionIds = $userId
            ? app(SubjectContextService::class)->declaredOptionIds($userId, $subjectId)
            : collect($this->guestDeclaredContext)->values();

        $roots    = $questions->whereNull('diagnostic_variant_of')->values();
        $variants = $questions->whereNotNull('diagnostic_variant_of')->groupBy('diagnostic_variant_of');

        // Eligibility first — a tagged root (e.g. the Warrior-only comp survey question) that
        // doesn't match declared context is dropped before substitution ever considers it.
        $roots = $roots->filter(function ($root) use ($declaredOptionIds) {
            $tagIds = $root->contextOptions->pluck('id');
            return $tagIds->isEmpty() || $tagIds->intersect($declaredOptionIds)->isNotEmpty();
        })->values();

        if ($declaredOptionIds->isEmpty()) {
            return $roots;
        }

        return $roots->map(function ($root) use ($variants, $declaredOptionIds) {
            $candidates = $variants->get($root->id, collect());

            if ($candidates->isEmpty()) {
                return $root;
            }

            $eligible = $candidates->filter(
                fn ($variant) => $variant->contextOptions->pluck('id')->intersect($declaredOptionIds)->isNotEmpty()
            );

            if ($eligible->isEmpty()) {
                return $root;
            }

            return $eligible->sortByDesc(function ($variant) use ($declaredOptionIds) {
                return $variant->contextOptions
                    ->filter(fn ($option) => $declaredOptionIds->contains($option->id))
                    ->max(fn ($option) => $option->depth());
            })->first();
        })->values();
    }

    /**
     * Spreads survey_mcq questions evenly across the quiz — first question is
     * always a survey question, and (when there's more than one) so is the
     * last, with diagnostic_mcq questions filling the gaps as evenly as possible.
     */
    private function interleaveSurveyQuestions($surveyQuestions, $diagnosticQuestions): \Illuminate\Support\Collection
    {
        $surveyCount = $surveyQuestions->count();
        $total       = $surveyCount + $diagnosticQuestions->count();

        if ($surveyCount === 0 || $total === 0) {
            return $diagnosticQuestions;
        }

        $surveyPositions = [];
        $lastPosition    = -1;

        for ($i = 0; $i < $surveyCount; $i++) {
            $position = $surveyCount > 1
                ? (int) floor($i * ($total - 1) / ($surveyCount - 1))
                : 0;
            $position = max($position, $lastPosition + 1);
            $position = min($position, $total - 1);

            $surveyPositions[] = $position;
            $lastPosition      = $position;
        }

        $surveyPositions  = array_flip($surveyPositions);
        $ordered          = collect();
        $diagnosticIndex  = 0;

        for ($position = 0; $position < $total; $position++) {
            if (isset($surveyPositions[$position]) && $surveyQuestions->isNotEmpty()) {
                $ordered->push($surveyQuestions->shift());
            } elseif ($diagnosticIndex < $diagnosticQuestions->count()) {
                $ordered->push($diagnosticQuestions[$diagnosticIndex]);
                $diagnosticIndex++;
            }
        }

        return $ordered->values();
    }

    private function initState(): void
    {
        $this->completed       = false;
        $this->currentIndex    = 0;
        $this->questionResults = [];
        $this->questionTimes   = [];
        $this->elapsed         = 0;
        $this->status          = 'in_progress';
    }

    private function completeModule(): void
    {
        $this->completed         = true;
        $this->quizFullyComplete = true;
        $this->status            = 'completed';
        $this->questions         = $this->questions ?? collect();

        $userId = $this->guestMode ? null : auth()->id();

        // Guard: don't re-run AI if a profile was already committed for this retake attempt
        if (!$this->guestMode && $userId) {
            $existingPivot = auth()->user()->modules()->find($this->moduleId)?->pivot;
            if ($existingPivot
                && $existingPivot->diagnostic_profile
                && $this->retakeStartedAt
                && $existingPivot->completed_at >= $this->retakeStartedAt) {
                $this->diagnosticProfile = json_decode($existingPivot->diagnostic_profile, true);
                return;
            }
        }

        $axisScores    = [];
        $conceptScores = [];

        if (!$this->guestMode && $userId) {
            $axisScores = UserAxisMastery::where('user_id', $userId)
                ->with('axis')
                ->get()
                ->mapWithKeys(fn($m) => [$m->axis->name ?? "axis_{$m->axis_id}" => $m->mastery_percentage])
                ->toArray();

            $conceptScores = UserConceptMastery::where('user_id', $userId)
                ->with('concept')
                ->orderBy('mastery_percentage')
                ->take(5)
                ->get()
                ->mapWithKeys(fn($m) => [$m->concept->name ?? "concept_{$m->concept_id}" => $m->mastery_percentage])
                ->toArray();
        }

        try {
            $moduleModel = Module::with(['subject.category'])->find($this->moduleId);
            $this->diagnosticProfile = app(DiagnosticProfileService::class)
                ->generateProfile($this->traitScores, $axisScores, $conceptScores, $userId ?? 0, $this->guestMode, $this->surveyAnswers, $moduleModel);
        } catch (\Throwable $e) {
            Log::error('Diagnostic profile generation failed', ['error' => $e->getMessage()]);
            $this->diagnosticProfile = [
                'player_type'            => 'Assessment Complete',
                'narrative'              => 'Your answers have been recorded, but we were unable to generate a full profile right now.',
                'top_traits'             => array_slice(array_keys($this->traitScores), 0, 3),
                'growth_area'            => '',
                'next_module_suggestion' => '',
            ];
        }

        $this->recordAttemptCompleted($moduleModel ?? Module::find($this->moduleId));

        if ($this->guestMode) {
            session(['guest_quiz_results.' . $this->moduleId => [
                'module_id'          => $this->moduleId,
                'trait_scores'       => $this->traitScores,
                'survey_answers'     => $this->surveyAnswers,
                'question_evidence'  => $this->guestEvidenceLog,
                'declared_context'   => $this->guestDeclaredContext,
                'diagnostic_profile' => $this->diagnosticProfile,
                'completed_at'       => now()->toIso8601String(),
            ]]);
        } elseif ($userId) {
            auth()->user()->modules()->syncWithoutDetaching([
                $this->moduleId => [
                    'status'             => 'completed',
                    'last_activity_at'   => now(),
                    'completed_at'       => now(),
                    'diagnostic_profile' => json_encode($this->diagnosticProfile),
                ],
            ]);

            $this->recordProfileInsight($userId, $moduleModel ?? Module::find($this->moduleId));
        }
    }

    /**
     * Additive to the pivot JSON write above — records the same profile into the
     * queryable user_profile_insights model and generates the first next-step task.
     * Delegates to NextStepService so the guest-claim path (RegisteredUserController)
     * can produce the exact same insight/next-step records for a guest who signs up.
     */
    private function recordProfileInsight(int $userId, ?Module $moduleModel): void
    {
        $insight = app(NextStepService::class)->recordInsightAndGenerateInitialStep($userId, $moduleModel, $this->diagnosticProfile);

        if ($moduleModel) {
            app(RoadmapService::class)->persistStagesForUser($userId, $moduleModel, $this->diagnosticProfile, $this->surveyAnswers, $insight?->id);
        }
    }

    /**
     * Lightweight engagement tracking — one row per (module, user) or (module, guest session),
     * reset to in-progress on every fresh/retake start. Not a full attempt history, just
     * "is anyone starting/finishing this" visibility for the admin stats page.
     *
     * The created/updated row's own id is cached on $diagnosticAttemptId (a plain Livewire
     * public property) so every later write during this attempt (recordAttemptProgress,
     * recordAttemptCompleted) updates by primary key instead of re-resolving "which row is
     * this" via attemptIdentity() on every request. That re-resolution turned out to be
     * unreliable in practice — session()->getId() for a guest does not reliably resolve back to
     * the same row on a later Livewire request, which silently broke progress tracking (always
     * stuck at question 1) and, worse, silently broke completion tracking too: the old
     * recordAttemptCompleted() fell back to *creating a second row* stamped with both
     * started_at and completed_at set to "now" when its lookup failed, which looked like a
     * genuine multi-minute completed attempt but was actually a same-second artifact (confirmed
     * in production data — two "completed" rows with a 21–23 second start-to-completion gap,
     * far too fast for a real run). Keying off the row's own id sidesteps the lookup entirely.
     */
    private function recordAttemptStarted(Module $module): void
    {
        $attempt = DiagnosticAttempt::updateOrCreate(
            $this->attemptIdentity($module->id),
            [
                'subject_id'           => $module->subject_id,
                'started_at'           => now(),
                'completed_at'         => null,
                // Reset explicitly (not just left stale from a prior attempt) — updateOrCreate only
                // touches the keys listed here, so a retake that abandons earlier than a previous
                // attempt did would otherwise keep showing the old, further-along progress.
                'last_question_index'  => 0,
                'total_questions'      => $module->questions()->count(),
            ]
        );

        $this->diagnosticAttemptId = $attempt->id;
    }

    /**
     * Updates how far into the quiz this attempt has gotten — called on every question
     * transition, not just at start/completion, so an attempt that's abandoned mid-quiz still
     * durably records exactly which question the user was on. Updates by primary key — see the
     * docblock on recordAttemptStarted() for why an identity re-lookup here doesn't work reliably.
     */
    private function recordAttemptProgress(): void
    {
        if (!$this->diagnosticAttemptId) {
            return;
        }

        DiagnosticAttempt::whereKey($this->diagnosticAttemptId)
            ->update(['last_question_index' => $this->currentIndex]);
    }

    private function recordAttemptCompleted(?Module $module): void
    {
        if ($this->diagnosticAttemptId) {
            $updated = DiagnosticAttempt::whereKey($this->diagnosticAttemptId)
                ->update(['completed_at' => now()]);

            if ($updated) {
                return;
            }
        }

        // Fallback only for the case this component instance never captured an attempt id
        // (e.g. recordAttemptStarted failed earlier) — not the normal path.
        DiagnosticAttempt::create(array_merge($this->attemptIdentity($this->moduleId), [
            'subject_id'   => $module?->subject_id,
            'started_at'   => now(),
            'completed_at' => now(),
        ]));
    }

    private function attemptIdentity(int $moduleId): array
    {
        return $this->guestMode
            ? ['module_id' => $moduleId, 'user_id' => null, 'session_id' => session()->getId()]
            : ['module_id' => $moduleId, 'user_id' => auth()->id()];
    }

    public function render()
    {
        // After a game's own diagnostic the next thing to do is on that game's pages (2026-10-18),
        // not the learning platform's module list: SC2's quizzes, or League's page (2026-12-29).
        $slug = Module::whereKey($this->moduleId)->value('slug');
        $next = match (true) {
            $slug === null => null,
            $slug === config('app.screener_sc2_module_id') => [
                'url' => route('sc2-quiz'),
                'label' => 'Try the StarCraft II quizzes',
                'line' => 'The quizzes are a good place to start: costs, timings and the tech tree, from the game\'s own data.',
            ],
            $slug === config('app.screener_lol_module_id') => [
                'url' => route('lol').'#notify',
                'label' => 'Hear when League opens',
                'line' => 'Game reviews for League are on the way.',
            ],
            default => null,
        };

        return view('livewire.diagnostic-quiz-runner', [
            'next' => $next,
        ]);
    }
}
