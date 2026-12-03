[CmdletBinding()]
param([Parameter(Mandatory)][string]$Jar)

$ErrorActionPreference = 'Stop'
$nome = 'SuperDungaIVBVendasE1'
if ($env:COMPUTERNAME -ine 'SRVARM' -or (Get-Service $nome).Status -ne 'Stopped') {
    throw 'Execute somente no SRVARM com o servico de Vendas parado.'
}
if (!$env:IVB_ADMIN_FIREBIRD) { throw 'Autenticacao administrativa temporaria nao carregada.' }
$estado = Join-Path $env:ProgramData $nome
$instalacao = Join-Path $env:ProgramFiles $nome
$python = Join-Path $instalacao 'runtime\python.exe'
$dll = Join-Path $env:ProgramFiles 'Firebird\Firebird_4_0\fbclient.dll'
$perfil = Join-Path $estado 'perfil.json'
$perfis = @('PRINCIPAL_RO','PRINCIPAL_RW','AUXILIAR_RO','AUXILIAR_RW')
$segredos = Join-Path $estado 'secrets'
$artefato = Join-Path $estado 'IVB_NFCE.jar'
try {
    foreach ($p in @($python, $dll, $Jar)) {
        if (!(Test-Path -LiteralPath $p -PathType Leaf)) { throw "Arquivo ausente: $p" }
    }
    if ((Get-FileHash -LiteralPath $Jar -Algorithm SHA256).Hash -ne 'B1AFCFBC30C4498053927D4E6A01A7C916498C1EC3517820C4209A486C4A786F') {
        throw 'O JAR nao corresponde ao arquivo revisado.'
    }
    foreach ($p in @($perfil, $artefato, (Join-Path $estado 'execucao-manual.habilitada')) + @($perfis | ForEach-Object { Join-Path $segredos ($_.ToString()+'.dpapi') })) {
        if (Test-Path -LiteralPath $p) { throw "Estado existente; nada sera sobrescrito: $p" }
    }
    [IO.File]::Copy((Resolve-Path -LiteralPath $Jar).Path, $artefato, $false)
    Add-Type -AssemblyName System.Security
    $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        foreach ($chave in $perfis) {
            $aleatorios = New-Object byte[] 24
            $bytes = $null
            try {
                $rng.GetBytes($aleatorios)
                $valor = [BitConverter]::ToString($aleatorios).Replace('-', '').ToLowerInvariant()
                $bytes = [Text.Encoding]::UTF8.GetBytes($valor)
                $cifra = [Security.Cryptography.ProtectedData]::Protect($bytes, $null, 'LocalMachine')
                $p = Join-Path $segredos ($chave+'.dpapi')
                $out = [IO.File]::Open($p,'CreateNew','Write','None')
                try { $out.Write($cifra,0,$cifra.Length); $out.Flush($true) } finally { $out.Dispose() }
                [Environment]::SetEnvironmentVariable('IVB_VENDAS_'+$chave,$valor,'Process')
            } finally {
                $valor = $null
                [Array]::Clear($aleatorios,0,$aleatorios.Length)
                if ($bytes) { [Array]::Clear($bytes,0,$bytes.Length) }
            }
        }
    } finally { $rng.Dispose() }
    $helper = Join-Path $PSScriptRoot 'provisionar_contas_vendas_e1.py'
    & $python -E -s -B -c "import runpy,sys; sys.path.insert(0,sys.argv.pop(1)); runpy.run_path(sys.argv.pop(1), run_name='__main__')" $instalacao $helper aplicar $dll $artefato $perfil
    if ($LASTEXITCODE -ne 0) { throw 'Provisionamento nao confirmado. Preserve o estado e confira qual banco concluiu; nao repita.' }
    & (Join-Path $instalacao 'ServicoVendasIVB.exe') --conferir
    if ($LASTEXITCODE -ne 0) { throw 'Credenciais instaladas, mas a verificacao do servico nao passou. Nao inicie.' }
    Get-Service $nome | Select-Object Name,Status,StartType
} finally {
    foreach ($chave in $perfis) { [Environment]::SetEnvironmentVariable('IVB_VENDAS_'+$chave,$null,'Process') }
    [Environment]::SetEnvironmentVariable('IVB_ADMIN_FIREBIRD',$null,'Process')
}
