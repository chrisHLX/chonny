using System.Globalization;
using System.Net;
using System.Net.Http.Headers;
using System.Text;
using System.Text.Json;

namespace MindCollector.Desktop;

/// <summary>
/// What Blizzard said about WoW Forever, from the website's context library (docs/context.md,
/// 2026-12-16). Pulled from GET /api/forever/context as the retail pages are pulled, kept in
/// context.json beside the settings so it shows offline, and shown on the From Blizzard tab and the
/// item pages of Looked at. Never written into Market.lua: the addon doesn't carry it, so it costs
/// WoW no memory (Chriso: "not loaded into wow memory").
///
/// Context sits beside a price, never as the reason for it (docs/context.md, "How we show it").
/// </summary>
internal sealed class ForeverContext
{
    public sealed record Fact(DateTime Day, string Text, string About, string Change, string? Class, IReadOnlyList<string> Keys, string? Note, bool Every);
    public sealed record Post(string Id, DateTime Published, string Title, string Kind, string Summary, string Url, IReadOnlyList<Fact> Facts);

    private static readonly TimeSpan CheckEvery = TimeSpan.FromHours(1);
    private static readonly string FilePath = Path.Combine(AppSettings.Dir, "context.json");

    private string? _etag;
    private DateTime _checked;
    private bool _checking;

    public IReadOnlyList<Post> Posts { get; private set; } = [];
    public string? Problem { get; private set; }

    public ForeverContext()
    {
        try
        {
            if (!File.Exists(FilePath)) return;
            using var doc = JsonDocument.Parse(File.ReadAllText(FilePath));
            _etag = doc.RootElement.TryGetProperty("etag", out var e) ? e.GetString() : null;
            if (doc.RootElement.TryGetProperty("posts", out var p)) Posts = Parse(p);
        }
        catch { Posts = []; _etag = null; }
    }

    /// <summary>Asks the website for a newer copy, at most once an hour. True when the posts changed.</summary>
    public async Task<bool> RefreshAsync(string serverUrl, CancellationToken ct)
    {
        if (_checking || DateTime.UtcNow - _checked < CheckEvery) return false;
        _checking = true;
        try
        {
            using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(20) };
            http.DefaultRequestHeaders.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
            using var req = new HttpRequestMessage(HttpMethod.Get, $"{serverUrl.TrimEnd('/')}/api/forever/context");
            if (_etag != null && Posts.Count > 0) req.Headers.TryAddWithoutValidation("If-None-Match", _etag);
            using var res = await http.SendAsync(req, ct);
            _checked = DateTime.UtcNow;
            if (res.StatusCode == HttpStatusCode.NotModified) { Problem = null; return false; }
            if (!res.IsSuccessStatusCode) { Problem = $"The website answered {(int)res.StatusCode}."; return false; }
            var body = await res.Content.ReadAsStringAsync(ct);
            using var doc = JsonDocument.Parse(body);
            if (!doc.RootElement.TryGetProperty("posts", out var p) || p.ValueKind != JsonValueKind.Array) { Problem = "The website's answer had no posts."; return false; }
            Posts = Parse(p);
            _etag = res.Headers.ETag?.ToString();
            Problem = null;
            try
            {
                Directory.CreateDirectory(AppSettings.Dir);
                File.WriteAllText(FilePath, JsonSerializer.Serialize(new { etag = _etag, posts = p }));
            }
            catch { /* shown from memory until the next start */ }
            return true;
        }
        catch (Exception e) when (e is HttpRequestException or TaskCanceledException or JsonException)
        {
            _checked = DateTime.UtcNow;
            Problem = Posts.Count > 0 ? null : "Couldn't reach the website yet.";
            return false;
        }
        finally { _checking = false; }
    }

    /// <summary>An item or ability name as the website's facts carry it (ContextLibrary::nameKey).</summary>
    public static string Key(string name) => name.Trim().Replace('’', '\'').Replace('‘', '\'').ToLowerInvariant();

    /// <summary>
    /// What Blizzard said that touches this item: the facts naming it, and the raid openings every item
    /// shares, only the first of a post's on a day (its "raids are now available", not each raid's
    /// attunement too). Oldest first.
    /// </summary>
    public List<(Post Post, Fact Fact)> ForItem(string name)
    {
        var key = Key(name);
        var seen = new HashSet<string>();
        var shared = new HashSet<string>();
        return Posts.SelectMany(p => p.Facts
                .Where(f => f.Keys.Contains(key) || (f.Every && shared.Add(p.Id + f.Day.ToString("yyyyMMdd", CultureInfo.InvariantCulture))))
                .Select(f => (p, f)))
            .Where(x => seen.Add(x.f.Day.ToString("yyyyMMdd", CultureInfo.InvariantCulture) + x.f.Text))
            .OrderBy(x => x.f.Day).ToList();
    }

    private static List<Post> Parse(JsonElement posts)
    {
        var list = new List<Post>();
        foreach (var p in posts.EnumerateArray())
        {
            if (p.ValueKind != JsonValueKind.Object) continue;
            var facts = new List<Fact>();
            if (p.TryGetProperty("facts", out var fs) && fs.ValueKind == JsonValueKind.Array)
                foreach (var f in fs.EnumerateArray())
                {
                    if (f.ValueKind != JsonValueKind.Object || Day(f, "d") is not { } day || Str(f, "text") is not { Length: > 0 } text) continue;
                    var keys = f.TryGetProperty("keys", out var k) && k.ValueKind == JsonValueKind.Array
                        ? k.EnumerateArray().Where(x => x.ValueKind == JsonValueKind.String).Select(x => x.GetString()!).ToList() : [];
                    facts.Add(new Fact(day, text, Str(f, "about") ?? "", Str(f, "change") ?? "", Str(f, "class"), keys, Str(f, "note"),
                        f.TryGetProperty("every", out var ev) && ev.ValueKind == JsonValueKind.True));
                }
            if (Str(p, "id") is not { } id || facts.Count == 0) continue;
            var published = DateTime.TryParseExact(Str(p, "published"), "yyyy-MM-dd", CultureInfo.InvariantCulture, DateTimeStyles.None, out var pd) ? pd : facts.Max(f => f.Day);
            var url = Str(p, "url") ?? "";
            list.Add(new Post(id, published, Str(p, "title") ?? id, Str(p, "kind") ?? "", Str(p, "summary") ?? "",
                url.StartsWith("https://", StringComparison.Ordinal) ? url : "", facts));
        }
        return list;
    }

    private static string? Str(JsonElement e, string name) => e.TryGetProperty(name, out var v) && v.ValueKind == JsonValueKind.String ? v.GetString() : null;

    private static DateTime? Day(JsonElement e, string name) =>
        e.TryGetProperty(name, out var v) && v.ValueKind == JsonValueKind.Number && v.TryGetInt32(out var n)
        && DateTime.TryParseExact(n.ToString(CultureInfo.InvariantCulture), "yyyyMMdd", CultureInfo.InvariantCulture, DateTimeStyles.None, out var d) ? d : null;
}

