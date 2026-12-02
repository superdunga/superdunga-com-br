# Coleta manual da previa de cadastros

Depois de o Master da empresa 1 abrir a previa na aba Cadastros, execute
o bloco abaixo no PowerShell de cada servidor. O ZIP deve estar em Downloads
e o comando so envia chaves das views da empresa 1. Nao executa o IVB
original, nao grava no Firebird e nao cria agendamentos.

```powershell
& {
    $ErrorActionPreference = 'Stop'
    $lado = if ($env:COMPUTERNAME -ieq 'SRVARM') { 'principal' } else { 'auxiliar' }
    $usuario = if ($lado -eq 'principal') { 'SD_IVB_ORIGEM_RO' } else { 'SD_IVB_AUX_RO' }
    $banco = if ($lado -eq 'principal') { 'C:\Adm_EmporioDunga\Data\ESTOQUE.FDB' } else { 'C:\Administrativo\Data\ESTOQUE.FDB' }
    if (!(Test-Path -LiteralPath $banco -PathType Leaf)) { throw 'Banco esperado nao encontrado neste servidor.' }
    $zip = Join-Path $env:USERPROFILE 'Downloads\IVB-Primeira-Previa-Cadastros.zip'
    $pasta = Join-Path $env:TEMP ('IVB-Previa-' + [guid]::NewGuid().ToString('N'))
    Expand-Archive -LiteralPath $zip -DestinationPath $pasta

    if ($lado -eq 'principal') {
        $python = "$env:LOCALAPPDATA\Programs\Python\Python314\python.exe"
    } else {
        $python = py -3 -c 'import sys; print(sys.executable)'
        if ($LASTEXITCODE -ne 0 -or !$python) { throw 'Python nao encontrado.' }
    }
    if (!(Test-Path -LiteralPath $python -PathType Leaf)) { throw 'Python nao encontrado.' }
    $dll = Get-ChildItem "$env:ProgramFiles\Firebird" -Filter fbclient.dll -File -Recurse -ErrorAction SilentlyContinue |
        Select-Object -First 1
    $nomes = 'PYTHONPATH','IVB_CONECTOR_FBCLIENT','IVB_CONECTOR_PRONTIDAO',
        'IVB_CONECTOR_USUARIO','IVB_CONECTOR_SENHA','IVB_CONECTOR_TOKEN'
    $anterior = @{}
    foreach ($nome in $nomes) { $anterior[$nome] = [Environment]::GetEnvironmentVariable($nome, 'Process') }
    $senha = Read-Host "Senha Firebird da conta $usuario" -AsSecureString
    try {
        (Read-Host "Copie o token de previa do $lado no computador local e pressione Enter aqui, sem colar" -AsSecureString).Dispose()
        $token = ([string](Get-Clipboard -Raw)).Trim()
        if ($token -cnotmatch '^[a-f0-9]{64}$') { throw 'O token da previa nao chegou.' }
        Set-Clipboard -Value 'IVB: token retirado da area de transferencia'
        $env:PYTHONPATH = Join-Path $pasta 'python-deps'
        if ($dll) { $env:IVB_CONECTOR_FBCLIENT = $dll.FullName }
        $env:IVB_CONECTOR_PRONTIDAO = 'S'
        $env:IVB_CONECTOR_USUARIO = $usuario
        $env:IVB_CONECTOR_SENHA = [pscredential]::new($usuario, $senha).GetNetworkCredential().Password
        $env:IVB_CONECTOR_TOKEN = $token
        & $python -B (Join-Path $pasta 'conector_prontidao_ivb.py') $lado --previa-cadastros
        if ($LASTEXITCODE -ne 0) { throw 'Previa nao confirmada.' }
    } finally {
        foreach ($nome in $nomes) { [Environment]::SetEnvironmentVariable($nome, $anterior[$nome], 'Process') }
        $senha.Dispose()
    }
}
```

Quando o servidor pedir o token, rode este bloco no PowerShell do seu
computador (fora da conexao remota). Digite o lado correspondente.

```powershell
$lado = (Read-Host 'Token de previa: principal ou auxiliar').Trim().ToLowerInvariant()
if ($lado -notin 'principal','auxiliar') { throw 'Lado invalido.' }
$arquivo = Join-Path $env:LOCALAPPDATA "SuperDunga-IVB-Previa-Cadastros\$lado.dpapi"
$seguro = (Get-Content -LiteralPath $arquivo -Raw).Trim() | ConvertTo-SecureString
try {
    Set-Clipboard -Value ([pscredential]::new($lado, $seguro).GetNetworkCredential().Password)
} finally { $seguro.Dispose() }
```

Volte ao servidor e pressione Enter sem colar. Repita para o outro lado.
Envie somente o resultado que contém lado, lote, quantidade de chaves e
somente leitura, nunca a senha ou o token. Os dois resultados devem
trazer o mesmo lote. No fim, atualize o resultado na aba Cadastros.
