param([string]$OutputDirectory = (Join-Path $PSScriptRoot '..\public\assets\demo'))

# Original code-drawn product illustrations. No downloaded photos, real brands, or upload writes.
# Produces matching 800 x 600 SVG/PNG assets for the clearly labeled academic demo catalog.
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Drawing
$OutputDirectory = [System.IO.Path]::GetFullPath($OutputDirectory)
if ($OutputDirectory -ne [System.IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..\public\assets\demo'))) {
    throw 'This renderer writes only to the project public/assets/demo directory.'
}
[System.IO.Directory]::CreateDirectory($OutputDirectory) | Out-Null
$utf8 = New-Object System.Text.UTF8Encoding($false)

function ConvertTo-Color([string]$Value) { return [System.Drawing.ColorTranslator]::FromHtml($Value) }
function ConvertTo-XmlText([string]$Value) { return [System.Security.SecurityElement]::Escape($Value) }

function Add-SvgPath([string]$Data, [string]$Fill = 'none', [string]$Stroke = 'none', [single]$Width = 1) {
    $script:svg.Add('<path d="' + $Data + '" fill="' + $Fill + '" stroke="' + $Stroke + '" stroke-width="' + $Width + '" stroke-linecap="round" stroke-linejoin="round"/>')
    $path = New-Object System.Drawing.Drawing2D.GraphicsPath
    $tokens = [regex]::Matches($Data, '[MLCZ]|-?\d+(?:\.\d+)?')
    [single]$x = 0; [single]$y = 0; [single]$sx = 0; [single]$sy = 0; $i = 0
    while ($i -lt $tokens.Count) {
        $command = $tokens[$i].Value; $i++
        switch ($command) {
            'M' { $x = [single]::Parse($tokens[$i++].Value, [cultureinfo]::InvariantCulture); $y = [single]::Parse($tokens[$i++].Value, [cultureinfo]::InvariantCulture); $sx = $x; $sy = $y; $path.StartFigure() }
            'L' { $nx = [single]::Parse($tokens[$i++].Value, [cultureinfo]::InvariantCulture); $ny = [single]::Parse($tokens[$i++].Value, [cultureinfo]::InvariantCulture); $path.AddLine($x,$y,$nx,$ny); $x=$nx; $y=$ny }
            'C' {
                $n = @(); for ($j=0;$j -lt 6;$j++) { $n += [single]::Parse($tokens[$i++].Value, [cultureinfo]::InvariantCulture) }
                $path.AddBezier($x,$y,$n[0],$n[1],$n[2],$n[3],$n[4],$n[5]); $x=$n[4]; $y=$n[5]
            }
            'Z' { $path.CloseFigure(); $x=$sx; $y=$sy }
            default { throw ('Unsupported drawing command: ' + $command) }
        }
    }
    if ($Fill -ne 'none') { $brush=New-Object System.Drawing.SolidBrush((Color $Fill)); try { $script:g.FillPath($brush,$path) } finally { $brush.Dispose() } }
    if ($Stroke -ne 'none') {
        $pen=New-Object System.Drawing.Pen((Color $Stroke),$Width)
        $pen.StartCap=[System.Drawing.Drawing2D.LineCap]::Round; $pen.EndCap=[System.Drawing.Drawing2D.LineCap]::Round; $pen.LineJoin=[System.Drawing.Drawing2D.LineJoin]::Round
        try { $script:g.DrawPath($pen,$path) } finally { $pen.Dispose() }
    }
    $path.Dispose()
}

function Add-SvgRectangle([single]$X,[single]$Y,[single]$W,[single]$H,[single]$Radius,[string]$Fill,[string]$Stroke='none',[single]$Width=1) {
    $r=[Math]::Min($Radius,[Math]::Min($W,$H)/2); $c=$r*0.55228475
    $x2=$X+$W; $y2=$Y+$H
    $data="M $($X+$r) $Y L $($x2-$r) $Y C $($x2-$r+$c) $Y $x2 $($Y+$r-$c) $x2 $($Y+$r) L $x2 $($y2-$r) C $x2 $($y2-$r+$c) $($x2-$r+$c) $y2 $($x2-$r) $y2 L $($X+$r) $y2 C $($X+$r-$c) $y2 $X $($y2-$r+$c) $X $($y2-$r) L $X $($Y+$r) C $X $($Y+$r-$c) $($X+$r-$c) $Y $($X+$r) $Y Z"
    Add-SvgPath $data $Fill $Stroke $Width
}

function Add-SvgEllipse([single]$X,[single]$Y,[single]$W,[single]$H,[string]$Fill,[string]$Stroke='none',[single]$Width=1) {
    $script:svg.Add('<ellipse cx="'+($X+$W/2)+'" cy="'+($Y+$H/2)+'" rx="'+($W/2)+'" ry="'+($H/2)+'" fill="'+$Fill+'" stroke="'+$Stroke+'" stroke-width="'+$Width+'"/>')
    if($Fill -ne 'none') { $brush=New-Object System.Drawing.SolidBrush((Color $Fill)); try { $script:g.FillEllipse($brush,$X,$Y,$W,$H) } finally { $brush.Dispose() } }
    if($Stroke -ne 'none') { $pen=New-Object System.Drawing.Pen((Color $Stroke),$Width); try { $script:g.DrawEllipse($pen,$X,$Y,$W,$H) } finally { $pen.Dispose() } }
}

function Add-SvgText([string]$Text,[single]$X,[single]$Y,[single]$Size,[string]$Fill,[bool]$Bold=$false) {
    $weight=if($Bold){'600'}else{'400'}
    $script:svg.Add('<text x="'+$X+'" y="'+($Y+$Size)+'" font-family="Segoe UI,Arial,sans-serif" font-size="'+$Size+'" font-weight="'+$weight+'" fill="'+$Fill+'">'+(ConvertTo-XmlText $Text)+'</text>')
    $style=if($Bold){[System.Drawing.FontStyle]::Bold}else{[System.Drawing.FontStyle]::Regular}
    $font=New-Object System.Drawing.Font('Segoe UI',$Size,$style,[System.Drawing.GraphicsUnit]::Pixel)
    $brush=New-Object System.Drawing.SolidBrush((Color $Fill))
    try { $script:g.DrawString($Text,$font,$brush,$X,$Y,[System.Drawing.StringFormat]::GenericTypographic) } finally { $font.Dispose();$brush.Dispose() }
}

$manifest=@(
    [ordered]@{slug='headphones';title='Studio wireless headphones';category='Electronics';suggested_price_egp='1490.00';image='headphones.png';vector='headphones.svg';alt='Demo illustration of navy over-ear headphones with soft ear cushions';demo_label='DEMO ILLUSTRATION';background='#EFF4F8';halo='#DFE9F0'},
    [ordered]@{slug='camera';title='Everyday digital camera';category='Electronics';suggested_price_egp='4250.00';image='camera.png';vector='camera.svg';alt='Demo illustration of a warm gray camera with a large blue lens';demo_label='DEMO ILLUSTRATION';background='#F5F1EB';halo='#EAE2D6'},
    [ordered]@{slug='watch';title='Minimal everyday watch';category='Accessories';suggested_price_egp='890.00';image='watch.png';vector='watch.svg';alt='Demo illustration of a classic watch with a tan strap and cream dial';demo_label='DEMO ILLUSTRATION';background='#F7F1EA';halo='#EEDFCC'},
    [ordered]@{slug='desk-lamp';title='Adjustable desk lamp';category='Home and living';suggested_price_egp='720.00';image='desk-lamp.png';vector='desk-lamp.svg';alt='Demo illustration of an olive green adjustable desk lamp';demo_label='DEMO ILLUSTRATION';background='#F0F4EB';halo='#DFE8D5'},
    [ordered]@{slug='chair';title='Contemporary lounge chair';category='Home and living';suggested_price_egp='2600.00';image='chair.png';vector='chair.svg';alt='Demo illustration of a teal upholstered lounge chair with wooden legs';demo_label='DEMO ILLUSTRATION';background='#ECF5F2';halo='#D8EAE2'},
    [ordered]@{slug='backpack';title='Canvas daily backpack';category='Fashion';suggested_price_egp='650.00';image='backpack.png';vector='backpack.svg';alt='Demo illustration of a terracotta canvas backpack with navy details';demo_label='DEMO ILLUSTRATION';background='#F8EFEB';halo='#EFDDD4'},
    [ordered]@{slug='sneakers';title='Everyday low-top sneakers';category='Fashion';suggested_price_egp='1250.00';image='sneakers.png';vector='sneakers.svg';alt='Demo illustration of cream and forest green low-top sneakers';demo_label='DEMO ILLUSTRATION';background='#EFF3F0';halo='#DCE7DE'},
    [ordered]@{slug='coffee-set';title='Ceramic pour-over coffee set';category='Home and living';suggested_price_egp='980.00';image='coffee-set.png';vector='coffee-set.svg';alt='Demo illustration of a blue ceramic pour-over brewer, carafe and coffee cup';demo_label='DEMO ILLUSTRATION';background='#EFF3F7';halo='#DEE7F0'}
)

for($index=0;$index -lt $manifest.Count;$index++) {
    $item=$manifest[$index]
    $script:bitmap=New-Object System.Drawing.Bitmap(800,600)
    $script:g=[System.Drawing.Graphics]::FromImage($script:bitmap)
    $script:g.SmoothingMode=[System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
    $script:g.PixelOffsetMode=[System.Drawing.Drawing2D.PixelOffsetMode]::HighQuality
    $script:g.TextRenderingHint=[System.Drawing.Text.TextRenderingHint]::AntiAliasGridFit
    $script:g.Clear((Color $item.background))
    $script:svg=New-Object 'System.Collections.Generic.List[string]'
    $script:svg.Add('<svg xmlns="http://www.w3.org/2000/svg" width="800" height="600" viewBox="0 0 800 600" role="img" aria-labelledby="title description"><title id="title">'+(ConvertTo-XmlText $item.title)+' - demo illustration</title><desc id="description">'+(ConvertTo-XmlText $item.alt)+'. Original code-drawn artwork for an academic marketplace. Not a product photograph.</desc>')
    Add-SvgRectangle 0 0 800 600 0 $item.background
    Add-SvgEllipse 205 100 390 360 $item.halo
    Add-SvgRectangle 40 32 202 30 15 '#FFFFFF'
    Add-SvgText 'BIDSQUARE  /  DEMO' 57 38 11 '#466071' $true
    Add-SvgText (('{0:D2}' -f ($index+1))+' / '+('{0:D2}' -f $manifest.Count)) 701 39 12 '#6A7D85' $true
    Add-SvgEllipse 242 437 316 27 '#CBD5D5'
    Add-SvgEllipse 285 441 230 15 '#BBC9CA'

    switch($item.slug) {
        'headphones' {
            Add-SvgPath 'M 280 322 L 280 263 C 280 95 520 95 520 263 L 520 322' 'none' '#182C40' 35
            Add-SvgPath 'M 284 266 C 284 113 516 113 516 266' 'none' '#576E83' 13
            Add-SvgPath 'M 287 234 C 302 112 498 112 513 234' 'none' '#96AABC' 5
            Add-SvgRectangle 259 274 66 132 27 '#172A3D'
            Add-SvgRectangle 275 285 59 121 24 '#243D54'
            Add-SvgRectangle 283 295 34 98 16 '#3E5A70'
            Add-SvgRectangle 475 274 66 132 27 '#172A3D'
            Add-SvgRectangle 466 285 59 121 24 '#2B465D'
            Add-SvgRectangle 482 295 34 98 16 '#547288'
            Add-SvgPath 'M 292 321 L 292 365' 'none' '#839DAF' 4
            Add-SvgEllipse 493 360 9 9 '#BDD5DF'
        }
        'camera' {
            Add-SvgPath 'M 245 243 L 285 243 L 306 207 L 375 207 L 397 243 L 551 243 L 567 265 L 567 397 L 551 417 L 247 417 L 229 397 L 229 264 Z' '#535D64' '#26323B' 3
            Add-SvgPath 'M 244 278 L 553 278 L 553 398 L 244 398 Z' '#303C44'
            Add-SvgRectangle 251 248 76 17 5 '#ACB6BA'
            Add-SvgRectangle 463 245 66 22 6 '#A3B3BA'
            Add-SvgRectangle 310 213 51 24 5 '#354650'
            Add-SvgRectangle 268 226 33 12 3 '#2C3943'
            Add-SvgEllipse 315 257 159 159 '#172A38' '#6D7F8A' 6
            Add-SvgEllipse 331 273 127 127 '#465C6A' '#112431' 9
            Add-SvgEllipse 346 288 97 97 '#1C3F56'
            Add-SvgEllipse 361 303 67 67 '#346A86'
            Add-SvgEllipse 374 316 41 41 '#173B54'
            Add-SvgPath 'M 357 317 C 367 293 400 288 419 307' 'none' '#9BC1CE' 7
            Add-SvgEllipse 505 297 12 12 '#C99572'
            Add-SvgRectangle 248 292 34 92 8 '#22313B'
            Add-SvgPath 'M 255 309 L 274 309 M 255 320 L 274 320 M 255 331 L 274 331 M 255 342 L 274 342 M 255 353 L 274 353' 'none' '#46555E' 3
        }
        'watch' {
            Add-SvgPath 'M 352 125 L 448 125 L 439 253 L 361 253 Z' '#AA7855' '#79573F' 3
            Add-SvgPath 'M 361 360 L 439 360 L 448 455 L 352 455 Z' '#B78560' '#79573F' 3
            Add-SvgPath 'M 368 135 L 376 242 M 432 135 L 424 242 M 375 369 L 367 444 M 425 369 L 433 444' 'none' '#D6AD86' 3
            Add-SvgRectangle 360 121 80 26 6 '#73543F'
            Add-SvgEllipse 319 215 162 162 '#AEB8B9' '#697B81' 4
            Add-SvgEllipse 329 225 142 142 '#F6F2E8' '#D3D2C9' 3
            Add-SvgEllipse 340 236 120 120 'none' '#D7DBD1' 1
            Add-SvgRectangle 479 283 12 25 4 '#7C9197'
            Add-SvgPath 'M 400 237 L 400 247 M 400 345 L 400 355 M 341 296 L 351 296 M 449 296 L 459 296' 'none' '#6A7A7B' 3
            Add-SvgPath 'M 368 245 L 373 253 M 432 245 L 427 253 M 350 265 L 358 269 M 442 269 L 450 265 M 351 327 L 359 323 M 442 323 L 450 327 M 369 347 L 374 339 M 427 339 L 432 347' 'none' '#A9B3AE' 2
            Add-SvgPath 'M 400 296 L 376 275 M 400 296 L 427 266' 'none' '#284554' 6
            Add-SvgPath 'M 400 305 L 400 253' 'none' '#BE7E5D' 2
            Add-SvgEllipse 394 290 12 12 '#284554'
            Add-SvgEllipse 396 412 8 8 '#79583F'
            Add-SvgEllipse 396 431 8 8 '#79583F'
        }
        'desk-lamp' {
            Add-SvgPath 'M 397 426 L 450 326 L 356 228' 'none' '#344E39' 18
            Add-SvgPath 'M 402 423 L 455 324 L 362 225' 'none' '#91A575' 7
            Add-SvgEllipse 430 309 36 36 '#344E39'
            Add-SvgEllipse 439 318 18 18 '#A8B58C'
            Add-SvgEllipse 341 211 33 33 '#344E39'
            Add-SvgPath 'M 308 169 L 368 192 L 371 241 L 273 271 L 256 246 Z' '#6F8857' '#344E39' 3
            Add-SvgPath 'M 280 244 L 364 217 L 371 241 L 273 271 Z' '#4E6C44'
            Add-SvgEllipse 266 248 103 31 '#DCD8AC' '#36533E' 3
            Add-SvgEllipse 289 252 56 17 '#FFF2C8'
            Add-SvgPath 'M 289 277 L 251 386 L 377 386 L 344 267 Z' '#E9E6C4'
            Add-SvgEllipse 327 421 148 28 '#344E39'
            Add-SvgPath 'M 334 423 C 348 398 451 398 468 423 Z' '#7F9867' '#344E39' 3
            Add-SvgEllipse 382 414 25 9 '#AFBB98'
            Add-SvgPath 'M 463 439 C 506 443 498 451 533 448' 'none' '#56695B' 3
        }
        'chair' {
            Add-SvgPath 'M 294 359 L 281 449 L 295 449 L 322 359 Z' '#8E654B'
            Add-SvgPath 'M 470 359 L 500 449 L 514 449 L 499 350 Z' '#8E654B'
            Add-SvgPath 'M 326 360 L 324 433 L 336 433 L 347 360 Z' '#B28B66'
            Add-SvgPath 'M 448 360 L 464 433 L 475 433 L 470 360 Z' '#B28B66'
            Add-SvgPath 'M 286 287 L 296 189 C 301 147 483 147 496 189 L 513 302 L 490 359 L 303 359 Z' '#3B7876' '#285B5E' 3
            Add-SvgPath 'M 310 285 L 317 199 C 323 176 471 176 478 199 L 488 285 Z' '#5A9390'
            Add-SvgPath 'M 317 202 C 350 189 441 189 477 202' 'none' '#7AABA5' 3
            Add-SvgRectangle 272 286 257 86 27 '#2D6668'
            Add-SvgRectangle 286 283 228 61 22 '#669B93'
            Add-SvgPath 'M 288 324 C 344 340 457 340 512 324' 'none' '#94B9AA' 3
            Add-SvgRectangle 262 270 43 94 19 '#3C7B77' '#285B5E' 3
            Add-SvgRectangle 495 270 43 94 19 '#3C7B77' '#285B5E' 3
            Add-SvgPath 'M 276 284 L 276 330 M 509 284 L 509 330' 'none' '#71A29B' 5
        }
        'backpack' {
            Add-SvgPath 'M 348 179 L 348 157 C 348 114 447 114 447 157 L 447 179' 'none' '#34495A' 16
            Add-SvgPath 'M 316 201 C 273 195 271 425 314 426 M 486 201 C 528 195 530 425 487 426' 'none' '#34495A' 20
            Add-SvgPath 'M 293 236 C 293 156 503 156 503 236 L 519 418 C 519 453 279 453 279 418 Z' '#C7795C' '#8B4F3F' 3
            Add-SvgPath 'M 308 239 C 308 179 488 179 488 239 L 496 407 C 496 430 302 430 302 407 Z' '#D89170'
            Add-SvgPath 'M 305 248 C 311 203 485 203 491 248' 'none' '#F0BE94' 6
            Add-SvgPath 'M 305 256 C 311 212 485 212 491 256' 'none' '#815043' 3
            Add-SvgRectangle 322 306 153 108 17 '#B96550' '#92503F' 3
            Add-SvgRectangle 327 307 143 30 13 '#CC8061'
            Add-SvgPath 'M 337 339 L 462 339' 'none' '#4B5156' 5
            Add-SvgRectangle 449 337 9 22 2 '#D8B57D'
            Add-SvgRectangle 380 245 37 36 6 '#E2B27D'
            Add-SvgPath 'M 392 250 L 405 250 L 405 263 L 392 263 Z' '#AB7354'
            Add-SvgPath 'M 317 280 L 313 404 M 485 280 L 489 404' 'none' '#EAA481' 3
        }
        'sneakers' {
            Add-SvgPath 'M 273 283 L 313 246 C 340 252 365 274 393 286 L 483 308 C 512 315 532 339 529 359 L 268 359 C 250 347 254 307 273 283 Z' '#DFE7DF' '#587368' 3
            Add-SvgPath 'M 273 283 L 293 314 L 335 316 L 313 246 Z' '#3E6956'
            Add-SvgPath 'M 263 343 L 529 343 L 529 367 C 458 376 310 377 263 367 Z' '#F7F2E4' '#A8B5A8' 3
            Add-SvgPath 'M 227 343 L 285 294 C 316 302 341 330 377 348 L 484 371 C 522 379 548 400 545 422 L 226 422 C 209 409 210 368 227 343 Z' '#F0EADB' '#74897B' 3
            Add-SvgPath 'M 227 343 L 254 375 L 304 378 L 285 294 Z' '#35664F'
            Add-SvgPath 'M 254 321 L 287 303 L 300 343 L 281 361 Z' '#4B7D60'
            Add-SvgPath 'M 330 336 L 349 350 L 379 359 L 388 382 L 358 377 L 317 350 Z' '#4E7E63'
            Add-SvgPath 'M 215 407 L 545 407 L 545 431 C 484 446 275 450 217 431 Z' '#FEF8E9' '#91A38F' 3
            Add-SvgPath 'M 231 426 C 313 437 455 436 529 425' 'none' '#CECFB8' 3
            Add-SvgPath 'M 305 323 L 326 316 M 316 336 L 338 329 M 330 348 L 351 341 M 344 358 L 366 352' 'none' '#FFF9E8' 7
            Add-SvgPath 'M 401 379 C 430 379 468 389 481 405 M 233 385 L 269 385' 'none' '#C8CDB8' 3
            Add-SvgEllipse 303 317 6 6 '#AABAA6'
            Add-SvgEllipse 315 330 6 6 '#AABAA6'
        }
        'coffee-set' {
            Add-SvgEllipse 258 426 274 26 '#BAC9D4'
            Add-SvgPath 'M 330 278 L 322 350 C 294 370 296 419 329 432 L 421 432 C 451 418 454 371 427 349 L 419 278 Z' '#88A7BD' '#3D627F' 3
            Add-SvgPath 'M 337 311 L 333 354 C 317 370 313 404 335 415 L 414 415 C 436 403 433 374 414 355 L 409 311 Z' '#BCB6A4'
            Add-SvgPath 'M 327 369 C 348 362 407 362 428 369 L 430 396 C 426 412 412 417 409 417 L 340 417 C 327 415 318 397 327 369 Z' '#855D45'
            Add-SvgPath 'M 343 330 L 340 355' 'none' '#D7E3E6' 7
            Add-SvgPath 'M 422 324 C 497 310 496 403 442 404' 'none' '#4E7592' 15
            Add-SvgPath 'M 422 324 C 487 316 488 393 447 394' 'none' '#9AB5C6' 6
            Add-SvgPath 'M 299 193 L 450 193 L 411 278 L 339 278 Z' '#416E8D' '#2E526F' 3
            Add-SvgEllipse 299 178 151 32 '#7EA3B8' '#2E526F' 3
            Add-SvgEllipse 313 185 123 16 '#D5CAB4'
            Add-SvgPath 'M 319 218 L 345 264 M 344 218 L 359 267 M 371 218 L 373 267 M 398 218 L 388 267 M 425 216 L 401 264' 'none' '#6A93AA' 4
            Add-SvgRectangle 329 276 94 14 5 '#2F536F'
            Add-SvgEllipse 472 428 100 17 '#A7B9C4'
            Add-SvgPath 'M 480 355 L 553 355 L 547 414 C 539 434 493 434 487 414 Z' '#557F9B' '#385E79' 3
            Add-SvgEllipse 480 347 73 17 '#9AB4C2' '#385E79' 3
            Add-SvgEllipse 488 351 57 10 '#76503D'
            Add-SvgPath 'M 554 366 C 588 362 587 407 550 405' 'none' '#385E79' 10
            Add-SvgPath 'M 512 320 C 492 307 532 298 515 284 M 532 330 C 516 316 551 308 537 294' 'none' '#9CADB1' 3
        }
    }

    Add-SvgText $item.title 43 511 26 '#18394A' $true
    Add-SvgText $item.category 44 550 15 '#617785'
    Add-SvgRectangle 570 543 188 27 13 '#FFFFFF'
    Add-SvgText 'DEMO ILLUSTRATION' 585 549 11 '#456476' $true
    $script:svg.Add('</svg>')
    [System.IO.File]::WriteAllText((Join-Path $OutputDirectory $item.vector),($script:svg -join "`n"),$utf8)
    $script:bitmap.Save((Join-Path $OutputDirectory $item.image),[System.Drawing.Imaging.ImageFormat]::Png)
    $script:g.Dispose(); $script:bitmap.Dispose()
    $item.Remove('background'); $item.Remove('halo')
    $item['width']=800; $item['height']=600
}
[System.IO.File]::WriteAllText((Join-Path $OutputDirectory 'manifest.json'),($manifest|ConvertTo-Json -Depth 4),$utf8)
[System.IO.File]::WriteAllText((Join-Path $OutputDirectory 'README.md'),"# BidSquare demo illustrations`n`nOriginal code-drawn illustrations, generated locally by bin/generate-demo-images.ps1. Each PNG and SVG is 800 x 600. The artwork is deliberately labeled DEMO ILLUSTRATION, contains no real brand, and is not a photograph or a claim about a real product. Public demo assets are separate from private seller uploads and do not enable or bypass upload storage permissions. Suggested EGP prices in manifest.json are synthetic demo values only.`n",$utf8)
Get-ChildItem $OutputDirectory -File | Select-Object Name,Length | ConvertTo-Json
