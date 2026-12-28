<?php
/** Pengirim SMTP pengingat angsuran (TLS/SSL + AUTH LOGIN). */
class SimkeuSmtpDeliveryUnknown extends RuntimeException {}
function simkeuSmtpRead($socket, array $expected): string
{
    $response = '';
    do {
        $line = fgets($socket, 2048);
        if ($line === false) throw new RuntimeException('Koneksi SMTP terputus atau habis waktu saat membaca respons.');
        $response .= $line;
        $more = strlen($line) >= 4 && $line[3] === '-';
        $code = (int)substr($line, 0, 3);
    } while ($more);
    if (!in_array($code, $expected, true)) {
        if ($code === 534 || $code === 535) {
            $hint = strtolower((string)(getenv('SMTP_HOST') ?: '')) === 'smtp.gmail.com'
                ? ' Untuk Gmail gunakan Sandi Aplikasi 16 karakter, bukan sandi login akun.' : '';
            throw new RuntimeException('Autentikasi SMTP ditolak (kode ' . $code . ').' . $hint);
        }
        throw new RuntimeException('SMTP menolak perintah (kode ' . $code . ').');
    }
    return $response;
}

function simkeuSmtpCommand($socket, string $command, array $expected): string
{
    simkeuSmtpWrite($socket, $command . "\r\n");
    return simkeuSmtpRead($socket, $expected);
}

function simkeuSmtpWrite($socket, string $payload): void
{
    $length = strlen($payload);
    for ($offset = 0; $offset < $length;) {
        $written = fwrite($socket, substr($payload, $offset, 8192));
        if ($written === false || $written === 0 || stream_get_meta_data($socket)['timed_out']) {
            throw new RuntimeException('Koneksi SMTP terputus atau habis waktu saat mengirim data.');
        }
        $offset += $written;
    }
}

function simkeuSmtpQuotedPrintable(string $content): string
{
    $content = str_replace(["\r\n", "\r"], "\n", $content);
    return quoted_printable_encode(str_replace("\n", "\r\n", $content));
}

function simkeuSmtpConfig(): array
{
    $host = strtolower(trim((string)(getenv('SMTP_HOST') ?: '')));
    $port = (int)(getenv('SMTP_PORT') ?: 587);
    $encryption = strtolower(trim((string)(getenv('SMTP_ENCRYPTION') ?: 'tls')));
    $username = trim((string)(getenv('SMTP_USER') ?: ''));
    $password = (string)(getenv('SMTP_PASS') ?: '');
    $from = trim((string)(getenv('MAIL_FROM_ADDRESS') ?: $username));
    if ($host === '' || $port < 1 || $port > 65535 || !in_array($encryption, ['tls','ssl','none'], true)) {
        throw new RuntimeException('Konfigurasi SMTP belum lengkap atau tidak valid.');
    }
    if (($username === '') !== ($password === '')) throw new RuntimeException('SMTP_USER dan SMTP_PASS harus diisi berpasangan.');
    if ($username !== '' && $encryption === 'none') throw new RuntimeException('SMTP dengan autentikasi wajib memakai TLS atau SSL.');
    if ($host === 'smtp.gmail.com') {
        $password = preg_replace('/\s+/', '', $password);
        if (!filter_var($username, FILTER_VALIDATE_EMAIL) || $from !== $username) {
            throw new RuntimeException('SMTP_USER dan MAIL_FROM_ADDRESS harus berisi alamat Gmail pengirim yang sama.');
        }
        if (strlen($password) !== 16) throw new RuntimeException('SMTP_PASS Gmail harus berisi Sandi Aplikasi 16 karakter.');
        if (!(($port === 587 && $encryption === 'tls') || ($port === 465 && $encryption === 'ssl'))) {
            throw new RuntimeException('Gmail SMTP memakai port 587/TLS atau 465/SSL.');
        }
    }
    return compact('host','port','encryption','username','password','from');
}

function simkeuSmtpConnect(array $config)
{
    $host = $config['host'];
    $scheme = $config['encryption'] === 'ssl' ? 'ssl://' : 'tcp://';
    $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
    $socket = @stream_socket_client($scheme . $host . ':' . $config['port'], $errno, $error, 20, STREAM_CLIENT_CONNECT, $context);
    if (!is_resource($socket)) throw new RuntimeException('Tidak dapat terhubung ke SMTP: ' . ($error ?: 'koneksi gagal'));
    stream_set_timeout($socket, 20);
    try {
        simkeuSmtpRead($socket, [220]);
        simkeuSmtpCommand($socket, 'EHLO simkeu-koperasi', [250]);
        if ($config['encryption'] === 'tls') {
            simkeuSmtpCommand($socket, 'STARTTLS', [220]);
            if (stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                throw new RuntimeException('Negosiasi TLS SMTP gagal.');
            }
            simkeuSmtpCommand($socket, 'EHLO simkeu-koperasi', [250]);
        }
        if ($config['username'] !== '') {
            simkeuSmtpCommand($socket, 'AUTH LOGIN', [334]);
            simkeuSmtpCommand($socket, base64_encode($config['username']), [334]);
            simkeuSmtpCommand($socket, base64_encode($config['password']), [235]);
        }
        return $socket;
    } catch (Throwable $e) {
        fclose($socket);
        throw $e;
    }
}

