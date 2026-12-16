# Registers the context check in Task Scheduler (docs/context.md, docs/automation.md): Blizzard's new posts
# read into data/context, committed and deployed. Mondays and Thursdays 9am, so never on the weekly spell
# check's Wednesday; if the PC was off then, it runs at the next chance. Run it once, as the user who works in
# the repo (the task runs as that user, only while they are logged on, so it uses their git, ssh keys and
# Claude Code sign-in). Run again to replace it.
#
#   powershell -ExecutionPolicy Bypass -File tools\weekly\register-context-check.ps1

$repo = (Resolve-Path "$PSScriptRoot\..\..").Path
$php = (Get-Command php -ErrorAction Stop).Source
$logDir = 'E:\MindCollector\context'
New-Item -ItemType Directory -Force $logDir | Out-Null

$run = "cd /d `"$repo`" && `"$php`" artisan context:refresh > `"$logDir\last-run.log`" 2>&1"
$action = New-ScheduledTaskAction -Execute 'cmd.exe' -Argument "/c $run"
$trigger = New-ScheduledTaskTrigger -Weekly -DaysOfWeek Monday, Thursday -At 9am
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Hours 2) -AllowStartIfOnBatteries
Register-ScheduledTask -TaskName 'MindCollector context check' -Action $action -Trigger $trigger -Settings $settings `
    -Description 'context:refresh: Blizzard posts read by claude -p into data/context, commit, deploy; the server emails the result.' -Force |
    Select-Object TaskName, State
