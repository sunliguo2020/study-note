using System;
using System.Collections;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Net;
using System.Net.Sockets;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security.Principal;
using System.Text;
using System.Text.RegularExpressions;
using System.Windows.Forms;

internal static class Program
{
    private const string RuleGroup = "StudyNote Threat Intel";
    private const string RulePrefix = "StudyNote-ThreatIntel-IPv4-";
    private const string BeginMarker = "# BEGIN StudyNote Threat Intel";
    private const string EndMarker = "# END StudyNote Threat Intel";
    private const int AddressesPerRule = 100;
    private static readonly Regex DomainPattern = new Regex(
        @"^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\.(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?))*$",
        RegexOptions.Compiled);

    [STAThread]
    private static int Main(string[] args)
    {
        bool quiet = args.Length == 1 && String.Equals(args[0], "--quiet", StringComparison.OrdinalIgnoreCase);
        if (args.Length > 0 && !quiet)
        {
            MessageBox.Show("Usage: StudyNoteThreatIntel.exe [--quiet]",
                "StudyNote Threat Intel", MessageBoxButtons.OK, MessageBoxIcon.Information);
            return 2;
        }

        try
        {
            Logger.Initialize();
            if (!IsAdministrator())
            {
                throw new InvalidOperationException("Administrator privileges are required.");
            }

            List<string> addresses = LoadValues("ThreatIntelFirewallTool.firewall-ips.txt");
            List<string> domains = LoadValues("ThreatIntelFirewallTool.hosts-domains.txt");
            List<string> domainsToRemove = LoadValues("ThreatIntelFirewallTool.hosts-remove.txt");
            ValidateIndicators(addresses, domains, domainsToRemove);

            List<string> domainsToApply = domains
                .Where(domain => !domainsToRemove.Contains(domain, StringComparer.OrdinalIgnoreCase))
                .ToList();

            string hostsPath = Path.Combine(
                Environment.GetFolderPath(Environment.SpecialFolder.Windows),
                "System32", "drivers", "etc", "hosts");
            PreparedHosts preparedHosts = PrepareHostsUpdate(hostsPath, domains, domainsToRemove);

            Logger.Write("Starting configuration: {0} unique IPs, {1} domains, {2} domains excluded from the managed block.",
                addresses.Count, domainsToApply.Count, domainsToRemove.Count);
            if (domainsToApply.Contains("github.com", StringComparer.OrdinalIgnoreCase))
            {
                Logger.Write("WARNING: github.com is in the hosts list and will be redirected to 127.0.0.1.");
            }
            if (!quiet)
            {
                string domainWarning = domainsToApply.Contains("github.com", StringComparer.OrdinalIgnoreCase)
                    ? " The list includes github.com, which will be redirected to 127.0.0.1."
                    : String.Empty;
                DialogResult result = MessageBox.Show(
                    "This will enable Windows Firewall for all profiles, replace only this tool's firewall rules, " +
                    "and update the Windows hosts file to redirect " + domainsToApply.Count +
                    " domains to 127.0.0.1." + domainWarning +
                    " A timestamped hosts backup will be created. Continue?",
                    "Apply threat-intelligence indicators",
                    MessageBoxButtons.YesNo, MessageBoxIcon.Warning, MessageBoxDefaultButton.Button2);
                if (result != DialogResult.Yes)
                {
                    Logger.Write("Cancelled by user.");
                    return 0;
                }
            }

            try
            {
                ApplyFirewallRules(addresses);
                CommitHostsUpdate(preparedHosts);
            }
            finally
            {
                preparedHosts.CleanUpTemporaryFile();
            }

            Logger.Write("Configuration completed successfully.");
            if (!quiet)
            {
                MessageBox.Show("Configuration completed. Log: " + Logger.LogPath,
                    "StudyNote Threat Intel", MessageBoxButtons.OK, MessageBoxIcon.Information);
            }
            return 0;
        }
        catch (Exception exception)
        {
            bool logged = false;
            try
            {
                Logger.Write("ERROR: " + exception);
                logged = true;
            }
            catch
            {
            }

            if (!quiet || !logged)
            {
                MessageBox.Show(
                    "Configuration failed. " + (logged ? "See log: " + Logger.LogPath : exception.Message),
                    "StudyNote Threat Intel", MessageBoxButtons.OK, MessageBoxIcon.Error);
            }
            return 1;
        }
    }

