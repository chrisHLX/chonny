using System.Globalization;

namespace MindCollector.Desktop;

/// <summary>
/// Finds PvP fights in a WoW Forever combat log (2026-11-06). Decisions only, no OBS and no files,
/// so a whole log can be replayed through it (--check-forever).
///
/// **A PvP line** is one between your side and a hostile player-controlled unit: the unit flags say so.
/// Your side is you (AFFILIATION_MINE, 0x1: your own lines carry 0x511 in Forever as in retail, your pet
/// 0x1111) and, out in the open world, your party (AFFILIATION_PARTY, 0x2; 0.6.47). The other side is
/// REACTION_HOSTILE (0x40) with CONTROL_PLAYER (0x100). Mobs are CONTROL_NPC, so questing never makes a
/// fight; a hostile player's pet does, since it is their attack. Party lines count only on map 0 or 1
/// (the Eastern Kingdoms and Kalimdor, the first number of ZONE_CHANGE): in a battleground (489, 529)
/// the whole game is your party's fight, and counting it ran a game into one "fight" of 16 minutes.
///
/// **A fight goes on (0.6.47)** while the next PvP line comes within <see cref="Gap"/> of the last; or
/// within <see cref="SameOpponentGap"/> when it is with someone already in the fight (a rogue
/// restealthing, a bandage, a chase); or at any time while a crowd control between the two sides is
/// still on (<see cref="CrowdControl"/>: a Sap, Polymorph or Blind keeps the fight going however long it
/// lasts, up to <see cref="CcHold"/> after it was put on, since one never taken off in the log, as when
/// you die, must not hold a fight open for ever). Chriso and Cbags, 2026-12-14: "if someone is pollied
/// or blinded and sapped it still counts ... technically they are still in a fight sequence". Measured
/// on Chriso's 65 Forever logs: 158 fights by the 15s rule alone, 117 with these; a three-minute duel
/// with a rogue backstabbing every 12-25s (1 Dec, Tanaris) was six fights and is one.
///
/// **A fight is due to be saved** once nothing has come for SameOpponentGap and no crowd control is on,
/// by this PC's clock, which is the log's clock too.
///
/// **More of a fight after it was saved continues it (0.6.47).** WoW writes a fight to the file when
/// combat ends, and the rest of it only when the next combat ends: out of combat for a moment (a Sap, a
/// Vanish) the first part is written, and the rest may come a minute later. Your own death was written
/// one to five minutes after it happened. Of the 196 clips Chriso's app saved in November, 83 began less
/// than 15s after the one before, 43 of them a "you died" clip of one or two lines. So the last fight
/// handed out is kept: a line that continues it (by the rules above, on the lines' own times) takes it up
/// again, and it is handed out again when it is due, with <see cref="Fight.SavedAs"/> saying which clip to
/// make longer (ForeverRecorder).
/// </summary>
public sealed class FightFinder
{
    public static readonly TimeSpan Gap = TimeSpan.FromSeconds(15);

    /// <summary>The gap allowed when the next line is with someone already in the fight.</summary>
    public static readonly TimeSpan SameOpponentGap = TimeSpan.FromSeconds(45);

    /// <summary>A crowd control holds a fight open at most this long after it was put on.</summary>
    public static readonly TimeSpan CcHold = TimeSpan.FromSeconds(60);

    /// <summary>A stray hit (an area spell tagging someone passing) is one line; a fight is at least this many, or a death.</summary>
    public const int MinLines = 3;

    private const uint Mine = 0x1, Party = 0x2, Hostile = 0x40, PlayerControlled = 0x100, PlayerType = 0x400;

    /// <summary>
    /// Loss of control between players, by the name the log gives the debuff (Forever's names, as seen in
    /// Chriso's logs, and the rest of the vanilla-era kit). Slows and marks are left out on purpose:
    /// Hunter's Mark lasts two minutes and would hold every fight open after it ended.
    /// </summary>
    public static readonly HashSet<string> CrowdControl = new(StringComparer.Ordinal)
    {
        "Sap", "Blind", "Gouge", "Polymorph", "Fear", "Seduction", "Psychic Scream", "Intimidating Shout",
        "Howl of Terror", "Death Coil", "Freezing Trap", "Wyvern Sting", "Scatter Shot", "Scare Beast",
        "Hibernate", "Entangling Roots", "Frost Nova", "Kidney Shot", "Cheap Shot", "Hammer of Justice",
        "Repentance", "Intimidation", "Charge Stun", "Intercept Stun", "Concussion Blow", "Bash", "Pounce",
        "War Stomp", "Silence", "Counterspell - Silenced", "Mind Control", "Banish",
    };