/// <summary>The From Blizzard tab's pages, and the Blizzard lines on an item's page (ObserverPages.Subject).</summary>
internal static class ContextPages
{
    public const string Blue = "#4FA3FF";
    private static readonly CultureInfo Inv = CultureInfo.InvariantCulture;
    private static string H(string s) => ForeverPages.H(s);

    private static readonly Dictionary<string, string> AboutLabels = new()
    {
        ["class"] = "Classes", ["pvp"] = "PvP", ["item"] = "Items", ["profession"] = "Professions", ["raid"] = "Raids",
        ["dungeon"] = "Dungeons", ["economy"] = "Economy", ["event"] = "Events", ["system"] = "Systems",
    };

    public static string Day(DateTime d) => d.ToString("d MMM yyyy", Inv);

    public static string Overview(ForeverContext context)
    {
        var posts = context.Posts;
        var list = string.Join("", posts.Take(12).Select(p => PostRow(p)));
        var empty = posts.Count == 0
            ? $"<p class=\"muted\">{H(context.Problem ?? "Fetching Blizzard's posts from the website…")}</p>" : "";
        return ForeverPages.Wrap("WoW Forever · from Blizzard", "What Blizzard changed", $"""
            {Css}
            <p class="muted">Blizzard's posts about Forever: hotfixes, class tuning and raid openings, read on the website and dated by day. Pick one on the left, or below.</p>
            {empty}
            <div class="list">{list}</div>
            <h2>Where else they show</h2>
            <p>An item you've looked at shows what Blizzard changed about it on its page in Looked at: a recipe that uses it, the item itself, a raid opening. The changes sit beside its prices, in <span class="blue">blue</span>. That they happened together doesn't mean one caused the other.</p>
            <p class="muted">The app keeps these itself, so the addon carries none of it and WoW holds no more in memory.</p>
            """);
    }

    public static string PostRow(ForeverContext.Post p) =>
        $"<a class=\"row\" href=\"mc-app://blizzard/{Uri.EscapeDataString(p.Id)}\"><span class=\"what\"><b>{H(p.Title)}</b><br><span class=\"muted\">{H(Day(p.Published))} · {p.Facts.Count} change{(p.Facts.Count == 1 ? "" : "s")}</span></span></a>";

