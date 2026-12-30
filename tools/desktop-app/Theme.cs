using System.Drawing.Drawing2D;
using System.Runtime.InteropServices;

namespace MindCollector.Desktop;

/// <summary>
/// The site's colours (tailwind.config.js) and Spotify's desktop layout (2026-10-11): black frame,
/// #121212 panels with rounded corners, white text, grey secondary text, gold for the one thing to
/// press. The pages the app shows use the same values (resources/views/desktop/partials/styles.blade.php).
/// </summary>
internal static class Theme
{
    public static readonly Color Frame = Color.FromArgb(0, 0, 0);
    public static readonly Color Bg = Frame;
    public static readonly Color Panel = Color.FromArgb(18, 18, 18);
    public static readonly Color Raised = Color.FromArgb(35, 35, 35);
    public static readonly Color Selected = Color.FromArgb(42, 42, 42);
    public static readonly Color Line = Color.FromArgb(40, 40, 40);
    public static readonly Color Ink = Color.FromArgb(255, 255, 255);
    public static readonly Color Muted = Color.FromArgb(179, 179, 179);
    public static readonly Color Subtle = Color.FromArgb(106, 106, 106);
    public static readonly Color Gold = Color.FromArgb(200, 149, 44);
    public static readonly Color GoldLight = Color.FromArgb(232, 184, 75);
    public static readonly Color Won = Color.FromArgb(134, 239, 172);
    public static readonly Color Lost = Color.FromArgb(252, 165, 165);
    public static readonly Color WonBg = Color.FromArgb(22, 52, 32);
    public static readonly Color LostBg = Color.FromArgb(62, 24, 26);

    public static readonly Font Ui = new("Segoe UI", 9.5f);
    public static readonly Font Bold = new("Segoe UI Semibold", 10.5f);
    public static readonly Font Small = new("Segoe UI", 9f);
    public static readonly Font Title = new("Segoe UI", 15f, FontStyle.Bold);
    public static readonly Font Heading = new("Segoe UI", 11.5f, FontStyle.Bold);

    /// <summary>Windows 11's icon font, with Windows 10's as the fallback.</summary>
    public static readonly Font Icons = new(FontFamily.Families.Any(f => f.Name == "Segoe Fluent Icons") ? "Segoe Fluent Icons" : "Segoe MDL2 Assets", 12f);
    /// <summary>The icon font at the size of a search box's magnifier and ×.</summary>
    public static readonly Font SmallIcons = new(Icons.FontFamily, 10f);

    public static Button Button(string text, bool primary = false) => new PillButton(text, primary);

    public static Icon AppIcon()
    {
        // A downloaded exe has no .ico beside it, but the icon is built into the exe itself.
        var path = Path.Combine(AppContext.BaseDirectory, "mindcollector.ico");
        if (File.Exists(path)) return new Icon(path);
        try { if (Environment.ProcessPath is { } exe && Icon.ExtractAssociatedIcon(exe) is { } own) return own; } catch { }
        return SystemIcons.Application;
    }

    public static GraphicsPath Rounded(Rectangle r, int radius)
    {
        var d = radius * 2;
        var p = new GraphicsPath();
        if (radius <= 0) { p.AddRectangle(r); return p; }
        p.AddArc(r.X, r.Y, d, d, 180, 90);
        p.AddArc(r.Right - d - 1, r.Y, d, d, 270, 90);
        p.AddArc(r.Right - d - 1, r.Bottom - d - 1, d, d, 0, 90);
        p.AddArc(r.X, r.Bottom - d - 1, d, d, 90, 90);
        p.CloseFigure();
        return p;
    }

    [DllImport("dwmapi.dll")]
    private static extern int DwmSetWindowAttribute(IntPtr hwnd, int attr, ref int value, int size);

