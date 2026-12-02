using System;
using System.Diagnostics;
using System.IO;
using System.ServiceProcess;
using System.Security.Cryptography;
using System.Text;

internal sealed class ServicoCadastrosPrincipalIVB : ServiceBase
{
    private Process worker;
    private volatile bool stopping;
    private ServicoCadastrosPrincipalIVB() { ServiceName = "SuperDungaIVBCadastrosE1Principal"; }
    protected override void OnStart(string[] args)
    {
        if (Environment.GetEnvironmentVariable("IVB_CAD_EMPRESA") != "1" ||
            Environment.GetEnvironmentVariable("IVB_CAD_LADO") != "principal")
            throw new InvalidOperationException("Configure o principal da empresa 1 antes de iniciar.");
        foreach (string key in new[] { "DSN", "MAPA", "URL", "USUARIO", "IDENTIDADE", "CAMINHO", "USUARIO_LEITURA" })
            if (String.IsNullOrWhiteSpace(Environment.GetEnvironmentVariable("IVB_CAD_" + key)))
                throw new InvalidOperationException("Parametro ausente: " + key);
        string root = AppDomain.CurrentDomain.BaseDirectory;
        var start = new ProcessStartInfo(Path.Combine(root, "runtime", "python.exe"),
                                         "-E -s -B agente_cadastros_periodico.py");
        start.WorkingDirectory = root;
        start.UseShellExecute = false;
        start.CreateNoWindow = true;
        string secrets = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),
                                      ServiceName + "-Secrets");
        foreach (string key in new[] { "TOKEN", "SENHA", "SENHA_LEITURA" })
        {
            string file = key == "TOKEN" ? "token.dpapi" : key == "SENHA_LEITURA" ? "leitura.dpapi" : "firebird.dpapi";
            byte[] bytes = ProtectedData.Unprotect(File.ReadAllBytes(Path.Combine(secrets, file)), null,
                                                   DataProtectionScope.LocalMachine);
            try
            {
                string value = Encoding.UTF8.GetString(bytes);
                if (String.IsNullOrWhiteSpace(value)) throw new InvalidDataException(file);
                start.EnvironmentVariables["IVB_CAD_" + key] = value;
            }
            finally { Array.Clear(bytes, 0, bytes.Length); }
        }
        stopping = false;
        worker = new Process { StartInfo = start };
        worker.Exited += delegate { if (!stopping) Environment.Exit(1); };
        worker.Start();
        worker.EnableRaisingEvents = true;
    }
    protected override void OnStop()
    {
        stopping = true;
        if (worker != null && !worker.HasExited) { worker.Kill(); worker.WaitForExit(); }
        if (worker != null) worker.Dispose();
    }
    private static void Main() { Run(new ServicoCadastrosPrincipalIVB()); }
}