    /// <param name="looked">Names you've looked at (ForeverContext.Key) => the Looked at key, so a fact naming one links to its page.</param>
    public static string Post(ForeverContext.Post p, IReadOnlyDictionary<string, (string Key, string Name)> looked)
    {
        var sb = new StringBuilder();
        sb.Append($"<p class=\"muted\">{H(Day(p.Published))} · {p.Facts.Count} change{(p.Facts.Count == 1 ? "" : "s")}</p>");
        if (p.Summary.Length > 0) sb.Append($"<p>{H(p.Summary)}</p>");
        if (p.Url.Length > 0) sb.Append($"<p><a class=\"link\" href=\"{H(p.Url)}\">Read Blizzard's post</a></p>");

        // A running hotfix list covers many days: by day, newest first. A single post: by what it's about.
        var days = p.Facts.Select(f => f.Day).Distinct().Count();
        var groups = days > 1
            ? p.Facts.GroupBy(f => Day(f.Day)).OrderByDescending(g => g.First().Day).Select(g => (g.Key, g.ToList()))
            : p.Facts.GroupBy(f => AboutLabels.GetValueOrDefault(f.About, "Other")).Select(g => (g.Key, g.ToList()));
        foreach (var (label, facts) in groups)
        {
            sb.Append($"<h2>{H(label)}</h2><div class=\"facts\">");
            foreach (var f in facts) sb.Append(FactLine(f, p, looked, showDay: days <= 1 && f.Day.Date != p.Published.Date));
            sb.Append("</div>");
        }
        return ForeverPages.Wrap("WoW Forever · from Blizzard", p.Title, Css + sb);
    }

    private static string FactLine(ForeverContext.Fact f, ForeverContext.Post p, IReadOnlyDictionary<string, (string Key, string Name)> looked, bool showDay)
    {
        var badge = f.Change switch
        {
            "buff" => "<span class=\"chg up\">buff</span>",
            "nerf" => "<span class=\"chg down\">nerf</span>",
            "" => "",
            var c => $"<span class=\"chg\">{H(c)}</span>",
        };
        var who = f.Class is { Length: > 0 } c2 ? $"<b>{H(c2)}</b> " : "";
        var when = showDay ? $" <span class=\"muted\">{H(Day(f.Day))}</span>" : "";
        var yours = string.Join("", f.Keys.Where(looked.ContainsKey).Distinct().Select(k =>
            $" <a class=\"mine\" href=\"mc-app://look/{Uri.EscapeDataString(looked[k].Key)}\">you looked at {H(looked[k].Name)}</a>"));
        var note = f.Note is { Length: > 0 } n ? $"<br><span class=\"muted\">{H(n)}</span>" : "";
        return $"<div class=\"fact\">{badge}<span>{who}{H(f.Text)}{when}{yours}{note}</span></div>";
    }

    /// <summary>An item page's Blizzard lines: newest first, each with its day and its post.</summary>
    public static string ForItem(List<(ForeverContext.Post Post, ForeverContext.Fact Fact)> said)
    {
        if (said.Count == 0) return "";
        var sb = new StringBuilder("<h2>What Blizzard changed</h2><p class=\"muted\">Blizzard's changes that name this item, a recipe using it, or a raid opening, on the day they happened. They sit beside the prices; they don't say why a price moved.</p><div class=\"facts\">");
        foreach (var (p, f) in said.AsEnumerable().Reverse())
        {
            var note = f.Note is { Length: > 0 } n ? $"<br><span class=\"muted\">{H(n)}</span>" : "";
            sb.Append($"<div class=\"fact\"><span class=\"day\">{H(Day(f.Day))}</span><span>{H(f.Text)} <a class=\"src\" href=\"mc-app://blizzard/{Uri.EscapeDataString(p.Id)}\">{H(p.Title)}</a>{note}</span></div>");
        }
        return sb.Append("</div>").ToString();
    }

    public const string Css = """
        <style>
        .blue{color:#4FA3FF}
        a.link{color:#4FA3FF;font-size:14px}
        .facts{display:flex;flex-direction:column;gap:2px;max-width:820px}
        .fact{display:flex;gap:10px;align-items:baseline;padding:7px 12px;background:#181818;border-radius:6px;font-size:13.5px;line-height:1.5;color:#E6E6E6}
        .fact .day{color:#4FA3FF;white-space:nowrap;min-width:92px;font-weight:600}
        .chg{border-radius:999px;padding:1px 8px;font-size:11.5px;font-weight:700;background:#2A2A2A;color:#B3B3B3;white-space:nowrap}
        .chg.up{background:#163420;color:#86EFAC}.chg.down{background:#3E181A;color:#FCA5A5}
        a.mine{color:#C8952C;font-size:12.5px;white-space:nowrap}
        a.src{color:#8A8A8A;font-size:12.5px}
        </style>
        """;
}
