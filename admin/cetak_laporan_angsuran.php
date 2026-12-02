<?php
require_once __DIR__ . '/../config/bootstrap.php';
require_once '../includes/auth.php';

// Load TCPDF
require_once '../tcpdf/tcpdf.php';

// Check if user is logged in
if (!isLoggedIn()) {
    header("Location: ../login.php");
    exit();
}

// Check if user has access to this page
if (!isAdmin() && !isTeller()) {
    die("Anda tidak memiliki akses ke halaman ini");
}

// Filter parameters
$start_date = $_GET['start_date'] ?? date('Y-m-01');
$end_date = $_GET['end_date'] ?? date('Y-m-d');
$filter_status = $_GET['status'] ?? '';
$filter_anggota = $_GET['anggota_id'] ?? '';
$filter_pinjaman = $_GET['pinjaman_id'] ?? '';
$filter_anggota = ctype_digit((string)$filter_anggota) ? (string)$filter_anggota : '';
$filter_pinjaman = ctype_digit((string)$filter_pinjaman) ? (string)$filter_pinjaman : '';
$validDate = static function ($value, $fallback) {
    $date = DateTime::createFromFormat('!Y-m-d', (string)$value);
    return $date && $date->format('Y-m-d') === $value ? $value : $fallback;
};
$start_date = $validDate($start_date, date('Y-m-01'));
$end_date = $validDate($end_date, date('Y-m-d'));

// Get data for filters
$anggota_info = '';
if (!empty($filter_anggota)) {
    $query_anggota = "SELECT nama_lengkap FROM anggota WHERE id = :id";
    $stmt = $db->prepare($query_anggota);
    $stmt->bindParam(':id', $filter_anggota);
    $stmt->execute();
    $anggota = $stmt->fetch(PDO::FETCH_ASSOC);
    $anggota_info = $anggota ? $anggota['nama_lengkap'] : '';
}

$status_info = '';
if (!empty($filter_status)) {
    $status_list = [
        'belum_bayar' => 'Belum Bayar',
        'lunas' => 'Lunas',
        'telat' => 'Telat'
    ];
    $status_info = $status_list[$filter_status] ?? '';
}

$pinjaman_info = '';
if (!empty($filter_pinjaman)) {
    $query_pinjaman = "SELECT kode_pinjaman FROM pinjaman WHERE id = :id";
    $stmt = $db->prepare($query_pinjaman);
    $stmt->bindParam(':id', $filter_pinjaman);
    $stmt->execute();
    $pinjaman = $stmt->fetch(PDO::FETCH_ASSOC);
    $pinjaman_info = $pinjaman ? $pinjaman['kode_pinjaman'] : '';
}

// Get koperasi info
$query_koperasi = "SELECT * FROM koperasi WHERE id = 1";
$stmt_koperasi = $db->prepare($query_koperasi);
$stmt_koperasi->execute();
$koperasi = $stmt_koperasi->fetch(PDO::FETCH_ASSOC);

// Jika tidak ada data koperasi, gunakan default
if (!$koperasi) {
    $koperasi = [
        'nama' => APP_NAME,
        'alamat' => 'Jl. Koperasi No. 123, Jakarta',
        'telepon' => '(021) 123-4567',
        'email' => 'info@koperasi.com',
        'logo' => null,
        'logo_pdf' => null
    ];
}

// Laporan transaksi pelanggan: ambil pembayaran yang benar-benar tercatat beserta
// metode, kategori simpanan, tanggal transaksi, dan alokasi pokok jika FIFO.
$where = [];
$bind = [];
if ($filter_anggota !== '') { $where[] = 'p.anggota_id=?'; $bind[] = (int)$filter_anggota; }
if ($filter_pinjaman !== '') { $where[] = 'p.id=?'; $bind[] = (int)$filter_pinjaman; }
$whereSql = $where ? ' AND ' . implode(' AND ', $where) : '';
$q = "SELECT lp.id AS layanan_pembayaran_id, lp.angsuran_id, lp.jumlah AS jumlah_bayar, lp.metode,
             lp.created_at, lp.pembayaran_angsuran_id, a.angsuran_ke,
             CASE WHEN p.status='lunas' OR a.status='lunas' OR a.jumlah_terbayar>=a.jumlah_angsuran-0.005 THEN 'lunas'
                  WHEN a.status='telat' OR a.tanggal_jatuh_tempo<CURDATE() THEN 'telat' ELSE a.status END AS status_angsuran,
             a.pokok, a.jumlah_angsuran,
             p.id AS pinjaman_id, p.kode_pinjaman, p.sisa_pokok, p.anggota_id, p.bunga,
             ag.nama_lengkap, ag.kode_anggota, ag.rekening_bank, ag.alamat, jp.nama_jenis AS jenis_pinjaman,
             t.tanggal_transaksi, t.keterangan AS keterangan_transaksi,
             js.nama_jenis AS nama_simpanan, pa.pokok AS pokok_dialokasikan
      FROM layanan_pembayaran lp
      JOIN angsuran a ON a.id=lp.angsuran_id
      JOIN pinjaman p ON p.id=lp.pinjaman_id
      JOIN anggota ag ON ag.id=p.anggota_id
      JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id
      LEFT JOIN transaksi t ON t.id=COALESCE(
          (SELECT tx.id FROM pembayaran_angsuran pb JOIN transaksi tx ON tx.id=pb.transaksi_id WHERE pb.id=lp.pembayaran_angsuran_id LIMIT 1),
          (SELECT MAX(tx.id) FROM transaksi tx WHERE tx.anggota_id=p.anggota_id AND tx.keterangan LIKE CONCAT('Pembayaran angsuran ke-',a.angsuran_ke,' - ',p.kode_pinjaman,'%'))
      )
      LEFT JOIN jenis_simpanan js ON js.id=t.jenis_simpanan_id
      LEFT JOIN pembayaran_angsuran_alokasi pa ON pa.pembayaran_id=lp.pembayaran_angsuran_id AND pa.angsuran_id=a.id
      WHERE lp.jenis='angsuran' AND lp.dibatalkan_at IS NULL AND (t.id IS NULL OR t.jumlah>0) $whereSql
      ORDER BY p.kode_pinjaman, lp.created_at, lp.id";
