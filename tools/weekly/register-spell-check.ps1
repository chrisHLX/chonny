# Registers the weekly spell-data check in Task Scheduler (docs/automation.md, "The weekly spell-data
# update"). Wednesdays 10am; if the PC was off then, it runs at the next chance. Run it once, as the
# user who works in the repo (the task runs as that user, only while they are logged on, so it uses
# their git and ssh keys). Run again to replace it.
#
#   powershell -ExecutionPolicy Bypass -File tools\weekly\register-spell-check.ps1

$repo = (Resolve-Path "$PSScriptRoot\..\..").Path
$php = (Get-Command php -ErrorAction Stop).Source
$logDir = 'E:\MindCollector\spell-refresh'
New-Item -ItemType Directory -Force $logDir | Out-Null

$run = "cd /d `"$repo`" && `"$php`" -d memory_limit=2G artisan wow:weekly-spell-refresh > `"$logDir\last-run.log`" 2>&1"
$action = New-ScheduledTaskAction -Execute 'cmd.exe' -Argument "/c $run"
$trigger = New-ScheduledTaskTrigger -Weekly -DaysOfWeek Wednesday -At 10am
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Hours 3) -AllowStartIfOnBatteries
Register-ScheduledTask -TaskName 'MindCollector weekly spell check' -Action $action -Trigger $trigger -Settings $settings `
    -Description 'wow:weekly-spell-refresh: SimC spell data, import, checks, commit, deploy; the server emails the result.' -Force |
    Select-Object TaskName, State