    /// <summary>A dark title bar (Windows 10 20H1+), black on Windows 11, so the window has no white strip.</summary>
    public static void DarkTitleBar(Form form)
    {
        form.HandleCreated += (_, _) =>
        {
            try
            {
                var on = 1;
                DwmSetWindowAttribute(form.Handle, 20, ref on, sizeof(int));        // DWMWA_USE_IMMERSIVE_DARK_MODE
                var black = 0x00000000;
                DwmSetWindowAttribute(form.Handle, 35, ref black, sizeof(int));     // DWMWA_CAPTION_COLOR (Windows 11)
            }
            catch { /* older Windows: the default title bar */ }
        };
    }
}

/// <summary>A pill: gold with black text for the main action, an outline otherwise. Still a Button,
/// so Click, AcceptButton and DialogResult work as before.</summary>
internal sealed class PillButton : Button
{
    private readonly bool _primary;
    private bool _hover;

    public PillButton(string text, bool primary)
    {
        _primary = primary;
        Text = text;
        Font = new Font("Segoe UI Semibold", 9.75f);
        FlatStyle = FlatStyle.Flat;
        FlatAppearance.BorderSize = 0;
        Cursor = Cursors.Hand;
        Margin = new Padding(8, 0, 0, 0);
        AutoSize = false;
        Height = 36;
        Width = TextRenderer.MeasureText(text, Font).Width + 40;
        SetStyle(ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.UserPaint | ControlStyles.SupportsTransparentBackColor, true);
        BackColor = Color.Transparent;
        MouseEnter += (_, _) => { _hover = true; Invalidate(); };
        MouseLeave += (_, _) => { _hover = false; Invalidate(); };
    }

    protected override void OnPaint(PaintEventArgs e)
    {
        var g = e.Graphics;
        g.SmoothingMode = SmoothingMode.AntiAlias;
        g.Clear(Parent?.BackColor ?? Theme.Panel);
        var r = new Rectangle(0, 0, Width - 1, Height - 1);
        using var path = Theme.Rounded(r, Height / 2);
        if (_primary)
        {
            using var fill = new SolidBrush(_hover ? Theme.GoldLight : Theme.Gold);
            g.FillPath(fill, path);
        }
        else
        {
            using var pen = new Pen(_hover ? Theme.Ink : Theme.Subtle, 1f);
            if (_hover) { using var f = new SolidBrush(Color.FromArgb(18, 255, 255, 255)); g.FillPath(f, path); }
            g.DrawPath(pen, path);
        }
        TextRenderer.DrawText(g, Text, Font, r, _primary ? Color.Black : Theme.Ink,
            TextFormatFlags.HorizontalCenter | TextFormatFlags.VerticalCenter | TextFormatFlags.NoPadding);
    }
}

/// <summary>
/// Whether games are being recorded, beside Activity in the bottom bar (2026-11-03): lit red while
/// a game records, a green dot when the next one will, amber when something will stop it (the reason
/// in its tooltip and a click away), grey when recording is off.
/// </summary>
internal sealed class RecordLight : Button
{
    public enum State { Off, Ready, Recording, Problem }

    private static readonly Color Red = Color.FromArgb(239, 68, 68);
    private static readonly Color Green = Color.FromArgb(74, 222, 128);
    private static readonly Color Amber = Color.FromArgb(245, 158, 11);
    private readonly ToolTip _tip = new();
    private bool _hover;

    public State Current { get; private set; } = State.Off;
    public string? Why { get; private set; }

    public RecordLight()
    {
        Font = new Font("Segoe UI Semibold", 9.75f);
        FlatStyle = FlatStyle.Flat;
        FlatAppearance.BorderSize = 0;
        Cursor = Cursors.Hand;
        Margin = new Padding(8, 0, 0, 0);
        AutoSize = false;
        Height = 36;
        SetStyle(ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.UserPaint | ControlStyles.SupportsTransparentBackColor, true);
        BackColor = Color.Transparent;
        MouseEnter += (_, _) => { _hover = true; Invalidate(); };
        MouseLeave += (_, _) => { _hover = false; Invalidate(); };
        Set(State.Off, null);
    }