$stmt = $db->prepare($q); $stmt->execute($bind); $pembayaranRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Transaksi lama yang dibuat sebelum layanan_pembayaran tersedia tetap tampil
// sebagai satu baris gabungan; nominalnya tidak dipecah menjadi angsuran/denda.
$qLegacy = "SELECT t.id AS transaksi_id,t.tanggal_transaksi,t.keterangan AS keterangan_transaksi,
                   t.jumlah AS jumlah_bayar,t.jenis_simpanan_id,js.nama_jenis AS nama_simpanan,
                   a.id AS angsuran_id,a.angsuran_ke,
                   CASE WHEN p.status='lunas' OR a.status='lunas' OR a.jumlah_terbayar>=a.jumlah_angsuran-0.005 THEN 'lunas'
                        WHEN a.status='telat' OR a.tanggal_jatuh_tempo<CURDATE() THEN 'telat' ELSE a.status END AS status_angsuran,
                   a.pokok,a.jumlah_angsuran,
                   p.id AS pinjaman_id,p.kode_pinjaman,p.sisa_pokok,p.anggota_id,p.bunga,
                   ag.nama_lengkap,ag.kode_anggota,ag.rekening_bank,ag.alamat,jp.nama_jenis AS jenis_pinjaman
            FROM angsuran a JOIN pinjaman p ON p.id=a.pinjaman_id
            JOIN anggota ag ON ag.id=p.anggota_id JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id
            JOIN transaksi t ON t.id=(SELECT MAX(tx.id) FROM transaksi tx WHERE tx.anggota_id=p.anggota_id
                AND tx.keterangan LIKE CONCAT('Pembayaran angsuran ke-',a.angsuran_ke,' - ',p.kode_pinjaman,'%'))
            LEFT JOIN layanan_pembayaran lp ON lp.angsuran_id=a.id AND lp.jenis='angsuran' AND lp.dibatalkan_at IS NULL
            LEFT JOIN jenis_simpanan js ON js.id=t.jenis_simpanan_id
            WHERE lp.id IS NULL AND a.status='lunas' AND t.jumlah>0 $whereSql
            ORDER BY t.tanggal_transaksi,t.id";
$stmtLegacy = $db->prepare($qLegacy); $stmtLegacy->execute($bind); $legacyRows = $stmtLegacy->fetchAll(PDO::FETCH_ASSOC);

$qDenda = "SELECT b.id,b.angsuran_id,b.jumlah,b.metode,b.created_at,b.transaksi_id,a.angsuran_ke,
                 CASE WHEN p.status='lunas' OR a.status='lunas' OR a.jumlah_terbayar>=a.jumlah_angsuran-0.005 THEN 'lunas'
                      WHEN a.status='telat' OR a.tanggal_jatuh_tempo<CURDATE() THEN 'telat' ELSE a.status END AS status_angsuran,
                 p.id AS pinjaman_id,p.kode_pinjaman,p.sisa_pokok,p.anggota_id,p.bunga,ag.nama_lengkap,ag.kode_anggota,
                 ag.rekening_bank,ag.alamat,jp.nama_jenis AS jenis_pinjaman,t.tanggal_transaksi,t.keterangan AS keterangan_transaksi,js.nama_jenis AS nama_simpanan
          FROM layanan_bayar_denda b JOIN angsuran a ON a.id=b.angsuran_id
          JOIN pinjaman p ON p.id=b.pinjaman_id JOIN anggota ag ON ag.id=p.anggota_id
          JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id
          LEFT JOIN transaksi t ON t.id=b.transaksi_id LEFT JOIN jenis_simpanan js ON js.id=t.jenis_simpanan_id
          WHERE 1=1 $whereSql ORDER BY b.created_at,b.id";
$stmtDenda = $db->prepare($qDenda); $stmtDenda->execute($bind); $dendaRows = $stmtDenda->fetchAll(PDO::FETCH_ASSOC);

$events = [];
foreach ($pembayaranRows as $r) {
    $r['jenis_event'] = 'angsuran';
    $r['tanggal_event'] = $r['tanggal_transaksi'] ?: $r['created_at'];
    $r['keterangan_event'] = trim((string)$r['keterangan_transaksi']) ?: ('Pembayaran angsuran ke-' . $r['angsuran_ke'] . ' - ' . $r['kode_pinjaman']);
    $r['kredit_event'] = (float)$r['jumlah_bayar'];
    $r['pokok_event'] = $r['pokok_dialokasikan'] !== null ? (float)$r['pokok_dialokasikan'] : ((float)$r['jumlah_bayar'] >= (float)$r['jumlah_angsuran'] ? (float)$r['pokok'] : 0.0);
    $events[] = $r;
}
foreach ($legacyRows as $r) {
    $r['jenis_event'] = 'angsuran'; $r['tanggal_event'] = $r['tanggal_transaksi'];
    $r['keterangan_event'] = trim((string)$r['keterangan_transaksi']);
    $r['kredit_event'] = (float)$r['jumlah_bayar']; $r['pokok_event'] = (float)$r['pokok'];
    $r['metode'] = ''; $r['jumlah_bayar'] = (float)$r['jumlah_bayar'];
    $events[] = $r;
}
foreach ($dendaRows as $r) {
    $r['jenis_event'] = 'denda'; $r['tanggal_event'] = $r['tanggal_transaksi'] ?: $r['created_at'];
    $r['keterangan_event'] = 'Pembayaran denda angsuran ke-' . $r['angsuran_ke'] . ' - ' . $r['kode_pinjaman'];
    $r['kredit_event'] = (float)$r['jumlah']; $r['pokok_event'] = 0.0; $r['jumlah_bayar'] = (float)$r['jumlah'];
    $events[] = $r;
}
$qPelunasan = "SELECT lp.id AS layanan_pembayaran_id,lp.pinjaman_id,lp.jumlah AS jumlah_bayar,lp.metode,lp.created_at,
                      p.kode_pinjaman,p.sisa_pokok,p.anggota_id,p.bunga,ag.nama_lengkap,ag.kode_anggota,ag.rekening_bank,ag.alamat,
                      jp.nama_jenis AS jenis_pinjaman,
                      (SELECT COALESCE(SUM(ax.pokok),0) FROM angsuran ax WHERE ax.pinjaman_id=p.id AND ax.cara_bayar='pelunasan') AS pokok_pelunasan
               FROM layanan_pembayaran lp JOIN pinjaman p ON p.id=lp.pinjaman_id
               JOIN anggota ag ON ag.id=p.anggota_id JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id
               WHERE lp.jenis='pelunasan' AND lp.dibatalkan_at IS NULL $whereSql ORDER BY lp.created_at,lp.id";
