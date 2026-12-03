using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Security.Cryptography;
using System.ServiceProcess;
using System.Text;
using System.Text.RegularExpressions;
using System.Web.Script.Serialization;

internal sealed class ServicoCadastrosIVB : ServiceBase
{
    private static readonly string Nome = Path.GetFileName(
        AppDomain.CurrentDomain.BaseDirectory.TrimEnd(Path.DirectorySeparatorChar));
    private static readonly Match Escopo = Regex.Match(Nome, @"\ASuperDungaIVBCadastrosE([1-9][0-9]{0,8})(Principal|Auxiliar)\z");
    private Process worker;
    private volatile bool stopping;

    private ServicoCadastrosIVB() { ServiceName = Nome; }

    protected override void OnStart(string[] args)
    {
        string raiz = AppDomain.CurrentDomain.BaseDirectory;
        string estado = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), Nome);
        if (!File.Exists(Path.Combine(estado, "execucao-manual.habilitada")))
            throw new InvalidOperationException("Canal manual desabilitado.");
        var cfg = new JavaScriptSerializer().Deserialize<Dictionary<string, string>>(
            File.ReadAllText(Path.Combine(estado, "perfil.json")));
        string lado = Escopo.Groups[2].Value.ToLowerInvariant();
        if (cfg["EMPRESA"] != Escopo.Groups[1].Value || cfg["LADO"] != lado ||
            !String.Equals(cfg["COMPUTADOR"], Environment.MachineName, StringComparison.OrdinalIgnoreCase))
            throw new InvalidOperationException("Perfil de outro servico ou computador.");
        var start = new ProcessStartInfo(Path.Combine(raiz, "runtime", "python.exe"),
            "-E -s -B agente_cadastros_periodico.py");
        start.WorkingDirectory = raiz;
        start.UseShellExecute = false;
        start.CreateNoWindow = true;
        foreach (var campo in cfg)
            start.EnvironmentVariables["IVB_CAD_" + campo.Key] = campo.Value;
        start.EnvironmentVariables["IVB_CAD_ESTADO"] = Path.Combine(estado, "fila");
        string[] chaves = lado == "principal" ? new[] { "TOKEN", "SENHA", "SENHA_LEITURA" }
                                                : new[] { "TOKEN", "SENHA" };
        foreach (string chave in chaves)
        {
            byte[] bytes = ProtectedData.Unprotect(File.ReadAllBytes(Path.Combine(estado, "secrets", chave + ".dpapi")),
                null, DataProtectionScope.LocalMachine);
            try { start.EnvironmentVariables["IVB_CAD_" + chave] = Encoding.UTF8.GetString(bytes); }
            finally { Array.Clear(bytes, 0, bytes.Length); }
        }
        stopping = false;
        worker = Process.Start(start);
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

    private static int Main()
    {
        if (!Escopo.Success || Escopo.Groups[1].Value == "1") return 2;
        Run(new ServicoCadastrosIVB());
        return 0;
    }
}
