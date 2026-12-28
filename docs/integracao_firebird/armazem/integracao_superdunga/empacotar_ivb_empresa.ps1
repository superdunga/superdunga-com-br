[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$Runtime,
    [Parameter(Mandatory)][string]$Saida
)

$ErrorActionPreference = 'Stop'
$Runtime = (Resolve-Path -LiteralPath $Runtime).Path
if (!(Test-Path -LiteralPath "$Runtime\python.exe" -PathType Leaf) -or
    !(Test-Path -LiteralPath "$Runtime\fdb\__init__.py" -PathType Leaf)) { throw 'Use o runtime x64 com fdb.' }
if (Test-Path -LiteralPath $Saida) { throw 'O pacote de destino ja existe.' }
$tmp = Join-Path $env:TEMP ('sd-ivb-pacote-' + [guid]::NewGuid())
$payload = Join-Path $tmp 'arquivos'
$null = New-Item -ItemType Directory -Path $payload
$arquivos = @(
    'conferencia_instalacao_ivb',
    'agente_cadastros_periodico','agente_producao_ivb','coletar_carga_ivb','compilar_carga_ivb',
    'consultar_estoque_ivb_auxiliar','consultar_substitutos_ivb','controle_lote_vendas_ivb','controle_producao_ivb',
    'executar_vendas_producao_ivb','gerar_previa_cadastros_ivb','gravar_cadastros_producao_ivb',
    'gravar_documentos_producao_ivb','homologar_cadastros_ivb','homologar_fluxo_ivb','homologar_vendas_ivb',
    'identificar_banco_ivb',
    'mapear_campos_ivb','mapear_vendas_ivb','montar_carga_ivb','parametros_entradas_ivb','parametros_vendas_ivb',
    'planejar_carga_ivb','planejar_reservas_ivb','planejar_vendas_producao_ivb','plano_cadastros_manual_ivb',
    'plano_documentos_manual_ivb','preparar_instalacao_ivb','preparar_permissoes_vendas_e1','preparar_venda_ivb',
    'servico_vendas_ivb','validar_lote_ivb_armazem'
)
foreach ($nome in $arquivos) { Copy-Item -LiteralPath (Join-Path $PSScriptRoot "$nome.py") -Destination $payload }
$csc = Join-Path $env:WINDIR 'Microsoft.NET\Framework64\v4.0.30319\csc.exe'
foreach ($nome in 'ServicoVendasIVB','ServicoCadastrosIVB') {
    & $csc /nologo /target:exe /platform:x64 /reference:System.ServiceProcess.dll /reference:System.Security.dll `
        /reference:System.Web.Extensions.dll "/out:$payload\$nome.exe" (Join-Path $PSScriptRoot "$nome.cs")
    if ($LASTEXITCODE -ne 0) { throw "Compilacao falhou: $nome." }
}
$destRuntime = Join-Path $payload 'runtime'
$null = New-Item -ItemType Directory -Path $destRuntime
Get-ChildItem -LiteralPath $Runtime -File | Where-Object Name -Match '^([A-Za-z0-9_.-]+\.(exe|dll|pyd|zip|_pth)|LICENSE\.txt)$' |
    Copy-Item -Destination $destRuntime
$null = New-Item -ItemType Directory -Path "$destRuntime\fdb"
Get-ChildItem -LiteralPath "$Runtime\fdb" -Filter '*.py' -File | Copy-Item -Destination "$destRuntime\fdb"
& "$destRuntime\python.exe" -E -s -B -c "import sys,fdb,sqlite3,ssl,struct; assert struct.calcsize('P')==8"
if ($LASTEXITCODE -ne 0) { throw 'Runtime empacotado invalido.' }
foreach ($nome in 'instalar_ivb_empresa.ps1','conferir_ivb_empresa.ps1','IVB_INSTALACAO_EMPRESA.md') {
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot $nome) -Destination $tmp
}
Get-ChildItem -LiteralPath $payload -Recurse -File | Sort-Object FullName | ForEach-Object {
    [pscustomobject]@{Name=$_.FullName.Substring($payload.Length+1).Replace('\','/'); Hash=(Get-FileHash -LiteralPath $_.FullName).Hash}
} | Export-Csv -LiteralPath "$tmp\manifest.csv" -NoTypeInformation
Compress-Archive -Path "$tmp\*" -DestinationPath $Saida
Get-FileHash -LiteralPath $Saida