    public void Set(State state, string? why)
    {
        if (state == Current && why == Why && Text != "") return;
        Current = state;
        Why = why;
        Text = state switch
        {
            State.Recording => "Recording",
            State.Ready => "Ready to record",
            State.Problem => "Not recording",
            _ => "Recording off",
        };
        Width = TextRenderer.MeasureText(Text, Font).Width + 52;
        _tip.SetToolTip(this, state switch
        {
            State.Recording => "Recording this game with OBS.",
            State.Ready => "The next arena game will be recorded with OBS.",
            State.Problem => why ?? "The next game will not be recorded.",
            _ => "Recording is off. Click to turn it on in Settings.",
        });
        Invalidate();
    }

    protected override void OnPaint(PaintEventArgs e)
    {
        var g = e.Graphics;
        g.SmoothingMode = SmoothingMode.AntiAlias;
        g.Clear(Parent?.BackColor ?? Theme.Panel);
        var r = new Rectangle(0, 0, Width - 1, Height - 1);
        using var path = Theme.Rounded(r, Height / 2);
        var (dot, ink, edge) = Current switch
        {
            State.Recording => (Red, Theme.Ink, Red),
            State.Ready => (Green, Theme.Ink, Theme.Subtle),
            State.Problem => (Amber, Amber, Amber),
            _ => (Theme.Subtle, Theme.Muted, Theme.Subtle),
        };
        if (Current == State.Recording)
        {
            using var glow = new SolidBrush(Color.FromArgb(48, Red));
            g.FillPath(glow, path);
        }
        else if (_hover)
        {
            using var f = new SolidBrush(Color.FromArgb(18, 255, 255, 255));
            g.FillPath(f, path);
        }
        using (var pen = new Pen(_hover ? Theme.Ink : edge, 1f)) g.DrawPath(pen, path);
        using (var b = new SolidBrush(dot)) g.FillEllipse(b, 16, Height / 2 - 5, 10, 10);
        TextRenderer.DrawText(g, Text, Font, new Rectangle(32, 0, Width - 40, Height), ink,
            TextFormatFlags.Left | TextFormatFlags.VerticalCenter | TextFormatFlags.NoPadding);
    }

    protected override void Dispose(bool disposing)
    {
        if (disposing) _tip.Dispose();
        base.Dispose(disposing);
    }
}

/// <summary>A panel with rounded corners on the black frame, as Spotify's.</summary>
internal sealed class RoundPanel : Panel
{
    public int Radius { get; set; } = 8;
    public Color Fill { get; set; } = Theme.Panel;

    public RoundPanel()
    {
        SetStyle(ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.ResizeRedraw | ControlStyles.UserPaint, true);
        BackColor = Theme.Frame;
    }

    protected override void OnPaint(PaintEventArgs e)
    {
        e.Graphics.SmoothingMode = SmoothingMode.AntiAlias;
        e.Graphics.Clear(Theme.Frame);
        using var path = Theme.Rounded(new Rectangle(0, 0, Width - 1, Height - 1), Radius);
        using var b = new SolidBrush(Fill);
        e.Graphics.FillPath(b, path);
    }
}

/// <summary>
/// The games that are on (2026-11-06; any number since 0.8.0): one pill under the wordmark, the open game
/// white. Each game has its own pages; the menu under it changes with it.
/// </summary>
internal sealed class SectionSwitch : Control
{
    private IReadOnlyList<Game> _games = [];
    private string _open = "";
    private int _hover = -1;

    /// <summary>The player clicked another game.</summary>
    public event Action<Game>? Picked;

