using System.Globalization;
using System.Net;

namespace MindCollector.Desktop;

/// <summary>
/// The WoW Forever side of the app (2026-11-06): its own pages, beside retail's, picked with the
/// switch at the top of the menu. Everything here comes from the fight clips in the videos folder and
/// their timing files (ForeverRecorder); nothing is sent to the website yet.
/// </summary>
internal static class ForeverPages
{
    /// <summary>What the Forever side is watching, and how many fights it holds: shown when no fight is open.</summary>
    public static string Overview(AppSettings settings, ForeverRecorder recorder, IReadOnlyList<VideoEntry> fights)
    {
        var rows = new List<(string Label, string Value, bool Good)>
        {
            ("Saving fights", settings.RecordForever ? "On" : "Off: turn it on in Settings > WoW Forever", settings.RecordForever),
            ("WoW Forever", ForeverRecorder.ForeverRunning() ? "Open" : "Not running", ForeverRecorder.ForeverRunning()),
        };
        if (settings.RecordForever && ForeverRecorder.ForeverRunning())
            rows.Add(("OBS", recorder.Ready
                ? $"Holding the last {recorder.HeldSeconds / 60} minutes"
                : recorder.Problem ?? "Starting…", recorder.Ready));
        rows.Add(("Logs", settings.ForeverLogsDir ?? "Not found yet", settings.ForeverLogsDir != null));

        var table = string.Join("", rows.Select(r =>
            $"<tr><td>{H(r.Label)}</td><td class=\"{(r.Good ? "ok" : "no")}\">{H(r.Value)}</td></tr>"));
        var last = fights.FirstOrDefault();
        var summary = fights.Count == 0
            ? "No fights saved yet."
            : $"{fights.Count} fight{(fights.Count == 1 ? "" : "s")} saved, the last {FoughtAt(last!).ToString("ddd d MMM, HH:mm", CultureInfo.InvariantCulture)}. Pick one on the left.";
        var button = settings.RecordForever ? "" : "<p><a class=\"btn gold\" href=\"mc-app://settings\">Open Settings</a></p>";

        return Wrap("WoW Forever", "Your PvP fights", $"""
            <p class="muted">{H(summary)}</p>
            <table>{table}</table>
            {button}
            <h2>How it works</h2>
            <p>While Forever is open, OBS keeps the last few minutes of video. When a fight against another player ends, the app keeps a little before your first hit through to a few seconds after the last one, and saves it here. Duels and world PvP both count; fights with mobs don't.</p>
            <p>A fight keeps going through short breaks: while someone on either side is sapped, sheeped, blinded or feared, and for up to 45 seconds when the same player comes back (a restealth, a bandage, a chase). Out in the world your party's fights count too. A clip appears about a minute after the fight ends.</p>
            <p>WoW writes a fight to its log late, sometimes only after the next one. When more of a fight turns up after its clip was saved, the clip is made longer rather than a new one started.</p>
            """);
    }

    /// <summary>One player you've fought: every fight with them, newest first, each opening its clip.</summary>
    public static string Opponent(string name, IReadOnlyList<VideoEntry> fights)
    {
        var kills = fights.Count(v => v.Fight!.Killed.Contains(name));
        var deaths = fights.Count(v => v.Fight!.YouDied);
        var list = FightList(fights, withZone: true);
        var tally = $"{fights.Count} fight{(fights.Count == 1 ? "" : "s")} · you killed them {kills} time{(kills == 1 ? "" : "s")} · you died {deaths} time{(deaths == 1 ? "" : "s")}";
        return Wrap("WoW Forever · player", FightFinder.Fight.Short(name), $"""
            <p class="muted">{H(tally)}</p>
            <div class="list">{list}</div>
            """);
    }

