namespace MindCollector.Desktop;

/// <summary>
/// Settings in sections (five in 0.7.0; Games since 0.8.0, and a game's own section only while it's on) (0.7.0, 2026-12-28; before, eighteen in one long form with arena and Forever
/// mixed). Every change is kept as it is made, so there is no Save button. A slider is kept once the mouse
/// lets go, and a video limit below what is already on disk asks first, as it will delete videos.
/// </summary>
internal sealed class SettingsForm : Form
{
    /// <summary>What About's buttons do in the main window. Null in --settings-shot.</summary>
    public sealed record Doors(Func<Task> Update, Action Activity, Action Website);

    private static readonly (string Name, string Glyph)[] Sections =
        [("Account", "\uE77B"), ("Games", "\uE71D"), ("Arena games", "\uE7FC"), ("Recording", "\uE714"), ("WoW Forever", "\uE909"), ("StarCraft II", "\uE945"), ("About", "\uE946")];

    private readonly AppSettings _settings;
    private readonly Doors? _doors;
    private readonly Dictionary<string, NavItem> _nav = [];
    private readonly Label _title = new() { AutoSize = true, Font = new Font("Segoe UI", 17f, FontStyle.Bold), ForeColor = Theme.Ink, Margin = new Padding(0, 0, 0, 4) };
    private readonly Label _status = new() { AutoSize = true, ForeColor = Theme.Muted, Margin = new Padding(0, 0, 0, 8) };
    private readonly ScrollPanel _pane = new() { Dock = DockStyle.Fill, AutoScroll = true, Padding = new Padding(24, 4, 24, 16) };
    private readonly System.Windows.Forms.Timer _later = new() { Interval = 400 };
    private readonly Dictionary<string, Action> _waiting = [];
    private string _section = "Account";

    public SettingsForm(AppSettings settings, string section = "Account", Doors? doors = null)
    {
        _settings = settings;
        _doors = doors;
        Text = "MindCollector settings";
        Icon = Theme.AppIcon();
        Theme.DarkTitleBar(this);
        BackColor = Theme.Panel;
        ForeColor = Theme.Ink;
        Font = Theme.Ui;
        StartPosition = FormStartPosition.CenterParent;
        FormBorderStyle = FormBorderStyle.Sizable;
        MaximizeBox = MinimizeBox = false;
        ClientSize = new Size(840, 620);
        MinimumSize = new Size(720, 400);
        KeyPreview = true;
        KeyDown += (_, e) => { if (e.KeyCode == Keys.Escape) Close(); };

        var nav = new Panel { Dock = DockStyle.Left, Width = 200, BackColor = Theme.Panel, Padding = new Padding(10, 18, 10, 10) };
        foreach (var (name, glyph) in Sections.Reverse())
        {
            var item = new NavItem(glyph, name) { Dock = DockStyle.Top, TabStop = true };
            item.Click += (_, _) => Open(name);
            _nav[name] = item;
            nav.Controls.Add(item);
        }
        var head = new FlowLayoutPanel { Dock = DockStyle.Top, FlowDirection = FlowDirection.TopDown, WrapContents = false, AutoSize = true, Padding = new Padding(24, 20, 24, 0) };
        head.Controls.AddRange([_title, _status]);
        head.SizeChanged += (_, _) => _status.MaximumSize = new Size(Math.Max(200, head.Width - 48), 0);
        var line = new Panel { Dock = DockStyle.Left, Width = 1, BackColor = Theme.Line };
        Controls.Add(_pane);
        Controls.Add(head);
        Controls.Add(line);
        Controls.Add(nav);

        ShowSections();
        _later.Tick += (_, _) => { if (MouseButtons == MouseButtons.None) Commit(); };
        FormClosing += (_, _) => Commit();
        Open(Sections.Any(s => s.Name == section) && Offered(section) ? section : "Account");
    }

    /// <summary>A game's section goes with the game, and Recording with the last game that is recorded.</summary>
    private bool Offered(string section) => section switch
    {
        "Games" => _settings.Games is { Count: > 0 },   // a new player picks on the first page
        "Recording" => _settings.Plays(Games.Wow) || _settings.Plays(Games.Forever),
        "StarCraft II" => _settings.Plays(Games.Sc2),
        "Arena games" => _settings.Plays(Games.Wow),
        "WoW Forever" => _settings.Plays(Games.Forever),
        _ => true,
    };

