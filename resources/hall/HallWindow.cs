// The ExamSphere Exam Hall window: load an exam, run the hall, save the results. Each button runs one of the
// exams:hall-* commands with the PHP in this folder, so nobody has to type them.
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Linq;
using System.Net.NetworkInformation;
using System.Net.Sockets;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
using System.Windows.Forms;
using Microsoft.Win32;

class Outcome
{
    public int Code;
    public string Text;
    public bool Worked { get { return Code == 0; } }
}

/// <summary>What the computer holds, from exams:hall-status.</summary>
class HallState
{
    public string exam { get; set; }
    public string organisation { get; set; }
    public string timezone { get; set; }
    public int candidates { get; set; }
    public int writing { get; set; }
    public int finished { get; set; }
    public int waiting { get; set; }
    public List<string> sittings { get; set; }
    public bool unsaved { get; set; }
    public string saved_at { get; set; }
}

/// <summary>ExamSphere in this folder: its settings, its commands and its server.</summary>
class Hall
{
    public readonly Folders Folders;
    public HallState State = new HallState();
    string key;

    public Hall(Folders folders) { Folders = folders; }

    string RunningFile { get { return Path.Combine(Folders.Storage, @"app\private\hall-server\running.json"); } }
    string StopFile { get { return Path.Combine(Folders.Storage, @"app\private\hall-server\stop"); } }

    /// <summary>Makes what a new or updated computer is missing. Safe to run every time the window opens.</summary>
    public Outcome Prepare()
    {
        foreach (var folder in new[] { @"app\private\hall-server", @"app\public", @"framework\cache\data", @"framework\sessions", @"framework\views", "logs" })
        {
            Directory.CreateDirectory(Path.Combine(Folders.Storage, folder));
        }

        var keyFile = Path.Combine(Folders.Data, "app.key");
        if (!File.Exists(keyFile))
        {
            var bytes = new byte[32];
            using (var random = RandomNumberGenerator.Create()) { random.GetBytes(bytes); }
            File.WriteAllText(keyFile, "base64:" + Convert.ToBase64String(bytes));
        }
        key = File.ReadAllText(keyFile).Trim();

        if (!File.Exists(Folders.Database)) { File.WriteAllBytes(Folders.Database, new byte[0]); }

        // Written afresh each time, as it names this folder
        var php = Path.GetDirectoryName(Folders.Php);
        var ini = new StringBuilder();
        ini.AppendLine("; Written by ExamSphere Exam Hall each time it opens");
        ini.AppendLine("extension_dir=\"" + Path.Combine(php, "ext") + "\"");
        foreach (var file in Directory.GetFiles(Path.Combine(php, "ext"), "php_*.dll")) { ini.AppendLine("extension=" + Path.GetFileNameWithoutExtension(file).Substring(4)); }
        ini.AppendLine("variables_order=\"EGPCS\"");
        ini.AppendLine("memory_limit=256M");
        ini.AppendLine("max_execution_time=60");
        ini.AppendLine("display_errors=Off");
        ini.AppendLine("log_errors=On");
        ini.AppendLine("error_log=\"" + Path.Combine(Folders.Storage, @"logs\php.log") + "\"");
        ini.AppendLine("opcache.enable=1");
        ini.AppendLine("opcache.memory_consumption=128");
        ini.AppendLine("opcache.max_accelerated_files=20000");
        ini.AppendLine("upload_max_filesize=64M");
        ini.AppendLine("post_max_size=64M");
        File.WriteAllText(Path.Combine(php, "php.ini"), ini.ToString());

        if (Port() == null)
        {
            ClearCaches();
            var migrated = Artisan("migrate --force");
            if (!migrated.Worked) { return migrated; }
        }
        return Refresh();
    }

