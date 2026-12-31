namespace MindCollector.Desktop;

internal static class Program
{
    /// <summary>
    /// Ends the process itself once everything here is done (0.9.0). Left to Windows, unloading the graphics
    /// libraries sometimes never finished: the window was gone and the app stayed in Task Manager. By then the
    /// settings are saved and the mutex is let go, so there is nothing left to wait for.
    /// </summary>
    [STAThread]
    private static int Main(string[] args)
    {
        var code = Run(args);
        TerminateProcess(GetCurrentProcess(), (uint)code);
        return code;
    }

    [System.Runtime.InteropServices.DllImport("kernel32.dll")]
    private static extern IntPtr GetCurrentProcess();

    [System.Runtime.InteropServices.DllImport("kernel32.dll")]
    private static extern bool TerminateProcess(IntPtr process, uint code);

    private static int Run(string[] args)
    {
        // Diagnostics, for a tester to run and send back, and for checking a build without the window.
        if (args.Length >= 2 && args[0] == "--check-log") return Diagnostics.CheckLog(args[1]);
        if (args.Length >= 1 && args[0] == "--sync-once") return Diagnostics.SyncOnce(args);
        if (args.Length >= 1 && args[0] == "--report-once") return Diagnostics.ReportOnce(args);
        if (args.Length >= 3 && args[0] == "--install-addon") return Diagnostics.InstallAddon(args[2], replace: args.Contains("--replace"), forever: args.Contains("--forever"), observer: args.Contains("--observer"));
        if (args.Length >= 3 && args[0] == "--context-pages") return Diagnostics.ContextPagesCheck(args);
        if (args.Length >= 1 && args[0] == "--check-observer") return Diagnostics.CheckObserver(args.Length > 1 ? args[1] : null);
        if (args.Length >= 5 && args[0] == "--share-market") return Diagnostics.ShareMarket(args);
        if (args.Length >= 3 && args[0] == "--gear-json") return Diagnostics.GearJson(args);
        if (args.Length >= 4 && args[0] == "--scan-json") return Diagnostics.ScanJsonOffline(args);
        if (args.Length >= 2 && args[0] == "--check-recorder") return Diagnostics.CheckRecorder(args.Skip(1));
        if (args.Length >= 1 && args[0] == "--obs-test") return Diagnostics.ObsTest(args);
        if (args.Length >= 2 && args[0] == "--check-forever") return Diagnostics.CheckForever(args[1]);
        if (args.Length >= 1 && args[0] == "--replay-test") return Diagnostics.ReplayTest(args);
        // --forever-pages VIDEOS OUT: a Forever game's page and its middle clip's page as HTML files, to look at (0.6.47)
        if (args.Length >= 3 && args[0] == "--forever-pages") return Diagnostics.ForeverPagesShot(args[1], args[2]);
        // --send-forever-fights: the saved games' log lines not sent yet, to the website in settings (ForeverFightShare; send-forever-fights.txt)
        if (args.Length >= 1 && args[0] == "--send-forever-fights") return Diagnostics.SendForeverFights();
        if (args.Length >= 1 && args[0] == "--replay-stop") return Diagnostics.ReplayStop();
        if (args.Length >= 1 && args[0] == "--settings-test") return Diagnostics.SettingsTest();
        if (args.Length >= 2 && args[0] == "--settings-shot") return Diagnostics.SettingsShot(args[1], args.Length > 2 && int.TryParse(args[2], out var sw) ? sw : null, args.Length > 3 ? args[3] : "Account");
        if (args.Length >= 1 && args[0] == "--obs-scene-test") return Diagnostics.ObsSceneTest(args);
        if (args.Length >= 5 && args[0] == "--cut") return Diagnostics.Cut(args);
        // --clip-test DIR NAME FROM TO [delete]: rename, star and trim a clip in a test copy of a videos folder, then delete it (ClipTools; clip-test.txt)
        if (args.Length >= 5 && args[0] == "--clip-test") return Diagnostics.ClipTest(args);
        // --game-test DIR TITLE [delete]: name, read back and (optionally) delete a Forever game in a test copy of a videos folder (game-test.txt)
        if (args.Length >= 3 && args[0] == "--game-test") return Diagnostics.GameTest(args);
        // --clip-page DIR NAME OUT [rename|trim|delete]: the clip's page as the app draws it, to look at in a browser
        if (args.Length >= 4 && args[0] == "--clip-page") return Diagnostics.ClipPage(args);
        // --library-shot PATH [query]: the clip list with its search, stars and menu, drawn off-screen to a PNG
        if (args.Length >= 2 && args[0] == "--library-shot") return Diagnostics.LibraryShot(args);
        if (args.Length >= 1 && args[0] == "--check-record-light") return Diagnostics.CheckRecordLight();
        if (args.Length >= 1 && args[0] == "--rec-test") return Diagnostics.RecTest(args);
        // --snap PATH: one frame of the running WoW window as a PNG (pictures of the addon for the website)
        if (args.Length >= 2 && args[0] == "--snap") { var w = NativeRecorder.FindWow(); if (w == IntPtr.Zero) return 2; NativeRecorder.SnapAsync(w, args[1]).GetAwaiter().GetResult(); return 0; }
        if (args.Length >= 1 && args[0] == "--obs-buffer-off") { var (ok, m) = ObsCheck.RestartAsync(() => ObsSetup.SetReplayBufferInProfile(false, 0, out _), CancellationToken.None).GetAwaiter().GetResult(); Console.WriteLine(m); return ok ? 0 : 1; }
        if (args.Length >= 1 && args[0] == "--obs-check") return Diagnostics.ObsCheckRun(args.Contains("forever"), args.Contains("restart"));
        if (args.Length >= 2 && args[0] == "--loudness") return Diagnostics.Loudness(args[1]);
        if (args.Length >= 1 && args[0] == "--obs-audio") return Diagnostics.ObsAudio();
        if (args.Length >= 2 && args[0] == "--fight-groups") return Diagnostics.FightGroups(args[1]);
        if (args.Length >= 2 && args[0] == "--file-forever") return Diagnostics.FileForever(args[1]);
        // --keep-forever-logs LOGS VIDEOS ARCHIVE: ForeverLogKeeper on test copies (keep-forever-logs.txt)
        if (args.Length >= 4 && args[0] == "--keep-forever-logs") return Diagnostics.KeepForeverLogs(args[1], args[2], args[3]);
        // --obs-set-encoder ENCODER QUALITY [STREAMENCODER]: restarts OBS with Simple mode set so (a processor encoder, to test the setup switching it back)
        if (args.Length >= 3 && args[0] == "--obs-set-encoder") { var (enc, q) = (args[1], args[2]); var (ok, m) = ObsCheck.RestartAsync(() => ObsSetup.EditProfile(l => ObsSetup.SetIni(l, "SimpleOutput", "RecEncoder", enc, v => v == enc) | ObsSetup.SetIni(l, "SimpleOutput", "RecQuality", q, v => v == q) | (args.Length > 3 && ObsSetup.SetIni(l, "SimpleOutput", "StreamEncoder", args[3], v => v == args[3])), out _, out _), CancellationToken.None).GetAwaiter().GetResult(); Console.WriteLine(m); return ok ? 0 : 1; }
        if (args.Length >= 2 && args[0] == "--probe") return Diagnostics.Probe(args[1], args.Contains("full"));
        if (args.Length >= 1 && args[0] == "--check-notes") return Diagnostics.CheckNotes(args);
        if (args.Length >= 2 && args[0] == "--local-sync-once") return Diagnostics.LocalSyncOnce(args);
        if (args.Length >= 4 && args[0] == "--swap-test") return PageCheck.SwapTest(args[1], args[2], args[3]);
        if (args.Length >= 2 && args[0] == "--check-pages") return PageCheck.Run(args.Skip(1).ToList());
        if (args.Length >= 2 && args[0] == "--check-live") return Diagnostics.CheckLive(args[1], args.Length > 2 && int.TryParse(args[2], out var from) ? from : 0);

        // Opened from Downloads: install, open the installed copy, and leave (Installer). A development
        // build (under bin) and a test run (MINDCOLLECTOR_DATA) never install themselves over the real one.
        var testData = Environment.GetEnvironmentVariable("MINDCOLLECTOR_DATA");
        var fromBuild = Environment.ProcessPath?.Contains(Path.DirectorySeparatorChar + "bin" + Path.DirectorySeparatorChar, StringComparison.OrdinalIgnoreCase) == true;
#if STORE
        // The Store installs and updates it (StoreStartup): nothing to copy anywhere.
        var startMinimized = StoreStartup.LaunchedAtSignIn();
        var firstRun = !fromBuild && testData == null && !AppSettings.Exists();
#else
        if (!fromBuild && testData == null && Installer.InstallIfNeeded(fromUpdate: args.Contains("--update"))) return 0;
        var startMinimized = args.Contains("--minimized");
        var firstRun = args.Contains("--first-run");
#endif

        // One app per Windows user; a test run with its own data folder is its own app.
        var name = @"Local\MindCollectorDesktop" + (testData == null ? "" : "-" + Convert.ToHexString(System.Security.Cryptography.SHA1.HashData(System.Text.Encoding.UTF8.GetBytes(testData)))[..12]);
        using var mutex = new Mutex(true, name, out var first);
        using var show = new EventWaitHandle(false, EventResetMode.AutoReset, name + "-show");
        if (!first)
        {
            // Already running (usually in the tray): bring its window up, as Spotify does, not a message.
            show.Set();
            return 0;
        }

        // Anything nothing caught (0.6.50): kept in crash.json, and sent to the website by Reporter
        // unless turned off in Settings. On the window's thread the app carries on, as WinForms'
        // own Continue did; elsewhere the app is going down, or (a task) it carries on.
        Application.ThreadException += (_, e) =>
        {
            Reporter.WriteCrash(e.Exception);
            MessageBox.Show($"MindCollector hit a problem it didn't expect and keeps running:\n\n{e.Exception.Message}", "MindCollector", MessageBoxButtons.OK, MessageBoxIcon.Warning);
        };
        AppDomain.CurrentDomain.UnhandledException += (_, e) => { if (e.ExceptionObject is Exception ex) Reporter.WriteCrash(ex); };
        TaskScheduler.UnobservedTaskException += (_, e) => { Reporter.WriteCrash(e.Exception.InnerException ?? e.Exception); e.SetObserved(); };

        ApplicationConfiguration.Initialize();
        var form = new MainForm(startMinimized: startMinimized, firstRun: firstRun);
        var watcher = new Thread(() =>
        {
            while (show.WaitOne())
            {
                try { form.BeginInvoke(form.ShowWindow); } catch { }
            }
        }) { IsBackground = true, Name = "show-window" };
        watcher.Start();
        Application.Run(form);
        return 0;
    }
}
