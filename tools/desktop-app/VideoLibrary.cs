using System.Globalization;
using System.Net;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace MindCollector.Desktop;

/// <summary>One video in the videos folder, with what its timing file says (Recorder.WriteSidecar), if it has one.</summary>
public sealed record VideoEntry(string Name, DateTime Started, DateTime? Stopped, string? Bracket, IReadOnlyList<DateTime> Rounds, long Bytes, string? YouTubeId = null, ForeverFight? Fight = null, string? Custom = null, bool Starred = false, string? GameTitle = null)
{
    // Custom: the name the player gave it (ClipTools, 0.6.36), else null; Starred: kept as a favourite.
    // GameTitle: the name the player gave the Forever game it's in (0.6.51), kept in each of its clips.
    public TimeSpan? Length => Stopped is { } s && s > Started ? s - Started : null;

    /// <summary>A WoW Forever fight's clip (ForeverRecorder): shown on the Forever side of the app, never under retail's Videos.</summary>
    public bool IsForever => Fight != null || Bracket?.StartsWith("Forever", StringComparison.Ordinal) == true;
}

/// <summary>
/// Where a Forever clip sits in its game (0.6.47, Chriso: "hard to tell which vid is what in the sequence"):
/// its number, the clips either side, and the game's first clip, which opens the game's page.
/// </summary>
public sealed record FightPlace(int Number, int Count, string? Previous, string? Next, string GameFirst, string Zone);

/// <summary>What a Forever clip's timing file says of its fight. Names are as the log has them, realm and all.</summary>
public sealed record ForeverFight(DateTime First, DateTime Last, string? Zone, IReadOnlyList<string> Opponents, IReadOnlyList<string> Killed, bool YouDied, DateTime? Entered = null, string? Log = null)
{
    // Log: the combat log file it was read from, by name (ForeverLogKeeper puts the game's lines in its folder).
    /// <summary>"vs Grish-Naz", "vs A, B, C +2".</summary>
    public string Title => Opponents.Count == 0 ? "vs a player"
        : "vs " + string.Join(", ", Opponents.Take(3).Select(FightFinder.Fight.Short)) + (Opponents.Count > 3 ? $" +{Opponents.Count - 3}" : "");

    /// <summary>The badge: who died. Null when nobody did.</summary>
    public (string Text, int Tone)? Outcome => YouDied && Killed.Count > 0 ? ("Trade", 0) : YouDied ? ("Died", -1) : Killed.Count > 0 ? ("Kill", 1) : null;
}

/// <summary>
/// The Videos tab (2026-10-25): the recordings in the videos folder, played in the window. WebView2
/// serves the folder under a made-up host (SetVirtualHostNameToFolderMapping), so the page plays a
/// video from disk without a file:/// address and without copying it. A video the app recorded
/// carries its round starts, so the page has a button per round, and the video is matched to its
/// game on the website by round 1's start (the index's playedAt is that START cut to the second).
/// </summary>
internal static class VideoLibrary
{
    public const string Host = "videos.mindcollector.invalid";

    private static readonly string[] Kinds = [".mp4", ".mkv", ".mov", ".webm"];

    public static bool IsVideo(string path) => Kinds.Contains(Path.GetExtension(path), StringComparer.OrdinalIgnoreCase);

    /// <summary>
    /// A WoW Forever game's folder in the videos folder (0.6.19, Chriso: "so when I want to delete
    /// something I can just delete the whole folder"): "Forever 2026-11-13 00-34 Arathi Basin".
    /// </summary>
    public const string ForeverFolderPrefix = "Forever ";

