<?php

// The server side of tests/Support/StartTlsServer: prints the port it
// listens on, sends argv[1] in the clear, waits for the client to have said
// argv[3], takes the TLS handshake, sends argv[2] encrypted, and stays until
// the client hangs up, or with argv[4] set until it says anything more.

$key = openssl_pkey_new(['private_key_bits' => 2048]);
$certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 1);
openssl_x509_export($certificate, $certificatePem);
openssl_pkey_export($key, $keyPem);

$pem = tempnam(sys_get_temp_dir(), 'starttls');
file_put_contents($pem, $certificatePem.$keyPem);

$listener = stream_socket_server(
    'tcp://127.0.0.1:0',
    $errno,
    $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(['ssl' => ['local_cert' => $pem]]),
);
echo substr(strrchr(stream_socket_get_name($listener, false), ':'), 1), "\n";

$client = stream_socket_accept($listener, 10);
fwrite($client, $argv[1]);

// Unbuffered: the handshake may already be on the wire behind the commands,
// and it has to be read by OpenSSL, off the socket.
stream_set_read_buffer($client, 0);

for ($heard = ''; strlen($heard) < strlen($argv[3]);) {
    $heard .= fread($client, strlen($argv[3]) - strlen($heard));
}

stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
unlink($pem);
fwrite($client, $argv[2]);

if ($argv[4] !== '') {
    $readable = [$client];
    $write = $except = null;
    stream_select($readable, $write, $except, null);

    // Killed, so that no TLS goodbye goes out, and with the command unread,
    // which makes the kernel reset the connection rather than end it.
    exec('kill -9 '.getmypid());
}

while (!feof($client)) {
    fread($client, 8192);
}