    /// <summary>Left behind when the power goes while the hall runs; they would hold old settings.</summary>
    void ClearCaches()
    {
        var cache = Path.Combine(Folders.App, @"bootstrap\cache");
        foreach (var file in new[] { "config.php", "routes-v7.php", "events.php" }) { File.Delete(Path.Combine(cache, file)); }
        File.Delete(RunningFile);
        File.Delete(StopFile);
    }

    public Outcome Refresh()
    {
        var outcome = Artisan("exams:hall-status");
        var line = outcome.Text.Split('\n').LastOrDefault(l => l.StartsWith("{"));
        if (!outcome.Worked || line == null) { outcome.Code = outcome.Worked ? 1 : outcome.Code; return outcome; }
        State = new JavaScriptSerializer().Deserialize<HallState>(line);
        return outcome;
    }

    /// <summary>The port the hall answers on, or null when it is not running.</summary>
    public int? Port()
    {
        try
        {
            if (!File.Exists(RunningFile)) { return null; }
            var port = Convert.ToInt32(new JavaScriptSerializer().Deserialize<Dictionary<string, object>>(File.ReadAllText(RunningFile))["port"]);
            return Answers(port) ? port : (int?)null;
        }
        catch (IOException) { return null; }
        catch (ArgumentException) { return null; }
    }

    static bool Answers(int port)
    {
        try
        {
            using (var client = new TcpClient()) { return client.ConnectAsync("127.0.0.1", port).Wait(700) && client.Connected; }
        }
        catch (AggregateException) { return false; }
    }

    public Outcome Load(string file, string hallKey, bool discard)
    {
        return Artisan("exams:hall-load " + Quote(file) + (discard ? " --force" : ""), new Dictionary<string, string> { { "HALL_KEY", hallKey } });
    }

    public Outcome Save(string folder, bool whileWriting)
    {
        return Artisan("exams:hall-results --path=" + Quote(folder) + (whileWriting ? " --force" : ""));
    }

    public Outcome Start()
    {
        ClearCaches();
        var port = new[] { 8080, 8090, 8100 }.FirstOrDefault(p => !Answers(p));
        if (port == 0) { return new Outcome { Code = 1, Text = "Ports 8080, 8090 and 8100 are all used by other programs on this computer. Restart it and try again." }; }

        var workers = Math.Max(6, Math.Min(16, Environment.ProcessorCount * 2));
        // Through cmd, so the server writes to a file and keeps going even if this window is lost
        var start = Settings(new ProcessStartInfo("cmd.exe", "/s /c \"" + Quote(Folders.Php) + " artisan exams:hall-server --no-ansi --port=" + port + " --workers=" + workers
            + " --nginx=" + Quote(Folders.Nginx) + " > " + Quote(Folders.Log) + " 2>&1\""));
        using (var process = Process.Start(start))
        {
            for (var i = 0; i < 120; i++)
            {
                if (Port() != null) { return new Outcome(); }
                if (process.WaitForExit(1000)) { break; }
            }
        }
        var said = File.Exists(Folders.Log) ? ReadShared(Folders.Log).Trim() : "";
        ForceStop();
        return new Outcome { Code = 1, Text = said == "" ? "The hall did not start. Restart this computer and try again." : said };
    }

    public void Stop()
    {
        File.WriteAllText(StopFile, "");
        for (var i = 0; i < 40 && Folders.Running().Count > 0; i++) { Thread.Sleep(500); }
        ForceStop();
        ClearCaches();
    }

    void ForceStop()
    {
        foreach (var process in Folders.Running())
        {
            try { process.Kill(); process.WaitForExit(3000); } catch (Exception) { } // It has just ended by itself
        }
    }

    Outcome Artisan(string command, Dictionary<string, string> extra = null)
    {
        var start = Settings(new ProcessStartInfo(Folders.Php, "artisan " + command + " --no-interaction --no-ansi"));
        start.RedirectStandardOutput = start.RedirectStandardError = true;
        start.StandardOutputEncoding = start.StandardErrorEncoding = Encoding.UTF8;
        foreach (var pair in extra ?? new Dictionary<string, string>()) { start.EnvironmentVariables[pair.Key] = pair.Value; }

        using (var process = Process.Start(start))
        {
            var errors = process.StandardError.ReadToEndAsync();
            var text = process.StandardOutput.ReadToEnd();
            process.WaitForExit();
            return new Outcome { Code = process.ExitCode, Text = (text + "\n" + errors.Result).Replace("\r", "").Trim() };
        }
    }

