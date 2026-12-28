<?php
/** Uji Gmail/SMTP tanpa database. Pengiriman hanya bila --send-to diberikan. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Akses ditolak.');
}
require_once dirname(__DIR__) . '/config/env.php';
require_once dirname(__DIR__) . '/includes/email_smtp.php';
date_default_timezone_set('Asia/Jakarta');

$recipient = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--send-to=')) {
        $recipient = substr($arg, strlen('--send-to='));
    } elseif ($arg !== '--check') {
        fwrite(STDERR, "Gunakan --check atau --send-to=alamat@email.com\n");
        exit(2);
    }
}
if ($recipient !== null && !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Alamat penerima uji tidak valid.\n");
    exit(2);
}
try {
    if ($recipient === null) {
        simkeuCekEmailSmtp();
        echo "Koneksi TLS dan autentikasi SMTP berhasil. Tidak ada email yang dikirim.\n";
    } else {
        $subject = '[UJI COBA] Pengiriman email Simkeu';
        $body = "Ini adalah uji coba pengiriman email Simkeu. Bukan tagihan atau pengingat jatuh tempo.\nWaktu: " . date('d/m/Y H:i') . " WIB\n";
        $html = '<!doctype html><html><body><h2>Uji coba email Simkeu</h2><p>Ini hanya tes pengiriman SMTP. Bukan tagihan atau pengingat jatuh tempo.</p></body></html>';
        simkeuKirimEmailSmtp($recipient, $subject, $body, 'Modal Prima Sejahtera', $html);
        echo "Server SMTP menerima email uji. Periksa kotak masuk penerima.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Uji SMTP gagal: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
