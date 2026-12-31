using System.Drawing.Drawing2D;

namespace MindCollector.Desktop;

/// <summary>One game the app works with: its name, its pages, and what turning it on starts.</summary>
/// <param name="Short">On the switch at the top of the menu, as on the website.</param>
/// <param name="What">On the first page, under its name.</param>
/// <param name="Covers">In Settings > Games: what the app does for it while it's on.</param>
/// <param name="Start">The page it opens on.</param>
internal sealed record Game(string Id, string Name, string Short, Color Colour, string What, string Covers, string Start, (string Name, string Glyph, string Title)[] Tabs);

/// <summary>
/// The games in the app and which are on (0.8.0, docs/app-games.md). A game that is off has no pages, its
/// folder isn't watched, its addons aren't touched and OBS isn't started for it; nothing it made is deleted.
/// The ids are the website's (config/platform.php). A page's name is used by one game only: Of() depends on it.
/// </summary>
internal static class Games
{
    public const string Wow = "wow";
    public const string Forever = "forever";
    public const string Sc2 = "sc2";

    public static readonly Game[] All =
    [
        new(Wow, "World of Warcraft: Midnight", "Midnight", Theme.Gold,
            "Your arena games, reviewed a minute after they end.",
            "Reads your combat logs, keeps the MindCollector addon up to date and records your arena games.", "Games",
        [
            ("This game", "", "The game you're in"),
            ("Games", "", "Your games"),
            ("Videos", "\uE714", "Your videos"),
            ("Improve", "", "What to work on"),
            ("Comps", "", "Comps you've faced"),
            ("Teammates", "\uE716", "Who you play with"),
            ("Classes", "", "Players you've met"),
        ]),
        new(Forever, "WoW Forever", "Forever", Color.FromArgb(52, 195, 143),
            "A clip of each PvP fight, and prices for the auction house.",
            "Saves your PvP fights and keeps the Auction House addon up to date.", "Fights",
        [
            ("Fights", "", "Your PvP fights"),
            ("Opponents", "", "Players you've fought"),
            ("Looked at", "", "What you looked at"),
            ("From Blizzard", "\uE789", "What Blizzard changed"),
        ]),
        new(Sc2, "StarCraft II", "SC2", Color.FromArgb(63, 167, 245),
            "Your replays, reviewed as each game ends.",
            "Opens a review of each game when it ends. Your replays stay on this PC.", "Replays",
        [
            ("Replays", "\uE81C", "Your replays"),
            ("Practise", "\uE7C1", "Your replays"),
            ("Builds", "\uE8FD", "Builds"),
        ]),
    ];

    public static Game Of(string tab) => All.FirstOrDefault(g => g.Tabs.Any(t => t.Name == tab)) ?? All[0];

    public static List<Game> On(AppSettings s) => All.Where(g => s.Plays(g.Id)).ToList();

    /// <summary>Ids we know, once each, in the app's order.</summary>
    public static List<string> Known(IEnumerable<string>? ids) => All.Select(g => g.Id).Where(id => ids?.Contains(id) == true).ToList();

    /// <summary>
    /// What a player from before 0.8.0 has on, so nothing they use goes: Midnight always, and Forever when it
    /// is on this PC, records or was the side last open.
    /// </summary>
    public static List<string> Before(AppSettings s) =>
        s.RecordForever || s.Section == Forever || Found(s, Forever) ? [Wow, Forever] : [Wow];

    public static bool Found(AppSettings s, string id)
    {
        if (id == Wow) return (s.WowLogsDir ??= AppSettings.DetectWowLogs()) is { } logs && Directory.Exists(logs);
        if (id == Sc2) return (s.Sc2Dir ??= Replays.Detect()) is { } replays && Directory.Exists(replays);
        s.ForeverLogsDir ??= AppSettings.DetectForeverLogs(s.WowLogsDir);
        return s.ForeverLogsDir is { } dir && Directory.Exists(dir);
    }

    /// <summary>The game that is open now, for what has to wait until it isn't (an update). WoW counts whether or not it's on.</summary>
    public static string? Running(AppSettings s) => Syncer.WowRunning() ? "WoW" : s.Plays(Sc2) && Replays.GameRunning() ? "StarCraft II" : null;

    // ------------------------------------------------------------------ the badges (public/images/icons/badge-*.svg)

    private static readonly PointF[] Hexagon = [new(0, -40), new(34.6f, -20), new(34.6f, 20), new(0, 40), new(-34.6f, 20), new(-34.6f, -20)];

    private static string Mark(string id) => id switch
    {
        Wow => "<path d=\"M-16,-18L16,-18L20,-8L0,22L-20,-8Z M-16,-18L0,-10L16,-18 M0,-10V22\"/>",
        Sc2 => "<polygon points=\"8,-22 -6,-2 4,-2 -8,22 10,0 0,0 12,-22\"/>",
        _ => "<path d=\"M0,0C-6,-10 -20,-10 -20,0C-20,10 -6,10 0,0C6,-10 20,-10 20,0C20,10 6,10 0,0Z\"/>",
    };

    public static string Svg(string id) =>
        "<svg viewBox=\"-38 -44 76 88\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"3\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\">"
        + "<polygon points=\"0,-40 34.6,-20 34.6,20 0,40 -34.6,20 -34.6,-20\" fill=\"currentColor\" fill-opacity=\".12\"/>" + Mark(id) + "</svg>";