    ProcessStartInfo Settings(ProcessStartInfo start)
    {
        start.WorkingDirectory = Folders.App;
        start.UseShellExecute = false;
        start.CreateNoWindow = true;
        var settings = new Dictionary<string, string>
        {
            { "APP_NAME", "ExamSphere" }, { "APP_ENV", "production" }, { "APP_DEBUG", "false" }, { "APP_KEY", key }, { "APP_URL", "http://127.0.0.1" },
            { "APP_TIMEZONE", string.IsNullOrEmpty(State.timezone) ? "Africa/Lagos" : State.timezone },
            { "FORCE_HTTPS", "false" }, { "TENANCY_ENABLED", "false" }, { "STAFF_REQUIRE_TWO_FACTOR", "false" },
            { "LARAVEL_STORAGE_PATH", Folders.Storage }, { "DB_CONNECTION", "sqlite" }, { "DB_URL", "" }, { "DB_DATABASE", Folders.Database },
            { "DB_SYNCHRONOUS", "full" }, // An answer is on the disk before the candidate sees "Saved", even if the power goes
            { "SESSION_DRIVER", "file" }, { "CACHE_STORE", "file" }, { "QUEUE_CONNECTION", "sync" }, { "MAIL_MAILER", "log" },
            { "DOCUMENTS_DISK", "local" }, { "LOG_CHANNEL", "single" }, { "LOG_LEVEL", "warning" }, { "PHPRC", Path.GetDirectoryName(Folders.Php) }, { "PHP_INI_SCAN_DIR", "" },
        };
        foreach (var pair in settings) { start.EnvironmentVariables[pair.Key] = pair.Value; }
        return start;
    }

    static string Quote(string value)
    {
        // A backslash before the closing quote would escape it: E:\ on a flash drive
        return "\"" + (value.EndsWith("\\") ? value + "\\" : value) + "\"";
    }

    static string ReadShared(string file)
    {
        using (var reader = new StreamReader(new FileStream(file, FileMode.Open, FileAccess.Read, FileShare.ReadWrite))) { return reader.ReadToEnd(); }
    }

    /// <summary>This computer's addresses, the one on the hall's network first; networks made by other programs are left out.</summary>
    public static List<string> Addresses()
    {
        return NetworkInterface.GetAllNetworkInterfaces()
            .Where(n => n.OperationalStatus == OperationalStatus.Up && n.NetworkInterfaceType != NetworkInterfaceType.Loopback && n.NetworkInterfaceType != NetworkInterfaceType.Tunnel)
            .Where(n => !new[] { "virtual", "hyper-v", "vmware", "vpn", "bluetooth", "tap-" }.Any(word => n.Description.ToLowerInvariant().Contains(word)))
            .OrderByDescending(n => n.GetIPProperties().GatewayAddresses.Count > 0)
            .ThenByDescending(n => n.NetworkInterfaceType == NetworkInterfaceType.Ethernet)
            .SelectMany(n => n.GetIPProperties().UnicastAddresses.Select(a => a.Address))
            .Where(a => a.AddressFamily == AddressFamily.InterNetwork).Select(a => a.ToString())
            .Where(a => !a.StartsWith("169.254.")).Distinct().ToList();
    }
}

class KeyWindow : Form
{
    readonly TextBox box = new TextBox { Font = new Font("Consolas", 15), CharacterCasing = CharacterCasing.Upper, AccessibleName = "Hall key" };

    public string Key { get { return box.Text.Trim(); } }