    private static bool IsAdministrator()
    {
        WindowsIdentity identity = WindowsIdentity.GetCurrent();
        WindowsPrincipal principal = new WindowsPrincipal(identity);
        return principal.IsInRole(WindowsBuiltInRole.Administrator);
    }

    private static List<string> LoadValues(string resourceName)
    {
        Assembly assembly = Assembly.GetExecutingAssembly();
        using (Stream stream = assembly.GetManifestResourceStream(resourceName))
        {
            if (stream == null)
            {
                throw new InvalidOperationException("Embedded indicator resource is missing: " + resourceName);
            }

            using (StreamReader reader = new StreamReader(stream, Encoding.ASCII))
            {
                return reader.ReadToEnd()
                    .Split(new[] { '\r', '\n' }, StringSplitOptions.RemoveEmptyEntries)
                    .Select(value => value.Trim())
                    .Where(value => value.Length > 0)
                    .Distinct(StringComparer.OrdinalIgnoreCase)
                    .ToList();
            }
        }
    }

    private static void ValidateIndicators(
        IList<string> addresses, IList<string> domains, IList<string> domainsToRemove)
    {
        foreach (string value in addresses)
        {
            IPAddress address;
            if (!IPAddress.TryParse(value, out address) || address.AddressFamily != AddressFamily.InterNetwork)
            {
                throw new InvalidDataException("Invalid IPv4 indicator: " + value);
            }
        }

        foreach (string value in domains.Concat(domainsToRemove))
        {
            if (!DomainPattern.IsMatch(value))
            {
                throw new InvalidDataException("Invalid domain indicator: " + value);
            }
        }

        if (addresses.Count == 0 || domains.Count == 0)
        {
            throw new InvalidDataException("The embedded indicator lists must not be empty.");
        }
    }

    private static void ApplyFirewallRules(IList<string> addresses)
    {
        RunNetsh("advfirewall set allprofiles state on");

        Type policyType = Type.GetTypeFromProgID("HNetCfg.FwPolicy2");
        Type ruleType = Type.GetTypeFromProgID("HNetCfg.FWRule");
        if (policyType == null || ruleType == null)
        {
            throw new InvalidOperationException("Windows Firewall COM interfaces are unavailable.");
        }

        object policyObject = Activator.CreateInstance(policyType);
        dynamic policy = policyObject;
        dynamic rules = policy.Rules;

        List<string> oldRuleNames = new List<string>();
        foreach (object item in (IEnumerable)rules)
        {
            dynamic existingRule = item;
            if (String.Equals(Convert.ToString(existingRule.Grouping), RuleGroup, StringComparison.OrdinalIgnoreCase))
            {
                oldRuleNames.Add(Convert.ToString(existingRule.Name));
            }
        }

        foreach (string oldRuleName in oldRuleNames)
        {
            rules.Remove(oldRuleName);
        }
        Logger.Write("Removed {0} existing rules in the tool-owned group.", oldRuleNames.Count);

        int ruleIndex = 0;
        for (int offset = 0; offset < addresses.Count; offset += AddressesPerRule)
        {
            List<string> chunk = addresses.Skip(offset).Take(AddressesPerRule).ToList();
            object ruleObject = Activator.CreateInstance(ruleType);
            dynamic rule = ruleObject;
            rule.Name = RulePrefix + (++ruleIndex).ToString("D3");
            rule.Description = "Outbound IP block list managed by StudyNote Threat Intel Tool.";
            rule.Grouping = RuleGroup;
            rule.Enabled = true;
            rule.Direction = 2;
            rule.Action = 0;
            rule.Protocol = 256;
            rule.RemoteAddresses = String.Join(",", chunk);
            rule.InterfaceTypes = "All";
            rule.Profiles = 2147483647;
            rules.Add(rule);
        }

        Logger.Write("Created {0} outbound block rules.", ruleIndex);
    }