$stmtPelunasan = $db->prepare($qPelunasan); $stmtPelunasan->execute($bind); $pelunasanRows = $stmtPelunasan->fetchAll(PDO::FETCH_ASSOC);
foreach ($pelunasanRows as $r) {
    $r['jenis_event'] = 'pelunasan';
    $r['tanggal_event'] = $r['created_at'];
    $r['keterangan_event'] = 'Pelunasan dipercepat - ' . $r['kode_pinjaman'];
    $r['kredit_event'] = (float)$r['jumlah_bayar'];
    $r['pokok_event'] = (float)$r['pokok_pelunasan'];
    $r['angsuran_ke'] = 0;
    $r['status_angsuran'] = 'lunas';
    $r['metode'] = $r['metode'] ?? '';
    $r['nama_simpanan'] = '-';
    $events[] = $r;
}
$qTabungan = "SELECT lp.angsuran_id,lp.pinjaman_id,lp.jumlah AS jumlah_bayar,lp.metode,t.tanggal_transaksi,t.keterangan AS keterangan_transaksi,
                    a.angsuran_ke,
                    CASE WHEN p.status='lunas' OR a.status='lunas' OR a.jumlah_terbayar>=a.jumlah_angsuran-0.005 THEN 'lunas'
                         WHEN a.status='telat' OR a.tanggal_jatuh_tempo<CURDATE() THEN 'telat' ELSE a.status END AS status_angsuran,
                    p.kode_pinjaman,p.sisa_pokok,p.anggota_id,p.bunga,ag.nama_lengkap,ag.kode_anggota,ag.rekening_bank,ag.alamat,
                    jp.nama_jenis AS jenis_pinjaman,js.nama_jenis AS nama_simpanan
             FROM layanan_pembayaran lp JOIN transaksi t ON t.id=lp.transaksi_id
             JOIN angsuran a ON a.id=lp.angsuran_id JOIN pinjaman p ON p.id=lp.pinjaman_id
             JOIN anggota ag ON ag.id=p.anggota_id JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id
             JOIN jenis_simpanan js ON js.id=t.jenis_simpanan_id
             WHERE lp.jenis='simpanan' AND lp.dibatalkan_at IS NULL AND t.jumlah>0 $whereSql
             ORDER BY t.tanggal_transaksi,lp.id";
$stmtTabungan = $db->prepare($qTabungan); $stmtTabungan->execute($bind); $tabunganRows = $stmtTabungan->fetchAll(PDO::FETCH_ASSOC);
foreach ($tabunganRows as $r) {
    $r['jenis_event'] = 'simpanan';
    $r['tanggal_event'] = $r['tanggal_transaksi'];
    $r['keterangan_event'] = 'Setoran tabungan - ' . $r['kode_pinjaman'];
    $r['kredit_event'] = (float)$r['jumlah_bayar'];
    $r['pokok_event'] = 0.0;
    $r['metode'] = $r['metode'] ?? '';
    $events[] = $r;
}
$allEvents = $events;
$events = array_values(array_filter($events, static function ($r) use ($start_date, $end_date, $filter_status) {
    $date = substr((string)$r['tanggal_event'], 0, 10);
    return $date >= $start_date && $date <= $end_date && ($filter_status === '' || ($r['status_angsuran'] ?? '') === $filter_status);
}));

// Saat status kosong, sertakan semua jadwal dalam rentang seperti halaman daftar:
// jadwal yang belum memiliki transaksi tetap dicetak sebagai baris kredit nol.
$statusJadwalSql = '';
$jadwalBind = [$start_date, $end_date];
$statusJadwalEfektifSql = "CASE WHEN p.status='lunas' OR a.status='lunas' OR a.jumlah_terbayar>=a.jumlah_angsuran-0.005 THEN 'lunas'
                              WHEN a.status='telat' OR a.tanggal_jatuh_tempo<CURDATE() THEN 'telat' ELSE a.status END";
if ($filter_status !== '') {
    $statusJadwalSql = " AND ($statusJadwalEfektifSql)=?";
    $jadwalBind[] = $filter_status;
}
$jadwalBind = array_merge($jadwalBind, $bind);
$queryJadwal = "SELECT a.id AS angsuran_id,a.angsuran_ke,
                       $statusJadwalEfektifSql AS status_angsuran,
                       a.tanggal_jatuh_tempo,a.cara_bayar,a.jumlah_angsuran,a.pokok,p.id AS pinjaman_id,p.kode_pinjaman,p.sisa_pokok,p.anggota_id,p.bunga,
                       ag.nama_lengkap,ag.kode_anggota,ag.rekening_bank,ag.alamat,jp.nama_jenis AS jenis_pinjaman
                FROM angsuran a JOIN pinjaman p ON p.id=a.pinjaman_id
                JOIN anggota ag ON ag.id=p.anggota_id JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id
                WHERE (a.tanggal_jatuh_tempo >= ? AND a.tanggal_jatuh_tempo < DATE_ADD(?, INTERVAL 1 DAY))
                    $statusJadwalSql $whereSql
                ORDER BY a.tanggal_jatuh_tempo,a.angsuran_ke";
