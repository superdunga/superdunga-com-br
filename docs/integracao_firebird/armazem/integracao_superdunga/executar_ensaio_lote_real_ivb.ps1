param(
    [Parameter(Mandatory = $true)][string]$BackupPrincipal,
    [Parameter(Mandatory = $true)][string]$BackupAuxiliar,
    [Parameter(Mandatory = $true)][string]$Ate,
    [string]$PastaFirebird,
    [string]$Python
)

$ErrorActionPreference = 'Stop'
$null = [datetime]::ParseExact($Ate, 'yyyy-MM-dd', [Globalization.CultureInfo]::InvariantCulture)
$fontes = @($BackupPrincipal, $BackupAuxiliar) | ForEach-Object {
    $file = Get-Item -LiteralPath $_
    if ($file.PSIsContainer -or $file.Extension -ine '.fbk' -or $file.Length -eq 0 -or
        $file.FullName -notmatch '^[A-Za-z]:\\') {
        throw 'O ensaio aceita somente backups .fbk em disco local.'
    }
    $file
}
if ($fontes[0].FullName -ieq $fontes[1].FullName -or
    $fontes[0].Name -ine 'ESTOQUE-principal.fbk' -or $fontes[1].Name -ine 'ESTOQUE-auxiliar.fbk') {
    throw 'Identifique corretamente os backups principal e auxiliar.'
}
if (!$PastaFirebird) {
    $instalacoes = @(Get-ChildItem "$env:ProgramFiles\Firebird\*\gbak.exe",
        "$env:ProgramFiles\Firebird\*\bin\gbak.exe" -ErrorAction SilentlyContinue |
        Select-Object -ExpandProperty DirectoryName -Unique)
    if ($instalacoes.Count -ne 1) { throw 'Informe -PastaFirebird com a pasta do Firebird 4 correto.' }
    $PastaFirebird = $instalacoes[0]
}
$gbak = (Get-Item -LiteralPath (Join-Path $PastaFirebird 'gbak.exe')).FullName
$dll = (Get-Item -LiteralPath (Join-Path $PastaFirebird 'fbclient.dll')).FullName
if (!$Python) {
    $Python = Join-Path $env:LOCALAPPDATA 'Programs\Python\Python314\python.exe'
    if (!(Test-Path -LiteralPath $Python -PathType Leaf)) {
        $Python = py -3 -c 'import sys; print(sys.executable)'
    }
}
$Python = (Get-Item -LiteralPath $Python).FullName
$disco = [IO.DriveInfo]::new([IO.Path]::GetPathRoot($env:TEMP))
if ($disco.AvailableFreeSpace -lt (3 * ($fontes[0].Length + $fontes[1].Length) + 2GB)) {
    throw 'Espaco insuficiente para restaurar e ensaiar as duas copias.'
}
$pasta = Join-Path $env:TEMP ('sd-ivb-vendas-ensaio-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $pasta | Out-Null
$destinos = @('principal_teste.fdb', 'auxiliar_teste.fdb')
$anteriorUsuario = $env:ISC_USER
$anteriorSenha = $env:ISC_PASSWORD
$anteriorPython = $env:PYTHONPATH
try {
    $env:ISC_USER = 'SYSDBA'
    $env:ISC_PASSWORD = [Text.Encoding]::ASCII.GetString([Convert]::FromBase64String('bWFzdGVya2V5'))
    for ($i = 0; $i -lt 2; $i++) {
        $destino = Join-Path $pasta $destinos[$i]
        if (Test-Path -LiteralPath $destino) { throw 'O destino do ensaio ja existe.' }
        Write-Host "Restaurando copia: $destino"
        & $gbak -c -kill -mode read_write -v -y (Join-Path $pasta "restauracao-$i.log") $fontes[$i].FullName $destino
        if ($LASTEXITCODE -ne 0 -or !(Test-Path -LiteralPath $destino -PathType Leaf)) {
            throw "Restauracao de teste falhou. Logs: $pasta"
        }
    }
    Write-Host "Executando somente nas copias em: $pasta"
    $env:PYTHONPATH = Join-Path $PSScriptRoot 'python-deps'
    & $Python -B (Join-Path $PSScriptRoot 'ensaiar_lote_real_ivb.py') $pasta `
        (Join-Path $PSScriptRoot 'IVB_NFCE.jar') (Join-Path $PSScriptRoot 'perfil-ensaio.json') $Ate $dll
    if ($LASTEXITCODE -ne 0) { throw "Ensaio nao concluido. Preserve as previas e os logs em: $pasta" }
} finally {
    $env:ISC_USER = $anteriorUsuario
    $env:ISC_PASSWORD = $anteriorSenha
    $env:PYTHONPATH = $anteriorPython
}