    private void ShowSections()
    {
        foreach (var (name, item) in _nav) item.Visible = Offered(name);
    }

    // ------------------------------------------------------------------ the sections

    private void Open(string section, bool keepStatus = false)
    {
        Commit();
        _section = section;
        _title.Text = section;
        if (!keepStatus) Say("", Theme.Muted);
        foreach (var (name, item) in _nav) { item.Active = name == section; item.Invalidate(); }
        var rows = section switch
        {
            "Account" => Account(),
            "Games" => GameRows(),
            "Arena games" => Arena(),
            "Recording" => Recording(),
            "WoW Forever" => Forever(),
            "StarCraft II" => Sc2(),
            _ => About(),
        };
        _pane.SuspendLayout();
        while (_pane.Controls.Count > 0) _pane.Controls[0].Dispose();
        foreach (var row in rows.Reverse()) _pane.Controls.Add(row);   // docked last-added first
        _pane.ResumeLayout();
    }

    private Control[] Account()
    {
        var connected = !string.IsNullOrEmpty(_settings.Key);
        var starts = Toggle(Installer.StartsWithWindows(), Installer.StartWithWindows);
        var startHelp = "It opens minimised to the taskbar.";
#if STORE
        if (StoreStartup.State() == Windows.ApplicationModel.StartupTaskState.DisabledByUser)
        {
            starts.Enabled = false;
            startHelp = "It's turned off in Task Manager > Startup apps. Turn it on there.";
        }
#endif
        return
        [
            Row("Your account", connected ? "This PC is connected to MindCollector." : "Not connected yet. Your browser opens and does the rest.",
                Press(connected ? "Connect again" : "Connect", () => { DialogResult = DialogResult.Retry; Close(); }, primary: !connected)),
            Row("Start with Windows", startHelp, starts),
            Row("Send problem reports", "Errors, crashes and a daily check-in, which also says which games you have on. Nothing from your games or files is sent.",
                Toggle(_settings.ReportProblems, on => _settings.ReportProblems = on)),
        ];
    }

    /// <summary>Each game with its switch. The last one on can't be turned off: the app would have nothing to show.</summary>
    private Control[] GameRows()
    {
        var on = Games.On(_settings);
        var rows = Games.All.Select(g =>
        {
            var last = on.Count == 1 && on[0] == g;
            var toggle = Toggle(on.Contains(g), yes =>
            {
                _settings.Games = Games.Known(yes ? [.. _settings.Games ?? [], g.Id] : (_settings.Games ?? []).Where(id => id != g.Id));
                ShowSections();
                Again();
            });
            if (last) toggle.Enabled = false;
            return Row(g.Name, last ? g.Covers + " One game has to stay on." : g.Covers, toggle, badge: g);
        });
        return [.. rows, Row("Turning a game off", "Its pages go and the app stops working on it. Your games, videos and notes are kept, and so is any addon already in WoW.", new Control { Size = Size.Empty })];
    }

    private Control[] Arena() =>
    [
        Row("WoW's Logs folder", _settings.WowLogsDir ?? "Not found yet. It's usually World of Warcraft\\_retail_\\Logs.",
            Pick(_settings.WowLogsDir, dir => _settings.WowLogsDir = dir), warn: _settings.WowLogsDir == null),
        Row("MindCollector addon", "It turns combat logging on when you enter an arena.", Press("Install again", InstallAddon)),
        Row("Tidy up combat logs", "Moves a log out of WoW's folder after all of it is sent and WoW has closed.",
            Toggle(_settings.MoveLogs, on => { _settings.MoveLogs = on; Again(); })),
        Row("Move them to", _settings.MoveTo is { Length: > 0 } to ? to : "No folder chosen yet.",
            Pick(_settings.MoveTo, dir => _settings.MoveTo = dir), on: _settings.MoveLogs),
    ];

