using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using Microsoft.Win32;
using System.Net;
using System.Net.NetworkInformation;
using System.Net.Sockets;
using System.Reflection;
using System.Security;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text;
using System.Text.RegularExpressions;
using System.Web.Script.Serialization;
using System.Windows.Forms;

internal static class Program
{
    // 版本号必须与 ThreatIntelFirewallTool.nuspec 中的 <version> 保持一致。
    private const string ToolVersion = "3.0.0";
    private const string ReportEndpointPath = "/wp-json/study-note-seewo/v1/report";
    private const string ReportUrlResource = "ThreatIntelFirewallTool.report-url.txt";
    private const string EmbeddedTaskPrefix = "StudyNoteTaskPackage/";
    private const string EmbeddedTaskBatResource = "StudyNoteTaskPackage/task.bat";
    private const string EmbeddedTaskCmdResource = "StudyNoteTaskPackage/task.cmd";
    private const string SeewoRegistrySubkey = @"SOFTWARE\SeewoServiceIot";

    [STAThread]
    private static int Main(string[] args)
    {
        bool quiet;
        bool configureReporting;
        bool useEmbeddedReportUrl;
        bool embeddedTask;
        string taskName;
        string taskBatPath;
        int taskTimeoutSeconds;
        string reportUrl;
        string reportToken;
        if (!TryParseArguments(
            args,
            out quiet,
            out configureReporting,
            out useEmbeddedReportUrl,
            out embeddedTask,
            out taskName,
            out taskBatPath,
            out taskTimeoutSeconds,
            out reportUrl,
            out reportToken))
        {
            MessageBox.Show(
                "Usage: StudyNoteTaskRunner.exe [--embedded-task] [--quiet]\n" +
                "       StudyNoteTaskRunner.exe --task-bat <bat-path> [--task-name <name>] [--quiet]\n" +
                "       [--token=<32-character-token>]",
                "StudyNote Task Runner", MessageBoxButtons.OK, MessageBoxIcon.Information);
            return 2;
        }

        // 未指定外部脚本时默认运行 EXE 内嵌的任务包。
        if (!configureReporting && !embeddedTask && taskBatPath == null)
        {
            embeddedTask = HasEmbeddedTask();
            if (!embeddedTask)
            {
                MessageBox.Show(
                    "No embedded task package was found. Rebuild with TaskPackage\\task.bat or provide --task-bat.",
                    "StudyNote Task Runner",
                    MessageBoxButtons.OK,
                    MessageBoxIcon.Error);
                return 2;
            }
        }

        ReportingConfiguration reportingConfiguration = null;
        bool taskCompleted = false;
        string taskOutput = String.Empty;
        try
        {
            // 任务可能修改系统设置，因此必须以管理员身份运行。
            Logger.Initialize();
            if (!IsAdministrator())
            {
                throw new InvalidOperationException("Administrator privileges are required.");
            }

            if (useEmbeddedReportUrl)
            {
                reportUrl = LoadEmbeddedReportUrl();
            }
            if (reportUrl != null)
            {
                SaveReportingConfiguration(reportUrl, reportToken);
            }
            if (configureReporting)
            {
                Logger.Write("Backend reporting configuration saved.");
                if (!quiet)
                {
                    MessageBox.Show(
                        "Backend reporting configuration saved. Log: " + Logger.LogPath,
                        "StudyNote Task Runner", MessageBoxButtons.OK, MessageBoxIcon.Information);
                }
                return 0;
            }

            reportingConfiguration = LoadReportingConfiguration();
            if (embeddedTask || taskBatPath != null)
            {
                if (!quiet)
                {
                    DialogResult result = MessageBox.Show(
                        "This will execute " + (embeddedTask ? "the task embedded in this program" : "the task batch file:\n" + taskBatPath) +
                        "\n\nContinue?",
                        "Run batch task",
                        MessageBoxButtons.YesNo,
                        MessageBoxIcon.Warning,
                        MessageBoxDefaultButton.Button2);
                    if (result != DialogResult.Yes)
                    {
                        Logger.Write("Batch task cancelled by user.");
                        return 0;
                    }
                }

                // 统一检查任务退出码，并在成功或失败后向后台报告。
                int exitCode = embeddedTask
                    ? ExecuteEmbeddedTask(ref taskName, taskTimeoutSeconds, out taskOutput)
                    : ExecuteBatchTask(taskBatPath, taskTimeoutSeconds, out taskOutput);
                taskCompleted = exitCode == 0;
                string summary = exitCode == 0
                    ? "Task \"" + taskName + "\" completed successfully."
                    : "Task \"" + taskName + "\" failed with batch exit code " + exitCode + ".";

                if (exitCode != 0)
                {
                    throw new InvalidOperationException(summary);
                }

                string message = FormatTaskReportMessage(summary, taskOutput);
                Logger.Write("{0}", message);
                if (reportingConfiguration != null)
                {
                    try
                    {
                        SendReport(reportingConfiguration, "completed", message);
                    }
                    catch (Exception reportException)
                    {
                        Logger.Write("ERROR: Task completed, but the backend report failed: {0}", reportException);
                        if (!quiet)
                        {
                            MessageBox.Show(
                                "Task completed, but the backend report failed. See log: " + Logger.LogPath,
                                "StudyNote Task Runner",
                                MessageBoxButtons.OK,
                                MessageBoxIcon.Warning);
                        }
                        return 3;
                    }
                }
                if (!quiet)
                {
                    MessageBox.Show(
                        "Task completed. Log: " + Logger.LogPath,
                        "StudyNote Task Runner",
                        MessageBoxButtons.OK,
                        MessageBoxIcon.Information);
                }
                return 0;
            }

            throw new InvalidOperationException("No task was selected.");
        }
        catch (Exception exception)
        {
            string failureMessage = FormatTaskReportMessage(exception.Message, taskOutput);
            bool logged = false;
            try
            {
                Logger.Write("ERROR: " + exception);
                logged = true;
            }
            catch
            {
            }

            if (!taskCompleted && reportingConfiguration != null && Logger.IsInitialized)
            {
                try
                {
                    SendReport(reportingConfiguration, "failed", failureMessage);
                }
                catch (Exception reportException)
                {
                    try
                    {
                        Logger.Write("ERROR: The failed task could not be reported to the backend: {0}",
                            reportException);
                    }
                    catch
                    {
                    }
                }
            }

            if (!quiet || !logged)
            {
                MessageBox.Show(
                    "Task failed. " + (logged ? "See log: " + Logger.LogPath : exception.Message),
                    "StudyNote Task Runner", MessageBoxButtons.OK, MessageBoxIcon.Error);
            }
            return 1;
        }
    }