    private static void RunNetsh(string arguments)
    {
        string netshPath = Path.Combine(Environment.SystemDirectory, "netsh.exe");
        System.Diagnostics.ProcessStartInfo startInfo = new System.Diagnostics.ProcessStartInfo
        {
            FileName = netshPath,
            Arguments = arguments,
            UseShellExecute = false,
            CreateNoWindow = true,
            RedirectStandardOutput = true,
            RedirectStandardError = true
        };

        using (System.Diagnostics.Process process = System.Diagnostics.Process.Start(startInfo))
        {
            string standardOutput = process.StandardOutput.ReadToEnd();
            string standardError = process.StandardError.ReadToEnd();
            process.WaitForExit();
            if (process.ExitCode != 0)
            {
                throw new InvalidOperationException(
                    "netsh failed with exit code " + process.ExitCode + ". " +
                    standardOutput + " " + standardError);
            }
        }
    }

    private static PreparedHosts PrepareHostsUpdate(
        string hostsPath, IList<string> domains, IList<string> domainsToRemove)
    {
        if (!File.Exists(hostsPath))
        {
            throw new FileNotFoundException("The Windows hosts file was not found.", hostsPath);
        }

        string contents;
        Encoding encoding;
        using (StreamReader reader = new StreamReader(hostsPath, Encoding.Default, true))
        {
            contents = reader.ReadToEnd();
            encoding = reader.CurrentEncoding;
        }

        string newline = Regex.Match(contents, "\r\n|\n|\r").Value;
        if (newline.Length == 0)
        {
            newline = Environment.NewLine;
        }
        bool hadTrailingNewline = contents.EndsWith("\r", StringComparison.Ordinal) ||
                                  contents.EndsWith("\n", StringComparison.Ordinal);
        string[] originalLines = Regex.Split(contents, "\r\n|\n|\r");
        int lineCount = originalLines.Length;
        if (hadTrailingNewline && lineCount > 0)
        {
            lineCount--;
        }

        List<string> lines = new List<string>();
        int beginIndex = -1;
        int endIndex = -1;
        for (int index = 0; index < lineCount; index++)
        {
            string line = originalLines[index];
            if (String.Equals(line, BeginMarker, StringComparison.Ordinal))
            {
                if (beginIndex >= 0)
                {
                    throw new InvalidDataException("Multiple managed hosts blocks were found.");
                }
                beginIndex = index;
            }
            else if (String.Equals(line, EndMarker, StringComparison.Ordinal))
            {
                if (endIndex >= 0)
                {
                    throw new InvalidDataException("Multiple managed hosts block endings were found.");
                }
                endIndex = index;
            }
        }

        if ((beginIndex < 0) != (endIndex < 0) || beginIndex > endIndex)
        {
            throw new InvalidDataException("The managed hosts block is incomplete or malformed.");
        }

        HashSet<string> managedDomains = new HashSet<string>(domains, StringComparer.OrdinalIgnoreCase);
        HashSet<string> removedDomains = new HashSet<string>(domainsToRemove, StringComparer.OrdinalIgnoreCase);
        for (int index = 0; index < lineCount; index++)
        {
            if (beginIndex >= 0 && index >= beginIndex && index <= endIndex)
            {
                continue;
            }

            string updatedLine = RemoveManagedHostEntries(originalLines[index], managedDomains, removedDomains);
            if (updatedLine != null)
            {
                lines.Add(updatedLine);
            }
        }

        if (lines.Count > 0 && lines[lines.Count - 1].Length > 0)
        {
            lines.Add(String.Empty);
        }
        lines.Add(BeginMarker);
        foreach (string domain in domains)
        {
            if (!removedDomains.Contains(domain))
            {
                lines.Add("127.0.0.1\t" + domain);
            }
        }
        lines.Add(EndMarker);

        string updatedContents = String.Join(newline, lines);
        if (hadTrailingNewline)
        {
            updatedContents += newline;
        }

        return new PreparedHosts(hostsPath, updatedContents, encoding, contents);
    }