/** Uji koneksi dan autentikasi tanpa mengirim pesan atau membaca database. */
function simkeuCekEmailSmtp(): void
{
    $socket = simkeuSmtpConnect(simkeuSmtpConfig());
    try { simkeuSmtpCommand($socket, 'QUIT', [221]); }
    finally { fclose($socket); }
}

function simkeuKirimEmailSmtp(string $to, string $subject, string $body, string $fromName = '', ?string $htmlBody = null, ?string $inlineImagePath = null): void
{
    $config = simkeuSmtpConfig();
    $from = $config['from'];
    $configuredName = trim((string)(getenv('MAIL_FROM_NAME') ?: $fromName));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Alamat email penerima/pengirim tidak valid.');
    }
    $socket = simkeuSmtpConnect($config);
    try {
        simkeuSmtpCommand($socket, 'MAIL FROM:<' . $from . '>', [250]);
        simkeuSmtpCommand($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
        simkeuSmtpCommand($socket, 'DATA', [354]);

        $safeName = trim(str_replace(["\r", "\n"], '', $configuredName));
        $encodedName = $safeName === '' ? $from : '=?UTF-8?B?' . base64_encode($safeName) . '?= <' . $from . '>';
        $encodedSubject = '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], '', $subject)) . '?=';
        $plainBody = simkeuSmtpQuotedPrintable($body);
        $headers = [
            'Date: ' . date(DATE_RFC2822),
            'From: ' . $encodedName,
            'To: <' . $to . '>',
            'Subject: ' . $encodedSubject,
            'MIME-Version: 1.0',
        ];
        if ($htmlBody !== null) {
            $altBoundary = 'simkeu_alt_' . bin2hex(random_bytes(12));
            $inlineImageData = $inlineImagePath !== null && is_file($inlineImagePath) && filesize($inlineImagePath) <= 5 * 1024 * 1024
                ? @file_get_contents($inlineImagePath) : false;
            $hasInlineImage = $inlineImageData !== false;
            $imageInfo = $hasInlineImage ? @getimagesize($inlineImagePath) : false;
            $inlineMime = is_array($imageInfo) && in_array($imageInfo['mime'] ?? '', ['image/png', 'image/jpeg', 'image/gif'], true)
                ? $imageInfo['mime'] : 'image/png';
            $relatedBoundary = 'simkeu_rel_' . bin2hex(random_bytes(12));
            $headers[] = 'Content-Type: multipart/alternative; boundary="' . $altBoundary . '"';
            $htmlPart = simkeuSmtpQuotedPrintable($htmlBody);
            $message = implode("\r\n", $headers) . "\r\n\r\n"
                . '--' . $altBoundary . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
                . $plainBody . "\r\n"
                . '--' . $altBoundary . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
                . $htmlPart . "\r\n"
                . '--' . $altBoundary . "--";
            if ($hasInlineImage) {
                // multipart/related wraps the alternative parts and inline logo.
                $headers[count($headers)-1] = 'Content-Type: multipart/related; boundary="' . $relatedBoundary . '"';
                $message = implode("\r\n", $headers) . "\r\n\r\n"
                    . '--' . $relatedBoundary . "\r\nContent-Type: multipart/alternative; boundary=\"" . $altBoundary . "\"\r\n\r\n"
                    . '--' . $altBoundary . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
                    . $plainBody . "\r\n"
                    . '--' . $altBoundary . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
                    . $htmlPart . "\r\n"
                    . '--' . $altBoundary . "--\r\n"
                    . '--' . $relatedBoundary . "\r\nContent-Type: " . $inlineMime . "; name=\"logo-koperasi\"\r\nContent-Transfer-Encoding: base64\r\nContent-ID: <logo-koperasi>\r\nContent-Disposition: inline; filename=\"logo-koperasi\"\r\n\r\n"
                    . chunk_split(base64_encode($inlineImageData), 76, "\r\n")
                    . '--' . $relatedBoundary . '--';
            }
        } else {
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: quoted-printable';
            $message = implode("\r\n", $headers) . "\r\n\r\n" . $plainBody;
        }
        $message = preg_replace('/(^|\r\n)\./', '$1..', $message);
        try {
            simkeuSmtpWrite($socket, $message . "\r\n.\r\n");
            simkeuSmtpRead($socket, [250]);
        } catch (Throwable $e) {
            throw new SimkeuSmtpDeliveryUnknown('Status penerimaan pesan oleh SMTP tidak pasti. Periksa log/server email sebelum mengirim ulang.', 0, $e);
        }
        // Respons 250 berarti server menerima pesan. Kegagalan QUIT tidak membatalkannya.
        try { simkeuSmtpCommand($socket, 'QUIT', [221]); } catch (Throwable $ignored) {}
    } finally {
        fclose($socket);
    }
}
