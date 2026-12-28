<?php
/** Pengingat angsuran via email pada H-7 dan H-1. Jalankan sekali sehari lewat Cron Job. */
require_once dirname(__DIR__) . '/config/env.php';

if (PHP_SAPI !== 'cli') {
    $expected = getenv('CRON_SECRET') ?: '';
    $provided = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
    if ($expected === '' || !hash_equals($expected, $provided)) {
        http_response_code(403);
        exit('Akses ditolak.');
    }
    header('Content-Type: application/json; charset=utf-8');
}

date_default_timezone_set('Asia/Jakarta');
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/email_smtp.php';

$db = (new Database())->getConnection();
$db->exec("SET time_zone = '+07:00'");
$logTable = $db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='email_pengingat_log' LIMIT 1")->fetchColumn();
if ($logTable === false) {
    throw new RuntimeException('Tabel email_pengingat_log belum ada. Jalankan MIGRASI_UNIVERSAL.sql sebelum cron email.');
}
$logStatusType = (string)$db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='email_pengingat_log' AND COLUMN_NAME='status'")->fetchColumn();
if (!str_contains($logStatusType, "'mengirim'") || !str_contains($logStatusType, "'perlu_cek'")) {
    throw new RuntimeException('Status log email belum diperbarui. Jalankan MIGRASI_UNIVERSAL.sql sebelum cron email.');
}