    public KeyWindow(string file)
    {
        SuspendLayout(); // Until everything is on it, so it is all made larger together on a screen set above 100%
        Text = "Type the hall key";
        AutoScaleDimensions = new SizeF(96, 96);
        AutoScaleMode = AutoScaleMode.Dpi;
        ClientSize = new Size(480, 220);
        BackColor = Color.White;
        FormBorderStyle = FormBorderStyle.FixedDialog;
        MaximizeBox = MinimizeBox = ShowInTaskbar = false;
        StartPosition = FormStartPosition.CenterParent;

        var text = Look.Label("The hall key is on the exam's page online, under At the exam hall. It opens " + Path.GetFileName(file) + ".", 10.5f, false, Look.Soft);
        text.SetBounds(26, 22, 428, 62);
        box.SetBounds(28, 90, 424, 34);
        var load = Look.Button("Load the exam", true);
        load.SetBounds(302, 154, 150, 42);
        load.DialogResult = DialogResult.OK;
        load.Enabled = false;
        var cancel = Look.Button("Cancel", false);
        cancel.SetBounds(190, 154, 102, 42);
        cancel.DialogResult = DialogResult.Cancel;
        box.TextChanged += delegate { load.Enabled = Key != ""; };
        Controls.AddRange(new Control[] { text, box, load, cancel });
        AcceptButton = load;
        CancelButton = cancel;
        ResumeLayout();
    }
}

class HallWindow : Form
{
    [DllImport("kernel32.dll")]
    static extern uint SetThreadExecutionState(uint flags);

    const int Wide = 780;

    readonly Hall hall;
    readonly Label status = Look.Label("Getting ready…", 20, true, Look.Ink);
    readonly Label detail = Look.Label("", 10.5f, false, Look.Soft);
    readonly Label address = Look.Label("", 25, true, Look.Brand);
    readonly Label others = Look.Label("", 9.5f, false, Look.Soft);
    readonly Label clock = Look.Label("", 9.5f, false, Color.FromArgb(165, 204, 185));
    readonly Label network = Look.Label("", 10, false, Look.Soft);
    readonly Label[] notes = new Label[3];
    readonly Panel open = new Panel { BackColor = Look.Tint, Visible = false };
    readonly Button load, run, save, allow, copy, view;
    readonly ProgressBar bar = new ProgressBar { Style = ProgressBarStyle.Marquee, MarqueeAnimationSpeed = 25 };
    readonly System.Windows.Forms.Timer tick = new System.Windows.Forms.Timer { Interval = 1000 };
    bool busy, ready, allowed = true;
    int? port;
    int seconds;