    private Control[] Recording()
    {
        var installed = ObsSetup.ExePath() != null;
        var obs = Theme.Button(installed ? "Set up again" : "Set up OBS", primary: !installed);
        obs.Click += async (_, _) => await SetUpObsAsync(obs);
        return
        [
            Row("OBS Studio", installed ? "Installed. Setting it up again checks everything and makes a short test recording."
                : "The app records with OBS, which is free. This installs it and sets it up for you.", obs),
            .. _settings.Plays(Games.Wow) ? [Row("Record arena games", "Starts when you zone in and stops when the game ends.",
                Toggle(_settings.RecordGames, on => { _settings.RecordGames = on; Again(); }))] : Array.Empty<Control>(),
            Row("Only record the game", "Uses an OBS Game Capture if your OBS scene shows the whole screen.",
                Toggle(_settings.ObsGameCapture, on => _settings.ObsGameCapture = on)),
            Row("Only record WoW's sound", "Leaves out voice chat and music.",
                Toggle(_settings.RecordSound != "everything", on => _settings.RecordSound = on ? "wow" : "everything")),
            Row("Save videos to", Recorder.VideosDir(_settings), Pick(Recorder.VideosDir(_settings), dir => _settings.VideosDir = dir)),
            Row("Space for videos", "When they take more than this, the oldest ones the app recorded are deleted.", LimitSlider()),
        ];
    }

    private Control[] Forever() =>
    [
        Row("Save PvP fights", "Saves a clip of each fight in WoW Forever. It needs OBS, which you can set up under Recording.",
            Toggle(_settings.RecordForever, on => { _settings.RecordForever = on; Again(); })),
        Row("Before the fight", "How much to keep before the first hit.",
            Slide("lead", 0, 120, 5, _settings.ForeverLeadSeconds, v => $"{v} s", v => _settings.ForeverLeadSeconds = v), on: _settings.RecordForever),
        Row("After the fight", "How much to keep after the last hit.",
            Slide("tail", 0, 60, 1, _settings.ForeverTailSeconds, v => $"{v} s", v => _settings.ForeverTailSeconds = v), on: _settings.RecordForever),
        Row("Share fight logs", "Sends the combat log lines of your saved fights, which helps us find fights better. No video is sent.",
            Toggle(_settings.ShareForeverFights, on => _settings.ShareForeverFights = on), on: _settings.RecordForever),
        Row("Auction House addon", "Shows prices, professions and what you've looked at.",
            Toggle(_settings.ForeverObserver, on => { _settings.ForeverObserver = on; Again(); })),
        Row("Share auction scans", "You share the prices you scan and get everyone else's back.",
            Toggle(_settings.ShareScans, on => _settings.ShareScans = on), on: _settings.ForeverObserver),
    ];

    private Control[] Sc2()
    {
        Games.Found(_settings, Games.Sc2);   // just turned on: it may not have been looked for yet
        return
        [
            Row("Replays folder", _settings.Sc2Dir ?? "Not found yet. It's usually Documents\\StarCraft II\\Accounts.",
                Pick(_settings.Sc2Dir, dir => _settings.Sc2Dir = dir), warn: _settings.Sc2Dir == null || !Directory.Exists(_settings.Sc2Dir)),
            Row("Open new reviews", "When a game ends, its review opens in the app. It won't come up over your game.",
                Toggle(_settings.Sc2OpenNew, on => _settings.Sc2OpenNew = on)),
        ];
    }

    private Control[] About() =>
    [
        Row($"Version {Application.ProductVersion.Split('+')[0]}", "Updates install themselves when your game is closed. Checking also puts the addons right.",
            Press("Check for updates", () => { if (_doors != null) _ = _doors.Update(); })),
        Row("Activity", "Everything the app has sent, saved or skipped.", Press("Open", () => _doors?.Activity())),
        Row("Your games on the website", "The same pages, in your browser.", Press("Open", () => _doors?.Website())),
        Row("Website key", "Connect fills this in for you. You only need it if Connect doesn't work.", Press("Enter a key", async () => await EnterKeyAsync())),
        Row("Website address", _settings.ServerUrl, Press("Change", async () => await EnterServerAsync())),
    ];

    // ------------------------------------------------------------------ keeping changes

    /// <summary>Writes the settings, with any slider still waiting for the mouse.</summary>
    private void Commit()
    {
        _later.Stop();
        var waiting = _waiting.Values.ToList();
        _waiting.Clear();
        foreach (var apply in waiting) apply();
        _settings.Save();
    }

    private void Kept()
    {
        Commit();
        Say("Saved", Theme.Won);
    }

    /// <summary>The section drawn again, once the click that asked has finished: a row turned on or off changes others.</summary>
    private void Again() => BeginInvoke(() => Open(_section, keepStatus: true));

    private void Say(string text, Color color)
    {
        _status.Text = text;
        _status.ForeColor = color;
    }

