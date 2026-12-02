<?php
require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../tcpdf/tcpdf.php';
require_once __DIR__ . '/../includes/statement_pdf_helper.php';

if (!isLoggedIn() || (!isTeller() && !isAdmin())) {
    http_response_code(403);
    exit('Akses ditolak.');
}

$tanggal = (string) ($_GET['tanggal'] ?? date('Y-m-d'));
$anggotaId = (int) ($_GET['anggota_id'] ?? 0);
$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $tanggal);
if (!$parsed || $parsed->format('Y-m-d') !== $tanggal || $anggotaId < 1) {
    http_response_code(400);
    exit('Tanggal atau anggota tidak valid.');
}

$q = $db->prepare('SELECT id,kode_anggota,nama_lengkap,alamat,telepon,user_id,rekening_bank FROM anggota WHERE id=?');
$q->execute([$anggotaId]);
$anggota = $q->fetch(PDO::FETCH_ASSOC);
if (!$anggota) {
    http_response_code(404);
    exit('Anggota tidak ditemukan.');
}

$q = $db->prepare("SELECT t.tanggal_transaksi tanggal,t.kode_transaksi kode,j.nama_jenis produk,
        j.kode_jenis,t.jenis_transaksi arah,t.jumlah,t.keterangan
    FROM transaksi t JOIN jenis_simpanan j ON j.id=t.jenis_simpanan_id
    WHERE t.anggota_id=? AND DATE(t.tanggal_transaksi)=? AND j.kode_jenis<>'ANG' AND t.jumlah>0
    ORDER BY t.tanggal_transaksi,t.id");
$q->execute([$anggotaId, $tanggal]);
$rows = [];
foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $isDebit = in_array(strtolower((string) $r['arah']), ['penarikan', 'debet', 'debit'], true);
    $rows[] = [
        'tanggal' => $r['tanggal'], 'kode' => $r['kode'],
        'uraian' => trim((string) ($r['keterangan'] ?: $r['produk'])),
        'metode' => '-',
        'angsuran' => 0.0, 'simpanan' => $isDebit ? 0.0 : (float) $r['jumlah'],
        'debet' => $isDebit ? (float) $r['jumlah'] : 0.0, 'arah' => $r['arah'], 'priority'=>0,
    ];
}

// Pembayaran modern dan lama digabung dalam satu kolom Angsuran tanpa duplikasi.
    $q = $db->prepare("SELECT COALESCE(b.diverifikasi_pada,b.dibuat_pada) tanggal,b.kode_pembayaran kode,
        b.metode,p.kode_pinjaman,COALESCE(GROUP_CONCAT(DISTINCT CONCAT('ke-',a.angsuran_ke)
        ORDER BY a.angsuran_ke SEPARATOR ', '),'angsuran') cicilan,b.jumlah
    FROM pembayaran_angsuran b JOIN pinjaman p ON p.id=b.pinjaman_id
    LEFT JOIN pembayaran_angsuran_alokasi pa ON pa.pembayaran_id=b.id
    LEFT JOIN angsuran a ON a.id=pa.angsuran_id
    WHERE b.anggota_id=? AND b.status='diterima'
      AND DATE(COALESCE(b.diverifikasi_pada,b.dibuat_pada))=?
    GROUP BY b.id ORDER BY COALESCE(b.diverifikasi_pada,b.dibuat_pada),b.id");
$q->execute([$anggotaId, $tanggal]);
foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $rows[] = [
        'tanggal' => $r['tanggal'], 'kode' => $r['kode'],
        'uraian' => 'Pembayaran pinjaman ' . $r['kode_pinjaman'] . ' (' . $r['cicilan'] . ')',
        'metode' => $r['metode'] === 'transfer' ? 'Transfer' : 'Tunai',
        'angsuran' => (float) $r['jumlah'], 'simpanan' => 0.0, 'debet' => 0.0, 'arah' => 'angsuran', 'priority'=>0,
    ];
}
$q = $db->prepare("SELECT t.tanggal_transaksi tanggal,t.kode_transaksi kode,t.keterangan,t.jumlah
    FROM transaksi t JOIN jenis_simpanan j ON j.id=t.jenis_simpanan_id
    WHERE t.anggota_id=? AND j.kode_jenis='ANG' AND DATE(t.tanggal_transaksi)=? AND t.jumlah>0
      AND NOT EXISTS(SELECT 1 FROM pembayaran_angsuran b WHERE b.transaksi_id=t.id AND b.status='diterima')
    ORDER BY t.tanggal_transaksi,t.id");
$q->execute([$anggotaId, $tanggal]);
foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $rows[] = [
        'tanggal' => $r['tanggal'], 'kode' => $r['kode'],
        'uraian' => trim((string) ($r['keterangan'] ?: 'Pembayaran angsuran')),
        'metode' => 'Tunai',
        'angsuran' => (float) $r['jumlah'], 'simpanan' => 0.0, 'debet' => 0.0, 'arah' => 'angsuran', 'priority'=>0,
    ];
}