    /// <summary>
    /// The videos in the folder and in its Forever game folders. A video's Name is its path inside the
    /// videos folder ("Forever 2026-11-13 00-34 Arathi Basin\Forever 2026-11-13 00-34-12.mp4" in one),
    /// so everything that joins it to the folder finds it. A deleted folder is simply gone next time.
    /// </summary>
    public static List<VideoEntry> Load(string dir)
    {
        var list = new List<VideoEntry>();
        if (!Directory.Exists(dir)) return list;
        var paths = Directory.EnumerateFiles(dir).ToList();
        try
        {
            foreach (var sub in Directory.EnumerateDirectories(dir, ForeverFolderPrefix + "*"))
                paths.AddRange(Directory.EnumerateFiles(sub));
        }
        catch { /* a folder deleted while being read: it's gone next time */ }
        foreach (var path in paths)
        {
            if (!Kinds.Contains(Path.GetExtension(path), StringComparer.OrdinalIgnoreCase)) continue;
            try
            {
                var info = new FileInfo(path);
                DateTime started = info.CreationTime;
                DateTime? stopped = null;
                string? bracket = null;
                string? youtube = null;
                ForeverFight? fight = null;
                string? custom = null;
                string? gameTitle = null;
                var starred = false;
                var rounds = new List<DateTime>();
                var sidecar = path + Recorder.SidecarSuffix;
                if (File.Exists(sidecar))
                {
                    using var doc = JsonDocument.Parse(File.ReadAllText(sidecar));
                    var r = doc.RootElement;
                    if (Clock(r, "recordingStarted") is { } s) started = s;
                    stopped = Clock(r, "recordingStopped");
                    bracket = r.TryGetProperty("bracket", out var b) ? b.GetString() : null;
                    custom = r.TryGetProperty("title", out var ti) && ti.ValueKind == JsonValueKind.String && ti.GetString() is { Length: > 0 } name ? name : null;
                    starred = r.TryGetProperty("starred", out var st) && st.ValueKind == JsonValueKind.True;
                    gameTitle = r.TryGetProperty("gameTitle", out var gt) && gt.ValueKind == JsonValueKind.String && gt.GetString() is { Length: > 0 } game ? game : null;
                    youtube = r.TryGetProperty("youtube", out var y) && y.ValueKind == JsonValueKind.Object && y.TryGetProperty("id", out var yid) ? yid.GetString() : null;
                    if (r.TryGetProperty("rounds", out var rs) && rs.ValueKind == JsonValueKind.Array)
                        foreach (var x in rs.EnumerateArray())
                            if (DateTime.TryParse(x.GetString(), CultureInfo.InvariantCulture, DateTimeStyles.None, out var t)) rounds.Add(t);
                    if (r.TryGetProperty("fight", out var f) && f.ValueKind == JsonValueKind.Object && Clock(f, "first") is { } first)
                        fight = new ForeverFight(first, Clock(f, "last") ?? first, f.TryGetProperty("zone", out var z) ? z.GetString() : null,
                            Names(f, "opponents"), Names(f, "killed"), f.TryGetProperty("youDied", out var d) && d.ValueKind == JsonValueKind.True,
                            Clock(f, "entered"), r.TryGetProperty("log", out var lg) && lg.ValueKind == JsonValueKind.String ? lg.GetString() : null);
                }
                list.Add(new VideoEntry(Path.GetRelativePath(dir, path), started, stopped, bracket, rounds, info.Length, youtube, fight, custom, starred, gameTitle));
            }
            catch { /* a video still being written, or a broken timing file: leave it out this time */ }
        }
        return list.OrderByDescending(v => v.Started).ToList();
    }

    /// <summary>
    /// Notes in the video's timing file that it is on YouTube (2026-10-26), so it is never uploaded
    /// twice and the list can say so. A video with no timing file gets one holding only this.
    /// </summary>
    public static void MarkUploaded(string dir, string name, string id, string privacy)
    {
        var sidecar = Path.Combine(dir, name) + Recorder.SidecarSuffix;
        var node = File.Exists(sidecar) ? System.Text.Json.Nodes.JsonNode.Parse(File.ReadAllText(sidecar)) as System.Text.Json.Nodes.JsonObject ?? new() : new();
        node["youtube"] = new System.Text.Json.Nodes.JsonObject
        {
            ["id"] = id,
            ["privacy"] = privacy,
            ["at"] = DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss", CultureInfo.InvariantCulture),
        };
        File.WriteAllText(sidecar, node.ToJsonString(new JsonSerializerOptions { WriteIndented = true }));
    }

    /// <summary>The video whose round 1 started at playedAt (the START line, cut to the second).</summary>
    public static VideoEntry? ForGame(IEnumerable<VideoEntry> videos, string playedAt)
    {
        if (!DateTime.TryParse(playedAt, CultureInfo.InvariantCulture, DateTimeStyles.None, out var at)) return null;
        return videos.FirstOrDefault(v => v.Rounds.Count > 0 && (v.Rounds[0] - at).TotalSeconds is >= -1 and < 2);
    }

    private static DateTime? Clock(JsonElement e, string name) =>
        e.TryGetProperty(name, out var p) && DateTime.TryParse(p.GetString(), CultureInfo.InvariantCulture, DateTimeStyles.None, out var t) ? t : null;