    private void InstallAddon()
    {
        try
        {
            var outcome = AddonInstaller.Ensure(_settings.WowLogsDir, replaceDifferent: true);
            Say(outcome.Message, outcome.State == AddonInstaller.State.NoWow ? Theme.Lost : Theme.Won);
        }
        catch (Exception e) { Say($"Could not install the addon: {e.Message}", Theme.Lost); }
    }

    private async Task EnterKeyAsync()
    {
        if (Ask("Website key", "Paste the key from Your games > Upload on the website.", "", secret: true) is not { Length: > 0 } key) return;
        if (await WorksAsync(_settings.ServerUrl, key)) { _settings.Key = key; Kept(); }
    }

    private async Task EnterServerAsync()
    {
        if (Ask("Website address", "Leave this as it is unless you've been told to change it.", _settings.ServerUrl) is not { Length: > 0 } url) return;
        url = url.TrimEnd('/');
        if (!Uri.TryCreate(url, UriKind.Absolute, out var uri) || uri.Scheme is not ("http" or "https")) { Say("That isn't a website address.", Theme.Lost); return; }
        if (!string.IsNullOrEmpty(_settings.Key) && !await WorksAsync(url, _settings.Key)) return;
        _settings.ServerUrl = url;
        Kept();
        Again();
    }

    /// <summary>The key is checked with the website before it is kept, so a typo shows here and not later.</summary>
    private async Task<bool> WorksAsync(string server, string key)
    {
        Say("Checking with the website\u2026", Theme.Muted);
        try
        {
            using var api = new ApiClient(server, key);
            await api.VersionAsync(CancellationToken.None);
            return true;
        }
        catch (ApiClient.KeyRejectedException e) { Say(e.Message, Theme.Lost); }
        catch (Exception e) { Say($"Could not reach the website: {e.Message}", Theme.Lost); }
        return false;
    }

    // ------------------------------------------------------------------ the pieces

