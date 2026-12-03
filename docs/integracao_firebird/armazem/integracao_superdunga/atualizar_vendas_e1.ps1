[CmdletBinding()]
param([Parameter(Mandatory)][string]$Versao)

$ErrorActionPreference = 'Stop'
$nome = 'SuperDungaIVBVendasE1'
if ($env:COMPUTERNAME -ine 'SRVARM' -or $Versao -cnotmatch '^[0-9a-f]{7,40}$') { throw 'Servidor ou versao invalida.' }
if (!$env:ISC_PASSWORD) { throw 'Autenticacao administrativa temporaria nao carregada.' }
$root = Join-Path $env:ProgramFiles $nome
$dados = Join-Path $env:ProgramData $nome
$bin = Join-Path $root 'ServicoVendasIVB.exe'
$registros = Join-Path $dados 'fila'
$isql = Join-Path $env:ProgramFiles 'Firebird\Firebird_4_0\isql.exe'
$dsn = '192.168.2.140/3050:C:\Administrativo\Data\ESTOQUE.FDB'
$backup = Join-Path $root ('backup-' + $Versao)
$perfil = Join-Path $dados 'perfil.json'
$sql = Join-Path $PSScriptRoot 'auxiliar.sql'
$lista = @(Import-Csv -LiteralPath (Join-Path $PSScriptRoot 'manifest.csv'))
$arquivos = @($lista | ForEach-Object { $_.Name })
if ($lista.Count -lt 1 -or $arquivos -notcontains 'servico_vendas_ivb.py' -or
    $lista.Count -ne @($arquivos | Select-Object -Unique).Count -or (Test-Path -LiteralPath $backup)) {
    throw 'Manifesto ou estado de atualizacao inesperado.'
}
if (!(Test-Path -LiteralPath $perfil -PathType Leaf) -or !(Test-Path -LiteralPath $isql -PathType Leaf) -or
    !(Test-Path -LiteralPath $registros -PathType Container) -or
    !(Test-Path -LiteralPath (Join-Path $dados 'execucao-manual.habilitada') -PathType Leaf)) {
    throw 'Pre-requisitos de Vendas ausentes.'
}
foreach ($item in $lista) {
    if ($item.Name -cnotmatch '^[A-Za-z0-9_]+\.py$' -or
        (Get-FileHash -LiteralPath (Join-Path $PSScriptRoot $item.Name)).Hash -ne $item.Novo -or
        (Get-FileHash -LiteralPath (Join-Path $root $item.Name)).Hash -ne $item.Anterior) {
        throw "Hash divergente: $($item.Name). Nada instalado."
    }
}
if ((Get-Service $nome).Status -ne 'Running' -or (Get-Service $nome).StartType -ne 'Manual') {
    throw 'Estado inicial do servico inesperado.'
}
function Confirmar-FilaLocal {
    if (Test-Path -LiteralPath (Join-Path $registros 'vendas-recibo.json')) { throw 'Ha recibo local para confirmar.' }
    $diario = Join-Path $registros 'vendas.sqlite'
    if (Test-Path -LiteralPath $diario) {
        $python = Join-Path $root 'runtime\python.exe'
        & $python -E -s -B -c "import pathlib,sqlite3,sys; c=sqlite3.connect(pathlib.Path(sys.argv[1]).as_uri()+'?mode=ro',uri=True); sys.exit(bool(c.execute('SELECT count(*) FROM vendas_manuais WHERE etapa != ?',('concluido',)).fetchone()[0]))" $diario
        if ($LASTEXITCODE -ne 0) { throw 'Diario local nao confirmado como livre.' }
    }
}
Confirmar-FilaLocal
Stop-Service -Name $nome
$trocados = New-Object 'System.Collections.Generic.List[string]'
try {
    if ((Get-Service $nome).Status -ne 'Stopped') { throw 'Servico nao parou.' }
    Confirmar-FilaLocal
    $null = New-Item -ItemType Directory -Path $backup
    $consulta = Join-Path $PSScriptRoot 'conferir-auxiliar.sql'
    $linhas = @(& $isql -q -b -user SYSDBA -ch UTF8 -i $consulta $dsn | ForEach-Object { $_.Trim() })
    if ($LASTEXITCODE -ne 0 -or $linhas -notcontains 'BANCO=C:\Administrativo\Data\ESTOQUE.FDB' -or $linhas -notcontains 'GRANT=1') {
        throw 'Identidade ou role do auxiliar nao conferiu.'
    }
    & $isql -q -b -user SYSDBA -ch UTF8 -i $sql $dsn
    if ($LASTEXITCODE -ne 0) { throw 'Alteracao da view recusada.' }
    foreach ($item in $lista) {
        $dest = Join-Path $root $item.Name
        $tmp = $dest + '.' + [guid]::NewGuid().ToString('N') + '.tmp'
        try {
            [IO.File]::Copy((Join-Path $PSScriptRoot $item.Name), $tmp, $false)
            [IO.File]::Replace($tmp, $dest, (Join-Path $backup $item.Name))
            $trocados.Add($item.Name)
            if ((Get-FileHash -LiteralPath $dest).Hash -ne $item.Novo) { throw "Conferencia falhou: $($item.Name)." }
        } finally { if ([IO.File]::Exists($tmp)) { [IO.File]::Delete($tmp) } }
    }
    & $bin --conferir
    if ($LASTEXITCODE -ne 0) { throw 'A verificacao de leitura do agente nao passou.' }
    Start-Service -Name $nome
    $s = Get-CimInstance Win32_Service -Filter "Name='$nome'"
    $worker = @(Get-CimInstance Win32_Process -Filter ('ParentProcessId='+$s.ProcessId) | Where-Object Name -eq 'python.exe')
    if ($s.State -ne 'Running' -or $s.StartMode -ne 'Manual' -or $worker.Count -ne 1) { throw 'Processo de vendas nao confirmado.' }
    "ATUALIZADO | $Versao | $($lista.Count) arquivos | servico manual | backup: $backup"
} catch {
    $falha = $_.Exception.Message
    if ((Get-Service $nome).Status -eq 'Running') { Stop-Service -Name $nome }
    foreach ($arquivo in $trocados) {
        [IO.File]::Copy((Join-Path $backup $arquivo), (Join-Path $root $arquivo), $true)
    }
    throw "Atualizacao nao confirmada. Codigo anterior preservado; mantenha o painel fechado. Motivo: $falha"
}