    public HallWindow(Hall hall)
    {
        this.hall = hall;
        SuspendLayout(); // Until everything is on it, so it is all made larger together on a screen set above 100%
        Text = Folders.Name;
        Icon = Icon.ExtractAssociatedIcon(Application.ExecutablePath);
        AutoScaleDimensions = new SizeF(96, 96);
        AutoScaleMode = AutoScaleMode.Dpi;
        ClientSize = new Size(Wide, 650);
        BackColor = Color.White;
        FormBorderStyle = FormBorderStyle.FixedSingle;
        MaximizeBox = false;
        StartPosition = FormStartPosition.CenterScreen;

        var header = Look.Header(Folders.Name, Wide);
        clock.TextAlign = ContentAlignment.MiddleRight;
        clock.SetBounds(400, 18, 352, 40);
        header.Controls.Add(clock);
        bar.SetBounds(0, 76, Wide, 5);
        status.SetBounds(28, 96, 724, 42);
        detail.SetBounds(30, 140, 722, 48);

        open.SetBounds(0, 194, Wide, 112);
        var type = Look.Label("Type this on each lab computer, in the browser:", 10.5f, false, Look.Ink);
        type.SetBounds(30, 10, 460, 24);
        address.SetBounds(27, 32, 500, 48);
        others.SetBounds(30, 82, 720, 22);
        copy = Look.Button("Copy", false);
        copy.SetBounds(530, 36, 84, 40);
        copy.Click += delegate { try { Clipboard.SetText(address.Text); copy.Text = "Copied"; } catch (ExternalException) { } };
        view = Look.Button("Open here", false);
        view.SetBounds(626, 36, 126, 40);
        view.Click += delegate { if (port != null) { Process.Start("http://127.0.0.1:" + port + "/login"); } };
        open.Controls.AddRange(new Control[] { type, address, others, copy, view });

        load = Look.Button("Load an exam…", true);
        run = Look.Button("Start", true);
        save = Look.Button("Save the results…", true);
        AddStep(0, "Load the exam", load);
        AddStep(1, "Run the hall", run);
        AddStep(2, "Save the results", save);

        allow = Look.Button("Let them connect", false);
        allow.SetBounds(582, 596, 170, 38);
        network.SetBounds(30, 598, 540, 38);
        Controls.AddRange(new Control[] { header, bar, status, detail, open, allow, network });

        load.Click += delegate { LoadExam(); };
        run.Click += delegate { if (port == null) { StartHall(); } else { StopHall(); } };
        save.Click += delegate { SaveResults(); };
        allow.Click += delegate { AllowNetwork(); };
        tick.Tick += delegate { Tick(); };
        FormClosing += OnClosing;
        Load += delegate { FitScreen(); };
        Shown += delegate { Prepare(); };
        Draw();
        ResumeLayout();
    }

    /// <summary>A small screen with large text: scroll rather than hide the last button.</summary>
    void FitScreen()
    {
        var screen = Screen.FromControl(this).WorkingArea;
        if (Height <= screen.Height) { return; }
        AutoScroll = true;
        AutoScrollMinSize = new Size(0, ClientSize.Height);
        Bounds = new Rectangle(Left, screen.Top, Width + SystemInformation.VerticalScrollBarWidth, screen.Height);
    }

    void AddStep(int index, string name, Button button)
    {
        var top = 318 + index * 90;
        Controls.Add(new Panel { BackColor = Look.Line, Bounds = new Rectangle(28, top, 724, 1) });
        var number = Look.Label((index + 1).ToString(), 12, true, Look.Brand);
        number.BackColor = Look.Tint;
        number.TextAlign = ContentAlignment.MiddleCenter;
        number.SetBounds(30, top + 24, 38, 38);
        var title = Look.Label(name, 12, true, Look.Ink);
        title.SetBounds(84, top + 12, 460, 26);
        notes[index] = Look.Label("", 10, false, Look.Soft);
        notes[index].SetBounds(85, top + 38, 470, 44);
        button.SetBounds(582, top + 23, 170, 42);
        Controls.AddRange(new Control[] { number, title, notes[index], button });
    }

