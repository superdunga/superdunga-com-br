param(
    [Parameter(Mandatory = $true)][string]$Python,
    [Parameter(Mandatory = $true)][string]$Perfil,
    [ValidateSet('identificar', 'conferir')][string]$Acao = 'identificar',
    [string]$Fim,
    [string]$Jar
)

$ErrorActionPreference = 'Stop'
if ($env:COMPUTERNAME -ine 'SRVARM') { throw 'Execute somente no servidor SRVARM.' }
if ($Acao -eq 'conferir' -and (!$Fim -or !$Jar)) { throw 'Informe -Fim e -Jar para conferir.' }
$executor = Join-Path $PSScriptRoot 'executor_ivb_armazem.py'
foreach ($caminho in @($Python, $Perfil, $executor)) {
    if (!(Test-Path -LiteralPath $caminho -PathType Leaf)) { throw 'Python, perfil ou executor nao encontrado.' }
}
if ($Acao -eq 'conferir' -and !(Test-Path -LiteralPath $Jar -PathType Leaf)) { throw 'JAR nao encontrado.' }
$config = Get-Content -LiteralPath $Perfil -Raw | ConvertFrom-Json
if ($config.formato -cne 'superdunga-ivb-armazem-prontidao-v1' -or $config.empresa -ne 1 -or
    $config.gravacao_producao -cne $false -or $config.parametros.IntegraAuto -cne 'N') {
    throw 'Perfil fora do modo de prontidao da empresa 1.'
}

$credenciais = @{}
$anteriores = @{}
try {
    foreach ($lado in @('PRINCIPAL', 'AUXILIAR')) {
        $usuario = (Read-Host ('Usuario dedicado de leitura do Firebird ' + $lado)).Trim()
        if (!$usuario -or $usuario -ieq 'SYSDBA') { throw 'Use somente um usuario dedicado de leitura.' }
        $senha = Read-Host ('Senha de leitura do Firebird ' + $lado) -AsSecureString
        if (!$senha.Length) {
            $senha.Dispose()
            throw 'Senha nao informada.'
        }
        $credenciais[$lado] = [System.Management.Automation.PSCredential]::new($usuario, $senha)
    }
    foreach ($lado in $credenciais.Keys) {
        $prefixo = 'IVB_PRONTIDAO_' + $lado
        foreach ($sufixo in @('_USUARIO', '_SENHA')) {
            $chave = $prefixo + $sufixo
            $anteriores[$chave] = [Environment]::GetEnvironmentVariable($chave, 'Process')
        }
        [Environment]::SetEnvironmentVariable($prefixo + '_USUARIO', $credenciais[$lado].UserName, 'Process')
        [Environment]::SetEnvironmentVariable($prefixo + '_SENHA',
            $credenciais[$lado].GetNetworkCredential().Password, 'Process')
    }
    $anteriores['IVB_ARMAZEM_PRONTIDAO'] = $env:IVB_ARMAZEM_PRONTIDAO
    $env:IVB_ARMAZEM_PRONTIDAO = 'S'
    $argsExecutor = @('-B', $executor, $Acao, $Perfil)
    if ($Acao -eq 'conferir') { $argsExecutor += @('--fim', $Fim, '--jar', $Jar) }
    & $Python @argsExecutor
    if ($LASTEXITCODE -ne 0) { throw 'Conferencia nao concluida.' }
} finally {
    foreach ($chave in $anteriores.Keys) {
        [Environment]::SetEnvironmentVariable($chave, $anteriores[$chave], 'Process')
    }
    foreach ($credencial in $credenciais.Values) { $credencial.Password.Dispose() }
}
