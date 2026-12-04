[CmdletBinding()]
param([Parameter(Mandatory)][ValidatePattern('^[0-9a-f]{7,40}$')][string]$Versao)

$ErrorActionPreference = 'Stop'
$nome = 'SuperDungaIVBVendasE1'
if ($env:COMPUTERNAME -ine 'SRVARM') { throw 'Atualizacao exclusiva do SRVARM.' }
$raiz = Join-Path $env:ProgramFiles $nome
$dados = Join-Path $env:ProgramData $nome
$python = Join-Path $raiz 'runtime\python.exe'
$exe = Join-Path $raiz 'ServicoVendasIVB.exe'
$backup = Join-Path $raiz "backup-previa-$Versao"
$esperados = @('agente_producao_ivb.py', 'consultar_substitutos_ivb.py', 'executar_vendas_producao_ivb.py',
    'gravar_documentos_producao_ivb.py', 'homologar_vendas_ivb.py', 'parametros_vendas_ivb.py', 'planejar_vendas_producao_ivb.py',
    'plano_cadastros_manual_ivb.py', 'servico_vendas_ivb.py')
$lista = @(Import-Csv -LiteralPath (Join-Path $PSScriptRoot 'manifest-previa.csv'))
if ($lista.Count -ne $esperados.Count -or (Compare-Object $esperados @($lista.Name))) {
    throw 'Manifesto fora do escopo de Vendas.'
}
if (Test-Path -LiteralPath $backup) { throw 'O backup desta versao ja existe.' }

function Hash($arquivo) { (Get-FileHash -LiteralPath $arquivo -Algorithm SHA256).Hash }
function VerificarOutbox {
    if (Test-Path -LiteralPath (Join-Path $dados 'fila\vendas-recibo.json')) {
        throw 'Ha recibo local pendente. Nada sera reenviado por este atualizador.'
    }
}

foreach ($item in $lista) {
    $arquivo = Join-Path $PSScriptRoot $item.Name
    if ((Hash $arquivo) -ne $item.Novo -or (Hash (Join-Path $raiz $item.Name)) -notin ($item.Anteriores -split ';')) {
        throw "Hash inesperado: $($item.Name)."
    }
    & $python -I -B -c 'import ast,pathlib,sys; p=pathlib.Path(sys.argv[1]); ast.parse(p.read_bytes(), filename=str(p))' $arquivo
    if ($LASTEXITCODE -ne 0) { throw "Python invalido: $($item.Name)." }
}
if ((Get-Service $nome).Status -ne 'Running' -or (Get-Service $nome).StartType -ne 'Manual') {
    throw 'Estado inicial do servico inesperado.'
}
VerificarOutbox
$null = New-Item -ItemType Directory -Path $backup
$trocados = [Collections.Generic.List[string]]::new()
try {
    Stop-Service -Name $nome
    if ((Get-Service $nome).Status -ne 'Stopped') { throw 'Servico nao parou.' }
    VerificarOutbox
    foreach ($item in $lista) {
        $destino = Join-Path $raiz $item.Name
        $temp = $destino + '.' + [guid]::NewGuid().ToString('N') + '.tmp'
        try {
            [IO.File]::Copy((Join-Path $PSScriptRoot $item.Name), $temp, $false)
            [IO.File]::Replace($temp, $destino, (Join-Path $backup $item.Name))
            $trocados.Add($item.Name)
            if ((Hash $destino) -ne $item.Novo) { throw "Copia invalida: $($item.Name)." }
        } finally {
            if ([IO.File]::Exists($temp)) { [IO.File]::Delete($temp) }
        }
    }
    & $exe --conferir
    if ($LASTEXITCODE -ne 0) { throw 'A conferencia em modo somente leitura falhou.' }
    Start-Service -Name $nome
    if ((Get-Service $nome).Status -ne 'Running') { throw 'Servico nao iniciou.' }
    "ATUALIZADO | $Versao | $nome | backup: $backup"
} catch {
    $falha = $_
    if ((Get-Service $nome).Status -eq 'Running' -and $trocados.Count -gt 0) { Stop-Service -Name $nome }
    foreach ($arquivo in $trocados) {
        [IO.File]::Copy((Join-Path $backup $arquivo), (Join-Path $raiz $arquivo), $true)
    }
    if ((Get-Service $nome).Status -eq 'Stopped') { Start-Service -Name $nome }
    throw $falha
}