$stmtJadwal = $db->prepare($queryJadwal);
$stmtJadwal->execute($jadwalBind);
$jadwalRows = $stmtJadwal->fetchAll(PDO::FETCH_ASSOC);
$pembayaranTerdata = [];
foreach ($pembayaranRows as $row) {
    if ((float)$row['jumlah_bayar'] > 0) $pembayaranTerdata[(int)$row['angsuran_id']] = true;
}
foreach ($legacyRows as $row) {
    if ((float)$row['jumlah_bayar'] > 0) $pembayaranTerdata[(int)$row['angsuran_id']] = true;
}
foreach ($jadwalRows as $jadwal) {
    // Sisa jadwal yang ditutup lewat pelunasan dipercepat sudah diwakili satu
    // transaksi pelunasan, bukan baris jadwal tanpa pembayaran.
    if (($jadwal['cara_bayar'] ?? '') === 'pelunasan') continue;
    if (isset($pembayaranTerdata[(int)$jadwal['angsuran_id']])) continue;
    $statusJadwal = (string)$jadwal['status_angsuran'];
    $statusText = ['lunas'=>'Lunas','belum_bayar'=>'Belum bayar','telat'=>'Telat'][$statusJadwal] ?? ucfirst(str_replace('_', ' ', $statusJadwal));
    $jadwal['jenis_event'] = 'jadwal';
    $jadwal['tanggal_event'] = $jadwal['tanggal_jatuh_tempo'];
    $jadwal['keterangan_event'] = 'Jadwal angsuran ke-' . (int)$jadwal['angsuran_ke'] . ' - ' . $statusText . ' - ' . $jadwal['kode_pinjaman'];
    $jadwal['kredit_event'] = 0.0;
    $jadwal['pokok_event'] = 0.0;
    $jadwal['metode'] = '';
    $jadwal['nama_simpanan'] = '-';
    $jadwal['tanpa_waktu'] = true;
    $jadwal['tanggal_urut'] = $jadwal['tanggal_jatuh_tempo'];
    $events[] = $jadwal;
}
usort($events, static function ($a, $b) {
    $dateA = (string)($a['tanggal_urut'] ?? $a['tanggal_event']);
    $dateB = (string)($b['tanggal_urut'] ?? $b['tanggal_event']);
    $dateCompare = strcmp($dateA, $dateB);
    if ($dateCompare !== 0) return $dateCompare;
    $installmentCompare = ((int)($a['angsuran_ke'] ?? 0)) <=> ((int)($b['angsuran_ke'] ?? 0));
    if ($installmentCompare !== 0) return $installmentCompare;
    $eventPriority = static function ($event) {
        return ($event['jenis_event'] ?? '') === 'denda' ? 1 : 0;
    };
    $priorityCompare = $eventPriority($a) <=> $eventPriority($b);
    if ($priorityCompare !== 0) return $priorityCompare;
    return ((int)($a['pinjaman_id'] ?? 0)) <=> ((int)($b['pinjaman_id'] ?? 0));
});
$angsuran = $events;

