namespace MindCollector.Desktop;

/// <summary>
/// The page shown once, the first time a version with something to say opens (0.7.0): the app updates itself,
/// and until now never said what had changed. A new install skips it. For the next release, change For and the text.
/// </summary>
internal static class WhatsNew
{
    private static readonly Version For = new(0, 9, 0);

    /// <summary>Whether to show it now. Remembers this version either way.</summary>
    public static bool Due(AppSettings settings, bool newInstall)
    {
        var seen = Version.TryParse(settings.WhatsNewSeen, out var v) ? v : new Version(0, 0);
        if (seen >= For) return false;
        settings.WhatsNewSeen = For.ToString(3);
        settings.Save();
        return !newInstall;
    }

    public static string Page() => """
        <!doctype html><html><head><meta charset="utf-8"><style>
        html,body{margin:0;min-height:100%;background:#121212;color:#fff;font-family:'Segoe UI',Arial,sans-serif}
        .wrap{padding:48px 40px 60px;background:linear-gradient(180deg,#3a2d12 0,#1e1a12 240px,#121212 520px)}
        .in{max-width:680px;margin:0 auto}h1{font-size:34px;font-weight:800;letter-spacing:-.02em;margin:0 0 28px}
        .c{background:#181818;border-radius:10px;padding:18px 22px;margin:0 0 12px}h2{font-size:17px;margin:0 0 4px}
        p{font-size:14.5px;line-height:1.55;color:#b3b3b3;margin:0}
        .btn{display:inline-block;background:#C8952C;color:#000;font-weight:700;font-size:15px;padding:13px 30px;border-radius:999px;text-decoration:none;margin:16px 0 0}
        .btn:hover{background:#E8B84B}
        </style></head><body><div class="wrap"><div class="in"><h1>What's new in 0.9</h1>
        <div class="c"><h2>StarCraft II is in the app</h2><p>Turn it on under Games in Settings. The app finds your replays, and when a game ends its review opens here: what to practise next, every fight, and how close you were to your build. Your replays stay on your PC.</p></div>
        <a class="btn" href="mc-app://settings/games">Choose your games</a>
        </div></div></body></html>
        """;
}
