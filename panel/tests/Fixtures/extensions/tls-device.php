<?php

/* A device with a certificate of its own. Prints its port and public key, then answers until it is stopped.
   With "weak" instead of a port it prefers DHE with 1024 bits, as older controllers do. */

declare(strict_types=1);

$key = openssl_pkey_new(['private_key_bits' => 2048]);
$certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'device'], $key), null, $key, 9);
openssl_x509_export($certificate, $pem);
openssl_pkey_export($key, $private);
$file = (string) tempnam(sys_get_temp_dir(), 'dev');
file_put_contents($file, $pem.$private);
$options = ['local_cert' => $file];
$weak = ($argv[1] ?? '') === 'weak';
if ($weak) {
    // The 1024-bit group of RFC 2409 §6.2, as DER: a sequence of the prime and the generator 2.
    $prime = hex2bin('00FFFFFFFFFFFFFFFFC90FDAA22168C234C4C6628B80DC1CD129024E088A67CC74020BBEA63B139B22514A08798E3404DDEF9519B3CD3A431B302B0A6DF25F14374FE1356D6D51C245E485B576625E7EC6F44C42E9A637ED6B0BFF5CB6F406B7EDEE386BFB5A899FA5AE9F24117C4B1FE649286651ECE65381FFFFFFFFFFFFFFFF');
    file_put_contents($file.'.dh', "-----BEGIN DH PARAMETERS-----\n".chunk_split(base64_encode("\x30\x81\x87\x02\x81\x81".$prime."\x02\x01\x02"), 64, "\n")."-----END DH PARAMETERS-----\n");
    $options += ['dh_param' => $file.'.dh', 'ciphers' => 'DHE-RSA-AES128-GCM-SHA256:AES128-GCM-SHA256:@SECLEVEL=0', 'honor_cipher_order' => true, 'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER];
}
register_shutdown_function(function () use ($file): void {
    @unlink($file);
    @unlink($file.'.dh');
});
$server = stream_socket_server('ssl://0.0.0.0:'.($weak ? 0 : $argv[1] ?? 0), $code, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => $options]));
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