$summary = $pembayaranRows[0] ?? $legacyRows[0] ?? $dendaRows[0] ?? [];
if ($filter_anggota === '' && $filter_pinjaman === '') {
    $summary = [
        'nama_lengkap' => 'Semua Anggota',
        'kode_anggota' => '-',
        'rekening_bank' => '-',
        'alamat' => '-',
        'kode_pinjaman' => 'Semua Pinjaman',
        'jenis_pinjaman' => 'Semua Produk',
    ];
} elseif ($filter_pinjaman !== '') {
    $stmtSummary = $db->prepare('SELECT p.id AS pinjaman_id,p.kode_pinjaman,p.sisa_pokok,p.anggota_id,p.bunga,ag.nama_lengkap,ag.kode_anggota,ag.rekening_bank,ag.alamat,jp.nama_jenis AS jenis_pinjaman FROM pinjaman p JOIN anggota ag ON ag.id=p.anggota_id JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id WHERE p.id=?');
    $stmtSummary->execute([(int)$filter_pinjaman]);
    $summary = $stmtSummary->fetch(PDO::FETCH_ASSOC) ?: $summary;
} elseif ($filter_anggota !== '' && !$summary) {
    $stmtSummary = $db->prepare('SELECT p.id AS pinjaman_id,p.kode_pinjaman,p.sisa_pokok,p.anggota_id,p.bunga,ag.nama_lengkap,ag.kode_anggota,ag.rekening_bank,ag.alamat,jp.nama_jenis AS jenis_pinjaman FROM pinjaman p JOIN anggota ag ON ag.id=p.anggota_id JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id WHERE p.anggota_id=? ORDER BY p.id DESC LIMIT 1');
    $stmtSummary->execute([(int)$filter_anggota]);
    $summary = $stmtSummary->fetch(PDO::FETCH_ASSOC) ?: $summary;
}
if ($filter_pinjaman === '' && $filter_anggota !== '' && $summary) {
    $codes = array_unique(array_column($events, 'kode_pinjaman'));
    $summary['kode_pinjaman'] = count($codes) === 1 ? reset($codes) : 'Beberapa pinjaman';
}
$saldoPerPinjaman = [];
$stmtBalances = $db->prepare("SELECT p.id AS pinjaman_id,
    COALESCE(SUM(CASE WHEN p.status <> 'lunas' AND a.status <> 'lunas' AND a.jumlah_terbayar < a.jumlah_angsuran - 0.005
                      THEN GREATEST(0, a.pokok - COALESCE(pa.pokok_terbayar, 0)) ELSE 0 END), 0) AS sisa_pokok
    FROM pinjaman p
    LEFT JOIN angsuran a ON a.pinjaman_id=p.id
    LEFT JOIN (SELECT angsuran_id,SUM(pokok) AS pokok_terbayar FROM pembayaran_angsuran_alokasi GROUP BY angsuran_id) pa ON pa.angsuran_id=a.id
    WHERE 1=1 $whereSql GROUP BY p.id");
$stmtBalances->execute($bind);
foreach ($stmtBalances->fetchAll(PDO::FETCH_ASSOC) as $loanBalance) {
    $saldoPerPinjaman[(int)$loanBalance['pinjaman_id']] = ['saldo_akhir' => (float)$loanBalance['sisa_pokok'], 'pokok_periode' => 0.0, 'pokok_setelah_periode' => 0.0, 'saldo_awal' => (float)$loanBalance['sisa_pokok']];
}
foreach ($allEvents as $r) {
    $pid = (int)$r['pinjaman_id'];
    if (!isset($saldoPerPinjaman[$pid])) $saldoPerPinjaman[$pid] = ['saldo_akhir' => (float)$r['sisa_pokok'], 'pokok_periode' => 0.0, 'pokok_setelah_periode' => 0.0, 'saldo_awal' => (float)$r['sisa_pokok']];
    $tanggalEvent = substr((string)$r['tanggal_event'], 0, 10);
    if ($tanggalEvent > $end_date) $saldoPerPinjaman[$pid]['pokok_setelah_periode'] += (float)$r['pokok_event'];
    if ($tanggalEvent >= $start_date && $tanggalEvent <= $end_date) $saldoPerPinjaman[$pid]['pokok_periode'] += (float)$r['pokok_event'];
}
foreach ($saldoPerPinjaman as &$sp) $sp['saldo_awal'] = $sp['saldo_akhir'] + $sp['pokok_setelah_periode'] + $sp['pokok_periode'];
unset($sp);
$saldoAwal = array_sum(array_column($saldoPerPinjaman, 'saldo_awal'));
$saldoAkhir = array_sum(array_map(static function ($sp) { return $sp['saldo_akhir'] + $sp['pokok_setelah_periode']; }, $saldoPerPinjaman));
if (!$saldoPerPinjaman) $saldoAwal = $saldoAkhir = (float)($summary['sisa_pokok'] ?? 0);

// ============================================
// BUAT PDF
// ============================================

function ukuranLogoProporsional($path, $boxW, $boxH) {
    $size = @getimagesize($path);
    if (!$size || empty($size[0]) || empty($size[1])) return [$boxW, $boxH];
    $scale = min($boxW / $size[0], $boxH / $size[1]);
    return [$size[0] * $scale, $size[1] * $scale];
}

function logoUntukTcpdf($path) {
    if (!$path || !is_file($path)) return '';
    $info = @getimagesize($path);
    $type = strtolower((string)($info['mime'] ?? ''));
    // TCPDF membutuhkan GD/Imagick untuk alpha PNG. Buat salinan PNG RGB non-alpha
    // hanya dengan fungsi inti PHP; logo transparan dikompositkan ke latar putih.
    if ($type !== 'image/png' || !function_exists('gzuncompress')) return $path;
    $temp = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'simkeu_pdf_logo_' . sha1($path . filemtime($path)) . '.png';
    if (is_file($temp) && filesize($temp) > 0) return $temp;
    $raw = @file_get_contents($path);
    if ($raw === false || substr($raw, 0, 8) !== "\x89PNG\r\n\x1a\n") return $path;
    $offset = 8; $width = $height = $bitDepth = $colorType = 0; $compressed = '';
    while ($offset + 12 <= strlen($raw)) {
        $length = unpack('N', substr($raw, $offset, 4))[1];
        $chunkType = substr($raw, $offset + 4, 4);
        $chunkData = substr($raw, $offset + 8, $length);
        if ($chunkType === 'IHDR' && strlen($chunkData) >= 13) {
            $header = unpack('Nwidth/Nheight/Cbit/Ccolor/Ccompression/Cfilter/Cinterlace', substr($chunkData, 0, 13));
            $width = (int)$header['width']; $height = (int)$header['height'];
            $bitDepth = (int)$header['bit']; $colorType = (int)$header['color'];
            if ($header['interlace'] !== 0) return $path;
        } elseif ($chunkType === 'IDAT') {
            $compressed .= $chunkData;
        } elseif ($chunkType === 'IEND') {
            break;
        }
        $offset += 12 + $length;
    }
    $channels = [0=>1, 2=>3, 4=>2, 6=>4][$colorType] ?? 0;
    if ($width < 1 || $height < 1 || $channels < 1 || $bitDepth !== 8 || $colorType === 3) return $path;
    $decoded = @gzuncompress($compressed);
    if ($decoded === false) return $path;
    $stride = $width * $channels;
    if (strlen($decoded) < ($stride + 1) * $height) return $path;
    $previous = array_fill(0, $stride, 0); $rgb = '';
    $readByte = static function ($s, $i) { return ord($s[$i]); };
    for ($y = 0, $pos = 0; $y < $height; $y++) {
        $filter = ord($decoded[$pos++]); $scan = substr($decoded, $pos, $stride); $pos += $stride;
        $row = array_fill(0, $stride, 0);
        for ($i = 0; $i < $stride; $i++) {
            $left = $i >= $channels ? $row[$i - $channels] : 0;
            $above = $previous[$i]; $upperLeft = $i >= $channels ? $previous[$i - $channels] : 0;
            $value = $readByte($scan, $i);
            if ($filter === 1) $value += $left;
            elseif ($filter === 2) $value += $above;
            elseif ($filter === 3) $value += intdiv($left + $above, 2);
            elseif ($filter === 4) {
                $p = $left + $above - $upperLeft;
                $pa = abs($p - $left); $pb = abs($p - $above); $pc = abs($p - $upperLeft);
                $predictor = ($pa <= $pb && $pa <= $pc) ? $left : (($pb <= $pc) ? $above : $upperLeft);
                $value += $predictor;
            } elseif ($filter !== 0) return $path;
            $row[$i] = $value & 0xff;
        }
        if ($colorType === 2) {
            for ($x = 0; $x < $width; $x++) {
                $i = $x * 3; $red = $row[$i]; $green = $row[$i + 1]; $blue = $row[$i + 2];
                $rgb .= chr($red) . chr($green) . chr($blue);
            }
        } else {
            for ($x = 0; $x < $width; $x++) {
                $i = $x * $channels;
                if ($colorType === 4) {
                    $alpha = $row[$i + 1] / 255;
                    $sourceRed = $sourceGreen = $sourceBlue = $row[$i];
                } else {
                    $alpha = $row[$i + 3] / 255;
                    $sourceRed = $row[$i]; $sourceGreen = $row[$i + 1]; $sourceBlue = $row[$i + 2];
                }
                $red = (int)round(($sourceRed * $alpha) + (255 * (1 - $alpha)));
                $green = (int)round(($sourceGreen * $alpha) + (255 * (1 - $alpha)));
                $blue = (int)round(($sourceBlue * $alpha) + (255 * (1 - $alpha)));
                $rgb .= chr($red) . chr($green) . chr($blue);
            }
        }
        $previous = $row;
    }
    $pngData = '';
    for ($y = 0, $strideRgb = $width * 3; $y < $height; $y++) $pngData .= "\0" . substr($rgb, $y * $strideRgb, $strideRgb);
    $chunk = static function ($name, $data) { return pack('N', strlen($data)) . $name . $data . pack('N', crc32($name . $data)); };
    $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)) . $chunk('IDAT', gzcompress($pngData, 6)) . $chunk('IEND', '');
    return @file_put_contents($temp, $png) !== false ? $temp : $path;
}