    /// <summary>A setting: its name, what it does under it, and its control on the right.</summary>
    private static Control Row(string title, string help, Control control, bool on = true, bool warn = false, Game? badge = null)
    {
        var row = new TableLayoutPanel { Dock = DockStyle.Top, ColumnCount = 2, RowCount = 2, AutoSize = true, AutoSizeMode = AutoSizeMode.GrowAndShrink, Padding = new Padding(0, 13, 0, 13) };
        row.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100));
        row.ColumnStyles.Add(new ColumnStyle(SizeType.AutoSize));
        row.Controls.Add(new Label { Text = title, AutoSize = true, Font = Theme.Bold, ForeColor = on ? Theme.Ink : Theme.Subtle, Margin = new Padding(0, 0, 16, 2) }, 0, 0);
        row.Controls.Add(new Label { Text = help, AutoSize = true, UseMnemonic = false, ForeColor = warn ? Theme.Gold : on ? Theme.Muted : Theme.Subtle, Margin = new Padding(0, 0, 16, 0) }, 0, 1);
        control.Anchor = AnchorStyles.Right;
        control.AccessibleName = title;
        if (!on) control.Enabled = false;
        row.Controls.Add(control, 1, 0);
        row.SetRowSpan(control, 2);
        if (badge != null) row.Padding = new Padding(50, 13, 0, 13);
        row.Paint += (_, e) =>
        {
            using var pen = new Pen(Theme.Line);
            e.Graphics.DrawLine(pen, 0, row.Height - 1, row.Width, row.Height - 1);
            if (badge != null) Games.DrawBadge(e.Graphics, badge.Id, new Rectangle(0, (row.Height - 38) / 2, 34, 38), badge.Colour);
        };
        return row;
    }

    private ToggleSwitch Toggle(bool on, Action<bool> set)
    {
        var t = new ToggleSwitch { Checked = on };
        t.CheckedChanged += (_, _) => { set(t.Checked); Kept(); };
        return t;
    }

    private static Button Press(string text, Action click, bool primary = false)
    {
        var b = Theme.Button(text, primary);
        b.Click += (_, _) => click();
        return b;
    }

    private Button Pick(string? now, Action<string> set) => Press("Change", () =>
    {
        using var d = new FolderBrowserDialog();
        if (Directory.Exists(now)) d.SelectedPath = now;
        if (d.ShowDialog(this) != DialogResult.OK) return;
        set(d.SelectedPath);
        Kept();
        Again();
    });

    private Control Slide(string name, int min, int max, int step, int value, Func<int, string> show, Action<int> set)
    {
        var text = new Label { AutoSize = false, Width = 64, Height = 30, TextAlign = ContentAlignment.MiddleRight, Font = Theme.Bold, Text = show(value) };
        var bar = new GoldSlider(min, max, step, value) { AccessibleName = name };
        bar.ValueChanged += (_, _) =>
        {
            text.Text = show(bar.Value);
            _waiting[name] = () => { set(bar.Value); Say("Saved", Theme.Won); };
            _later.Stop();
            _later.Start();
        };
        var both = new FlowLayoutPanel { AutoSize = true, WrapContents = false, Margin = Padding.Empty };
        both.Controls.AddRange([bar, text]);
        return both;
    }

    /// <summary>In tens of GB, 0 keeping everything. A limit below what is there now deletes videos, so it asks.</summary>
    private Control LimitSlider()
    {
        var now = _settings.VideoLimitGb;
        return Slide("limit", 0, Math.Max(50, (now + 9) / 10), 1, (now + 9) / 10, v => v == 0 ? "Keep all" : $"{v * 10} GB", v =>
        {
            var gb = v * 10;
            if (gb == _settings.VideoLimitGb) return;
            var used = gb == 0 ? 0 : UsedGb();
            if (gb > 0 && used > gb && MessageBox.Show(this,
                    $"Your videos take {used:N0} GB now. With a limit of {gb} GB, about {used - gb:N0} GB of the oldest ones will be deleted the next time a video is saved.\n\nSet the limit to {gb} GB?",
                    "Space for videos", MessageBoxButtons.YesNo, MessageBoxIcon.Warning, MessageBoxDefaultButton.Button2) != DialogResult.Yes)
            {
                if (!IsDisposed && IsHandleCreated) Again();
                return;
            }
            _settings.VideoLimitGb = gb;
        });
    }

    private double UsedGb()
    {
        try
        {
            return new DirectoryInfo(Recorder.VideosDir(_settings)).EnumerateFiles("*", SearchOption.AllDirectories)
                .Where(f => f.Extension.ToLowerInvariant() is ".mp4" or ".mkv" or ".mov").Sum(f => (double)f.Length) / 1073741824.0;
        }
        catch { return 0; }
    }

    private string? Ask(string title, string help, string value, bool secret = false)
    {
        using var f = new Form { Text = title, Icon = Theme.AppIcon(), BackColor = Theme.Panel, ForeColor = Theme.Ink, Font = Theme.Ui, ClientSize = new Size(460, 160), FormBorderStyle = FormBorderStyle.FixedDialog, MaximizeBox = false, MinimizeBox = false, StartPosition = FormStartPosition.CenterParent };
        Theme.DarkTitleBar(f);
        var box = new TextBox { Location = new Point(20, 58), Width = 420, Text = value, UseSystemPasswordChar = secret, BackColor = Theme.Raised, ForeColor = Theme.Ink, BorderStyle = BorderStyle.FixedSingle, AccessibleName = title };
        var ok = Theme.Button("Save", primary: true);
        var no = Theme.Button("Cancel");
        ok.DialogResult = DialogResult.OK;
        no.DialogResult = DialogResult.Cancel;
        ok.Location = new Point(440 - ok.Width, 106);
        no.Location = new Point(ok.Left - 10 - no.Width, 106);
        f.Controls.AddRange([new Label { Text = help, AutoSize = true, MaximumSize = new Size(420, 0), Location = new Point(20, 18), ForeColor = Theme.Muted }, box, no, ok]);
        f.AcceptButton = ok;
        f.CancelButton = no;
        return f.ShowDialog(this) == DialogResult.OK ? box.Text.Trim() : null;
    }

    /// <summary>No taller than the screen it opens on, and wholly on it, centred over the app.</summary>
    protected override void OnLoad(EventArgs e)
    {
        base.OnLoad(e);
        var area = Screen.FromControl(Owner ?? (Control)this).WorkingArea;
        Height = Math.Min(Height, area.Height);
        if (StartPosition == FormStartPosition.Manual) return;   // --settings-shot places it off screen
        var x = Owner == null ? area.Left + (area.Width - Width) / 2 : Owner.Left + (Owner.Width - Width) / 2;
        var y = Owner == null ? area.Top + (area.Height - Height) / 2 : Owner.Top + (Owner.Height - Height) / 2;
        StartPosition = FormStartPosition.Manual;
        Location = new Point(Math.Clamp(x, area.Left, Math.Max(area.Left, area.Right - Width)),
            Math.Clamp(y, area.Top, Math.Max(area.Top, area.Bottom - Height)));
    }

    /// <summary>Windows' dark scrollbar (Windows 10 1809+), not the white default, as in LibraryList.</summary>
    private sealed class ScrollPanel : Panel
    {
        [System.Runtime.InteropServices.DllImport("uxtheme.dll", CharSet = System.Runtime.InteropServices.CharSet.Unicode)]
        private static extern int SetWindowTheme(IntPtr hwnd, string? app, string? idList);

        protected override void OnHandleCreated(EventArgs e)
        {
            base.OnHandleCreated(e);
            try { SetWindowTheme(Handle, "DarkMode_Explorer", null); } catch { }
        }
    }

    /// <summary>
    /// Installs OBS if it's missing, then ObsCheck: sets it up, restarts it when a setting needs that
    /// (asking first), and tests a short recording (and a Forever replay save when that's ticked)
    /// before it says ready. Ticks "Record each arena game" when it all works.
    /// </summary>
    private async Task SetUpObsAsync(Button button)
    {
        button.Enabled = false;
        _status.Text = "Setting up OBS…";
        _status.ForeColor = Theme.Muted;
        try
        {
            // No OBS yet: offer to install it, then carry on with the setup (2026-11-12).
            if (ObsSetup.ExePath() == null)
            {
                var answer = MessageBox.Show(this,
                    "OBS Studio isn't installed, and the app records your games with it.\n\n" +
                    "Install it now? It's free (from OBS Project, about 150 MB), installed by Windows' own installer. " +
                    "Windows will ask for permission. It takes a minute or two.",
                    "Install OBS Studio?", MessageBoxButtons.YesNo, MessageBoxIcon.Question);
                if (answer != DialogResult.Yes)
                {
                    _status.Text = "OBS isn't installed, so games won't be recorded. Click Set up OBS any time to install it.";
                    _status.ForeColor = Theme.Gold;
                    return;
                }
                _status.Text = "Installing OBS… (a minute or two; say yes when Windows asks)";
                var (ok, said) = await ObsInstaller.InstallAsync(CancellationToken.None);
                if (!ok)
                {
                    _status.Text = said;
                    _status.ForeColor = Theme.Lost;
                    return;
                }
                _status.Text = "OBS is installed. Setting it up…";
            }

            // Set up and prove it (ObsCheck, 2026-11-12): fixes what it can, restarts OBS when a setting
            // needs it (asking first), then a short test recording, checked, before it says ready.
            // Off the window's thread; questions and progress come back to it.
            bool Ask(string question) => (bool)Invoke(() => MessageBox.Show(this, question, "MindCollector: OBS",
                MessageBoxButtons.YesNo, MessageBoxIcon.Question) == DialogResult.Yes);
            void Progress(string line) => BeginInvoke(() => { _status.Text = line; _status.ForeColor = Theme.Muted; });
            var forever = _settings.RecordForever && _settings.Plays(Games.Forever);
            var outcome = await Task.Run(() => ObsCheck.SetUpAndTestAsync(_settings, forever, Ask, Progress, CancellationToken.None));
            if (outcome.Ready)
            {
                if (_settings.Plays(Games.Wow)) _settings.RecordGames = true;
                Commit();
                _status.Text = "Ready: " + string.Join(" ", outcome.Lines.Where(l => l.StartsWith("Arena") || l.StartsWith("Forever") || l.StartsWith("WoW isn't")));
                _status.ForeColor = Theme.Won;
            }
            else
            {
                _status.Text = outcome.Lines.LastOrDefault() ?? "OBS isn't ready.";
                _status.ForeColor = Theme.Lost;
            }
        }
        catch (Exception e)
        {
            _status.Text = $"Could not set up OBS: {e.Message}";
            _status.ForeColor = Theme.Lost;
        }
        finally
        {
            button.Enabled = true;
            if (_section == "Recording") Open("Recording", keepStatus: true);
        }
    }

    protected override void Dispose(bool disposing)
    {
        if (disposing) _later.Dispose();
        base.Dispose(disposing);
    }
}

