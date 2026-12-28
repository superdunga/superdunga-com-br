[CmdletBinding()]
param(
    [Parameter(Mandatory)][ValidateRange(2,999999999)][int]$Empresa,
    [Parameter(Mandatory)][ValidateSet('Vendas','Principal','Auxiliar')][string]$Componente,
    [Parameter(Mandatory)][string]$Preparado,
    [string]$FbClient
)

$ErrorActionPreference = 'Stop'
$Componente = (Get-Culture).TextInfo.ToTitleCase($Componente.ToLowerInvariant())
$admin = [Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
if (!$admin.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Abra o PowerShell administrativo.' }
$pre = (Resolve-Path -LiteralPath $Preparado).Path
$perfil = Get-Content -LiteralPath (Join-Path $pre 'perfil.json') -Raw | ConvertFrom-Json
if ($perfil.empresa -ne $Empresa) { throw 'Perfil de outra empresa.' }
if ($Componente -eq 'Vendas' -and $perfil.computador -ine $env:COMPUTERNAME) { throw 'Este perfil de vendas pertence a outro computador.' }
if (!$FbClient) { $FbClient = $perfil.fbclient }
$FbClient = (Resolve-Path -LiteralPath $FbClient).Path
if (!(Test-Path -LiteralPath $FbClient -PathType Leaf) -or [IO.Path]::GetExtension($FbClient) -ine '.dll') {
    throw 'Biblioteca Firebird invalida.'
}

$nome = if ($Componente -eq 'Vendas') { "SuperDungaIVBVendasE$Empresa" } else { "SuperDungaIVBCadastrosE$Empresa$Componente" }
$exeNome = if ($Componente -eq 'Vendas') { 'ServicoVendasIVB.exe' } else { 'ServicoCadastrosIVB.exe' }
$raiz = Join-Path $env:ProgramFiles $nome
$estado = Join-Path $env:ProgramData $nome
if ((Get-Service -Name $nome -ErrorAction SilentlyContinue) -or (Test-Path -LiteralPath $raiz) -or
    (Test-Path -LiteralPath $estado)) { throw 'Servico ou pasta existente. Nada foi substituido.' }
$pacote = Join-Path $PSScriptRoot 'arquivos'
$manifesto = @(Import-Csv -LiteralPath (Join-Path $PSScriptRoot 'manifest.csv'))
if ($manifesto.Name -notcontains $exeNome -or $manifesto.Name -notcontains 'runtime/python.exe' -or
    @($manifesto.Name | Select-Object -Unique).Count -ne $manifesto.Count) { throw 'Manifesto incompleto ou duplicado.' }
foreach ($f in $manifesto) {
    if ($f.Name -cnotmatch '^(?:runtime/)?(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+$' -or
        $f.Name -match '(^|/)\.\.?($|/)' -or
        (Get-FileHash -LiteralPath (Join-Path $pacote $f.Name)).Hash -ne $f.Hash) { throw 'Integridade do pacote invalida.' }
}
foreach ($mapa in 'mapa-cadastros.json','mapa-vendas.json') {
    if (!(Test-Path -LiteralPath (Join-Path $pre $mapa) -PathType Leaf)) { throw 'Mapas gerados nao encontrados.' }
}

Add-Type -AssemblyName System.Security
$usuarioSenha = [ordered]@{}
if ($Componente -eq 'Vendas') {
    $perfil.fbclient = $FbClient
    $usuarioSenha['PRINCIPAL_RO'] = $perfil.bancos.principal.usuario_leitura
    $usuarioSenha['PRINCIPAL_RW'] = $perfil.bancos.principal.usuario_escrita
    $usuarioSenha['AUXILIAR_RO'] = $perfil.bancos.auxiliar.usuario_leitura
    $usuarioSenha['AUXILIAR_RW'] = $perfil.bancos.auxiliar.usuario_escrita
    $hashVar = "IVB_E${Empresa}_VENDAS_TOKEN_SHA256"
} else {
    $lado = $Componente.ToLowerInvariant()
    $banco = $perfil.bancos.$lado
    $sufixo = if ($lado -eq 'principal') { 'P' } else { 'A' }
    $usuarioSenha['SENHA'] = "SD_IVB_E${Empresa}_${sufixo}_CRW"
    $usuLeitura = "SD_IVB_E${Empresa}_${sufixo}_CRO"
    if ($lado -eq 'principal') { $usuarioSenha['SENHA_LEITURA'] = $usuLeitura }
    $hashVar = "IVB_E${Empresa}_PRODUCAO_$($lado.ToUpperInvariant())_SHA256"
    $perfil = [ordered]@{
        EMPRESA=[string]$Empresa; LADO=$lado; COMPUTADOR=$env:COMPUTERNAME; FBCLIENT=$FbClient
        ORIGEM=[string]$perfil.bancos.principal.codigo_empresa; DESTINO=[string]$perfil.bancos.auxiliar.codigo_empresa
        DSN="$($banco.host)/3050:$($banco.caminho)"; CAMINHO=$banco.caminho; IDENTIDADE=$banco.identidade
        USUARIO=$usuarioSenha['SENHA']; USUARIO_LEITURA=$usuLeitura; MAPA=(Join-Path $raiz 'mapa-cadastros.json')
        TABELAS=($perfil.tabelas_cadastros -join ',')
        URL='https://www.superdunga.com.br/modulos/fechamentodecaixa/ivb_cadastros_executor.php'
    }
}

$segredos = @{}
$rng = [Security.Cryptography.RandomNumberGenerator]::Create()
$sha = [Security.Cryptography.SHA256]::Create()
$aleatorio = New-Object byte[] 32
$token = $null
try {
    foreach ($chave in $usuarioSenha.Keys) {
        $usr = $usuarioSenha[$chave]
        if ($usr -cnotmatch "^SD_IVB_E${Empresa}_[PA]_(VRO|VRW|CRO|CRW)$") { throw 'Conta fora do escopo da empresa.' }
        $seguro = Read-Host "Senha da conta restrita $usr" -AsSecureString
        try {
            if ($seguro.Length -eq 0) { throw 'Senha vazia.' }
            $bytes = [Text.Encoding]::UTF8.GetBytes([pscredential]::new($usr,$seguro).GetNetworkCredential().Password)
            try { $segredos[$chave] = [Security.Cryptography.ProtectedData]::Protect($bytes,$null,'LocalMachine') }
            finally { [Array]::Clear($bytes,0,$bytes.Length) }
        } finally { $seguro.Dispose() }
    }
    $rng.GetBytes($aleatorio)
    $token = [Text.Encoding]::ASCII.GetBytes([BitConverter]::ToString($aleatorio).Replace('-','').ToLowerInvariant())
    $hash = [BitConverter]::ToString($sha.ComputeHash($token)).Replace('-','').ToLowerInvariant()
    $segredos['TOKEN'] = [Security.Cryptography.ProtectedData]::Protect($token,$null,'LocalMachine')
} finally {
    if ($token) { [Array]::Clear($token,0,$token.Length) }
    [Array]::Clear($aleatorio,0,$aleatorio.Length)
    $rng.Dispose()
    $sha.Dispose()
}

if ($Componente -eq 'Principal') {
    if ($manifesto.Name -notcontains 'conferencia_instalacao_ivb.py') { throw 'Conferencia ausente no pacote.' }
    $conf = "$estado-Secrets"
    if (!(Test-Path -LiteralPath $conf)) {
        $null = New-Item -ItemType Directory -Path $conf
    }
    $pasta = Get-Item -LiteralPath $conf
    if (($pasta.Attributes -band [IO.FileAttributes]::ReparsePoint) -or
        (Get-Acl -LiteralPath $conf).GetOwner([Security.Principal.SecurityIdentifier]).Value -notin @(
            'S-1-5-32-544','S-1-5-18',[Security.Principal.WindowsIdentity]::GetCurrent().User.Value)) {
        throw 'Pasta de conferencia nao confiavel.'
    }
    & icacls.exe $conf /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F'
    if ($LASTEXITCODE) { throw 'Falha ao proteger a conferencia.' }
    & "$pacote\runtime\python.exe" -E -s -B "$pacote\conferencia_instalacao_ivb.py" $Empresa $pre $FbClient
    if ($LASTEXITCODE) { throw 'Falha na conferencia dos bancos. Servico nao registrado.' }
    $perfil['CONF_V1'] = 'S'
}

# Program Files code is read-only to the service. Only its own private queue is writable.
$null = New-Item -ItemType Directory -Path $raiz,$estado
& icacls.exe $estado /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F'
if ($LASTEXITCODE) { throw 'Nao foi possivel proteger a pasta de estado.' }
foreach ($f in $manifesto) {
    $destino = Join-Path $raiz $f.Name
    $null = New-Item -ItemType Directory -Path (Split-Path -Parent $destino) -Force
    Copy-Item -LiteralPath (Join-Path $pacote $f.Name) -Destination $destino
}
foreach ($mapa in 'mapa-cadastros.json','mapa-vendas.json') {
    Copy-Item -LiteralPath (Join-Path $pre $mapa) -Destination $raiz
}
$exe = Join-Path $raiz $exeNome
& sc.exe create $nome binPath= ('"' + $exe + '"') start= demand obj= 'NT AUTHORITY\LocalService'
if ($LASTEXITCODE) { throw 'Falha no registro. Nao inicie o servico.' }
& sc.exe sidtype $nome unrestricted
if ($LASTEXITCODE) { throw 'Falha no isolamento do servico.' }
$sid = [Security.Principal.NTAccount]::new('NT SERVICE',$nome).Translate([Security.Principal.SecurityIdentifier]).Value
if ($Componente -eq 'Principal') {
    & icacls.exe $conf /grant:r ('*' + $sid + ':(OI)(CI)RX')
    if ($LASTEXITCODE) { throw 'Falha ao conceder acesso a conferencia.' }
}
& icacls.exe $estado /grant:r ('*' + $sid + ':(OI)(CI)RX')
if ($LASTEXITCODE) { throw 'Falha ao conceder leitura ao servico.' }
$fila = Join-Path $estado 'fila'
$privado = Join-Path $estado 'secrets'
$null = New-Item -ItemType Directory -Path $fila,$privado
& icacls.exe $fila /grant:r ('*' + $sid + ':(OI)(CI)M')
if ($LASTEXITCODE) { throw 'Falha ao configurar a fila.' }
foreach ($k in $segredos.Keys) { [IO.File]::WriteAllBytes((Join-Path $privado "$k.dpapi"),$segredos[$k]) }
$perfil | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath (Join-Path $estado 'perfil.json') -Encoding UTF8
if ($Componente -eq 'Vendas') {
    & sc.exe failure $nome reset= 86400 actions= restart/60000/restart/120000/restart/300000
    if ($LASTEXITCODE) { throw 'Falha ao configurar a recuperacao do agente de Vendas.' }
    & sc.exe config $nome start= delayed-auto
    if ($LASTEXITCODE) { throw 'Falha ao configurar o inicio automatico do agente de Vendas.' }
}
Get-Service -Name $nome | Select-Object Name,Status,StartType
"$hashVar=$hash"
'Instalado sem iniciar. Valide e habilite separadamente.'