class LaporanAngsuranPDF extends TCPDF {
    public $watermarkPath = '';
    public $statementStart = '';
    public $statementEnd = '';
    public $createdAt = '';
    public $organizationName = '';
    public function Header() {
        if ($this->watermarkPath !== '' && is_file($this->watermarkPath)) {
            // Pola watermark berulang diagonal agar menyerupai security pattern pada rekening koran.
            $this->setAlpha(0.10);
            [$logoW, $logoH] = ukuranLogoProporsional($this->watermarkPath, 24, 14);
            $pageW = $this->getPageWidth();
            $pageH = $this->getPageHeight();
            for ($row = -1; $row < (int)ceil($pageH / 25) + 1; $row++) {
                for ($col = -1; $col < (int)ceil($pageW / 31) + 1; $col++) {
                    $x = 7 + ($col * 31) + (($row % 2) ? 15 : 0);
                    $y = 10 + ($row * 25);
                    $this->StartTransform();
                    // TCPDF: sudut positif membuat logo naik ke kanan pada orientasi portrait.
                    $this->Rotate(35, $x + ($logoW / 2), $y + ($logoH / 2));
                    $this->Image($this->watermarkPath, $x, $y, $logoW, $logoH, '', '', '', false, 300);
                    $this->StopTransform();
                }
            }
            $this->setPageMark();
            $this->setAlpha(1);
        }
        // Place the uploaded logo in the report masthead after registering the
        // watermark as background, so the brand image is not repeated on pages.
        if ($this->watermarkPath !== '' && is_file($this->watermarkPath)) {
            [$brandW, $brandH] = ukuranLogoProporsional($this->watermarkPath, 88, 26);
            $this->Image($this->watermarkPath, 10, 10 + (26 - $brandH) / 2, $brandW, $brandH, '', '', '', false, 300);
        }
        $pageW = $this->getPageWidth();
        $this->SetTextColor(0, 0, 0);
        $this->SetXY(105, 11);
        $this->SetFont('helvetica', 'B', 15);
        $this->Cell($pageW - 115, 8, 'LAPORAN TRANSAKSI ANGSURAN', 0, 1, 'R');
        $this->SetXY(105, 20);
        $this->SetFont('helvetica', 'I', 9);
        $this->Cell($pageW - 115, 5, 'STATEMENT OF FINANCIAL TRANSACTION', 0, 1, 'R');
        $this->SetXY(105, 27);
        $this->SetFont('helvetica', '', 9);
        $this->Cell($pageW - 115, 5, $this->organizationName, 0, 1, 'R');
        $this->SetDrawColor(8, 66, 41);
        $this->SetLineWidth(0.9);
        $this->Line(10, 43, $pageW - 10, 43);
    }
    public function Footer() {
        $formatTanggal = static function ($tanggal) {
            $bulan = ['January'=>'Januari','February'=>'Februari','March'=>'Maret','April'=>'April','May'=>'Mei','June'=>'Juni','July'=>'Juli','August'=>'Agustus','September'=>'September','October'=>'Oktober','November'=>'November','December'=>'Desember'];
            return date('d', strtotime($tanggal)) . '_' . ($bulan[date('F', strtotime($tanggal))] ?? date('F', strtotime($tanggal))) . date('_Y', strtotime($tanggal));
        };
        $pageW = $this->getPageWidth();
        $this->SetXY(10, -17);
        $this->SetTextColor(130, 130, 130);
        $this->SetFont('helvetica', 'I', 7);
        $this->Cell(100, 4, 'StatementMPS ' . $formatTanggal($this->statementStart), 0, 0, 'L');
        $this->SetXY($pageW - 100, -17);
        $this->Cell(90, 4, 'Created By MPS', 0, 0, 'R');
        $this->SetXY(10, -13);
        $this->Cell(100, 4, $formatTanggal($this->statementEnd), 0, 0, 'L');
        $this->SetXY($pageW - 100, -13);
        $this->Cell(90, 4, $this->createdAt . ' Time', 0, 0, 'R');
    }
}
$pdf = new LaporanAngsuranPDF('P', 'mm', 'A4', true, 'UTF-8', false);
$pdf->statementStart = $start_date;
$pdf->statementEnd = $end_date;
$pdf->createdAt = date('d/m/Y H:i');
$pdf->organizationName = trim((string)($koperasi['nama'] ?? '')) ?: 'Modal Prima Sejahtera';
$logoName = !empty($koperasi['logo_pdf']) ? $koperasi['logo_pdf'] : ($koperasi['logo'] ?? '');
$logoPath = $logoName ? dirname(__DIR__) . '/uploads/logo/' . basename((string)$logoName) : '';
$pdf->watermarkPath = logoUntukTcpdf($logoPath);

// Set document information
$pdf->SetCreator('Koperasi System');
$pdf->SetAuthor('Administrator');
$pdf->SetTitle('Laporan Angsuran');
$pdf->SetSubject('Laporan Angsuran Pinjaman');

// Set default header data - KOSONGKAN HEADER BAWAAN
$pdf->setHeaderData('', 0, '', '', array(0,0,0), array(0,0,0));

// Set header and footer fonts
$pdf->setHeaderFont(Array('helvetica', '', 10));
$pdf->setFooterFont(Array('helvetica', '', 8));

// Set margins
$pdf->SetMargins(10, 10, 10);
$pdf->SetHeaderMargin(0);
$pdf->SetFooterMargin(25);

