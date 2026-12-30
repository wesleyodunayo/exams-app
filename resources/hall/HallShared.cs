// Shared by the setup program and the ExamSphere Exam Hall window.
// Built with the C# 5 compiler that comes with Windows, by: php artisan exams:hall-setup
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Reflection;
using System.Windows.Forms;

[assembly: AssemblyTitle("ExamSphere Exam Hall")]
[assembly: AssemblyProduct("ExamSphere Exam Hall")]

static class Look
{
    public static readonly Color Night = Color.FromArgb(4, 40, 26);
    public static readonly Color Brand = Color.FromArgb(11, 90, 62);
    public static readonly Color Amber = Color.FromArgb(233, 168, 23);
    public static readonly Color Ink = Color.FromArgb(19, 30, 26);
    public static readonly Color Soft = Color.FromArgb(76, 94, 86);
    public static readonly Color Line = Color.FromArgb(220, 228, 224);
    public static readonly Color Tint = Color.FromArgb(234, 246, 240);
    public static readonly Color Good = Color.FromArgb(8, 112, 60);
    public static readonly Color Bad = Color.FromArgb(179, 32, 31);

    public static Font Text(float size, bool bold = false)
    {
        return new Font(bold ? "Segoe UI Semibold" : "Segoe UI", size);
    }

    public static Image Mark()
    {
        return Image.FromStream(Assembly.GetExecutingAssembly().GetManifestResourceStream("mark.png"));
    }

    public static Label Label(string text, float size, bool bold, Color color)
    {
        return new Label { Text = text, Font = Text(size, bold), ForeColor = color, AutoSize = false, UseMnemonic = false };
    }

    public static Button Button(string text, bool main)
    {
        var button = new Button { Text = text, Font = Text(10.5f, true), FlatStyle = FlatStyle.Flat, Height = 42, Cursor = Cursors.Hand, UseVisualStyleBackColor = false };
        Paint(button, main);
        button.EnabledChanged += delegate { Paint(button, main); };
        return button;
    }

    static void Paint(Button button, bool main)
    {
        button.BackColor = !button.Enabled ? Color.FromArgb(233, 239, 236) : main ? Brand : Color.White;
        button.ForeColor = main && button.Enabled ? Color.White : Ink;
        button.FlatAppearance.BorderColor = !button.Enabled ? Line : main ? Brand : Color.FromArgb(172, 192, 182);
        button.FlatAppearance.MouseOverBackColor = main ? Color.FromArgb(7, 58, 39) : Tint;
    }

    public static Panel Header(string title, int width)
    {
        var header = new Panel { BackColor = Night, Location = Point.Empty, Size = new Size(width, 76), Anchor = AnchorStyles.Top | AnchorStyles.Left | AnchorStyles.Right };
        header.Controls.Add(new PictureBox { Image = Mark(), SizeMode = PictureBoxSizeMode.Zoom, Location = new Point(28, 18), Size = new Size(40, 40) });
        var name = Label(title, 16, true, Color.White);
        name.SetBounds(80, 21, 360, 36);
        header.Controls.Add(name);
        return header;
    }
}

/// <summary>Where everything sits in the folder ExamSphere Exam Hall is installed in.</summary>
class Folders
{
    public const string Name = "ExamSphere Exam Hall";
    public const string UninstallKey = @"Software\Microsoft\Windows\CurrentVersion\Uninstall\ExamSphere Exam Hall";

    /// <summary>Replaced on every update. The exam and its answers are in "data", which never is.</summary>
    public static readonly string[] Replaced = { "app", "php", "nginx" };

    public readonly string Root;

    public Folders(string root) { Root = root.TrimEnd('\\'); }