    private static string RemoveManagedHostEntries(
        string line, ISet<string> managedDomains, ISet<string> removedDomains)
    {
        int commentIndex = line.IndexOf('#');
        string entry = commentIndex >= 0 ? line.Substring(0, commentIndex) : line;
        string comment = commentIndex >= 0 ? line.Substring(commentIndex) : String.Empty;
        string[] fields = entry.Split((char[])null, StringSplitOptions.RemoveEmptyEntries);
        if (fields.Length < 2)
        {
            return line;
        }

        IPAddress parsedAddress;
        if (!IPAddress.TryParse(fields[0], out parsedAddress))
        {
            return line;
        }

        List<string> keptDomains = fields.Skip(1)
            .Where(domain => !managedDomains.Contains(domain) && !removedDomains.Contains(domain))
            .ToList();
        if (keptDomains.Count == fields.Length - 1)
        {
            return line;
        }
        if (keptDomains.Count == 0)
        {
            return comment.Length > 0 ? comment : null;
        }

        return fields[0] + "\t" + String.Join(" ", keptDomains) +
               (comment.Length > 0 ? "\t" + comment : String.Empty);
    }

    private static void CommitHostsUpdate(PreparedHosts prepared)
    {
        if (String.Equals(prepared.OriginalContents, prepared.UpdatedContents, StringComparison.Ordinal))
        {
            Logger.Write("Hosts file already matches the indicator list; no hosts write was needed.");
            return;
        }

        string backupPath = prepared.HostsPath + ".backup-" + DateTime.Now.ToString("yyyyMMdd-HHmmssfff");
        string temporaryPath = prepared.HostsPath + "." + Guid.NewGuid().ToString("N") + ".tmp";
        File.Copy(prepared.HostsPath, backupPath, false);
        prepared.TemporaryPath = temporaryPath;
        File.WriteAllText(temporaryPath, prepared.UpdatedContents, prepared.Encoding);
        File.Replace(temporaryPath, prepared.HostsPath, null);
        prepared.TemporaryPath = null;
        Logger.Write("Updated hosts file. Backup: {0}", backupPath);
    }

    private sealed class PreparedHosts
    {
        public readonly string HostsPath;
        public readonly string UpdatedContents;
        public readonly Encoding Encoding;
        public readonly string OriginalContents;
        public string TemporaryPath;

        public PreparedHosts(string hostsPath, string updatedContents, Encoding encoding, string originalContents)
        {
            HostsPath = hostsPath;
            UpdatedContents = updatedContents;
            Encoding = encoding;
            OriginalContents = originalContents;
        }

        public void CleanUpTemporaryFile()
        {
            if (TemporaryPath != null && File.Exists(TemporaryPath))
            {
                File.Delete(TemporaryPath);
            }
        }
    }

    private static class Logger
    {
        public static string LogPath { get; private set; }
        public static bool IsInitialized { get; private set; }

        public static void Initialize()
        {
            string directory = Path.Combine(
                Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),
                "StudyNote", "ThreatIntelFirewallTool");
            Directory.CreateDirectory(directory);
            LogPath = Path.Combine(directory, "install.log");
            IsInitialized = true;
            Write("----- Run started -----");
        }

        public static void Write(string format, params object[] values)
        {
            string message = String.Format(format, values);
            File.AppendAllText(LogPath,
                DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") + " " + message + Environment.NewLine,
                new UTF8Encoding(false));
        }
    }
}
