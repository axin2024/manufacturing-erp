param([Parameter(Mandatory)][string]$MysqlBin, [string]$ScratchRoot = [IO.Path]::GetTempPath())
$ErrorActionPreference = 'Stop'
$repo = Split-Path $PSScriptRoot -Parent
$run = New-Item -ItemType Directory -Path (Join-Path $ScratchRoot ('quality-v5-' + [guid]::NewGuid().ToString('N')))
$bin = (Resolve-Path $MysqlBin).Path
$php = (Get-Command php).Source
$server = $null
$web = $null
$env:ERP_TEST_DATABASE = '1'
$env:ERP_DB_USER = 'root'
$env:ERP_DB_PASSWORD = ''
$env:ERP_SECURE_COOKIES = '0'
function FreePort {
    $l = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0)
    try { $l.Start(); $l.LocalEndpoint.Port } finally { $l.Stop() }
}
function Check([string]$step) { if ($LASTEXITCODE) { throw "$step failed ($LASTEXITCODE)" } }
function UseDb([string]$name) { $env:ERP_DSN = "mysql:host=127.0.0.1;port=$port;dbname=$name;charset=utf8mb4" }
function PhpRun([string]$script, [string[]]$params = @()) {
    & $php -d extension=pdo_mysql $script @params
    Check $script
}
$port = FreePort
$client = @('--no-defaults','--protocol=tcp','-h','127.0.0.1',"-P$port",'-u','root')
Write-Output "Evidence directory $run"
try {
    $data = New-Item -ItemType Directory -Path "$run/mysql"
    $init = Start-Process "$bin/mysqld.exe" -ArgumentList @('--no-defaults',"`"--datadir=$data`"",'--initialize-insecure',"`"--log-error=$run/init.log`"") -WindowStyle Hidden -Wait -PassThru
    if ($init.ExitCode) { throw 'DB initialization failed' }
    $server = Start-Process "$bin/mysqld.exe" -ArgumentList @('--no-defaults',"`"--datadir=$data`"","--port=$port",'--bind-address=127.0.0.1','--mysqlx=0',"`"--log-error=$run/db.log`"") -WindowStyle Hidden -PassThru
    foreach ($try in 1..80) {
        & "$bin/mysql.exe" @client -Nse 'SELECT 1' 2>$null | Out-Null
        if (!$LASTEXITCODE) { break }
        Start-Sleep -Milliseconds 250
    }
    foreach ($name in @('erp_source_test','erp_restored_test','erp_fresh_test')) {
        & "$bin/mysql.exe" @client -e "CREATE DATABASE $name CHARACTER SET utf8mb4"
        Check "create $name"
    }
    $legacy = "$run/v4"
    $base = '32820543932321a31231ad35b3a2ead24a2b716e'
    git -C $repo archive --format=zip "--output=$run/v4.zip" $base
    Check 'V4 archive'
    Expand-Archive -LiteralPath "$run/v4.zip" -DestinationPath $legacy
    UseDb erp_source_test
    PhpRun "$legacy/bin/erp.php" @('migrate')
    PhpRun "$legacy/tests/finite-schedule.php"
    PhpRun "$legacy/tests/delivery.php"
    PhpRun "$repo/tests/quality-upgrade.php" @($legacy,'seed',"$run/manifest.json")
    PhpRun "$repo/tests/quality-upgrade.php" @($legacy,'snapshot',"$run/manifest.json")
    & "$bin/mysqldump.exe" @client --single-transaction --set-gtid-purged=OFF --no-tablespaces "--result-file=$run/v4.sql" erp_source_test
    Check 'V4 backup'
    foreach ($name in @('erp_source_test','erp_restored_test')) {
        UseDb $name
        if ($name -eq 'erp_restored_test') {
            $backup = "$run/v4.sql".Replace('\','/')
            & "$bin/mysql.exe" @client $name -e "SOURCE $backup"
            Check 'restore V4'
            PhpRun "$repo/tests/quality-upgrade.php" @($legacy,'compare',"$run/manifest.json")
        }
        PhpRun "$repo/bin/erp.php" @('migrate')
        PhpRun "$repo/tests/quality-upgrade.php" @($repo,'resume',"$run/manifest.json")
    }
    Write-Output "Backup SHA256 $((Get-FileHash "$run/v4.sql").Hash)"
    UseDb erp_fresh_test
    PhpRun "$repo/bin/erp.php" @('migrate')
    PhpRun "$repo/bin/erp.php" @('migrate')
    foreach ($suite in @('planning-purchasing','workshop','delivery','network','finite-schedule','extensions')) {
        PhpRun "$repo/tests/$suite.php"
    }
    foreach ($phase in @('browser','recall-desktop','recall-mobile')) {
        $flag = if ($phase -eq 'browser') { '--browser-fixture' } else { '--recall-browser-fixture' }
        $fixture = @(PhpRun "$repo/tests/incoming-quality.php" @($flag))
        $fixture | Select-Object -SkipLast 1
        $fixture[-1] | Set-Content "$run/$phase.json" -Encoding utf8NoBOM
    }
    $webPort = FreePort
    $env:ERP_HTTP_URL = "http://127.0.0.1:$webPort"
    $web = Start-Process $php -ArgumentList @('-d','extension=pdo_mysql','-S',"127.0.0.1:$webPort",'-t','public') -WorkingDirectory $repo -WindowStyle Hidden -PassThru -RedirectStandardError "$run/http.log"
    foreach ($try in 1..40) {
        try { if ((Invoke-RestMethod "$env:ERP_HTTP_URL/health.php" -TimeoutSec 1).status -eq 'ready') { break } } catch {}
        Start-Sleep -Milliseconds 250
    }
    python -B "$repo/tests/incoming-quality-browser.py" "$run/browser.json"
    Check 'Browser receiving and inspection'
    python -B "$repo/tests/recall-browser.py" "$run/recall-desktop.json" "$run/recall-mobile.json"
    Check 'Browser recall and recovery'
} finally {
    if ($web -and !$web.HasExited) { Stop-Process -InputObject $web }
    if ($server -and !$server.HasExited) {
        & "$bin/mysqladmin.exe" @client --connect-timeout=2 shutdown
        if (!$server.WaitForExit(5000)) { Stop-Process -InputObject $server }
    }
}
