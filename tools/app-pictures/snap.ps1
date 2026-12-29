param([string]$File, [string]$Name, [string]$Tab = '', [string]$Open = '', [int]$W = 980, [int]$H = 3000)
# Screenshot one anonymised app page at 2x with headless Chrome, into storage/app/app-pictures/out.
# serve.php must be running. -Tab opens that tab of a game card, -Open that player's damage row. See README.md.
$out = Join-Path ([IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..\..\storage\app\app-pictures\out'))) "$Name.png"
New-Item -ItemType Directory -Force (Split-Path $out) | Out-Null
$url = "http://127.0.0.1:8377/anon/${File}?tab=$Tab&open=$([uri]::EscapeDataString($Open))"
$profileDir = Join-Path $env:TEMP "mc-snap-$Name"   # one each, so several can run at once
$chromeArgs = @('--headless', '--disable-gpu', '--hide-scrollbars', '--force-device-scale-factor=2', "--user-data-dir=`"$profileDir`"",
    "--window-size=$W,$H", "--screenshot=`"$out`"", '--virtual-time-budget=9000', "`"$url`"")
Start-Process "$env:ProgramFiles\Google\Chrome\Application\chrome.exe" -ArgumentList $chromeArgs -Wait -WindowStyle Hidden
Remove-Item -Recurse -Force $profileDir -ErrorAction SilentlyContinue
if (Test-Path $out) { $out } else { "no screenshot for $File" }
