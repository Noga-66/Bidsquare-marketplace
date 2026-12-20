param(
    [switch]$AllowTestWrites,
    [string]$Browser = 'C:\Program Files\Google\Chrome\Application\chrome.exe',
    [string]$Php = 'C:\xampp\php\php.exe'
)
$ErrorActionPreference = 'Stop'
if (!$AllowTestWrites) { throw 'Use -AllowTestWrites for marked records in the existing local test database.' }
$projectRoot = Split-Path -Parent $PSScriptRoot
$runRoot = Join-Path $projectRoot ('storage\local-runtime\browser-commerce-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $runRoot | Out-Null
$serverProcess = $null; $browserProcess = $null; $fixtureProcess = $null; $socket = $null
$script:commandId = 0; $script:passed = 0; $stage = 'preflight'; $fixture = $null; $uploadFixtureFiles = @()
$previousEnv = @{}
foreach ($key in @('APP_ENV','APP_URL','APP_KEY','UPLOAD_STORAGE_VERIFIED','PHP_CLI_SERVER_WORKERS')) { $previousEnv[$key] = [Environment]::GetEnvironmentVariable($key, 'Process') }

function Get-FreePort {
    $listener = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, 0)
    $listener.Start(); $port = $listener.LocalEndpoint.Port; $listener.Stop(); return $port
}
function ConvertTo-CompactJson($value) { return ConvertTo-Json -InputObject $value -Depth 12 -Compress }
function Get-RandomHex {
    $bytes = New-Object byte[] 32; $random = [Security.Cryptography.RandomNumberGenerator]::Create()
    try { $random.GetBytes($bytes) } finally { $random.Dispose() }
    return ([BitConverter]::ToString($bytes)).Replace('-','').ToLowerInvariant()
}
function Invoke-FixtureCommand([hashtable]$payload) {
    $fixtureProcess.StandardInput.WriteLine((ConvertTo-CompactJson $payload)); $fixtureProcess.StandardInput.Flush()
    $read = $fixtureProcess.StandardOutput.ReadLineAsync()
    if (!$read.Wait(30000)) { throw 'Fixture coordinator timed out.' }
    $line = $read.Result
    if (!$line) { throw 'Fixture coordinator ended unexpectedly; diagnostics withheld.' }
    $response = $line | ConvertFrom-Json
    if (!$response.ok) { throw 'Fixture coordinator rejected command.' }
    return $response
}
function Invoke-ChromeDevToolsCommand([string]$method, [hashtable]$parameters = @{}) {
    $script:commandId++; $id = $script:commandId
    $bytes = [Text.Encoding]::UTF8.GetBytes((ConvertTo-CompactJson @{ id=$id; method=$method; params=$parameters }))
    $send = New-Object 'System.ArraySegment[byte]' -ArgumentList (, $bytes)
    $timeout = New-Object Threading.CancellationTokenSource; $timeout.CancelAfter(15000)
    try {
        $socket.SendAsync($send,[Net.WebSockets.WebSocketMessageType]::Text,$true,$timeout.Token).GetAwaiter().GetResult() | Out-Null
        while ($true) {
            $stream = New-Object IO.MemoryStream
            do {
                $buffer = New-Object byte[] 65536; $segment = New-Object 'System.ArraySegment[byte]' -ArgumentList (, $buffer)
                $part = $socket.ReceiveAsync($segment,$timeout.Token).GetAwaiter().GetResult(); $stream.Write($buffer,0,$part.Count)
            } until ($part.EndOfMessage)
            $message = [Text.Encoding]::UTF8.GetString($stream.ToArray()) | ConvertFrom-Json; $stream.Dispose()
            if ($message.id -eq $id) { if ($message.error) { throw ('CDP command failed: '+$method) }; return $message.result }
        }
    } finally { $timeout.Dispose() }
}
function Invoke-BrowserScript([string]$expression) {
    $result = Invoke-ChromeDevToolsCommand 'Runtime.evaluate' @{ expression=$expression; returnByValue=$true; awaitPromise=$true }
    if ($result.exceptionDetails) { throw 'Browser evaluation failed; private page details withheld.' }
    return $result.result.value
}
function Assert-Condition([bool]$condition,[string]$message) {
    if (!$condition) { throw ('FAIL: '+$message) }; $script:passed++; Write-Output ('PASS: '+$message)
}
function Wait-Page([string]$condition) {
    $lastEvaluationError = $null
    for ($attempt=0; $attempt -lt 160; $attempt++) {
        Start-Sleep -Milliseconds 75
        try {
            if (Invoke-BrowserScript ("document.readyState==='complete' && !document.documentElement.dataset.commerceSubmitting && ("+$condition+")")) { return }
        } catch {
            $lastEvaluationError = $_.Exception
        }
    }
    if ($lastEvaluationError) {
        throw [InvalidOperationException]::new('Expected browser page/state did not arrive because browser evaluation failed during polling.', $lastEvaluationError)
    }
    throw 'Expected browser page/state did not arrive.'
}
function Open-BrowserPage([string]$path) {
    Invoke-ChromeDevToolsCommand 'Page.navigate' @{ url=$base+$path } | Out-Null
    Wait-Page ('location.pathname+location.search==='+(ConvertTo-CompactJson $path))
}
function Invoke-NavigationClick([string]$selector,[string]$condition) {
    $encoded = ConvertTo-CompactJson $selector
    Invoke-BrowserScript ("document.documentElement.dataset.commerceSubmitting='1';setTimeout(()=>document.querySelector("+$encoded+").click(),20);true") | Out-Null
    Wait-Page $condition
}
function Submit-Form([string]$action,[hashtable]$fields,[string]$condition) {
    $selector = ConvertTo-CompactJson ('form[action="'+$action+'"]'); $encodedFields = ConvertTo-CompactJson $fields
    $valid = Invoke-BrowserScript ("(()=>{const f=document.querySelector("+$selector+");if(!f)return false;const values="+$encodedFields+";for(const name of Object.keys(values)){const e=f.elements.namedItem(name);if(!e)throw Error('control missing');e.value=values[name];e.dispatchEvent(new Event('input',{bubbles:true}));e.dispatchEvent(new Event('change',{bubbles:true}));}if(!f.reportValidity())return false;document.documentElement.dataset.commerceSubmitting='1';setTimeout(()=>f.requestSubmit(),20);return true;})()")
    if (!$valid) { throw ('Browser form missing/invalid: '+$action) }
    Wait-Page $condition
}
function Connect-TestUser([string]$email) {
    Open-BrowserPage '/login'
    Submit-Form '/login' @{ email=$email; password=$password } "location.pathname==='/account'"
}
function Disconnect-TestUser { Submit-Form '/logout' @{} "location.pathname==='/' || location.pathname==='/login'" }
function Get-OrderState([int]$id) { return (Invoke-FixtureCommand @{ action='inspect'; order=$id }).order }
function Get-TestAddress { return @{recipient_name='Browser Test Buyer';phone='01000000000';region_id=[string]$fixture.region;address='Synthetic browser delivery address, Cairo, Egypt.'} }
function Get-ProductImageState([int]$productId) { return Invoke-FixtureCommand @{ action='inspect-images'; product=$productId } }
function Invoke-UploadBoundaryFixture {
    $pngPath = Join-Path $runRoot 'exactly-5000000-bytes.png'
    $oversizedPath = Join-Path $runRoot 'over-5000000-bytes.bin'
    $generatorPath = Join-Path $runRoot 'make-upload-boundaries.php'
    $generator = @'
<?php
$png = file_get_contents($argv[1]);
$iend = "\x00\x00\x00\x00IEND\xaeB`\x82";
if (!is_string($png) || substr($png, -12) !== $iend) { exit(2); }
$payloadLength = 5000000 - strlen($png) - 12;
if ($payloadLength < 4) { exit(3); }
$type = 'tEXt';
$payload = "Pad\0" . str_repeat('X', $payloadLength - 4);
$chunk = pack('N', strlen($payload)) . $type . $payload . hex2bin(hash('crc32b', $type . $payload));
$exact = substr($png, 0, -12) . $chunk . substr($png, -12);
if (strlen($exact) !== 5000000 || file_put_contents($argv[2], $exact) !== 5000000
    || file_put_contents($argv[3], str_repeat('x', 5000001)) !== 5000001) { exit(4); }
$image = getimagesize($argv[2]);
if (!is_array($image) || $image['mime'] !== 'image/png' || $image[0] !== 800) { exit(5); }
'@
    [IO.File]::WriteAllText($generatorPath,$generator,[Text.UTF8Encoding]::new($false))
    & $Php $generatorPath (Join-Path $projectRoot 'public\assets\demo\backpack.png') $pngPath $oversizedPath
    if ($LASTEXITCODE -ne 0) { throw 'Could not create valid upload boundary fixtures.' }
    Remove-Item -LiteralPath $generatorPath -Force
    return @($pngPath,$oversizedPath)
}
function Submit-AdminUpload([string]$path,[int]$expectedImages,[bool]$accepted) {
    $doc=Invoke-ChromeDevToolsCommand 'DOM.getDocument' @{depth=-1}
    $fileInputNode=Invoke-ChromeDevToolsCommand 'DOM.querySelector' @{nodeId=[int]$doc.root.nodeId;selector='form.upload-form input[type=file]'}
    if (!$fileInputNode.nodeId) { throw 'Administrator upload input is unavailable.' }
    Invoke-ChromeDevToolsCommand 'DOM.setFileInputFiles' @{nodeId=[int]$fileInputNode.nodeId;files=@($path)} | Out-Null
    Invoke-BrowserScript "document.documentElement.dataset.commerceSubmitting='1';document.querySelector('form.upload-form').requestSubmit();true" | Out-Null
    if ($accepted) {
        Wait-Page ("location.pathname==='/admin/products/edit' && document.querySelectorAll('.image-manager-grid figure').length==="+$expectedImages)
    } else {
        Wait-Page "location.pathname==='/admin/products/images/add' && !!document.querySelector('[role=alert]')"
    }
}