    /// <summary>Everything on the window follows from what the computer holds and whether the hall runs.</summary>
    void Draw()
    {
        var s = hall.State;
        var loaded = !string.IsNullOrEmpty(s.exam);
        clock.Text = "This computer's clock\r\n" + DateTime.Now.ToString("ddd d MMM yyyy, h:mm tt");
        bar.Visible = busy;
        open.Visible = port != null;

        if (ready && !busy)
        {
            status.ForeColor = port != null ? Look.Good : Look.Ink;
            status.Text = port != null ? "The hall is open" : loaded ? "Ready to start" : "No exam here yet";
            detail.Text = port != null ? "Staff sign in at this address followed by /login, with their usual email and password. Candidates use /exam/login. Keep this computer on."
                : loaded ? "Check that the clock above is right: sittings open and close by it. Then press Start."
                : "Send the exam to the hall from its page online, copy the file to a flash drive and load it here.";
        }

        if (port != null)
        {
            var all = Hall.Addresses();
            address.Text = all.Count == 0 ? "No network found" : "http://" + all[0] + ":" + port;
            others.Text = all.Count == 0 ? "Join this computer to the hall's network. The address shows here by itself."
                : all.Count > 1 ? "If that does not open, try " + string.Join(" or ", all.Skip(1).Select(a => "http://" + a + ":" + port)) : "";
            copy.Enabled = all.Count > 0;
        }

        notes[0].Text = loaded ? s.exam + "\r\n" + s.organisation + ", " + Count(s.candidates, "candidate") : "Choose the file from your flash drive. You need the hall key too.";
        notes[1].Text = !loaded ? "Load an exam first."
            : port != null ? s.writing + " writing, " + s.finished + " finished, " + s.waiting + " not started"
            : s.sittings == null || s.sittings.Count == 0 ? "" : string.Join("\r\n", s.sittings.Take(2)) + (s.sittings.Count > 2 ? " and " + (s.sittings.Count - 2) + " more" : "");
        notes[2].Text = s.unsaved ? Count(s.writing + s.finished, "candidate") + (s.writing + s.finished == 1 ? " has" : " have") + " answers here that are not saved yet."
            : s.saved_at != null ? "Saved on " + s.saved_at + ". Add the file on the exam's page online." : "When every sitting is over, save them to your flash drive.";
        notes[2].ForeColor = s.unsaved ? Color.FromArgb(143, 74, 4) : Look.Soft;

        run.Text = port != null ? "Stop" : "Start";
        load.Enabled = ready && !busy && port == null;
        run.Enabled = ready && !busy && (loaded || port != null);
        save.Enabled = ready && !busy && loaded && (s.unsaved || s.saved_at != null);
        network.Visible = allow.Visible = ready && !allowed;
        network.Text = "Windows Firewall is keeping the lab computers out.";
        allow.Enabled = !busy;
    }

    static string Count(int number, string what) { return number.ToString("N0") + " " + what + (number == 1 ? "" : "s"); }

    async Task<T> Busy<T>(string title, string text, Func<T> work)
    {
        busy = true;
        status.ForeColor = Look.Ink;
        status.Text = title;
        detail.Text = text;
        Draw();
        try { return await Task.Run(work); }
        finally { busy = false; }
    }

    async void Prepare()
    {
        try
        {
            var outcome = await Busy("Getting ready…", "The first time takes about a minute.", () => { var o = hall.Prepare(); port = hall.Port(); allowed = Firewall.Allows(hall.Folders.Nginx); return o; });
            ready = outcome.Worked;
            if (!ready) { status.Text = "ExamSphere could not open"; detail.Text = "Run ExamSphere Exam Hall Setup again on this computer. Any answers here are kept."; Tell(outcome.Text, true); }
        }
        catch (Exception e)
        {
            status.Text = "ExamSphere could not open";
            detail.Text = "Run ExamSphere Exam Hall Setup again on this computer. Any answers here are kept.";
            Tell(e.Message, true);
        }
        if (ready) { KeepAwake(); Draw(); tick.Start(); }
        else { bar.Visible = false; }
    }

    async void Tick()
    {
        clock.Text = "This computer's clock\r\n" + DateTime.Now.ToString("ddd d MMM yyyy, h:mm tt");
        if (busy || ++seconds % 10 != 0 || port == null) { return; }
        await Task.Run(() => hall.Refresh());
        if (busy) { return; }
        if (await Task.Run(() => hall.Port()) == null && !busy)
        {
            port = null;
            KeepAwake();
            Draw();
            Tell("The hall has stopped by itself. Press Start to open it again. Answers already given are safe, and candidates carry on where they were.", true);
            return;
        }
        if (!busy) { Draw(); }
    }

