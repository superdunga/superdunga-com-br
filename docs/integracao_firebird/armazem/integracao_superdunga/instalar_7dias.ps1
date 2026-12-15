[CmdletBinding()]
param([switch]$Ativar)
$ErrorActionPreference = 'Stop'
$emporio = $env:COMPUTERNAME -eq 'SRVEMPORIODUNGA'
if (!$emporio -and $env:COMPUTERNAME -ne 'SRVARM') { throw 'Servidor incorreto.' }
$base = 'C:\integracao_superdunga'
$python = "$env:LOCALAPPDATA\Programs\Python\Python314\python.exe"
$nome = 'SuperDunga - Completa 7 dias Armazem E1'
$fb = 'C:\xampp\htdocs\firebird_teste.py'
if ($emporio) {
    $base = 'C:\Integracao_Emporio'
    $python = "$env:LOCALAPPDATA\Programs\Python\Python313\python.exe"
    $nome = 'SuperDunga - Completa 7 dias Emporio E4 E5'
    $fb = "$base\firebird_teste.py"
}
$script = Join-Path $base 'completa_7dias.py'
foreach ($arquivo in @($python, $script, "$base\janela7.json", "$base\sincronizar_estoque_calculado.py",$fb)) {
    if (!(Test-Path -LiteralPath $arquivo -PathType Leaf)) { throw "Arquivo ausente: $arquivo" }
}
if (Get-ScheduledTask -TaskName $nome -ErrorAction SilentlyContinue) { throw 'Tarefa ja existe.' }
$p = New-Object Security.Cryptography.CspParameters(24)
$p.KeyContainerName = if ($emporio) { 'SuperDunga-J7-Emporio' } else { 'SuperDunga-J7-E1' }
$p.Flags = [Security.Cryptography.CspProviderFlags]::UseNonExportableKey
$rsa = [Security.Cryptography.RSACryptoServiceProvider]::new(2048,$p)
try {
    $publica = $rsa.ExportParameters($false)
    if ($rsa.KeySize -ne 2048 -or [Convert]::ToBase64String($publica.Exponent) -ne 'AQAB') { throw 'Chave incorreta' }
    Write-Output ('J7_PUBLICA=' + [Convert]::ToBase64String($publica.Modulus))
} finally { $rsa.Dispose() }
if (!$Ativar) {
    & $python -B $script
} else {
    & $python -B $script --validar
}
if ($LASTEXITCODE -ne 0) { throw 'Validacao falhou. Tarefa nao criada.' }
if (!$Ativar) { Write-Output 'Simulacao finalizada. Tarefa nao criada.'; return }
$inicio = (Get-Date).Date.AddMinutes([math]::Floor((Get-Date).TimeOfDay.TotalMinutes / 5) * 5 + 2)
if ($inicio -le (Get-Date)) { $inicio = $inicio.AddMinutes(5) }
$gatilho = New-ScheduledTaskTrigger -Once -At $inicio -RepetitionInterval (New-TimeSpan -Minutes 5)
$opcoes = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 30)
$conta = New-ScheduledTaskPrincipal -UserId ([Security.Principal.WindowsIdentity]::GetCurrent().Name) -LogonType Interactive -RunLevel Limited
# pythonw evita abrir um console na sessao interativa.
$pythonw = Join-Path (Split-Path $python) 'pythonw.exe'
if (!(Test-Path -LiteralPath $pythonw)) { throw 'Python sem janela nao encontrado.' }
$acao = New-ScheduledTaskAction -Execute $pythonw -Argument "-B $script --aplicar" -WorkingDirectory $base
Register-ScheduledTask -TaskName $nome -Action $acao -Trigger $gatilho -Settings $opcoes -Principal $conta
