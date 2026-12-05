# Windows PowerShell 5.1 or PowerShell 7 (64-bit).
[CmdletBinding()]
param(
    [string]$LmmsExe,
    [string]$PhpExe = 'php.exe',
    [string]$MidiOutPort = 'KeyboardMania Send',
    [string]$MidiInPort = 'KeyboardMania DAW',
    [string]$ProjectPath,
    [string]$LmmsConfig
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$state = Join-Path $root '.keyboardmania'
$cli = Join-Path $root 'run.php'
if (!(Test-Path -LiteralPath (Join-Path $root 'vendor\autoload.php'))) {
    throw "Run composer install in $root first."
}
$php = (Get-Command $PhpExe -CommandType Application -ErrorAction Stop | Select-Object -First 1).Source
if (!$LmmsExe) {
    $onPath = Get-Command lmms.exe -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
    $LmmsExe = if ($onPath) { $onPath.Source } else { Join-Path $env:ProgramFiles 'LMMS\lmms.exe' }
}
if (!(Test-Path -LiteralPath $LmmsExe -PathType Leaf)) { throw 'LMMS not found. Specify -LmmsExe with the full path to lmms.exe.' }
$lmms = (Resolve-Path -LiteralPath $LmmsExe).Path
if (Get-Process lmms -ErrorAction SilentlyContinue | Where-Object Path -eq $lmms) {
    throw 'Save your work and close the existing LMMS window before starting the bridge.'
}
if ($LmmsConfig) { $LmmsConfig = (Resolve-Path -LiteralPath $LmmsConfig).Path }
if (!(Test-Path -LiteralPath (Join-Path (Split-Path $lmms) 'data\samples\instruments\piano02.ogg'))) {
    throw 'This project needs the piano02.ogg factory sample from the LMMS 1.2.2 Windows distribution.'
}

function Get-MidiOutputs {
    $lines = & $php $cli --list-midi-outputs
    if ($LASTEXITCODE -ne 0) { throw 'Cannot list MIDI outputs. Check PHP CLI and the FFI extension.' }
    foreach ($line in $lines) {
        if ($line -match '^#\d+\t(.+)$') { $Matches[1] }
    }
}

$ports = @(Get-MidiOutputs)
if ($MidiOutPort -ceq 'KeyboardMania Send' -and $MidiInPort -ceq 'KeyboardMania DAW' -and
    $ports -cnotcontains $MidiOutPort -and $ports -cnotcontains $MidiInPort) {
    try {
        & (Join-Path $PSScriptRoot 'New-KeyboardManiaLoopback.ps1')
    } catch {
        throw "Cannot create the Windows MIDI Services loopback. Create a port manually and specify -MidiOutPort and -MidiInPort. $($_.Exception.Message)"
    }
    for ($i = 0; $i -lt 20; $i++) {
        $ports = @(Get-MidiOutputs)
        if ($ports -ccontains $MidiOutPort -and $ports -ccontains $MidiInPort) { break }
        Start-Sleep -Milliseconds 250
    }
}
if ($ports -cnotcontains $MidiOutPort) { throw "MIDI output unavailable: $MidiOutPort" }
if ($MidiInPort -ceq 'KeyboardMania DAW' -and $MidiOutPort -ceq 'KeyboardMania Send' -and $ports -cnotcontains $MidiInPort) {
    throw 'The default loopback pair is incomplete. Check the Windows MIDI loopback settings.'
}

[void][IO.Directory]::CreateDirectory($state)
if (!$ProjectPath) { $ProjectPath = Join-Path $state 'KeyboardMania-Piano.mmp' }
$ProjectPath = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($ProjectPath)
if (!(Test-Path -LiteralPath $ProjectPath)) {
    $template = [xml](Get-Content -Raw -Encoding UTF8 -LiteralPath (Join-Path $root 'examples\lmms\KeyboardMania-Piano.mmp'))
    $template.SelectSingleNode('//midiport').SetAttribute('inports', $MidiInPort)
    $template.Save($ProjectPath)
}

# File names cannot contain quotes; reject them in port names too before
# building the Windows command line passed by Start-Process.
if ($MidiOutPort.Contains('"') -or $MidiOutPort.EndsWith('\')) { throw 'Unsupported MIDI output name.' }
$log = Join-Path $state 'bridge.log'
$bridgeArgs = '"{0}" --midi-source "{1}"' -f $cli, $MidiOutPort
$bridge = Start-Process -FilePath $php -ArgumentList $bridgeArgs -WindowStyle Hidden -RedirectStandardError $log -PassThru
try {
    Start-Sleep -Milliseconds 500
    if ($bridge.HasExited) { throw (Get-Content -Raw -LiteralPath $log) }
    $lmmsArgs = if ($LmmsConfig) { '-c "{0}" "{1}"' -f $LmmsConfig, $ProjectPath } else { '"{0}"' -f $ProjectPath }
    $daw = Start-Process -FilePath $lmms -WorkingDirectory (Split-Path $lmms) -ArgumentList $lmmsArgs -PassThru
    while (!$daw.WaitForExit(1000)) {
        if ($bridge.HasExited) { throw "MIDI bridge stopped. See $log" }
    }
} finally {
    if (!$bridge.HasExited) { $bridge.Kill(); $bridge.WaitForExit() }
    $bridge.Dispose()
}
