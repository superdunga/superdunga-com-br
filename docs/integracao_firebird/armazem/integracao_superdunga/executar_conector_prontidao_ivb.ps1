param(
    [Parameter(Mandatory = $true)][ValidateSet('principal', 'auxiliar')][string]$Lado,
    [Parameter(Mandatory = $true)][string]$Python,
    [string]$BibliotecaFirebird,
    [switch]$TokenPelaAreaDeTransferencia,
    [switch]$PreviaCadastros
)

$ErrorActionPreference = 'Stop'
$scriptConector = Join-Path $PSScriptRoot 'conector_prontidao_ivb.py'
foreach ($arquivo in @($Python, $scriptConector)) {
    if (!(Test-Path -LiteralPath $arquivo -PathType Leaf)) {
        throw 'Python ou conector nao encontrado.'
    }
}
if ($BibliotecaFirebird -and !(Test-Path -LiteralPath $BibliotecaFirebird -PathType Leaf)) {
    throw 'fbclient.dll nao encontrado.'
}
$nomeBanco = if ($Lado -eq 'principal') {
    if ($env:COMPUTERNAME -ine 'SRVARM') { throw 'Execute o conector principal no SRVARM.' }
    'C:\Adm_EmporioDunga\Data\ESTOQUE.FDB'
} else {
    if ($env:COMPUTERNAME -ieq 'SRVARM') { throw 'Execute o conector auxiliar na outra maquina.' }
    'C:\Administrativo\data\ESTOQUE.FDB'
}
if (!(Test-Path -LiteralPath $nomeBanco -PathType Leaf)) {
    throw 'O arquivo Firebird esperado nao foi encontrado nesta maquina.'
}
$usuario = if ($Lado -eq 'principal') { 'SD_IVB_ORIGEM_RO' } else { 'SD_IVB_AUX_RO' }
$variaveis = @('IVB_CONECTOR_USUARIO', 'IVB_CONECTOR_SENHA', 'IVB_CONECTOR_TOKEN', 'IVB_CONECTOR_PRONTIDAO',
    'IVB_CONECTOR_FBCLIENT', 'PYTHONPATH')
$anteriores = @{}
foreach ($nome in $variaveis) {
    $anteriores[$nome] = [Environment]::GetEnvironmentVariable($nome, 'Process')
}
$senha = $null
$token = $null
try {
    $senha = Read-Host "Senha Firebird da conta $usuario" -AsSecureString
    if (!$senha.Length) { throw 'Senha nao informada.' }
    if ($TokenPelaAreaDeTransferencia) {
        (Read-Host 'Copie o token no computador local, volte aqui e pressione Enter sem colar' -AsSecureString).Dispose()
        $valor = ([string](Get-Clipboard -Raw)).Trim()
    } else {
        $token = Read-Host "Token HTTPS do conector $Lado" -AsSecureString
        $valor = [pscredential]::new($Lado, $token).GetNetworkCredential().Password
    }
    if ($valor -cnotmatch '^[a-f0-9]{64}$') { throw 'Token nao informado ou invalido.' }
    if ($TokenPelaAreaDeTransferencia) { Set-Clipboard -Value 'IVB: token retirado da area de transferencia' }

    $env:IVB_CONECTOR_USUARIO = $usuario
    $env:IVB_CONECTOR_SENHA = [pscredential]::new($usuario, $senha).GetNetworkCredential().Password
    $env:IVB_CONECTOR_TOKEN = $valor
    $env:IVB_CONECTOR_PRONTIDAO = 'S'
    if ($BibliotecaFirebird) {
        $env:IVB_CONECTOR_FBCLIENT = (Resolve-Path -LiteralPath $BibliotecaFirebird).Path
    }
    $deps = Join-Path $PSScriptRoot 'python-deps'
    if (Test-Path -LiteralPath (Join-Path $deps 'fdb\__init__.py') -PathType Leaf) {
        $env:PYTHONPATH = $deps
    }
    $argumentos = @('-B', $scriptConector, $Lado.ToLowerInvariant())
    if ($PreviaCadastros) { $argumentos += '--previa-cadastros' }
    & $Python @argumentos
    if ($LASTEXITCODE -ne 0) { throw 'Teste do conector nao concluido.' }
} finally {
    foreach ($nome in $variaveis) {
        [Environment]::SetEnvironmentVariable($nome, $anteriores[$nome], 'Process')
    }
    if ($senha) { $senha.Dispose() }
    if ($token) { $token.Dispose() }
    $valor = $null
}