    async void LoadExam()
    {
        var discard = false;
        if (hall.State.unsaved)
        {
            if (!Ask("This computer still holds answers that are not saved:\n\n" + hall.State.exam + "\n\nLoading another exam deletes them for good. Delete them?")) { return; }
            discard = true;
        }

        string file;
        using (var choose = new OpenFileDialog { Title = "Choose the exam from your flash drive", Filter = "ExamSphere hall package (*.examhall)|*.examhall", InitialDirectory = FlashDrive() })
        {
            if (choose.ShowDialog(this) != DialogResult.OK) { return; }
            file = choose.FileName;
        }

        using (var ask = new KeyWindow(file))
        {
            if (ask.ShowDialog(this) != DialogResult.OK) { return; }
            var outcome = await Busy("Loading the exam…", "Keep the flash drive in.", () => { var o = hall.Load(file, ask.Key, discard); hall.Refresh(); return o; });
            Draw();
            if (outcome.Worked) { Tell("The exam is loaded. You can take the flash drive out.\n\nBefore the day, press Start and open the address on one lab computer to test it.", false); }
            else { Tell(outcome.Text, true); }
        }
    }

    async void StartHall()
    {
        if (!allowed) { await AskForNetwork(); }
        var outcome = await Busy("Opening the hall…", "This takes up to a minute.", () => { var o = hall.Start(); hall.Refresh(); port = hall.Port(); return o; });
        KeepAwake();
        copy.Text = "Copy";
        Draw();
        if (!outcome.Worked) { Tell(outcome.Text, true); }
    }

    async void StopHall()
    {
        await Task.Run(() => hall.Refresh());
        var writing = hall.State.writing;
        if (writing > 0 && !Ask(Count(writing, "candidate") + (writing == 1 ? " is" : " are") + " still writing. If you stop now, they cannot go on until you press Start again, and their time keeps running unless an invigilator pauses the sitting first.\n\nStop anyway?")) { return; }
        await CloseHall();
        if (hall.State.unsaved) { Tell("The hall has stopped. Now press Save the results, with your flash drive in.", false); }
    }

    async Task CloseHall()
    {
        await Busy("Closing the hall…", "", () => { hall.Stop(); hall.Refresh(); port = null; return true; });
        KeepAwake();
        Draw();
    }

    async void SaveResults()
    {
        await Task.Run(() => hall.Refresh());
        string folder;
        using (var choose = new FolderBrowserDialog { Description = "Choose your flash drive, or a folder on it. The results are saved there as one file.", SelectedPath = FlashDrive() })
        {
            if (choose.ShowDialog(this) != DialogResult.OK) { return; }
            folder = choose.SelectedPath;
        }

        var outcome = await Busy("Saving the results…", "Keep the flash drive in.", () => { var o = hall.Save(folder, false); hall.Refresh(); return o; });
        if (!outcome.Worked && hall.State.writing > 0)
        {
            Draw();
            if (!Ask(Count(hall.State.writing, "candidate") + (hall.State.writing == 1 ? " is" : " are") + " still writing, and their sitting has not ended. Results saved now leave their exams unfinished, and can be added online only once.\n\nSave anyway?")) { return; }
            outcome = await Busy("Saving the results…", "Keep the flash drive in.", () => { var o = hall.Save(folder, true); hall.Refresh(); return o; });
        }
        Draw();
        if (outcome.Worked) { Tell("The results are saved in " + folder + ".\n\nOnline, open the exam's page and add the file under At the exam hall. Keep the exam on this computer until you have seen the results there.", false); }
        else { Tell(outcome.Text, true); }
    }

    async void AllowNetwork() { await AskForNetwork(); Draw(); }

    async Task AskForNetwork()
    {
        allowed = await Busy("Letting the lab computers connect…", "Windows is asking for permission. Press Yes.", () => Firewall.Allow(hall.Folders.Nginx));
    }

    /// <summary>The computer does not go to sleep while the hall is open.</summary>
    void KeepAwake() { SetThreadExecutionState(port != null ? 0x80000001 : 0x80000000); }

    static string FlashDrive()
    {
        var drive = DriveInfo.GetDrives().FirstOrDefault(d => d.DriveType == DriveType.Removable && d.IsReady);
        return drive == null ? "" : drive.RootDirectory.FullName;
    }

