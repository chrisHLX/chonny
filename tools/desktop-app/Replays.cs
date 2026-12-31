using System.Diagnostics;
using System.Text.RegularExpressions;

namespace MindCollector.Desktop;

/// <summary>
/// StarCraft II's replays (0.9.0, docs/app-games.md). The game saves one in Documents\StarCraft II\Accounts when a
/// game ends. This finds the folder, notices new ones and reads one when the page asks (MainForm, /sc2/app on the
/// website). Read only: nothing is written there, and nothing is sent. The page gets replays by a number given out
/// here, never by a path, so it can only ask for what is in this list.
/// </summary>
internal sealed partial class Replays
{
    public sealed record Replay(int Id, string Path, long Size, DateTime At, string? Toon)
    {
        public string Name => System.IO.Path.GetFileName(Path);
    }

    /// <summary>As many as the website keeps in a browser (resources/js/sc2/shelf.js).</summary>
    private const int Keep = 60;
    private const long Largest = 20_000_000;

    private readonly Dictionary<string, int> _ids = new(StringComparer.OrdinalIgnoreCase);
    private readonly object _gate = new();
    private List<Replay> _newest = [];
    private string? _dir;
    private int _looking;

    /// <summary>An account's own folder ("1-S2-1-1234567"): whose replays are in it.</summary>
    [GeneratedRegex(@"^\d-S2-\d-\d+$")]
    private static partial Regex Account();

    public IReadOnlyList<Replay> Newest { get { lock (_gate) return _newest; } }

    /// <summary>Documents can be in OneDrive, or have been moved out of it since: every place it is known to be.</summary>
    public static string? Detect()
    {
        var home = Environment.GetFolderPath(Environment.SpecialFolder.UserProfile);
        string?[] documents = [Environment.GetFolderPath(Environment.SpecialFolder.MyDocuments), Path.Combine(home, "Documents"),
            .. new[] { "OneDrive", "OneDriveConsumer", "OneDriveCommercial" }.Select(Environment.GetEnvironmentVariable).Where(d => !string.IsNullOrEmpty(d)).Select(d => Path.Combine(d!, "Documents"))];
        return documents.Where(d => !string.IsNullOrEmpty(d)).Select(d => Path.Combine(d!, "StarCraft II", "Accounts")).FirstOrDefault(Directory.Exists);
    }

    public static bool GameRunning() => Process.GetProcessesByName("SC2_x64").Length > 0 || Process.GetProcessesByName("SC2").Length > 0;

    /// <summary>
    /// Looks at the folder (off the window's thread) and says which replays weren't there last time; none the first
    /// time. One still being written is left for the next look: its size has to be the same twice, and it has to open.
    /// </summary>
    public async Task<IReadOnlyList<Replay>> LookAsync(string? dir)
    {
        if (Interlocked.Exchange(ref _looking, 1) == 1) return [];
        try { return await Task.Run(() => Look(dir)); }
        finally { Interlocked.Exchange(ref _looking, 0); }
    }

    private readonly Dictionary<string, long> _growing = new(StringComparer.OrdinalIgnoreCase);

    private List<Replay> Look(string? dir)
    {
        var first = !string.Equals(dir, _dir, StringComparison.OrdinalIgnoreCase);
        _dir = dir;
        if (dir == null || !Directory.Exists(dir)) { lock (_gate) _newest = []; return []; }

        var options = new EnumerationOptions { RecurseSubdirectories = true, IgnoreInaccessible = true, MaxRecursionDepth = 7 };
        var files = new DirectoryInfo(dir).EnumerateFiles("*.SC2Replay", options)
            .Select(f => (f.FullName, f.Length, f.LastWriteTimeUtc)).Where(f => f.Length is > 0 and < Largest)
            .OrderByDescending(f => f.LastWriteTimeUtc).Take(Keep).ToList();

        var fresh = new List<Replay>();
        var list = new List<Replay>();
        foreach (var (path, size, at) in files)
        {
            var known = _ids.ContainsKey(path);
            if (!known && !first && !Finished(path, size)) continue;
            if (!known) _ids[path] = _ids.Count + 1;
            var replay = new Replay(_ids[path], path, size, at, Whose(path, dir));
            list.Add(replay);
            if (!known && !first) fresh.Add(replay);
        }
        lock (_gate) _newest = list;
        return fresh;
    }

    private bool Finished(string path, long size)
    {
        if (_growing.GetValueOrDefault(path) != size) { _growing[path] = size; return false; }
        try { using var f = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.Read); }
        catch { return false; }
        _growing.Remove(path);
        return true;
    }

    private static string? Whose(string path, string dir)
    {
        for (var d = Path.GetDirectoryName(path); d != null && d.Length >= dir.Length; d = Path.GetDirectoryName(d))
            if (Account().IsMatch(Path.GetFileName(d))) return Path.GetFileName(d);
        return null;
    }

    /// <summary>A replay's bytes, for the page; null when it has gone or was never listed.</summary>
    public async Task<byte[]?> ReadAsync(int id)
    {
        if (Newest.FirstOrDefault(r => r.Id == id) is not { } replay) return null;
        try
        {
            await using var f = new FileStream(replay.Path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete, 1 << 16, useAsync: true);
            if (f.Length > Largest) return null;
            var bytes = new byte[f.Length];
            await f.ReadExactlyAsync(bytes);
            return bytes;
        }
        catch (Exception e) when (e is IOException or UnauthorizedAccessException) { return null; }
    }
}
