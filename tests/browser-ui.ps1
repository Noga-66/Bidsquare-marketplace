param(
    [string]$Browser = 'C:\Program Files\Google\Chrome\Application\chrome.exe',
    [string]$Php = 'C:\xampp\php\php.exe',
    [switch]$Screenshots
)
$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
$runRoot = Join-Path $projectRoot ('storage\local-runtime\browser-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $runRoot | Out-Null
$serverProcess = $null; $browserProcess = $null; $socket = $null; $script:commandId = 0; $script:passed = 0

function Free-Port {
    $listener = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, 0)
    $listener.Start(); $port = $listener.LocalEndpoint.Port; $listener.Stop(); return $port
}
function Cdp([string]$method, [hashtable]$parameters = @{}) {
    $script:commandId++
    $id = $script:commandId
    $payload = @{ id = $id; method = $method; params = $parameters } | ConvertTo-Json -Depth 30 -Compress
    $bytes = [System.Text.Encoding]::UTF8.GetBytes($payload)
    $send = New-Object 'System.ArraySegment[byte]' -ArgumentList (, $bytes)
    $timeout = New-Object System.Threading.CancellationTokenSource
    $timeout.CancelAfter(15000)
    try {
        $socket.SendAsync($send, [System.Net.WebSockets.WebSocketMessageType]::Text, $true, $timeout.Token).GetAwaiter().GetResult() | Out-Null
        while ($true) {
            $stream = New-Object System.IO.MemoryStream
            do {
                $buffer = New-Object byte[] 65536
                $segment = New-Object 'System.ArraySegment[byte]' -ArgumentList (, $buffer)
                $part = $socket.ReceiveAsync($segment, $timeout.Token).GetAwaiter().GetResult()
                $stream.Write($buffer, 0, $part.Count)
            } until ($part.EndOfMessage)
            $message = [System.Text.Encoding]::UTF8.GetString($stream.ToArray()) | ConvertFrom-Json
            $stream.Dispose()
            if ($message.id -eq $id) {
                if ($message.error) { throw ('CDP ' + $method + ' failed: ' + $message.error.message) }
                return $message.result
            }
        }
    } finally { $timeout.Dispose() }
}
function Eval([string]$expression) {
    $result = Cdp 'Runtime.evaluate' @{ expression = $expression; returnByValue = $true; awaitPromise = $true }
    if ($result.exceptionDetails) { throw 'Browser evaluation failed (details withheld).' }
    return $result.result.value
}
function Check([bool]$condition, [string]$message) {
    if (!$condition) { throw ('FAIL: ' + $message) }
    $script:passed++; Write-Output ('PASS: ' + $message)
}
function Navigate([string]$path) {
    Cdp 'Page.navigate' @{ url = $base + $path } | Out-Null
    for ($attempt = 0; $attempt -lt 100; $attempt++) {
        Start-Sleep -Milliseconds 50
        if (Eval "document.readyState === 'complete' && location.pathname+location.search === '$($path.Split('#')[0])'") { return }
    }
    throw 'Browser page did not finish loading.'
}
function Save-UiPreview([string]$name) {
    if (!$Screenshots) { return }
    Start-Sleep -Milliseconds 450
    $shot = Cdp 'Page.captureScreenshot' @{ format = 'jpeg'; quality = 90; fromSurface = $true }
    [System.IO.File]::WriteAllBytes((Join-Path $runRoot ($name+'.jpg')), [Convert]::FromBase64String($shot.data))
}
try {
    if (!(Test-Path -LiteralPath $Browser)) { throw 'Installed headless browser was not found.' }
    $port = Free-Port; $debugPort = Free-Port; $base = 'http://127.0.0.1:' + $port
    $serverArgs = '-d display_errors=0 -S 127.0.0.1:' + $port + ' -t "' + (Join-Path $projectRoot 'public') + '" "' + (Join-Path $PSScriptRoot 'fixtures\browser-router.php') + '"'
    $serverProcess = Start-Process -FilePath $Php -ArgumentList $serverArgs -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $runRoot 'php-out.log') -RedirectStandardError (Join-Path $runRoot 'php-error.log')
    $browserArgs = '--headless --disable-gpu --no-first-run --no-default-browser-check --disable-background-networking --remote-debugging-address=127.0.0.1 --remote-debugging-port=' + $debugPort + ' --user-data-dir="' + (Join-Path $runRoot 'profile') + '" about:blank'
    $browserProcess = Start-Process -FilePath $Browser -ArgumentList $browserArgs -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $runRoot 'browser-out.log') -RedirectStandardError (Join-Path $runRoot 'browser-error.log')
    $target = $null
    for ($attempt = 0; $attempt -lt 80; $attempt++) {
        try {
            $targets = Invoke-RestMethod -Uri ('http://127.0.0.1:' + $debugPort + '/json/list') -TimeoutSec 1
            $target = $targets | Where-Object { $_.type -eq 'page' } | Select-Object -First 1
            if ($target.webSocketDebuggerUrl) { break }
        } catch { }
        Start-Sleep -Milliseconds 100
    }
    if (!$target.webSocketDebuggerUrl) { throw 'Headless browser debugging endpoint was not available.' }
    $socket = New-Object System.Net.WebSockets.ClientWebSocket
    $socket.ConnectAsync([uri]$target.webSocketDebuggerUrl, [System.Threading.CancellationToken]::None).GetAwaiter().GetResult() | Out-Null
    Cdp 'Page.enable' | Out-Null; Cdp 'Runtime.enable' | Out-Null
    $scripts = @(Get-ChildItem -LiteralPath (Join-Path $projectRoot 'public\assets\js') -Filter '*.js')
    foreach ($file in $scripts) {
        $compiled = Cdp 'Runtime.compileScript' @{ expression = [System.IO.File]::ReadAllText($file.FullName); sourceURL = $file.Name; persistScript = $false }
        Check (!$compiled.exceptionDetails) ('JavaScript compiles: ' + $file.Name)
    }
    if ($Screenshots) { Write-Output ('Local template previews in ' + $runRoot) }
    foreach ($width in @(1366, 390, 320, 768)) {
        Cdp 'Emulation.setDeviceMetricsOverride' @{ width = $width; height = 900; deviceScaleFactor = 1; mobile = $false } | Out-Null
        Navigate '/'
        Check (Eval "document.documentElement.scrollWidth<=document.documentElement.clientWidth+1 && document.querySelectorAll('.category-showcase-card').length===7 && document.querySelectorAll('.category-menu-item').length===7 && document.querySelectorAll('[data-hero-slide]').length===7") ("Seven categories, navigation and carousel fit at " + $width + "px")
        Check (Eval "Promise.all([...document.querySelectorAll('.category-showcase img,[data-hero-slide] img')].map(async i=>{i.loading='eager';await i.decode();return i.naturalWidth>0})).then(r=>r.length===14 && r.every(Boolean))") ("All collection photos decode at " + $width + "px")
        Check (Eval "(()=>{const n=document.querySelector('[data-carousel-next]'),s=[...document.querySelectorAll('[data-hero-slide]')];return s.every((slide,i)=>{const ok=!slide.hidden && slide.querySelector('a').href===document.querySelectorAll('.category-showcase-card')[i].href && document.querySelectorAll('[data-hero-slide]:not([hidden])').length===1;n.click();return ok}) && !s[0].hidden})()") ("Carousel visits each matching destination and wraps at " + $width + "px")
        Check (Eval "(()=>{const area=document.querySelector('.hero-carousel-controls').getBoundingClientRect(),dots=[...document.querySelectorAll('[data-carousel-to]')];const ok=dots.every(d=>{d.click();const v=document.querySelector('[data-hero-slide]:not([hidden])'),box=v.getBoundingClientRect();return v.querySelector('.eyebrow').getBoundingClientRect().top>=box.top && v.querySelector('a').getBoundingClientRect().bottom<=area.top});dots[0].click();return ok})()") ("Slide titles and buttons clear the controls at " + $width + "px")
        Save-UiPreview ("home-"+$width)
        Eval "document.querySelector('.category-menu').open=true" | Out-Null
        Save-UiPreview ("menu-"+$width)
        Check (Eval "(()=>{const p=document.querySelector('.category-menu-panel').getBoundingClientRect();return p.width>0 && p.left>=-1 && p.right<=document.documentElement.clientWidth+1})()") ("Categories menu stays inside " + $width + "px")
        Eval "document.querySelector('.category-menu').open=false;document.querySelector('#categories-title').scrollIntoView({block:'start',behavior:'instant'})" | Out-Null
        Save-UiPreview ("categories-"+$width)
        foreach ($section in @('electronics','fashion')) {
            Navigate ('/category?slug=demo-'+$section)
            $count = if ($section -eq 'electronics') {3} else {4}
            Save-UiPreview ($section+'-'+$width)
            Check (Eval "document.documentElement.scrollWidth<=document.documentElement.clientWidth+1 && document.querySelectorAll('.collection-branch').length===$count && Array.from(document.querySelectorAll('.collection-branch img')).every(i=>i.naturalWidth>0)") ($section + " has its own illustrated branches at " + $width + "px")
        }
        Navigate '/admin/manage?section=products'
        Save-UiPreview ("inventory-"+$width)
        Check (Eval "document.documentElement.scrollWidth<=document.documentElement.clientWidth+1 && document.querySelectorAll('[data-ajax-archive]').length===1 && document.querySelector('[name=confirm_archive]').required") ("Administrator inventory fits and locks reserved stock at " + $width + "px")
    }
    Navigate '/category?slug=computers-and-accessories'
    Check (Eval "document.querySelector('h1').textContent.includes('Computers') && !document.querySelector('.category-hero-luxury') && document.querySelector('.breadcrumb').textContent.includes('Electronics')") 'Computers link back to Electronics without jewelry artwork'
    Cdp 'Emulation.setDeviceMetricsOverride' @{ width = 390; height = 844; deviceScaleFactor = 1; mobile = $false } | Out-Null
    Navigate '/help'
    Check (Eval 'document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1') 'Help fits a 390px viewport'
    Eval "document.querySelector('#account-recovery summary').focus()" | Out-Null
    Cdp 'Page.bringToFront' | Out-Null
    Cdp 'Input.dispatchKeyEvent' @{ type = 'keyDown'; key = 'Enter'; code = 'Enter'; windowsVirtualKeyCode = 13 } | Out-Null
    Cdp 'Input.dispatchKeyEvent' @{ type = 'char'; text = "`r"; unmodifiedText = "`r"; windowsVirtualKeyCode = 13 } | Out-Null
    Cdp 'Input.dispatchKeyEvent' @{ type = 'keyUp'; key = 'Enter'; code = 'Enter'; windowsVirtualKeyCode = 13 } | Out-Null
    Start-Sleep -Milliseconds 150
    Check (Eval "document.querySelector('#account-recovery').open") 'Keyboard opens account-recovery help'
    Navigate '/forgot-password'
    Check (Eval "!Array.from(document.forms).some(f=>f.getAttribute('action')==='/forgot-password') && document.body.textContent.includes('currently unavailable')") 'Unavailable reset delivery has no dead send form'
    Navigate '/products'
    Check (Eval 'document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1') 'Catalog fits a 390px viewport'
    Check (Eval "!document.querySelector('details[data-catalog-filters]').open") 'Mobile catalog filters start collapsed'
    Navigate '/category?slug=demo-electronics'
    Eval "(()=>{const f=document.querySelector('#catalog-filters'),q=f.elements.namedItem('q'),min=f.elements.namedItem('min_price'),sort=document.querySelector('select[name=sort]');q.value='phone';q.dispatchEvent(new Event('input',{bubbles:true}));min.value='250';min.dispatchEvent(new Event('input',{bubbles:true}));sort.value='price_asc';sort.dispatchEvent(new Event('change',{bubbles:true}));})()" | Out-Null
    Check (Eval "(()=>{const u=new URL(document.querySelector('.collection-branch').href);return u.searchParams.get('slug')==='smartphones-and-smartwatches' && u.searchParams.get('q')==='phone' && u.searchParams.get('min_price')==='250' && u.searchParams.get('sort')==='price_asc' && !u.searchParams.has('category_id') && !u.searchParams.has('page')})()") 'Category branch links retain current filters without carrying the old category or page'
    Navigate '/products'
    Check (Eval "!document.querySelector('details[data-catalog-filters]').open") 'Mobile catalog filters start collapsed'
    Eval "var p=document.querySelector('details[data-catalog-filters]');p.querySelector('input[name=min_price]').value='-1';document.querySelector('button[form=catalog-filters]').click()" | Out-Null
    Check (Eval "document.querySelector('details[data-catalog-filters]').open && document.activeElement.name === 'min_price'") 'Invalid mobile filter opens and receives keyboard focus'
    Eval "document.querySelector('input[name=min_price]').value='';var resolveCatalogFetch;window.fetch=()=>new Promise(resolve=>{resolveCatalogFetch=resolve});var f=document.querySelector('form#catalog-filters');f.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}))" | Out-Null
    Check (Eval "document.querySelector('form#catalog-filters button[type=submit]').disabled && document.querySelector('form#catalog-filters button[type=submit]').textContent.trim()==='Apply filters' && document.querySelector('#listing-results').getAttribute('aria-busy')==='true'") 'AJAX filter submit enters loading state without changing its label'
    Eval "var initialError=document.createElement('p');initialError.setAttribute('data-catalog-error','');initialError.setAttribute('role','alert');initialError.textContent='Minimum price cannot exceed maximum price.';document.querySelector('.listing-head').after(initialError)" | Out-Null
    Eval "resolveCatalogFetch(new Response(JSON.stringify({html:'',total:0,page:1,page_size:12,filter_count:0,filter_chips_html:''}),{status:200,headers:{'Content-Type':'application/json'}}))" | Out-Null
    Start-Sleep -Milliseconds 100
    Check (Eval "!document.querySelector('form#catalog-filters button[type=submit]').disabled && document.querySelector('form#catalog-filters button[type=submit]').textContent.trim()==='Apply filters' && document.querySelector('#listing-results').getAttribute('aria-busy')==='false'") 'AJAX filter completion restores button state and label'
    Check (Eval "!document.querySelector('[data-catalog-error]')") 'Successful filter correction clears the original page validation error'
    Eval "window.fetch=async()=>new Response(JSON.stringify({error:'Enter a valid EGP price filter.'}),{status:422,headers:{'Content-Type':'application/json'}});document.querySelector('form#catalog-filters').dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}))" | Out-Null
    Start-Sleep -Milliseconds 100
    Check (Eval "document.querySelector('[data-search-error]') && document.querySelector('[data-search-error]').textContent.includes('valid EGP price')") 'AJAX filter validation errors are shown to the user'
    Eval "window.fetch=async()=>new Response(JSON.stringify({html:'',total:0,page:1,page_size:12,filter_count:0,filter_chips_html:''}),{status:200,headers:{'Content-Type':'application/json'}});document.querySelector('form#catalog-filters').dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}))" | Out-Null
    Start-Sleep -Milliseconds 100
    Check (Eval "!document.querySelector('[data-search-error]')") 'Corrected AJAX filters clear the prior AJAX validation error'
    Eval "window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true}))" | Out-Null
    Check (Eval "!document.querySelector('form#catalog-filters button[type=submit]').disabled && document.querySelector('form#catalog-filters button[type=submit]').textContent.trim()==='Apply filters'") 'Restored-page event leaves the AJAX filter button ready'
    Cdp 'Emulation.setDeviceMetricsOverride' @{ width = 1280; height = 900; deviceScaleFactor = 1; mobile = $false } | Out-Null
    Start-Sleep -Milliseconds 100
    Check (Eval "document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1 && document.querySelector('details[data-catalog-filters]').open") 'Desktop catalog fits and exposes filters'
    Check (Eval "Array.from(document.querySelectorAll('.product-card')).every(c=>!c.style.height) && Array.from(document.querySelectorAll('.product-card-action')).every(a=>a.getBoundingClientRect().top>=a.closest('.product-card').querySelector('.product-price').getBoundingClientRect().bottom)") 'Auction actions stay below prices without forced card heights'
    Navigate '/reset-password'
    Check (Eval "document.querySelector('#password-reset-form button').disabled") 'Reset without token cannot submit'
    # A noncredential fixture token is generated in the browser and never printed by the runner.
    Eval "history.replaceState(null,'','/reset-password#'+('a'.repeat(64)));location.reload()" | Out-Null
    Start-Sleep -Milliseconds 250
    Check (Eval "location.hash === '' && document.querySelector('#reset-token').value.length===64 && !document.querySelector('#password-reset-form button').disabled") 'Reset loads its fragment token and removes the URL fragment'
    Eval "window.fetch=async()=>new Response(JSON.stringify({error:'Choose a stronger password.'}),{status:422,headers:{'Content-Type':'application/json'}});document.querySelector('#password').value='SyntheticPassword99!';document.querySelector('#password_confirmation').value='SyntheticPassword99!';document.querySelector('#password-reset-form').requestSubmit()" | Out-Null
    Start-Sleep -Milliseconds 150
    Check (Eval "document.querySelector('#reset-token').value.length===64 && !document.querySelector('#password-reset-form button').disabled && document.querySelector('#reset-link-status').textContent.includes('stronger')") 'JSON validation retry retains only the page-memory token'
    Eval "window.addEventListener('beforeunload',()=>{window.name=document.querySelector('#reset-token').value===''?'cleared':'not-cleared'});window.fetch=async()=>new Response(JSON.stringify({redirect:'/login'}),{status:200,headers:{'Content-Type':'application/json'}});document.querySelector('#password-reset-form').requestSubmit()" | Out-Null
    Start-Sleep -Milliseconds 250
    Check (Eval "location.pathname==='/login' && window.name==='cleared'") 'Successful reset clears the token before sign-in navigation'
    Write-Output ('Browser checks completed: ' + $script:passed + ' passed. Templates/assets were real; reset responses were isolated stubs; no database was used.')
} finally {
    if ($socket) { $socket.Dispose() }
    foreach ($process in @($browserProcess, $serverProcess)) { if ($process -and !$process.HasExited) { Stop-Process -Id $process.Id -Force -ErrorAction SilentlyContinue } }
}
