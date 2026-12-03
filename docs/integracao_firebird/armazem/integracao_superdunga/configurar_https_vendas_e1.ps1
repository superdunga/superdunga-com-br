[CmdletBinding()]
param([switch]$Conferir)

$ErrorActionPreference = 'Stop'
$nome = 'SuperDungaIVBVendasE1'
if ($env:COMPUTERNAME -ine 'SRVARM' -or (Get-Service $nome).Status -ne 'Stopped') {
    throw 'Execute no SRVARM com o servico de Vendas parado.'
}
$estado = Join-Path $env:ProgramData $nome
$segredos = Join-Path $estado 'secrets'
$token = Join-Path $segredos 'TOKEN.dpapi'
if (!(Test-Path -LiteralPath (Join-Path $estado 'perfil.json') -PathType Leaf) -or
    (Test-Path -LiteralPath (Join-Path $estado 'execucao-manual.habilitada'))) {
    throw 'Perfil ausente ou execucao manual habilitada.'
}
Add-Type -AssemblyName System.Security
if ($Conferir) {
    $bytes = [Security.Cryptography.ProtectedData]::Unprotect([IO.File]::ReadAllBytes($token), $null, 'LocalMachine')
    try {
        $valor = [Text.Encoding]::UTF8.GetString($bytes)
        if ($valor -cnotmatch '^[a-f0-9]{64}$') { throw 'Token invalido.' }
        $url = 'https://www.superdunga.com.br/modulos/fechamentodecaixa/ivb_producao_agente.php?acao=conferir_vendas&empresa=1'
        $resposta = Invoke-WebRequest -Uri $url -Method Post -ContentType 'application/json' -Body '{}' `
            -Headers @{'X-IVB-Producao-Token'=$valor} -UseBasicParsing -MaximumRedirection 0 -TimeoutSec 15
        $corpo = $resposta.Content | ConvertFrom-Json
        if ($resposta.StatusCode -ne 200 -or $corpo.ok -ne $true -or $corpo.empresa -ne 1 -or $corpo.fila_consultada -ne $false) {
            throw 'Resposta inesperada da checagem HTTPS.'
        }
        'HTTPS de Vendas conferido; nenhuma fila consultada.'
    } finally { $valor = $null; [Array]::Clear($bytes,0,$bytes.Length) }
    return
}

if (Test-Path -LiteralPath $token) { throw 'Token ja existe; nada foi substituido.' }
if ((Read-Host 'Para criar o token exclusivo de Vendas no SRVARM, digite CRIAR TOKEN E1') -cne 'CRIAR TOKEN E1') { return }
$rng = [Security.Cryptography.RandomNumberGenerator]::Create()
$sha = [Security.Cryptography.SHA256]::Create()
$aleatorios = New-Object byte[] 32
$bytes = $null
try {
    $rng.GetBytes($aleatorios)
    $bytes = [Text.Encoding]::UTF8.GetBytes([BitConverter]::ToString($aleatorios).Replace('-', '').ToLowerInvariant())
    $cifra = [Security.Cryptography.ProtectedData]::Protect($bytes, $null, 'LocalMachine')
    $arquivo = [IO.File]::Open($token,'CreateNew','Write','None')
    try { $arquivo.Write($cifra,0,$cifra.Length); $arquivo.Flush($true) } finally { $arquivo.Dispose() }
    'IVB_E1_VENDAS_TOKEN_SHA256=' + [BitConverter]::ToString($sha.ComputeHash($bytes)).Replace('-', '').ToLowerInvariant()
} finally {
    $rng.Dispose(); $sha.Dispose(); [Array]::Clear($aleatorios,0,$aleatorios.Length)
    if ($bytes) { [Array]::Clear($bytes,0,$bytes.Length) }
}
