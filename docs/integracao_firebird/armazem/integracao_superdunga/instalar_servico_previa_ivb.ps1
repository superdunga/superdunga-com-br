[CmdletBinding()]
param(
    [string]$TokenPath = (Join-Path $env:USERPROFILE 'Downloads\IVB-Agente-Armazem\token_agente.txt')
)

$ErrorActionPreference = 'Stop'
$nome = 'SuperDungaIVBPrevia'
$identidade = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = [Security.Principal.WindowsPrincipal]::new($identidade)
if ($env:USERNAME -ine 'armuser03' -or
    -not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Execute no Armazem, no Windows PowerShell elevado da conta armuser03.'
}
if (Get-Service -Name $nome -ErrorAction SilentlyContinue) {
    throw 'O servico IVB ja existe. Nenhum servico existente sera alterado.'
}
if (Get-CimInstance Win32_Process -Filter "Name='python.exe'" |
    Where-Object { $_.CommandLine -match 'agente_previa_ivb\.py' }) {
    throw 'O agente ja esta rodando. Encerre a instancia manual antes de instalar o servico.'
}

$python = Join-Path $env:LOCALAPPDATA 'Programs\Python\Python314\python.exe'
$csc = Join-Path $env:windir 'Microsoft.NET\Framework64\v4.0.30319\csc.exe'
$codigo = Join-Path $PSScriptRoot 'ServicoPreviaIVB.cs'
$agente = Join-Path $PSScriptRoot 'agente_previa_ivb.py'
$dependencias = @($python, $csc, $codigo, $agente, $TokenPath,
    'C:\xampp\htdocs\firebird_teste.py',
    'C:\integracao_superdunga\gerar_previa_cadastros_ivb.py',
    'C:\integracao_superdunga\consultar_estoque_ivb_auxiliar.py')
foreach ($arquivo in $dependencias) {
    if (-not (Test-Path -LiteralPath $arquivo -PathType Leaf)) {
        throw "Dependencia nao encontrada: $arquivo"
    }
}
& $python -B -c 'import fdb, requests, flask'
if ($LASTEXITCODE -ne 0) { throw 'Dependencias Python nao disponiveis.' }

$token = (Get-Content -Raw -LiteralPath $TokenPath).Trim()
if ($token -cnotmatch '^[0-9a-f]{64}$') { throw 'Token do agente invalido.' }
$windows = Get-Credential -UserName $identidade.Name -Message 'Senha da conta do Windows que executara o servico IVB'
if (-not $windows -or $windows.UserName -ine $identidade.Name) {
    throw 'Use a mesma conta do Windows que esta instalando o servico.'
}
$firebird = Read-Host 'Senha do Firebird auxiliar (SYSDBA)' -AsSecureString
if ($firebird.Length -eq 0) { throw 'A senha do Firebird auxiliar nao foi informada.' }

$pasta = Join-Path $env:ProgramData 'SuperDunga-IVB-Previa'
if (Test-Path -LiteralPath $pasta) { throw "Pasta do servico ja existe: $pasta" }

Add-Type -AssemblyName System.Security
function Salvar-Segredo([string]$Caminho, [string]$Valor) {
    $bytes = [Text.Encoding]::UTF8.GetBytes($Valor)
    try {
        $protegido = [Security.Cryptography.ProtectedData]::Protect(
            $bytes, $null, [Security.Cryptography.DataProtectionScope]::CurrentUser
        )
        [IO.File]::WriteAllBytes($Caminho, $protegido)
    } finally {
        [Array]::Clear($bytes, 0, $bytes.Length)
    }
}

New-Item -ItemType Directory -Path $pasta | Out-Null
$acl = Get-Acl -LiteralPath $pasta
$acl.SetAccessRuleProtection($true, $false)
$sids = @($identidade.User.Value, 'S-1-5-18', 'S-1-5-32-544') | Select-Object -Unique
foreach ($sid in $sids) {
    $regra = [Security.AccessControl.FileSystemAccessRule]::new(
        [Security.Principal.SecurityIdentifier]::new($sid), 'FullControl',
        'ContainerInherit,ObjectInherit', 'None', 'Allow'
    )
    $acl.AddAccessRule($regra)
}
Set-Acl -LiteralPath $pasta -AclObject $acl

$exe = Join-Path $pasta 'ServicoPreviaIVB.exe'
& $csc /nologo /target:exe /reference:System.ServiceProcess.dll /reference:System.Security.dll "/out:$exe" $codigo
if ($LASTEXITCODE -ne 0) { throw 'Falhou a compilacao do servico.' }
Copy-Item -LiteralPath $agente -Destination $pasta
Salvar-Segredo (Join-Path $pasta 'token.dpapi') $token
$senha = [pscredential]::new('SYSDBA', $firebird)
Salvar-Segredo (Join-Path $pasta 'firebird.dpapi') $senha.GetNetworkCredential().Password

New-Service -Name $nome -BinaryPathName ('"' + $exe + '"') -Credential $windows -StartupType Automatic `
    -DisplayName 'SuperDunga - Previa IVB Armazem' -Description 'Consulta de cadastros da empresa 1, somente leitura.' | Out-Null
& sc.exe failure $nome 'reset=' '86400' 'actions=' 'restart/10000/restart/30000/restart/60000'
if ($LASTEXITCODE -ne 0) { throw 'Servico criado, mas a recuperacao automatica nao foi configurada.' }
Start-Service -Name $nome
(Get-Service -Name $nome).WaitForStatus('Running', [TimeSpan]::FromSeconds(15))
$log = Join-Path $pasta 'agente.log'
Write-Host "Servico $nome iniciado. Log: $log"
