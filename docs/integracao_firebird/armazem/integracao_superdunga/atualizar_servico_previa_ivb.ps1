[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
$nome = 'SuperDungaIVBPrevia'
$identidade = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = [Security.Principal.WindowsPrincipal]::new($identidade)
if ($env:USERNAME -ine 'armuser03' -or
    -not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Execute no Armazem principal, no PowerShell elevado da conta armuser03.'
}
$servico = Get-Service -Name $nome
if ($servico.Status -ne 'Running') {
    throw 'O servico de previa nao esta em execucao. Nenhum arquivo foi alterado.'
}

$pasta = Join-Path $env:ProgramData 'SuperDunga-IVB-Previa'
$python = Join-Path $env:LOCALAPPDATA 'Programs\Python\Python314\python.exe'
$arquivos = @(
    @{ Nome = 'agente_previa_ivb.py'; Destino = $pasta },
    @{ Nome = 'gerar_previa_cadastros_ivb.py'; Destino = 'C:\integracao_superdunga' }
)
foreach ($arquivo in $arquivos) {
    $arquivo.Fonte = Join-Path $PSScriptRoot $arquivo.Nome
    $arquivo.Instalado = Join-Path $arquivo.Destino $arquivo.Nome
    if (!(Test-Path -LiteralPath $arquivo.Fonte -PathType Leaf) -or
        !(Test-Path -LiteralPath $arquivo.Instalado -PathType Leaf)) {
        throw "Arquivo ausente: $($arquivo.Nome). Nenhum arquivo foi alterado."
    }
    & $python -B -c 'from pathlib import Path; import sys; p = Path(sys.argv[1]); compile(p.read_bytes(), str(p), sys.argv[2])' $arquivo.Fonte exec
    if ($LASTEXITCODE -ne 0) { throw "Script invalido: $($arquivo.Nome)." }
}
$backup = Join-Path $pasta ('backup-' + [Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $backup | Out-Null
foreach ($arquivo in $arquivos) {
    Copy-Item -LiteralPath $arquivo.Instalado -Destination $backup
}

Stop-Service -Name $nome
$servico.WaitForStatus('Stopped', [TimeSpan]::FromSeconds(20))
try {
    foreach ($arquivo in $arquivos) {
        Copy-Item -LiteralPath $arquivo.Fonte -Destination $arquivo.Instalado -Force
    }
    Start-Service -Name $nome
    $servico.WaitForStatus('Running', [TimeSpan]::FromSeconds(20))
} catch {
    $falha = $_
    Stop-Service -Name $nome -ErrorAction SilentlyContinue
    $servico.WaitForStatus('Stopped', [TimeSpan]::FromSeconds(20))
    foreach ($arquivo in $arquivos) {
        Copy-Item -LiteralPath (Join-Path $backup $arquivo.Nome) -Destination $arquivo.Instalado -Force
    }
    Start-Service -Name $nome
    $servico.WaitForStatus('Running', [TimeSpan]::FromSeconds(20))
    throw $falha
}
Write-Host "Servico reiniciado. Backup: $backup"
Write-Host 'Teste Gerar previa no SuperDunga para confirmar a comunicacao com o agente.'