    public SectionSwitch()
    {
        Height = 44;
        Cursor = Cursors.Hand;
        Font = new Font("Segoe UI Semibold", 10f);
        BackColor = Theme.Panel;
        SetStyle(ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.UserPaint | ControlStyles.ResizeRedraw, true);
        MouseMove += (_, e) => { var h = At(e.X); if (h != _hover) { _hover = h; Invalidate(); } };
        MouseLeave += (_, _) => { _hover = -1; Invalidate(); };
        MouseClick += (_, e) => { if (At(e.X) is >= 0 and var i && _games[i].Id != _open) Picked?.Invoke(_games[i]); };
    }

    /// <summary>The games that are on and the one that is open. One game needs no switch.</summary>
    public void Set(IReadOnlyList<Game> games, string open)
    {
        Visible = games.Count > 1;
        if (open == _open && games.SequenceEqual(_games)) return;
        _games = games;
        _open = open;
        Invalidate();
    }

    private int At(int x) => _games.Count == 0 ? -1 : Math.Clamp(x * _games.Count / Math.Max(1, Width), 0, _games.Count - 1);

    protected override void OnPaint(PaintEventArgs e)
    {
        var g = e.Graphics;
        g.SmoothingMode = SmoothingMode.AntiAlias;
        g.Clear(Theme.Panel);
        if (_games.Count == 0) return;
        var outer = new Rectangle(6, 4, Width - 13, Height - 12);
        using (var path = Theme.Rounded(outer, outer.Height / 2))
        using (var fill = new SolidBrush(Theme.Raised))
            g.FillPath(fill, path);
        const TextFormatFlags flags = TextFormatFlags.NoPadding | TextFormatFlags.VerticalCenter | TextFormatFlags.EndEllipsis;
        const int badge = 16, gap = 7;
        var each = outer.Width / _games.Count;
        for (var i = 0; i < _games.Count; i++)
        {
            var r = new Rectangle(outer.X + i * each + 3, outer.Y + 3, each - 6, outer.Height - 6);
            var open = _games[i].Id == _open;
            if (open)
            {
                using var path = Theme.Rounded(r, r.Height / 2);
                using var fill = new SolidBrush(Color.White);
                g.FillPath(fill, path);
            }
            var text = Math.Min(TextRenderer.MeasureText(g, _games[i].Short, Font, new Size(int.MaxValue, r.Height), TextFormatFlags.NoPadding).Width, r.Width - badge - gap - 12);
            var x = r.X + (r.Width - badge - gap - text) / 2;
            Games.DrawBadge(g, _games[i].Id, new Rectangle(x, r.Y + (r.Height - 18) / 2, badge, 18), open ? Color.Black : _games[i].Colour);
            TextRenderer.DrawText(g, _games[i].Short, Font, new Rectangle(x + badge + gap, r.Y, text + 2, r.Height), open ? Color.Black : i == _hover ? Theme.Ink : Theme.Muted, flags);
        }
    }
}

/// <summary>One row of the navigation: an icon and a name; white when it is the open page.</summary>
internal sealed class NavItem : Control
{
    private bool _hover;
    public bool Active { get; set; }

    /// <summary>A gold dot after the name: something is happening there now ("This game" in an arena).</summary>
    public bool Dot { get; set; }

    public string Glyph { get; }

    public NavItem(string glyph, string text)
    {
        Glyph = glyph;
        Text = text;
        Height = 40;
        Cursor = Cursors.Hand;
        Font = new Font("Segoe UI Semibold", 11f);
        BackColor = Theme.Panel;
        SetStyle(ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.UserPaint | ControlStyles.ResizeRedraw, true);
        MouseEnter += (_, _) => { _hover = true; Invalidate(); };
        MouseLeave += (_, _) => { _hover = false; Invalidate(); };
    }

