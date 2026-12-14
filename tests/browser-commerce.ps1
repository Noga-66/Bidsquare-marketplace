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
$script:commandId = 0; $script:passed = 0; $stage = 'preflight'; $fixture = $null
$previousEnv = @{}
foreach ($key in @('APP_ENV','APP_URL','APP_KEY','UPLOAD_STORAGE_VERIFIED','PHP_CLI_SERVER_WORKERS')) { $previousEnv[$key] = [Environment]::GetEnvironmentVariable($key, 'Process') }

function Free-Port {
    $listener = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, 0)
    $listener.Start(); $port = $listener.LocalEndpoint.Port; $listener.Stop(); return $port
}
function Json($value) { return ConvertTo-Json -InputObject $value -Depth 12 -Compress }
function Random-Hex {
    $bytes = New-Object byte[] 32; $random = [Security.Cryptography.RandomNumberGenerator]::Create()
    try { $random.GetBytes($bytes) } finally { $random.Dispose() }
    return ([BitConverter]::ToString($bytes)).Replace('-','').ToLowerInvariant()
}
function Fixture-Command([hashtable]$payload) {
    $fixtureProcess.StandardInput.WriteLine((Json $payload)); $fixtureProcess.StandardInput.Flush()
    $read = $fixtureProcess.StandardOutput.ReadLineAsync()
    if (!$read.Wait(30000)) { throw 'Fixture coordinator timed out.' }
    $line = $read.Result
    if (!$line) { throw 'Fixture coordinator ended unexpectedly; diagnostics withheld.' }
    $response = $line | ConvertFrom-Json
    if (!$response.ok) { throw 'Fixture coordinator rejected command.' }
    return $response
}
function Cdp([string]$method, [hashtable]$parameters = @{}) {
    $script:commandId++; $id = $script:commandId
    $bytes = [Text.Encoding]::UTF8.GetBytes((Json @{ id=$id; method=$method; params=$parameters }))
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
function Eval([string]$expression) {
    $result = Cdp 'Runtime.evaluate' @{ expression=$expression; returnByValue=$true; awaitPromise=$true }
    if ($result.exceptionDetails) { throw 'Browser evaluation failed; private page details withheld.' }
    return $result.result.value
}
function Check([bool]$condition,[string]$message) {
    if (!$condition) { throw ('FAIL: '+$message) }; $script:passed++; Write-Output ('PASS: '+$message)
}
function Wait-Page([string]$condition) {
    for ($attempt=0; $attempt -lt 160; $attempt++) {
        Start-Sleep -Milliseconds 75
        try { if (Eval ("document.readyState==='complete' && !document.documentElement.dataset.commerceSubmitting && ("+$condition+")")) { return } } catch { }
    }
    throw 'Expected browser page/state did not arrive.'
}
function Navigate([string]$path) {
    Cdp 'Page.navigate' @{ url=$base+$path } | Out-Null
    Wait-Page ('location.pathname+location.search==='+(Json $path))
}
function Click-Navigation([string]$selector,[string]$condition) {
    $encoded = Json $selector
    Eval ("document.documentElement.dataset.commerceSubmitting='1';setTimeout(()=>document.querySelector("+$encoded+").click(),20);true") | Out-Null
    Wait-Page $condition
}
function Submit-Form([string]$action,[hashtable]$fields,[string]$condition) {
    $selector = Json ('form[action="'+$action+'"]'); $encodedFields = Json $fields
    $valid = Eval ("(()=>{const f=document.querySelector("+$selector+");if(!f)return false;const values="+$encodedFields+";for(const name of Object.keys(values)){const e=f.elements.namedItem(name);if(!e)throw Error('control missing');e.value=values[name];e.dispatchEvent(new Event('input',{bubbles:true}));e.dispatchEvent(new Event('change',{bubbles:true}));}if(!f.reportValidity())return false;document.documentElement.dataset.commerceSubmitting='1';setTimeout(()=>f.requestSubmit(),20);return true;})()")
    if (!$valid) { throw ('Browser form missing/invalid: '+$action) }
    Wait-Page $condition
}
function Sign-In([string]$email) {
    Navigate '/login'
    Submit-Form '/login' @{ email=$email; password=$password } "location.pathname==='/account'"
}
function Sign-Out { Submit-Form '/logout' @{} "location.pathname==='/' || location.pathname==='/login'" }
function Inspect-Order([int]$id) { return (Fixture-Command @{ action='inspect'; order=$id }).order }
function Address-Fields { return @{recipient_name='Browser Test Buyer';phone='01000000000';region_id=[string]$fixture.region;address='Synthetic browser delivery address, Cairo, Egypt.'} }

try {
    if (!(Test-Path -LiteralPath $Browser) -or !(Test-Path -LiteralPath $Php)) { throw 'Installed browser or PHP missing.' }
    $password = Random-Hex
    $env:APP_ENV = 'test'; $env:UPLOAD_STORAGE_VERIFIED = 'false'; $env:APP_KEY = Random-Hex
    [Environment]::SetEnvironmentVariable('PHP_CLI_SERVER_WORKERS',$null,'Process')
    $port = Free-Port; $debugPort = Free-Port; $base = 'http://127.0.0.1:'+$port; $env:APP_URL=$base
    $start = New-Object Diagnostics.ProcessStartInfo
    $start.FileName=$Php; $start.Arguments='"'+(Join-Path $PSScriptRoot 'browser-commerce-fixtures.php')+'" --allow-test-writes'
    $start.WorkingDirectory=$projectRoot; $start.UseShellExecute=$false; $start.CreateNoWindow=$true
    $start.RedirectStandardInput=$true; $start.RedirectStandardOutput=$true; $start.RedirectStandardError=$true
    $fixtureProcess=New-Object Diagnostics.Process; $fixtureProcess.StartInfo=$start; [void]$fixtureProcess.Start()
    $fixture=Fixture-Command @{action='setup';password=$password}
    Write-Output ('Marked browser fixtures: '+$fixture.marker)
    $stage='owned runtime launch'
    $serverArgs='-d display_errors=0 -S 127.0.0.1:'+$port+' -t "'+(Join-Path $projectRoot 'public')+'" "'+(Join-Path $projectRoot 'public\index.php')+'"'
    $serverProcess=Start-Process -FilePath $Php -ArgumentList $serverArgs -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $runRoot 'php-out.log') -RedirectStandardError (Join-Path $runRoot 'php-error.log')
    $browserArgs='--headless --disable-gpu --no-first-run --no-default-browser-check --disable-background-networking --disable-save-password-bubble --remote-debugging-address=127.0.0.1 --remote-debugging-port='+$debugPort+' --user-data-dir="'+(Join-Path $runRoot 'profile')+'" about:blank'
    $browserProcess=Start-Process -FilePath $Browser -ArgumentList $browserArgs -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $runRoot 'browser-out.log') -RedirectStandardError (Join-Path $runRoot 'browser-error.log')
    $target=$null
    for($attempt=0;$attempt -lt 80;$attempt++) {
        try { $targets=Invoke-RestMethod -Uri ('http://127.0.0.1:'+$debugPort+'/json/list') -TimeoutSec 1; $target=$targets | Where-Object {$_.type -eq 'page'} | Select-Object -First 1; if($target.webSocketDebuggerUrl){break} } catch {}
        Start-Sleep -Milliseconds 100
    }
    if(!$target.webSocketDebuggerUrl){throw 'Chrome endpoint unavailable.'}
    $socket=New-Object Net.WebSockets.ClientWebSocket
    $connectTimeout=New-Object Threading.CancellationTokenSource; $connectTimeout.CancelAfter(15000)
    try { $socket.ConnectAsync([uri]$target.webSocketDebuggerUrl,$connectTimeout.Token).GetAwaiter().GetResult() | Out-Null } finally { $connectTimeout.Dispose() }
    Cdp 'Page.enable' | Out-Null; Cdp 'Runtime.enable' | Out-Null
    Cdp 'Page.addScriptToEvaluateOnNewDocument' @{source="window.addEventListener('pageshow',e=>{document.documentElement.dataset.browserTestPersisted=e.persisted?'true':'false';delete document.documentElement.dataset.commerceSubmitting})"} | Out-Null
    Cdp 'Emulation.setDeviceMetricsOverride' @{width=390;height=844;deviceScaleFactor=1;mobile=$false} | Out-Null
    $stage='registration and selected purchase'
    Navigate ('/product?id='+$fixture.fixed)
    Check (Eval "document.documentElement.scrollWidth<=innerWidth+1") 'Real product detail fits a 390px viewport'
    Click-Navigation ('a[href="/checkout?id='+$fixture.fixed+'"]') "location.pathname==='/login'"
    Check (Eval ('new URLSearchParams(location.search).get("next")==='+(Json ('/checkout?id='+$fixture.fixed)))) 'Anonymous buy button preserves the selected checkout'
    Click-Navigation '.auth-links a[href^="/register"]' "location.pathname==='/register'"
    Submit-Form '/register' @{email=$fixture.buyer_email;password=$password;password_confirmation=($password+'x')} "location.pathname==='/register' && !!document.querySelector('[role=alert]')"
    Check (Eval ('document.querySelector("input[name=next]").value==='+(Json ('/checkout?id='+$fixture.fixed)))) 'Registration validation retains the checkout destination'
    Submit-Form '/register' @{email=$fixture.buyer_email;password=$password;password_confirmation=$password} "location.pathname==='/login'"
    Submit-Form '/login' @{email=$fixture.buyer_email;password=$password} "location.pathname==='/checkout'"
    Check (Eval ('new URLSearchParams(location.search).get("id")==='+(Json ([string]$fixture.fixed)))) 'New buyer registration and login resume selected checkout'
    Check (Eval "document.documentElement.scrollWidth<=innerWidth+1") 'Real checkout fits a 390px viewport'
    Eval "document.querySelector('[data-quantity-increase]').click()" | Out-Null
    Check (Eval "document.querySelector('[data-quantity-input]').value==='2' && document.querySelector('[data-quote-line-total]').textContent.includes('200.00')") 'Quantity plus button updates the line estimate'
    Eval "document.querySelector('[data-quantity-decrease]').click()" | Out-Null
    Check (Eval "document.querySelector('[data-quantity-input]').value==='1'") 'Quantity minus button updates the native quantity field'
    Eval "document.querySelector('[data-quantity-increase]').click()" | Out-Null
    $stage='fixed payment failure and successful new checkout'
    $fields=Address-Fields; $fields['quantities['+$fixture.fixed+']']='2'
    Submit-Form '/checkout' $fields "location.pathname==='/order'"
    $failedOrder=[int](Eval "new URLSearchParams(location.search).get('id')"); $state=Inspect-Order $failedOrder
    Check ($state.status -eq 'pending_payment' -and $state.total -eq '225.00' -and [int]$state.stock.reserved_quantity -eq 2) 'Browser checkout reserves two units and snapshots EGP 225 total'
    Submit-Form '/order/pay' @{outcome='failure'} "location.pathname==='/order' && document.querySelector('.eyebrow').textContent.trim()==='payment_failed'"
    $state=Inspect-Order $failedOrder
    Check ($state.status -eq 'payment_failed' -and [int]$state.stock.reserved_quantity -eq 0 -and [int]$state.stock.stock_on_hand -eq 5) 'Failed browser payment releases stock and closes the order'
    Check (Eval "document.body.textContent.includes('Start a new checkout') && !document.querySelector('form[action=`"/order/pay`"]')") 'Closed fixed order offers recovery without a payment retry'
    Navigate ('/checkout?id='+$fixture.fixed)
    Submit-Form '/checkout' $fields "location.pathname==='/order'"
    $fixedOrder=[int](Eval "new URLSearchParams(location.search).get('id')")
    Submit-Form '/order/pay' @{outcome='success'} "location.pathname==='/order' && document.querySelector('.eyebrow').textContent.trim()==='paid'"
    $state=Inspect-Order $fixedOrder
    Check ($fixedOrder -ne $failedOrder -and $state.status -eq 'paid' -and [int]$state.stock.stock_on_hand -eq 3 -and [int]$state.stock.reserved_quantity -eq 0) 'Successful new browser checkout consumes exactly two units'
    $stage='seller shipment buyer receipt and review'
    Sign-Out; Sign-In $fixture.seller_email
    Navigate ('/order?id='+$fixedOrder)
    Submit-Form '/order/ship' @{carrier='Synthetic Browser Carrier';tracking_number=$fixture.marker} "location.pathname==='/order' && document.querySelector('.eyebrow').textContent.trim()==='shipped'"
    Sign-Out; Sign-In $fixture.buyer_email
    Navigate ('/order?id='+$fixedOrder)
    Check (Eval ('document.body.textContent.includes('+(Json $fixture.marker)+')')) 'Buyer sees the shipment reference saved by the seller'
    Submit-Form '/order/complete' @{} "location.pathname==='/order' && document.querySelector('.eyebrow').textContent.trim()==='completed'"
    $state=Inspect-Order $fixedOrder
    Check ($state.status -eq 'completed' -and [int]$state.shipments -eq 1) 'Browser confirmation completes the order with one shipment'
    Submit-Form '/order/review' @{rating='5';body='Synthetic full-browser purchase completed successfully.'} "location.pathname==='/order' && document.body.textContent.includes('Your review has been recorded')"
    $state=Inspect-Order $fixedOrder
    Check ([int]$state.reviews -eq 1 -and (Eval "!document.querySelector('form[action=`"/order/review`"]')")) 'Completed browser purchase records one review and removes its submission form'
    $stage='auction bid winner address payment retry'
    Cdp 'Emulation.setDeviceMetricsOverride' @{width=1280;height=900;deviceScaleFactor=1;mobile=$false} | Out-Null
    Navigate ('/auction?id='+$fixture.auction)
    Check (Eval "document.documentElement.scrollWidth<=innerWidth+1 && !document.querySelector('form[action=`"/auction/bid`"] button').disabled") 'Live auction fits desktop and accepts the buyer bid'
    Submit-Form '/auction/bid' @{amount='100.00'} "location.pathname==='/auction/bid' && !!document.querySelector('[role=alert]')"
    Check (Eval "document.querySelector('[role=alert]').textContent.includes('110.00')") 'Low browser bid shows the server minimum and permits correction'
    Submit-Form '/auction/bid' @{amount='110.00'} "location.pathname==='/auction'"
    $winner=Fixture-Command @{action='finalize'}
    Navigate '/orders'
    Click-Navigation ('a[href="/order?id='+$winner.order+'"]') "location.pathname==='/order'"
    $state=Inspect-Order $winner.order; $deadline=$state.payment_deadline_at
    Check ($state.purchase_type -eq 'auction' -and $state.status -eq 'pending_payment' -and [int]$state.address_confirmed -eq 0) 'Accepted browser bid becomes the winner order after targeted auction finalization'
    Submit-Form '/order/address' (Address-Fields) "location.pathname==='/order' && !!document.querySelector('form[action=`"/order/pay`"]')"
    $state=Inspect-Order $winner.order
    Check ($state.total -eq '135.00' -and [int]$state.address_confirmed -eq 1 -and $state.payment_deadline_at -eq $deadline) 'Winner delivery adds the server fee without extending its deadline'
    Submit-Form '/order/pay' @{outcome='failure'} "location.pathname==='/order' && !!document.querySelector('form[action=`"/order/attempt`"]')"
    $state=Inspect-Order $winner.order
    Check ($state.status -eq 'pending_payment' -and $state.payment_deadline_at -eq $deadline) 'Failed auction payment remains retryable within the original deadline'
    Submit-Form '/order/attempt' @{} "location.pathname==='/order' && !!document.querySelector('form[action=`"/order/pay`"]')"
    Submit-Form '/order/pay' @{outcome='success'} "location.pathname==='/order' && document.querySelector('.eyebrow').textContent.trim()==='paid'"
    $state=Inspect-Order $winner.order
    Check ($state.status -eq 'paid' -and $state.payment_deadline_at -eq $deadline) 'Winner retry pays through the browser without changing the deadline'
    $stage='actual browser history navigation'
    Navigate ('/products?category_id='+$fixture.category)
    $history=Cdp 'Page.getNavigationHistory'; $entry=$history.entries[$history.currentIndex]
    Submit-Form '/products' @{q='browser-fixed'} "location.pathname==='/products' && new URLSearchParams(location.search).get('q')==='browser-fixed'"
    Cdp 'Page.navigateToHistoryEntry' @{entryId=[int]$entry.id} | Out-Null
    Wait-Page ('location.pathname+location.search==='+(Json ('/products?category_id='+$fixture.category)))
    Check (Eval "!document.querySelector('form#catalog-filters button[type=submit]').disabled && !document.querySelector('form#catalog-filters button[type=submit]').hasAttribute('aria-busy')") 'Actual browser Back leaves the catalog filter usable'
    $restored=Eval "document.documentElement.dataset.browserTestPersisted==='true'"
    Write-Output ('History navigation observed pageshow.persisted='+$restored.ToString().ToLowerInvariant()+'.')
    $stage='real catalog search and saved search'
    Navigate ('/products?category_id='+$fixture.category)
    Eval "window.browsePage=document;document.querySelector('#f-q').value='browser-fixed';document.querySelector('#catalog-filters').requestSubmit()" | Out-Null
    Wait-Page "document.querySelector('#listing-results').getAttribute('aria-busy')==='false' && document.querySelector('#save-search [name=q]')?.value==='browser-fixed'"
    Check (Eval "window.browsePage===document && document.querySelectorAll('[data-catalog-items] .product-card').length===1 && document.querySelector('#save-search [name=category_id]').value==='$($fixture.category)' && !!document.querySelector('[data-catalog-items] .product-favourite-form')") 'AJAX search updates results and save fields while keeping the same page'
    Submit-Form '/searches' @{name=('Browser '+$fixture.marker)} "location.pathname==='/watchlist' && !!document.querySelector('[data-ajax-delete]')"
    Eval "window.libraryPage=document;window.confirm=()=>true;document.querySelector('[data-ajax-delete]').requestSubmit()" | Out-Null
    Wait-Page "!document.querySelector('[data-saved-search]') && !document.querySelector('[data-empty-searches]').hidden"
    Check (Eval "window.libraryPage===document && document.querySelector('[data-search-feedback]').textContent.includes('deleted')") 'AJAX deletion removes the saved search and announces success in place'
    Navigate '/watchlist'
    Check (Eval "!document.querySelector('[data-saved-search]')") 'Deleted search remains absent after reopening the library'
    $stage='real administrator management'
    Sign-Out; Sign-In $fixture.admin_email
    Navigate '/dashboard'
    Check (Eval "!!document.querySelector('a[href*=`"section=products`"]') && !!document.querySelector('a[href*=`"section=users`"]')") 'Admin dashboard links to user and product management'
    Navigate '/admin/users/create'
    Check (Eval "document.querySelector('#initial-access').value==='viewer' && document.querySelectorAll('#initial-access option').length===2") 'Add user defaults to view-only and offers buyer access'
    Navigate '/admin/products/create'
    Check (Eval "(()=>{const t=document.querySelector('#purchase_type');t.value='auction';t.dispatchEvent(new Event('change'));return document.querySelector('#fixed-fields').hidden && document.querySelector('#stock_on_hand').value==='1' && !document.querySelector('#price').required})()") 'Admin auction creation hides the fixed price and uses one item'
    Navigate ('/admin/manage?section=products&q='+$fixture.marker)
    Eval "window.adminPage=document;const r=document.querySelector('[data-listing-row=`"$($fixture.fixed)`"]');r.querySelector('[name=confirm_archive]').click();r.querySelector('[data-ajax-archive]').requestSubmit()" | Out-Null
    Wait-Page "!!document.querySelector('[data-listing-row=`"$($fixture.fixed)`"] .status-archived')"
    Check (Eval "window.adminPage===document && !!document.querySelector('[data-listing-row=`"$($fixture.fixed)`"] [role=status]')") 'AJAX archive updates only the selected row without navigation'
    Navigate ('/products?category_id='+$fixture.category)
    Check (Eval "!document.querySelector('[data-catalog-items] .product-card')") 'Archived fixed and sold auction records are absent from the public catalog'
    Sign-Out
    Check (Eval "!document.querySelector('form[action=`"/logout`"]')") 'Final browser logout removes authenticated navigation'
    Write-Output ('Browser commerce: '+$script:passed+' passed. Real Chrome forms, real PHP/database; auction clock advanced only for its fixture.')
} catch {
    Write-Output ('Browser commerce stopped during '+$stage+' after '+$script:passed+' passes. '+$_.Exception.Message)
    if($socket -and $socket.State -eq [Net.WebSockets.WebSocketState]::Open){
        try { Write-Output (Eval "JSON.stringify({width:innerWidth,scroll:document.documentElement.scrollWidth,path:location.pathname,overflow:Array.from(document.querySelectorAll('body *')).filter(e=>{const r=e.getBoundingClientRect();return r.right>innerWidth+1&&r.width>0}).slice(0,12).map(e=>({tag:e.tagName,className:e.className,width:Math.round(e.getBoundingClientRect().width),right:Math.round(e.getBoundingClientRect().right)}))})") } catch {}
    }
    throw
} finally {
    try {
        if($socket){$socket.Dispose()}
        foreach($process in @($browserProcess,$serverProcess)){if($process -and !$process.HasExited){Stop-Process -Id $process.Id -Force -ErrorAction SilentlyContinue}}
        if($fixtureProcess -and !$fixtureProcess.HasExited){
            try {
                $cleaned=Fixture-Command @{action='cleanup'}
                if(!$cleaned.cleanup){throw 'Cleanup response missing.'}
                Write-Output ('Fixture cleanup succeeded: '+$cleaned.fixtures.marker+'; history retained, listings/region disabled, accounts deactivated.')
            } finally {
                $fixtureProcess.StandardInput.Close()
                if(!$fixtureProcess.WaitForExit(30000)){throw 'Fixture cleanup did not finish; review required.'}
                if($fixtureProcess.ExitCode -ne 0){throw 'Fixture coordinator failed; review marked records.'}
            }
        }
    } finally {
        foreach($key in $previousEnv.Keys){[Environment]::SetEnvironmentVariable($key,$previousEnv[$key],'Process')}
        $password=$null
    }
}
