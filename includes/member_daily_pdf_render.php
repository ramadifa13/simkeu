<?php
$pdf = new SimkeuStatementPDF('P', 'mm', 'A4', true, 'UTF-8', false);
$pdf->SetCreator(APP_NAME);
$pdf->SetTitle('Laporan Harian ' . $anggota['kode_anggota']);
$pdf->organizationName = (string) $koperasi['nama'];
$pdf->documentTitle = 'LAPORAN HARIAN TRANSAKSI';
$pdf->documentSubtitle = 'DAILY TRANSACTION STATEMENT';
$pdf->watermarkPath = statementLogoPath($koperasi);
$pdf->statementStart = $tanggal;
$pdf->statementEnd = $tanggal;
$pdf->createdAt = date('d/m/Y H:i');
$pdf->SetMargins(10, 49, 10);
$pdf->SetAutoPageBreak(true, 24);
$pdf->setPrintHeader(true);
$pdf->setPrintFooter(true);
$pdf->AddPage();

$pageW = $pdf->getPageWidth();
$leftX = 10; $boxY = 48; $leftW = 77; $rightX = 91; $rightW = $pageW - 101;
$pdf->SetDrawColor(8, 66, 41); $pdf->SetFillColor(246, 249, 247); $pdf->SetLineWidth(.35);
$pdf->Rect($leftX, $boxY, $leftW, 27, 'DF');
$pdf->SetXY($leftX + 3, $boxY + 3); $pdf->SetTextColor(20, 35, 28); $pdf->SetFont('helvetica', 'B', 9);
$pdf->Cell($leftW - 6, 5, 'Kepada Yth. / To :');
$pdf->SetXY($leftX + 3, $boxY + 10); $pdf->SetFont('helvetica', 'B', 10);
$pdf->MultiCell($leftW - 6, 5, (string) $anggota['nama_lengkap'], 0, 'L');
$pdf->SetX($leftX + 3); $pdf->SetFont('helvetica', '', 8);
$pdf->MultiCell($leftW - 6, 4, trim((string) ($anggota['alamat'] ?: '-')), 0, 'L');
$pdf->SetXY($rightX, $boxY + 2); $pdf->SetFont('helvetica', '', 8.5);
$details = [
    ['Tanggal Laporan / Date', date('d/m/Y')],
    ['Periode Transaksi / Period', $parsed->format('d/m/Y') . ' - ' . $parsed->format('d/m/Y')],
    ['Produk / Product', (($infoPinjaman['produk'] ?? '') ?: '-')],
    ['No. Pinjaman / Loan', (($infoPinjaman['pinjaman'] ?? '') ?: '-')],
];
foreach ($details as [$label, $value]) {
    $pdf->SetX($rightX); $pdf->Cell(39, 5, $label . ' :'); $pdf->MultiCell($rightW - 39, 5, $value, 0, 'L');
}
$pdf->SetY(80); $pdf->SetFont('helvetica', '', 8.5);
$pdf->Cell(82, 6, 'No. Anggota / Account No :  ' . ($anggota['kode_anggota'] ?: '-'));
$pdf->Cell(0, 6, 'Unit Kerja / Business Unit :  ' . $koperasi['nama'], 0, 1);
$pdf->Cell(82, 6, 'Valuta / Currency :  IDR');
$pdf->Cell(0, 6, 'No. Rekening / Account Number :  ' . (($anggota['rekening_bank'] ?? '') ?: '-'), 0, 1);
$pdf->SetTextColor(20, 35, 28); $pdf->SetFont('helvetica', 'B', 8.5);
$pdf->Cell(0, 6, 'Saldo simpanan awal / Opening savings balance: ' . formatRupiah($saldo), 0, 1, 'R');
$pdf->Ln(1);