$profil = $db->query('SELECT * FROM koperasi WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
$namaKoperasi = trim((string)($profil['nama'] ?? '')) ?: 'Koperasi';
$alamatKoperasi = trim((string)($profil['alamat'] ?? ''));
$teleponKoperasi = trim((string)($profil['telepon'] ?? ''));
$logoName = trim((string)($profil['logo'] ?? ''));
if ($logoName === '' || !is_file(dirname(__DIR__) . '/uploads/logo/' . basename($logoName))) {
    $logoName = trim((string)($profil['logo_pdf'] ?? ''));
}
$logoPath = $logoName !== '' && is_file(dirname(__DIR__) . '/uploads/logo/' . basename($logoName))
    ? dirname(__DIR__) . '/uploads/logo/' . basename($logoName) : null;
$htmlEsc = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$buatHtml = static function(array $row, string $tanggal, string $jumlah, bool $ujiCoba) use ($namaKoperasi, $alamatKoperasi, $teleponKoperasi, $logoPath, $htmlEsc): string {
    $label = $ujiCoba ? '<div style="margin:18px 0;padding:11px 14px;border-radius:8px;background:#fff3cd;color:#795600;font-weight:700">UJI COBA EMAIL — BUKAN TAGIHAN</div>' : '';
    $logo = $logoPath !== null
        ? '<img src="cid:logo-koperasi" alt="Logo ' . $htmlEsc($namaKoperasi) . '" width="58" height="58" style="width:58px;height:58px;object-fit:contain;border-radius:10px;background:#fff;padding:5px">'
        : '<div style="width:58px;height:58px;line-height:58px;text-align:center;border-radius:10px;background:#fff;color:#07543f;font-weight:800;font-size:18px">MPS</div>';
    return '<!doctype html><html><body style="margin:0;padding:24px 10px;background:#f1f5f4;font-family:Arial,Helvetica,sans-serif;color:#24332e">'
        . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="max-width:620px;margin:0 auto;background:#fff;border:1px solid #dce7e2;border-radius:14px;overflow:hidden">'
        . '<tr><td style="padding:22px 26px;background:#07543f;color:#fff"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td style="vertical-align:middle;padding-right:14px">' . $logo . '</td><td style="vertical-align:middle"><div style="font-size:19px;line-height:1.3;font-weight:700">' . $htmlEsc($namaKoperasi) . '</div><div style="margin-top:4px;color:#d4e9df;font-size:13px">Pengingat angsuran</div></td></tr></table></td></tr>'
        . '<tr><td style="padding:22px 26px 8px;font-size:15px;line-height:1.65">' . $label . '<p style="margin:0 0 14px">Yth. <strong>' . $htmlEsc($row['nama_lengkap'] ?? '') . '</strong>,</p><p style="margin:0 0 18px">Kami mengingatkan bahwa angsuran pinjaman Anda akan jatuh tempo pada <strong>' . $htmlEsc($tanggal) . '</strong>. Mohon lakukan pembayaran sesuai jadwal.</p>'
        . '<div style="padding:16px 18px;background:#f6faf8;border:1px solid #e0ebe6;border-radius:10px"><div style="font-size:12px;color:#62736c;text-transform:uppercase;letter-spacing:.5px;font-weight:700;margin-bottom:9px">Rincian angsuran</div><table role="presentation" cellpadding="5" cellspacing="0" border="0" width="100%" style="font-size:14px"><tr><td style="color:#62736c">Kode pinjaman</td><td align="right"><strong>' . $htmlEsc($row['kode_pinjaman'] ?? '') . '</strong></td></tr><tr><td style="color:#62736c">Angsuran ke</td><td align="right"><strong>' . $htmlEsc($row['angsuran_ke'] ?? '') . '</strong></td></tr><tr><td style="color:#62736c">Nominal tersisa</td><td align="right" style="color:#07543f;font-size:17px"><strong>' . $htmlEsc($jumlah) . '</strong></td></tr></table></div>'
        . '<p style="margin:18px 0 0;color:#53645d;font-size:13px">Jika pembayaran sudah dilakukan, silakan abaikan email ini.</p></td></tr>'
        . '<tr><td style="padding:18px 26px 22px;border-top:1px solid #e6eeea;color:#607168;font-size:12px;line-height:1.6">Salam,<br><strong style="color:#24332e">' . $htmlEsc($namaKoperasi) . '</strong>'
        . ($alamatKoperasi !== '' ? '<br>' . $htmlEsc($alamatKoperasi) : '') . ($teleponKoperasi !== '' ? '<br>Telp. ' . $htmlEsc($teleponKoperasi) : '')
        . '<br><span style="color:#87958e">Email otomatis, mohon tidak membalas.</span></td></tr></table></body></html>';
};
$testMemberId = 0;
foreach ($argv ?? [] as $arg) {
    if (preg_match('/^--test-member=(\d+)$/', (string)$arg, $match)) {
        $testMemberId = (int)$match[1];
    }
}

// Uji SMTP yang aman: hanya ke anggota yang dipilih, tanpa mengubah jadwal,
// membuat log pengingat, atau mengirim kepada anggota lain.
if (PHP_SAPI === 'cli' && $testMemberId > 0) {
    $testQuery = $db->prepare("SELECT ag.nama_lengkap, ag.email, p.kode_pinjaman,
            a.angsuran_ke, a.tanggal_jatuh_tempo,
            GREATEST(COALESCE(a.jumlah_angsuran,0)-COALESCE(a.jumlah_terbayar,0),0) AS nominal_sisa
        FROM anggota ag
        JOIN pinjaman p ON p.anggota_id=ag.id AND p.status='aktif'
        JOIN angsuran a ON a.pinjaman_id=p.id AND a.status<>'lunas'
          AND COALESCE(a.jumlah_terbayar,0)<COALESCE(a.jumlah_angsuran,0)
        WHERE ag.id=? AND TRIM(COALESCE(ag.email,''))<>''
        ORDER BY a.tanggal_jatuh_tempo,a.id LIMIT 1");
    $testQuery->execute([$testMemberId]);
    $testRow = $testQuery->fetch(PDO::FETCH_ASSOC);
    if (!$testRow || !filter_var(trim((string)$testRow['email']), FILTER_VALIDATE_EMAIL)) {
        fwrite(STDERR, "Data anggota/email atau angsuran aktif tidak ditemukan.\n");
        exit(2);
    }
    $tanggal = date('d-m-Y', strtotime((string)$testRow['tanggal_jatuh_tempo']));
    $jumlah = 'Rp ' . number_format((float)$testRow['nominal_sisa'], 0, ',', '.');
    $subject = '[UJI COBA] Email pengingat angsuran - ' . $namaKoperasi;
    $body = "UJI COBA EMAIL - BUKAN TAGIHAN\n\n"
        . "Email ini dikirim untuk menguji konfigurasi pengiriman email koperasi. Tidak diperlukan tindakan pembayaran.\n\n"
        . "Contoh data angsuran aktif:\n"
        . "Nama: {$testRow['nama_lengkap']}\nPinjaman: {$testRow['kode_pinjaman']}\n"
        . "Angsuran ke: {$testRow['angsuran_ke']}\nJatuh tempo: {$tanggal}\nNominal tersisa: {$jumlah}\n\n"
        . "Salam,\n{$namaKoperasi}";
    try {
        simkeuKirimEmailSmtp(trim((string)$testRow['email']), $subject, $body, $namaKoperasi,
            $buatHtml($testRow, $tanggal, $jumlah, true), $logoPath);
        echo json_encode(['ok'=>true,'mode'=>'uji_coba','anggota'=>$testRow['nama_lengkap'],
            'penerima'=>preg_replace('/(^.).*(@.*$)/', '$1***$2', trim((string)$testRow['email'])),
            'jadwal_angsuran'=> $testRow['tanggal_jatuh_tempo']], JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT) . PHP_EOL;
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Pengiriman uji coba gagal: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}

$lockName = 'simkeu_mail_' . substr(hash('sha256', (string)$db->query('SELECT DATABASE()')->fetchColumn()), 0, 32);
$lockQuery = $db->prepare('SELECT GET_LOCK(?, 0)');
$lockQuery->execute([$lockName]);
if ((int)$lockQuery->fetchColumn() !== 1) {
    echo json_encode(['ok'=>true, 'status'=>'sedang_berjalan', 'terkirim'=>0], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit(0);
}

$sql = "SELECT a.id,a.angsuran_ke,a.tanggal_jatuh_tempo,
        GREATEST(COALESCE(a.jumlah_angsuran,0)-COALESCE(a.jumlah_terbayar,0),0) AS nominal_sisa,
        DATEDIFF(a.tanggal_jatuh_tempo,CURDATE()) AS hari_sebelum,
        p.kode_pinjaman,ag.nama_lengkap,TRIM(COALESCE(ag.email,'')) AS email
    FROM angsuran a
    JOIN pinjaman p ON p.id=a.pinjaman_id
    JOIN anggota ag ON ag.id=p.anggota_id
    LEFT JOIN email_pengingat_log l
      ON l.angsuran_id=a.id AND l.tanggal_jadwal=a.tanggal_jatuh_tempo
     AND l.hari_sebelum=DATEDIFF(a.tanggal_jatuh_tempo,CURDATE()) AND l.status<>'gagal'
    WHERE p.status='aktif' AND a.status<>'lunas'
      AND COALESCE(a.jumlah_terbayar,0)<COALESCE(a.jumlah_angsuran,0)
      AND DATEDIFF(a.tanggal_jatuh_tempo,CURDATE()) IN (7,1)
      AND l.id IS NULL
    ORDER BY a.tanggal_jatuh_tempo,a.id";
$rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
$reserve = $db->prepare("INSERT INTO email_pengingat_log
    (angsuran_id,tanggal_jadwal,hari_sebelum,alamat_email,status,error_message,percobaan,sent_at)
    VALUES (?,?,?,?,'mengirim',NULL,1,NULL)
    ON DUPLICATE KEY UPDATE alamat_email=VALUES(alamat_email),status='mengirim',
      error_message=NULL,percobaan=percobaan+1,sent_at=NULL");
$save = $db->prepare("UPDATE email_pengingat_log SET status=?,error_message=?,sent_at=?
    WHERE angsuran_id=? AND tanggal_jadwal=? AND hari_sebelum=? AND status='mengirim'");
$sent = 0;
$failed = 0;
$skipped = 0;
$errors = [];

foreach ($rows as $row) {
    $email = trim((string)$row['email']);
    if ($email === '') { $skipped++; continue; }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $skipped++;
        $errors[] = $row['kode_pinjaman'] . ': email anggota tidak valid';
        continue;
    }
    $hari = (int)$row['hari_sebelum'];
    $tanggal = date('d-m-Y', strtotime((string)$row['tanggal_jatuh_tempo']));
    $jumlah = 'Rp ' . number_format((float)$row['nominal_sisa'], 0, ',', '.');
    $subject = 'Pengingat angsuran ' . $hari . ' hari lagi - ' . $namaKoperasi;
    $body = "Yth. {$row['nama_lengkap']},\n\n"
        . "Ini pengingat bahwa angsuran pinjaman Anda akan jatuh tempo dalam {$hari} hari, pada {$tanggal}.\n"
        . "Pinjaman: {$row['kode_pinjaman']}\nAngsuran ke: {$row['angsuran_ke']}\nNominal tersisa: {$jumlah}\n\n"
        . "Silakan melakukan pembayaran sebelum tanggal jatuh tempo. Jika pembayaran sudah dilakukan, abaikan pesan ini.\n\n"
        . "Salam,\n{$namaKoperasi}";
    // Catat niat kirim terlebih dahulu. Jika proses mati setelah SMTP menerima
    // pesan, status 'mengirim' menahan pengiriman ulang hingga diperiksa manual.
    $reserve->execute([(int)$row['id'], $row['tanggal_jatuh_tempo'], $hari, $email]);
    try {
        simkeuKirimEmailSmtp($email, $subject, $body, $namaKoperasi,
            $buatHtml($row, $tanggal, $jumlah, false), $logoPath);
    } catch (Throwable $e) {
        $message = substr($e->getMessage(), 0, 500);
        $status = $e instanceof SimkeuSmtpDeliveryUnknown ? 'perlu_cek' : 'gagal';
        $save->execute([$status, $message, null, (int)$row['id'], $row['tanggal_jatuh_tempo'], $hari]);
        $failed++;
        $errors[] = $row['kode_pinjaman'] . ': ' . $message;
        continue;
    }
    $save->execute(['terkirim', null, date('Y-m-d H:i:s'), (int)$row['id'], $row['tanggal_jatuh_tempo'], $hari]);
    $sent++;
}

$perluPemeriksaan = (int)$db->query("SELECT COUNT(*) FROM email_pengingat_log WHERE status IN ('mengirim','perlu_cek')")->fetchColumn();
$result = [
    'ok' => $failed === 0 && $perluPemeriksaan === 0,
    'tanggal' => date('Y-m-d'),
    'jadwal_pengingat' => ['H-7','H-1'],
    'ditemukan' => count($rows),
    'terkirim' => $sent,
    'gagal' => $failed,
    'dilewati' => $skipped,
    'perlu_pemeriksaan' => $perluPemeriksaan,
    'errors' => $errors,
];
$releaseLock = $db->prepare('SELECT RELEASE_LOCK(?)');
$releaseLock->execute([$lockName]);
echo PHP_SAPI === 'cli'
    ? json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL
    : json_encode($result, JSON_UNESCAPED_UNICODE);
exit($failed > 0 || $perluPemeriksaan > 0 ? 1 : 0);