    public string App { get { return Path.Combine(Root, "app"); } }
    public string Php { get { return Path.Combine(Root, @"php\php.exe"); } }
    public string Nginx { get { return Path.Combine(Root, @"nginx\nginx.exe"); } }
    public string Data { get { return Path.Combine(Root, "data"); } }
    public string Storage { get { return Path.Combine(Root, @"data\storage"); } }
    public string Database { get { return Path.Combine(Root, @"data\hall.sqlite"); } }
    public string Log { get { return Path.Combine(Root, @"data\hall.log"); } }
    public string Window { get { return Path.Combine(Root, "ExamSphere Exam Hall.exe"); } }
    public string Version { get { return File.Exists(Path.Combine(Root, "version.txt")) ? File.ReadAllText(Path.Combine(Root, "version.txt")).Trim() : ""; } }

    /// <summary>nginx on Windows cannot open a path with letters outside plain English, such as an accented user name.</summary>
    public static string Usual()
    {
        var own = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Programs", Name);
        foreach (var letter in own)
        {
            if (letter > 126) { return Path.Combine(Path.GetPathRoot(own), Name); }
        }
        return own;
    }

    public static string Shortcut(Environment.SpecialFolder folder)
    {
        return Path.Combine(Environment.GetFolderPath(folder), Name + ".lnk");
    }

    /// <summary>The "Uninstall" icons: one beside the program, one in the Start menu.</summary>
    public string[] Uninstallers
    {
        get
        {
            var name = "Uninstall " + Name + ".lnk";
            return new[] { Path.Combine(Root, name), Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Programs), name) };
        }
    }

    /// <summary>The PHP and nginx programs running from this folder, and nobody else's.</summary>
    public List<Process> Running()
    {
        var found = new List<Process>();
        foreach (var name in new[] { "php", "php-cgi", "nginx" })
        {
            foreach (var process in Process.GetProcessesByName(name))
            {
                try
                {
                    if (process.MainModule.FileName.StartsWith(Root + "\\", StringComparison.OrdinalIgnoreCase)) { found.Add(process); }
                }
                catch (Exception) { } // Another user's program, or one that has just ended
            }
        }
        return found;
    }

    public bool WindowIsOpen()
    {
        foreach (var process in Process.GetProcessesByName(Name))
        {
            try
            {
                if (process.Id != Process.GetCurrentProcess().Id && process.MainModule.FileName.Equals(Window, StringComparison.OrdinalIgnoreCase)) { return true; }
            }
            catch (Exception) { }
        }
        return false;
    }
}

/// <summary>Lets the lab computers through Windows Firewall to this folder's nginx, from local networks only.</summary>
static class Firewall
{
    const string Rule = "ExamSphere Exam Hall";

    public static bool Allows(string nginx)
    {
        var start = new ProcessStartInfo("netsh.exe", "advfirewall firewall show rule name=\"" + Rule + "\" verbose") { UseShellExecute = false, CreateNoWindow = true, RedirectStandardOutput = true };
        using (var process = Process.Start(start))
        {
            var text = process.StandardOutput.ReadToEnd();
            process.WaitForExit();
            return process.ExitCode == 0 && text.IndexOf(nginx, StringComparison.OrdinalIgnoreCase) >= 0;
        }
    }

    /// <summary>Asks Windows for permission. False if the person says no.</summary>
    public static bool Allow(string nginx)
    {
        // Rules Windows made earlier for this program go first: a "block" one would win over ours
        return AsAdministrator("netsh advfirewall firewall delete rule name=all program=\"" + nginx + "\" >nul & netsh advfirewall firewall add rule name=\"" + Rule
            + "\" dir=in action=allow protocol=TCP program=\"" + nginx + "\" profile=any remoteip=localsubnet,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16");
    }

    public static bool Remove(string nginx)
    {
        return AsAdministrator("netsh advfirewall firewall delete rule name=all program=\"" + nginx + "\"");
    }

    static bool AsAdministrator(string command)
    {
        try
        {
            using (var process = Process.Start(new ProcessStartInfo("cmd.exe", "/s /c \"" + command + "\"") { UseShellExecute = true, Verb = "runas", WindowStyle = ProcessWindowStyle.Hidden }))
            {
                process.WaitForExit();
                return process.ExitCode == 0;
            }
        }
        catch (System.ComponentModel.Win32Exception) { return false; }
    }
}
