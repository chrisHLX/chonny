using System.Text.Json;
using Microsoft.Web.WebView2.Core;
using Microsoft.Web.WebView2.WinForms;

namespace MindCollector.Desktop;

/// <summary>
/// The window, laid out as Spotify's desktop app (2026-10-11): the navigation and the library (the
/// player's games, or Improve, Comps, Classes pages) in rounded panels on the left, the page on the
/// right, and a bar along the bottom with the status and the Sync button. A tray icon keeps the app
/// watching the log when the window is closed.
///
/// The pages are the website's own (BuildCoachPages), fetched with the player's key and shown in
/// WebView2, Edge's engine: it draws off the window's thread, so a heavy page never freezes the app
/// the way the PowerShell app's IE11 control did with 340-icon cards (2026-10-08).
/// </summary>
internal sealed class MainForm : Form
{
    private readonly AppSettings _settings = AppSettings.Load();
    private readonly Reporter _reporter;
    private readonly Syncer _syncer;
    private readonly Recorder _recorder;
    private readonly ForeverRecorder _forever;
    private readonly MarketShare _market;
    private readonly LiveGame _live = new();
    private readonly NoteBook _notes;
    private readonly System.Windows.Forms.Timer _liveTimer = new() { Interval = 1000 };
    private readonly ComboBox _character = new() { Dock = DockStyle.Top, DropDownStyle = ComboBoxStyle.DropDownList, FlatStyle = FlatStyle.Flat, BackColor = Theme.Raised, ForeColor = Theme.Ink, Visible = false };
    private readonly Dictionary<string, System.Text.Json.JsonElement> _experience = new();
    private readonly Dictionary<string, int> _asked = new();
    private DateTime _nextPlayersAsk;
    private int _sentVersion = -1;
    private bool _notesChanged;
    private readonly HashSet<string> _warned = [];
    private bool _recording;
    private readonly RecordLight _recLight = new();
    private int _lightTick;
    private readonly LibraryList _list = new();
    private readonly ClipFilter _filter = new() { Visible = false };
    private readonly Label _libTitle = new() { Dock = DockStyle.Top, Height = 44, Font = Theme.Heading, ForeColor = Theme.Ink, BackColor = Theme.Panel, TextAlign = ContentAlignment.MiddleLeft, Padding = new Padding(10, 0, 0, 0) };
    private readonly WebView2 _view = new();
    private readonly Label _status = new() { AutoSize = true, ForeColor = Theme.Muted };
    private readonly NotifyIcon _tray = new();
    private readonly System.Windows.Forms.Timer _timer = new() { Interval = 10_000 };
    private readonly Dictionary<string, NavItem> _tabs = new();
    private readonly List<string> _activity = [];
    private readonly string _activityFile = Path.Combine(AppSettings.Dir, "activity.log");
    private readonly bool _firstRun;

    private JsonDocument? _index;
    private string _tab = "Games";
    private bool _busy;
    private bool _exiting;
    private int _refreshesLeft;

    // A card sooner after a game (0.6.49, 2026-12-24; README "To improve later", 27 Oct): about 25s
    // went on waiting for the log to be quiet (8s) and for the next ten-second tick, and the server
    // took 2. Now the game's end in the live log sends it a second later (_endSync), and the list is
    // asked again every two seconds until the new page is in it (_fastRefreshUntil).
    private DateTime? _endSync;
    private DateTime _fastRefreshUntil;
    private bool _refreshing;

    public MainForm(bool startMinimized, bool firstRun = false)
    {
        // Started with Windows: on the taskbar, one click away, taking no focus from a game. It used
        // to start hidden, and Windows tucks a new tray icon out of sight, so a player had no way of
        // knowing it was there or where their games were (2026-11-02).
        if (startMinimized) WindowState = FormWindowState.Minimized;
        _firstRun = firstRun;
        _reporter = new Reporter(_settings);
        _syncer = new Syncer(_settings, Log);
        _syncer.Progress += p => BeginInvoke(() =>
        {
            if (p.LogsTotal > 1)
            {
                _syncNote = $"Sending your games from the last two weeks: {p.Sent} sent so far, log {Math.Min(p.LogsDone + 1, p.LogsTotal)} of {p.LogsTotal}. Keep the app open; your games show up here as they're done.";
                SetStatus(_syncNote);
                if (!_list.Items.OfType<LibraryRow>().Any(r => r.File != null && !r.File.StartsWith(SamplePrefix, StringComparison.Ordinal))) FillList();
            }
            if (p.PagesAsked) _refreshesLeft = 6;
        });
        _syncer.Warning += text => BeginInvoke(() =>
        {
            if (_warned.Add(text)) _tray.ShowBalloonTip(8000, "Check before trusting new games", text.Replace("WARNING: ", ""), ToolTipIcon.Warning);
        });
        _notes = new NoteBook(_settings, Log);
        _notes.Changed += () => _notesChanged = true;
        _live.RoundStarted += (visit, start) => _notes.OnRoundStarted(visit, start);
        // On the recorder's thread; also fired by the catch-up read at start, which only means one
        // ordinary pass then. Several ends before the next second are one pass.
        _live.Ended += () => BeginInvoke(() => _endSync ??= DateTime.Now.AddSeconds(1));
        _recorder = new Recorder(_settings, Log, _live);
        _recorder.RecordingChanged += on => BeginInvoke(() =>
        {
            _recording = on;
            UpdateRecordLight();
            _tray.Text = on ? "MindCollector: recording this game" : "MindCollector";
            SetStatus(on ? "Recording this game with OBS" : WatchingText());
            if (!on && _tab is "Videos" or "Games") FillList();
        });
        _forever = new ForeverRecorder(_settings, Log);
        _forever.Saved += () => BeginInvoke(() => { if (InForever) FillList(); });
        _forever.LogsFound += () => BeginInvoke(() => { _settings.Save(); CheckForeverAddon(); });
        _market = new MarketShare(_settings, Log);
        // The game open last time (the switch at the top of the menu), if it's still on.
        var on = Games.On(_settings);
        if (on.Count > 0) _tab = (on.FirstOrDefault(g => g.Id == (_settings.Section ?? Games.Wow)) ?? on[0]).Start;

        Text = $"MindCollector {Application.ProductVersion.Split('+')[0]}";
        Icon = Theme.AppIcon();
        Size = new Size(1400, 880);
        MinimumSize = new Size(900, 560);
        StartPosition = FormStartPosition.CenterScreen;
        BackColor = Theme.Frame;
        ForeColor = Theme.Ink;
        Font = Theme.Ui;
        Theme.DarkTitleBar(this);
        DoubleBuffered = true;

        BuildLayout();
        BuildTray();

        _timer.Tick += async (_, _) => await GuardedAsync(TickAsync);
        Shown += async (_, _) => await StartAsync();
        FormClosing += (_, e) =>
        {
            if (_exiting || e.CloseReason != CloseReason.UserClosing) return;
            e.Cancel = true;
            Hide();
            _tray.ShowBalloonTip(4000, "Still watching", "MindCollector keeps sending your games from the tray. Right-click it to exit.", ToolTipIcon.Info);
        };
    }

    // ------------------------------------------------------------------ layout

    /// <summary>The game whose page is open: it follows the open page, so it can never disagree with it.</summary>
    private Game Current => Games.Of(_tab);

    private bool InForever => Current.Id == Games.Forever;

    private bool InSc2 => Current.Id == Games.Sc2;

    /// <summary>A new player hasn't picked their games yet (0.8.0): the first page asks, and nothing runs until then.</summary>
    private bool Picking => _settings.Games is not { Count: > 0 };

    private readonly SectionSwitch _section = new() { Dock = DockStyle.Top };
    private RoundPanel? _nav;
    private RoundPanel? _library;
    private Button? _syncButton;
    private readonly Dictionary<string, string> _lastTab = [];   // the page last open in each game

