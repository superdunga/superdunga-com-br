$ErrorActionPreference='Stop'
if ($env:COMPUTERNAME -ne 'SRVARM' -or $env:USERNAME -ne 'armuser03') {throw 'Use armuser03 no SRVARM'}
$py=Join-Path $env:LOCALAPPDATA 'Programs\Python\Python314\python.exe'
$pacote=Join-Path $env:LOCALAPPDATA 'SuperDunga-Quitacao-E1\agente.pyz'
$nome='SuperDunga - Quitacao E1 Previa'
$dono=[Security.Principal.WindowsIdentity]::GetCurrent().Name
$argsPy='-B "'+$pacote+'"'
$atual=Get-ScheduledTask -TaskPath '\' | Where-Object TaskName -eq $nome
if ($atual -and ($atual.Actions.Count -ne 1 -or $atual.Actions.Execute -ne $py -or
    $atual.Actions.Arguments -ne $argsPy -or $atual.Principal.UserId -ne $dono -or
    $atual.Triggers.Repetition.Interval -ne 'PT10M' -or !$atual.Settings.Enabled)){
    throw 'Tarefa existente divergente; nada sobrescrito'
}
$p=New-Object Security.Cryptography.CspParameters(24)
$p.KeyContainerName='SuperDunga-Quitacao-Producao-E1'
$p.Flags=[Security.Cryptography.CspProviderFlags]::UseNonExportableKey
$r=[Security.Cryptography.RSACryptoServiceProvider]::new(3072,$p)
try {
    if ($r.KeySize -ne 3072 -or $r.CspKeyContainerInfo.Exportable) {throw 'Chave inadequada'}
    $r.PersistKeyInCsp=$true
    'PUBLICA_E1='+[Convert]::ToBase64String($r.ExportParameters($false).Modulus)
} finally { $r.Dispose() }
if (!$atual) {
    $acao=New-ScheduledTaskAction -Execute $py -Argument $argsPy
    $gatilho=New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 10)
    $usuario=New-ScheduledTaskPrincipal -UserId $dono -LogonType S4U -RunLevel Limited
    $config=New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 3)
    Register-ScheduledTask -TaskName $nome -TaskPath '\' -Action $acao -Trigger $gatilho -Principal $usuario -Settings $config | Out-Null
}
Get-ScheduledTask -TaskName $nome -TaskPath '\' | Select-Object TaskName,State
