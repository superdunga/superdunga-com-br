using System;
using System.Diagnostics;
using System.IO;
using System.Security.Cryptography;
using System.ServiceProcess;
using System.Text;
using System.Text.RegularExpressions;

internal sealed class ServicoVendasIVB : ServiceBase
{
    private static readonly string Nome = Path.GetFileName(
        AppDomain.CurrentDomain.BaseDirectory.TrimEnd(Path.DirectorySeparatorChar));
    private static readonly string[] Secrets = {
        "PRINCIPAL_RO", "PRINCIPAL_RW", "AUXILIAR_RO", "AUXILIAR_RW", "TOKEN"
    };
    private Process worker;
    private volatile bool stopping;

    private ServicoVendasIVB() { ServiceName = Nome; }

    private static Process Iniciar(bool conferir)
    {
        string root = AppDomain.CurrentDomain.BaseDirectory;
        string estado = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), Nome);
        string perfil = Path.Combine(estado, "perfil.json");
        var start = new ProcessStartInfo(Path.Combine(root, "runtime", "python.exe"),
            "-E -s -B \""+ Path.Combine(root, "servico_vendas_ivb.py") + "\" \"" + perfil + "\""
            + (conferir ? " --conferir" : ""));
        start.WorkingDirectory = root;
        start.UseShellExecute = false;
        start.CreateNoWindow = !conferir;
        foreach (string key in Secrets)
        {
            if (conferir && key == "TOKEN") continue;
            var bytes = ProtectedData.Unprotect(File.ReadAllBytes(Path.Combine(estado, "secrets", key + ".dpapi")),
                null, DataProtectionScope.LocalMachine);
            try
            {
                string value = Encoding.UTF8.GetString(bytes);
                if (String.IsNullOrWhiteSpace(value)) throw new InvalidDataException("Credencial indisponivel.");
                start.EnvironmentVariables["IVB_VENDAS_" + key] = value;
            }
            finally { Array.Clear(bytes, 0, bytes.Length); }
        }
        start.EnvironmentVariables["IVB_VENDAS_ATIVAR"] =
            !conferir && File.Exists(Path.Combine(estado, "execucao-manual.habilitada")) ? "S" : "N";
        return Process.Start(start);
    }

    protected override void OnStart(string[] args)
    {
        stopping = false;
        worker = Iniciar(false);
        worker.Exited += delegate { if (!stopping) Environment.Exit(1); };
        worker.EnableRaisingEvents = true;
    }

    protected override void OnStop()
    {
        stopping = true;
        if (worker == null) return;
        if (!worker.HasExited) { worker.Kill(); worker.WaitForExit(); }
        worker.Dispose();
    }

    private static int Main(string[] args)
    {
        if (!Regex.IsMatch(Nome, @"\ASuperDungaIVBVendasE[1-9][0-9]{0,8}\z")) return 2;
        if (args.Length == 1 && args[0] == "--conferir")
        {
            using (Process p = Iniciar(true)) { p.WaitForExit(); return p.ExitCode; }
        }
        if (args.Length != 0) return 2;
        Run(new ServicoVendasIVB());
        return 0;
    }
}