/// <summary>A slider in the app's colours: drag it, click along it, or use the arrow keys.</summary>
internal sealed class GoldSlider : Control
{
    private const int Edge = 9;
    private readonly int _min, _max, _step;

    public int Value { get; private set; }
    public event EventHandler? ValueChanged;

    public GoldSlider(int min, int max, int step, int value)
    {
        (_min, _max, _step) = (min, max, step);
        Value = Math.Clamp(value, min, max);
        Size = new Size(160, 30);
        Cursor = Cursors.Hand;
        TabStop = true;
        AccessibleRole = AccessibleRole.Slider;
        SetStyle(ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.UserPaint | ControlStyles.Selectable, true);
        MouseDown += (_, e) => { Focus(); if (e.Button == MouseButtons.Left) At(e.X); };
        MouseMove += (_, e) => { if (e.Button == MouseButtons.Left) At(e.X); };
        GotFocus += (_, _) => Invalidate();
        LostFocus += (_, _) => Invalidate();
        EnabledChanged += (_, _) => Invalidate();
    }

    private void At(int x) => Set(_min + (int)Math.Round((x - Edge) * (double)(_max - _min) / (Width - Edge * 2) / _step) * _step);

    public void Set(int value)
    {
        value = Math.Clamp(value, _min, _max);
        if (value == Value) return;
        Value = value;
        Invalidate();
        ValueChanged?.Invoke(this, EventArgs.Empty);
    }