    public sealed class Fight
    {
        public DateTime First;
        public DateTime Last;
        public int Lines;
        public string? Zone;
        /// <summary>When the log last said you entered this zone (ZONE_CHANGE, also written when logging
        /// starts): fights with the same zone and time are one battleground game (0.6.16, grouping).</summary>
        public DateTime? Entered;
        public bool YouDied;
        public DateTime? DiedAt;
        public readonly List<string> Opponents = [];
        public readonly List<string> Killed = [];
        public readonly List<DateTime> KilledAt = [];

        /// <summary>The clip this fight was saved as (ForeverRecorder sets it); null until saved, or when the save failed.</summary>
        public string? SavedAs;

        /// <summary>When more of it came after it was last handed out, and how many lines it had then.</summary>
        public DateTime? ContinuedAt;
        public int LinesBefore;

        /// <summary>Times it has been handed out to be saved: more than once means it went on after a save.</summary>
        public int Handed;

        public bool Counts => Lines >= MinLines || YouDied || Killed.Count > 0;

        public string Title()
        {
            var who = Opponents.Count == 0 ? "a player" : string.Join(", ", Opponents.Take(3).Select(Short)) + (Opponents.Count > 3 ? $" +{Opponents.Count - 3}" : "");
            var how = YouDied ? " (you died)" : Killed.Count > 0 ? $" (killed {string.Join(", ", Killed.Take(3).Select(Short))})" : "";
            return $"vs {who}{how}";
        }

        /// <summary>
        /// Only the part since it was taken up again, as a fight of its own: its clip could not be made
        /// longer (the start is no longer in OBS's buffer, or the clip was trimmed or is in use), so the rest
        /// is saved as the next clip instead, with only the deaths it holds.
        /// </summary>
        public void KeepOnlyContinuation()
        {
            if (ContinuedAt is not { } from) return;
            First = from;
            Lines = Math.Max(1, Lines - LinesBefore);
            for (var i = Killed.Count - 1; i >= 0; i--)
                if (KilledAt[i] < from) { Killed.RemoveAt(i); KilledAt.RemoveAt(i); }
            if (DiedAt is { } died && died < from) { YouDied = false; DiedAt = null; }
            SavedAs = null;
            ContinuedAt = null;
            LinesBefore = 0;
        }

        /// <summary>A copy as it is now, for a cut that runs later while the fight itself may go on.</summary>
        public Fight Snapshot()
        {
            var f = new Fight
            {
                First = First, Last = Last, Lines = Lines, Zone = Zone, Entered = Entered, YouDied = YouDied, DiedAt = DiedAt,
                SavedAs = SavedAs, ContinuedAt = ContinuedAt, LinesBefore = LinesBefore, Handed = Handed,
            };
            f.Opponents.AddRange(Opponents);
            f.Killed.AddRange(Killed);
            f.KilledAt.AddRange(KilledAt);
            return f;
        }

        /// <summary>"Rick-Shotz-PvP-US" to "Rick-Shotz": Forever names are Name-Surname, then the realm.</summary>
        public static string Short(string name)
        {
            var parts = name.Split('-');
            return parts.Length >= 3 ? string.Join('-', parts.Take(parts.Length - 2)) : name;
        }
    }

    private Fight? _current;
    private Fight? _last;   // the last fight handed out: more of it may still come
    private string? _zone;
    private DateTime? _entered;
    private bool _world;
    private readonly Dictionary<(string Src, string Dst, string Spell), DateTime> _cc = [];

    public Fight? Current => _current;