    private static string FightList(IEnumerable<VideoEntry> fights, bool withZone, bool numbered = false) => string.Join("", fights.Select((v, i) =>
    {
        var f = v.Fight!;
        var facts = new List<string> { FoughtAt(v).ToString(withZone ? "ddd d MMM, HH:mm" : "HH:mm:ss", CultureInfo.InvariantCulture) };
        if (v.Length is { } l) facts.Add(VideoLibrary.Duration(l));
        if (withZone && !string.IsNullOrEmpty(f.Zone)) facts.Add(f.Zone);
        var badge = f.Outcome is { } o ? $"<span class=\"badge {(o.Tone > 0 ? "won" : o.Tone < 0 ? "lost" : "")}\">{H(o.Text)}</span>" : "";
        // a clip's own name and star (ClipTools, 0.6.36), the app's name kept beside the facts
        if (v.Custom != null) facts.Insert(0, f.Title);
        var star = v.Starred ? "<span class=\"star\" title=\"Starred\">★</span>" : "";
        // a game's fights numbered in the order fought (0.6.47), as the clip's own page counts them
        var number = numbered ? $"<span class=\"num\">{i + 1}</span>" : "";
        return $"<a class=\"row\" href=\"mc-app://video/{VideoLibrary.Url(v.Name)}\">{number}<span class=\"what\">{star}<b>{H(v.Custom ?? f.Title)}</b><br><span class=\"muted\">{H(string.Join(" · ", facts))}</span></span>{badge}</a>";
    }));

    /// <summary>
    /// The fights of one battleground game, arena or stretch in one zone (0.6.16, Chriso after his first
    /// Arathi Basin made 21 clips: "if all the vids are from one BG have them grouped"). Fights belong
    /// together when they're in the same zone entered at the same time (the log's ZONE_CHANGE, kept by
    /// FightFinder); clips from before that was kept are put together when no more than
    /// <see cref="GroupGap"/> apart in the same zone. Newest group first, each in the order fought.
    /// </summary>
    public static List<List<VideoEntry>> Groups(IEnumerable<VideoEntry> fights)
    {
        var groups = new List<List<VideoEntry>>();
        var folders = new Dictionary<string, List<VideoEntry>>(StringComparer.OrdinalIgnoreCase);
        foreach (var v in fights.Where(v => v.Fight != null).OrderBy(FoughtAt))
        {
            // since 0.6.19 each game has its folder, which is the group
            if (Path.GetDirectoryName(v.Name) is { Length: > 0 } folder)
            {
                if (folders.TryGetValue(folder, out var g)) g.Add(v);
                else { folders[folder] = [v]; groups.Add(folders[folder]); }
                continue;
            }
            var last = groups.Count > 0 && Path.GetDirectoryName(groups[^1][0].Name) is not { Length: > 0 } ? groups[^1] : null;
            var prev = last?[^1].Fight;
            var f = v.Fight!;
            if (prev != null && SameGame(prev.Zone, prev.Entered, prev.Last, f.Zone, f.Entered, f.First)) last!.Add(v); else groups.Add([v]);
        }
        groups.Reverse();
        return groups;
    }

    /// <summary>Two fights in a row are one game: the same zone, entered at the same time (or, unknown, no more than GroupGap apart).</summary>
    public static bool SameGame(string? zone, DateTime? entered, DateTime last, string? nextZone, DateTime? nextEntered, DateTime nextFirst) =>
        !string.IsNullOrEmpty(nextZone) && zone == nextZone
        && (entered is { } a && nextEntered is { } b ? a == b : nextFirst - last <= GroupGap);

    /// <summary>"Forever 2026-11-13 00-34 Arathi Basin": a game's folder, named for its first fight.</summary>
    public static string FolderName(DateTime first, string? zone)
    {
        var safe = string.Concat((zone is { Length: > 0 } ? zone : "Fights").Select(c => Path.GetInvalidFileNameChars().Contains(c) ? '-' : c)).Trim();
        return $"{VideoLibrary.ForeverFolderPrefix}{first:yyyy-MM-dd HH-mm} {safe}";
    }

    public static readonly TimeSpan GroupGap = TimeSpan.FromMinutes(10);

    /// <summary>"3 kills · died 5 times" over a group of fights: kills are players you killed, deaths fights you died in.</summary>
    public static (int Kills, int Deaths) Tally(IEnumerable<VideoEntry> fights) =>
        (fights.Sum(v => v.Fight!.Killed.Count), fights.Count(v => v.Fight!.YouDied));