    private static List<string> Names(JsonElement e, string name) =>
        e.TryGetProperty(name, out var a) && a.ValueKind == JsonValueKind.Array
            ? a.EnumerateArray().Select(x => x.GetString()).OfType<string>().ToList()
            : [];

    /// <summary>A video's path inside the folder as a web address: each part escaped, joined by "/".</summary>
    public static string Url(string name) => string.Join("/", name.Split('\\', '/').Select(Uri.EscapeDataString));

    /// <summary>
    /// The address a page plays the video from, with the file's size on it (0.6.37). The window keeps
    /// what it has played in its cache by address, and the folder mapping says nothing when a file
    /// changes: after a trim it went on serving the old clip's bytes for the new file, and the player
    /// gave "MEDIA_ELEMENT_ERROR: Format error" (2026-11-25, a 2:07 Arathi Basin clip trimmed to 1:54;
    /// `--swap-test` shows the old length served after a swap and the new one with a query).
    /// </summary>
    public static string Src(VideoEntry v) => $"https://{Host}/{Url(v.Name)}?v={v.Bytes:x}";

    /// <summary>
    /// The website's Watch page names the video without a size (CoachPagesController::VIDEO_HOST):
    /// the same query is put on it here, whether the address is written plainly or JSON-escaped.
    /// </summary>
    public static string WithSrc(string html, VideoEntry v)
    {
        var name = Regex.Escape(Url(v.Name)).Replace("/", @"\\?/");
        return Regex.Replace(html, @"(https:\\?/\\?/" + Regex.Escape(Host) + @"\\?/" + name + ")(?=[\"'<\\s\\\\])", m => m.Groups[1].Value + $"?v={v.Bytes:x}");
    }

    /// <summary>The video's full path, or null when the name would lead outside the videos folder.</summary>
    public static string? FullPath(string dir, string name)
    {
        var full = Path.GetFullPath(Path.Combine(dir, name));
        var root = Path.GetFullPath(dir).TrimEnd('\\') + "\\";
        return full.StartsWith(root, StringComparison.OrdinalIgnoreCase) ? full : null;
    }

    /// <summary>A step to the clip before or after in its game; greyed out at either end.</summary>
    private static string Step(string? name, string label) => name == null
        ? $"<span class=\"btn off\">{label}</span>"
        : $"<a class=\"btn\" href=\"mc-app://video/{Url(name)}\">{label}</a>";

    public static string Duration(TimeSpan t) => t.TotalHours >= 1 ? t.ToString(@"h\:mm\:ss") : t.ToString(@"m\:ss");