    public static void DrawBadge(Graphics g, string id, Rectangle r, Color colour)
    {
        var state = g.Save();
        g.SmoothingMode = SmoothingMode.AntiAlias;
        var scale = Math.Min(r.Width / 76f, r.Height / 88f);
        g.TranslateTransform(r.X + r.Width / 2f, r.Y + r.Height / 2f);
        g.ScaleTransform(scale, scale);
        using var pen = new Pen(colour, 1.6f / scale) { LineJoin = LineJoin.Round, StartCap = LineCap.Round, EndCap = LineCap.Round };
        using var tint = new SolidBrush(Color.FromArgb(30, colour));
        g.FillPolygon(tint, Hexagon);
        g.DrawPolygon(pen, Hexagon);
        if (id == Wow)
        {
            g.DrawPolygon(pen, new PointF[] { new(-16, -18), new(16, -18), new(20, -8), new(0, 22), new(-20, -8) });
            g.DrawLines(pen, new PointF[] { new(-16, -18), new(0, -10), new(16, -18) });
            g.DrawLine(pen, 0, -10, 0, 22);
        }
        else if (id == Sc2)
        {
            g.DrawPolygon(pen, new PointF[] { new(8, -22), new(-6, -2), new(4, -2), new(-8, 22), new(10, 0), new(0, 0), new(12, -22) });
        }
        else
        {
            g.DrawBeziers(pen, new PointF[] { new(0, 0), new(-6, -10), new(-20, -10), new(-20, 0), new(-20, 10), new(-6, 10), new(0, 0), new(6, -10), new(20, -10), new(20, 0), new(20, 10), new(6, 10), new(0, 0) });
        }
        g.Restore(state);
    }

    // ------------------------------------------------------------------ the first page

    /// <summary>What a new player sees before anything else: the games found on this PC already on, and one button.</summary>
    public static string PickPage(AppSettings s)
    {
        var cards = string.Concat(All.Select(g =>
        {
            var found = Found(s, g.Id);
            return $"""
                <button class="g" data-id="{g.Id}" aria-pressed="{(found ? "true" : "false")}" style="--c:{ColorTranslator.ToHtml(Color.FromArgb(g.Colour.R, g.Colour.G, g.Colour.B))}">
                <i><svg viewBox="0 0 14 14" fill="none" stroke="#000" stroke-width="2.5"><path d="M2 7l4 4 6-8"/></svg></i>{Svg(g.Id)}<b>{g.Name}</b><span>{g.What}</span><em>{(found ? "Found on this PC" : "Not found on this PC")}</em></button>
                """;
        }));
        return """
            <!doctype html><html lang="en"><head><meta charset="utf-8"><style>
            *{box-sizing:border-box}html,body{margin:0;min-height:100%;background:#121212;color:#fff;font-family:'Segoe UI',Arial,sans-serif}
            body{background:linear-gradient(180deg,#3a2d12 0,#1e1a12 240px,#121212 520px);background-repeat:no-repeat;display:flex;align-items:center;justify-content:center;min-height:100vh}
            main{text-align:center;padding:40px 28px;max-width:980px;width:100%}
            h1{font-size:34px;font-weight:800;letter-spacing:-.02em;margin:0 0 10px}p{font-size:15px;line-height:1.55;color:#b3b3b3;margin:0}
            .c{display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:14px;margin:30px 0;text-align:left}
            button{font:inherit;color:inherit;cursor:pointer}button:focus-visible{outline:2px solid #fff;outline-offset:3px}
            .g{position:relative;display:flex;flex-direction:column;align-items:flex-start;text-align:left;background:#181818;border:2px solid #333;border-radius:14px;padding:20px}
            .g:hover{border-color:#666}.g[aria-pressed=true]{border-color:var(--c);background:color-mix(in srgb,var(--c) 12%,#181818)}
            .g>svg{width:48px;color:var(--c);margin-bottom:14px}b{font-size:17px}.g span{font-size:14px;line-height:1.5;color:#b3b3b3;margin-top:5px}
            em{font-style:normal;font-size:13px;font-weight:600;color:var(--c);margin-top:auto;padding-top:14px}
            i{position:absolute;right:16px;top:16px;width:26px;height:26px;border-radius:50%;border:2px solid #666;display:grid;place-items:center}i svg{width:14px;visibility:hidden}
            [aria-pressed=true] i{background:var(--c);border-color:var(--c)}[aria-pressed=true] i svg{visibility:visible}
            .go{border:0;background:#C8952C;color:#000;font-weight:700;font-size:15px;padding:14px 34px;border-radius:999px}.go:hover{background:#E8B84B}.go:disabled{background:#3a3a3a;color:#999;cursor:default}
            </style></head><body><main><h1>Which games do you play?</h1><p>You can change this later in Settings.</p><div class="c">
            """ + cards + """
            </div><button class="go" id="go"></button></main><script>
            const all=[...document.querySelectorAll('.g')],go=document.getElementById('go'),on=()=>all.filter(b=>b.getAttribute('aria-pressed')==='true').map(b=>b.dataset.id);
            const draw=()=>{const n=on();go.disabled=!n.length;go.textContent=!n.length?'Pick at least one':n.includes('wow')?'Next: connect your account':'Start'};
            all.forEach(b=>b.onclick=()=>{b.setAttribute('aria-pressed',b.getAttribute('aria-pressed')!=='true');draw()});
            go.onclick=()=>{location.href='mc-app://games/'+on().join(',')};draw();
            </script></body></html>
            """;
    }
}
