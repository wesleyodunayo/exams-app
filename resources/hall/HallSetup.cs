// "ExamSphere Exam Hall Setup": puts ExamSphere on the exam-hall computer, or updates it, keeping any exam and answers there.
//   /silent          no window (for people who set up many computers); the exit code says whether it worked
//   /dir="C:\..."    another folder
using System;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.IO.Compression;
using System.Reflection;
using System.Threading.Tasks;
using System.Windows.Forms;
using Microsoft.Win32;

class Installer
{
    public readonly Folders Folders;

    public Installer(string root) { Folders = new Folders(root); }

    public bool IsUpdate { get { return Directory.Exists(Folders.App); } }

    /// <summary>Why it cannot go ahead now, or null.</summary>
    public string Problem()
    {
        if (Folders.Running().Count > 0) { return "The exam hall is running on this computer. Open ExamSphere Exam Hall, press Stop, then come back here."; }
        if (Folders.WindowIsOpen()) { return "ExamSphere Exam Hall is open on this computer. Close it, then come back here."; }
        try
        {
            if (new DriveInfo(Path.GetPathRoot(Folders.Root)).AvailableFreeSpace < 1500L * 1024 * 1024) { return "This computer needs 1.5 GB of free space for ExamSphere Exam Hall. Free some space, then come back here."; }
        }
        catch (ArgumentException) { } // A network folder has no drive to ask
        return null;
    }

    /// <summary>Unpacks beside what is there and swaps at the end, so stopping half way leaves the old one working.</summary>
    public void Install(Action<int> progress)
    {
        var fresh = Path.Combine(Folders.Root, "new");
        var old = Path.Combine(Folders.Root, "old");
        Directory.CreateDirectory(Folders.Root);
        Delete(fresh);
        Delete(old);

        using (var stream = Assembly.GetExecutingAssembly().GetManifestResourceStream("files.zip"))
        using (var archive = new ZipArchive(stream, ZipArchiveMode.Read))
        {
            var done = 0;
            foreach (var entry in archive.Entries)
            {
                var path = Path.GetFullPath(Path.Combine(fresh, entry.FullName));
                if (!path.StartsWith(fresh + "\\", StringComparison.OrdinalIgnoreCase)) { throw new IOException("The setup program is damaged. Copy it here again."); }
                if (!entry.FullName.EndsWith("/"))
                {
                    Directory.CreateDirectory(Path.GetDirectoryName(path));
                    entry.ExtractToFile(path, true);
                }
                done++;
                progress(done * 100 / archive.Entries.Count);
            }
        }

        Directory.CreateDirectory(old);
        try
        {
            foreach (var name in Folders.Replaced)
            {
                if (Directory.Exists(Path.Combine(Folders.Root, name))) { Move(Path.Combine(Folders.Root, name), Path.Combine(old, name)); }
                Move(Path.Combine(fresh, name), Path.Combine(Folders.Root, name));
            }
        }
        catch (Exception)
        {
            foreach (var name in Folders.Replaced)
            {
                if (!Directory.Exists(Path.Combine(old, name))) { continue; }
                Delete(Path.Combine(Folders.Root, name));
                Directory.Move(Path.Combine(old, name), Path.Combine(Folders.Root, name));
            }
            throw;
        }

        foreach (var file in Directory.GetFiles(fresh)) { File.Copy(file, Path.Combine(Folders.Root, Path.GetFileName(file)), true); }
        Delete(fresh);
        Delete(old);

        AddShortcut(Folders.Shortcut(Environment.SpecialFolder.DesktopDirectory), "", "Run an exam in this hall");
        AddShortcut(Folders.Shortcut(Environment.SpecialFolder.Programs), "", "Run an exam in this hall");
        foreach (var file in Folders.Uninstallers) { AddShortcut(file, "/remove", "Take ExamSphere Exam Hall off this computer"); }
        Register();
    }

    /// <summary>An antivirus often holds new files for a moment, so a move is tried a few times.</summary>
    static void Move(string from, string to)
    {
        for (var attempt = 1; ; attempt++)
        {
            try { Directory.Move(from, to); return; }
            catch (IOException) { if (attempt == 20) { throw; } }
            catch (UnauthorizedAccessException) { if (attempt == 20) { throw; } }
            System.Threading.Thread.Sleep(500);
        }
    }

    static void Delete(string folder)
    {
        if (Directory.Exists(folder)) { Directory.Delete(folder, true); }
    }

    void AddShortcut(string file, string arguments, string description)
    {
        dynamic shell = Activator.CreateInstance(Type.GetTypeFromProgID("WScript.Shell"));
        dynamic link = shell.CreateShortcut(file);
        link.TargetPath = Folders.Window;
        link.Arguments = arguments;
        link.WorkingDirectory = Folders.Root;
        link.Description = description;
        link.Save();
    }

    void Register()
    {
        using (var key = Registry.CurrentUser.CreateSubKey(Folders.UninstallKey))
        {
            key.SetValue("DisplayName", Folders.Name);
            key.SetValue("DisplayVersion", Folders.Version);
            key.SetValue("DisplayIcon", Folders.Window);
            key.SetValue("InstallLocation", Folders.Root);
            key.SetValue("UninstallString", "\"" + Folders.Window + "\" /remove");
            key.SetValue("NoModify", 1, RegistryValueKind.DWord);
            key.SetValue("NoRepair", 1, RegistryValueKind.DWord);
        }
    }
}