    protected override bool IsInputKey(Keys key) => key is Keys.Left or Keys.Right or Keys.Up or Keys.Down || base.IsInputKey(key);

    protected override void OnKeyDown(KeyEventArgs e)
    {
        base.OnKeyDown(e);
        if (e.KeyCode is Keys.Left or Keys.Down) Set(Value - _step);
        else if (e.KeyCode is Keys.Right or Keys.Up) Set(Value + _step);
    }

    protected override void OnPaint(PaintEventArgs e)
    {
        var g = e.Graphics;
        g.SmoothingMode = System.Drawing.Drawing2D.SmoothingMode.AntiAlias;
        g.Clear(Parent?.BackColor ?? Theme.Panel);
        var x = Edge + (int)((Width - Edge * 2) * (Value - _min) / (double)Math.Max(1, _max - _min));
        var y = Height / 2;
        using var rest = new Pen(Enabled ? Theme.Subtle : Theme.Raised, 4f);
        using var done = new Pen(Enabled ? Theme.Gold : Theme.Subtle, 4f);
        g.DrawLine(rest, Edge, y, Width - Edge, y);
        g.DrawLine(done, Edge, y, x, y);
        using var knob = new SolidBrush(Enabled ? Color.White : Theme.Subtle);
        g.FillEllipse(knob, x - 7, y - 7, 14, 14);
        if (Focused) { using var ring = new Pen(Theme.GoldLight, 2f); g.DrawEllipse(ring, x - 8, y - 8, 16, 16); }
    }
}

/// <summary>An on/off switch: gold when on. Still a CheckBox, so the keyboard and screen readers work as before.</summary>
internal sealed class ToggleSwitch : CheckBox
{
    public ToggleSwitch()
    {
        AutoSize = false;
        Size = new Size(50, 28);
        Cursor = Cursors.Hand;
        Margin = new Padding(8, 0, 0, 0);
        SetStyle(ControlStyles.AllPaintingInWmPaint | ControlStyles.OptimizedDoubleBuffer | ControlStyles.UserPaint, true);
        EnabledChanged += (_, _) => Invalidate();
    }

    protected override bool ShowFocusCues => true;

    protected override void OnPaint(PaintEventArgs e)
    {
        var g = e.Graphics;
        g.SmoothingMode = System.Drawing.Drawing2D.SmoothingMode.AntiAlias;
        g.Clear(Parent?.BackColor ?? Theme.Panel);
        var r = new Rectangle(1, 1, Width - 3, Height - 3);
        using (var path = Theme.Rounded(r, r.Height / 2))
        {
            using var fill = new SolidBrush(!Enabled ? Theme.Raised : Checked ? Theme.Gold : Theme.Subtle);
            g.FillPath(fill, path);
            if (Focused) { using var pen = new Pen(Theme.Ink, 1.5f); g.DrawPath(pen, path); }
        }
        var d = r.Height - 6;
        using var knob = new SolidBrush(Enabled ? Color.White : Theme.Subtle);
        g.FillEllipse(knob, Checked ? r.Right - d - 3 : r.X + 3, r.Y + 3, d, d);
    }
}