    /// <summary>Reads one line. Returns a fight that this line showed to be over (a PvP line that doesn't continue it), else null.</summary>
    public Fight? Feed(string line)
    {
        var sep = line.IndexOf("  ", StringComparison.Ordinal);
        if (sep < 0 || GameTrigger.LineTime(line) is not { } t) return null;
        var body = line.AsSpan(sep + 2);

        if (body.StartsWith("ZONE_CHANGE,"))
        {
            var f = line[(sep + 2)..].Split(',');
            var zone = f.Length > 2 ? f[2].Trim('"') : null;
            // Logging switched off and on again in town writes the zone again: the same zone keeps its time.
            if (zone != _zone) _entered = t;
            _zone = zone;
            _world = f.Length > 1 && f[1] is "0" or "1";
            return null;
        }

        // EVENT,srcGUID,"srcName",srcFlags,srcRaidFlags,dstGUID,"dstName",dstFlags,dstRaidFlags,...
        var fields = line[(sep + 2)..].Split(',', 10);
        if (fields.Length < 9) return null;
        if (!TryFlags(fields[3], out var src) || !TryFlags(fields[7], out var dst)) return null;

        if (fields[0] == "UNIT_DIED" || fields[0] == "UNIT_DESTROYED")
        {
            var you = (dst & Mine) != 0 && (dst & PlayerType) != 0;
            var name = Name(fields[6]);
            var them = !you && (dst & Hostile) != 0 && (dst & PlayerType) != 0;
            // the fight going on, or the one just saved when this death was written after it (WoW writes your
            // death late: it is that fight's end, not a fight of its own)
            var fight = _current is { } c && t - c.Last <= Gap ? c
                : _current == null && _last is { } l && t - l.Last <= Gap && (you || l.Opponents.Contains(name)) ? TakeUp(t) : null;
            if (fight == null) return null;
            if (you) { fight.YouDied = true; fight.DiedAt = t; fight.Last = t; }
            else if (them && fight.Opponents.Contains(name)) { fight.Killed.Add(name); fight.KilledAt.Add(t); fight.Last = t; }
            return null;
        }

        string? opponent;
        if (Ours(src) && IsHostilePlayer(dst)) opponent = (dst & PlayerType) != 0 ? Name(fields[6]) : null;
        else if (IsHostilePlayer(src) && Ours(dst)) opponent = (src & PlayerType) != 0 ? Name(fields[2]) : null;
        else return null;

        Fight? finished = null;
        if (_current != null && !GoesOn(_current, t, opponent)) finished = Hand();
        if (_current == null && _last != null && GoesOn(_last, t, opponent)) TakeUp(t);
        _current ??= new Fight { First = t, Zone = _zone, Entered = _entered };
        _current.Last = t;
        _current.Lines++;
        if (opponent != null && !_current.Opponents.Contains(opponent)) _current.Opponents.Add(opponent);
        // after deciding: a crowd control holds the fight open from the line after it on
        TrackCrowdControl(fields, t);
        return finished;
    }

    /// <summary>The fight nothing has continued for SameOpponentGap, with no crowd control on: over, to be saved. Taken once (until more of it comes).</summary>
    public Fight? Due(DateTime now)
    {
        if (_current == null || now - _current.Last <= SameOpponentGap || CrowdControlOn(now)) return null;
        return Hand();
    }

    /// <summary>Whether a line at <paramref name="t"/> with <paramref name="opponent"/> is still this fight.</summary>
    private bool GoesOn(Fight fight, DateTime t, string? opponent)
    {
        var quiet = t - fight.Last;
        if (quiet <= Gap) return true;
        if (opponent != null && quiet <= SameOpponentGap && fight.Opponents.Contains(opponent)) return true;
        return CrowdControlOn(t);
    }

    private Fight? Hand()
    {
        var f = _current!;
        _current = null;
        if (!f.Counts) return null;
        f.Handed++;
        _last = f;
        return f;
    }

    private Fight TakeUp(DateTime t)
    {
        _current = _last!;
        _last = null;
        _current.ContinuedAt = t;
        _current.LinesBefore = _current.Lines;
        return _current;
    }

    private void TrackCrowdControl(string[] fields, DateTime t)
    {
        if (!fields[0].StartsWith("SPELL_AURA_", StringComparison.Ordinal) || fields.Length < 10) return;
        // spellId,"name",school,BUFF|DEBUFF,...
        var spell = fields[9].Split(',', 5);
        if (spell.Length < 4 || spell[3] != "DEBUFF" || !CrowdControl.Contains(spell[1].Trim('"'))) return;
        var key = (fields[1], fields[5], spell[0]);
        switch (fields[0])
        {
            case "SPELL_AURA_APPLIED" or "SPELL_AURA_REFRESH" or "SPELL_AURA_APPLIED_DOSE": _cc[key] = t; break;
            case "SPELL_AURA_REMOVED" or "SPELL_AURA_BROKEN" or "SPELL_AURA_BROKEN_SPELL": _cc.Remove(key); break;
        }
    }

    private bool CrowdControlOn(DateTime t)
    {
        foreach (var (key, at) in _cc.ToList())
            if (t - at > CcHold) _cc.Remove(key);
        return _cc.Count > 0;
    }

    private bool Ours(uint flags) => (flags & Mine) != 0 || (_world && (flags & Party) != 0);

    private static bool IsHostilePlayer(uint flags) => (flags & Hostile) != 0 && (flags & PlayerControlled) != 0;

    private static bool TryFlags(string s, out uint flags) =>
        uint.TryParse(s.StartsWith("0x", StringComparison.OrdinalIgnoreCase) ? s[2..] : "", NumberStyles.HexNumber, CultureInfo.InvariantCulture, out flags);

    private static string Name(string quoted) => quoted.Trim('"');
}