class SetupWindow : Form
{
    readonly Installer installer;
    readonly Label title = Look.Label("", 17, true, Look.Ink);
    readonly Label text = Look.Label("", 10.5f, false, Look.Soft);
    readonly CheckBox firewall = new CheckBox { Checked = true, Font = Look.Text(10.5f), ForeColor = Look.Ink, Text = "Let the lab computers connect to this one. Windows will ask for permission." };
    readonly ProgressBar bar = new ProgressBar { Visible = false };
    readonly Button go;
    bool working, done;

    public SetupWindow(Installer installer)
    {
        this.installer = installer;
        SuspendLayout(); // Until everything is on it, so it is all made larger together on a screen set above 100%
        Text = "ExamSphere Exam Hall Setup";
        Icon = Icon.ExtractAssociatedIcon(Application.ExecutablePath);
        AutoScaleDimensions = new SizeF(96, 96);
        AutoScaleMode = AutoScaleMode.Dpi;
        ClientSize = new Size(620, 400);
        BackColor = Color.White;
        FormBorderStyle = FormBorderStyle.FixedSingle;
        MaximizeBox = false;
        StartPosition = FormStartPosition.CenterScreen;

        Controls.Add(Look.Header("ExamSphere Exam Hall", 620));
        title.SetBounds(32, 104, 556, 38);
        text.SetBounds(32, 148, 556, 96);
        firewall.SetBounds(34, 252, 556, 30);
        bar.SetBounds(34, 262, 552, 12);
        go = Look.Button(installer.IsUpdate ? "Update" : "Install", true);
        go.SetBounds(428, 330, 160, 44);
        go.Click += delegate { if (done) { Open(); } else { Start(); } };
        Controls.AddRange(new Control[] { title, text, firewall, bar, go });
        AcceptButton = go;

        title.Text = installer.IsUpdate ? "Update ExamSphere on this computer" : "Run your exam hall from this computer";
        text.Text = installer.IsUpdate
            ? "ExamSphere Exam Hall is already here. This replaces it with version " + ShortVersion() + ". Any exam on this computer, and its answers, are kept."
            : "This puts ExamSphere on the one computer that will serve the exam to the others in the hall. It needs no internet, now or during the exam.\r\n\r\nFolder: " + installer.Folders.Root;
        FormClosing += delegate(object sender, FormClosingEventArgs e) { e.Cancel = working; };
        ResumeLayout();
    }

    static string ShortVersion()
    {
        using (var archive = new ZipArchive(Assembly.GetExecutingAssembly().GetManifestResourceStream("files.zip"), ZipArchiveMode.Read))
        using (var reader = new StreamReader(archive.GetEntry("version.txt").Open())) { return reader.ReadToEnd().Trim(); }
    }

    async void Start()
    {
        var problem = installer.Problem();
        if (problem != null) { MessageBox.Show(this, problem, Text, MessageBoxButtons.OK, MessageBoxIcon.Information); return; }

        working = true;
        go.Enabled = firewall.Visible = false;
        bar.Visible = true;
        title.Text = "Copying the files…";
        text.Text = "This takes a minute or two.";

        Exception failed = null;
        try { await Task.Run(() => installer.Install(percent => BeginInvoke((Action)(() => bar.Value = percent)))); }
        catch (Exception e) { failed = e; }

        if (failed != null)
        {
            working = bar.Visible = false;
            firewall.Visible = go.Enabled = true;
            title.Text = "It was not installed";
            text.Text = failed.Message + "\r\n\r\nPress the button to try again.";
            return;
        }

        var allowed = true;
        if (firewall.Checked && !await Task.Run(() => Firewall.Allows(installer.Folders.Nginx)))
        {
            title.Text = "One more step";
            text.Text = "Windows is asking for permission to let the lab computers connect. Press Yes.";
            allowed = await Task.Run(() => Firewall.Allow(installer.Folders.Nginx));
        }

        working = bar.Visible = false;
        done = true;
        title.Text = "ExamSphere Exam Hall is ready";
        text.Text = "Open it now, or later from the ExamSphere Exam Hall icon on the desktop."
            + (allowed && firewall.Checked ? "" : "\r\n\r\nThe lab computers cannot connect yet. ExamSphere Exam Hall asks again when you start the hall.");
        go.Text = "Open";
        go.Enabled = true;
        go.Focus();
    }

    void Open()
    {
        Process.Start(new ProcessStartInfo(installer.Folders.Window) { WorkingDirectory = installer.Folders.Root });
        Close();
    }
}

static class Program
{
    [STAThread]
    static int Main(string[] args)
    {
        var root = Folders.Usual();
        var silent = false;
        using (var key = Registry.CurrentUser.OpenSubKey(Folders.UninstallKey))
        {
            var where = key == null ? null : key.GetValue("InstallLocation") as string;
            if (where != null && Directory.Exists(where)) { root = where; }
        }
        foreach (var arg in args)
        {
            if (arg.Equals("/silent", StringComparison.OrdinalIgnoreCase)) { silent = true; }
            if (arg.StartsWith("/dir=", StringComparison.OrdinalIgnoreCase)) { root = Path.GetFullPath(arg.Substring(5).Trim('"')); }
        }

        var installer = new Installer(root);
        if (silent)
        {
            try
            {
                if (installer.Problem() != null) { return 2; }
                installer.Install(delegate { });
                return 0;
            }
            catch (Exception) { return 1; }
        }

        Application.EnableVisualStyles();
        Application.SetCompatibleTextRenderingDefault(false);
        Application.Run(new SetupWindow(installer));
        return 0;
    }
}
