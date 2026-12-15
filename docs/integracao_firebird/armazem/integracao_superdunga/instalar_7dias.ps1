[CmdletBinding()]
param([switch]$Ativar)
$ErrorActionPreference = 'Stop'
if ($env:COMPUTERNAME -ne 'SRVARM') { throw 'Somente SRVARM.' }
$base = 'C:\integracao_superdunga'
$python = "$env:LOCALAPPDATA\Programs\Python\Python314\python.exe"
$nome = 'SuperDunga - Completa 7 dias Armazem E1'
$script = Join-Path $base 'completa_7dias.py'
foreach ($arquivo in @($python, $script, "$base\janela7.json", "$base\sincronizar_estoque_calculado.py",'C:\xampp\htdocs\firebird_teste.py')) {
    if (!(Test-Path -LiteralPath $arquivo -PathType Leaf)) { throw "Arquivo ausente: $arquivo" }
}
if (Get-ScheduledTask -TaskName $nome -ErrorAction SilentlyContinue) { throw 'Tarefa ja existe.' }
$credencial = "$env:LOCALAPPDATA\SuperDunga-J7.dpapi"
if (Test-Path -LiteralPath $credencial) {
    $seguro = (Get-Content -LiteralPath $credencial -Raw).Trim() | ConvertTo-SecureString
} else {
    $seguro = Read-Host 'Chave exclusiva da janela de sete dias' -AsSecureString
}
$env:SD_ARMAZEM_J7 = [pscredential]::new('janela7',$seguro).GetNetworkCredential().Password
if ($env:SD_ARMAZEM_J7 -cnotmatch '^[a-f0-9]{64}$') { throw 'Chave da rotina nao configurada para o usuario.' }
try {
    & $python -B $script --validar
    if ($LASTEXITCODE -ne 0) { throw 'Validacao falhou. Tarefa nao criada.' }
    if (!(Test-Path -LiteralPath $credencial)) {
        $seguro | ConvertFrom-SecureString | Set-Content -LiteralPath $credencial -Encoding ASCII
    }
} finally {
    $seguro.Dispose()
    Remove-Item Env:SD_ARMAZEM_J7
}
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
