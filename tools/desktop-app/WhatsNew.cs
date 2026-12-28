namespace MindCollector.Desktop;

/// <summary>
/// The page shown once, the first time a version with something to say opens (0.7.0): the app updates itself,
/// and until now never said what had changed. A new install skips it. For the next release, change For and the text.
/// </summary>
internal static class WhatsNew
{
    private static readonly Version For = new(0, 7, 0);

    /// <summary>Whether to show it now. Remembers this version either way.</summary>
    public static bool Due(AppSettings settings, bool newInstall)
    {
        var seen = Version.TryParse(settings.WhatsNewSeen, out var v) ? v : new Version(0, 0);
        if (seen >= For) return false;
        settings.WhatsNewSeen = For.ToString(3);
        settings.Save();
        return !newInstall;
    }

    public static string Page(string server) => $$"""
        <!doctype html><html><head><meta charset="utf-8"><style>
        html,body{margin:0;min-height:100%;background:#121212;color:#fff;font-family:'Segoe UI',Arial,sans-serif}
        .wrap{padding:48px 40px 60px;background:linear-gradient(180deg,#3a2d12 0,#1e1a12 240px,#121212 520px)}
        .in{max-width:680px;margin:0 auto}h1{font-size:34px;font-weight:800;letter-spacing:-.02em;margin:0 0 28px}
        .c{background:#181818;border-radius:10px;padding:18px 22px;margin:0 0 12px}h2{font-size:17px;margin:0 0 4px}
        p{font-size:14.5px;line-height:1.55;color:#b3b3b3;margin:0}
        .btn{display:inline-block;background:#C8952C;color:#000;font-weight:700;font-size:15px;padding:13px 30px;border-radius:999px;text-decoration:none;margin:16px 0 0}
        .btn:hover{background:#E8B84B}
        </style></head><body><div class="wrap"><div class="in"><h1>What's new in 0.7</h1>
        <div class="c"><h2>A new Improve page</h2><p>It shows you what Gladiators and 2400+ players of your spec do more often than you, and picks one thing to practise. You can watch the times you missed it in your own games. It covers 32 specs.</p></div>
        <div class="c"><h2>Improve on every game</h2><p>Open a game and press Improve to see the chances you had in it. The old Moments are in there too, at the bottom.</p></div>
        <div class="c"><h2>Your plays against the team you're facing</h2><p>This game lists what to look for against them, like Polymorph to Fade, as soon as the gates open. The same list is on each comp's page if you want to read it before you queue.</p></div>
        <div class="c"><h2>Settings are easier to find your way around</h2><p>They're in five sections now and save as you change them. Update, Activity and the website link have moved into About.</p></div>
        <div class="c"><h2>WoW Forever clips</h2><p>If a fight carried on after its clip was saved, making the clip longer could fail. That's fixed.</p></div>
        <a class="btn" href="{{System.Net.WebUtility.HtmlEncode(server.TrimEnd('/'))}}/wow/whats-new">See how Improve works</a>
        </div></div></body></html>
        """;
}
