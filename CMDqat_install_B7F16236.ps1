# CMDqat_install ———————————————————————————————————————————————————————————————————————————————— B7F16236@20261125:6.15
param(
  [string]$PhpScript = '',
  [string]$Account = ''
)

$ErrorActionPreference = 'Stop'
$taskName = 'CMDqatWorker'
$monitorName = 'CMDqatMonitor'

if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole(
    [Security.Principal.WindowsBuiltInRole]::Administrator)) {
  throw 'Eseguire questo setup da PowerShell come Amministratore.'
}

if ([string]::IsNullOrWhiteSpace($PhpScript)) {
  $files = @(Get-ChildItem -LiteralPath $PSScriptRoot -Filter 'CMDqat_*.php' -File |
    Where-Object { $_.Name -match '^CMDqat_[0-9A-F]{8}\.php$' })
  if ($files.Count -ne 1) { throw 'Specificare -PhpScript: atteso un solo file CMDqat_CRC.php.' }
  $PhpScript = $files[0].FullName
}
$PhpScript = (Resolve-Path -LiteralPath $PhpScript).Path
if ($PhpScript -notmatch 'CMDqat_[0-9A-F]{8}\.php$') { throw 'Sorgente CMDqat con CRC non valido.' }

$directory = Split-Path -Parent $PhpScript
$launcher = Join-Path $directory 'CMDqat.cmd'
if (-not (Test-Path -LiteralPath $launcher -PathType Leaf)) {
  throw ('Launcher CMDqat.cmd non trovato: ' + $launcher)
}
$launcherText = [IO.File]::ReadAllText($launcher)
$scriptName = Split-Path -Leaf $PhpScript
if (-not $launcherText.Contains($scriptName)) {
  throw 'CMDqat.cmd non richiama il sorgente PHP selezionato. Aggiornare prima il launcher.'
}
$found = Get-Command php.exe -CommandType Application -ErrorAction SilentlyContinue |
  Select-Object -First 1
if ($null -eq $found) { throw 'php.exe non trovato nel PATH: aggiornare le variabili di ambiente.' }
$cmdExe = Join-Path $env:SystemRoot 'System32\cmd.exe'
if (-not (Test-Path -LiteralPath $cmdExe -PathType Leaf)) { throw 'cmd.exe non trovato.' }
$taskArguments = '/d /c call "' + $launcher + '" --worker'
$monitorArguments = '/d /c call "' + $launcher + '" --monitor'

if ([string]::IsNullOrWhiteSpace($Account)) {
  $Account = [Security.Principal.WindowsIdentity]::GetCurrent().Name
}
Write-Host ('Account: ' + $Account)
Write-Host ('PHP PATH: ' + $found.Source + ' [risolto dinamicamente a ogni avvio]')
Write-Host ('CMDqat:   ' + $PhpScript)
Write-Host ('Launcher: ' + $launcher)
Write-Host 'Esecuzione senza login: il Task Scheduler conservera le credenziali dell account.'

$oldMonitor = Get-ScheduledTask -TaskName $monitorName -ErrorAction SilentlyContinue
if ($null -ne $oldMonitor -and $oldMonitor.State -eq 'Running') {
  throw 'CMDqatMonitor attivo: attendere la conclusione del controllo.'
}
$old = Get-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue
if ($null -ne $old) {
  if ($old.State -eq 'Running') { throw 'Task attivo: attendere la fine del worker prima di sostituire il task.' }
  $choice = Read-Host 'Il task esiste. Scrivere SOSTITUISCI per aggiornare'
  if ($choice -cne 'SOSTITUISCI') { throw 'Nessuna modifica.' }
}

$secure = Read-Host -Prompt 'Password account Windows per esecuzione senza login' -AsSecureString
$pointer = [IntPtr]::Zero
$plain = $null
try {
  $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
  $plain = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)
  if ([string]::IsNullOrEmpty($plain)) { throw 'Password vuota non supportata da questo setup.' }

  $action = New-ScheduledTaskAction -Execute $cmdExe -Argument $taskArguments -WorkingDirectory $directory
  $trigger = New-ScheduledTaskTrigger -AtStartup
  $settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit ([TimeSpan]::Zero) `
    -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries

  Register-ScheduledTask -TaskName $taskName -TaskPath '\' -Description 'CMDqat v6.15: worker on demand e al boot, senza login RDP' `
    -Action $action -Trigger $trigger -Settings $settings -User $Account -Password $plain -RunLevel Limited -Force | Out-Null
  $monitorAction = New-ScheduledTaskAction -Execute $cmdExe -Argument $monitorArguments -WorkingDirectory $directory
  $monitorTrigger = New-ScheduledTaskTrigger -Once -At ([datetime]::Today) `
    -RepetitionInterval ([TimeSpan]::FromMinutes(1)) -RepetitionDuration ([TimeSpan]::FromDays(3650))
  $monitorSettings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew `
    -ExecutionTimeLimit ([TimeSpan]::FromMinutes(1)) -StartWhenAvailable `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
  Register-ScheduledTask -TaskName $monitorName -TaskPath '\' -Description 'CMDqat v6.15: verifiche FILE ogni minuto' `
    -Action $monitorAction -Trigger $monitorTrigger -Settings $monitorSettings `
    -User $Account -Password $plain -RunLevel Limited -Force | Out-Null
}
finally {
  if ($pointer -ne [IntPtr]::Zero) { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer) }
  $plain = $null
  $secure = $null
}

$task = Get-ScheduledTask -TaskName $taskName -ErrorAction Stop
Write-Host ('Installato: ' + $task.TaskPath + $task.TaskName)
Write-Host ('LogonType: ' + $task.Principal.LogonType)
Write-Host ('MultipleInstances: ' + $task.Settings.MultipleInstances)
Write-Host 'Trigger: AtStartup; avvio extra tramite schtasks /Run /TN "\CMDqatWorker"'
Write-Host 'Il task esegue CMDqat.cmd con cmd.exe, PHP viene risolto dal PATH a ogni avvio.'
Write-Host 'Controllare il task con Utilita di pianificazione e provare prima un job innocuo.'
Write-Host 'Monitor: \CMDqatMonitor, ripetizione ogni minuto (monitor logici con cron individuale).'