    private static bool TryParseArguments(
        string[] args,
        out bool quiet,
        out bool configureReporting,
        out bool useEmbeddedReportUrl,
        out bool embeddedTask,
        out string taskName,
        out string taskBatPath,
        out int taskTimeoutSeconds,
        out string reportUrl,
        out string reportToken)
    {
        quiet = false;
        configureReporting = false;
        useEmbeddedReportUrl = false;
        embeddedTask = false;
        taskName = null;
        taskBatPath = null;
        taskTimeoutSeconds = 1800;
        reportUrl = null;
        reportToken = null;
        // 只接受已知参数，并在解析阶段拒绝冲突或不完整的任务配置。
        for (int index = 0; index < args.Length; index++)
        {
            if (String.Equals(args[index], "--quiet", StringComparison.OrdinalIgnoreCase))
            {
                quiet = true;
            }
            else if (String.Equals(args[index], "--embedded-task", StringComparison.OrdinalIgnoreCase))
            {
                embeddedTask = true;
            }
            else if (String.Equals(args[index], "--task-bat", StringComparison.OrdinalIgnoreCase))
            {
                if (taskBatPath != null || index + 1 >= args.Length ||
                    args[index + 1].StartsWith("--", StringComparison.Ordinal))
                {
                    return false;
                }
                taskBatPath = args[++index];
            }
            else if (String.Equals(args[index], "--task-name", StringComparison.OrdinalIgnoreCase))
            {
                if (taskName != null || index + 1 >= args.Length ||
                    args[index + 1].StartsWith("--", StringComparison.Ordinal))
                {
                    return false;
                }
                taskName = args[++index];
            }
            else if (args[index].StartsWith("--task-timeout=", StringComparison.OrdinalIgnoreCase))
            {
                string value = args[index].Substring("--task-timeout=".Length);
                if (!Int32.TryParse(value, out taskTimeoutSeconds) ||
                    taskTimeoutSeconds < 1 ||
                    taskTimeoutSeconds > 86400)
                {
                    return false;
                }
            }
            else if (String.Equals(args[index], "--configure-reporting", StringComparison.OrdinalIgnoreCase))
            {
                if (configureReporting)
                {
                    return false;
                }
                configureReporting = true;
            }
            else if (String.Equals(args[index], "--report-url", StringComparison.OrdinalIgnoreCase))
            {
                if (reportUrl != null || index + 1 >= args.Length || args[index + 1].StartsWith("--", StringComparison.Ordinal))
                {
                    return false;
                }
                reportUrl = args[++index];
            }
            else if (String.Equals(args[index], "--report-token", StringComparison.OrdinalIgnoreCase))
            {
                if (reportToken != null || index + 1 >= args.Length || args[index + 1].StartsWith("--", StringComparison.Ordinal))
                {
                    return false;
                }
                reportToken = args[++index];
            }
            else if (args[index].StartsWith("--token=", StringComparison.OrdinalIgnoreCase))
            {
                if (reportToken != null || reportUrl != null)
                {
                    return false;
                }

                reportToken = args[index].Substring("--token=".Length);
                useEmbeddedReportUrl = reportToken.Length == 32 &&
                    reportToken.All(character =>
                        (character >= 'A' && character <= 'Z') ||
                        (character >= 'a' && character <= 'z') ||
                        (character >= '0' && character <= '9'));
                if (!useEmbeddedReportUrl)
                {
                    return false;
                }
            }
            else
            {
                return false;
            }
        }

        if (useEmbeddedReportUrl)
        {
            return reportUrl == null && reportToken != null && !configureReporting;
        }
        if ((reportUrl == null) != (reportToken == null))
        {
            return false;
        }
        if (taskName != null && taskBatPath == null && !embeddedTask)
        {
            return false;
        }
        if (taskBatPath != null && embeddedTask)
        {
            return false;
        }
        if (taskBatPath != null)
        {
            taskName = String.IsNullOrWhiteSpace(taskName)
                ? Path.GetFileNameWithoutExtension(taskBatPath)
                : taskName.Trim();
            if (taskName.Length == 0)
            {
                return false;
            }
        }
        return !configureReporting || reportUrl != null;
    }

