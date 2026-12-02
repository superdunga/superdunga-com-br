using System;
using System.Diagnostics;
using System.IO;
using System.ServiceProcess;

internal sealed class ServicoHomologacaoIVB : ServiceBase
{
    internal const string Nome = "SuperDungaIVBHomologacao";
    private readonly object travaLog = new object();
    private readonly string pasta = AppDomain.CurrentDomain.BaseDirectory;
    private Process executor;
    private volatile bool parando;

    public ServicoHomologacaoIVB()
    {
        ServiceName = Nome;
        CanStop = true;
        CanShutdown = true;
    }

    private static string Argumento(string arquivo)
    {
        if (arquivo.IndexOf('"') >= 0) throw new InvalidOperationException("Caminho de homologacao invalido.");
        return "\"" + arquivo + "\"";
    }

    private void Log(string linha)
    {
        if (linha == null) return;
        lock (travaLog) File.AppendAllText(Path.Combine(pasta, "servico-homologacao.log"), linha + Environment.NewLine);
    }

    protected override void OnStart(string[] args)
    {
        parando = false;
        Log("Iniciando executor de homologacao.");
        var config = File.ReadAllLines(Path.Combine(pasta, "servico-homologacao.paths"));
        if (config.Length != 4) throw new InvalidOperationException("Informe Python, PHP, DLL e JAR de homologacao.");
        foreach (var arquivo in config)
            if (!Path.IsPathRooted(arquivo) || !File.Exists(arquivo))
                throw new InvalidOperationException("Dependencia de homologacao ausente.");

        var raiz = Path.Combine(pasta, "copias");
        var auxiliar = Path.Combine(raiz, "sd-ivb-vendas-servico", "auxiliar_teste.fdb");
        var script = Path.Combine(pasta, "docs", "integracao_firebird", "armazem",
                                  "integracao_superdunga", "executar_ivb_homologacao.py");
        if (!File.Exists(auxiliar) || !File.Exists(script))
            throw new InvalidOperationException("Copia ou executor de homologacao ausente.");
        var parametros = "-B " + Argumento(script) + " --modo continuo --php " + Argumento(config[1])
                         + " --dll " + Argumento(config[2]) + " --jar " + Argumento(config[3])
                         + " --auxiliar " + Argumento(auxiliar);
        var inicio = new ProcessStartInfo(config[0], parametros) {
            WorkingDirectory = pasta, UseShellExecute = false, CreateNoWindow = true,
            RedirectStandardInput = true, RedirectStandardOutput = true, RedirectStandardError = true
        };
        inicio.EnvironmentVariables["TEMP"] = raiz;
        inicio.EnvironmentVariables["TMP"] = raiz;
        inicio.EnvironmentVariables["PYTHONPATH"] = Path.Combine(pasta, "python-deps");
        executor = new Process { StartInfo = inicio };
        executor.OutputDataReceived += delegate(object sender, DataReceivedEventArgs e) { Log(e.Data); };
        executor.ErrorDataReceived += delegate(object sender, DataReceivedEventArgs e) { Log(e.Data); };
        executor.Exited += delegate(object sender, EventArgs e) {
            if (!parando) {
                var encerrado = (Process)sender;
                encerrado.WaitForExit();
                Log("Executor de homologacao terminou: " + encerrado.ExitCode);
                Environment.Exit(encerrado.ExitCode == 0 ? 0 : 1);
            }
        };
        if (!executor.Start()) throw new InvalidOperationException("Nao foi possivel iniciar o executor de homologacao.");
        executor.StandardInput.Close();
        executor.BeginOutputReadLine();
        executor.BeginErrorReadLine();
        executor.EnableRaisingEvents = true;
    }

    protected override void OnStop()
    {
        parando = true;
        if (executor == null) return;
        try {
            if (!executor.HasExited) executor.Kill();
            executor.WaitForExit(5000);
        } finally { executor.Dispose(); }
    }

    protected override void OnShutdown() { OnStop(); }

    private static void Main(string[] args)
    {
        using (var servico = new ServicoHomologacaoIVB()) {
            if (args.Length == 1 && args[0] == "--console") {
                servico.OnStart(new string[0]);
                try { Console.ReadLine(); }
                finally { servico.OnStop(); }
            } else {
                Run(servico);
            }
        }
    }
}