    /// <summary>
    /// The player: the video, a button per round, the clip's own buttons (star, rename, trim, delete:
    /// ClipTools, 0.6.36), and the way to its game and its file. <paramref name="original"/> is the name
    /// the app gives it; the player's own name, when it has one, shows instead, with the original under it.
    /// <paramref name="tool"/> opens rename, trim or delete as the page loads (from the list's menu);
    /// <paramref name="toast"/> says what just happened (a trim, say).
    /// </summary>
    public static string Page(VideoEntry v, string original, string? lobby, string? tool = null, string? toast = null, FightPlace? place = null)
    {
        var eyebrow = !v.IsForever ? "Video" : place is { } p ? $"WoW Forever · {p.Zone} · fight {p.Number} of {p.Count}" : "WoW Forever · PvP fight";
        var steps = place is not { } at ? "" :
            $"<div class=\"steps\">{Step(at.Previous, at.Previous == null ? "&larr; Previous" : "&larr; Fight " + (at.Number - 1))}"
            + $"<a class=\"btn\" href=\"mc-app://fightgame/{Url(at.GameFirst)}\">All {at.Count} fights</a>"
            + $"{Step(at.Next, at.Next == null ? "Next &rarr;" : "Fight " + (at.Number + 1) + " &rarr;")}</div>";
        var src = Src(v);
        var title = v.Custom ?? original;
        var buttons = string.Join("", v.Rounds.Select((r, i) =>
        {
            var raw = (r - v.Started).TotalSeconds;
            // a round trimmed off the clip has no button (a fight that began just before the clip still starts it at 0:00)
            if (raw < -5 || (v.Length is { } len && raw > len.TotalSeconds)) return "";
            var at = Math.Max(0, raw);
            var label = v.IsForever ? "Fight starts"
                : v.Rounds.Count > 1 ? $"Round {i + 1}" : "Gates open";
            return $"<button data-t=\"{at.ToString("0.##", CultureInfo.InvariantCulture)}\">{label} <span>{Duration(TimeSpan.FromSeconds(at))}</span></button>";
        }));
        var facts = new List<string> { (v.Fight?.First ?? v.Started).ToString("ddd d MMM, HH:mm", CultureInfo.InvariantCulture) };
        if (v.Length is { } len) facts.Add(Duration(len));
        facts.Add($"{v.Bytes / (1024.0 * 1024):0} MB");
        var game = lobby == null ? "" : $"<a class=\"btn gold\" href=\"mc-app://game/{lobby}\">Open this game</a>";

        return $$$"""
            <!doctype html><html><head><meta charset="utf-8"><style>
            html,body{margin:0;background:#121212;color:#fff;font-family:'Segoe UI',Arial,sans-serif}
            .wrap{padding:24px 28px;max-width:1180px}
            .eyebrow{color:#C8952C;font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase}
            h1{font-size:26px;font-weight:800;letter-spacing:-.02em;margin:6px 0 2px}
            .muted{color:#B3B3B3;font-size:13.5px;margin-bottom:16px}
            .orig{color:#6A6A6A;font-size:13px;margin:0 0 4px}
            video{display:block;width:100%;max-height:68vh;background:#000;border-radius:8px}
            .bar{display:flex;gap:8px;flex-wrap:wrap;margin-top:14px;align-items:center}
            button,.btn{border:0;border-radius:999px;padding:8px 14px;font-weight:700;font-size:13px;cursor:pointer;background:#2A2A2A;color:#fff;text-decoration:none;font-family:inherit}
            button:hover,.btn:hover{background:#3E3E3E}
            button span{color:#B3B3B3;font-weight:400;margin-left:4px;font-variant-numeric:tabular-nums}
            .btn.gold{background:#C8952C;color:#000}.btn.gold:hover{background:#E8B84B}
            .gap{flex:1}
            .steps{display:flex;gap:8px;margin:0 0 12px}.steps .off{opacity:.35;pointer-events:none}
            .err{display:none;margin-top:14px;padding:12px 14px;background:#181818;border-radius:8px;color:#B3B3B3;font-size:13.5px}
            </style></head><body><div class="wrap">
            <div class="eyebrow">{{{WebUtility.HtmlEncode(eyebrow)}}}</div>
            <h1 id="mc-title">{{{WebUtility.HtmlEncode(title)}}}</h1>
            <div id="mc-orig" class="orig"{{{(v.Custom == null ? " style=\"display:none\"" : "")}}}>{{{WebUtility.HtmlEncode(original)}}}</div>
            <div class="muted">{{{WebUtility.HtmlEncode(string.Join(" · ", facts))}}}</div>
            {{{steps}}}
            <video id="v" controls preload="metadata" src="{{{src}}}"></video>
            <div class="err" id="err">This video would not play here. The window plays MP4; Settings &gt; Set up OBS checks that OBS records MP4. Show it in its folder to open it in another player.</div>
            <div class="bar" id="mc-bar">{{{buttons}}}<span class="gap"></span><span id="mc-clip-actions"></span>{{{game}}}<a class="btn" href="mc-app://folder/{{{Url(v.Name)}}}">Show in folder</a></div>
            </div><script>
            (function(){
              var v=document.getElementById('v');
              v.addEventListener('error',function(){var e=document.getElementById('err');e.style.display='block';if(v.error)e.appendChild(document.createTextNode(' (error '+v.error.code+(v.error.message?': '+v.error.message:'')+')'));});
              var bs=document.querySelectorAll('button[data-t]');
              for(var i=0;i<bs.length;i++){bs[i].onclick=function(){v.currentTime=parseFloat(this.getAttribute('data-t'));v.play().catch(function(){});};}
            })();
            </script>{{{ClipTools.Snippet(v, original, tool, toast)}}}</body></html>
            """;
    }

    /// <summary>The button on a game's card that opens its video, in the note bar at the bottom (ThisGamePage.NoteBar), clear of the card.</summary>
    public static string WatchBar(string name) => $$$"""
        <a id="mc-watch" href="mc-app://video/{{{Url(name)}}}" style="margin-left:auto;background:#C8952C;color:#000;border-radius:999px;padding:8px 16px;font:700 13px 'Segoe UI',Arial,sans-serif;text-decoration:none;white-space:nowrap">&#9654; Watch the video</a>
        <script>(function(){var a=document.getElementById('mc-watch'),bar=document.getElementById('mc-notebar');if(a&&bar)bar.appendChild(a);})();</script>
        """;
}