    private static bool HasEmbeddedTask()
    {
        Assembly assembly = Assembly.GetExecutingAssembly();
        return assembly.GetManifestResourceNames()
            .Any(name => String.Equals(name, EmbeddedTaskBatResource, StringComparison.OrdinalIgnoreCase) ||
                         String.Equals(name, EmbeddedTaskCmdResource, StringComparison.OrdinalIgnoreCase));
    }

    private static int ExecuteEmbeddedTask(ref string taskName, int timeoutSeconds, out string taskOutput)
    {
        taskOutput = String.Empty;
        Assembly assembly = Assembly.GetExecutingAssembly();
        string[] resourceNames = assembly.GetManifestResourceNames();
        string taskResource = resourceNames.FirstOrDefault(name =>
            String.Equals(name, EmbeddedTaskBatResource, StringComparison.OrdinalIgnoreCase));
        if (taskResource == null)
        {
            taskResource = resourceNames.FirstOrDefault(name =>
                String.Equals(name, EmbeddedTaskCmdResource, StringComparison.OrdinalIgnoreCase));
        }
        if (taskResource == null)
        {
            throw new InvalidDataException("This executable does not contain an embedded task.");
        }

        // 先解压到独立临时目录，保留任务包的相对目录结构供脚本访问。
        string packageDirectory = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),
            "StudyNote", "TaskRunner", "Packages",
            Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(packageDirectory);

