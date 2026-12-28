<?php
/** Uji SMTP lokal: MIME, dot stuffing, dan QUIT setelah server menerima DATA. */
require_once dirname(__DIR__) . '/includes/email_smtp.php';

$capture = tempnam(sys_get_temp_dir(), 'simkeu_mail_');
$logo = tempnam(sys_get_temp_dir(), 'simkeu_logo_');
file_put_contents($logo, base64_decode('R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs='));
$process = proc_open([PHP_BINARY, __DIR__ . '/mock_email_smtp_server.php', $capture],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
if (!is_resource($process)) throw new RuntimeException('Server SMTP tiruan tidak dapat dijalankan.');
try {
    stream_set_timeout($pipes[1], 10);
    $address = trim((string)fgets($pipes[1]));
    if (!preg_match('/^127\.0\.0\.1:(\d+)$/', $address, $matches)) {
        throw new RuntimeException('Server SMTP tiruan tidak siap.');
    }
    foreach (['SMTP_HOST=127.0.0.1', 'SMTP_PORT=' . $matches[1], 'SMTP_ENCRYPTION=none',
        'SMTP_USER=', 'SMTP_PASS=', 'MAIL_FROM_ADDRESS=test@example.com', 'MAIL_FROM_NAME=Koperasi Uji'] as $setting) {
        putenv($setting);
    }
    simkeuKirimEmailSmtp('anggota@example.com', 'Pengingat uji', "Baris pertama\n.Titik di awal\nBaris akhir",
        'Koperasi Uji', '<html><body>Halo anggota</body></html>', $logo);
    fclose($pipes[0]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $process = null;
    if ($exit !== 0) throw new RuntimeException('Server SMTP tiruan gagal: ' . $stderr);
    $message = file_get_contents($capture);
    foreach (['MIME-Version: 1.0', 'multipart/related', 'multipart/alternative',
        'Content-ID: <logo-koperasi>', '..Titik di awal', 'Halo anggota'] as $needle) {
        if (!str_contains($message, $needle)) throw new RuntimeException('Bagian email tidak ditemukan: ' . $needle);
    }
    if (preg_match('/(?<!\r)\n/', $message)) throw new RuntimeException('Akhir baris email bukan CRLF.');
    echo "SMTP lokal, MIME, dot stuffing, dan QUIT: OK\n";
} finally {
    if (is_resource($process)) proc_terminate($process);
    @unlink($capture);
    @unlink($logo);
}
