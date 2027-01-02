{{-- Two kinds (2027-01-02): a note for yourself goes on the card, an idea for MindCollector goes to us. --}}
<form method="POST" action="{{ route('coach.note') }}" x-data="{ kind: 'note' }">
    @csrf
    <input type="hidden" name="lobby" :value="file ? file.replace('.html','') : ''">
    <input type="hidden" name="kind" :value="kind">
    <div class="flex flex-wrap gap-2" role="group" aria-label="What kind of note">
        <button type="button" class="coach-tab" :class="kind === 'note' && 'on'" :aria-pressed="kind === 'note'" @click="kind = 'note'">My note</button>
        <button type="button" class="coach-tab" :class="kind === 'idea' && 'on'" :aria-pressed="kind === 'idea'" @click="kind = 'idea'">Idea for MindCollector</button>
    </div>
    <label for="note-body" class="block text-[12px] text-ink-subtle mt-2 mb-2"
           x-text="kind === 'note' ? 'It goes on this game\'s card, and only you can see it.' : 'It comes to us, with the game you wrote it on. Tell us what is missing or hard to follow.'">It goes on this game's card, and only you can see it.</label>
    <textarea id="note-body" name="body" rows="3" maxlength="4000" required
              class="form-textarea w-full !text-[13px]"
              :placeholder="kind === 'note' ? 'They opened on the healer every round and we never peeled the first stun…' : 'I wish this page showed…'"
              placeholder="They opened on the healer every round and we never peeled the first stun&hellip;"></textarea>
    <div class="flex items-center gap-3 mt-2">
        <button type="submit" class="btn-primary text-[13px]" x-text="kind === 'note' ? 'Save note' : 'Send idea'">Save note</button>
        @if (session('note_status'))
            <span class="text-[12.5px] text-emerald-300">{{ session('note_status') }}</span>
        @endif
    </div>
</form>
