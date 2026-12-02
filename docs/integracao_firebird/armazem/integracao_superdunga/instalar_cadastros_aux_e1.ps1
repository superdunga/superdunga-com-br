$ErrorActionPreference = 'Stop'
if ($env:COMPUTERNAME -ne 'CAIXA02') { throw 'Pacote exclusivo do CAIXA02.' }
$nome = 'SuperDungaIVBCadastrosE1Aux'
$destino = Join-Path $env:ProgramFiles $nome
if ((Get-Service $nome -ErrorAction SilentlyContinue) -or (Test-Path -LiteralPath $destino)) {
    throw 'Instalacao existente. Nenhum arquivo substituido.'
}
$lista = Import-Csv -LiteralPath (Join-Path $PSScriptRoot 'manifest.csv')
foreach ($item in $lista) {
    if ($item.Name -notmatch '^[a-zA-Z0-9_]+\.(py|exe)$' -or
        (Get-FileHash -LiteralPath (Join-Path $PSScriptRoot $item.Name)).Hash -ne $item.Hash) {
        throw 'Pacote invalido.'
    }
}
$null = New-Item -ItemType Directory -Path $destino
foreach ($item in $lista) { Copy-Item -LiteralPath (Join-Path $PSScriptRoot $item.Name) -Destination $destino }
$exe = Join-Path $destino 'ServicoCadastrosAuxIVB.exe'
& sc.exe create $nome binPath= ('"' + $exe + '"') start= demand obj= 'NT AUTHORITY\LocalService' DisplayName= 'SuperDunga - Cadastros E1 Auxiliar'
if ($LASTEXITCODE) { throw 'Falha no registro do servico.' }
Get-Service $nome | Select-Object Name, Status, StartType
