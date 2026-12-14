using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;

namespace MindCollector.Desktop;

/// <summary>
/// Sends each saved Forever game's combat log lines to the website (0.6.47, Chriso: "is there a way we can
/// sync them up every now and then for training purposes"), so the fight rules (FightFinder) can be
/// measured on everyone's play, not one PC's. What goes is the piece ForeverLogKeeper writes into a game's
/// folder (from entering the zone, or 15 minutes before the first fight, to 5 minutes after the last),
/// never the whole log, never video, never what the player looked at.
///
/// Runs when ForeverLogKeeper does: at start and when Forever closes, so "every now and then" without a
/// timer. A piece is sent in parts of <see cref="PartChars"/> characters split at line ends (gzipped, a
/// tenth of that, under nginx's 1 MB), and remembered in forever-fights-sent.json by its folder, name and
/// size once every part is in. On unless <see cref="AppSettings.ShareForeverFights"/> is off; the website
/// refuses ("declined") a player who turned off sharing on Your games.
/// </summary>
internal static class ForeverFightShare
{
    public const int PartChars = 2 * 1024 * 1024;

    private static readonly string StateFile = Path.Combine(AppSettings.Dir, "forever-fights-sent.json");

    /// <summary>Sends what isn't sent yet. Returns how many game pieces went in full.</summary>
    public static async Task<int> SendAsync(AppSettings settings, Action<string> log, CancellationToken ct)
    {
        if (!settings.ShareForeverFights || string.IsNullOrEmpty(settings.Key)) return 0;
        var dir = Recorder.VideosDir(settings);
        if (!Directory.Exists(dir)) return 0;

        var sent = Load();
        var pieces = Directory.EnumerateDirectories(dir, VideoLibrary.ForeverFolderPrefix + "*")
            .SelectMany(folder => Directory.EnumerateFiles(folder, "WoWCombatLog*.txt"))
            .Select(path => new FileInfo(path))
            .Where(f => !(sent.TryGetValue(Key(f), out var size) && size == f.Length))
            .OrderBy(f => f.Directory!.Name, StringComparer.Ordinal)
            .ToList();
        if (pieces.Count == 0) return 0;

        var done = 0;
        try
        {
            using var api = new ApiClient(settings.ServerUrl, settings.Key);
            foreach (var piece in pieces)
            {
                var parts = Split(File.ReadAllText(piece.FullName, Encoding.UTF8));
                var whole = true;
                for (var i = 0; i < parts.Count; i++)
                {
                    var json = new JsonObject
                    {
                        ["game"] = piece.Directory!.Name,
                        ["log"] = piece.Name,
                        ["bytes"] = piece.Length,
                        ["part"] = i + 1,
                        ["parts"] = parts.Count,
                        ["app"] = Application.ProductVersion.Split('+')[0],
                        ["text"] = parts[i],
                    }.ToJsonString();
                    var (status, reason) = await api.ShareFightLinesAsync(json, ct);
                    if (status is "stored" or "duplicate") continue;
                    if (status == "declined")
                    {
                        log("Forever fights are not sent: sharing is turned off on Your games on the website.");
                        return done;
                    }
                    if (status == "rejected")
                    {
                        // final for this piece: never sent again, and said once
                        log($"The website refused the fight lines of {piece.Directory.Name}: {reason ?? "no reason given"}.");
                        break;
                    }
                    // later, rate-limited, offline: the rest goes next time
                    whole = false;
                    break;
                }
                if (!whole) break;
                sent[Key(piece)] = piece.Length;
                Save(sent);
                done++;
            }
        }
        catch (ApiClient.KeyRejectedException) { log("Forever fights are not sent: the website didn't accept this app's key. Connect again in Settings."); }
        catch (Exception e) when (e is HttpRequestException or TaskCanceledException or IOException) { /* offline or busy: next time */ }
        if (done > 0) log($"Sent the fight lines of {done} Forever game{(done == 1 ? "" : "s")} to the website, to improve how fights are found.");
        return done;
    }

    /// <summary>The text in parts of at most PartChars characters, each ending at a line end.</summary>
    internal static List<string> Split(string text)
    {
        var parts = new List<string>();
        var start = 0;
        while (start < text.Length)
        {
            var end = Math.Min(text.Length, start + PartChars);
            if (end < text.Length)
            {
                var nl = text.LastIndexOf('\n', end - 1, end - start);
                if (nl >= start) end = nl + 1;   // a single line longer than a part is cut where it falls
            }
            parts.Add(text[start..end]);
            start = end;
        }
        return parts;
    }

    private static string Key(FileInfo f) => f.Directory!.Name + "/" + f.Name;

    private static Dictionary<string, long> Load()
    {
        try { return JsonSerializer.Deserialize<Dictionary<string, long>>(File.ReadAllText(StateFile)) ?? []; }
        catch { return []; }
    }

    private static void Save(Dictionary<string, long> sent)
    {
        Directory.CreateDirectory(AppSettings.Dir);
        File.WriteAllText(StateFile + ".tmp", JsonSerializer.Serialize(sent, new JsonSerializerOptions { WriteIndented = true }));
        File.Move(StateFile + ".tmp", StateFile, overwrite: true);
    }
}
