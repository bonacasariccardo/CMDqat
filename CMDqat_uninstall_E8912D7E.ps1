# CMDqat_uninstall ——————————————————————————————————————————————————————————————————————————————— E8912D7E@20261122:6.10
# CMDqat v6.10: rimuove esclusivamente l'attivita pianificata \CMDqatWorker.
# Non elimina cmdqat.que, i suoi file, gli output e i sorgenti.
$ErrorActionPreference = 'Stop'
$taskName = 'CMDqatWorker'
$monitorName = 'CMDqatMonitor'
$taskPath = '\'

if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole(
    [Security.Principal.WindowsBuiltInRole]::Administrator)) {
  throw 'Eseguire la disinstallazione da PowerShell come Amministratore.'
}

$task = Get-ScheduledTask -TaskName $taskName -TaskPath $taskPath -ErrorAction SilentlyContinue
$monitor = Get-ScheduledTask -TaskName $monitorName -TaskPath $taskPath -ErrorAction SilentlyContinue
if ($null -eq $task -and $null -eq $monitor) {
  Write-Host 'Attivita \CMDqatWorker non presente. Nessuna modifica necessaria.'
  exit 0
}

if (($null -ne $task -and $task.State -in @('Running','Queued')) -or `
    ($null -ne $monitor -and $monitor.State -in @('Running','Queued'))) {
  throw 'CMDqatWorker e attivo o in avvio. Attendere il completamento dei job prima di disinstallare.'
}

Write-Host ('Attivita da rimuovere: ' + $task.TaskPath + $task.TaskName)
Write-Host 'Verranno mantenuti database cmdqat.que, sorgenti, storico e file multimediali.'
$choice = Read-Host 'Scrivere RIMUOVI per confermare'
if ($choice -cne 'RIMUOVI') {
  Write-Host 'Operazione annullata. Nessuna modifica.'
  exit 0
}

if ($null -ne $task) { Unregister-ScheduledTask -TaskName $taskName -TaskPath $taskPath -Confirm:$false -ErrorAction Stop }
if ($null -ne $monitor) { Unregister-ScheduledTask -TaskName $monitorName -TaskPath $taskPath -Confirm:$false -ErrorAction Stop }
if ($null -ne (Get-ScheduledTask -TaskName $taskName -TaskPath $taskPath -ErrorAction SilentlyContinue) -or `
    $null -ne (Get-ScheduledTask -TaskName $monitorName -TaskPath $taskPath -ErrorAction SilentlyContinue)) {
  throw 'La cancellazione dell attivita non risulta completata.'
}
Write-Host 'Attivita \CMDqatWorker e CMDqatMonitor rimossi correttamente.'
Write-Host 'Database cmdqat.que, output e file CMDqat non modificati.'