// Denda adalah transaksi kredit tersendiri dan dicetak setelah baris angsuran terkait.
$q=$db->prepare("SELECT COALESCE(k.tanggal,b.created_at) AS tanggal,t.kode_transaksi AS kode,b.metode,
        a.angsuran_ke,p.kode_pinjaman,b.jumlah
    FROM layanan_bayar_denda b
    JOIN angsuran a ON a.id=b.angsuran_id
    JOIN pinjaman p ON p.id=b.pinjaman_id
    JOIN transaksi t ON t.id=b.transaksi_id
    LEFT JOIN kas k ON k.transaksi_id=t.id
    WHERE p.anggota_id=? AND DATE(COALESCE(k.tanggal,b.created_at))=? AND COALESCE(k.jumlah,b.jumlah)>0
    ORDER BY COALESCE(k.tanggal,b.created_at),b.id");
$q->execute([$anggotaId,$tanggal]);
foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
    $rows[]=[
        'tanggal'=>$r['tanggal'],'kode'=>$r['kode'],
        'uraian'=>'Pembayaran denda angsuran ke-'.(int)$r['angsuran_ke'].' - '.$r['kode_pinjaman'],
        'metode'=>$r['metode']==='transfer'?'Transfer':'Tunai',
        'angsuran'=>(float)$r['jumlah'],'simpanan'=>0.0,'debet'=>0.0,'arah'=>'denda','priority'=>1,
    ];
}
usort($rows, static function ($a, $b) {
    $cmp = strcmp((string) $a['tanggal'], (string) $b['tanggal']);
    if ($cmp!==0) return $cmp;
    $cmp=(int)($a['priority']??0)<=>(int)($b['priority']??0);
    return $cmp!==0?$cmp:strcmp((string) $a['kode'], (string) $b['kode']);
});

// Saldo di statement adalah saldo simpanan berjalan; angsuran ditampilkan terpisah.
$q = $db->prepare("SELECT COALESCE(SUM(CASE WHEN LOWER(t.jenis_transaksi) IN ('penarikan','debet','debit')
        THEN -t.jumlah ELSE t.jumlah END),0)
    FROM transaksi t JOIN jenis_simpanan j ON j.id=t.jenis_simpanan_id
    WHERE t.anggota_id=? AND DATE(t.tanggal_transaksi)<? AND j.kode_jenis<>'ANG'");
$q->execute([$anggotaId, $tanggal]);
$saldo = (float) $q->fetchColumn();

$from = $parsed->modify('first day of this month')->format('Y-m-d');
$to = $parsed->modify('last day of this month')->format('Y-m-d');
$libur = [];
try {
    $q = $db->prepare('SELECT tanggal,nama FROM kalender_libur_angsuran WHERE aktif=1 AND tanggal BETWEEN ? AND ? ORDER BY tanggal');
    $q->execute([$from, $to]);
    $libur = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    // Tabel kalender dapat belum tersedia pada instalasi lama.
}

$q = $db->prepare("SELECT GROUP_CONCAT(DISTINCT p.kode_pinjaman ORDER BY p.id DESC SEPARATOR ', ') pinjaman,
        GROUP_CONCAT(DISTINCT jp.nama_jenis ORDER BY jp.nama_jenis SEPARATOR ', ') produk,
        GROUP_CONCAT(DISTINCT CONCAT(p.bunga,'%') ORDER BY p.id DESC SEPARATOR ', ') bunga
    FROM pinjaman p JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id
    WHERE p.anggota_id=?");
$q->execute([$anggotaId]);
$infoPinjaman = $q->fetch(PDO::FETCH_ASSOC) ?: [];
$koperasi = $db->query('SELECT * FROM koperasi WHERE id=1')->fetch(PDO::FETCH_ASSOC)
    ?: ['nama' => APP_NAME, 'alamat' => '', 'telepon' => '', 'email' => ''];

require __DIR__ . '/../includes/member_daily_pdf_render.php';
exit;
