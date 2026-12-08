[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
if ($env:COMPUTERNAME -ine 'SRVARM') { throw 'Instalador exclusivo do SRVARM.' }
$nome = 'SuperDungaIVBVendasE1'
$destino = Join-Path $env:ProgramFiles $nome
$estado = Join-Path $env:ProgramData $nome
$runtimeOrigem = Join-Path $env:ProgramFiles 'SuperDungaIVBCadastrosE1Principal\runtime'
if ((Get-Service $nome -ErrorAction SilentlyContinue) -or
    (Test-Path -LiteralPath $destino) -or (Test-Path -LiteralPath $estado)) {
    throw 'Instalacao ou pasta existente. Nada foi substituido.'
}
if (!(Test-Path -LiteralPath (Join-Path $runtimeOrigem 'python.exe') -PathType Leaf)) {
    throw 'Runtime Python aprovado nao encontrado.'
}
$lista = @(Import-Csv -LiteralPath (Join-Path $PSScriptRoot 'manifest.csv'))
$arquivos = @($lista | ForEach-Object { $_.Name })
if ($arquivos -notcontains 'ServicoVendasIVB.exe' -or $arquivos -notcontains 'servico_vendas_ivb.py' -or
    @($arquivos | Select-Object -Unique).Count -ne $arquivos.Count) {
    throw 'Manifesto incompleto ou duplicado.'
}
foreach ($item in $lista) {
    if ($item.Name -cnotmatch '^[A-Za-z0-9_]+\.(py|exe)$' -or
        (Get-FileHash -LiteralPath (Join-Path $PSScriptRoot $item.Name)).Hash -ne $item.Hash) {
        throw 'Pacote invalido.'
    }
}

$null = New-Item -ItemType Directory -Path $destino
foreach ($item in $lista) { Copy-Item -LiteralPath (Join-Path $PSScriptRoot $item.Name) -Destination $destino }
Copy-Item -LiteralPath $runtimeOrigem -Destination (Join-Path $destino 'runtime') -Recurse
$exe = Join-Path $destino 'ServicoVendasIVB.exe'
& sc.exe create $nome binPath= ('"' + $exe + '"') start= demand obj= 'NT AUTHORITY\LocalService' DisplayName= 'SuperDunga - IVB Vendas E1'
if ($LASTEXITCODE) { throw 'Falha ao registrar Vendas. Nao inicie o servico.' }
& sc.exe sidtype $nome unrestricted
if ($LASTEXITCODE) { throw 'Falha ao definir a identidade de acesso do servico.' }

$null = New-Item -ItemType Directory -Path $estado
$contaServico = [Security.Principal.NTAccount]::new('NT SERVICE', $nome)
$sid = $contaServico.Translate([Security.Principal.SecurityIdentifier]).Value
& icacls.exe $estado /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' ('*' + $sid + ':(OI)(CI)RX')
if ($LASTEXITCODE) { throw 'Falha ao proteger a pasta privada. Nao configure credenciais.' }
$segredos = Join-Path $estado 'secrets'
$fila = Join-Path $estado 'fila'
$null = New-Item -ItemType Directory -Path $segredos, $fila
& icacls.exe $fila /grant:r ('*' + $sid + ':(OI)(CI)M')
if ($LASTEXITCODE) { throw 'Falha ao configurar o diretorio da fila.' }
& sc.exe failure $nome reset= 86400 actions= restart/60000/restart/120000/restart/300000
if ($LASTEXITCODE) { throw 'Falha ao configurar a recuperacao do agente de Vendas.' }
& sc.exe config $nome start= delayed-auto
if ($LASTEXITCODE) { throw 'Falha ao configurar o inicio automatico do agente de Vendas.' }
Get-Service $nome | Select-Object Name, Status, StartType
