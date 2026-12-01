using System;
using System.Diagnostics;
using System.IO;
using System.Security.Cryptography;
using System.ServiceProcess;
using System.Text;

internal sealed class ServicoPreviaIVB : ServiceBase
{
    private Process agente;
    private volatile bool parando;

    public ServicoPreviaIVB()
    {
        ServiceName = "SuperDungaIVBPrevia";
        CanStop = true;
        CanShutdown = true;
    }

    private static string LerSegredo(string caminho)
    {
        var dados = ProtectedData.Unprotect(File.ReadAllBytes(caminho), null, DataProtectionScope.CurrentUser);
        try { return Encoding.UTF8.GetString(dados); }
        finally { Array.Clear(dados, 0, dados.Length); }
    }

    protected override void OnStart(string[] args)
    {
        parando = false;
        var pasta = AppDomain.CurrentDomain.BaseDirectory;
        var perfil = Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData);
        var python = Path.Combine(perfil, @"Programs\Python\Python314\python.exe");
        var inicio = new ProcessStartInfo(python, "-B \"agente_previa_ivb.py\"");
        inicio.WorkingDirectory = pasta;
        inicio.UseShellExecute = false;
        inicio.CreateNoWindow = true;
        inicio.EnvironmentVariables["PYTHONPATH"] = @"C:\xampp\htdocs;C:\integracao_superdunga";
        inicio.EnvironmentVariables["IVB_PREVIA_AGENTE_URL"] =
            "https://www.superdunga.com.br/modulos/fechamentodecaixa/ivb_previa_agente.php";
        inicio.EnvironmentVariables["IVB_PREVIA_TOKEN"] = LerSegredo(Path.Combine(pasta, "token.dpapi"));
        inicio.EnvironmentVariables["IVB_FIREBIRD_AUXILIAR_USUARIO"] = "SYSDBA";
        inicio.EnvironmentVariables["IVB_FIREBIRD_AUXILIAR_SENHA"] = LerSegredo(Path.Combine(pasta, "firebird.dpapi"));
        inicio.EnvironmentVariables["IVB_PREVIA_LOG"] = Path.Combine(pasta, "agente.log");
        agente = new Process { StartInfo = inicio };
        agente.Exited += delegate { if (!parando) Environment.Exit(1); };
        try
        {
            if (!agente.Start()) throw new InvalidOperationException("Nao foi possivel iniciar o agente IVB.");
        }
        finally
        {
            inicio.EnvironmentVariables.Remove("IVB_PREVIA_TOKEN");
            inicio.EnvironmentVariables.Remove("IVB_FIREBIRD_AUXILIAR_SENHA");
        }
        agente.EnableRaisingEvents = true;
    }

    protected override void OnStop()
    {
        parando = true;
        if (agente == null) return;
        try
        {
            if (!agente.HasExited) agente.Kill();
            agente.WaitForExit(5000);
        }
        finally { agente.Dispose(); }
    }

    protected override void OnShutdown() { OnStop(); }

    private static void Main() { Run(new ServicoPreviaIVB()); }
}