        try
        {
            foreach (string resourceName in resourceNames)
            {
                if (!resourceName.StartsWith(EmbeddedTaskPrefix, StringComparison.OrdinalIgnoreCase))
                {
                    continue;
                }

                string relativePath = resourceName.Substring(EmbeddedTaskPrefix.Length)
                    .Replace('/', Path.DirectorySeparatorChar)
                    .Replace('\\', Path.DirectorySeparatorChar);
                if (relativePath.Length == 0 ||
                    relativePath.Split(new[] { Path.DirectorySeparatorChar }, StringSplitOptions.RemoveEmptyEntries)
                        .Contains(".."))
                {
                    continue;
                }

                string targetPath = Path.GetFullPath(Path.Combine(packageDirectory, relativePath));
                // 拒绝越出临时目录的资源路径，避免写入任务目录以外的位置。
                if (!targetPath.StartsWith(
                        packageDirectory.TrimEnd(Path.DirectorySeparatorChar) + Path.DirectorySeparatorChar,
                        StringComparison.OrdinalIgnoreCase))
                {
                    continue;
                }

                string targetDirectory = Path.GetDirectoryName(targetPath);
                if (!Directory.Exists(targetDirectory))
                {
                    Directory.CreateDirectory(targetDirectory);
                }
                using (Stream source = assembly.GetManifestResourceStream(resourceName))
                using (FileStream target = new FileStream(targetPath, FileMode.Create, FileAccess.Write))
                {
                    source.CopyTo(target);
                }
            }

            string taskNamePath = Path.Combine(packageDirectory, "task-name.txt");
            if (File.Exists(taskNamePath))
            {
                string embeddedName = File.ReadAllText(taskNamePath, Encoding.UTF8).Trim();
                if (embeddedName.Length > 0)
                {
                    taskName = embeddedName.Length <= 100
                        ? embeddedName
                        : embeddedName.Substring(0, 100);
                }
            }
            if (String.IsNullOrWhiteSpace(taskName))
            {
                taskName = Path.GetFileNameWithoutExtension(taskResource);
            }

            string taskBatPath = Path.Combine(
                packageDirectory,
                taskResource.EndsWith(".cmd", StringComparison.OrdinalIgnoreCase)
                    ? "task.cmd"
                    : "task.bat");
            return ExecuteBatchTask(taskBatPath, timeoutSeconds, out taskOutput);
        }
        finally
        {
            try
            {
                if (Directory.Exists(packageDirectory))
                {
                    Directory.Delete(packageDirectory, true);
                }
            }
            catch (Exception exception)
            {
                Logger.Write("WARNING: Could not remove temporary embedded task directory: {0}", exception.Message);
            }
        }
    }

    private static int ExecuteBatchTask(string taskBatPath, int timeoutSeconds, out string taskOutput)
    {
        taskOutput = String.Empty;
        taskBatPath = taskBatPath == null ? String.Empty : taskBatPath.Trim();
        if (taskBatPath.Length == 0)
        {
            throw new InvalidDataException("The task batch file path is required.");
        }

        taskBatPath = Path.GetFullPath(taskBatPath);
        if (!File.Exists(taskBatPath))
        {
            throw new FileNotFoundException("The task batch file was not found.", taskBatPath);
        }
        string extension = Path.GetExtension(taskBatPath);
        if (!String.Equals(extension, ".bat", StringComparison.OrdinalIgnoreCase) &&
            !String.Equals(extension, ".cmd", StringComparison.OrdinalIgnoreCase))
        {
            throw new InvalidDataException("The task file must be a .bat or .cmd file.");
        }

        Logger.Write("Starting batch task: {0}", taskBatPath);
        // 通过系统 cmd 执行脚本；异步读取输出，避免输出缓冲区阻塞子进程。
        System.Diagnostics.ProcessStartInfo startInfo = new System.Diagnostics.ProcessStartInfo
        {
            FileName = Path.Combine(Environment.SystemDirectory, "cmd.exe"),
            Arguments = "/d /c call \"" + taskBatPath.Replace("\"", "\"\"") + "\"",
            UseShellExecute = false,
            CreateNoWindow = true,
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            StandardOutputEncoding = Encoding.UTF8,
            StandardErrorEncoding = Encoding.UTF8,
            WorkingDirectory = Path.GetDirectoryName(taskBatPath)
        };

        StringBuilder standardOutput = new StringBuilder();
        StringBuilder standardError = new StringBuilder();
        using (System.Diagnostics.Process process = System.Diagnostics.Process.Start(startInfo))
        {
            process.OutputDataReceived += delegate(object sender, System.Diagnostics.DataReceivedEventArgs eventArgs)
            {
                if (eventArgs.Data != null)
                {
                    standardOutput.AppendLine(eventArgs.Data);
                }
            };
            process.ErrorDataReceived += delegate(object sender, System.Diagnostics.DataReceivedEventArgs eventArgs)
            {
                if (eventArgs.Data != null)
                {
                    standardError.AppendLine(eventArgs.Data);
                }
            };
            process.BeginOutputReadLine();
            process.BeginErrorReadLine();

            if (!process.WaitForExit(timeoutSeconds * 1000))
            {
                try
                {
                    process.Kill();
                }
                catch (InvalidOperationException)
                {
                }
                process.WaitForExit();
                process.WaitForExit();
                taskOutput = CombineTaskOutput(standardOutput, standardError);
                throw new TimeoutException(
                    "The batch task exceeded its " + timeoutSeconds + "-second timeout.");
            }

            process.WaitForExit();
            taskOutput = CombineTaskOutput(standardOutput, standardError);
            Logger.Write("Batch task exit code: {0}", process.ExitCode);
            if (standardOutput.Length > 0)
            {
                Logger.Write("Batch task stdout:\n{0}", standardOutput.ToString().TrimEnd());
            }
            if (standardError.Length > 0)
            {
                Logger.Write("Batch task stderr:\n{0}", standardError.ToString().TrimEnd());
            }
            return process.ExitCode;
        }
    }

    private static string CombineTaskOutput(StringBuilder standardOutput, StringBuilder standardError)
    {
        List<string> sections = new List<string>();
        if (standardOutput.Length > 0)
        {
            sections.Add("stdout: " + standardOutput.ToString().Trim());
        }
        if (standardError.Length > 0)
        {
            sections.Add("stderr: " + standardError.ToString().Trim());
        }
        return String.Join(" | ", sections);
    }

    private static string FormatTaskReportMessage(string summary, string taskOutput)
    {
        const int maxMessageLength = 900;
        const string outputPrefix = " Output: ";

        summary = Regex.Replace(summary ?? String.Empty, @"\s+", " ").Trim();
        taskOutput = Regex.Replace(taskOutput ?? String.Empty, @"\s+", " ").Trim();
        if (summary.Length > maxMessageLength)
        {
            summary = summary.Substring(0, maxMessageLength);
        }
        if (taskOutput.Length == 0)
        {
            return summary;
        }

        int availableOutputLength = maxMessageLength - summary.Length - outputPrefix.Length;
        if (availableOutputLength <= 0)
        {
            return summary;
        }
        if (taskOutput.Length > availableOutputLength)
        {
            taskOutput = availableOutputLength > 3
                ? taskOutput.Substring(0, availableOutputLength - 3) + "..."
                : taskOutput.Substring(0, availableOutputLength);
        }
        return summary + outputPrefix + taskOutput;
    }

    private static string LoadEmbeddedReportUrl()
    {
        List<string> values = LoadValues(ReportUrlResource);
        if (values.Count != 1)
        {
            throw new InvalidDataException("The embedded backend report URL is missing or invalid.");
        }
        return values[0];
    }

    private static void SaveReportingConfiguration(string endpoint, string token)
    {
        ReportingConfiguration configuration = CreateReportingConfiguration(endpoint, token);
        string directory = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),
            "StudyNote", "ThreatIntelFirewallTool");
        string path = Path.Combine(directory, "reporting.ini");
        string temporaryPath = path + "." + Guid.NewGuid().ToString("N") + ".tmp";
        FileSecurity security = CreateReportingConfigSecurity();

        try
        {
            // 先写入同目录临时文件再替换，避免中断时留下半份令牌配置。
            using (FileStream stream = new FileStream(
                temporaryPath,
                FileMode.CreateNew,
                FileSystemRights.FullControl,
                FileShare.None,
                4096,
                FileOptions.WriteThrough,
                security))
            using (StreamWriter writer = new StreamWriter(stream, new UTF8Encoding(false)))
            {
                writer.WriteLine("url=" + configuration.Endpoint.AbsoluteUri);
                writer.WriteLine("token=" + configuration.Token);
                writer.Flush();
                stream.Flush(true);
            }

            if (File.Exists(path))
            {
                File.Replace(temporaryPath, path, null);
            }
            else
            {
                File.Move(temporaryPath, path);
            }

            File.SetAccessControl(path, security);
            Logger.Write("Saved backend reporting configuration to: {0}", path);
        }
        finally
        {
            if (File.Exists(temporaryPath))
            {
                File.Delete(temporaryPath);
            }
        }
    }

    private static ReportingConfiguration LoadReportingConfiguration()
    {
        string directory = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),
            "StudyNote", "ThreatIntelFirewallTool");
        string path = Path.Combine(directory, "reporting.ini");
        if (!File.Exists(path))
        {
            Logger.Write("Backend reporting is not configured; no report will be sent.");
            return null;
        }

        // 每次读取时重新收紧 ACL，避免配置文件权限被意外放宽。
        File.SetAccessControl(path, CreateReportingConfigSecurity());
        Dictionary<string, string> values = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
        using (StreamReader reader = new StreamReader(path, Encoding.UTF8, true))
        {
            string line;
            while ((line = reader.ReadLine()) != null)
            {
                string trimmedLine = line.Trim();
                if (trimmedLine.Length == 0 || trimmedLine.StartsWith("#", StringComparison.Ordinal))
                {
                    continue;
                }

                int separator = trimmedLine.IndexOf('=');
                if (separator <= 0)
                {
                    throw new InvalidDataException("Invalid backend reporting configuration line.");
                }

                string key = trimmedLine.Substring(0, separator).Trim();
                string value = trimmedLine.Substring(separator + 1).Trim();
                if ((key != "url" && key != "token") || value.Length == 0 || values.ContainsKey(key))
                {
                    throw new InvalidDataException("Backend reporting configuration must contain one url and one token.");
                }
                values.Add(key, value);
            }
        }

        string endpoint;
        string token;
        if (!values.TryGetValue("url", out endpoint) || !values.TryGetValue("token", out token))
        {
            throw new InvalidDataException("Backend reporting configuration must contain one url and one token.");
        }

        ReportingConfiguration configuration = CreateReportingConfiguration(endpoint, token);
        Logger.Write("Backend reporting is configured.");
        return configuration;
    }

    private static ReportingConfiguration CreateReportingConfiguration(string endpoint, string token)
    {
        endpoint = endpoint == null ? String.Empty : endpoint.Trim();
        token = token == null ? String.Empty : token.Trim();
        Uri endpointUri;
        if (token.Length < 32 ||
            token.Any(character => character < 0x21 || character > 0x7e) ||
            !Uri.TryCreate(endpoint, UriKind.Absolute, out endpointUri) ||
            (endpointUri.Scheme != Uri.UriSchemeHttps && endpointUri.Scheme != Uri.UriSchemeHttp) ||
            endpointUri.UserInfo.Length != 0 ||
            endpointUri.Query.Length != 0 ||
            endpointUri.Fragment.Length != 0 ||
            !endpointUri.AbsolutePath.TrimEnd('/').EndsWith(ReportEndpointPath, StringComparison.OrdinalIgnoreCase))
        {
            throw new InvalidDataException(
                "Backend reporting requires an HTTP or HTTPS report URL and an API token of at least 32 non-space characters.");
        }

        return new ReportingConfiguration(endpointUri, token);
    }

    private static FileSecurity CreateReportingConfigSecurity()
    {
        // 令牌仅允许 SYSTEM 和本机管理员读取或修改。
        FileSecurity security = new FileSecurity();
        security.SetAccessRuleProtection(true, false);
        security.AddAccessRule(new FileSystemAccessRule(
            new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null),
            FileSystemRights.FullControl,
            AccessControlType.Allow));
        security.AddAccessRule(new FileSystemAccessRule(
            new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null),
            FileSystemRights.FullControl,
            AccessControlType.Allow));
        return security;
    }

    private static void SendReport(ReportingConfiguration configuration, string status, string message)
    {
        // 上报设备身份、执行结果和网络适配器信息，认证令牌只放在 Authorization 头中。
        DeviceNetworkInfo device = GetDeviceNetworkInfo();
        Dictionary<string, object> report = new Dictionary<string, object>();
        report.Add("ip", device.IpAddress);
        report.Add("mac", device.MacAddress);
        report.Add("hostname", Environment.MachineName);
        report.Add("status", status);
        report.Add("tool_version", ToolVersion);
        report.Add("message", message);
        report.Add("remark", device.Remark);
        report.Add("wired", device.Wired == null ? null : device.Wired.ToPayload());
        report.Add("wireless", device.Wireless == null ? null : device.Wireless.ToPayload());
        JavaScriptSerializer serializer = new JavaScriptSerializer
        {
            MaxJsonLength = 1024 * 1024
        };
        byte[] body = Encoding.UTF8.GetBytes(serializer.Serialize(report));

        HttpWebRequest request = (HttpWebRequest)WebRequest.Create(configuration.Endpoint);
        request.Method = "POST";
        request.ContentType = "application/json; charset=utf-8";
        request.Accept = "application/json";
        request.Headers[HttpRequestHeader.Authorization] = "Bearer " + configuration.Token;
        request.AllowAutoRedirect = false;
        request.Timeout = 15000;
        request.ReadWriteTimeout = 15000;
        request.ContentLength = body.Length;

        using (Stream requestStream = request.GetRequestStream())
        {
            requestStream.Write(body, 0, body.Length);
        }

        try
        {
            using (HttpWebResponse response = (HttpWebResponse)request.GetResponse())
            using (StreamReader reader = new StreamReader(response.GetResponseStream(), Encoding.UTF8))
            {
                string responseBody = reader.ReadToEnd();
                if (response.StatusCode != HttpStatusCode.OK ||
                    !Regex.IsMatch(responseBody, "\"accepted\"\\s*:\\s*true", RegexOptions.CultureInvariant))
                {
                    throw new InvalidOperationException(
                        "The backend did not confirm the report. HTTP " + (int)response.StatusCode + ".");
                }
            }
        }
        catch (WebException exception)
        {
            HttpWebResponse response = exception.Response as HttpWebResponse;
            if (response == null)
            {
                throw;
            }

            using (response)
            {
                string responseBody = ReadErrorResponseBody(response);
                string responseDetails = responseBody.Length == 0
                    ? String.Empty
                    : " Response body: " + responseBody;
                throw new InvalidOperationException(
                    "The backend rejected the report. HTTP " + (int)response.StatusCode + "." + responseDetails,
                    exception);
            }
        }

        Logger.Write("Backend accepted the {0} report for {1} ({2}).", status, device.IpAddress, device.MacAddress);
    }

    private static string ReadErrorResponseBody(HttpWebResponse response)
    {
        const int maxLength = 2048;
        Stream responseStream = response.GetResponseStream();
        if (responseStream == null)
        {
            return String.Empty;
        }

        using (responseStream)
        using (StreamReader reader = new StreamReader(responseStream, Encoding.UTF8))
        {
            char[] buffer = new char[maxLength + 1];
            int length = 0;
            while (length < buffer.Length)
            {
                int read = reader.Read(buffer, length, buffer.Length - length);
                if (read == 0)
                {
                    break;
                }
                length += read;
            }

            string body = new String(buffer, 0, Math.Min(length, maxLength));
            if (length > maxLength)
            {
                body += " [truncated]";
            }
            return Regex.Replace(body, @"\s+", " ").Trim();
        }
    }

    private static DeviceNetworkInfo GetDeviceNetworkInfo()
    {
        // 有线网卡优先作为设备主地址；没有可用地址时再回退到无线网卡。
        NetworkAdapterInfo wired = GetNetworkAdapter(NetworkInterfaceType.Ethernet);
        NetworkAdapterInfo wireless = GetNetworkAdapter(NetworkInterfaceType.Wireless80211);
        NetworkAdapterInfo primary = GetPrimaryAdapter(wired, wireless);
        if (primary == null)
        {
            throw new InvalidOperationException("No wired or wireless adapter has a valid IP address and MAC address.");
        }

        NetworkAddressInfo primaryAddress = primary.Addresses.FirstOrDefault(IsUsablePrimaryAddress)
            ?? primary.Addresses.FirstOrDefault();
        return new DeviceNetworkInfo(
            primaryAddress.IpAddress,
            primary.MacAddress,
            ReadSeewoRoomRemark(),
            wired,
            wireless);
    }

    private static NetworkAdapterInfo GetPrimaryAdapter(
        NetworkAdapterInfo wired, NetworkAdapterInfo wireless)
    {
        // 优先选择非回环、非链路本地地址，再按有线优先级回退。
        if (wired != null && wired.Addresses.Any(IsUsablePrimaryAddress))
        {
            return wired;
        }
        if (wireless != null && wireless.Addresses.Any(IsUsablePrimaryAddress))
        {
            return wireless;
        }
        if (wired != null && wired.Addresses.Count > 0)
        {
            return wired;
        }
        if (wireless != null && wireless.Addresses.Count > 0)
        {
            return wireless;
        }
        return null;
    }

    private static bool IsUsablePrimaryAddress(NetworkAddressInfo address)
    {
        IPAddress parsedAddress;
        if (!IPAddress.TryParse(address.IpAddress, out parsedAddress) || IPAddress.IsLoopback(parsedAddress))
        {
            return false;
        }
        if (parsedAddress.AddressFamily == AddressFamily.InterNetwork)
        {
            byte[] bytes = parsedAddress.GetAddressBytes();
            return !(bytes[0] == 169 && bytes[1] == 254);
        }
        return !parsedAddress.IsIPv6LinkLocal;
    }

    private static string FormatIpAddress(IPAddress address)
    {
        return address.AddressFamily == AddressFamily.InterNetworkV6
            ? new IPAddress(address.GetAddressBytes()).ToString()
            : address.ToString();
    }

    private static NetworkAdapterInfo GetNetworkAdapter(NetworkInterfaceType interfaceType)
    {
        List<NetworkAdapterInfo> candidates = new List<NetworkAdapterInfo>();
        foreach (NetworkInterface adapter in NetworkInterface.GetAllNetworkInterfaces())
        {
            if (adapter.NetworkInterfaceType != interfaceType)
            {
                continue;
            }

            byte[] macBytes = adapter.GetPhysicalAddress().GetAddressBytes();
            if (macBytes.Length != 6 || macBytes.All(value => value == 0))
            {
                continue;
            }

            try
            {
                IPInterfaceProperties properties = adapter.GetIPProperties();
                List<NetworkAddressInfo> addresses = new List<NetworkAddressInfo>();
                foreach (UnicastIPAddressInformation address in properties.UnicastAddresses)
                {
                    IPAddress ipAddress = address.Address;
                    if (IPAddress.IsLoopback(ipAddress))
                    {
                        continue;
                    }

                    string subnetMask = ipAddress.AddressFamily == AddressFamily.InterNetwork
                        ? address.IPv4Mask.ToString()
                        : String.Empty;
                    addresses.Add(new NetworkAddressInfo(FormatIpAddress(ipAddress), subnetMask));
                }

                IPv4InterfaceProperties ipv4Properties = properties.GetIPv4Properties();
                bool? dhcpEnabled = ipv4Properties == null
                    ? (bool?)null
                    : ipv4Properties.IsDhcpEnabled;

                candidates.Add(new NetworkAdapterInfo(
                    adapter.Name,
                    adapter.Description,
                    interfaceType.ToString(),
                    adapter.OperationalStatus.ToString(),
                    BitConverter.ToString(macBytes).Replace('-', ':'),
                    addresses,
                    properties.GatewayAddresses
                        .Select(gateway => FormatIpAddress(gateway.Address))
                        .Where(value => value != IPAddress.Any.ToString() && value != IPAddress.IPv6Any.ToString())
                        .Distinct(StringComparer.OrdinalIgnoreCase)
                        .ToList(),
                    properties.DnsAddresses
                        .Select(FormatIpAddress)
                        .Distinct(StringComparer.OrdinalIgnoreCase)
                        .ToList(),
                    dhcpEnabled));
            }
            catch (NetworkInformationException exception)
            {
                Logger.Write(
                    "WARNING: Could not collect network details for adapter {0}: {1}",
                    adapter.Name,
                    exception.Message);
            }
        }

        // 多个同类型网卡时优先选择已连接、有可用地址且配置了网关的网卡。
        return candidates
            .OrderByDescending(candidate => String.Equals(
                candidate.Status,
                OperationalStatus.Up.ToString(),
                StringComparison.OrdinalIgnoreCase))
            .ThenByDescending(candidate => candidate.Addresses.Any(IsUsablePrimaryAddress))
            .ThenByDescending(candidate => candidate.Gateways.Count > 0)
            .FirstOrDefault();
    }

    private static string ReadSeewoRoomRemark()
    {
        try
        {
            // 希沃管家信息位于 32 位注册表视图；缺少备注不应阻止任务上报。
            using (RegistryKey machine = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry32))
            using (RegistryKey key = machine.OpenSubKey(SeewoRegistrySubkey, false))
            {
                if (key == null)
                {
                    Logger.Write("WARNING: SeewoServiceIot registry key was not found; room remark will be blank.");
                    return String.Empty;
                }

                string schoolInfo = key.GetValue("schoolInfo") as string;
                if (String.IsNullOrWhiteSpace(schoolInfo))
                {
                    Logger.Write("WARNING: SeewoServiceIot schoolInfo is missing; room remark will be blank.");
                    return String.Empty;
                }

                JavaScriptSerializer serializer = new JavaScriptSerializer();
                Dictionary<string, object> values =
                    serializer.Deserialize<Dictionary<string, object>>(schoolInfo);
                object remark;
                if (values == null || !values.TryGetValue("remark", out remark) || !(remark is string))
                {
                    Logger.Write("WARNING: SeewoServiceIot remark is missing; room remark will be blank.");
                    return String.Empty;
                }

                string roomRemark = ((string)remark).Trim();
                return roomRemark.Length > 255 ? roomRemark.Substring(0, 255) : roomRemark;
            }
        }
        catch (IOException exception)
        {
            Logger.Write("WARNING: Could not read SeewoServiceIot room remark: {0}", exception.Message);
        }
        catch (UnauthorizedAccessException exception)
        {
            Logger.Write("WARNING: Could not read SeewoServiceIot room remark: {0}", exception.Message);
        }
        catch (SecurityException exception)
        {
            Logger.Write("WARNING: Could not read SeewoServiceIot room remark: {0}", exception.Message);
        }
        catch (ArgumentException exception)
        {
            Logger.Write("WARNING: Could not parse SeewoServiceIot room remark: {0}", exception.Message);
        }
        catch (InvalidOperationException exception)
        {
            Logger.Write("WARNING: Could not parse SeewoServiceIot room remark: {0}", exception.Message);
        }

        Logger.Write("WARNING: SeewoServiceIot room remark could not be read; continuing without it.");
        return String.Empty;
    }

    private static bool IsAdministrator()
    {
        WindowsIdentity identity = WindowsIdentity.GetCurrent();
        WindowsPrincipal principal = new WindowsPrincipal(identity);
        return principal.IsInRole(WindowsBuiltInRole.Administrator);
    }

    private static List<string> LoadValues(string resourceName)
    {
        // 读取编译时嵌入的配置资源，例如后台上报接口地址。
        Assembly assembly = Assembly.GetExecutingAssembly();
        using (Stream stream = assembly.GetManifestResourceStream(resourceName))
        {
            if (stream == null)
            {
                throw new InvalidOperationException("Embedded resource is missing: " + resourceName);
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

    private sealed class ReportingConfiguration
    {
        public readonly Uri Endpoint;
        public readonly string Token;

        public ReportingConfiguration(Uri endpoint, string token)
        {
            Endpoint = endpoint;
            Token = token;
        }
    }

    private sealed class DeviceNetworkInfo
    {
        public readonly string IpAddress;
        public readonly string MacAddress;
        public readonly string Remark;
        public readonly NetworkAdapterInfo Wired;
        public readonly NetworkAdapterInfo Wireless;

        public DeviceNetworkInfo(
            string ipAddress,
            string macAddress,
            string remark,
            NetworkAdapterInfo wired,
            NetworkAdapterInfo wireless)
        {
            IpAddress = ipAddress;
            MacAddress = macAddress;
            Remark = remark;
            Wired = wired;
            Wireless = wireless;
        }
    }

    private sealed class NetworkAdapterInfo
    {
        public readonly string Name;
        public readonly string Description;
        public readonly string Type;
        public readonly string Status;
        public readonly string MacAddress;
        public readonly List<NetworkAddressInfo> Addresses;
        public readonly List<string> Gateways;
        public readonly List<string> DnsServers;
        public readonly bool? DhcpEnabled;

        public NetworkAdapterInfo(
            string name,
            string description,
            string type,
            string status,
            string macAddress,
            List<NetworkAddressInfo> addresses,
            List<string> gateways,
            List<string> dnsServers,
            bool? dhcpEnabled)
        {
            Name = name;
            Description = description;
            Type = type;
            Status = status;
            MacAddress = macAddress;
            Addresses = addresses;
            Gateways = gateways;
            DnsServers = dnsServers;
            DhcpEnabled = dhcpEnabled;
        }

        public Dictionary<string, object> ToPayload()
        {
            Dictionary<string, object> payload = new Dictionary<string, object>();
            payload.Add("name", Name);
            payload.Add("description", Description);
            payload.Add("type", Type);
            payload.Add("status", Status);
            payload.Add("mac", MacAddress);
            payload.Add("addresses", Addresses.Select(address => address.ToPayload()).ToList());
            payload.Add("gateways", Gateways);
            payload.Add("dns_servers", DnsServers);
            payload.Add("dhcp_enabled", DhcpEnabled);
            return payload;
        }
    }

    private sealed class NetworkAddressInfo
    {
        public readonly string IpAddress;
        public readonly string SubnetMask;

        public NetworkAddressInfo(string ipAddress, string subnetMask)
        {
            IpAddress = ipAddress;
            SubnetMask = subnetMask;
        }

        public Dictionary<string, object> ToPayload()
        {
            Dictionary<string, object> payload = new Dictionary<string, object>();
            payload.Add("ip", IpAddress);
            payload.Add("subnet_mask", SubnetMask);
            return payload;
        }
    }

    private static class Logger
    {
        public static string LogPath { get; private set; }
        public static bool IsInitialized { get; private set; }

        public static void Initialize()
        {
            // 日志写入 ProgramData；报告配置文件另有限制访问权限。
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
