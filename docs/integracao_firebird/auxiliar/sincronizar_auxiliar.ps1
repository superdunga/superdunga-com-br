param(
    [ValidateSet('armazem', 'emporio')]
    [string]$Source = 'armazem',
    [ValidateSet('Completa', 'Incremental')]
    [string]$Mode = 'Completa',
    [string]$Database = 'C:\Administrativo\Data\ESTOQUE.FDB',
    [string]$Client = 'C:\Program Files\Firebird\Firebird_4_0\fbclient.dll',
    [string]$Python = '',
    [ValidateSet('', '1', '6')]
    [string]$FirebirdCompany = '',
    [ValidateSet('est026_auxiliar', 'est007_auxiliar', 'est008_auxiliar', 'est027_auxiliar', 'cr001_auxiliar', 'bnc001_auxiliar')]
    [string[]]$Tables = @('est026_auxiliar', 'est007_auxiliar')
)

$ErrorActionPreference = 'Stop'
$mutex = [System.Threading.Mutex]::new($false, "Local\SuperDungaAuxiliarSync_$Source")
$acquired = $false
$logDir = Join-Path $env:APPDATA 'SuperDungaAuxiliar\logs'
$log = Join-Path $logDir ('sync-' + (Get-Date -Format 'yyyy-MM-dd') + '.log')

try {
    if ($Mode -eq 'Incremental' -and @($Tables | Where-Object { $_ -notin @('est026_auxiliar', 'est007_auxiliar') }).Count) {
        throw 'As novas tabelas auxiliares aceitam somente carga completa nesta etapa.'
    }
    try {
        $wait = if ($Mode -eq 'Completa') { 300000 } else { 0 }
        $acquired = $mutex.WaitOne($wait)
    } catch [System.Threading.AbandonedMutexException] {
        $acquired = $true
    }
    if (-not $acquired) {
        if ($Mode -eq 'Incremental') {
            Write-Output 'Incremental ignorada: sincronizacao completa em andamento.'
            exit 0
        }
        throw 'Outra sincronizacao auxiliar esta em andamento ha mais de cinco minutos.'
    }

    New-Item -ItemType Directory -Path $logDir -Force | Out-Null
    $python = $Python
    if (-not $python) {
        $python = (Get-ItemProperty 'HKCU:\SOFTWARE\Python\PythonCore\3.13\InstallPath' -ErrorAction SilentlyContinue).ExecutablePath
    }
    $script = Join-Path $PSScriptRoot 'est007_api.py'
    if (-not $python -or -not (Test-Path -LiteralPath $python) -or -not (Test-Path -LiteralPath $script)) {
        throw 'Python ou est007_api.py nao encontrado.'
    }

    $store = Join-Path $env:APPDATA 'SuperDungaAuxiliar'
    $firebirdCredential = Import-Clixml (Join-Path $store 'firebird-credencial.xml')
    $syncToken = Import-Clixml (Join-Path $store "$Source-sync-token.xml")
    $env:AUXILIAR_SOURCE = $Source
    $env:AUXILIAR_FIREBIRD_DSN = $Database
    $env:AUXILIAR_FIREBIRD_CLIENT = $Client
    $env:AUXILIAR_FIREBIRD_USER = $firebirdCredential.UserName
    $env:AUXILIAR_FIREBIRD_PASSWORD = $firebirdCredential.GetNetworkCredential().Password
    $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($syncToken)
    try {
        $env:AUXILIAR_SYNC_TOKEN = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)
    } finally {
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr)
    }

    "$(Get-Date -Format s) Inicio: $Source $Mode" | Tee-Object -FilePath $log -Append
    foreach ($table in $Tables) {
        $operation = if ($Mode -eq 'Incremental') { '--incremental-table' } else { '--sync-table' }
        $arguments = @('-u', $script, $operation, $table, '--page-size', '50')
        if ($FirebirdCompany) { $arguments += @('--company', $FirebirdCompany) }
        $ErrorActionPreference = 'Continue'
        try {
            & $python @arguments 2>&1 |
                Tee-Object -FilePath $log -Append
        } finally {
            $ErrorActionPreference = 'Stop'
        }
        if ($LASTEXITCODE -ne 0) {
            throw "Falha na sincronizacao de $table (codigo $LASTEXITCODE)."
        }
    }
    "$(Get-Date -Format s) Concluido: $Source $Mode" | Tee-Object -FilePath $log -Append
} catch {
    if (Test-Path -LiteralPath $logDir) {
        "$(Get-Date -Format s) ERRO: $($_.Exception.Message)" | Tee-Object -FilePath $log -Append
    }
    exit 1
} finally {
    Remove-Item Env:\AUXILIAR_SYNC_TOKEN, Env:\AUXILIAR_FIREBIRD_PASSWORD -ErrorAction SilentlyContinue
    if ($acquired) { $mutex.ReleaseMutex() }
    $mutex.Dispose()
}
