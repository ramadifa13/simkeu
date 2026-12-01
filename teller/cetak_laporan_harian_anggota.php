<?php
require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../tcpdf/tcpdf.php';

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

$q = $db->prepare('SELECT id,kode_anggota,nama_lengkap,alamat,telepon,user_id FROM anggota WHERE id=?');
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
        'debet' => $isDebit ? (float) $r['jumlah'] : 0.0, 'arah' => $r['arah'],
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
        'angsuran' => (float) $r['jumlah'], 'simpanan' => 0.0, 'debet' => 0.0, 'arah' => 'angsuran',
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
        'angsuran' => (float) $r['jumlah'], 'simpanan' => 0.0, 'debet' => 0.0, 'arah' => 'angsuran',
    ];
}
usort($rows, static function ($a, $b) {
    $cmp = strcmp((string) $a['tanggal'], (string) $b['tanggal']);
    return $cmp !== 0 ? $cmp : strcmp((string) $a['kode'], (string) $b['kode']);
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
$koperasi = $db->query('SELECT nama,alamat,telepon,email FROM koperasi WHERE id=1')->fetch(PDO::FETCH_ASSOC)
    ?: ['nama' => APP_NAME, 'alamat' => '', 'telepon' => '', 'email' => ''];

class SimkeuMemberStatementPdf extends TCPDF
{
    public function Footer()
    {
        $this->SetY(-12);
        $this->SetFont('helvetica', 'I', 8);
        $this->Cell(0, 5, 'StatementMPS · Created By MPS · Halaman ' . $this->getAliasNumPage() . ' / Page ' . $this->getAliasNbPages(), 0, 0, 'R');
    }
}

$pdf = new SimkeuMemberStatementPdf('L', 'mm', 'A4', true, 'UTF-8', false);
$pdf->SetCreator(APP_NAME);
$pdf->SetTitle('Laporan Transaksi Angsuran ' . $anggota['kode_anggota']);
$pdf->SetMargins(13, 13, 13);
$pdf->SetAutoPageBreak(true, 17);
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(true);
$pdf->AddPage();
$pdf->SetFont('helvetica', 'B', 16);
$pdf->Cell(0, 8, $koperasi['nama'], 0, 1, 'C');
$pdf->SetFont('helvetica', '', 9);
$pdf->Cell(0, 5, trim((string) $koperasi['alamat']), 0, 1, 'C');
$pdf->Ln(2);
$pdf->SetFont('helvetica', 'B', 13);
$pdf->Cell(0, 7, 'LAPORAN TRANSAKSI ANGSURAN', 0, 1, 'C');
$pdf->SetFont('helvetica', 'I', 9);
$pdf->Cell(0, 5, 'STATEMENT OF FINANCIAL TRANSACTION', 0, 1, 'C');
$pdf->Ln(3);

$pdf->SetFont('helvetica', 'B', 9);
$pdf->Cell(33, 5, 'Kepada Yth. / To');
$pdf->SetFont('helvetica', '', 9);
$pdf->Cell(105, 5, ': ' . $anggota['nama_lengkap']);
$pdf->SetFont('helvetica', 'B', 9);
$pdf->Cell(38, 5, 'Tanggal Laporan / Date');
$pdf->SetFont('helvetica', '', 9);
$pdf->Cell(0, 5, ': ' . date('d/m/Y'), 0, 1);
$pdf->SetFont('helvetica', 'B', 9);
$pdf->Cell(33, 5, 'Alamat / Address');
$pdf->SetFont('helvetica', '', 9);
$pdf->Cell(105, 5, ': ' . ($anggota['alamat'] ?: '-'));
$pdf->SetFont('helvetica', 'B', 9);
$pdf->Cell(38, 5, 'Periode Transaksi');
$pdf->SetFont('helvetica', '', 9);
$pdf->Cell(0, 5, ': ' . $parsed->format('d/m/Y') . ' - ' . $parsed->format('d/m/Y'), 0, 1);
$pdf->SetFont('helvetica', 'B', 9);
$pdf->Cell(33, 5, 'No. Rekening / Account');
$pdf->SetFont('helvetica', '', 9);
$pdf->Cell(105, 5, ': ' . $anggota['kode_anggota'] . ' / User ID ' . $anggota['user_id']);
$pdf->SetFont('helvetica', 'B', 9);
$pdf->Cell(38, 5, 'Produk / Pinjaman');
$pdf->SetFont('helvetica', '', 9);
$pdf->Cell(0, 5, ': ' . (($infoPinjaman['produk'] ?? '') ?: '-') . ' / ' . (($infoPinjaman['pinjaman'] ?? '') ?: '-'), 0, 1);
$pdf->SetFont('helvetica', 'B', 9);
$pdf->Cell(33, 5, 'Valuta / Currency');
$pdf->SetFont('helvetica', '', 9);
$pdf->Cell(105, 5, ': IDR');
$pdf->SetFont('helvetica', 'B', 9);
$pdf->Cell(38, 5, 'Bunga / Margin');
$pdf->SetFont('helvetica', '', 9);
$pdf->Cell(0, 5, ': ' . (($infoPinjaman['bunga'] ?? '') ?: '-'), 0, 1);
$pdf->Ln(4);

$widths = [28, 72, 28, 28, 28, 28, 37];
$headers = [
    ['Tanggal Transaksi', 'Transaction Date'],
    ['Uraian Transaksi', 'Transaction Description'],
    ['Metode', 'Method'],
    ['Angsuran', 'Installment'],
    ['Simpanan', 'Savings'],
    ['Debet', 'Debit'],
    ['Saldo', 'Balance'],
];
$pdf->SetFillColor(8, 78, 57);
$pdf->SetTextColor(255, 255, 255);
$pdf->SetFont('helvetica', 'B', 8);
foreach ($headers as $i => $label) {
    $pdf->MultiCell($widths[$i], 10, $label[0] . "\n" . $label[1], 1, 'C', true, 0);
}
$pdf->Ln();
$pdf->SetTextColor(30, 50, 43);
$pdf->SetFont('helvetica', '', 8);
$totalAngsuran = 0.0;
$totalSimpanan = 0.0;
$totalDebet = 0.0;
foreach ($rows as $r) {
    $angsuran = (float) $r['angsuran'];
    $simpanan = (float) $r['simpanan'];
    $debet = (float) $r['debet'];
    $saldo += $simpanan - $debet;
    $totalAngsuran += $angsuran;
    $totalSimpanan += $simpanan;
    $totalDebet += $debet;
    $pdf->Cell($widths[0], 7, date('d/m/Y H:i', strtotime($r['tanggal'])), 1);
    $pdf->Cell($widths[1], 7, mb_substr($r['uraian'], 0, 50), 1);
    $pdf->Cell($widths[2], 7, $r['metode'] ?? '-', 1, 0, 'C');
    $pdf->Cell($widths[3], 7, $angsuran > 0 ? formatRupiah($angsuran) : '-', 1, 0, 'R');
    $pdf->Cell($widths[4], 7, $simpanan > 0 ? formatRupiah($simpanan) : '-', 1, 0, 'R');
    $pdf->Cell($widths[5], 7, $debet > 0 ? formatRupiah($debet) : '-', 1, 0, 'R');
    $pdf->Cell($widths[6], 7, formatRupiah($saldo), 1, 0, 'R');
    $pdf->Ln();
}
if (!$rows) {
    $pdf->Cell(array_sum($widths), 8, 'Tidak ada transaksi pada tanggal ini.', 1, 1, 'C');
}
$pdf->SetFont('helvetica', 'B', 8);
$pdf->Cell($widths[0] + $widths[1] + $widths[2], 8, 'Total transaksi hari ini', 1);
$pdf->Cell($widths[3], 8, formatRupiah($totalAngsuran), 1, 0, 'R');
$pdf->Cell($widths[4], 8, formatRupiah($totalSimpanan), 1, 0, 'R');
$pdf->Cell($widths[5], 8, formatRupiah($totalDebet), 1, 0, 'R');
$pdf->Cell($widths[6], 8, formatRupiah($saldo), 1, 1, 'R');

$pdf->Ln(5);
$pdf->SetFont('helvetica', 'B', 10);
$pdf->Cell(0, 7, 'Hari libur angsuran pada bulan ini', 0, 1);
$pdf->SetFont('helvetica', '', 9);
if ($libur) {
    foreach ($libur as $h) {
        $pdf->Cell(0, 5, date('d/m/Y', strtotime($h['tanggal'])) . ' - ' . $h['nama'], 0, 1);
    }
} else {
    $pdf->Cell(0, 5, 'Tidak ada hari libur angsuran yang tercatat.', 0, 1);
}

$pdf->Output('laporan-transaksi-' . $anggota['kode_anggota'] . '-' . $tanggal . '.pdf', 'I');
