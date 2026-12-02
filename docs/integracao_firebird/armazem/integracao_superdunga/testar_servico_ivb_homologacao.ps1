param(
    [string]$Pasta = $PSScriptRoot,
    [ValidateSet('automatico_desativado', 'concluido_em_homologacao', 'sem_vendas_pendentes')]
    [string]$SituacaoEsperada = 'concluido_em_homologacao'
)

$ErrorActionPreference = 'Stop'
$nome = 'SuperDungaIVBHomologacao'
$identidade = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = [Security.Principal.WindowsPrincipal]::new($identidade)
if (!$principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Abra o PowerShell como administrador para testar o servico temporario.'
}
$raiz = Get-Item -LiteralPath $Pasta
if (!$raiz.PSIsContainer -or $raiz.Name -notlike 'sd-ivb-servico-*' -or
    ($raiz.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
    throw 'Use uma pasta local de homologacao sd-ivb-servico-*.'
}
$exe = Join-Path $raiz.FullName 'ServicoHomologacaoIVB.exe'
$copias = Join-Path $raiz.FullName 'copias'
$log = Join-Path $raiz.FullName 'servico-homologacao.log'
$config = Join-Path $raiz.FullName 'servico-homologacao.paths'
if ((Get-Service -Name $nome -ErrorAction SilentlyContinue) -or (Test-Path -LiteralPath $log) -or
    !(Test-Path -LiteralPath $exe -PathType Leaf) -or !(Test-Path -LiteralPath $copias -PathType Container)) {
    throw 'O servico ja existe ou o pacote de teste nao e novo e completo.'
}
$dependencias = 'python\python.exe', 'php\php.exe', 'firebird\fbclient.dll', 'IVB_NFCE.jar' |
    ForEach-Object { Join-Path $raiz.FullName $_ }
foreach ($arquivo in $dependencias) {
    if (!(Test-Path -LiteralPath $arquivo -PathType Leaf)) { throw "Dependencia ausente: $arquivo." }
}

$criado = $false
try {
    $dependencias | Set-Content -LiteralPath $config -Encoding UTF8
    New-Item -ItemType File -Path $log | Out-Null
    & icacls.exe $raiz.FullName /grant '*S-1-5-19:(OI)(CI)(RX)' | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'Nao foi possivel dar leitura a conta LocalService.' }
    & icacls.exe $copias /grant '*S-1-5-19:(OI)(CI)(M)' | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'Nao foi possivel dar escrita nas copias isoladas.' }
    & icacls.exe $log /grant '*S-1-5-19:(M)' | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'Nao foi possivel dar escrita no log de homologacao.' }

    New-Service -Name $nome -BinaryPathName ('"{0}"' -f $exe) -StartupType Manual | Out-Null
    $criado = $true
    & sc.exe config $nome 'obj=' 'NT AUTHORITY\LocalService' | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'Nao foi possivel selecionar a conta LocalService.' }
    Start-Service -Name $nome
    $limite = (Get-Date).AddSeconds(45)
    $evento = $null
    while ((Get-Date) -lt $limite -and !$evento) {
        foreach ($linha in Get-Content -LiteralPath $log -ErrorAction SilentlyContinue) {
            if (!$linha.StartsWith('{')) { continue }
            $dados = $linha | ConvertFrom-Json
            if ($dados.situacao -eq $SituacaoEsperada -and $dados.gravacao_producao -eq $false) {
                $evento = $dados
                break
            }
        }
        if (!$evento) { Start-Sleep -Milliseconds 300 }
    }
    if (!$evento) { throw "Nenhum resultado esperado. Consulte $log." }
    $evento | ConvertTo-Json -Depth 16 -Compress
} finally {
    if ($criado) {
        try {
            if ((Get-Service -Name $nome).Status -ne 'Stopped') {
                Stop-Service -Name $nome -ErrorAction Stop
            }
        } finally {
            & sc.exe delete $nome | Out-Null
            if ($LASTEXITCODE -ne 0) { throw "Nao foi possivel remover o servico temporario $nome." }
        }
    }
}
