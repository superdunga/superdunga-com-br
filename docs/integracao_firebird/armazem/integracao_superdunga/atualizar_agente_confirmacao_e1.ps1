# Update the file on disk only: the running principal may own a memory-only receipt.
[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
$servicos = @{ SRVARM = 'SuperDungaIVBCadastrosE1Principal'; CAIXA02 = 'SuperDungaIVBCadastrosE1Aux' }
$nome = $servicos[$env:COMPUTERNAME]
if (-not $nome) { throw 'Servidor fora do piloto E1.' }
$null = Get-Service -Name $nome -ErrorAction Stop
$pasta = Join-Path $env:ProgramFiles $nome
$agente = 'agente_cadastros_periodico.py'
$origem = Join-Path $PSScriptRoot $agente
$destino = Join-Path $pasta $agente
function Get-HashTexto([string]$Caminho) {
    $utf8 = [Text.UTF8Encoding]::new($false, $true)
    $bytes = $utf8.GetBytes([IO.File]::ReadAllText($Caminho, $utf8).Replace("`r`n", "`n"))
    $sha = [Security.Cryptography.SHA256]::Create()
    try { return ([BitConverter]::ToString($sha.ComputeHash($bytes))).Replace('-', '').ToLowerInvariant() }
    finally { $sha.Dispose() }
}
$novo = '9ae5728ab40ebae04222a8ff9fc8e1451cee99e1dfacb93f7c5c87528058ce5e'
$anteriores = @('84aaab1600a1a808775b6aef65fa317296d34d445385b1a0cef75ca461368ea8',
                '79a40b91b920e7df2f00ae9f19f5b32a6216b9c745b9601bb6e230edf49c1a9a')
if ((Get-HashTexto $origem) -ne $novo) { throw 'Hash do pacote divergente.' }
$atual = Get-HashTexto $destino
if ($atual -eq $novo) { Write-Output 'Versao em disco ja conferida. Servico intocado.'; return }
if ($atual -notin $anteriores) { throw 'Versao instalada desconhecida; nada alterado.' }
$sufixo = [Guid]::NewGuid().ToString('N')
$temp = Join-Path $pasta "$agente.$sufixo.tmp"
$backup = Join-Path $pasta "$agente.$sufixo.anterior"
try {
    [IO.File]::Copy($origem, $temp, $false)
    if ((Get-HashTexto $temp) -ne $novo -or (Get-HashTexto $destino) -ne $atual) {
        throw 'Arquivo mudou durante a preparacao. Nada substituido.'
    }
    [IO.File]::Replace($temp, $destino, $backup)
    if ((Get-HashTexto $destino) -ne $novo -or (Get-HashTexto $backup) -ne $atual) {
        throw 'Conferencia final falhou. Preserve o backup e nao reinicie o servico.'
    }
    Write-Output "Atualizado em disco: $nome. Backup: $backup. Nenhum servico reiniciado."
} finally {
    if ([IO.File]::Exists($temp)) { [IO.File]::Delete($temp) }
}
