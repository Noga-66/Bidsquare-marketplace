[CmdletBinding(SupportsShouldProcess = $true)]
param(
    [switch]$Install,
    [ValidateRange(1, 200)]
    [int]$Batch = 50,
    [string]$PhpExecutable = 'C:\xampp\php\php.exe',
    [ValidatePattern('^[A-Za-z0-9][A-Za-z0-9 _-]{0,79}$')]
    [string]$TaskName = 'BidSquare Maintenance'
)

# Default invocation prints a concrete plan only. -Install requires separate operator approval.
$ErrorActionPreference = 'Stop'
try {
    $projectDirectory = (Get-Item -LiteralPath (Split-Path -Parent $PSScriptRoot)).FullName
    $runnerPath = Join-Path $projectDirectory 'bin\maintenance-runner.ps1'
    $workerPath = Join-Path $projectDirectory 'bin\maintenance.php'
    $phpPath = (Get-Item -LiteralPath $PhpExecutable).FullName
    $powershellPath = Join-Path $PSHOME 'powershell.exe'
    if (-not (Test-Path -LiteralPath $runnerPath -PathType Leaf) -or
        -not (Test-Path -LiteralPath $workerPath -PathType Leaf) -or
        -not (Test-Path -LiteralPath $powershellPath -PathType Leaf) -or
        [System.IO.Path]::GetFileName($phpPath) -ine 'php.exe') {
        throw 'Use Windows PowerShell with the approved PHP executable and project scripts.'
    }
    $identity = [System.Security.Principal.WindowsIdentity]::GetCurrent()
    $taskArguments = '-NoLogo -NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File "{0}" -PhpExecutable "{1}" -Batch {2}' `
        -f $runnerPath, $phpPath, $Batch
    $firstRun = (Get-Date).AddMinutes(1)
    [pscustomobject]@{
        Mode = $(if ($Install) { 'Installation requested' } else { 'Plan only; no task or worker is started' })
        TaskName = $TaskName
        Execute = $powershellPath
        Arguments = $taskArguments
        WorkingDirectory = $projectDirectory
        Worker = $workerPath
        Account = $identity.Name
        LogonType = 'Interactive; runs only while this user is logged on'
        Privilege = 'Limited; no stored password'
        ExecutionPolicy = 'Bypass for this PowerShell process only; Group Policy still takes precedence'
        Schedule = 'Every minute indefinitely; first run one minute after installation'
        Overlap = 'IgnoreNew; worker also holds a database advisory lock'
        ExecutionLimit = 'PHP 4 minutes on Windows; task 5 minutes; earlier records may already be committed'
        ReplaceExistingTask = $false
    } | Format-List | Out-String | Write-Output
    if (-not $Install) { return }
    if (-not $PSCmdlet.ShouldProcess($TaskName, 'Register a recurring marketplace maintenance task')) { return }

    if (Get-ScheduledTask -TaskName $TaskName -TaskPath '\' -ErrorAction SilentlyContinue) {
        throw 'A task with this name already exists. Review it explicitly; this installer does not overwrite tasks.'
    }
    $action = New-ScheduledTaskAction -Execute $powershellPath -Argument $taskArguments -WorkingDirectory $projectDirectory
    $trigger = New-ScheduledTaskTrigger -Once -At $firstRun -RepetitionInterval (New-TimeSpan -Minutes 1)
    $principal = New-ScheduledTaskPrincipal -UserId $identity.User.Value -LogonType Interactive -RunLevel Limited
    $settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 5) `
        -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -Hidden
    $task = New-ScheduledTask -Action $action -Trigger $trigger -Principal $principal -Settings $settings `
        -Description 'BidSquare bounded auction/order maintenance. Reads private project environment; uses no command-line credentials.'
    Register-ScheduledTask -TaskName $TaskName -TaskPath '\' -InputObject $task -ErrorAction Stop | Out-Null
    Write-Output 'Maintenance task installed. Its first scheduled run is in approximately one minute.'
} catch {
    [Console]::Error.WriteLine('Task preparation or installation failed. Check project/PHP paths, task availability, account rights, and any existing task. No existing task was overwritten.')
    exit 1
}