try {
    if (!(Test-Path -LiteralPath $Browser) -or !(Test-Path -LiteralPath $Php)) { throw 'Installed browser or PHP missing.' }
    $password = Get-RandomHex
    $env:APP_ENV = 'test'; $env:UPLOAD_STORAGE_VERIFIED = 'true'; $env:APP_KEY = Get-RandomHex
    [Environment]::SetEnvironmentVariable('PHP_CLI_SERVER_WORKERS',$null,'Process')
    $port = Get-FreePort; $debugPort = Get-FreePort; $base = 'http://127.0.0.1:'+$port; $env:APP_URL=$base
    $start = New-Object Diagnostics.ProcessStartInfo
    $start.FileName=$Php; $start.Arguments='"'+(Join-Path $PSScriptRoot 'browser-commerce-fixtures.php')+'" --allow-test-writes'
    $start.WorkingDirectory=$projectRoot; $start.UseShellExecute=$false; $start.CreateNoWindow=$true
    $start.RedirectStandardInput=$true; $start.RedirectStandardOutput=$true; $start.RedirectStandardError=$true
    $fixtureProcess=New-Object Diagnostics.Process; $fixtureProcess.StartInfo=$start; [void]$fixtureProcess.Start()
    $fixture=Invoke-FixtureCommand @{action='setup';password=$password}
    Write-Output ('Marked browser fixtures: '+$fixture.marker)
    $stage='owned runtime launch'
    $serverArgs='-d display_errors=0 -S 127.0.0.1:'+$port+' -t "'+(Join-Path $projectRoot 'public')+'" "'+(Join-Path $projectRoot 'public\index.php')+'"'
    $serverProcess=Start-Process -FilePath $Php -ArgumentList $serverArgs -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $runRoot 'php-out.log') -RedirectStandardError (Join-Path $runRoot 'php-error.log')
    $browserArgs='--headless --disable-gpu --no-first-run --no-default-browser-check --disable-background-networking --disable-save-password-bubble --remote-debugging-address=127.0.0.1 --remote-debugging-port='+$debugPort+' --user-data-dir="'+(Join-Path $runRoot 'profile')+'" about:blank'
    $browserProcess=Start-Process -FilePath $Browser -ArgumentList $browserArgs -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $runRoot 'browser-out.log') -RedirectStandardError (Join-Path $runRoot 'browser-error.log')
    $target=$null
    $debugEndpointError = $null
    for($attempt=0;$attempt -lt 80;$attempt++) {
        try { $targets=Invoke-RestMethod -Uri ('http://127.0.0.1:'+$debugPort+'/json/list') -TimeoutSec 1; $target=$targets | Where-Object {$_.type -eq 'page'} | Select-Object -First 1; if($target.webSocketDebuggerUrl){break} } catch { $debugEndpointError = $_.Exception }
        Start-Sleep -Milliseconds 100
    }
    if(!$target.webSocketDebuggerUrl){
        if($debugEndpointError){throw [InvalidOperationException]::new('Chrome endpoint unavailable; remote-debugging requests failed.', $debugEndpointError)}
        throw 'Chrome endpoint unavailable.'
    }
    $socket=New-Object Net.WebSockets.ClientWebSocket
    $connectTimeout=New-Object Threading.CancellationTokenSource; $connectTimeout.CancelAfter(15000)
    try { $socket.ConnectAsync([uri]$target.webSocketDebuggerUrl,$connectTimeout.Token).GetAwaiter().GetResult() | Out-Null } finally { $connectTimeout.Dispose() }
    Invoke-ChromeDevToolsCommand 'Page.enable' | Out-Null; Invoke-ChromeDevToolsCommand 'Runtime.enable' | Out-Null
    Invoke-ChromeDevToolsCommand 'Page.addScriptToEvaluateOnNewDocument' @{source="window.addEventListener('pageshow',e=>{document.documentElement.dataset.browserTestPersisted=e.persisted?'true':'false';delete document.documentElement.dataset.commerceSubmitting})"} | Out-Null
    Invoke-ChromeDevToolsCommand 'Emulation.setDeviceMetricsOverride' @{width=390;height=844;deviceScaleFactor=1;mobile=$false} | Out-Null
    $stage='registration and selected purchase'
    Open-BrowserPage ('/product?id='+$fixture.fixed)
    Assert-Condition (Invoke-BrowserScript "document.documentElement.scrollWidth<=innerWidth+1") 'Real product detail fits a 390px viewport'
    Invoke-NavigationClick ('a[href="/checkout?id='+$fixture.fixed+'"]') "location.pathname==='/login'"
    Assert-Condition (Invoke-BrowserScript ('new URLSearchParams(location.search).get("next")==='+(ConvertTo-CompactJson ('/checkout?id='+$fixture.fixed)))) 'Anonymous buy button preserves the selected checkout'
    Invoke-NavigationClick '.auth-links a[href^="/register"]' "location.pathname==='/register'"
    Submit-Form '/register' @{email=$fixture.buyer_email;password=$password;password_confirmation=($password+'x')} "location.pathname==='/register' && !!document.querySelector('[role=alert]')"
    Assert-Condition (Invoke-BrowserScript ('document.querySelector("input[name=next]").value==='+(ConvertTo-CompactJson ('/checkout?id='+$fixture.fixed)))) 'Registration validation retains the checkout destination'
    Submit-Form '/register' @{email=$fixture.buyer_email;password=$password;password_confirmation=$password} "location.pathname==='/login'"
    Submit-Form '/login' @{email=$fixture.buyer_email;password=$password} "location.pathname==='/checkout'"
    Assert-Condition (Invoke-BrowserScript ('new URLSearchParams(location.search).get("id")==='+(ConvertTo-CompactJson ([string]$fixture.fixed)))) 'New buyer registration and login resume selected checkout'
    Assert-Condition (Invoke-BrowserScript "document.documentElement.scrollWidth<=innerWidth+1") 'Real checkout fits a 390px viewport'
    Invoke-BrowserScript "document.querySelector('[data-quantity-increase]').click()" | Out-Null
    Assert-Condition (Invoke-BrowserScript "document.querySelector('[data-quantity-input]').value==='2' && document.querySelector('[data-quote-line-total]').textContent.includes('200.00')") 'Quantity plus button updates the line estimate'
    Invoke-BrowserScript "document.querySelector('[data-quantity-decrease]').click()" | Out-Null
    Assert-Condition (Invoke-BrowserScript "document.querySelector('[data-quantity-input]').value==='1'") 'Quantity minus button updates the native quantity field'
    Invoke-BrowserScript "document.querySelector('[data-quantity-increase]').click()" | Out-Null
    $stage='fixed payment failure and successful new checkout'
    $fields=Get-TestAddress; $fields['quantities['+$fixture.fixed+']']='2'
    Submit-Form '/checkout' $fields "location.pathname==='/order'"
    $failedOrder=[int](Invoke-BrowserScript "new URLSearchParams(location.search).get('id')"); $state=Get-OrderState $failedOrder
    Assert-Condition ($state.status -eq 'pending_payment' -and $state.total -eq '225.00' -and [int]$state.stock.reserved_quantity -eq 2) 'Browser checkout reserves two units and snapshots EGP 225 total'
    Submit-Form '/order/pay' @{outcome='failure'} "location.pathname==='/order' && document.querySelector('.eyebrow').textContent.trim()==='payment_failed'"
    $state=Get-OrderState $failedOrder
    Assert-Condition ($state.status -eq 'payment_failed' -and [int]$state.stock.reserved_quantity -eq 0 -and [int]$state.stock.stock_on_hand -eq 5) 'Failed browser payment releases stock and closes the order'
    Assert-Condition (Invoke-BrowserScript "document.body.textContent.includes('Start a new checkout') && !document.querySelector('form[action=`"/order/pay`"]')") 'Closed fixed order offers recovery without a payment retry'
    Open-BrowserPage ('/checkout?id='+$fixture.fixed)
    Submit-Form '/checkout' $fields "location.pathname==='/order'"
    $fixedOrder=[int](Invoke-BrowserScript "new URLSearchParams(location.search).get('id')")
    Submit-Form '/order/pay' @{outcome='success'} "location.pathname==='/order' && document.querySelector('.eyebrow').textContent.trim()==='paid'"
    $state=Get-OrderState $fixedOrder
    Assert-Condition ($fixedOrder -ne $failedOrder -and $state.status -eq 'paid' -and [int]$state.stock.stock_on_hand -eq 3 -and [int]$state.stock.reserved_quantity -eq 0) 'Successful new browser checkout consumes exactly two units'
    $stage='seller image upload, review, display and removal'
    Disconnect-TestUser; Connect-TestUser $fixture.seller_email
    Open-BrowserPage ('/products/edit?id='+$fixture.fixed)
    $smallPng=Join-Path $projectRoot 'public\assets\demo\backpack.png'
    $doc=Invoke-ChromeDevToolsCommand 'DOM.getDocument' @{depth=-1}
    $fileInputNode=Invoke-ChromeDevToolsCommand 'DOM.querySelector' @{nodeId=[int]$doc.root.nodeId;selector='form.upload-form input[type=file]'}
    Invoke-ChromeDevToolsCommand 'DOM.setFileInputFiles' @{nodeId=[int]$fileInputNode.nodeId;files=@($smallPng)} | Out-Null
    Assert-Condition (Invoke-BrowserScript "document.querySelector('form.upload-form input[type=file]').files.length===1") 'PNG selected before submit'
    Invoke-BrowserScript "document.documentElement.dataset.commerceSubmitting='1';document.querySelector('form.upload-form').requestSubmit();true" | Out-Null
    Wait-Page "location.pathname==='/products/edit' && document.body.textContent.includes('Product image uploaded.')"
    $imageState=Get-ProductImageState ([int]$fixture.fixed)
    $uploadNotice=Invoke-BrowserScript "document.body.textContent.includes('Product image uploaded.')"
    Assert-Condition ($uploadNotice -and $imageState.status -eq 'pending_review' -and [int]$imageState.count -eq 1) 'Valid PNG is uploaded and the persisted approved listing returns to moderation'
    Disconnect-TestUser; Connect-TestUser $fixture.admin_email
    Open-BrowserPage ('/admin/products/edit?id='+$fixture.fixed)
    Wait-Page "location.pathname==='/admin/products/edit' && document.querySelectorAll('.image-manager-grid figure').length===1 && document.querySelector('.image-manager-grid img').complete"
    Assert-Condition (Invoke-BrowserScript "document.querySelectorAll('.image-manager-grid figure').length===1 && document.querySelector('.image-manager-grid img').naturalWidth===800") 'Administrator review displays the stored PNG through the protected image route'
    $doc=Invoke-ChromeDevToolsCommand 'DOM.getDocument' @{depth=-1}
    $fileInputNode=Invoke-ChromeDevToolsCommand 'DOM.querySelector' @{nodeId=[int]$doc.root.nodeId;selector='form.upload-form input[type=file]'}
    Invoke-ChromeDevToolsCommand 'DOM.setFileInputFiles' @{nodeId=[int]$fileInputNode.nodeId;files=@((Join-Path $projectRoot 'README.md'))} | Out-Null
    Invoke-BrowserScript "document.documentElement.dataset.commerceSubmitting='1';document.querySelector('form.upload-form').requestSubmit();true" | Out-Null
    Wait-Page "location.pathname==='/admin/products/images/add' && !!document.querySelector('[role=alert]')"
    Assert-Condition (Invoke-BrowserScript "document.body.textContent.includes('Use a JPG, PNG, or WebP image.') && document.querySelectorAll('.image-manager-grid figure').length===1") 'Administrator upload rejects a text file and preserves the stored image'
    Invoke-BrowserScript "document.documentElement.dataset.commerceSubmitting='1';document.querySelector('.image-manager-grid form').requestSubmit();true" | Out-Null
    Wait-Page "location.pathname==='/admin/products/edit' && !document.querySelector('.image-manager-grid')"
    Assert-Condition (Invoke-BrowserScript "!document.querySelector('.image-manager-grid') && document.body.textContent.includes('Product image removed.')") 'Administrator removal deletes image metadata and private file'
    $uploadFixtureFiles=Invoke-UploadBoundaryFixture
    Submit-AdminUpload $uploadFixtureFiles[0] 1 $true
    $imageState=Get-ProductImageState ([int]$fixture.fixed)
    Assert-Condition ([int]$imageState.count -eq 1 -and [int]$imageState.images[0].byte_size -eq 5000000 -and [int]$imageState.images[0].width -eq 800) 'A valid raster image at the exact 5,000,000-byte limit is stored'
    Assert-Condition (Invoke-BrowserScript "document.querySelector('.image-manager-grid img').complete && document.querySelector('.image-manager-grid img').naturalWidth===800") 'The exact-limit image displays through the protected route'
    Invoke-BrowserScript "document.documentElement.dataset.commerceSubmitting='1';document.querySelector('.image-manager-grid form').requestSubmit();true" | Out-Null
    Wait-Page "location.pathname==='/admin/products/edit' && !document.querySelector('.image-manager-grid')"
    Assert-Condition ([int](Get-ProductImageState ([int]$fixture.fixed)).count -eq 0) 'Removal also clears the exact-limit image and its stored metadata'
    Submit-AdminUpload $uploadFixtureFiles[1] 0 $false
    Assert-Condition (Invoke-BrowserScript "document.querySelector('[role=alert]').textContent.includes('no larger than 5 MB') && !document.querySelector('.image-manager-grid')") 'A 5,000,001-byte upload is rejected and stores no image'
    Assert-Condition ([int](Get-ProductImageState ([int]$fixture.fixed)).count -eq 0) 'Oversized upload leaves the image table unchanged for its fixture'
    for($imageNumber=1;$imageNumber -le 5;$imageNumber++){
        Submit-AdminUpload $smallPng $imageNumber $true
        Assert-Condition ([int](Get-ProductImageState ([int]$fixture.fixed)).count -eq $imageNumber) ('Image '+$imageNumber+' of five is stored')
    }
    $crafted=Invoke-BrowserScript "(()=>{const source=document.querySelector('.image-manager-grid form');if(!source)return false;const f=document.createElement('form');f.id='browser-sixth-upload';f.method='post';f.enctype='multipart/form-data';f.action='/admin/products/images/add';for(const n of ['_csrf','product_id']){const e=document.createElement('input');e.type='hidden';e.name=n;e.value=source.elements.namedItem(n).value;f.append(e)}const file=document.createElement('input');file.type='file';file.name='image';file.required=true;f.append(file);document.body.append(f);return true})()"
    if(!$crafted){throw 'Could not prepare the server-side sixth-image browser request.'}
    $doc=Invoke-ChromeDevToolsCommand 'DOM.getDocument' @{depth=-1}
    $fileInputNode=Invoke-ChromeDevToolsCommand 'DOM.querySelector' @{nodeId=[int]$doc.root.nodeId;selector='#browser-sixth-upload input[name=image]'}
    Invoke-ChromeDevToolsCommand 'DOM.setFileInputFiles' @{nodeId=[int]$fileInputNode.nodeId;files=@($smallPng)} | Out-Null
    Invoke-BrowserScript "document.documentElement.dataset.commerceSubmitting='1';document.querySelector('#browser-sixth-upload').requestSubmit();true" | Out-Null
    Wait-Page "location.pathname==='/admin/products/images/add' && !!document.querySelector('[role=alert]')"
    Assert-Condition (Invoke-BrowserScript "document.querySelector('[role=alert]').textContent.includes('A product can have at most five images.') && document.querySelectorAll('.image-manager-grid figure').length===5") 'The server rejects a sixth image and preserves all five stored images'
    Assert-Condition ([int](Get-ProductImageState ([int]$fixture.fixed)).count -eq 5) 'The database retains exactly five images after the rejected sixth upload'
    Disconnect-TestUser; Connect-TestUser $fixture.seller_email
    Open-BrowserPage ('/order?id='+$fixedOrder)
    Submit-Form '/order/ship' @{carrier='Synthetic Browser Carrier';tracking_number=$fixture.marker} "location.pathname==='/order' && document.querySelector('.eyebrow').textContent.trim()==='shipped'"
    Disconnect-TestUser; Connect-TestUser $fixture.buyer_email
    Open-BrowserPage ('/order?id='+$fixedOrder)
    Assert-Condition (Invoke-BrowserScript ('document.body.textContent.includes('+(ConvertTo-CompactJson $fixture.marker)+')')) 'Buyer sees the shipment reference saved by the seller'
    Submit-Form '/order/complete' @{} "location.pathname==='/order' && document.querySelector('.eyebrow').textContent.trim()==='completed'"
    $state=Get-OrderState $fixedOrder
    Assert-Condition ($state.status -eq 'completed' -and [int]$state.shipments -eq 1) 'Browser confirmation completes the order with one shipment'
    Submit-Form '/order/review' @{rating='5';body='Synthetic full-browser purchase completed successfully.'} "location.pathname==='/order' && document.body.textContent.includes('Your review has been recorded')"
    $state=Get-OrderState $fixedOrder
    Assert-Condition ([int]$state.reviews -eq 1 -and (Invoke-BrowserScript "!document.querySelector('form[action=`"/order/review`"]')")) 'Completed browser purchase records one review and removes its submission form'
    $stage='auction bid winner address payment retry'
    Invoke-ChromeDevToolsCommand 'Emulation.setDeviceMetricsOverride' @{width=1280;height=900;deviceScaleFactor=1;mobile=$false} | Out-Null
    Open-BrowserPage ('/auction?id='+$fixture.auction)
    Assert-Condition (Invoke-BrowserScript "document.documentElement.scrollWidth<=innerWidth+1 && !document.querySelector('form[action=`"/auction/bid`"] button').disabled") 'Live auction fits desktop and accepts the buyer bid'
    Submit-Form '/auction/bid' @{amount='100.00'} "location.pathname==='/auction/bid' && !!document.querySelector('[role=alert]')"
    Assert-Condition (Invoke-BrowserScript "document.querySelector('[role=alert]').textContent.includes('110.00')") 'Low browser bid shows the server minimum and permits correction'
    Submit-Form '/auction/bid' @{amount='110.00'} "location.pathname==='/auction'"
    $winner=Invoke-FixtureCommand @{action='finalize'}
    Open-BrowserPage '/orders'
    Invoke-NavigationClick ('a[href="/order?id='+$winner.order+'"]') "location.pathname==='/order'"
    $state=Get-OrderState $winner.order; $deadline=$state.payment_deadline_at
    Assert-Condition ($state.purchase_type -eq 'auction' -and $state.status -eq 'pending_payment' -and [int]$state.address_confirmed -eq 0) 'Accepted browser bid becomes the winner order after targeted auction finalization'
    Submit-Form '/order/address' (Get-TestAddress) "location.pathname==='/order' && !!document.querySelector('form[action=`"/order/pay`"]')"
    $state=Get-OrderState $winner.order
    Assert-Condition ($state.total -eq '135.00' -and [int]$state.address_confirmed -eq 1 -and $state.payment_deadline_at -eq $deadline) 'Winner delivery adds the server fee without extending its deadline'
    Submit-Form '/order/pay' @{outcome='failure'} "location.pathname==='/order' && !!document.querySelector('form[action=`"/order/attempt`"]')"
    $state=Get-OrderState $winner.order
    Assert-Condition ($state.status -eq 'pending_payment' -and $state.payment_deadline_at -eq $deadline) 'Failed auction payment remains retryable within the original deadline'
    Submit-Form '/order/attempt' @{} "location.pathname==='/order' && !!document.querySelector('form[action=`"/order/pay`"]')"
    Submit-Form '/order/pay' @{outcome='success'} "location.pathname==='/order' && document.querySelector('.eyebrow').textContent.trim()==='paid'"
    $state=Get-OrderState $winner.order
    Assert-Condition ($state.status -eq 'paid' -and $state.payment_deadline_at -eq $deadline) 'Winner retry pays through the browser without changing the deadline'
    $stage='actual browser history navigation'
    Open-BrowserPage ('/products?category_id='+$fixture.category)
    $history=Invoke-ChromeDevToolsCommand 'Page.getNavigationHistory'; $entry=$history.entries[$history.currentIndex]
    Submit-Form '/products' @{q='browser-fixed'} "location.pathname==='/products' && new URLSearchParams(location.search).get('q')==='browser-fixed'"
    Invoke-ChromeDevToolsCommand 'Page.navigateToHistoryEntry' @{entryId=[int]$entry.id} | Out-Null
    Wait-Page ('location.pathname+location.search==='+(ConvertTo-CompactJson ('/products?category_id='+$fixture.category)))
    Assert-Condition (Invoke-BrowserScript "!document.querySelector('form#catalog-filters button[type=submit]').disabled && !document.querySelector('form#catalog-filters button[type=submit]').hasAttribute('aria-busy')") 'Actual browser Back leaves the catalog filter usable'
    $restored=Invoke-BrowserScript "document.documentElement.dataset.browserTestPersisted==='true'"
    Write-Output ('History navigation observed pageshow.persisted='+$restored.ToString().ToLowerInvariant()+'.')
    $stage='real catalog search and saved search'
    Open-BrowserPage ('/products?category_id='+$fixture.category)
    Invoke-BrowserScript "window.browsePage=document;document.querySelector('#f-q').value='browser-ajax';document.querySelector('#catalog-filters').requestSubmit()" | Out-Null
    Wait-Page "document.querySelector('#listing-results').getAttribute('aria-busy')==='false' && document.querySelector('#save-search [name=q]')?.value==='browser-ajax'"
    Assert-Condition (Invoke-BrowserScript "window.browsePage===document && document.querySelectorAll('[data-catalog-items] .product-card').length===1 && document.querySelector('[data-catalog-items] .product-card').textContent.includes('browser-ajax') && document.querySelector('#save-search [name=category_id]').value==='$($fixture.category)' && !!document.querySelector('[data-catalog-items] .product-favourite-form')") 'AJAX search updates database-backed results and save fields while keeping the same page'
    Submit-Form '/searches' @{name=('Browser '+$fixture.marker)} "location.pathname==='/watchlist' && !!document.querySelector('[data-ajax-delete]')"
    Invoke-BrowserScript "window.libraryPage=document;window.confirm=()=>true;document.querySelector('[data-ajax-delete]').requestSubmit()" | Out-Null
    Wait-Page "!document.querySelector('[data-saved-search]') && !document.querySelector('[data-empty-searches]').hidden"
    Assert-Condition (Invoke-BrowserScript "window.libraryPage===document && document.querySelector('[data-search-feedback]').textContent.includes('deleted')") 'AJAX deletion removes the saved search and announces success in place'
    Open-BrowserPage '/watchlist'
    Assert-Condition (Invoke-BrowserScript "!document.querySelector('[data-saved-search]')") 'Deleted search remains absent after reopening the library'
    $stage='real administrator management'
    Disconnect-TestUser; Connect-TestUser $fixture.admin_email
    Open-BrowserPage '/dashboard'
    Assert-Condition (Invoke-BrowserScript "!!document.querySelector('a[href*=`"section=products`"]') && !!document.querySelector('a[href*=`"section=users`"]')") 'Admin dashboard links to user and product management'
    Open-BrowserPage '/admin/users/create'
    Assert-Condition (Invoke-BrowserScript "document.querySelector('#initial-access').value==='viewer' && document.querySelectorAll('#initial-access option').length===2") 'Add user defaults to view-only and offers buyer access'
    Open-BrowserPage '/admin/products/create'
    Assert-Condition (Invoke-BrowserScript "(()=>{const t=document.querySelector('#purchase_type');t.value='auction';t.dispatchEvent(new Event('change'));return document.querySelector('#fixed-fields').hidden && document.querySelector('#stock_on_hand').value==='1' && !document.querySelector('#price').required})()") 'Admin auction creation hides the fixed price and uses one item'
    Open-BrowserPage ('/admin/manage?section=products&q='+$fixture.marker)
    Invoke-BrowserScript "window.adminPage=document;const r=document.querySelector('[data-listing-row=`"$($fixture.ajax)`"]');r.querySelector('[name=confirm_archive]').click();r.querySelector('[data-ajax-archive]').requestSubmit()" | Out-Null
    Wait-Page "!!document.querySelector('[data-listing-row=`"$($fixture.ajax)`"] .status-archived')"
    Assert-Condition (Invoke-BrowserScript "window.adminPage===document && !!document.querySelector('[data-listing-row=`"$($fixture.ajax)`"] [role=status]')") 'AJAX archive updates only the selected row without navigation'
    Open-BrowserPage ('/products?category_id='+$fixture.category)
    Assert-Condition (Invoke-BrowserScript "!document.querySelector('[data-catalog-items] .product-card')") 'Archived AJAX and sold auction fixtures are absent from the public catalog'
    Disconnect-TestUser
    Assert-Condition (Invoke-BrowserScript "!document.querySelector('form[action=`"/logout`"]')") 'Final browser logout removes authenticated navigation'
    Write-Output ('Browser commerce: '+$script:passed+' passed. Real Chrome forms, real PHP/database; auction clock advanced only for its fixture.')
} catch {
    Write-Output ('Browser commerce stopped during '+$stage+' after '+$script:passed+' passes. '+$_.Exception.Message)
    if($socket -and $socket.State -eq [Net.WebSockets.WebSocketState]::Open){
        try { Write-Output (Invoke-BrowserScript "JSON.stringify({width:innerWidth,scroll:document.documentElement.scrollWidth,path:location.pathname,overflow:Array.from(document.querySelectorAll('body *')).filter(e=>{const r=e.getBoundingClientRect();return r.right>innerWidth+1&&r.width>0}).slice(0,12).map(e=>({tag:e.tagName,className:e.className,width:Math.round(e.getBoundingClientRect().width),right:Math.round(e.getBoundingClientRect().right)}))})") } catch { Write-Verbose 'Additional browser diagnostics were unavailable.' }
    }
    throw
} finally {
    try {
        if($socket){$socket.Dispose()}
        foreach($process in @($browserProcess,$serverProcess)){if($process -and !$process.HasExited){Stop-Process -Id $process.Id -Force -ErrorAction SilentlyContinue}}
        if($fixtureProcess -and !$fixtureProcess.HasExited){
            try {
                $cleaned=Invoke-FixtureCommand @{action='cleanup'}
                if(!$cleaned.cleanup){throw 'Cleanup response missing.'}
                Write-Output ('Fixture cleanup succeeded: '+$cleaned.fixtures.marker+'; history retained, listings/region disabled, accounts deactivated.')
            } finally {
                $fixtureProcess.StandardInput.Close()
                if(!$fixtureProcess.WaitForExit(30000)){throw 'Fixture cleanup did not finish; review required.'}
                if($fixtureProcess.ExitCode -ne 0){throw 'Fixture coordinator failed; review marked records.'}
            }
        }
    } finally {
        foreach($uploadName in @('exactly-5000000-bytes.png','over-5000000-bytes.bin','make-upload-boundaries.php')){
            $uploadPath=Join-Path $runRoot $uploadName
            if(Test-Path -LiteralPath $uploadPath){Remove-Item -LiteralPath $uploadPath -Force}
        }
        foreach($key in $previousEnv.Keys){[Environment]::SetEnvironmentVariable($key,$previousEnv[$key],'Process')}
        $password=$null
    }
}
