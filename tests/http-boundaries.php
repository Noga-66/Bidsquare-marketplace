<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
$runtime = $root . '/storage/local-runtime/boundaries-' . bin2hex(random_bytes(6));
if (!mkdir($runtime, 0770, true) && !is_dir($runtime)) { throw new RuntimeException('Cannot create boundary artifacts.'); }
$listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($listener === false) { throw new RuntimeException('Cannot reserve loopback port.'); }
$address = stream_socket_get_name($listener, false); fclose($listener);
$port = (int) substr(strrchr($address, ':'), 1);
$environment = getenv(); $environment['BIDSQUARE_BOUNDARY_LOGS'] = $runtime . '/logs';
$server = proc_open(array(PHP_BINARY, '-d', 'display_errors=0', '-d', 'post_max_size=6M', '-d', 'upload_max_filesize=5M',
    '-S', '127.0.0.1:' . $port, $root . '/tests/fixtures/http-boundary-router.php'),
    array(0=>array('pipe','r'),1=>array('file',$runtime.'/server-out.log','a'),2=>array('file',$runtime.'/server-error.log','a')), $pipes, $root, $environment);
if (!is_resource($server)) { throw new RuntimeException('Cannot start boundary server.'); }
fclose($pipes[0]);
$passed = 0;
function boundaryRequest(int $port, string $method, string $path, array $headers = array(), string $body = ''): array {
    $socket = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 2);
    if ($socket === false) { throw new RuntimeException('Boundary connection failed.'); }
    stream_set_timeout($socket, 3);
    $request = $method . ' ' . $path . " HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n";
    foreach ($headers as $name=>$value) { $request .= $name . ': ' . $value . "\r\n"; }
    $request .= "\r\n" . $body;
    $offset=0; while($offset<strlen($request)){ $written=fwrite($socket,substr($request,$offset)); if($written===false||$written===0){throw new RuntimeException('Boundary send failed.');} $offset+=$written; }
    stream_socket_shutdown($socket, STREAM_SHUT_WR);
    $raw = stream_get_contents($socket); fclose($socket);
    $parts=explode("\r\n\r\n",(string)$raw,2); $head=$parts[0]??'';
    preg_match('~^HTTP/\S+ ([0-9]{3})~',$head,$status);
    return array('status'=>(int)($status[1]??0),'head'=>$head,'body'=>$parts[1]??'');
}
function boundaryCheck(bool $ok,string $label): void {
    global $passed;
    if(!$ok){throw new RuntimeException('FAIL: '.$label);}
    $passed++; fwrite(STDOUT,'PASS: '.$label.PHP_EOL);
}
try {
    for($n=0;$n<60;$n++){
        $probe=@stream_socket_client('tcp://127.0.0.1:'.$port,$errno,$error,0.1);
        if(is_resource($probe)){fclose($probe);break;} usleep(50000);
    }
    $ok=boundaryRequest($port,'POST','/echo',array('Content-Type'=>'text/plain','Content-Length'=>'128'),str_repeat('x',128));
    boundaryCheck($ok['status']===200,'Ordinary request accepts its exact configured body limit');
    $large=boundaryRequest($port,'POST','/echo',array('Content-Type'=>'text/plain','Content-Length'=>'129'),str_repeat('x',129));
    boundaryCheck($large['status']===413&&strpos($large['head'],'X-Request-Id:')!==false,'Oversized ordinary request returns generic correlated 413');
    $multi="--boundary\r\nContent-Disposition: form-data; name=\"field\"\r\n\r\n".str_repeat('x',180)."\r\n--boundary--\r\n";
    $headers=array('Content-Type'=>'multipart/form-data; boundary=boundary','Content-Length'=>(string)strlen($multi));
    boundaryCheck(boundaryRequest($port,'POST','/echo',$headers,$multi)['status']===413,'Multipart cannot raise ordinary endpoint body limit');
    boundaryCheck(boundaryRequest($port,'POST','/products/images/add',$headers,$multi)['status']===200,'Image endpoint accepts a bounded multipart request');
    boundaryCheck(boundaryRequest($port,'POST','/admin/products/images/add',$headers,$multi)['status']===200,'Administrator photo uploads use the same bounded multipart allowance');
    boundaryCheck(boundaryRequest($port,'POST','/admin/products/images/remove',$headers,$multi)['status']===413,'Photo removal retains the ordinary request limit');
    boundaryCheck(boundaryRequest($port,'POST','/echo',array('Content-Type'=>'multipart/form-data; boundary=boundary'))['status']===413,'Multipart without Content-Length fails closed');
    $malformed=boundaryRequest($port,'POST','/echo',array('Content-Type'=>'multipart/form-data; boundary=boundary','Content-Length'=>'invalid'));
    boundaryCheck(in_array($malformed['status'],array(0,400,413),true),'Malformed multipart framing is rejected or connection is closed');
    $chunked=boundaryRequest($port,'POST','/echo',array('Content-Type'=>'multipart/form-data; boundary=boundary','Transfer-Encoding'=>'chunked'),"0\r\n\r\n");
    boundaryCheck(in_array($chunked['status'],array(400,413,501),true),'Chunked multipart fails closed');
    foreach(array('/ready'=>200,'/missing'=>404,'/error'=>500,'/echo'=>405) as $path=>$status){
        $response=boundaryRequest($port,'HEAD',$path);
        boundaryCheck($response['status']===$status&&$response['body']==='','HEAD '.$path.' returns expected status without body');
    }
    $denied=boundaryRequest($port,'POST','/ready',array('Content-Length'=>'0'));
    boundaryCheck($denied['status']===405&&preg_match('/^Allow:.*GET.*HEAD/im',$denied['head'])===1,'GET route advertises implicit HEAD in Allow header');
    $errorResponse=boundaryRequest($port,'GET','/error');
    boundaryCheck($errorResponse['status']===500&&strpos($errorResponse['body'],'Private boundary fixture detail')===false&&stripos($errorResponse['head'],'Cache-Control: no-store')!==false,'Unhandled errors hide details and disable caching');
    fwrite(STDOUT,'HTTP boundary checks completed: '.$passed.' passed; no database used.'.PHP_EOL);
} finally { proc_terminate($server); proc_close($server); }
