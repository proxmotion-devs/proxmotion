<?php

/* A device with a certificate of its own. Prints its port and public key, then answers until it is stopped. */

declare(strict_types=1);

$key = openssl_pkey_new(['private_key_bits' => 2048]);
$certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'device'], $key), null, $key, 9);
openssl_x509_export($certificate, $pem);
openssl_pkey_export($key, $private);
$file = (string) tempnam(sys_get_temp_dir(), 'dev');
file_put_contents($file, $pem.$private);
register_shutdown_function(fn () => @unlink($file));
$server = stream_socket_server('ssl://0.0.0.0:'.($argv[1] ?? 0), $code, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $file]]));
$der = base64_decode((string) preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']));
echo substr((string) strrchr(stream_socket_get_name($server, false), ':'), 1).' sha256//'.base64_encode(hash('sha256', $der, true))."\n";
flush();
$recorded = isset($argv[2]) ? json_decode((string) file_get_contents($argv[2]), true) : [];

while (true) {
    $client = @stream_socket_accept($server, 60);
    if ($client === false) {
        continue; // A client that did not trust the certificate.
    }
    $head = '';
    while (($line = fgets($client)) !== false && trim($line) !== '') {
        $head .= $line;
    }
    [$method, $path] = [...explode(' ', $head), '', ''];
    $length = preg_match('/^Content-Length: (\d+)/mi', $head, $m) === 1 ? (int) $m[1] : 0;
    $body = $length > 0 ? (string) stream_get_contents($client, $length) : '';
    preg_match('/^X-Auth-Token: (\S+)/mi', $head, $token);
    [$status, $extra, $answer] = match (true) {
        isset($recorded["{$method} {$path}"]) => str_contains($head, 'Basic '.base64_encode('reader:secret'))
            ? ['200 OK', '', (string) json_encode($recorded["{$method} {$path}"]['json'])] : ['401 Unauthorized', '', ''],
        $path === '/large' => ['200 OK', '', str_repeat('x', 5_000_000)],
        $path === '/moved' => ['302 Found', "Location: http://192.0.2.1/\r\n", ''],
        $path === '/digest' => str_contains($head, 'Digest username="reader"') ? ['200 OK', '', 'in'] : ['401 Unauthorized', "WWW-Authenticate: Digest realm=\"d\", nonce=\"n\", qop=\"auth\"\r\n", ''],
        default => ['200 OK', '', $body],
    };
    @fwrite($client, "HTTP/1.1 {$status}\r\n{$extra}X-Seen: {$method} {$path} ".($token[1] ?? '')."\r\nContent-Length: ".strlen($answer)."\r\nConnection: close\r\n\r\n{$answer}");
    fclose($client);
}
