<?php
require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/pembaruan_helper.php';
require_once __DIR__ . '/../includes/pinjaman_helper.php';
require_once __DIR__ . '/../tcpdf/tcpdf.php';
checkAnggota();

$ownerQuery = $db->prepare('SELECT id FROM anggota WHERE user_id=?');
$ownerQuery->execute([(int) $_SESSION['user_id']]);
$anggotaId = (int) $ownerQuery->fetchColumn();
$id = (int) ($_GET['id'] ?? 0);
$query = $db->prepare("SELECT b.id,b.kode_pembayaran,b.jumlah,b.referensi,b.dibuat_pada,b.diverifikasi_pada,b.sisa_pokok_setelah,p.kode_pinjaman,p.tenor,p.sisa_pokok,a.nama_lengkap,a.kode_anggota,u.nama_lengkap AS nama_teller FROM pembayaran_angsuran b JOIN pinjaman p ON p.id=b.pinjaman_id JOIN anggota a ON a.id=b.anggota_id LEFT JOIN users u ON u.id=b.diverifikasi_oleh WHERE b.id=? AND b.anggota_id=? AND b.metode='transfer' AND b.jenis='anggota' AND b.status='diterima'");
$query->execute([$id, $anggotaId]);
$payment = $query->fetch(PDO::FETCH_ASSOC);
if (!$payment) { http_response_code(404); exit('Kwitansi transfer tidak ditemukan.'); }
$namaTeller = trim((string) ($payment['nama_teller'] ?? '')) ?: 'Teller';
$query = $db->prepare('SELECT a.angsuran_ke,pa.jumlah FROM pembayaran_angsuran_alokasi pa JOIN angsuran a ON a.id=pa.angsuran_id WHERE pa.pembayaran_id=? ORDER BY a.angsuran_ke');
$query->execute([$id]);
$allocations = $query->fetchAll(PDO::FETCH_ASSOC);
if (!$allocations) { http_response_code(404); exit('Rincian pembayaran tidak ditemukan.'); }
$coop = $db->query('SELECT nama,alamat,telepon FROM koperasi WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: ['nama' => APP_NAME, 'alamat' => '', 'telepon' => ''];
$coopName = trim((string) $coop['nama']);
if (stripos($coopName, 'koperasi ') !== 0) $coopName = 'Koperasi ' . $coopName;
$refParts = explode(' | ', (string) ($payment['referensi'] ?? ''), 2);
$channel = strtoupper(trim($refParts[0] ?? 'TRANSFER'));
$reference = trim($refParts[1] ?? '');
$accounts = ['BRI' => 'BRI - 055301059637506', 'BCA' => 'BCA - 6140843871', 'MANDIRI' => 'Mandiri - 1410021519418', 'DANA' => 'DANA - 085247164688'];
$method = $channel === 'QRIS' ? 'QRIS - ' . $coopName : ($accounts[$channel] ?? $channel);
$verifiedAt = $payment['diverifikasi_pada'] ?: $payment['dibuat_pada'];
$receiptNo = 'KWT/' . date('m/Y', strtotime($verifiedAt)) . '/' . $payment['kode_pembayaran'];
$nextQuery = $db->prepare("SELECT MIN(tanggal_jatuh_tempo) FROM angsuran WHERE pinjaman_id=(SELECT pinjaman_id FROM pembayaran_angsuran WHERE id=?) AND status<>'lunas'");
$nextQuery->execute([$id]);
$nextDue = $nextQuery->fetchColumn();
$pdf = new TCPDF('P', 'mm', [152, 190], true, 'UTF-8', false);
$pdf->SetCreator($coopName);
$pdf->SetTitle('Kwitansi ' . $payment['kode_pembayaran']);
$pdf->SetPrintHeader(false); $pdf->SetPrintFooter(false);
$pdf->SetMargins(0, 0, 0); $pdf->SetAutoPageBreak(false, 0); $pdf->AddPage();
$green = [7, 67, 42]; $gold = [241, 211, 29]; $ink = [23, 29, 26]; $muted = [112, 119, 115];
$pdf->SetFillColor(...$green); $pdf->Rect(0, 0, 152, 30, 'F');
$pdf->SetXY(7, 4); $pdf->SetTextColor(255, 255, 255); $pdf->SetFont('helvetica', 'B', 14); $pdf->Cell(138, 6, strtoupper($coopName), 0, 1, 'L');
$pdf->SetX(7); $pdf->SetTextColor(...$gold); $pdf->SetFont('helvetica', '', 9); $pdf->Cell(138, 5, trim($coop['alamat'] . ' - Telp. ' . $coop['telepon']), 0, 1, 'L');
$pdf->SetX(7); $pdf->SetTextColor(255, 255, 255); $pdf->SetFont('helvetica', 'B', 11); $pdf->Cell(138, 7, 'KWITANSI PEMBAYARAN ANGSURAN', 0, 1, 'L');

$pdf->SetTextColor(...$ink); $pdf->SetXY(7, 33); $pdf->SetFont('helvetica', 'B', 9.5); $pdf->Cell(103, 5, 'No. Kwitansi : ' . $receiptNo, 0, 1, 'L');
$pdf->SetX(7); $pdf->SetFont('helvetica', '', 9); $pdf->SetTextColor(75, 75, 75); $pdf->Cell(103, 5, 'Tanggal : ' . formatTanggalUi($verifiedAt), 0, 1, 'L');
$pdf->SetFillColor(232, 245, 235); $pdf->SetDrawColor(...$green); $pdf->SetTextColor(...$green); $pdf->SetFont('helvetica', 'B', 9); $pdf->RoundedRect(113, 33, 32, 9, 3, '1111', 'F'); $pdf->SetXY(117, 35); $pdf->Cell(18, 5, 'LUNAS', 0, 0, 'C');
$pdf->SetDrawColor(...$green); $pdf->SetLineWidth(.75); $pdf->Line(137.5, 37.3, 139.4, 39.1); $pdf->Line(139.4, 39.1, 142.6, 35.3);
$pdf->SetDrawColor(...$green); $pdf->SetLineWidth(.55); $pdf->Line(7, 47, 145, 47);

$putField = static function (TCPDF $pdf, float $y, string $label, string $value, float $valueSize = 10.5): void {
    $pdf->SetXY(7, $y); $pdf->SetTextColor(112, 119, 115); $pdf->SetFont('helvetica', '', 9); $pdf->Cell(138, 5, $label, 0, 1, 'L');
    $pdf->SetX(7); $pdf->SetTextColor(23, 29, 26); $pdf->SetFont('helvetica', '', $valueSize); $pdf->MultiCell(138, 6, $value, 0, 'L', false, 1);
};
$installments = implode(', ', array_map(static fn(array $item): string => 'Ke-' . (int) $item['angsuran_ke'], $allocations));
$putField($pdf, 51, 'Telah Diterima Dari', $payment['nama_lengkap'] . ' - Anggota No. ' . $payment['kode_anggota'], 10.5);
$putField($pdf, 66, 'Untuk Pembayaran', 'Angsuran Pinjaman ' . $installments . ' dari ' . (int) $payment['tenor'] . ' Bulan', 10.5);
$putField($pdf, 81, 'Metode Pembayaran', 'Transfer ' . $method . ($reference !== '' ? ' - Ref. ' . $reference : ''), 9.5);
$putField($pdf, 96, 'Tanggal Transfer', formatTanggalUi($verifiedAt, true), 10);

$pdf->SetFillColor(...$green); $pdf->RoundedRect(7, 113, 138, 18, 3, '1111', 'F');
$pdf->SetXY(10, 115); $pdf->SetTextColor(...$gold); $pdf->SetFont('helvetica', 'B', 9); $pdf->Cell(64, 5, 'JUMLAH DITERIMA', 0, 1, 'L');
$pdf->SetX(10); $pdf->SetTextColor(255, 255, 255); $pdf->SetFont('helvetica', 'B', 19); $pdf->Cell(68, 10, formatRupiah($payment['jumlah']), 0, 0, 'L');
$pdf->SetXY(79, 118); $pdf->SetFont('helvetica', '', 8); $pdf->SetTextColor(240, 245, 242); $pdf->MultiCell(62, 8, ucfirst(terbilang((int) $payment['jumlah'])) . ' Rupiah', 0, 'R');
$balanceText = 'Sisa Pinjaman : ' . formatRupiah($payment['sisa_pokok_setelah'] ?? $payment['sisa_pokok']);
if ($nextDue) $balanceText .= '  |  Jatuh tempo berikutnya : ' . formatTanggalUi($nextDue);
$pdf->SetXY(7, 135); $pdf->SetTextColor(75, 75, 75); $pdf->SetFont('helvetica', '', 8.5); $pdf->MultiCell(138, 5, $balanceText, 0, 'L');
$pdf->SetXY(7, 144); $pdf->SetTextColor(...$ink); $pdf->SetFont('helvetica', 'B', 9); $pdf->MultiCell(138, 5, 'Terima kasih, pembayaran Anda sudah kami terima dan tercatat.', 0, 'L');
$pdf->SetXY(7, 153); $pdf->SetFont('helvetica', '', 9); $pdf->Cell(138, 5, 'Mojokerto, ' . formatTanggalUi($verifiedAt), 0, 1, 'L');
$pdf->SetXY(7, 160); $pdf->SetTextColor(...$muted); $pdf->SetFont('helvetica', '', 8.5); $pdf->Cell(69, 5, 'Teller', 0, 0, 'L'); $pdf->Cell(69, 5, 'Anggota', 0, 1, 'R');
$pdf->SetXY(7, 178); $pdf->SetTextColor(...$ink); $pdf->Cell(69, 5, '( ' . $namaTeller . ' )', 0, 0, 'L'); $pdf->Cell(69, 5, '( ' . $payment['nama_lengkap'] . ' )', 0, 1, 'R');
$pdf->SetXY(7, 184); $pdf->SetTextColor(...$muted); $pdf->SetFont('helvetica', '', 7); $pdf->Cell(138, 3.5, 'Simpan kwitansi ini sebagai bukti pembayaran yang sah.', 0, 0, 'L');
$pdf->Output('kwitansi-' . $payment['kode_pembayaran'] . '.pdf', 'D');
