[CmdletBinding()]
param(
    [Parameter(Mandatory)][ValidateRange(2,999999999)][int]$Empresa,
    [Parameter(Mandatory)][ValidateSet('Vendas','Principal','Auxiliar')][string]$Componente
)

$ErrorActionPreference = 'Stop'
$nome = if ($Componente -eq 'Vendas') { "SuperDungaIVBVendasE$Empresa" } else { "SuperDungaIVBCadastrosE$Empresa$Componente" }
$raiz = Join-Path $env:ProgramFiles $nome
$estado = Join-Path $env:ProgramData $nome
if ((Get-Service $nome).Status -ne 'Stopped' -or (Test-Path "$estado\execucao-manual.habilitada")) {
    throw 'Valide antes de habilitar o componente.'
}
Add-Type -AssemblyName System.Security
function LerSegredo($chave) {
    $bytes = [Security.Cryptography.ProtectedData]::Unprotect(
        [IO.File]::ReadAllBytes((Join-Path $estado "secrets\$chave.dpapi")),$null,'LocalMachine')
    try { [Text.Encoding]::UTF8.GetString($bytes) } finally { [Array]::Clear($bytes,0,$bytes.Length) }
}
if ($Componente -eq 'Vendas') {
    & "$raiz\ServicoVendasIVB.exe" --conferir
    if ($LASTEXITCODE -ne 0) { throw 'A leitura dos bancos de vendas falhou.' }
    $token = LerSegredo TOKEN
    try {
        $url = "https://www.superdunga.com.br/modulos/fechamentodecaixa/ivb_producao_agente.php?acao=conferir_vendas&empresa=$Empresa"
        $r = Invoke-RestMethod -Uri $url -Method Post -ContentType 'application/json' -Body '{}' `
            -Headers @{'X-IVB-Producao-Token'=$token} -MaximumRedirection 0
        if ($r.ok -ne $true -or $r.empresa -ne $Empresa -or $r.fila_consultada -ne $false) {
            throw 'Resposta HTTPS de outra empresa ou fora do modo de validacao.'
        }
        $r | ConvertTo-Json -Compress
    } finally { $token = $null }
} else {
    $perfil = Get-Content -LiteralPath "$estado\perfil.json" -Raw | ConvertFrom-Json
    if ($perfil.EMPRESA -ne [string]$Empresa -or $perfil.LADO -ne $Componente.ToLowerInvariant() -or
        $perfil.COMPUTADOR -ine $env:COMPUTERNAME) { throw 'Perfil de outra instalacao.' }
    $envAntes = @{}
    try {
        $segredos = if ($Componente -eq 'Principal') { @('TOKEN','SENHA','SENHA_LEITURA') } else { @('TOKEN','SENHA') }
        foreach ($k in @($perfil.PSObject.Properties.Name) + $segredos) {
            $n = "IVB_CAD_$k"
            $envAntes[$n] = [Environment]::GetEnvironmentVariable($n,'Process')
            $valor = if ($k -in $segredos) { LerSegredo $k } else { $perfil.$k }
            [Environment]::SetEnvironmentVariable($n,$valor,'Process')
            $valor = $null
        }
        & "$raiz\runtime\python.exe" -E -s -B "$raiz\agente_cadastros_periodico.py" --conferir
        if ($LASTEXITCODE -ne 0) { throw 'Validacao de cadastros falhou.' }
    } finally {
        foreach ($n in $envAntes.Keys) { [Environment]::SetEnvironmentVariable($n,$envAntes[$n],'Process') }
    }
}