$widths = [25, 51, 18, 21, 24, 23, 28];
$headers = [
    ['Tanggal Transaksi', 'Transaction Date'], ['Uraian Transaksi', 'Transaction Description'],
    ['Metode', 'Method'], ['Angsuran', 'Installment'], ['Simpanan', 'Savings'],
    ['Debet', 'Debit'], ['Saldo', 'Balance'],
];
$drawHeader = static function () use ($pdf, $headers, $widths): void {
    $pdf->SetDrawColor(8, 66, 41); $pdf->SetFillColor(8, 66, 41); $pdf->SetTextColor(255, 255, 255);
    $headerY = $pdf->GetY(); $x = 10;
    foreach ($headers as $i => $label) {
        $w = $widths[$i]; $pdf->Rect($x, $headerY, $w, 17, 'DF');
        $pdf->SetXY($x + 1, $headerY + 2); $pdf->SetFont('helvetica', 'B', 7.5);
        $pdf->Cell($w - 2, 5, $label[0], 0, 0, 'C');
        $pdf->SetXY($x + 1, $headerY + 8); $pdf->SetTextColor(205, 222, 214); $pdf->SetFont('helvetica', 'I', 6.5);
        $pdf->MultiCell($w - 2, 5, $label[1], 0, 'C');
        $pdf->SetTextColor(255, 255, 255); $x += $w;
    }
    $pdf->SetXY(10, $headerY + 17);
};
$drawHeader();
$totalAngsuran = 0.0; $totalSimpanan = 0.0; $totalDebet = 0.0;
$drawRow = static function (array $cells, float $height, bool $fill = false) use ($pdf, $widths): void {
    $x = 10; $y = $pdf->GetY(); $pdf->SetDrawColor(8, 66, 41);
    $pdf->SetFillColor($fill ? 241 : 255, $fill ? 247 : 255, $fill ? 243 : 255);
    foreach ($cells as $i => $cell) {
        $w = $widths[$i]; $pdf->Rect($x, $y, $w, $height, $fill ? 'DF' : 'D');
        $pdf->SetXY($x + 1, $y + 1); $pdf->SetTextColor(25, 45, 35); $pdf->SetFont('helvetica', '', 7);
        $align = $i === 1 ? 'L' : ($i > 2 ? 'R' : 'L');
        $pdf->MultiCell($w - 2, $height - 2, (string) $cell, 0, $align, false);
        $x += $w;
    }
    $pdf->SetY($y + $height);
};
foreach ($rows as $index => $r) {
    $angsuran = (float) $r['angsuran']; $simpanan = (float) $r['simpanan']; $debet = (float) $r['debet'];
    $saldo += $simpanan - $debet; $totalAngsuran += $angsuran; $totalSimpanan += $simpanan; $totalDebet += $debet;
    $cells = [date('d/m/Y H:i', strtotime($r['tanggal'])), (string) $r['uraian'], (string) ($r['metode'] ?? '-'),
        $angsuran > 0 ? formatRupiah($angsuran) : '-', $simpanan > 0 ? formatRupiah($simpanan) : '-',
        $debet > 0 ? formatRupiah($debet) : '-', formatRupiah($saldo)];
    $height = max(7, $pdf->getStringHeight($widths[1] - 2, $cells[1], false, true, '', 1) + 2);
    if ($pdf->GetY() + $height > $pdf->getPageHeight() - 25) { $pdf->AddPage(); $pdf->SetY(49); $drawHeader(); }
    $drawRow($cells, $height, $index % 2 === 1);
}
if (!$rows) $drawRow(['', 'Tidak ada transaksi pada tanggal ini.', '', '-', '-', '-', formatRupiah($saldo)], 8);
$pdf->SetFont('helvetica', 'B', 7.5); $pdf->SetTextColor(20, 45, 34); $pdf->SetDrawColor(8, 66, 41);
$pdf->Cell(array_sum(array_slice($widths, 0, 3)), 8, 'Total transaksi hari ini / Daily total', 1, 0, 'L');
$pdf->Cell($widths[3], 8, formatRupiah($totalAngsuran), 1, 0, 'R');
$pdf->Cell($widths[4], 8, formatRupiah($totalSimpanan), 1, 0, 'R');
$pdf->Cell($widths[5], 8, formatRupiah($totalDebet), 1, 0, 'R');
$pdf->Cell($widths[6], 8, formatRupiah($saldo), 1, 1, 'R');
$pdf->Output('laporan-transaksi-' . $anggota['kode_anggota'] . '-' . $tanggal . '.pdf', 'I');
