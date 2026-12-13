param(
    [Parameter(Mandatory)]
    [ValidateSet('List', 'Update', 'Install', 'Start', 'Others')]
    [string]$Mode,
    [Parameter(Mandatory)]
    [string]$Config,
    [string]$Job,
    [ValidateSet('0', '1')]
    [string]$Enabled,
    [ValidateSet('keep', '1', '5', '15', '30', '60', 'daily', 'weekly')]
    [string]$Schedule = 'keep',
    [ValidatePattern('^(?:[01][0-9]|2[0-3]):[0-5][0-9]$')]
    [string]$At = '03:23',
    [string]$Php
)

# Gestione generica delle attivita' pianificate di un progetto. -Config = JSON base64 {prefix, root, jobs:[{id,script,arguments,frequency,time}]}.
$ErrorActionPreference = 'Stop'
$def = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($Config)) | ConvertFrom-Json
$taskPrefix = [string]$def.prefix
if ($taskPrefix -notmatch '^[A-Za-z0-9_-]+-$') { throw 'Invalid task prefix.' }
$root = [string]$def.root
$taskPath = '\'
$jobs = @{}
foreach ($j in @($def.jobs)) {
    if ([string]$j.id -notmatch '^[a-z0-9][a-z0-9_-]*$') { throw 'Invalid job id.' }
    $jobs[[string]$j.id] = $j
}

function New-ProjectTrigger([string]$Frequency, [string]$Time) {
    if ($Frequency -eq 'daily') {
        return New-ScheduledTaskTrigger -Daily -At ([datetime]::Today.Add([timespan]::ParseExact($Time, 'hh\:mm', $null)))
    }
    if ($Frequency -eq 'weekly') {
        return New-ScheduledTaskTrigger -Weekly -DaysOfWeek Monday -At ([datetime]::Today.Add([timespan]::ParseExact($Time, 'hh\:mm', $null)))
    }
    return New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes ([int]$Frequency))
}

if ($Mode -eq 'Others') {
    $rows = @(
        foreach ($task in Get-ScheduledTask) {
            if ($task.TaskPath -ne $taskPath -or $task.TaskName.StartsWith($taskPrefix, [StringComparison]::OrdinalIgnoreCase)) { continue }
            $info = Get-ScheduledTaskInfo -InputObject $task
            $next = $null
            if ($info.NextRunTime.Year -ge 2000) { $next = $info.NextRunTime.ToString('yyyy-MM-dd HH:mm:ss') }
            [pscustomobject]@{ name = $task.TaskName; enabled = [bool]$task.Settings.Enabled; next_run = $next }
        }
    )
    ConvertTo-Json -InputObject $rows -Compress
    exit
}

$tasks = @{}
foreach ($task in Get-ScheduledTask) {
    if ($task.TaskPath -eq $taskPath -and $task.TaskName.StartsWith($taskPrefix, [StringComparison]::OrdinalIgnoreCase)) {
        $id = $task.TaskName.Substring($taskPrefix.Length)
        if ($jobs.ContainsKey($id)) { $tasks[$id] = $task }
    }
}

if ($Mode -eq 'List') {
    $rows = @(
        foreach ($id in $jobs.Keys) {
            $task = $tasks[$id]
            if ($null -eq $task) { continue }
            $interval = $null
            $time = $null
            $weekly = $false
            $triggers = @($task.Triggers)
            if ($triggers.Count -eq 1 -and $null -ne $triggers[0]) {
                $trigger = $triggers[0]
                if ($trigger.Repetition.Interval -and !$trigger.Repetition.Duration) {
                    $interval = [System.Xml.XmlConvert]::ToTimeSpan($trigger.Repetition.Interval).TotalMinutes
                } elseif ($trigger.DaysInterval -eq 1 -and $trigger.StartBoundary) {
                    $time = ([datetime]$trigger.StartBoundary).ToString('HH:mm')
                } elseif ($trigger.WeeksInterval -ge 1 -and $trigger.StartBoundary) {
                    $time = ([datetime]$trigger.StartBoundary).ToString('HH:mm')
                    $weekly = $true
                }
            }
            $info = Get-ScheduledTaskInfo -InputObject $task
            $nextRun = $null
            if ($info.NextRunTime.Year -ge 2000) { $nextRun = $info.NextRunTime.ToString('yyyy-MM-dd HH:mm:ss') }
            [pscustomobject]@{ id = $id; enabled = [bool]$task.Settings.Enabled; interval = $interval; time = $time; weekly = $weekly; next_run = $nextRun }
        }
    )
    ConvertTo-Json -InputObject $rows -Compress
    exit
}

if ($Mode -eq 'Start') {
    if (!$Job -or !$tasks.ContainsKey($Job)) { throw 'Task is missing or inaccessible.' }
    Start-ScheduledTask -TaskPath $taskPath -TaskName "$taskPrefix$Job"
    exit
}

if ($Mode -eq 'Update') {
    if (!$Job -or !$Enabled -or !$tasks.ContainsKey($Job)) { throw 'Task is missing or inaccessible.' }
    $task = $tasks[$Job]
    $task.Settings.Enabled = $Enabled -eq '1'
    $parameters = @{ TaskName = $task.TaskName; TaskPath = $taskPath; Settings = $task.Settings }
    if ($Schedule -ne 'keep') { $parameters.Trigger = New-ProjectTrigger $Schedule $At }
    Set-ScheduledTask @parameters | Out-Null
    exit
}

# Install: registra i job mancanti con l'utente corrente, inizialmente disattivati.
if (!$Php) { $Php = (Get-Command php.exe -CommandType Application).Source }
$Php = (Resolve-Path -LiteralPath $Php).ProviderPath
if ([IO.Path]::GetFileName($Php) -ne 'php.exe') { throw 'Specify the path to php.exe.' }
$principal = New-ScheduledTaskPrincipal -UserId ([Security.Principal.WindowsIdentity]::GetCurrent().Name) -LogonType Interactive -RunLevel Limited
$settings = New-ScheduledTaskSettingsSet -Disable -MultipleInstances IgnoreNew -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
foreach ($id in $jobs.Keys) {
    if ($tasks.ContainsKey($id)) { continue }
    $j = $jobs[$id]
    $scriptPath = Join-Path $root ([string]$j.script)
    $argument = '"' + $scriptPath + '"'
    if ($j.arguments) { $argument += ' ' + [string]$j.arguments }
    $action = New-ScheduledTaskAction -Execute $Php -Argument $argument -WorkingDirectory $root
    $trigger = New-ProjectTrigger ([string]$j.frequency) ([string]$j.time)
    Register-ScheduledTask -TaskPath $taskPath -TaskName "$taskPrefix$id" -Action $action -Trigger $trigger -Principal $principal -Settings $settings | Out-Null
    Write-Output "Registered disabled task: $taskPrefix$id"
}