    void OnClosing(object sender, FormClosingEventArgs e)
    {
        if (busy) { e.Cancel = true; return; }
        if (port == null || e.CloseReason != CloseReason.UserClosing) { return; }
        e.Cancel = true;
        Tell("The hall is open, so this window stays. You can make it small. To close it, press Stop first.", false);
    }

    void Tell(string text, bool problem)
    {
        MessageBox.Show(this, text, Text, MessageBoxButtons.OK, problem ? MessageBoxIcon.Warning : MessageBoxIcon.Information);
    }

    bool Ask(string text)
    {
        return MessageBox.Show(this, text, Text, MessageBoxButtons.YesNo, MessageBoxIcon.Warning, MessageBoxDefaultButton.Button2) == DialogResult.Yes;
    }
}

static class Program
{
    [STAThread]
    static int Main(string[] args)
    {
        Application.EnableVisualStyles();
        Application.SetCompatibleTextRenderingDefault(false);
        var folders = new Folders(AppDomain.CurrentDomain.BaseDirectory);

        if (args.Contains("/remove")) { return Remove(folders); }

        bool first;
        using (var one = new Mutex(true, @"Local\ExamSphere Exam Hall", out first))
        {
            if (!first)
            {
                MessageBox.Show("ExamSphere Exam Hall is already open. Look for it on the taskbar.", Folders.Name, MessageBoxButtons.OK, MessageBoxIcon.Information);
                return 0;
            }
            Application.Run(new HallWindow(new Hall(folders)));
        }
        return 0;
    }

    /// <summary>From "Installed apps" in Windows: takes everything off, exam papers included.</summary>
    static int Remove(Folders folders)
    {
        Func<string, MessageBoxButtons, DialogResult> say = (text, buttons) => MessageBox.Show(text, "Remove " + Folders.Name, buttons, MessageBoxIcon.Warning, MessageBoxDefaultButton.Button2);

        if (folders.Running().Count > 0 || folders.WindowIsOpen())
        {
            say("ExamSphere Exam Hall is open. Press Stop, close it, then try again.", MessageBoxButtons.OK);
            return 1;
        }

        var unsaved = false;
        try { var hall = new Hall(folders); hall.Prepare(); unsaved = hall.State.unsaved; } catch (Exception) { } // A broken install can still be removed
        if (say(unsaved ? "This computer still holds answers that are not saved. Removing ExamSphere Exam Hall deletes them for good.\n\nRemove it and delete the answers?"
            : "Remove ExamSphere Exam Hall and the exam on this computer?", MessageBoxButtons.YesNo) != DialogResult.Yes) { return 1; }

        if (Firewall.Allows(folders.Nginx)) { Firewall.Remove(folders.Nginx); }
        File.Delete(Folders.Shortcut(Environment.SpecialFolder.DesktopDirectory));
        File.Delete(Folders.Shortcut(Environment.SpecialFolder.Programs));
        foreach (var file in folders.Uninstallers) { File.Delete(file); }
        Registry.CurrentUser.DeleteSubKeyTree(Folders.UninstallKey, false);
        foreach (var name in Folders.Replaced.Concat(new[] { "data" }))
        {
            var folder = Path.Combine(folders.Root, name);
            if (Directory.Exists(folder)) { Directory.Delete(folder, true); }
        }
        File.Delete(Path.Combine(folders.Root, "version.txt"));

        MessageBox.Show("ExamSphere Exam Hall is removed.", Folders.Name, MessageBoxButtons.OK, MessageBoxIcon.Information);

        // This program cannot delete itself while it runs. The folder goes only if nothing else is in it.
        Process.Start(new ProcessStartInfo("cmd.exe", "/s /c \"ping -n 4 127.0.0.1 >nul & del \"" + folders.Window + "\" & rd \"" + folders.Root + "\"\"") { UseShellExecute = false, CreateNoWindow = true, WorkingDirectory = Path.GetTempPath() });
        return 0;
    }
}