// Set auto page breaks
$pdf->SetAutoPageBreak(TRUE, 16);
$pdf->setPrintHeader(true);
$pdf->setHeaderTemplateAutoreset(true);
$pdf->setPrintFooter(true);

// ============================================
// FUNGSI UNTUK MEMBUAT KOP
// ============================================
function buatKop($pdf, $koperasi) {
    // Ruang header sengaja mengikuti format rekening koran pada referensi.
}

// ============================================
// FUNGSI UNTUK MEMBUAT HEADER LAPORAN
// ============================================
function buatHeaderLaporan($pdf, $start_date, $end_date, $anggota_info, $status_info, $pinjaman_info) {
    global $filter_anggota, $db, $koperasi, $summary, $saldoAwal;
    $nama = $summary['nama_lengkap'] ?? ($anggota_info ?: 'Semua Anggota');
    $alamat = trim((string)($summary['alamat'] ?? '')) ?: '-';
    $rekening = trim((string)($summary['rekening_bank'] ?? '')) ?: '-';
    $kodeAnggota = trim((string)($summary['kode_anggota'] ?? '')) ?: '-';
    $produk = trim((string)($summary['jenis_pinjaman'] ?? '')) ?: '-';
    $kodePinjaman = trim((string)($summary['kode_pinjaman'] ?? ($pinjaman_info ?: ''))) ?: '-';
    $unitKerja = trim((string)($koperasi['nama'] ?? '')) ?: 'Modal Prima Sejahtera';
    $xLeft = 10;
    $xRight = 105;
    $pdf->SetDrawColor(218, 225, 230);
    $pdf->SetLineWidth(0.8);
    $pdf->SetFillColor(247, 249, 250);
    $pdf->Rect($xLeft, 49, 88, 35, 'DF');

    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetXY(12, 52.5);
    $pdf->SetFont('helvetica', 'B', 9.5);
    $pdf->Cell(84, 5, 'Kepada Yth. :', 0, 1, 'L');
    $pdf->SetXY(12, 58);
    $pdf->SetFont('helvetica', 'I', 8);
    $pdf->SetTextColor(130, 130, 130);
    $pdf->Cell(84, 4, 'To :', 0, 1, 'L');
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetXY(12, 64);
    $pdf->SetFont('helvetica', 'B', 10.5);
    $pdf->Cell(84, 6, $nama, 0, 1, 'L');
    $pdf->SetXY(12, 71.5);
    $pdf->SetFont('helvetica', '', 8.5);
    $pdf->MultiCell(84, 4, $alamat, 0, 'L', false, 1, '', '', true, 0, false, true, 8, 'T');

    $info = [
        ['Tanggal Laporan', 'Statement Date', date('d/m/Y')],
        ['Periode Transaksi', 'Transaction Period', date('d/m/Y', strtotime($start_date)) . ' - ' . date('d/m/Y', strtotime($end_date))],
        ['Produk', 'Product', $produk],
        ['No. Pinjaman', 'Loan No.', $kodePinjaman],
    ];
    foreach ($info as $i => [$label, $english, $value]) {
        $y = 50 + ($i * 8);
        $pdf->SetXY($xRight, $y);
        $pdf->SetFont('helvetica', '', 9);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Cell(35, 5, $label, 0, 0, 'L');
        $pdf->Cell(3, 5, ':', 0, 0, 'C');
        $pdf->Cell(57, 5, $value, 0, 1, 'L');
        $pdf->SetXY($xRight, $y + 3.5);
        $pdf->SetFont('helvetica', 'I', 7.5);
        $pdf->SetTextColor(130, 130, 130);
        $pdf->Cell(38, 4, $english, 0, 1, 'L');
    }

    $details = [
        [$xLeft + 2, 88, 'No. Anggota', 'Account No', $kodeAnggota, 38],
        [$xLeft + 2, 99, 'Valuta', 'Currency', 'IDR', 38],
        [$xLeft + 2, 110, 'No. Rekening', 'Account Number', $rekening, 38],
        [$xRight, 88, 'Unit Kerja', 'Business Unit', $unitKerja, 31],
    ];
    foreach ($details as [$x, $y, $label, $english, $value, $labelWidth]) {
        $pdf->SetXY($x, $y);
        $pdf->SetFont('helvetica', '', 9);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Cell($labelWidth, 5, $label, 0, 0, 'L');
        $pdf->SetXY($x, $y + 3.5);
        $pdf->SetFont('helvetica', 'I', 7.5);
        $pdf->SetTextColor(130, 130, 130);
        $pdf->Cell($labelWidth, 3.5, $english, 0, 1, 'L');
        $pdf->SetXY($x + $labelWidth, $y);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('helvetica', '', 9);
        $pdf->Cell(4, 5, ':', 0, 0, 'C');
        $valueWidth = max(20, $pdf->getPageWidth() - 10 - ($x + $labelWidth + 4));
        $pdf->Cell($valueWidth, 5, $value, 0, 1, 'L');
    }

    $labelId = 'Saldo awal';
    $labelEn = 'Opening balance';
    $saldoText = 'Rp ' . number_format((float)$saldoAwal, 0, ',', '.');
    $pdf->SetFont('helvetica', '', 9);
    $idWidth = $pdf->GetStringWidth($labelId);
    $pdf->SetFont('helvetica', 'B', 9);
    $saldoWidth = $pdf->GetStringWidth($saldoText);
    $saldoX = $pdf->getPageWidth() - 10 - $idWidth - 4 - $saldoWidth;
    $pdf->SetXY($saldoX, 120);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetFont('helvetica', '', 9);
    $pdf->Cell($idWidth, 5, $labelId, 0, 0, 'L');
    $pdf->Cell(4, 5, ':', 0, 0, 'C');
    $pdf->SetFont('helvetica', 'B', 9);
    $pdf->Cell($saldoWidth, 5, $saldoText, 0, 1, 'L');
    $pdf->SetXY($saldoX, 123.5);
    $pdf->SetFont('helvetica', 'I', 7.5);
    $pdf->SetTextColor(130, 130, 130);
    $pdf->Cell($idWidth + 4 + $saldoWidth, 4, $labelEn, 0, 1, 'R');
}