    protected override void OnPaint(PaintEventArgs e)
    {
        var g = e.Graphics;
        g.SmoothingMode = SmoothingMode.AntiAlias;
        g.Clear(Theme.Panel);
        if (Active)
        {
            using var path = Theme.Rounded(new Rectangle(0, 2, Width - 1, Height - 5), 6);
            using var fill = new SolidBrush(Theme.Raised);
            g.FillPath(fill, path);
            using var bar = new SolidBrush(Theme.Gold);
            g.FillRectangle(bar, 0, 10, 3, Height - 20);
        }
        var color = Active || _hover ? Theme.Ink : Theme.Muted;
        TextRenderer.DrawText(g, Glyph, Theme.Icons, new Rectangle(14, 0, 28, Height), color, TextFormatFlags.VerticalCenter | TextFormatFlags.HorizontalCenter);
        TextRenderer.DrawText(g, Text, Font, new Rectangle(52, 0, Width - 56, Height), color, TextFormatFlags.VerticalCenter | TextFormatFlags.EndEllipsis);
        if (Dot)
        {
            var x = 52 + TextRenderer.MeasureText(g, Text, Font).Width + 4;
            using var dot = new SolidBrush(Theme.Gold);
            g.FillEllipse(dot, x, Height / 2 - 4, 8, 8);
        }
    }
}

/// <summary>
/// A right-click menu in the app's colours (0.6.36, the clip menu), not Windows' white one: dark,
/// a lighter row under the mouse, roomy rows, and Delete in red.
/// </summary>
internal static class DarkMenu
{
    public static ContextMenuStrip Create()
    {
        var menu = new ContextMenuStrip
        {
            Renderer = new Renderer(),
            ShowImageMargin = false,
            BackColor = Theme.Raised,
            ForeColor = Theme.Ink,
            Font = new Font("Segoe UI", 10f),
            Padding = new Padding(4),
        };
        return menu;
    }

    public static ToolStripMenuItem Item(ContextMenuStrip menu, string text, Action click, string? keys = null, bool danger = false, bool bold = false)
    {
        var item = new ToolStripMenuItem(text)
        {
            ShortcutKeyDisplayString = keys,
            ForeColor = danger ? Theme.Lost : Theme.Ink,
            Padding = new Padding(6, 5, 6, 5),
            Font = bold ? new Font("Segoe UI Semibold", 10f) : menu.Font,
        };
        item.Click += (_, _) => click();
        menu.Items.Add(item);
        return item;
    }

    public static void Line(ContextMenuStrip menu) => menu.Items.Add(new ToolStripSeparator());

    private sealed class Colours : ProfessionalColorTable
    {
        public override Color ToolStripDropDownBackground => Theme.Raised;
        public override Color MenuBorder => Theme.Line;
        public override Color MenuItemBorder => Theme.Selected;
        public override Color MenuItemSelected => Theme.Selected;
        public override Color MenuItemSelectedGradientBegin => Theme.Selected;
        public override Color MenuItemSelectedGradientEnd => Theme.Selected;
        public override Color ImageMarginGradientBegin => Theme.Raised;
        public override Color ImageMarginGradientMiddle => Theme.Raised;
        public override Color ImageMarginGradientEnd => Theme.Raised;
        public override Color SeparatorDark => Theme.Line;
        public override Color SeparatorLight => Theme.Raised;
    }

    private sealed class Renderer : ToolStripProfessionalRenderer
    {
        public Renderer() : base(new Colours()) { RoundedEdges = false; }

        protected override void OnRenderItemText(ToolStripItemTextRenderEventArgs e)
        {
            // the shortcut ("F2", "Del") quieter than the item's own words
            if (e.Item is ToolStripMenuItem m && e.Text == m.ShortcutKeyDisplayString) e.TextColor = Theme.Subtle;
            else e.TextColor = e.Item.ForeColor;
            base.OnRenderItemText(e);
        }

        protected override void OnRenderSeparator(ToolStripSeparatorRenderEventArgs e)
        {
            var y = e.Item.Height / 2;
            using var pen = new Pen(Theme.Line);
            e.Graphics.DrawLine(pen, 8, y, e.Item.Width - 8, y);
        }
    }
}