    /// <summary>
    /// A Forever game's page: its fights, with Rename and Delete game (0.6.51, ClipTools.GameSnippet).
    /// <paramref name="tool"/> opens "rename" or "delete" at once; <paramref name="toast"/> is said as it opens.
    /// </summary>
    public static string Group(IReadOnlyList<VideoEntry> fights, string? tool = null, string? toast = null)
    {
        var first = fights[0];
        var zone = first.Fight!.Zone is { Length: > 0 } z ? z : "Fights";
        var custom = fights.Select(v => v.GameTitle).FirstOrDefault(t => t != null);
        var (kills, deaths) = Tally(fights);
        var start = FoughtAt(first);
        var end = fights[^1].Fight!.Last;
        var tally = $"{start.ToString("ddd d MMM, HH:mm", CultureInfo.InvariantCulture)} to {end.ToString("HH:mm", CultureInfo.InvariantCulture)} · "
            + $"{fights.Count} fights · {kills} kill{(kills == 1 ? "" : "s")} · died {deaths} time{(deaths == 1 ? "" : "s")}";
        return Wrap("WoW Forever · one game", custom ?? zone, $"""
            <div id="mc-orig" class="muted"{(custom == null ? " style=\"display:none\"" : "")}>{H(zone)}</div>
            <p class="muted">{H(tally)}</p>
            <div id="mc-game-actions" style="margin:10px 0 0 -6px"></div>
            <div class="list">{FightList(fights, withZone: false, numbered: true)}</div>
            {ClipTools.GameSnippet(first.Name, custom, zone, fights.Count, fights.Sum(v => v.Bytes) / 1048576.0, tool, toast)}
            """);
    }

    /// <summary>When the fight began: its first hit, not the clip's start a minute before it.</summary>
    public static DateTime FoughtAt(VideoEntry v) => v.Fight?.First ?? v.Started;

    internal static string H(string s) => WebUtility.HtmlEncode(s);

    internal static string Wrap(string eyebrow, string title, string body) => $$$"""
        <!doctype html><html><head><meta charset="utf-8"><style>
        html,body{margin:0;background:#121212;color:#fff;font-family:'Segoe UI',Arial,sans-serif}
        .wrap{padding:24px 28px;max-width:860px}
        .eyebrow{color:#C8952C;font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase}
        h1{font-size:26px;font-weight:800;letter-spacing:-.02em;margin:6px 0 4px}
        h2{font-size:16px;font-weight:700;margin:28px 0 6px}
        p{font-size:14px;line-height:1.55;color:#E6E6E6;margin:8px 0}
        .muted{color:#B3B3B3;font-size:13.5px}
        table{border-collapse:collapse;margin-top:12px;font-size:14px}
        td{padding:7px 18px 7px 0;vertical-align:top}
        td:first-child{color:#B3B3B3;white-space:nowrap}
        td.ok{color:#86EFAC}td.no{color:#FCA5A5}
        .btn{display:inline-block;border-radius:999px;padding:8px 14px;font-weight:700;font-size:13px;background:#2A2A2A;color:#fff;text-decoration:none}
        .btn.gold{background:#C8952C;color:#000}.btn.gold:hover{background:#E8B84B}
        .list{margin-top:14px;display:flex;flex-direction:column;gap:6px}
        .row{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:10px 14px;background:#181818;border-radius:8px;color:#fff;text-decoration:none;font-size:14px;line-height:1.45}
        .row:hover{background:#242424}
        .row .what{flex:1}
        .num{min-width:26px;height:26px;border-radius:999px;background:#2A2A2A;color:#E6E6E6;font-weight:700;font-size:13px;display:flex;align-items:center;justify-content:center;font-variant-numeric:tabular-nums}
        .badge{border-radius:999px;padding:3px 10px;font-size:12px;font-weight:700;background:#2A2A2A;color:#B3B3B3;white-space:nowrap}
        .badge.won{background:#163420;color:#86EFAC}.badge.lost{background:#3E181A;color:#FCA5A5}
        .star{color:#C8952C;margin-right:6px}
        </style></head><body><div class="wrap">
        <div class="eyebrow">{{{H(eyebrow)}}}</div>
        <h1>{{{H(title)}}}</h1>
        {{{body}}}
        </div></body></html>
        """;
}
