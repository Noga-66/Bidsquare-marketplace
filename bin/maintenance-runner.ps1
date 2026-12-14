[CmdletBinding()]
param(
    [ValidateRange(1, 200)]
    [int]$Batch = 50,
    [string]$PhpExecutable = 'C:\xampp\php\php.exe'
)

# This runner changes marketplace data. Invoke only after worker/scheduling approval.
$ErrorActionPreference = 'Stop'
try {
    $projectDirectory = (Get-Item -LiteralPath (Split-Path -Parent $PSScriptRoot)).FullName
    $workerPath = Join-Path $projectDirectory 'bin\maintenance.php'
    $phpPath = (Get-Item -LiteralPath $PhpExecutable).FullName
    if (-not (Test-Path -LiteralPath $workerPath -PathType Leaf) -or
        [System.IO.Path]::GetFileName($phpPath) -ine 'php.exe') {
        throw 'Worker or PHP executable is unavailable.'
    }
    $workerArguments = '-d display_errors=0 -d max_execution_time=240 "{0}" --batch={1}' -f $workerPath, $Batch
    $workerProcess = Start-Process -FilePath $phpPath -ArgumentList $workerArguments `
        -WorkingDirectory $projectDirectory -WindowStyle Hidden -Wait -PassThru
    exit $workerProcess.ExitCode
} catch {
    [Console]::Error.WriteLine('Maintenance runner failed. Check the approved PHP path, project access, and private application logs.')
    exit 1
}