    private void BuildLayout()
    {
        // Left: the brand, the switch between games and the navigation, then the library, each in a rounded panel.
        var nav = _nav = new RoundPanel { Dock = DockStyle.Top, Padding = new Padding(8, 0, 8, 8) };
        // The wordmark as on the site: "Mind" white, "Collector" gold, drawn as one word.
        var brand = new Panel { Dock = DockStyle.Top, Height = 60, BackColor = Theme.Panel };
        brand.Paint += (_, e) =>
        {
            const TextFormatFlags flags = TextFormatFlags.NoPadding | TextFormatFlags.Left | TextFormatFlags.VerticalCenter;
            var mind = TextRenderer.MeasureText(e.Graphics, "Mind", Theme.Title, Size.Empty, flags);
            TextRenderer.DrawText(e.Graphics, "Mind", Theme.Title, new Rectangle(14, 6, mind.Width, 54), Theme.Ink, flags);
            TextRenderer.DrawText(e.Graphics, "Collector", Theme.Title, new Rectangle(14 + mind.Width, 6, 200, 54), Theme.Gold, flags);
        };
        foreach (var (name, glyph, _) in Games.All.SelectMany(g => g.Tabs).Reverse())
        {
            var item = new NavItem(glyph, name) { Dock = DockStyle.Top };
            item.Click += (_, _) =>
            {
                _tab = name;
                FillList();
                if (name == "This game") ShowThisGame();
                else if (name == "Looked at") ShowLookedOverview();
                else if (name == "From Blizzard") ShowBlizzardOverview();
                else if (InSc2) ShowSc2();
            };
            _tabs[name] = item;
            nav.Controls.Add(item);
        }
        _section.Picked += OpenGameSide;
        nav.Controls.Add(_section);
        nav.Controls.Add(brand);

        _list.Dock = DockStyle.Fill;
        _list.SelectedIndexChanged += async (_, _) =>
        {
            if (_filling || _list.SelectedFile is not { } file) return;
            if (file == YouTubeAction) { OpenYouTubeQueue(); return; }
            if (file == YouTubeInviteAction)
            {
                // How to be added as a tester: the website's YouTube box on Your games.
                try { System.Diagnostics.Process.Start(new System.Diagnostics.ProcessStartInfo($"{_settings.ServerUrl.TrimEnd('/')}/wow/coach#youtube") { UseShellExecute = true }); } catch { }
                _filling = true;
                _list.ClearSelected();
                _filling = false;
                return;
            }
            if (file.StartsWith(Sc2Prefix, StringComparison.Ordinal)) ShowSc2(file[Sc2Prefix.Length..]);
            else if (file.StartsWith(SamplePrefix, StringComparison.Ordinal)) await ShowSampleAsync(file[SamplePrefix.Length..]);
            else if (file.StartsWith(VideoPrefix, StringComparison.Ordinal)) ShowVideo(file[VideoPrefix.Length..]);
            else if (file.StartsWith(OpponentPrefix, StringComparison.Ordinal)) ShowOpponent(file[OpponentPrefix.Length..]);
            else if (file.StartsWith(GroupPrefix, StringComparison.Ordinal)) ShowGroup(file[GroupPrefix.Length..]);
            else if (file.StartsWith(LookPrefix, StringComparison.Ordinal)) ShowLook(file[LookPrefix.Length..]);
            else if (file.StartsWith(BlizzardPrefix, StringComparison.Ordinal)) ShowBlizzardPost(file[BlizzardPrefix.Length..]);
            else await ShowPageAsync(file);
        };
        var library = _library = new RoundPanel { Dock = DockStyle.Fill, Padding = new Padding(8, 6, 8, 8) };
        library.Controls.Add(_list);
        library.Controls.Add(_filter);
        library.Controls.Add(_character);
        library.Controls.Add(_libTitle);
        // The clips' search and Starred (0.6.36), their right-click menu, and F2 / Del / Ctrl+F.
        _filter.Changed += FillList;
        _list.MouseUp += (_, e) =>
        {
            if (e.Button != MouseButtons.Right) return;
            var i = _list.IndexFromPoint(e.Location);
            if (i >= 0 && i < _list.Items.Count && _list.Items[i] is LibraryRow { File: { } f } && f.StartsWith(VideoPrefix, StringComparison.Ordinal))
                ShowClipMenu(f[VideoPrefix.Length..], i, e.Location);
            else if (i >= 0 && i < _list.Items.Count && _list.Items[i] is LibraryRow { File: { } g } && g.StartsWith(GroupPrefix, StringComparison.Ordinal))
                ShowGameMenu(g[GroupPrefix.Length..], i, e.Location);
        };
        _list.KeyDown += (_, e) =>
        {
            if (e.Control && e.KeyCode == Keys.F && _filter.Visible) { _filter.FocusSearch(); e.Handled = e.SuppressKeyPress = true; return; }
            if (_list.SelectedFile is { } g && g.StartsWith(GroupPrefix, StringComparison.Ordinal))
            {
                if (e.KeyCode == Keys.F2) { OpenGameTool(g[GroupPrefix.Length..], "rename"); e.Handled = true; }
                else if (e.KeyCode == Keys.Delete) { OpenGameTool(g[GroupPrefix.Length..], "delete"); e.Handled = true; }
                return;
            }
            if (_list.SelectedFile is not { } f || !f.StartsWith(VideoPrefix, StringComparison.Ordinal)) return;
            var name = f[VideoPrefix.Length..];
            if (e.KeyCode == Keys.F2) { OpenClipTool(name, "rename"); e.Handled = true; }
            else if (e.KeyCode == Keys.Delete) { OpenClipTool(name, "delete"); e.Handled = true; }
        };
        // The character picker (the developer app's): the Games list shows one character's games.
        _character.SelectedIndexChanged += (_, _) =>
        {
            if (_filling) return;
            _settings.Character = _character.SelectedIndex <= 0 ? null : _character.SelectedItem as string;
            _settings.Save();
            FillList();
        };

        var left = new Panel { Dock = DockStyle.Left, Width = 380, BackColor = Theme.Frame, Padding = new Padding(8, 8, 0, 0) };
        left.Controls.Add(library);
        left.Controls.Add(new Panel { Dock = DockStyle.Top, Height = 8, BackColor = Theme.Frame });
        left.Controls.Add(nav);

        // Right: the page. Padding above and below keeps the panel's rounded corners clear of the
        // web view, which is a square window of its own.
        _view.Dock = DockStyle.Fill;
        _view.DefaultBackgroundColor = Theme.Panel;
        var page = new RoundPanel { Dock = DockStyle.Fill, Padding = new Padding(0, 8, 0, 8) };
        page.Controls.Add(_view);
        var right = new Panel { Dock = DockStyle.Fill, BackColor = Theme.Frame, Padding = new Padding(8, 8, 8, 0) };
        right.Controls.Add(page);

        // Bottom: the status on the left, Sync in the middle, the rest on the right (Spotify's player bar).
        var bar = new TableLayoutPanel { Dock = DockStyle.Bottom, Height = 72, BackColor = Theme.Frame, ColumnCount = 3, RowCount = 1, Padding = new Padding(16, 0, 16, 0) };
        // Few things only (0.7.0): Sync, the Recording light, Ideas (0.10.0) and Settings. Update, Website and Activity
        // are in Settings > About, and the status on the left has the room they took.
        bar.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 40));
        bar.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 20));
        bar.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 40));
        bar.RowStyles.Add(new RowStyle(SizeType.Percent, 100));
        _status.AutoSize = false;
        _status.Dock = DockStyle.Fill;
        _status.TextAlign = ContentAlignment.MiddleLeft;
        _status.AutoEllipsis = true;
        var sync = _syncButton = Theme.Button("Sync now", primary: true);
        sync.Anchor = AnchorStyles.None;
        sync.Click += async (_, _) => await SyncAsync(manual: true);
        var buttons = new FlowLayoutPanel { Dock = DockStyle.Fill, FlowDirection = FlowDirection.RightToLeft, WrapContents = false, BackColor = Theme.Frame, Padding = new Padding(0, 18, 0, 0) };
        var settings = Theme.Button("Settings");
        settings.Click += (_, _) => OpenSettings();
        _recLight.Click += (_, _) => OnRecordLightClick();
        var ideas = Theme.Button("Ideas");
        ideas.AccessibleName = "Send an idea for MindCollector";
        ideas.Click += (_, _) => AskIdea();
        buttons.Controls.AddRange([settings, ideas, _recLight]);
        UpdateRecordLight();
        bar.Controls.Add(_status, 0, 0);
        bar.Controls.Add(sync, 1, 0);
        bar.Controls.Add(buttons, 2, 0);

        // Docked last-added first: the bar spans the width, then the left column, then the page.
        Controls.AddRange([right, left, bar]);
        MarkTab();
    }

    /// <summary>A game's side: the page last open there, and its start.</summary>
    private void OpenGameSide(Game game)
    {
        _tab = _lastTab.GetValueOrDefault(game.Id, game.Start);
        _filling = true;
        _list.ClearSelected();
        _filling = false;
        FillList();
        ShowSectionStart();
    }

    private void BuildTray()
    {
        _tray.Icon = Theme.AppIcon();
        _tray.Text = "MindCollector";
        _tray.Visible = true;
        var menu = new ContextMenuStrip();
        menu.Items.Add("Open", null, (_, _) => ShowWindow());
        ToolStripItem[] arena =
        [
            menu.Items.Add("Show this game", null, (_, _) => { ShowWindow(); _tab = "This game"; FillList(); ShowThisGame(); }),
            menu.Items.Add("Mark this moment (Ctrl+Shift+M)", null, (_, _) => AddMark()),
            menu.Items.Add("Sync now", null, async (_, _) => await SyncAsync(manual: true)),
        ];
        menu.Opening += (_, _) => { foreach (var item in arena) item.Visible = _settings.Plays(Games.Wow); };
        menu.Items.Add("Send an idea", null, (_, _) => AskIdea());
        menu.Items.Add("Update the app and addons", null, async (_, _) => await UpdateNowAsync());
        menu.Items.Add("-");
        menu.Items.Add("Exit", null, (_, _) => { _exiting = true; _tray.Visible = false; _recorder.Dispose(); _forever.Dispose(); _market.Dispose(); Application.Exit(); });
        _tray.ContextMenuStrip = menu;
        _tray.DoubleClick += (_, _) => ShowWindow();
    }

    public void ShowWindow()
    {
        Show();
        WindowState = FormWindowState.Normal;
        Activate();
    }

    // ------------------------------------------------------------------ running

    private bool _started;

    /// <summary>
    /// The browser the pages are drawn in. Right after an update the old copy's browser can still hold the folder, and
    /// starting then failed with "The requested resource is in use" (0x800700AA, 2026-12-31): tried again for about ten seconds.
    /// </summary>
    private async Task StartViewAsync()
    {
        for (var attempt = 1; ; attempt++)
        {
            try
            {
                var env = await CoreWebView2Environment.CreateAsync(null, Path.Combine(AppSettings.Dir, "WebView2"));
                await _view.EnsureCoreWebView2Async(env);
                return;
            }
            catch (System.Runtime.InteropServices.COMException e) when (e.HResult == unchecked((int)0x800700AA) && attempt < 8)
            {
                Log($"The page view is still in use by the last copy of the app. Trying again ({attempt}).");
                await Task.Delay(1500);
            }
        }
    }

    private async Task StartAsync()
    {
        if (_started) return;
        _started = true;

        await StartViewAsync();
        _view.CoreWebView2.Settings.AreDefaultContextMenusEnabled = false;
        _view.CoreWebView2.Settings.AreDevToolsEnabled = false;
        _view.CoreWebView2.NavigationStarting += OnNavigationStarting;
        _view.CoreWebView2.NewWindowRequested += (_, e) => { e.Handled = true; OpenUrl(e.Uri); };
        _view.CoreWebView2.WebMessageReceived += OnPageMessage;
        _pages = new PageHost(_view.CoreWebView2);
        MapVideos();
        _view.CoreWebView2.NavigationCompleted += (_, e) => { Sc2Loaded(e); if (_tab == "This game") { _sentVersion = -1; SendLiveState(); } };
        CheckAddon();
        if (_settings.Plays(Games.Sc2)) { Games.Found(_settings, Games.Sc2); await CheckReplaysAsync(); }
        _notes.ImportDevNotes();
        _liveTimer.Tick += async (_, _) => await GuardedAsync(LiveTickAsync);
        _liveTimer.Start();

        // Once after an update that has something to say, in place of the newest game; it stays until one is picked.
        var news = WhatsNew.Due(_settings, _firstRun || Picking || string.IsNullOrEmpty(_settings.Key));
        if (news) _pageShown = true;

        if (Picking)
        {
            FillList();
            Show(Games.PickPage(_settings));
            SetStatus(WatchingText());
        }
        else if (InForever || InSc2)
        {
            // Opened on another game's side: its own start, and Midnight's games load behind it for the switch.
            FillList();
            ShowSectionStart();
            await RefreshIndexAsync();
        }
        else if (string.IsNullOrEmpty(_settings.Key))
        {
            // A new player: one button, and the browser does the rest (ConnectAsync).
            FillList();
            ShowWelcome();
            SetStatus("Not connected yet. Click Connect to start.");
            if (_firstRun) _ = ConnectAsync();   // just installed: straight to the browser
        }
        else
        {
            Blank("Pick a game to see who you played, how each death happened, and what to look at.");
            SetStatus(WatchingText());
            await RefreshIndexAsync();
        }

        if (news) Show(WhatsNew.Page());

        _timer.Start();
        _recorder.Start();
        _forever.Start();
        _market.Start();
        CleanUpOldUpdates();
        await CheckForUpdateAsync();
    }

    /// <summary>The downloaded update files left in the temp folder once one has been installed.</summary>
    private static void CleanUpOldUpdates()
    {
        try
        {
            foreach (var f in Directory.GetFiles(Path.GetTempPath(), "MindCollector-*.exe"))
                try { File.Delete(f); } catch { /* still running: next time */ }
        }
        catch { }
    }

    private bool _offline;

    /// <summary>No connection, rather than the website answering with an error.</summary>
    private static bool NoConnection(Exception e) =>
        e is HttpRequestException { StatusCode: null } or TaskCanceledException { InnerException: TimeoutException };

    /// <summary>
    /// A request that failed: with no connection, one line when it goes and one when it is back (0.7.0), not an
    /// error every try. One player's dropped connection sent 29 problem reports in a day.
    /// </summary>
    private void WebFailed(string what, Exception e)
    {
        if (!NoConnection(e)) { Log($"{what}: {e.Message}"); return; }
        if (_offline) return;
        _offline = true;
        Log($"Offline: the website can't be reached ({e.Message}). Your games are kept and will be sent when it's back.");
        SetStatus(WatchingText());
    }

    private void WebWorked()
    {
        if (!_offline) return;
        _offline = false;
        Log("Back online.");
        SetStatus(WatchingText());
    }

    private string WatchingText() =>
        (_offline ? "Offline. Your games will be sent when the connection is back. " : "")
        + (_pendingUpdate is { } u ? $"MindCollector {u.Version} is downloaded and installs when {Games.Running(_settings) ?? "your game"} closes. " : "")
        + (Picking ? "Pick the games you play to get started."
        : InForever ? ForeverText()
        : InSc2 ? Sc2Text()
        : _settings.WowLogsDir == null
        ? "Couldn't find World of Warcraft. Set its folder in Settings."
        : "Watching your WoW logs for arena games");

    private string ForeverText() =>
        !_settings.RecordForever ? "Saving Forever fights is off (Settings > WoW Forever)"
        : !ForeverRecorder.ForeverRunning() ? "Waiting for WoW Forever to open"
        : _forever.Ready ? "Watching WoW Forever: each PvP fight is saved with OBS when it ends"
        : _forever.Problem ?? "Starting OBS for WoW Forever…";

    // ------------------------------------------------------------------ connecting (2026-10-11)

    private CancellationTokenSource? _connecting;
    private string? _connectUrl;

    /// <summary>
    /// Connects the app to the player's account without a key to copy: opens /wow/app/connect with a
    /// fresh random code, where they sign in (or sign up) and click Connect, and picks the key up from
    /// the website as soon as they do (AppDownloadController). Gives up after ten minutes.
    /// </summary>
    private async Task ConnectAsync()
    {
        if (_connecting != null)
        {
            if (_connectUrl != null) OpenUrl(_connectUrl);
            return;
        }
        var code = Convert.ToHexString(System.Security.Cryptography.RandomNumberGenerator.GetBytes(16)).ToLowerInvariant();
        _connectUrl = $"{_settings.ServerUrl}/wow/app/connect?code={code}";
        _connecting = new CancellationTokenSource(TimeSpan.FromMinutes(10));
        var ct = _connecting.Token;
        // A test run (its own data folder) can leave the browser shut and approve from the log.
        if (Environment.GetEnvironmentVariable("MINDCOLLECTOR_DATA") != null && Environment.GetEnvironmentVariable("MINDCOLLECTOR_NO_BROWSER") == "1")
            Log($"Connect at {_connectUrl}");
        else
            OpenUrl(_connectUrl);
        ShowWelcome();
        SetStatus("Waiting for you to click Connect in your browser…");
        try
        {
            while (true)
            {
                await Task.Delay(TimeSpan.FromSeconds(2), ct);
                string? key = null;
                try { key = await ApiClient.PickUpKeyAsync(_settings.ServerUrl, code, ct); }
                catch (Exception e) when (e is not OperationCanceledException) { /* offline for a moment: keep waiting */ }
                if (key == null) continue;

                _settings.Key = key;
                _settings.Save();
                Log("Connected to your account.");
                _tray.ShowBalloonTip(4000, "Connected", "MindCollector will send your arena games as you play.", ToolTipIcon.Info);
                SetStatus(WatchingText());
                _connecting = null;
                ShowWelcome();
                await RefreshIndexAsync();
                ShowWindow();
                return;
            }
        }
        catch (OperationCanceledException)
        {
            SetStatus("Connecting took too long. Click Connect to try again.");
        }
        finally
        {
            _connecting?.Dispose();
            _connecting = null;
        }
        ShowWelcome();
    }

    /// <summary>The page shown before there are games: connect, then what to do next.</summary>
    private void ShowWelcome()
    {
        // Connected from Settings before picking a game: the first page comes back, or nothing would start.
        if (Picking && _connecting == null) { Show(Games.PickPage(_settings)); SetStatus(WatchingText()); return; }
        string title, body, button = "";
        if (string.IsNullOrEmpty(_settings.Key) && _connecting != null)
        {
            title = "Finish in your browser";
            body = "Sign in (or make an account) on the page that opened, then click Connect. This updates by itself.";
            button = "<a class=\"link\" href=\"mc-app://open\">The page didn't open? Open it again</a>";
        }
        else if (string.IsNullOrEmpty(_settings.Key))
        {
            title = "Welcome to MindCollector";
            body = "Connect the app to your account, and every arena game you play shows up here with a review, a minute after it ends.";
            button = "<a class=\"btn\" href=\"mc-app://connect\">Connect your account</a>";
        }
        else if (_settings.WowLogsDir == null)
        {
            title = "Where is World of Warcraft?";
            body = "The app couldn't find WoW on this PC. Pick its Logs folder in Settings (World of Warcraft\\_retail_\\Logs).";
            button = "<a class=\"btn\" href=\"mc-app://settings\">Open Settings</a>";
        }
        else
        {
            title = "You're all set";
            body = Syncer.WowRunning()
                ? "WoW is open, so type /reload once to load the MindCollector addon. Then play arena: each game shows up here about a minute after it ends."
                : "Play arena: each game shows up here about a minute after it ends. Keep the app running in the tray while you play. Meanwhile, open a sample on the left to see what you'll get.";
        }
        Show($$"""
            <!doctype html><html><head><meta charset="utf-8"><style>
            html,body{margin:0;height:100%;background:#121212;color:#fff;font-family:'Segoe UI',Arial,sans-serif}
            .wrap{height:100%;display:flex;align-items:center;justify-content:center;background:linear-gradient(180deg,#3a2d12 0,#1e1a12 240px,#121212 520px)}
            .card{max-width:520px;text-align:center;padding:24px}
            h1{font-size:34px;font-weight:800;letter-spacing:-.02em;margin:0 0 14px}
            p{font-size:15px;line-height:1.55;color:#b3b3b3;margin:0 0 28px}
            .btn{display:inline-block;background:#C8952C;color:#000;font-weight:700;font-size:15px;padding:14px 34px;border-radius:999px;text-decoration:none}
            .btn:hover{background:#E8B84B;transform:scale(1.03)}
            .link{color:#b3b3b3;font-size:14px}
            </style></head><body><div class="wrap"><div class="card">
            <h1>{{System.Net.WebUtility.HtmlEncode(title)}}</h1><p>{{System.Net.WebUtility.HtmlEncode(body)}}</p>{{button}}
            </div></div></body></html>
            """);
    }

    private int _ticks;

    /// <summary>A newer version downloaded while WoW was open, installed when WoW closes (InstallPendingUpdate).</summary>
    private (Version Version, string Path)? _pendingUpdate;

    /// <summary>
    /// A newer app on the website, installed by itself (Updater): at start and every three hours,
    /// never while WoW is running or a sync is under way, so a game is never interrupted.
    ///
    /// With WoW open it is downloaded now and installed the moment WoW closes (0.6.24). Before, the
    /// check was skipped altogether while WoW ran, so a player who kept WoW open all evening with the
    /// app in the tray never updated: Cbags was on a build with a known echo for days (13 Nov).
    /// </summary>
    private async Task CheckForUpdateAsync()
    {
#if STORE
        await Task.CompletedTask;   // the Store keeps it up to date
        return;
#endif
        if (_busy || Environment.GetEnvironmentVariable("MINDCOLLECTOR_DATA") != null) return;
        try
        {
            var newer = await Updater.NewerAsync(_settings.ServerUrl, CancellationToken.None);
            if (newer == null) { _pendingUpdate = null; return; }
            var path = _pendingUpdate is { } p && p.Version == newer && File.Exists(p.Path) ? p.Path
                : await Updater.DownloadAsync(_settings.ServerUrl, newer, Log, CancellationToken.None);
            if (path == null) return;
            if (Games.Running(_settings) is { } playing)
            {
                if (_pendingUpdate?.Version != newer)
                {
                    Log($"MindCollector {newer} is downloaded. It installs the moment {playing} closes; press Update to install it now.");
                    SetStatus(WatchingText());
                }
                _pendingUpdate = (newer, path);
                return;
            }
            InstallDownloaded(path, newer);
        }
        catch (Exception e) { WebFailed("Could not check for an update", e); }
    }

    /// <summary>Every tick: the version downloaded while WoW was open goes in once WoW has closed.</summary>
    private void InstallPendingUpdate()
    {
        if (_pendingUpdate is not { } p || _busy || Games.Running(_settings) != null) return;
        if (!File.Exists(p.Path)) { _pendingUpdate = null; return; }
        InstallDownloaded(p.Path, p.Version);
    }

    private void InstallDownloaded(string path, Version version)
    {
        _pendingUpdate = null;
        if (!Updater.Launch(path, version, Log)) return;
        _exiting = true;
        _tray.Visible = false;
        Application.Exit();
    }

    /// <summary>
    /// The Update button (0.6.14, 2026-11-12, so Cbags needn't wait three hours or restart the app):
    /// a newer app is installed now, asking first when WoW is open; when this one is current, every
    /// addon is put back as this build carries it, replacing a different copy.
    /// </summary>
    private async Task UpdateNowAsync()
    {
        if (Environment.GetEnvironmentVariable("MINDCOLLECTOR_DATA") != null)
        {
            SetStatus("Updates are off while testing with MINDCOLLECTOR_DATA.");
            return;
        }
        SetStatus("Checking the website for a newer version…");
        Version? newer;
        try { newer = await Updater.NewerAsync(_settings.ServerUrl, CancellationToken.None); }
        catch (Exception e)
        {
            WebFailed("Could not check for an update", e);
            SetStatus($"Could not reach the website to check for an update: {e.Message}");
            return;
        }

        if (newer == null)
        {
            var addons = ReinstallAddons();
            Log($"Update pressed: {Updater.Current.ToString(3)} is the newest. {addons}");
            SetStatus($"You have the newest MindCollector ({Updater.Current.ToString(3)}). {addons}");
            ShowWindow();
            MessageBox.Show(this, $"You have the newest MindCollector ({Updater.Current.ToString(3)}).\n\n{addons}",
                "MindCollector is up to date", MessageBoxButtons.OK, MessageBoxIcon.Information);
            return;
        }

        if (_busy)
        {
            SetStatus($"MindCollector {newer} is out. A sync is running: press Update again when it finishes.");
            return;
        }
        if (Syncer.WowRunning())
        {
            ShowWindow();
            var ok = MessageBox.Show(this,
                $"MindCollector {newer} is out (you have {Updater.Current.ToString(3)}).\n\n" +
                "WoW is open. Updating closes MindCollector for a few seconds, so a fight in that moment may not be saved. " +
                "Restart WoW afterwards to load the new addon.\n\nUpdate now?",
                "Update MindCollector", MessageBoxButtons.YesNo, MessageBoxIcon.Question);
            if (ok != DialogResult.Yes) { SetStatus(WatchingText()); return; }
        }

        SetStatus($"Downloading MindCollector {newer}…");
        try
        {
            if (await Updater.InstallAsync(_settings.ServerUrl, newer, Log, CancellationToken.None))
            {
                _exiting = true;
                _tray.Visible = false;
                Application.Exit();
                return;
            }
            SetStatus($"The update to {newer} did not download properly. Try Update again.");
        }
        catch (Exception e)
        {
            Log($"Could not update: {e.Message}");
            SetStatus($"Could not update: {e.Message}");
        }
    }

    /// <summary>Every addon this player uses, written again from this build; what changed, in a sentence or two.</summary>
    private string ReinstallAddons()
    {
        var addons = new List<(AddonInstaller.Addon Addon, string? Dir)>();
        if (_settings.Plays(Games.Wow)) addons.Add((AddonInstaller.Arena, _settings.WowLogsDir));
        if (_settings.Plays(Games.Forever))
        {
            _settings.ForeverLogsDir ??= AppSettings.DetectForeverLogs(_settings.WowLogsDir);
            if (_settings.RecordForever) addons.Add((AddonInstaller.Forever, _settings.ForeverLogsDir));
            if (_settings.ForeverObserver) addons.Add((AddonInstaller.Observer, _settings.ForeverLogsDir));
        }

        var said = new List<string>();
        foreach (var (addon, dir) in addons)
        {
            if (dir == null) continue;   // that game isn't on this PC
            try
            {
                var outcome = AddonInstaller.Ensure(addon, dir, replaceDifferent: true);
                Log(outcome.Message);
                if (outcome.State != AddonInstaller.State.UpToDate) said.Add(outcome.Message);
            }
            catch (Exception e) { said.Add($"Could not install the {addon.Title}: {e.Message}"); }
        }
        return said.Count == 0 ? "Your addons are up to date." : string.Join(" ", said);
    }

    /// <summary>What each timer's check last failed on, so it is logged once.</summary>
    private readonly Dictionary<string, string> _tickProblems = [];

    /// <summary>
    /// A timer's check, where one that fails is skipped and the next tried as usual. On 31 Dec 2026 a PC with
    /// no memory left for a moment (Windows could not list its programs) was reported as a crash, with a
    /// message box over whatever was open. The same problem is logged once until a check works again.
    /// </summary>
    private async Task GuardedAsync(Func<Task> tick)
    {
        try
        {
            await tick();
            _tickProblems.Remove(tick.Method.Name);
        }
        catch (Exception e)
        {
            var problem = Reporter.InOurCode(e) is { } where ? $"{e.Message} ({e.GetType().Name} in {where})" : $"{e.Message} ({e.GetType().Name})";
            if (_tickProblems.GetValueOrDefault(tick.Method.Name) == problem) return;
            _tickProblems[tick.Method.Name] = problem;
            Log($"Could not finish a check, trying again: {problem}");
        }
    }

    private async Task TickAsync()
    {
        if (++_ticks % 1080 == 0) await CheckForUpdateAsync();   // every three hours at ten seconds a tick
        InstallPendingUpdate();
        if (_exiting) return;
        // WoW not found yet (0.6.1): look again, so starting the game afterwards fixes it by itself.
        // The running game is checked every tick; the whole search, drives included, every minute.
        if (_settings.Plays(Games.Wow) && _settings.WowLogsDir == null && (WowRegistry.RunningRetail().Any() || _ticks % 6 == 0) && AppSettings.DetectWowLogs() is { } found)
        {
            _settings.WowLogsDir = found;
            _settings.Save();
            Log($"Found World of Warcraft's logs at {found}.");
            CheckAddon();
            SetStatus(WatchingText());
            if (Current.Id == Games.Wow && _list.SelectedFile == null) ShowWelcome();
        }
        if (_refreshesLeft > 0)
        {
            _refreshesLeft--;
            await RefreshIndexAsync();
        }
        else if (_offline && _ticks % 6 == 0) await RefreshIndexAsync();   // each minute, until it is back
        await SyncAsync(manual: false);
        await FlushNotesAsync();
        try { await _reporter.TickAsync(CancellationToken.None); } catch { }
    }

    private async Task SyncAsync(bool manual, bool justEnded = false)
    {
        if (!_settings.Plays(Games.Wow)) return;
        if (string.IsNullOrEmpty(_settings.Key))
        {
            if (manual) await ConnectAsync();   // "Sync now" before connecting: connect first
            return;
        }
        if (_busy) return;
        _busy = true;
        try
        {
            if (manual) SetStatus("Looking for new games…");
            // Off the window's thread: a long log is read and sent without freezing the app.
            var result = await Task.Run(() => _syncer.RunAsync(manual, CancellationToken.None, justEnded));
            _syncNote = null;
            if (result.Sent > 0 && justEnded) _fastRefreshUntil = DateTime.Now.AddSeconds(45);
            if (result.Sent > 0)
            {
                _tray.ShowBalloonTip(4000, $"{result.Sent} round(s) sent", "Your pages are being built on the website; they appear here in a minute or so.", ToolTipIcon.Info);
                _refreshesLeft = 6;   // the server builds in the background; look again for the next minute
            }
            SetStatus(result.Failed > 0
                ? $"{result.Failed} round(s) could not be sent; will try again. See Activity."
                : _recording ? "Recording this game with OBS" : WatchingText());
        }
        catch (ApiClient.KeyRejectedException e)
        {
            SetStatus(e.Message);
            Log(e.Message);
        }
        catch (Exception e)
        {
            WebFailed("Error", e);
            if (!_offline) SetStatus("Something went wrong sending your games. It will try again.");
        }
        finally
        {
            _busy = false;
        }
    }

    private string? _indexRaw;
    private bool _filling;

    private async Task RefreshIndexAsync()
    {
        if (string.IsNullOrEmpty(_settings.Key) || _refreshing || !_settings.Plays(Games.Wow)) return;
        _refreshing = true;
        try
        {
            using var api = new ApiClient(_settings.ServerUrl, _settings.Key);
            var fresh = await api.IndexAsync(CancellationToken.None);
            WebWorked();
            // Unchanged (most of the minute of checks after a game): leave the list and the page be.
            // Rebuilding them every ten seconds made the open page flash and jump to the top.
            var raw = fresh.RootElement.GetRawText();
            if (raw == _indexRaw && _index != null) { fresh.Dispose(); return; }
            _fastRefreshUntil = default;   // the new game is in: back to the ten-second checks
            _indexRaw = raw;
            _index?.Dispose();
            _index = fresh;
            FillList();
            if (Current.Id != Games.Wow) return;   // Midnight's games refreshed behind another game's side; its page stays
            // No games yet: say what to do next. The first time there are games, open the newest.
            var hasGames = _list.Items.OfType<LibraryRow>().Any(r => r.File != null && !r.File.StartsWith(SamplePrefix, StringComparison.Ordinal));
            if (!hasGames && _list.SelectedFile == null) ShowWelcome();
            else if (hasGames && !_pageShown && _tab == "Games") _list.SelectedIndex = 0;
        }
        catch (ApiClient.KeyRejectedException e) { SetStatus(e.Message); }
        catch (Exception e) { WebFailed("Could not load your games", e); }
        finally { _refreshing = false; }
    }

    // ------------------------------------------------------------------ the list

    private void FillList()
    {
        MarkTab();
        if (Picking)
        {
            _libTitle.Text = "";
            _filter.Visible = _character.Visible = false;
            _list.Items.Clear();
            return;
        }
        var selected = _list.SelectedFile;
        var rows = new List<LibraryRow>();

        var root = _index?.RootElement;
        if (InForever) rows.AddRange(ForeverRows());
        else if (InSc2) rows.AddRange(Sc2Rows());
        else if (root is not { } r || !r.TryGetProperty("built", out var built) || !built.GetBoolean())
        {
            rows.Add(new LibraryRow("Nothing here yet", "Play an arena game. It's sent to the website when it ends."));
        }
        else
        {
            switch (_tab)
            {
                case "This game": break;
                case "Games": LoadVideos(); rows.AddRange(GameRows(r, VideoFor).Where(g => _settings.Character == null || g.Title.StartsWith(_settings.Character + " ·", StringComparison.Ordinal))); break;
                case "Improve": rows.AddRange(SimpleRows(r, "characters", e => (Str(e, "name"), $"{Str(e, "spec")} · {Str(e, "games")} games", null, 0))); break;
                case "Comps": rows.AddRange(SimpleRows(r, "comps", e => (Str(e, "name"), $"{Str(e, "games")} games", $"{Str(e, "won")}-{Str(e, "lost")}", Math.Sign(Num(e, "won") - Num(e, "lost"))))); break;
                case "Teammates": rows.AddRange(SimpleRows(r, "teammates", e => (Str(e, "name"), $"{Str(e, "games")} games", $"{Str(e, "won")}-{Str(e, "lost")}", Math.Sign(Num(e, "won") - Num(e, "lost"))), "order")); break;
                case "Classes": rows.AddRange(SimpleRows(r, "classes", e => (Str(e, "name"), $"{Str(e, "spec")} · {Str(e, "why")}", null, 0))); break;
            }
        }

        // No games yet (0.6.0): what to expect, and the website's samples to look at meanwhile.
        if (_tab == "Games" && !rows.Any(x => x.File != null))
        {
            rows.Clear();
            rows.Add(_syncNote != null
                ? new LibraryRow("Sending your games", _syncNote)
                : new LibraryRow("Your games arrive here", "About a minute after each arena game ends"));
            rows.Add(new LibraryRow("Sample · a 3v3 game", "A real game, names hidden", null, 0, SamplePrefix + "game"));
            rows.Add(new LibraryRow("Sample · a Solo Shuffle", "Round by round", null, 0, SamplePrefix + "shuffle"));
            rows.Add(new LibraryRow("Sample · watch a game", "Play it back with everyone's cooldowns", null, 0, SamplePrefix + "watch"));
        }

        _filter.Visible = _tab is "Videos" or "Fights";
        if (_tab == "Videos")
        {
            rows.Clear();
            rows.AddRange(VideoRows());
            if (rows.Count == 0 && _filter.Active)
                rows.Add(NoMatch());
            // Only once the website has YouTube set up (its index says so): until then it could only say "not yet".
            if (rows.Count > 0 && !_filter.Active && _index?.RootElement is { } ix && ix.TryGetProperty("youtube", out var yt) && yt.ValueKind == System.Text.Json.JsonValueKind.True)
                rows.Insert(0, new LibraryRow("YouTube: upload and share…", "Send games to your channel, and see who can watch the ones there, their views and their pages", null, 0, YouTubeAction));
            // Set up, but testers only while Google reviews it, and this player is not one yet (2026-10-29).
            else if (rows.Count > 0 && !_filter.Active && _index?.RootElement is { } iv && iv.TryGetProperty("youtubeInvite", out var inv) && inv.ValueKind == System.Text.Json.JsonValueKind.True)
                rows.Insert(0, new LibraryRow("YouTube uploads: testers for now", "Google is still reviewing it. Click to see how to be added", null, 0, YouTubeInviteAction));
            if (rows.Count == 0)
                rows.Add(_settings.RecordGames
                    ? new LibraryRow("No videos yet", "Each arena game you play is recorded with OBS")
                    : new LibraryRow("Recording is off", "Settings > Recording records each arena game with OBS"));
        }

        if (_tab == "This game")
        {
            rows.Clear();
            rows.Add(_live.Active
                ? new LibraryRow(string.Join(" · ", new[] { _live.Zone, _live.Bracket }.Where(s => s != "")) is { Length: > 0 } t ? t : "In an arena", _live.Round > 0 ? $"Round {_live.Round}" : "In the prep room")
                : new LibraryRow("Not in an arena", "Ctrl+Shift+M marks a moment from inside WoW"));
        }

        var title = Current.Tabs.First(p => p.Name == _tab).Title;
        var count = rows.Count(x => x.File != null && !x.File.StartsWith(SamplePrefix, StringComparison.Ordinal));
        _libTitle.Text = count > 0 ? $"{title}   {count}" : title;

        _filling = true;
        FillCharacters(root);
        _list.BeginUpdate();
        _list.Items.Clear();
        foreach (var row in rows) _list.Items.Add(row);
        if (selected != null)
            for (var i = 0; i < _list.Items.Count; i++)
                if (_list.Items[i] is LibraryRow lr && lr.File == selected) { _list.SelectedIndex = i; break; }
        _list.EndUpdate();
        _filling = false;
    }

    private static IEnumerable<LibraryRow> GameRows(JsonElement r, Func<string, VideoEntry?> video)
    {
        if (!r.TryGetProperty("games", out var games)) yield break;
        var rows = games.EnumerateObject()
            .Select(g => (Lobby: g.Name, Game: g.Value, At: Str(g.Value, "playedAt")))
            .OrderByDescending(x => x.At, StringComparer.Ordinal);

        foreach (var (lobby, g, at) in rows)
        {
            var won = 0; var lost = 0;
            if (g.TryGetProperty("record", out var rec) && rec.GetArrayLength() == 2) { won = rec[0].GetInt32(); lost = rec[1].GetInt32(); }
            var bracket = Str(g, "bracket").Replace("Rated ", "");
            var badge = won + lost == 1 ? (won == 1 ? "Won" : "Lost") : $"{won}-{lost}";
            var against = g.TryGetProperty("against", out var a) ? string.Join(", ", a.EnumerateArray().Select(x => x.GetString())) : "";
            var played = DateTime.TryParse(at, out var d) ? d.ToString("ddd d MMM, HH:mm") : at;
            var you = Str(g, "you");
            var title = string.IsNullOrEmpty(you) ? bracket : $"{you} · {bracket}";
            var sub = string.IsNullOrEmpty(against) ? played : $"{played} · vs {against}";
            if (video(at) != null) sub = Recorded + sub;
            yield return new LibraryRow(title, sub, badge, Math.Sign(won - lost), lobby + ".html");
        }
    }

    private static IEnumerable<LibraryRow> SimpleRows(JsonElement r, string key, Func<JsonElement, (string Title, string Sub, string? Badge, int Tone)> shape, string? orderBy = null)
    {
        if (!r.TryGetProperty(key, out var set) || set.ValueKind != JsonValueKind.Object) yield break;
        var entries = orderBy != null ? set.EnumerateObject().OrderBy(e => Num(e.Value, orderBy)) : set.EnumerateObject().OrderByDescending(e => Num(e.Value, "games"));
        foreach (var entry in entries)
        {
            var (title, sub, badge, tone) = shape(entry.Value);
            yield return new LibraryRow(title, sub, badge, tone, Str(entry.Value, "file"));
        }
    }

    private static int Num(JsonElement e, string name) =>
        e.TryGetProperty(name, out var n) && n.ValueKind == JsonValueKind.Number ? n.GetInt32() : 0;

    private void MarkTab()
    {
        var game = Current;
        var on = Games.On(_settings);
        _lastTab[game.Id] = _tab;
        foreach (var (name, item) in _tabs)
        {
            item.Visible = !Picking && game.Tabs.Any(p => p.Name == name);
            item.Active = name == _tab;
            item.Invalidate();
        }
        _section.Set(on, game.Id);
        if (_library != null) _library.Visible = !Picking;
        // The brand, the switch when there's more than one game, and the open game's own rows.
        if (_nav != null) _nav.Height = 60 + (on.Count > 1 ? _section.Height : 0) + (Picking ? 0 : game.Tabs.Length * 42) + 10;
        // Forever sends its games by itself, so it has nothing to sync.
        if (_syncButton != null) _syncButton.Visible = !Picking && game.Id == Games.Wow;
        _recLight.Visible = _settings.Plays(Games.Wow) && game.Id != Games.Sc2;
        if (!Picking && _settings.Section != game.Id)
        {
            _settings.Section = game.Id;
            _settings.Save();
        }
    }

    /// <summary>What the page shows on opening a side: its newest fight or its overview for Forever, the usual start for retail.</summary>
    private void ShowSectionStart()
    {
        if (InForever)
        {
            SetStatus(WatchingText());
            if (_tab == "Looked at") ShowLookedOverview();
            else if (_tab == "From Blizzard") ShowBlizzardOverview();
            else ShowForeverOverview();
            return;
        }
        if (InSc2) { SetStatus(WatchingText()); ShowSc2(); return; }
        SetStatus(_recording ? "Recording this game with OBS" : WatchingText());
        if (string.IsNullOrEmpty(_settings.Key)) ShowWelcome();
        else Blank("Pick a game to see who you played, how each death happened, and what to look at.");
    }

    // ------------------------------------------------------------------ StarCraft II (0.9.0, Replays; the website's /sc2/app)

    private const string Sc2Prefix = "sc2:";
    private readonly Replays _replays = new();
    private bool _sc2Open;    // its page is showing, or on its way
    private bool _sc2Ready;   // and has asked for the replays
    private string? _sc2Key;  // the game or build to open once it has
    private string? _sc2Looked;   // the folder last looked in
    private JsonElement? _sc2List;   // what the page last said to list

    private string Sc2Page => $"{_settings.ServerUrl.TrimEnd('/')}/sc2/app";

    private bool IsSc2Page(string address) => address.Split('?', '#')[0].Equals(Sc2Page, StringComparison.OrdinalIgnoreCase);

    private string Sc2Text() =>
        _settings.Sc2Dir == null || !Directory.Exists(_settings.Sc2Dir) ? "Couldn't find your StarCraft II replays. Choose the folder in Settings."
        : "Watching for new StarCraft II replays";

    /// <summary>The open tab's page, on a game or build when one is given. The website draws it from the replays handed over here.</summary>
    private void ShowSc2(string? key = null)
    {
        if (_view.CoreWebView2 == null) return;
        _sc2Key = key;
        if (_sc2Open) { if (_sc2Ready) Sc2Show(); return; }
        _shown = _shownFile = _shownVideo = _shownGroup = null;
        _sc2Open = true;
        _sc2Ready = false;
        _view.CoreWebView2.Navigate(Sc2Page);
    }

    private void Sc2Show() => PostToPage(new { type = "sc2-show", tab = _tab, key = _sc2Key });

    private void Sc2Files(bool open) => PostToPage(new
    {
        type = "sc2-files",
        found = _settings.Sc2Dir != null && Directory.Exists(_settings.Sc2Dir),
        open,
        files = _replays.Newest.Select(r => new { id = r.Id, name = r.Name, size = r.Size, at = new DateTimeOffset(r.At, TimeSpan.Zero).ToUnixTimeMilliseconds(), toon = r.Toon }),
    });

    /// <summary>The page didn't come: no connection, or the website is updating. The replays are still here.</summary>
    private void Sc2Loaded(CoreWebView2NavigationCompletedEventArgs e)
    {
        if (!_sc2Open || _sc2Ready || e.IsSuccess || e.WebErrorStatus == CoreWebView2WebErrorStatus.OperationCanceled) return;
        Blank("The review page couldn't be loaded. Your replays are still on this PC. Check your connection, then click Replays to try again.");
    }

    private async void OnSc2Message(JsonElement m)
    {
        try
        {
            switch (Str(m, "type"))
            {
                case "sc2-ready":
                    _sc2Ready = true;
                    Sc2Show();
                    Sc2Files(open: true);
                    break;
                case "sc2-file":
                    var id = Num(m, "id");
                    var bytes = await _replays.ReadAsync(id);
                    if (_sc2Open) PostToPage(new { type = "sc2-file", id, data = bytes == null ? null : Convert.ToBase64String(bytes) });
                    break;
                case "sc2-list":
                    _sc2List = m;
                    if (!InSc2) break;
                    // A link inside the page can lead to another tab: the menu follows it.
                    if (Str(m, "tab") is { } tab && Current.Tabs.Any(t => t.Name == tab)) _tab = tab;
                    FillList();
                    if (Str(m, "open") is { Length: > 0 } now) SelectQuietly(Sc2Prefix + now);
                    else { _filling = true; _list.ClearSelected(); _filling = false; }
                    break;
            }
        }
        catch (Exception e) { Log($"StarCraft II's page: {e.Message}"); }
    }

    private IEnumerable<LibraryRow> Sc2Rows()
    {
        var builds = _tab == "Builds";
        if (_sc2List is { } l && l.TryGetProperty(builds ? "builds" : "games", out var set) && set.ValueKind == JsonValueKind.Array && set.GetArrayLength() > 0)
        {
            foreach (var r in set.EnumerateArray().Take(200))
                yield return new LibraryRow(Str(r, "title"), Str(r, "sub"), Num(r, "won") switch { 1 => "Won", -1 => "Lost", _ => null }, Num(r, "won"), Sc2Prefix + Str(r, "key"));
            yield break;
        }
        if (builds) yield break;
        yield return _replays.Newest.Count > 0 ? new LibraryRow("Reading your replays", $"{_replays.Newest.Count} to read")
            : new LibraryRow("No replays yet", "Each game you play shows up here when it ends");
    }

    /// <summary>Every five seconds: a replay that wasn't there before is a game that just ended, and its review opens.</summary>
    private async Task CheckReplaysAsync()
    {
        if (_lightTick % 60 == 0 && !Directory.Exists(_settings.Sc2Dir)) _settings.Sc2Dir = Replays.Detect() ?? _settings.Sc2Dir;
        var dir = _settings.Sc2Dir;
        var fresh = await _replays.LookAsync(dir);
        if (_sc2Looked != (dir ?? ""))   // the first look at this folder: what is in it isn't new, and the page may be waiting for it
        {
            _sc2Looked = dir ?? "";
            if (_sc2Ready) Sc2Files(open: false);
            if (InSc2 && _sc2List == null) FillList();
            return;
        }
        if (fresh.Count == 0) return;
        Log(fresh.Count == 1 ? $"New StarCraft II replay: {fresh[0].Name}" : $"{fresh.Count} new StarCraft II replays.");
        // One copied in from elsewhere keeps its old time; and nothing is taken off the screen during an arena.
        var open = _settings.Sc2OpenNew && DateTime.UtcNow - fresh[0].At < TimeSpan.FromMinutes(10) && !_live.Active;
        if (!InSc2 && open) { _tab = "Replays"; FillList(); SetStatus(WatchingText()); }
        if (_sc2Ready) Sc2Files(open);
        else if (open) ShowSc2();
    }

    // ------------------------------------------------------------------ WoW Forever (2026-11-06, ForeverPages)

    private const string OpponentPrefix = "opponent:";
    private const string GroupPrefix = "game:";

    private List<VideoEntry> ForeverFights() => LoadVideos().Where(v => v.IsForever).ToList();

    private void ShowForeverOverview()
    {
        if (_view.CoreWebView2 == null) return;
        _shownFile = null;
        Show(ForeverPages.Overview(_settings, _forever, ForeverFights()));
    }

    private IEnumerable<LibraryRow> ForeverRows()
    {
        if (_tab == "Looked at") { foreach (var r in LookedRows()) yield return r; yield break; }
        if (_tab == "From Blizzard") { foreach (var r in BlizzardRows()) yield return r; yield break; }
        var fights = ForeverFights();
        if (fights.Count == 0)
        {
            yield return _settings.RecordForever
                ? new LibraryRow("No fights yet", "Fight a player in Forever: the clip arrives here about half a minute after")
                : new LibraryRow("Saving fights is off", "Settings > WoW Forever saves each PvP fight");
            yield break;
        }

        if (_tab == "Fights" && _filter.Active)
        {
            // Searching or Starred (0.6.36): each matching clip on its own row, newest first, so it can be starred, renamed or deleted from here.
            var found = fights.Where(ClipMatches).OrderByDescending(ForeverPages.FoughtAt).ToList();
            if (found.Count == 0) { yield return NoMatch(); yield break; }
            foreach (var v in found) yield return FightRow(v);
            yield break;
        }

        if (_tab == "Fights")
        {
            // A battleground game's fights as one row that opens them all (0.6.16); a fight on its own as itself.
            foreach (var v in fights.Where(v => v.Fight == null)) yield return FightRow(v);
            foreach (var group in ForeverPages.Groups(fights))
            {
                if (group.Count == 1) { yield return FightRow(group[0]); continue; }
                var (kills, deaths) = ForeverPages.Tally(group);
                var zone = group[0].Fight!.Zone ?? "Fights";
                var custom = group.Select(v => v.GameTitle).FirstOrDefault(t => t != null);
                var sub = $"{(custom != null ? zone + " · " : "")}{ForeverPages.FoughtAt(group[0]):ddd d MMM, HH:mm} · {group.Count} fights";
                yield return new LibraryRow(custom ?? zone, sub, $"{kills}-{deaths}", Math.Sign(kills - deaths), GroupPrefix + group[0].Name);
            }
            yield break;
        }

        // Opponents: everyone in a fight, most fought first; the badge is your kills of them less your deaths.
        var players = fights
            .Where(v => v.Fight != null)
            .SelectMany(v => v.Fight!.Opponents.Distinct().Select(name => (Name: name, Video: v)))
            .GroupBy(x => x.Name)
            .Select(g => (Name: g.Key, Fights: g.Select(x => x.Video).ToList()))
            .OrderByDescending(p => p.Fights.Count).ThenByDescending(p => p.Fights[0].Started);
        foreach (var (name, list) in players)
        {
            var kills = list.Count(v => v.Fight!.Killed.Contains(name));
            var deaths = list.Count(v => v.Fight!.YouDied);
            var sub = $"{list.Count} fight{(list.Count == 1 ? "" : "s")} · last {ForeverPages.FoughtAt(list[0]):ddd d MMM, HH:mm}";
            yield return new LibraryRow(FightFinder.Fight.Short(name), sub, kills + deaths > 0 ? $"{kills}-{deaths}" : null, Math.Sign(kills - deaths), OpponentPrefix + name);
        }
    }

    private LibraryRow FightRow(VideoEntry v)
    {
        var facts = new List<string> { ForeverPages.FoughtAt(v).ToString("ddd d MMM, HH:mm") };
        if (v.Length is { } l) facts.Add(VideoLibrary.Duration(l));
        if (v.Fight?.Zone is { Length: > 0 } zone) facts.Add(zone);
        var outcome = v.Fight?.Outcome;
        var original = FightTitle(v);
        if (v.Custom != null) facts.Insert(0, original);
        return new LibraryRow(v.Custom ?? original, string.Join(" · ", facts), outcome?.Text, outcome?.Tone ?? 0, VideoPrefix + v.Name, v.Starred);
    }

    /// <summary>Where a Forever clip sits in its game, for the player's steps; null for a fight on its own.</summary>
    private FightPlace? PlaceOf(VideoEntry v)
    {
        var game = ForeverPages.Groups(ForeverFights()).FirstOrDefault(g => g.Any(x => x.Name == v.Name));
        if (game == null || game.Count < 2) return null;
        var i = game.FindIndex(x => x.Name == v.Name);
        return new FightPlace(i + 1, game.Count, i > 0 ? game[i - 1].Name : null, i < game.Count - 1 ? game[i + 1].Name : null,
            game[0].Name, game[0].Fight?.Zone is { Length: > 0 } z ? z : "Fights");
    }

    private static string FightTitle(VideoEntry v) => v.Fight?.Title ?? (v.Bracket ?? "Fight").Replace("Forever: ", "");

    /// <summary>What the search box looks through: the clip's own name, the app's name for it, the players, the zone, the bracket and the day.</summary>
    private bool ClipMatches(VideoEntry v)
    {
        if (_filter.StarredOnly && !v.Starred) return false;
        var q = _filter.Query;
        if (q.Length == 0) return true;
        var said = new List<string?> { v.Custom, v.GameTitle, v.Bracket, v.Fight?.Title, v.Fight?.Zone, ForeverPages.FoughtAt(v).ToString("dddd d MMMM yyyy HH:mm") };
        if (v.Fight != null) said.AddRange(v.Fight.Opponents);
        if (!v.IsForever && GameOf(v) is { } g) { said.Add(g.Row.Title); said.Add(g.Row.Sub); }
        var hay = string.Join(" ", said.Where(x => x != null));
        return q.Split(' ', StringSplitOptions.RemoveEmptyEntries).All(word => hay.Contains(word, StringComparison.OrdinalIgnoreCase));
    }

    private LibraryRow NoMatch() => _filter.Query.Length == 0
        ? new LibraryRow("No starred clips yet", "Star one from its page, or right-click it in this list")
        : new LibraryRow("Nothing matches", _filter.StarredOnly ? "Among your starred clips. Try another word, or turn Starred off" : "Try a player, a zone, or a name you gave a clip");

    /// <summary>The game whose first fight's clip is <paramref name="firstVideo"/>.</summary>
    private string? _shownGroup;   // the Forever game whose page is open (its first clip): only it can be renamed or deleted from a page

    private void ShowGroup(string firstVideo, string? tool = null, string? toast = null)
    {
        if (_view.CoreWebView2 == null) return;
        var group = GroupOf(firstVideo);
        if (group == null) { ShowForeverOverview(); return; }
        _shownFile = null;
        Show(ForeverPages.Group(group, tool, toast));
        _shownGroup = firstVideo;
    }

    private List<VideoEntry>? GroupOf(string firstVideo) =>
        ForeverPages.Groups(ForeverFights()).FirstOrDefault(g => g[0].Name == firstVideo);

    private void ShowOpponent(string name)
    {
        if (_view.CoreWebView2 == null) return;
        var fights = ForeverFights().Where(v => v.Fight?.Opponents.Contains(name) == true).ToList();
        if (fights.Count == 0) { ShowForeverOverview(); return; }
        _shownFile = null;
        Show(ForeverPages.Opponent(name, fights));
    }

    // ------------------------------------------------------------------ Looked at (2026-11-09, ObserverPages)
    // The Ask tab and AskBridge, which answered /ask through the website's search or Claude, were removed
    // on 2026-11-27 (Chriso: the built-in features cover it, and the bridge was complexity for little).

    private const string LookPrefix = "look:";
    private ObserverData? _observer;
    private readonly ForeverContext _context = new();
    private DateTime _observerAt;
    private string? _observerPage;   // what the page shows: "looked" or "look:<key>"

    /// <summary>The Observer addon's saved data, read again only when WoW has written it since.</summary>
    private ObserverData? Observer()
    {
        _settings.ForeverLogsDir ??= AppSettings.DetectForeverLogs(_settings.WowLogsDir);
        var file = ObserverData.FindFile(_settings.ForeverLogsDir);
        if (file == null) return _observer = null;
        var at = File.GetLastWriteTimeUtc(file);
        if (_observer != null && at == _observerAt && _observer.Path == file) return _observer;
        try
        {
            _observer = ObserverData.Load(file);
            _observerAt = at;
        }
        catch (Exception e) { Log($"Could not read the Auction House addon's data: {e.Message}"); }
        return _observer;
    }

    private bool ObserverChanged()
    {
        var file = ObserverData.FindFile(_settings.ForeverLogsDir);
        return file != null && File.GetLastWriteTimeUtc(file) != _observerAt;
    }

    private IEnumerable<LibraryRow> LookedRows()
    {
        var data = Observer();
        var subjects = data?.Subjects.Where(s => s.Kind == "item").OrderByDescending(s => s.Last).Take(300).ToList() ?? [];
        if (subjects.Count == 0)
        {
            yield return _settings.ForeverObserver
                ? new LibraryRow("Nothing yet", "In Forever, hold your mouse over an item for a few seconds, or open one in the auction house, then /reload")
                : new LibraryRow("The Auction House addon is off", "Settings > WoW Forever turns it on");
            yield break;
        }
        foreach (var s in subjects)
        {
            var last = s.LastLook;
            var sub = $"{(last?.Why != null ? "you said: " + last.Why : "probably " + (last?.Guess ?? "looking"))} · {s.Looks} look{(s.Looks == 1 ? "" : "s")} · {ObserverPages.When(s.Last)}";
            (string Text, int Tone)? badge = null;
            if (s.ItemId is { } id && ObserverData.FirstPricedLook(s)?.Price is { } was && data!.Latest(id) is { } now && now.At > s.First)
                badge = ObserverPages.Change(was, now.Min);
            else if (s.Kind == "talent") badge = s.TakenAt != null ? ("Taken", 1) : s.HadIt ? ("Had it", 0) : null;
            yield return new LibraryRow(s.Name, sub, badge?.Text, badge?.Tone ?? 0, LookPrefix + s.Key);
        }
    }

    private void ShowLookedOverview()
    {
        if (_view.CoreWebView2 == null) return;
        _shownFile = null;
        _observerPage = "looked";
        Show(ObserverPages.LookedOverview(Observer(), _settings));
    }

    private void ShowLook(string key)
    {
        if (_view.CoreWebView2 == null) return;
        var data = Observer();
        var s = data?.Subjects.FirstOrDefault(x => x.Key == key);
        if (data == null || s == null) { ShowLookedOverview(); return; }
        _shownFile = null;
        _observerPage = LookPrefix + key;
        Show(ObserverPages.Subject(data, s, s.Kind == "item" ? _context.ForItem(s.Name) : null));
    }

    // ------------------------------------------------------------------ From Blizzard (2026-12-16, ForeverContext)

    private const string BlizzardPrefix = "blizzard:";

    private IEnumerable<LibraryRow> BlizzardRows()
    {
        var posts = _context.Posts;
        if (posts.Count == 0)
        {
            yield return new LibraryRow("Nothing yet", _context.Problem ?? "Fetching Blizzard's posts from the website…");
            yield break;
        }
        foreach (var p in posts)
            yield return new LibraryRow(p.Title, $"{ContextPages.Day(p.Published)} · {p.Facts.Count} change{(p.Facts.Count == 1 ? "" : "s")}", File: BlizzardPrefix + p.Id);
    }

    private void ShowBlizzardOverview()
    {
        if (_view.CoreWebView2 == null) return;
        _shownFile = null;
        _observerPage = "blizzard";
        Show(ContextPages.Overview(_context));
    }

    private void ShowBlizzardPost(string id)
    {
        if (_view.CoreWebView2 == null) return;
        var post = _context.Posts.FirstOrDefault(p => p.Id == id);
        if (post == null) { ShowBlizzardOverview(); return; }
        _shownFile = null;
        _observerPage = BlizzardPrefix + id;
        // the items you've looked at, so a change naming one links to its page
        var looked = new Dictionary<string, (string Key, string Name)>();
        foreach (var s in Observer()?.Subjects.Where(x => x.Kind == "item") ?? [])
            looked.TryAdd(ForeverContext.Key(s.Name), (s.Key, s.Name));
        Show(ContextPages.Post(post, looked));
    }

    /// <summary>A link between the two tabs: opens the other tab, its row lit, and the page.</summary>
    private void OpenBlizzardPost(string id)
    {
        if (_tab != "From Blizzard") { _tab = "From Blizzard"; FillList(); }
        SelectQuietly(BlizzardPrefix + id);
        ShowBlizzardPost(id);
    }

    private void OpenLook(string key)
    {
        if (_tab != "Looked at") { _tab = "Looked at"; FillList(); }
        SelectQuietly(LookPrefix + key);
        ShowLook(key);
    }

    private async Task RefreshContextAsync()
    {
        var hadProblem = _context.Problem;
        bool changed;
        try { changed = await _context.RefreshAsync(_settings.ServerUrl, CancellationToken.None); }
        catch { return; }
        if (!changed && hadProblem == _context.Problem) return;
        if (_tab == "From Blizzard") FillList();
        RedrawObserverPage();
    }

    /// <summary>The Looked at page again, with what changed (Show skips it when nothing did).</summary>
    private void RedrawObserverPage()
    {
        switch (_observerPage)
        {
            case "looked" when _tab == "Looked at": ShowLookedOverview(); break;
            case { } p when p.StartsWith(LookPrefix, StringComparison.Ordinal) && _tab == "Looked at": ShowLook(p[LookPrefix.Length..]); break;
            case "blizzard" when _tab == "From Blizzard": ShowBlizzardOverview(); break;
            case { } p when p.StartsWith(BlizzardPrefix, StringComparison.Ordinal) && _tab == "From Blizzard": ShowBlizzardPost(p[BlizzardPrefix.Length..]); break;
        }
    }

    // ------------------------------------------------------------------ pages

    private bool _pageShown;

    /// <summary>A Watch link's place in the game (#r=ROUND&t=SECONDS, from the Improve tab), for a page drawn from a string.</summary>
    private static string AtMoment(string html, string? at)
        => at != null && System.Text.RegularExpressions.Regex.IsMatch(at, "^#r=\\d{1,2}&t=\\d{1,5}$")
            ? html.Replace("<head>", $"<head><script>window.mcAt = \"{at}\";</script>", StringComparison.OrdinalIgnoreCase) : html;

    private async Task ShowPageAsync(string file, string? moment = null)
    {
        _pageShown = true;
        if (string.IsNullOrEmpty(file) || string.IsNullOrEmpty(_settings.Key) || _view.CoreWebView2 == null) return;
        // The card's "Watch the timeline" for a game recorded on this PC: the timeline over that recording,
        // not over the YouTube copy the website would play (2026-11-22).
        if (System.Text.RegularExpressions.Regex.Match(file, "^watch-([0-9a-f]{32})\\.html$") is { Success: true } watch
            && GamePlayedAt(watch.Groups[1].Value) is { } playedAt && (VideoFor(playedAt) ?? VideoLibrary.ForGame(LoadVideos(), playedAt)) is { } local)
        {
            ShowVideo(local.Name, at: moment);
            return;
        }
        try
        {
            using var api = new ApiClient(_settings.ServerUrl, _settings.Key);
            var html = await api.PageAsync(file, CancellationToken.None);
            if (html == null) { Blank("This page has not been built on the website yet. Try again in a minute."); return; }

            // The pages use site-relative image paths (/storage/...): give them the site as their base.
            var withBase = html.Replace("<head>", $"<head><base href=\"{_settings.ServerUrl}/\">", StringComparison.OrdinalIgnoreCase);
            // A game's card (its file is the website's lobby id): the note box underneath.
            if (System.Text.RegularExpressions.Regex.Match(file, "^([0-9a-f]{32})\\.html$") is { Success: true } game)
            {
                var at = withBase.LastIndexOf("</body>", StringComparison.OrdinalIgnoreCase);
                var bar = ThisGamePage.NoteBar(game.Groups[1].Value);
                if (GamePlayedAt(game.Groups[1].Value) is { } played && VideoFor(played) is { } video) bar += VideoLibrary.WatchBar(video.Name);
                withBase = at >= 0 ? withBase.Insert(at, bar) : withBase + bar;
            }
            _shownFile = file;
            Show(AtMoment(withBase, moment));
        }
        catch (Exception e)
        {
            Blank($"Could not load this page: {e.Message}");
        }
    }

    /// <summary>A link inside a page to another page opens it here; anything else opens in the browser.</summary>
    private async void OnNavigationStarting(object? sender, CoreWebView2NavigationStartingEventArgs e)
    {
        if (!Uri.TryCreate(e.Uri, UriKind.Absolute, out var uri) || uri.Scheme is "data" or "about" || PageHost.Owns(uri)) return;
        if (_sc2Open && IsSc2Page(e.Uri)) return;   // the one page shown straight from the website (ShowSc2)

        // The welcome page's buttons (ShowWelcome).
        if (uri.Scheme == "mc-app")
        {
            e.Cancel = true;
            switch (uri.Host)
            {
                case "connect": await ConnectAsync(); break;
                case "open": if (_connectUrl != null) OpenUrl(_connectUrl); break;
                case "settings": OpenSettings(uri.AbsolutePath.Trim('/') == "games" ? "Games" : InForever ? "WoW Forever" : InSc2 ? "StarCraft II" : _settings.WowLogsDir == null ? "Arena games" : "Account"); break;
                case "sc2": _sc2Open = false; ShowSc2(); break;
                case "games": await PickAsync(uri.AbsolutePath.Trim('/').Split(',')); break;
                case "video": ShowVideo(Uri.UnescapeDataString(uri.AbsolutePath.Trim('/'))); break;
                case "game": OpenGame(uri.AbsolutePath.Trim('/')); break;
                case "fightgame":
                {
                    // a Forever clip's "All N fights": its game's page, selected in the list (0.6.47)
                    var first = Uri.UnescapeDataString(uri.AbsolutePath.Trim('/')).Replace('/', '\\');
                    SelectQuietly(GroupPrefix + first);
                    ShowGroup(first);
                    break;
                }
                case "folder": ShowInFolder(Uri.UnescapeDataString(uri.AbsolutePath.Trim('/'))); break;
                case "look": OpenLook(Uri.UnescapeDataString(uri.AbsolutePath.Trim('/'))); break;
                case "blizzard": OpenBlizzardPost(Uri.UnescapeDataString(uri.AbsolutePath.Trim('/'))); break;
            }
            return;
        }

        e.Cancel = true;
        var site = new Uri(_settings.ServerUrl);
        if (uri.Host == site.Host && uri.AbsolutePath.EndsWith(".html", StringComparison.OrdinalIgnoreCase) && !uri.AbsolutePath.StartsWith("/storage/"))
            await ShowPageAsync(Path.GetFileName(uri.AbsolutePath), uri.Fragment);
        else
            OpenUrl(e.Uri);
    }

    private string? _shown;
    private string? _shownFile;
    private DateTime? _reloadAt;
    private PageHost? _pages;

    /// <summary>Draws a page, unless it is the one already showing (no flash, no jump to the top).</summary>
    private void Show(string html)
    {
        if (_view.CoreWebView2 == null || _pages == null || html == _shown) return;
        if (!html.Contains(VideoLibrary.Host, StringComparison.Ordinal)) _shownVideo = null;   // not a video's page
        _shownGroup = null;   // ShowGroup sets it again
        _shown = html;
        _sc2Open = _sc2Ready = false;
        _pages.Show(html);
    }

    // ------------------------------------------------------------------ samples (0.6.0)

    private const string SamplePrefix = "sample:";
    private string? _syncNote;

    /// <summary>The website's sample pages (/wow/sample): real games with every name hidden.</summary>
    private async Task ShowSampleAsync(string tab)
    {
        if (_view.CoreWebView2 == null) return;
        try
        {
            using var http = new HttpClient { Timeout = TimeSpan.FromSeconds(20) };
            http.DefaultRequestHeaders.UserAgent.ParseAdd($"MindCollector-Desktop/{Application.ProductVersion}");
            var html = await http.GetStringAsync($"{_settings.ServerUrl}/wow/sample/page/{Uri.EscapeDataString(tab)}");
            _shownFile = null;
            Show(html.Replace("<head>", $"<head><base href=\"{_settings.ServerUrl}/\">", StringComparison.OrdinalIgnoreCase));
        }
        catch (Exception e)
        {
            Blank($"Could not load the sample: {e.Message}");
        }
    }

    // ------------------------------------------------------------------ videos (2026-10-25, VideoLibrary)

    private const string VideoPrefix = "video:";
    /// <summary>Starts a game row's second line when the game has a video.</summary>
    private const string Recorded = "▶ ";
    private List<VideoEntry> _videos = [];
    private string? _mappedVideos;
    private string? _shownVideo;   // the video the page plays, so deleting its folder clears the page
    private FileSystemWatcher? _videoWatch;
    private bool _videoWatchQueued;

    /// <summary>Serves the videos folder to the pages under VideoLibrary.Host; again whenever Settings may have moved it.</summary>
    private void MapVideos()
    {
        if (_view.CoreWebView2 == null) return;
        var dir = Recorder.VideosDir(_settings);
        if (dir == _mappedVideos) return;
        try
        {
            Directory.CreateDirectory(dir);
            if (_mappedVideos != null) _view.CoreWebView2.ClearVirtualHostNameToFolderMapping(VideoLibrary.Host);
            _view.CoreWebView2.SetVirtualHostNameToFolderMapping(VideoLibrary.Host, dir, CoreWebView2HostResourceAccessKind.Allow);
            _mappedVideos = dir;
            WatchVideos(dir);
        }
        catch (Exception e) { Log($"Could not open the videos folder {dir}: {e.Message}"); }
    }

    /// <summary>
    /// Videos deleted or moved outside the app, a game's whole folder included (0.6.19): the list
    /// redraws half a second later without them, and a page playing one of them goes back to the overview.
    /// </summary>
    private void WatchVideos(string dir)
    {
        _videoWatch?.Dispose();
        _videoWatch = new FileSystemWatcher(dir) { IncludeSubdirectories = true, NotifyFilter = NotifyFilters.FileName | NotifyFilters.DirectoryName };
        FileSystemEventHandler changed = (_, _) => QueueVideoRefresh();
        _videoWatch.Deleted += changed;
        _videoWatch.Renamed += (_, _) => QueueVideoRefresh();
        _videoWatch.EnableRaisingEvents = true;
    }

    private void QueueVideoRefresh()
    {
        if (_videoWatchQueued || IsDisposed) return;
        _videoWatchQueued = true;
        BeginInvoke(async () =>
        {
            await Task.Delay(500);
            _videoWatchQueued = false;
            LoadVideos();
            if (!_clipBusy && _shownVideo != null && !_videos.Any(v => v.Name == _shownVideo))
            {
                _shownVideo = null;
                if (InForever) ShowForeverOverview(); else Blank("That video is no longer in the videos folder.");
            }
            if (InForever ? _tab == "Fights" || _tab == "Opponents" : _tab is "Videos" or "Games") FillList();
        });
    }

    private List<VideoEntry> LoadVideos() => _videos = VideoLibrary.Load(Recorder.VideosDir(_settings));

    private VideoEntry? VideoFor(string playedAt) => VideoLibrary.ForGame(_videos, playedAt);

    private string? GamePlayedAt(string lobby) =>
        _index?.RootElement is { } r && r.TryGetProperty("games", out var games) && games.ValueKind == JsonValueKind.Object
            && games.TryGetProperty(lobby, out var g) ? Str(g, "playedAt") : null;

    /// <summary>The game a video is of, from the index: its lobby, and its row as the Games tab draws it.</summary>
    private (string Lobby, LibraryRow Row)? GameOf(VideoEntry v)
    {
        if (v.Rounds.Count == 0 || _index?.RootElement is not { } r) return null;
        foreach (var row in GameRows(r, at => VideoLibrary.ForGame([v], at)))
            if (row.Sub.StartsWith(Recorded, StringComparison.Ordinal) && row.File is { } f)
                return (f[..^".html".Length], row);
        return null;
    }

    private IEnumerable<LibraryRow> VideoRows()
    {
        // Forever's fight clips are on the Forever side (Fights), not here.
        foreach (var v in LoadVideos().Where(v => !v.IsForever && ClipMatches(v)))
        {
            var line = v.Started.ToString("ddd d MMM, HH:mm") + (v.Length is { } l ? $" · {VideoLibrary.Duration(l)}" : "") + (v.YouTubeId != null ? " · on YouTube" : "");
            var g = GameOf(v);
            var original = g?.Row.Title ?? (v.Bracket ?? "Video").Replace("Rated ", "");
            // a clip with its own name keeps the app's name in its second line
            if (v.Custom != null) line = $"{original} · {line}";
            yield return new LibraryRow(v.Custom ?? original, line, g?.Row.Badge, g?.Row.Tone ?? 0, VideoPrefix + v.Name, v.Starred);
        }
    }

    /// <summary>
    /// A video: on its game's Watch page from the website when it is of a game the website holds (the
    /// timeline of goes, deaths and defensives under it), otherwise the plain player.
    /// </summary>
    private const string YouTubeAction = "action:youtube";
    private const string YouTubeInviteAction = "action:youtube-invite";

    /// <summary>The upload picker (YouTubeQueueForm): recordings matched to a game, those on YouTube already among them, marked.</summary>
    private void OpenYouTubeQueue()
    {
        var items = LoadVideos()
            .Select(v => (Video: v, Game: GameOf(v)))
            .Where(x => x.Game != null)
            .Select(x =>
            {
                // The row's title is "Character · 3v3", or only the bracket when the game has no "you".
                var title = x.Game!.Value.Row.Title;
                var at = title.IndexOf(" · ", StringComparison.Ordinal);
                return new YouTubeQueueForm.Item(x.Video, x.Game.Value.Lobby, $"{title} {x.Game.Value.Row.Badge}".Trim(), at > 0 ? title[..at] : null);
            })
            .ToList();
        using var form = new YouTubeQueueForm(_settings, items.OrderByDescending(i => i.Video.Started).ToList(), Log);
        form.ShowDialog(this);
        _filling = true;
        _list.ClearSelected();
        _filling = false;
        FillList();
    }

    /// <param name="tool">"rename", "trim" or "delete": opened as the page loads (the list's menu, F2, Del).</param>
    /// <param name="toast">A line the page shows as it opens: what just happened.</param>
    private async void ShowVideo(string name, string? tool = null, string? toast = null, string? at = null)
    {
        if (_view.CoreWebView2 == null) return;
        name = name.Replace('/', '\\');   // a link's path inside the videos folder
        _shownVideo = name;
        MapVideos();
        var v = _videos.FirstOrDefault(x => x.Name == name) ?? LoadVideos().FirstOrDefault(x => x.Name == name);
        if (v == null) { Blank("That video is no longer in the videos folder."); return; }
        var game = v.IsForever ? null : GameOf(v);
        _shownFile = null;
        if (v.Fight != null) { Show(VideoLibrary.Page(v, FightTitle(v), null, tool, toast, PlaceOf(v))); return; }
        if (game is { } g && !string.IsNullOrEmpty(_settings.Key))
        {
            try
            {
                using var api = new ApiClient(_settings.ServerUrl, _settings.Key);
                if (await api.WatchPageAsync(g.Lobby, v, CancellationToken.None) is { } html)
                {
                    if (_shownVideo != name) return;   // another clip was opened meanwhile
                    // the clip's own buttons (ClipTools) join "Open this game" and "Show in folder" at its top
                    var snippet = ClipTools.Snippet(v, g.Row.Title, tool, toast);
                    html = VideoLibrary.WithSrc(html, v);   // a trimmed file at a new address, not the old one from the cache
                    html = html.Contains("</body>", StringComparison.OrdinalIgnoreCase)
                        ? html.Replace("</body>", snippet + "</body>", StringComparison.OrdinalIgnoreCase) : html + snippet;
                    Show(AtMoment(html.Replace("<head>", $"<head><base href=\"{_settings.ServerUrl}/\">", StringComparison.OrdinalIgnoreCase), at));
                    return;
                }
            }
            catch (Exception e) { Log($"Could not load this game's timeline: {e.Message}"); }
        }
        Show(VideoLibrary.Page(v, game?.Row.Title ?? (v.Bracket ?? "Video").Replace("Rated ", ""), game?.Lobby, tool, toast));
    }

    // ------------------------------------------------------------------ a clip's name, star, trim and delete (0.6.36, ClipTools)

    private bool _clipBusy;

    /// <summary>The clip's menu in the list: open, rename, star, trim, show in folder, delete.</summary>
    private void ShowClipMenu(string name, int index, Point at)
    {
        var v = _videos.FirstOrDefault(x => x.Name == name) ?? LoadVideos().FirstOrDefault(x => x.Name == name);
        if (v == null) return;
        var menu = DarkMenu.Create();
        DarkMenu.Item(menu, "Open", () => OpenClipTool(name, null), bold: true);
        DarkMenu.Item(menu, "Rename…", () => OpenClipTool(name, "rename"), "F2");
        DarkMenu.Item(menu, v.Starred ? "Remove star" : "Star", () => StarClip(v, !v.Starred));
        DarkMenu.Item(menu, "Trim…", () => OpenClipTool(name, "trim"));
        DarkMenu.Line(menu);
        DarkMenu.Item(menu, "Show in folder", () => ShowInFolder(name));
        DarkMenu.Line(menu);
        DarkMenu.Item(menu, "Delete…", () => OpenClipTool(name, "delete"), "Del", danger: true);
        _list.MenuIndex = index;
        menu.Closed += (_, _) => { _list.MenuIndex = -1; BeginInvoke(menu.Dispose); };
        menu.Show(_list, at);
    }

    /// <summary>A Forever game's menu in the Fights list (0.6.51): open, rename, show in folder, delete every fight in it.</summary>
    private void ShowGameMenu(string first, int index, Point at)
    {
        if (GroupOf(first) is not { } group) return;
        var menu = DarkMenu.Create();
        DarkMenu.Item(menu, "Open", () => OpenGameTool(first, null), bold: true);
        DarkMenu.Item(menu, "Rename…", () => OpenGameTool(first, "rename"), "F2");
        DarkMenu.Line(menu);
        DarkMenu.Item(menu, "Show in folder", () => ShowInFolder(first));
        DarkMenu.Line(menu);
        DarkMenu.Item(menu, $"Delete game ({group.Count} fights)…", () => OpenGameTool(first, "delete"), "Del", danger: true);
        _list.MenuIndex = index;
        menu.Closed += (_, _) => { _list.MenuIndex = -1; BeginInvoke(menu.Dispose); };
        menu.Show(_list, at);
    }

    /// <summary>Opens a game's page with Rename or Delete open (or neither); on its page already, the page opens it.</summary>
    private void OpenGameTool(string first, string? tool)
    {
        SelectQuietly(GroupPrefix + first);
        if (tool != null) _view.Focus();
        if (_shownGroup == first && _view.CoreWebView2 != null)
        {
            if (tool != null) PostToPage(new { type = "game-open", tool });
            return;
        }
        ShowGroup(first, tool);
    }

    /// <summary>A game's page asked to rename or delete it (ClipTools.GameSnippet). Only ever the game that page is showing.</summary>
    private async void OnGameMessage(JsonElement m)
    {
        var first = Str(m, "first").Replace('/', '\\');
        if (first.Length == 0 || first != _shownGroup) return;
        var dir = Recorder.VideosDir(_settings);
        if (GroupOf(first) is not { } group) { PostToPage(new { type = "game-error", message = "That game's fights are no longer in the videos folder." }); return; }
        var name = "\u201C" + (group.Select(v => v.GameTitle).FirstOrDefault(t => t != null) ?? group[0].Fight?.Zone ?? "the game") + "\u201D";
        try
        {
            switch (Str(m, "action"))
            {
                case "rename":
                    ClipTools.SetGameTitle(dir, group, Str(m, "title"));
                    LoadVideos();
                    FillList();
                    SelectQuietly(GroupPrefix + first);
                    break;

                case "delete":
                {
                    if (_clipBusy) return;
                    _clipBusy = true;
                    var at = -1;
                    for (var i = 0; i < _list.Items.Count; i++)
                        if (_list.Items[i] is LibraryRow r && r.File == GroupPrefix + first) { at = i; break; }
                    string? why;
                    try { why = await ClipTools.DeleteGameAsync(dir, group); }
                    finally { _clipBusy = false; }
                    LoadVideos();
                    FillList();
                    if (why != null)
                    {
                        Log($"Could not delete the game {first}: {why}");
                        PostToPage(new { type = "game-error", message = why });
                        return;
                    }
                    Log($"Moved the {group.Count} fights of the game {first} to the Recycle Bin.");
                    var said = $"Deleted {name} and its {group.Count} fights. They're in the Recycle Bin";
                    SetStatus(said);
                    // the row below takes its place, as in Explorer; else the one above; else the overview
                    LibraryRow? next = at >= 0 && at < _list.Items.Count && _list.Items[at] is LibraryRow { File: not null } below ? below
                        : at > 0 && at - 1 < _list.Items.Count && _list.Items[at - 1] is LibraryRow { File: not null } above ? above : null;
                    if (next?.File is { } nf && nf.StartsWith(GroupPrefix, StringComparison.Ordinal)) { SelectQuietly(nf); ShowGroup(nf[GroupPrefix.Length..], toast: said); }
                    else if (next?.File is { } vf && vf.StartsWith(VideoPrefix, StringComparison.Ordinal)) { SelectQuietly(vf); ShowVideo(vf[VideoPrefix.Length..], toast: said); }
                    else ShowForeverOverview();
                    break;
                }
            }
        }
        catch (Exception e)
        {
            Log($"Could not change the game {first}: {e.Message}");
            PostToPage(new { type = "game-error", message = e.Message });
        }
    }

    /// <summary>
    /// Opens the clip with one of its tools. On the page already playing it, the page opens the tool
    /// (no reload, so the video keeps its place); otherwise the clip's page opens with the tool.
    /// </summary>
    private void OpenClipTool(string name, string? tool)
    {
        SelectQuietly(VideoPrefix + name);
        // the dialog's keys (Enter, Esc) go to the page, not the list
        if (tool != null) _view.Focus();
        if (_shownVideo == name && _view.CoreWebView2 != null)
        {
            if (tool != null) PostToPage(new { type = "clip-open", tool });
            return;
        }
        ShowVideo(name, tool);
    }

    /// <summary>Lights a row without opening it again.</summary>
    private void SelectQuietly(string file)
    {
        for (var i = 0; i < _list.Items.Count; i++)
        {
            if (_list.Items[i] is not LibraryRow r || r.File != file) continue;
            if (_list.SelectedIndex == i) return;
            _filling = true;
            _list.SelectedIndex = i;
            _filling = false;
            return;
        }
    }

    private void StarClip(VideoEntry v, bool on)
    {
        try
        {
            ClipTools.SetStarred(Recorder.VideosDir(_settings), v.Name, on);
            if (_shownVideo == v.Name) PostToPage(new { type = "clip-star", on });
            LoadVideos();
            FillList();
            SetStatus(on ? $"Starred {ClipName(v)}" : $"Took the star off {ClipName(v)}");
        }
        catch (Exception e) { Log($"Could not star the clip: {e.Message}"); SetStatus("Couldn't star that clip: see Activity"); }
    }

    private string ClipName(VideoEntry v) => "\u201C" + (v.Custom ?? (v.IsForever ? FightTitle(v) : GameOf(v)?.Row.Title ?? v.Bracket ?? "the video")) + "\u201D";

    /// <summary>A clip's page asked for something (ClipTools' script). Only ever for the clip that page is showing.</summary>
    private async void OnClipMessage(JsonElement m)
    {
        var name = Str(m, "name").Replace('/', '\\');
        if (name.Length == 0 || name != _shownVideo) return;
        var dir = Recorder.VideosDir(_settings);
        var v = LoadVideos().FirstOrDefault(x => x.Name == name);
        if (v == null) { PostToPage(new { type = "clip-error", message = "That clip is no longer in the videos folder." }); return; }
        try
        {
            switch (Str(m, "action"))
            {
                case "star":
                    ClipTools.SetStarred(dir, name, m.TryGetProperty("on", out var on) && on.ValueKind == JsonValueKind.True);
                    LoadVideos();
                    FillList();
                    break;

                case "rename":
                    ClipTools.SetTitle(dir, name, Str(m, "title"));
                    LoadVideos();
                    FillList();
                    break;

                case "trim":
                {
                    if (_clipBusy) return;
                    _clipBusy = true;
                    var started = DateTime.Now;
                    var lastSent = -1;
                    string? why;
                    try
                    {
                        why = await ClipTools.TrimAsync(dir, v, Seconds(m, "from"), Seconds(m, "to"), p =>
                        {
                            var pc = (int)p;
                            if (pc == lastSent) return;
                            lastSent = pc;
                            BeginInvoke(() => { if (_shownVideo == name) PostToPage(new { type = "clip-progress", p }); });
                        });
                    }
                    finally { _clipBusy = false; }
                    if (why != null)
                    {
                        Log($"Could not trim {name}: {why}");
                        PostToPage(new { type = "clip-error", message = why });
                        return;
                    }
                    var after = LoadVideos().FirstOrDefault(x => x.Name == name);
                    var kept = after?.Length is { } k ? VideoLibrary.Duration(k) : null;
                    Log($"Trimmed {name} to {kept ?? "?"} in {(DateTime.Now - started).TotalSeconds:N0}s; the original is in the Recycle Bin.");
                    FillList();
                    _shown = null;
                    ShowVideo(name, toast: kept != null ? $"Trimmed to {kept}. The original is in the Recycle Bin" : "Trimmed. The original is in the Recycle Bin");
                    break;
                }

                case "delete":
                {
                    if (_clipBusy) return;
                    _clipBusy = true;
                    string? why;
                    // the row below takes its place in the list, as in Explorer
                    var at = -1;
                    for (var i = 0; i < _list.Items.Count; i++)
                        if (_list.Items[i] is LibraryRow r && r.File == VideoPrefix + name) { at = i; break; }
                    try { why = await ClipTools.DeleteAsync(dir, v); }
                    finally { _clipBusy = false; }
                    if (why != null)
                    {
                        Log($"Could not delete {name}: {why}");
                        PostToPage(new { type = "clip-error", message = why });
                        return;
                    }
                    Log($"Moved {name} to the Recycle Bin.");
                    var said = $"Deleted {ClipName(v)}. It's in the Recycle Bin";
                    _shownVideo = null;
                    LoadVideos();
                    FillList();
                    SetStatus(said);
                    string? next = null;
                    if (at >= 0 && at < _list.Items.Count && _list.Items[at] is LibraryRow { File: { } below } && below.StartsWith(VideoPrefix, StringComparison.Ordinal)) next = below;
                    else if (at > 0 && at - 1 < _list.Items.Count && _list.Items[at - 1] is LibraryRow { File: { } above } && above.StartsWith(VideoPrefix, StringComparison.Ordinal)) next = above;
                    if (next != null)
                    {
                        SelectQuietly(next);
                        ShowVideo(next[VideoPrefix.Length..], toast: said);
                    }
                    else if (InForever && Path.GetDirectoryName(name) is { Length: > 0 } folder
                        && ForeverPages.Groups(ForeverFights()).FirstOrDefault(g => g.Any(x => Path.GetDirectoryName(x.Name) == folder)) is { } game)
                    {
                        // opened from a battleground's page: back to that game, without it
                        if (game.Count == 1) { SelectQuietly(VideoPrefix + game[0].Name); ShowVideo(game[0].Name, toast: said); }
                        else { SelectQuietly(GroupPrefix + game[0].Name); ShowGroup(game[0].Name); }
                    }
                    else if (InForever) ShowForeverOverview();
                    else Blank(said + ".");
                    break;
                }
            }
        }
        catch (Exception e)
        {
            Log($"Could not change the clip {name}: {e.Message}");
            PostToPage(new { type = "clip-error", message = $"That didn't work: {e.Message}" });
        }
    }

    private void PostToPage(object message)
    {
        try { _view.CoreWebView2?.PostWebMessageAsJson(JsonSerializer.Serialize(message)); } catch { }
    }

    private static double Seconds(JsonElement e, string name) =>
        e.TryGetProperty(name, out var n) && n.ValueKind == JsonValueKind.Number ? n.GetDouble() : 0;

    private async void OpenGame(string lobby)
    {
        if (!System.Text.RegularExpressions.Regex.IsMatch(lobby, "^[0-9a-f]{32}$")) return;
        _tab = "Games";
        FillList();
        await ShowPageAsync(lobby + ".html");
    }

    private void ShowInFolder(string name)
    {
        name = name.Replace('/', '\\');
        var dir = Recorder.VideosDir(_settings);
        var path = VideoLibrary.FullPath(dir, name) ?? Path.Combine(dir, Path.GetFileName(name));
        try { System.Diagnostics.Process.Start("explorer.exe", File.Exists(path) ? $"/select,\"{path}\"" : $"\"{Path.GetDirectoryName(path)}\""); }
        catch (Exception e) { Log($"Could not open the folder: {e.Message}"); }
    }

    // ------------------------------------------------------------------ this game, notes and marks (2026-10-25)

    private void ShowThisGame()
    {
        _shownFile = null;
        _sentVersion = -1;
        Show(ThisGamePage.Html());
        SendLiveState();
    }

    /// <summary>Once a second: the nav's dot, the status line, the players' experience, and "This game" when it changed.</summary>
    private async Task LiveTickAsync()
    {
        if (++_lightTick % 5 == 0) UpdateRecordLight();
        // Forever's state (open, OBS's buffer) has no event of its own: look every five seconds.
        if (InForever && _lightTick % 5 == 0 && !_recording) SetStatus(WatchingText());
        if (_settings.Plays(Games.Sc2) && _lightTick % 5 == 0) await CheckReplaysAsync();
        // The Observer addon's data changes at each /reload in game: redraw its list and page then.
        if (InForever && _tab == "Looked at" && _lightTick % 5 == 0 && ObserverChanged()) { FillList(); RedrawObserverPage(); }
        // Blizzard's posts from the website, at most once an hour while a page that shows them is open (ForeverContext).
        if (InForever && _tab is "From Blizzard" or "Looked at") _ = RefreshContextAsync();
        var active = _settings.Plays(Games.Wow) && _live.Active;
        if (_tabs.TryGetValue("This game", out var nav) && nav.Dot != active)
        {
            nav.Dot = active;
            nav.Invalidate();
            _sentVersion = -1;   // in or out of a game is a change of time, not of the log
            if (_tab == "This game") FillList();
            if (!_recording) SetStatus(active ? "In an arena" : WatchingText());
        }
        if (_tab == "This game") SendLiveState();
        if (_reloadAt is { } due && DateTime.Now >= due)
        {
            _reloadAt = null;
            if (_shownFile != null) await ShowPageAsync(_shownFile);
        }
        if (active && DateTime.Now >= _nextPlayersAsk) await AskPlayersAsync();
        if (active) await AskPlaysAsync();
        // A game just ended: send it now (waits for a pass already running, then goes).
        if (_endSync is { } send && DateTime.Now >= send && !_busy)
        {
            _endSync = null;
            await SyncAsync(manual: false, justEnded: true);
        }
        if (DateTime.Now < _fastRefreshUntil && _lightTick % 2 == 0) await RefreshIndexAsync();
    }

    /// <summary>The state to "This game", only when something on it changed (the clock runs in the page).</summary>
    private void SendLiveState()
    {
        if (_view.CoreWebView2 == null || _tab != "This game") return;
        if (_live.Version == _sentVersion && !_notesChanged) return;
        _sentVersion = _live.Version;
        _notesChanged = false;

        var state = _live.Snapshot(_experience);
        if (!_live.Active) state["state"] = "idle";
        var start = _live.RoundStart;
        var notes = new System.Text.Json.Nodes.JsonArray();
        foreach (var n in _notes.ForVisit(_live.Visit))
        {
            var when = n.Kind == "next" ? "next game" : n.RoundStart is { } rs && DateTime.TryParse(rs, out var r) && DateTime.TryParse(n.At, out var a)
                ? (a >= r ? $"{(n.Round > 1 ? $"R{n.Round} " : "")}{(int)(a - r).TotalMinutes}:{(a - r).Seconds:00}" : "prep")
                : "prep";
            notes.Add(new System.Text.Json.Nodes.JsonObject { ["id"] = n.Id, ["kind"] = n.Kind, ["text"] = n.Text, ["when"] = when, ["sent"] = n.Sent });
        }
        state["notes"] = notes;
        if (_live.Matchup() is { } m && _plays.GetValueOrDefault(PlaysKey(m)) is { Length: > 0 } plays)
            state["plays"] = System.Text.Json.Nodes.JsonNode.Parse(plays);
        state["waiting"] = new System.Text.Json.Nodes.JsonArray(_notes.Waiting(start).Select(n => (System.Text.Json.Nodes.JsonNode)n.Text).ToArray());
        state["type"] = "state";
        try { _view.CoreWebView2.PostWebMessageAsJson(state.ToJsonString()); } catch { }
    }

    /// <summary>
    /// The experience of everyone named in the game (Gladiator seasons, best 3v3), from the website:
    /// what it already knows now, the rest a little later once it has looked them up.
    /// </summary>
    private async Task AskPlayersAsync()
    {
        _nextPlayersAsk = DateTime.Now.AddSeconds(15);
        if (string.IsNullOrEmpty(_settings.Key)) return;
        var names = _live.Names().Where(n => !_experience.ContainsKey(n) && _asked.GetValueOrDefault(n) < 6).ToList();
        if (names.Count == 0) return;
        foreach (var n in names) _asked[n] = _asked.GetValueOrDefault(n) + 1;
        try
        {
            using var api = new ApiClient(_settings.ServerUrl, _settings.Key);
            var (known, _) = await api.PlayersAsync(names, CancellationToken.None);
            foreach (var (name, x) in known) _experience[name] = x;
            if (known.Count > 0) _sentVersion = -1;
        }
        catch { /* the website without the endpoint yet, or offline: the names still show */ }
    }

    /// <summary>Your plays against each team met since the app opened, by matchup: "" while asked for or when the website had none.</summary>
    private readonly Dictionary<string, string> _plays = [];

    /// <summary>"This game" (0.7.0): your plays for this team, asked once per matchup. Without them the page is as it was.</summary>
    private async Task AskPlaysAsync()
    {
        if (string.IsNullOrEmpty(_settings.Key) || _live.Matchup() is not { } m) return;
        var key = PlaysKey(m);
        if (!_plays.TryAdd(key, "")) return;
        try
        {
            using var api = new ApiClient(_settings.ServerUrl, _settings.Key);
            _plays[key] = await api.AgainstAsync(m.Spec, m.Them, CancellationToken.None);
            _sentVersion = -1;
        }
        catch { /* offline, or a website without it yet: the players still show */ }
    }

    private static string PlaysKey((string Spec, List<string> Them) m) => $"{m.Spec}|{string.Join('|', m.Them)}";

    /// <summary>Messages from the app's own pages (ThisGamePage): a note, or a mark.</summary>
    private void OnPageMessage(object? sender, CoreWebView2WebMessageReceivedEventArgs e)
    {
        try
        {
            using var doc = JsonDocument.Parse(e.WebMessageAsJson);
            var m = doc.RootElement;
            var type = Str(m, "type");
            // The website's own page may say what an SC2 page says and nothing else; the app's pages everything else.
            var ours = Uri.TryCreate(e.Source, UriKind.Absolute, out var from) && PageHost.Owns(from);
            if (!ours) { if (_sc2Open && IsSc2Page(e.Source)) OnSc2Message(m.Clone()); return; }
            if (type == "clip") { OnClipMessage(m.Clone()); return; }
            if (type == "game") { OnGameMessage(m.Clone()); return; }
            if (type == "mark") { AddMark(); return; }
            if (type != "note") return;

            var text = Str(m, "text").Trim();
            if (text.Length == 0) return;
            var target = Str(m, "target");
            var markId = Str(m, "mark");
            if (target == "live" && markId != "") _notes.Write(markId, text);
            else if (target == "next") _notes.Add("next", text);
            else if (target == "idea") { SendIdea(text, Str(m, "lobby") is { Length: 32 } on ? on : null); return; }
            else if (target == "game" && Str(m, "lobby") is { Length: 32 } lobby)
            {
                _notes.Add("note", text, lobby: lobby);
                _reloadAt = DateTime.Now.AddSeconds(20);   // the card redraws on the website with the note
            }
            else _notes.Add("note", text, live: _live.Active || _live.State == "ended" ? _live : null);

            _view.CoreWebView2.PostWebMessageAsJson("{\"type\":\"saved\",\"kind\":\"note\"}");
            _ = FlushNotesAsync();
        }
        catch (Exception ex) { Log($"Could not save the note: {ex.Message}"); }
    }

    /// <summary>An idea for MindCollector (0.10.0): on no card, and kept here until the website has it, like any note.</summary>
    private void SendIdea(string text, string? lobby = null)
    {
        _notes.Add("idea", text, lobby: lobby);
        _view.CoreWebView2?.PostWebMessageAsJson("{\"type\":\"saved\",\"kind\":\"idea\"}");
        SetStatus(string.IsNullOrEmpty(_settings.Key) ? "Your idea is kept here, and goes once you connect." : "Your idea is on its way. Thank you.");
        _ = FlushNotesAsync();
    }

    /// <summary>The suggestion box, from the Ideas button or the tray menu: for any game and any page.</summary>
    private void AskIdea()
    {
        using var f = new IdeaForm();
        if (f.ShowDialog(Visible ? this : null) == DialogResult.OK && f.Idea.Length > 0) SendIdea(f.Idea);
    }

    /// <summary>Ctrl+Shift+M (or the button): the moment, marked, with a sound and nothing else.</summary>
    private void AddMark()
    {
        if (!_settings.Plays(Games.Wow)) return;
        var note = _notes.Add("mark", "", live: _live.Active || _live.State == "ended" ? _live : null);
        System.Media.SystemSounds.Asterisk.Play();
        Log(_live.Round > 0 && note.RoundStart != null ? $"Marked a moment in round {_live.Round}." : "Marked a moment.");
        _ = FlushNotesAsync();
    }

    private bool _flushing;

    private async Task FlushNotesAsync()
    {
        if (_flushing || string.IsNullOrEmpty(_settings.Key)) return;
        _flushing = true;
        try
        {
            using var api = new ApiClient(_settings.ServerUrl, _settings.Key);
            await _notes.FlushAsync(api, CancellationToken.None);
        }
        catch (Exception e) when (e is HttpRequestException or TaskCanceledException) { /* offline: next tick */ }
        catch (ApiClient.KeyRejectedException) { }
        finally { _flushing = false; }
    }

    /// <summary>The character picker over the Games list: every character in the games, once there are two.</summary>
    private void FillCharacters(JsonElement? root)
    {
        var names = new List<string>();
        if (root is { } r && r.TryGetProperty("games", out var games) && games.ValueKind == JsonValueKind.Object)
            names = games.EnumerateObject().Select(g => Str(g.Value, "you")).Where(s => s != "").Distinct().OrderBy(s => s).ToList();
        _character.Visible = _tab == "Games" && names.Count > 1;
        var items = new List<string> { "All characters" };
        items.AddRange(names);
        if (!_character.Items.Cast<string>().SequenceEqual(items))
        {
            _character.Items.Clear();
            foreach (var i in items) _character.Items.Add(i);
        }
        var at = _settings.Character != null ? items.IndexOf(_settings.Character) : 0;
        _character.SelectedIndex = Math.Max(0, at);
    }

    // ------------------------------------------------------------------ the hotkey

    [System.Runtime.InteropServices.DllImport("user32.dll")]
    private static extern bool RegisterHotKey(IntPtr hWnd, int id, uint modifiers, uint vk);

    [System.Runtime.InteropServices.DllImport("user32.dll")]
    private static extern bool UnregisterHotKey(IntPtr hWnd, int id);

    private const int HotkeyId = 0x4D43;   // "MC"

    /// <summary>Ctrl+Shift+M from anywhere, WoW included (the developer app's hotkey).</summary>
    protected override void OnHandleCreated(EventArgs e)
    {
        base.OnHandleCreated(e);
        if (!_settings.MarkHotkey) return;
        const uint ctrl = 0x2, shift = 0x4, noRepeat = 0x4000;
        if (!RegisterHotKey(Handle, HotkeyId, ctrl | shift | noRepeat, (uint)Keys.M))
            Log("Ctrl+Shift+M is taken by another program, so it cannot mark moments. The tray menu's \"Mark this moment\" still does.");
    }

    protected override void OnHandleDestroyed(EventArgs e)
    {
        UnregisterHotKey(Handle, HotkeyId);
        base.OnHandleDestroyed(e);
    }

    protected override void WndProc(ref Message m)
    {
        if (m.Msg == 0x0312 && m.WParam.ToInt32() == HotkeyId) AddMark();
        base.WndProc(ref m);
    }

    private void Blank(string message) =>
        Show(
            "<!doctype html><html><body style=\"margin:0;height:100vh;display:flex;align-items:center;justify-content:center;background:#121212;color:#B3B3B3;font-family:Segoe UI,Arial;font-size:15px\"><p style=\"max-width:420px;text-align:center;line-height:1.5\">"
            + System.Net.WebUtility.HtmlEncode(message) + "</p></body></html>");

    // ------------------------------------------------------------------ bits

    private void OpenSettings(string section = "Account")
    {
        using var f = new SettingsForm(_settings, section, new SettingsForm.Doors(UpdateNowAsync, ShowActivity, () => OpenUrl($"{_settings.ServerUrl}/wow/coach")));
        var before = Games.On(_settings);
        var result = f.ShowDialog(this);
        if (_exiting) return;   // an update from About is going in
        if (Picking) { SetStatus(WatchingText()); if (result == DialogResult.Retry) _ = ConnectAsync(); return; }
        if (!before.SequenceEqual(Games.On(_settings))) GamesChanged(before);
        if (result == DialogResult.Retry)   // Settings' Connect button
        {
            _ = ConnectAsync();
            return;
        }
        // Changes are kept as they are made, so closing it is when the rest of the app takes them up.
        SetStatus(WatchingText());
        UpdateRecordLight();
        CheckAddon();
        MapVideos();
        if (_tab == "Videos") FillList();
        _ = RefreshIndexAsync();
    }

    // ------------------------------------------------------------------ which games are on (0.8.0, Games)

    /// <summary>The first page's button: the games are kept, and the app starts on them.</summary>
    private async Task PickAsync(IEnumerable<string> ids)
    {
        var picked = Games.Known(ids);
        if (!Picking || picked.Count == 0) return;
        _settings.Games = picked;
        _settings.Save();
        Log($"Games: {string.Join(", ", Games.On(_settings).Select(g => g.Name))}.");
        CheckAddon();
        MapVideos();
        OpenGameSide(Games.On(_settings)[0]);
        UpdateRecordLight();
        // Arena games are read by the website, so they need an account; Forever's fights stay on this PC.
        if (!_settings.Plays(Games.Wow)) return;
        if (string.IsNullOrEmpty(_settings.Key)) await ConnectAsync();
        else await RefreshIndexAsync();
    }

    /// <summary>Settings turned a game on or off: the open page moves off one that went, and a new one is looked for.</summary>
    private void GamesChanged(List<Game> before)
    {
        var on = Games.On(_settings);
        Log($"Games: {string.Join(", ", on.Select(g => g.Name))}.");
        var added = on.Except(before).ToList();
        foreach (var g in added) Games.Found(_settings, g.Id);   // where it is, for its addon and its logs
        _settings.Save();
        if (added.Count == 1) OpenGameSide(added[0]);   // just turned on: there it is
        else if (!on.Contains(Current)) OpenGameSide(on[0]);
        else FillList();
    }

    /// <summary>Installs or updates the arena-log addon, and says so when anything changed or is wrong.</summary>
    private void CheckAddon()
    {
        if (_settings.Plays(Games.Wow)) CheckArenaAddon();
        CheckForeverAddon();
    }

    private void CheckArenaAddon()
    {
        try
        {
            var outcome = AddonInstaller.Ensure(_settings.WowLogsDir);
            Log(outcome.Message);
            if (outcome.State is AddonInstaller.State.Installed or AddonInstaller.State.Updated)
                _tray.ShowBalloonTip(6000, "Addon ready", outcome.Message, ToolTipIcon.Info);
            else if (outcome.State != AddonInstaller.State.UpToDate)
                SetStatus(outcome.Message);
        }
        catch (Exception e)
        {
            Log($"Could not install the addon: {e.Message}");
            SetStatus($"Could not install the addon: {e.Message}");
        }
    }

    /// <summary>
    /// WoW Forever's addons, once Forever is found: the log addon (keeps logging on) when fights are
    /// recorded, and the Observer addon (Looked at, the Auction House addon) unless turned off.
    /// </summary>
    private void CheckForeverAddon()
    {
        if (!_settings.Plays(Games.Forever) || (!_settings.RecordForever && !_settings.ForeverObserver)) return;
        _settings.ForeverLogsDir ??= AppSettings.DetectForeverLogs(_settings.WowLogsDir);
        if (_settings.ForeverLogsDir == null) return;
        var addons = new List<AddonInstaller.Addon>();
        if (_settings.RecordForever) addons.Add(AddonInstaller.Forever);
        if (_settings.ForeverObserver) addons.Add(AddonInstaller.Observer);
        foreach (var addon in addons)
            try
            {
                var outcome = AddonInstaller.Ensure(addon, _settings.ForeverLogsDir);
                Log(outcome.Message);
                if (outcome.State is AddonInstaller.State.Installed or AddonInstaller.State.Updated)
                    _tray.ShowBalloonTip(6000, $"{addon.Title} ready", outcome.Message, ToolTipIcon.Info);
            }
            catch (Exception e) { Log($"Could not install the {addon.Title}: {e.Message}"); }
    }

    private void Log(string text)
    {
        var line = $"[{DateTime.Now:dd MMM HH:mm:ss}] {text}";
        try
        {
            Directory.CreateDirectory(AppSettings.Dir);
            if (File.Exists(_activityFile) && new FileInfo(_activityFile).Length > 1_000_000)
                File.Move(_activityFile, _activityFile + ".old", overwrite: true);
            File.AppendAllText(_activityFile, line + Environment.NewLine);
        }
        catch { }
        lock (_activity)
        {
            _activity.Add(line);
            if (_activity.Count > 500) _activity.RemoveRange(0, 100);
        }
        _reporter?.Note(text);   // a problem goes to the website too (Reporter, 0.6.50)
    }

    private void ShowActivity()
    {
        string text;
        lock (_activity) text = string.Join(Environment.NewLine, _activity);
        var box = new TextBox
        {
            Multiline = true, ReadOnly = true, ScrollBars = ScrollBars.Both, WordWrap = false, Dock = DockStyle.Fill,
            BackColor = Theme.Panel, ForeColor = Theme.Ink, Font = new Font("Consolas", 9.5f), BorderStyle = BorderStyle.None,
            Text = text.Length > 0 ? text : "Nothing yet.",
        };
        var f = new Form { Text = "MindCollector activity", Icon = Theme.AppIcon(), Size = new Size(900, 520), StartPosition = FormStartPosition.CenterParent, BackColor = Theme.Panel };
        Theme.DarkTitleBar(f);
        f.Controls.Add(box);
        f.Shown += (_, _) => { box.SelectionStart = box.TextLength; box.ScrollToCaret(); };
        f.Show(this);
    }

    /// <summary>
    /// The Recording light (2026-11-03), every 5 seconds and when a recording starts or stops. On
    /// 3 Nov an OBS in Safe Mode cost a whole evening's videos, said only in Activity, one line a game.
    /// </summary>
    private void UpdateRecordLight()
    {
        if (!_settings.RecordGames) { _recLight.Set(RecordLight.State.Off, null); return; }
        if (_recording) { _recLight.Set(RecordLight.State.Recording, null); return; }
        var problem = ObsSetup.Problem();
        // A closed OBS looks fine from here; if the app could not open it for the last game, say so.
        if (problem == null && !ObsSetup.Running() && _recorder.LastFailure is { } f && DateTime.Now - f.At < TimeSpan.FromMinutes(15))
            problem = $"The last game could not be recorded: {f.Why}";
        _recLight.Set(problem == null ? RecordLight.State.Ready : RecordLight.State.Problem, problem);
    }

    private void OnRecordLightClick()
    {
        switch (_recLight.Current)
        {
            case RecordLight.State.Off: OpenSettings("Recording"); break;
            case RecordLight.State.Problem:
                MessageBox.Show(this, _recLight.Why, "Games are not being recorded", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                break;
            default: ShowActivity(); break;
        }
    }

    private void SetStatus(string text)
    {
        if (InvokeRequired) { BeginInvoke(() => SetStatus(text)); return; }
        _status.Text = text;
    }

    private static string Str(JsonElement e, string name) =>
        e.TryGetProperty(name, out var v) ? v.ValueKind switch
        {
            JsonValueKind.String => v.GetString() ?? "",
            JsonValueKind.Number => v.ToString(),
            JsonValueKind.Null => "",
            _ => v.ToString(),
        } : "";

    /// <summary>Opens a web link in the browser. Nothing else: the shell would also run a file path, or any protocol a page named.</summary>
    internal static void OpenUrl(string url)
    {
        if (!Uri.TryCreate(url, UriKind.Absolute, out var uri) || uri.Scheme is not ("http" or "https")) return;
        try { System.Diagnostics.Process.Start(new System.Diagnostics.ProcessStartInfo(url) { UseShellExecute = true }); } catch { }
    }

    protected override void Dispose(bool disposing)
    {
        if (disposing) { _reporter.SaveForLater(); _timer.Dispose(); _liveTimer.Dispose(); _recorder.Dispose(); _forever.Dispose(); _tray.Dispose(); _index?.Dispose(); }
        base.Dispose(disposing);
    }
}
