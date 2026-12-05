<?php
/** Minimal SMTP sender for plain-text cooperative reminders (TLS/SSL + AUTH LOGIN). */
function simkeuSmtpRead($socket, array $expected): string
{
    $response = '';
    do {
        $line = fgets($socket, 2048);
        if ($line === false) throw new RuntimeException('Koneksi SMTP terputus saat membaca respons.');
        $response .= $line;
        $more = strlen($line) >= 4 && $line[3] === '-';
        $code = (int)substr($line, 0, 3);
    } while ($more);
    if (!in_array($code, $expected, true)) {
        throw new RuntimeException('SMTP menolak perintah (kode ' . $code . ').');
    }
    return $response;
}

function simkeuSmtpCommand($socket, string $command, array $expected): string
{
    if (fwrite($socket, $command . "\r\n") === false) throw new RuntimeException('Gagal mengirim perintah SMTP.');
    return simkeuSmtpRead($socket, $expected);
}

function simkeuKirimEmailSmtp(string $to, string $subject, string $body, string $fromName = '', ?string $htmlBody = null, ?string $inlineImagePath = null): void
{
    $host = trim((string)(getenv('SMTP_HOST') ?: ''));
    $port = (int)(getenv('SMTP_PORT') ?: 587);
    $encryption = strtolower(trim((string)(getenv('SMTP_ENCRYPTION') ?: 'tls')));
    $username = (string)(getenv('SMTP_USER') ?: '');
    $password = (string)(getenv('SMTP_PASS') ?: '');
    $from = trim((string)(getenv('MAIL_FROM_ADDRESS') ?: $username));
    $configuredName = trim((string)(getenv('MAIL_FROM_NAME') ?: $fromName));

    if ($host === '' || $port < 1 || $port > 65535 || !in_array($encryption, ['tls','ssl','none'], true)) {
        throw new RuntimeException('Konfigurasi SMTP belum lengkap atau tidak valid.');
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Alamat email penerima/pengirim tidak valid.');
    }
    if (($username === '') !== ($password === '')) throw new RuntimeException('SMTP_USER dan SMTP_PASS harus diisi berpasangan.');

    $scheme = $encryption === 'ssl' ? 'ssl://' : 'tcp://';
    $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
    $socket = @stream_socket_client($scheme . $host . ':' . $port, $errno, $error, 20, STREAM_CLIENT_CONNECT, $context);
    if (!is_resource($socket)) throw new RuntimeException('Tidak dapat terhubung ke SMTP: ' . ($error ?: 'koneksi gagal'));
    stream_set_timeout($socket, 20);

    try {
        simkeuSmtpRead($socket, [220]);
        simkeuSmtpCommand($socket, 'EHLO simkeu-koperasi', [250]);
        if ($encryption === 'tls') {
            simkeuSmtpCommand($socket, 'STARTTLS', [220]);
            $crypto = stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($crypto !== true) throw new RuntimeException('Negosiasi TLS SMTP gagal.');
            simkeuSmtpCommand($socket, 'EHLO simkeu-koperasi', [250]);
        }
        if ($username !== '') {
            simkeuSmtpCommand($socket, 'AUTH LOGIN', [334]);
            simkeuSmtpCommand($socket, base64_encode($username), [334]);
            simkeuSmtpCommand($socket, base64_encode($password), [235]);
        }
        simkeuSmtpCommand($socket, 'MAIL FROM:<' . $from . '>', [250]);
        simkeuSmtpCommand($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
        simkeuSmtpCommand($socket, 'DATA', [354]);

        $safeName = trim(str_replace(["\r", "\n"], '', $configuredName));
        $encodedName = $safeName === '' ? $from : '=?UTF-8?B?' . base64_encode($safeName) . '?= <' . $from . '>';
        $encodedSubject = '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], '', $subject)) . '?=';
        $plainBody = str_replace(["\r\n", "\r"], "\n", $body);
        $plainBody = quoted_printable_encode($plainBody);
        $plainBody = str_replace("\n", "\r\n", $plainBody);
        $headers = [
            'Date: ' . date(DATE_RFC2822),
            'From: ' . $encodedName,
            'To: <' . $to . '>',
            'Subject: ' . $encodedSubject,
            'MIME-Version: 1.0',
        ];
        if ($htmlBody !== null) {
            $altBoundary = 'simkeu_alt_' . bin2hex(random_bytes(12));
            $hasInlineImage = $inlineImagePath !== null && is_file($inlineImagePath);
            $relatedBoundary = 'simkeu_rel_' . bin2hex(random_bytes(12));
            $headers[] = 'Content-Type: multipart/alternative; boundary="' . $altBoundary . '"';
            $htmlPart = $htmlBody;
            if ($hasInlineImage) {
                $htmlPart = str_replace('cid:logo-koperasi', 'cid:logo-koperasi', $htmlPart);
            }
            $message = implode("\r\n", $headers) . "\r\n\r\n"
                . '--' . $altBoundary . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
                . $plainBody . "\r\n"
                . '--' . $altBoundary . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
                . quoted_printable_encode($htmlPart) . "\r\n"
                . '--' . $altBoundary . "--";
            if ($hasInlineImage) {
                // multipart/related wraps the alternative parts and inline logo.
                $headers[count($headers)-1] = 'Content-Type: multipart/related; boundary="' . $relatedBoundary . '"';
                $message = implode("\r\n", $headers) . "\r\n\r\n"
                    . '--' . $relatedBoundary . "\r\nContent-Type: multipart/alternative; boundary=\"" . $altBoundary . "\"\r\n\r\n"
                    . '--' . $altBoundary . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
                    . $plainBody . "\r\n"
                    . '--' . $altBoundary . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
                    . quoted_printable_encode($htmlPart) . "\r\n"
                    . '--' . $altBoundary . "--\r\n"
                    . '--' . $relatedBoundary . "\r\nContent-Type: " . (mime_content_type($inlineImagePath) ?: 'image/png') . "; name=\"logo-koperasi\"\r\nContent-Transfer-Encoding: base64\r\nContent-ID: <logo-koperasi>\r\nContent-Disposition: inline; filename=\"logo-koperasi\"\r\n\r\n"
                    . chunk_split(base64_encode((string)file_get_contents($inlineImagePath)), 76, "\r\n")
                    . '--' . $relatedBoundary . '--';
            }
        } else {
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: quoted-printable';
            $message = implode("\r\n", $headers) . "\r\n\r\n" . $plainBody;
        }
        $message = preg_replace('/(^|\r\n)\./', '$1..', $message);
        if (fwrite($socket, $message . "\r\n.\r\n") === false) throw new RuntimeException('Gagal mengirim isi email.');
        simkeuSmtpRead($socket, [250]);
        simkeuSmtpCommand($socket, 'QUIT', [221]);
    } finally {
        fclose($socket);
    }
}