// Add a page
$pdf->AddPage();

// Buat kop
buatKop($pdf, $koperasi);

// Buat header laporan
buatHeaderLaporan($pdf, $start_date, $end_date, $anggota_info, $status_info, $pinjaman_info);
$tableX = 10;
$tableY = 132;
$headerHeight = 20;
$widths = [27, 55, 20, 20, 24, 22, 22];
$headers = [
    ['Tanggal Transaksi', 'Transaction Date'],
    ['Uraian Transaksi', 'Transaction Description'],
    ['Metode', 'Method'],
    ['Angsuran', 'Installment'],
    ['Simpanan', 'Savings'],
    ['Kredit', 'Credit'],
    ['Saldo', 'Balance'],
];
$drawTableHeader = static function ($pdf, $xStart, $yStart) use ($headers, $widths, $headerHeight) {
    $pdf->SetDrawColor(8, 66, 41);
    $pdf->SetLineWidth(0.4);
    $x = $xStart;
    foreach ($headers as $i => [$label, $english]) {
        $pdf->SetFillColor(8, 66, 41);
        $pdf->Rect($x, $yStart, $widths[$i], $headerHeight, 'DF');
        $pdf->SetXY($x + 1, $yStart + 1.5);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('helvetica', 'B', 8.5);
        $pdf->MultiCell($widths[$i] - 2, 3.3, $label, 0, 'C', false, 0, '', '', true, 0, false, true, 7, 'M');
        $pdf->SetXY($x + 1, $yStart + 11.5);
        $pdf->SetTextColor(190, 206, 198);
        $pdf->SetFont('helvetica', 'I', 7);
        $pdf->MultiCell($widths[$i] - 2, 3, $english, 0, 'C', false, 0, '', '', true, 0, false, true, 8, 'T');
        $x += $widths[$i];
    }
};
$drawTableHeader($pdf, $tableX, $tableY);
$pdf->SetTextColor(20, 20, 20);
$rowY = $tableY + $headerHeight;

$saldoBerjalan = $saldoAwal;
$barisDiHalaman = 0;
foreach ($angsuran as $a) {
    $tanggal = $a['tanggal_event'];
    $nominal = (float)$a['kredit_event'];
    if ($nominal <= 0 && ($a['jenis_event'] ?? '') !== 'jadwal') continue;
    $saldoBerjalan = max(0, $saldoBerjalan - (float)$a['pokok_event']);
    $metodeRaw = strtolower(trim((string)($a['metode'] ?? '')));
    $metode = in_array($metodeRaw, ['cash', 'tunai'], true) ? 'Tunai' : ($metodeRaw === 'transfer' ? 'Transfer' : '-');
    $nomorAngsuran = in_array(($a['jenis_event'] ?? ''), ['pelunasan','denda'], true) ? '-' : ('Ke-' . (int)$a['angsuran_ke']);
    $uraian = (string)$a['keterangan_event'];
    if ($filter_anggota === '') $uraian = ($a['nama_lengkap'] ?? 'Anggota') . ' (' . ($a['kode_anggota'] ?? '-') . ') - ' . $uraian;
    $tanggalTampil = !empty($a['tanpa_waktu']) ? date('d/m/y', strtotime($tanggal)) : date('d/m/y H:i', strtotime($tanggal));
    $values = [$tanggalTampil, $uraian, $metode, $nomorAngsuran, (string)($a['nama_simpanan'] ?? '-'), 'Rp ' . number_format($nominal, 0, ',', '.'), 'Rp ' . number_format($saldoBerjalan, 0, ',', '.')];
    $rowAlignments = ['L', 'L', 'C', 'C', 'L', 'R', 'R'];
    $h = 9;
    $pdf->SetFont('helvetica', '', 9);
    foreach ($values as $i => $value) $h = max($h, min(20, $pdf->getStringHeight($widths[$i] - 2, $value, false, true, '', 1) + 1.5));
    if ($rowY + $h > $pdf->getPageHeight() - 29) {
        $pdf->AddPage();
        // Header is drawn for this page; reset the template and draw it in place.
        $pdf->resetHeaderTemplate();
        $tableY = 49;
        $drawTableHeader($pdf, $tableX, $tableY);
        $rowY = $tableY + $headerHeight;
        $barisDiHalaman = 0;
    }
    // Restart striping on each page so the first detail row stays white.
    $barisDiHalaman++;
    $rowFill = ($barisDiHalaman % 2) === 0;
    $pdf->SetFillColor(240, 247, 243);
    $x = $tableX;
    foreach ($values as $i => $value) {
        $pdf->SetXY($x, $rowY);
        $pdf->SetDrawColor(8, 66, 41);
        $pdf->SetLineWidth(0.25);
        $isLate = ($a['jenis_event'] ?? '') === 'jadwal' && ($a['status_angsuran'] ?? '') === 'telat';
        $pdf->SetTextColor($isLate ? 190 : 20, $isLate ? 35 : 20, $isLate ? 35 : 20);
        $pdf->SetFont('helvetica', '', 8.5);
        $pdf->MultiCell($widths[$i], $h, $value, 'LRB', $rowAlignments[$i], $rowFill, 0, '', '', true, 0, false, true, $h, 'M');
        $x += $widths[$i];
    }
    $rowY += $h;
}
if (!$angsuran) {
    $pdf->SetXY($tableX, $rowY);
    $pdf->SetFont('times', 'I', 8);
    $pdf->Cell(array_sum($widths), 8, 'Tidak ada transaksi angsuran atau denda pada periode ini.', 'LRB', 0, 'C');
    $rowY += 8;
}

// Output PDF
$namaFilePdf = 'Laporan_Angsuran_' . date('Ymd', strtotime($start_date)) . '_' . date('Ymd', strtotime($end_date));
if ($filter_anggota !== '' && !empty($summary['kode_anggota'])) {
    $namaFilePdf .= '_' . preg_replace('/[^A-Za-z0-9_-]/', '-', (string)$summary['kode_anggota']);
}
$pdf->Output($namaFilePdf . '.pdf', (string)($_GET['download'] ?? '') === '1' ? 'D' : 'I');
?>
