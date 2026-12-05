<?php
/**
 * Single implementation — Closing Angsuran Bulanan (Admin & Teller).
 * Kunci/buka periode: Admin saja (can('closing.lock') / can('closing.unlock')).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/cutoff_harian_helper.php';

if (!isLoggedIn()) {
    header('Location: ../login.php');
    exit;
}
if (!isAdmin() && !isTeller()) {
    http_response_code(403);
    exit('Akses ditolak.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tutup_closing'])) {
    if (!can('closing.lock')) {
        $_SESSION['error'] = 'Hanya Admin yang dapat menutup periode angsuran.';
    } else {
        try {
            layananValidasiToken();
            $b = trim($_POST['bulan'] ?? '');
            $ttdBendahara = validasiTtdDataUrl((string)($_POST['ttd_bendahara'] ?? ''), 'Tanda tangan Bendahara');
            $ttdPengurus = validasiTtdDataUrl((string)($_POST['ttd_pengurus'] ?? ''), 'Tanda tangan Pengurus');
            $h = tutupClosingAngsuran($db, $b, $_SESSION['user_id'], trim($_POST['catatan'] ?? ''), $ttdBendahara, $ttdPengurus);
            $_SESSION['success'] = 'Periode ' . $b . ' berhasil dikunci ('
                . $h['jumlah_pembayaran'] . ' pembayaran, '
                . formatRupiah((float)$h['total_pembayaran']) . ').';
        } catch (Exception $e) {
            $_SESSION['error'] = $e->getMessage();
        }
    }
    header('Location: closing_angsuran.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['buka_closing'])) {
    if (!can('closing.unlock')) {
        $_SESSION['error'] = 'Hanya Admin yang dapat membuka kunci periode angsuran.';
    } else {
        try {
            layananValidasiToken();
            $b = trim($_POST['bulan'] ?? '');
            bukaClosingAngsuran($db, $b, $_SESSION['user_id'], trim($_POST['catatan'] ?? ''));
            $_SESSION['success'] = 'Kunci periode ' . $b . ' berhasil dibuka. Backdate dan koreksi di bulan tersebut diizinkan lagi.';
        } catch (Exception $e) {
            $_SESSION['error'] = $e->getMessage();
        }
    }
    header('Location: closing_angsuran.php');
    exit;
}

$bulanNama = [
    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
    5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
];
$fmtBulan = static function ($ym) use ($bulanNama) {
    if (!is_string($ym) || !preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
        return (string)$ym;
    }
    $n = (int)$m[2];
    return ($bulanNama[$n] ?? $m[2]) . ' ' . $m[1];
};

$closing = closingTabelAda($db)
    ? $db->query("SELECT c.*, u.nama_lengkap FROM closing_angsuran_bulanan c LEFT JOIN users u ON u.id = c.ditutup_oleh ORDER BY c.bulan DESC")->fetchAll(PDO::FETCH_ASSOC)
    : [];

$previewMap = closingPreviewMap($db);
$lockedSet = [];
foreach ($closing as $row) {
    if (($row['status'] ?? '') === 'terkunci') {
        $lockedSet[$row['bulan']] = true;
    }
}

$bulanDefault = date('Y-m', strtotime('first day of last month'));
if (isset($lockedSet[$bulanDefault]) || !isset($previewMap[$bulanDefault])) {
    $bulanDefault = date('Y-m');
}
$previewDefault = $previewMap[$bulanDefault] ?? ['jumlah' => 0, 'total' => 0.0];

$bulanReview = (string)($_GET['review_bulan'] ?? $bulanDefault);
if (!closingBulanValid($bulanReview)) $bulanReview = $bulanDefault;
$cutoffReviewHarian = [];
$cutoffReviewMingguan = [];
if (isAdmin()) {
    $reviewAwal = $bulanReview . '-01';
    $reviewAkhir = date('Y-m-t', strtotime($reviewAwal));
    $qTables = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('teller_cutoff_harian','teller_cutoff_mingguan')");
    $reviewTables = $qTables->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('teller_cutoff_harian', $reviewTables, true)) {
        $qReview = $db->prepare("SELECT c.*,u.nama_lengkap AS nama_teller FROM teller_cutoff_harian c LEFT JOIN users u ON u.id=c.teller_id WHERE c.tanggal BETWEEN ? AND ? ORDER BY c.tanggal,c.id");
        $qReview->execute([$reviewAwal,$reviewAkhir]);
        $cutoffReviewHarian = $qReview->fetchAll(PDO::FETCH_ASSOC);
    }
    if (in_array('teller_cutoff_mingguan', $reviewTables, true)) {
        $qReview = $db->prepare("SELECT c.*,u.nama_lengkap AS nama_teller FROM teller_cutoff_mingguan c LEFT JOIN users u ON u.id=c.teller_id WHERE c.periode_selesai BETWEEN ? AND ? ORDER BY c.periode_mulai,c.periode_selesai,c.id");
        $qReview->execute([$reviewAwal,$reviewAkhir]);
        $cutoffReviewMingguan = $qReview->fetchAll(PDO::FETCH_ASSOC);
    }
}

$totalTerkunci = 0;
$totalPembayaran = 0;
$totalNominal = 0.0;
$terakhir = null;
foreach ($closing as $row) {
    if (($row['status'] ?? '') === 'terkunci') {
        $totalTerkunci++;
        $totalPembayaran += (int)$row['jumlah_pembayaran'];
        $totalNominal += (float)$row['total_pembayaran'];
        if ($terakhir === null) {
            $terakhir = $row;
        }
    }
}
$bulanBerjalanTerkunci = !empty($lockedSet[date('Y-m')]);

$page_title = 'Closing Angsuran';
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Closing Angsuran - <?php echo htmlspecialchars(APP_NAME); ?></title>
    <?php $uiAssetPrefix = '../'; include __DIR__ . '/layout/assets.php'; ?>
</head>
<body>
<?php include __DIR__ . '/layout/shell_start.php'; ?>
            <div class="ui-tx-page">
                <header class="ui-dash-header">
                    <div class="ui-dash-header-icon ui-tx-icon-closing" aria-hidden="true"><i class="ti ti-calendar-check"></i></div>
                    <div class="ui-dash-header-copy">
                        <p class="ui-dash-eyebrow mb-0">Laporan</p>
                        <h1 class="ui-dash-title">Closing Angsuran Bulanan</h1>
                        <p class="ui-dash-meta mb-0">Kunci periode agar pembayaran &amp; koreksi bulan tersebut tidak diubah</p>
                    </div>
                    <div class="ui-dash-header-actions">
                        <a href="angsuran.php" class="btn ui-tx-btn-closing-ghost">
                            <i class="ti ti-calendar-due me-1" aria-hidden="true"></i>
                            <span class="d-none d-sm-inline">Angsuran</span>
                        </a>
                    </div>
                </header>

                <?php ui_flash(); ?>

                <?php if (isAdmin()): ?>
                <section class="card mb-3" id="reviewCutoffKas">
                    <div class="card-header ui-dash-sec d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span class="ui-dash-sec-title"><i class="ti ti-report-analytics" aria-hidden="true"></i>Review Cut Off Harian & Mingguan</span>
                        <a class="btn btn-sm btn-outline-success" href="closing_keuangan.php?bulan=<?php echo rawurlencode($bulanReview); ?>"><i class="ti ti-file-description me-1"></i>Laporan Closing format Word</a>
                    </div>
                    <div class="card-body">
                        <form method="get" class="row g-2 align-items-end mb-3">
                            <div class="col-sm-4 col-md-3"><label class="form-label" for="cutoffReviewMonth">Bulan yang ditinjau</label><input class="form-control" type="month" id="cutoffReviewMonth" name="review_bulan" value="<?php echo htmlspecialchars($bulanReview, ENT_QUOTES, 'UTF-8'); ?>" required></div>
                            <div class="col-auto"><button class="btn btn-outline-success" type="submit">Tampilkan</button></div>
                            <div class="col-auto"><a class="btn btn-outline-danger" target="_blank" rel="noopener" href="../admin/cetak_closing_keuangan.php?bulan=<?php echo rawurlencode($bulanReview); ?>"><i class="ti ti-file-type-pdf me-1"></i>PDF Laporan Closing</a></div>
                        </form>
                        <div class="row g-3">
                            <div class="col-12"><h3 class="h6">Cut Off Harian · <?php echo htmlspecialchars($fmtBulan($bulanReview), ENT_QUOTES, 'UTF-8'); ?></h3><div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Hari / tanggal</th><th>Teller</th><th>Status</th><th class="text-end">Masuk</th><th class="text-end">Keluar</th><th class="text-end">Saldo akhir</th><th>Rincian</th></tr></thead><tbody>
                                <?php foreach ($cutoffReviewHarian as $cutoffRow): $cutStatus=(string)$cutoffRow['status']; $cutStatusClass=match($cutStatus){'diterima'=>'success','ditolak'=>'danger','terkirim'=>'warning',default=>'secondary'}; $cutDetail=json_encode($cutoffRow,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); ?>
                                <tr><td><?php echo htmlspecialchars(cutoffHarianNamaTanggal((string)$cutoffRow['tanggal']),ENT_QUOTES,'UTF-8'); ?></td><td><?php echo htmlspecialchars((string)($cutoffRow['nama_teller']??'Teller'),ENT_QUOTES,'UTF-8'); ?></td><td><span class="badge rounded-pill text-bg-<?php echo $cutStatusClass; ?>"><?php echo htmlspecialchars($cutStatus==='diterima'?'Disetujui':($cutStatus==='ditolak'?'Ditolak':($cutStatus==='terkirim'?'Menunggu Admin':'Belum dikirim')),ENT_QUOTES,'UTF-8'); ?></span></td><td class="text-end"><?php echo formatRupiah((float)$cutoffRow['total_masuk']); ?></td><td class="text-end"><?php echo formatRupiah((float)$cutoffRow['total_keluar']); ?></td><td class="text-end fw-semibold"><?php echo formatRupiah((float)$cutoffRow['saldo_fisik']); ?></td><td><button class="btn btn-sm btn-outline-success js-closing-cutoff-detail" type="button" data-kind="harian" data-detail="<?php echo htmlspecialchars((string)$cutDetail,ENT_QUOTES,'UTF-8'); ?>"><i class="ti ti-eye me-1"></i>Lihat</button></td></tr>
                                <?php endforeach; ?>
                                <?php if (!$cutoffReviewHarian): ?><tr><td colspan="7" class="text-center text-muted py-3">Belum ada Cut Off Harian pada bulan ini.</td></tr><?php endif; ?>
                            </tbody></table></div></div>
                            <div class="col-12"><h3 class="h6">Rekap Cut Off Mingguan</h3><div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Periode</th><th>Teller</th><th>Status</th><th class="text-end">Jumlah hari</th><th class="text-end">Masuk</th><th class="text-end">Keluar</th><th class="text-end">Saldo akhir</th><th>Rincian</th></tr></thead><tbody>
                                <?php foreach ($cutoffReviewMingguan as $cutoffRow): $cutStatus=(string)$cutoffRow['status']; $cutStatusClass=match($cutStatus){'diterima'=>'success','ditolak'=>'danger','terkirim'=>'warning',default=>'secondary'}; $cutDetail=json_encode($cutoffRow,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); ?>
                                <tr><td><?php echo htmlspecialchars((string)$cutoffRow['periode_mulai'].' s.d. '.(string)$cutoffRow['periode_selesai'],ENT_QUOTES,'UTF-8'); ?></td><td><?php echo htmlspecialchars((string)($cutoffRow['nama_teller']??'Teller'),ENT_QUOTES,'UTF-8'); ?></td><td><span class="badge rounded-pill text-bg-<?php echo $cutStatusClass; ?>"><?php echo htmlspecialchars($cutStatus==='diterima'?'Disetujui':($cutStatus==='ditolak'?'Ditolak':($cutStatus==='terkirim'?'Menunggu Admin':'Belum dikirim')),ENT_QUOTES,'UTF-8'); ?></span></td><td class="text-end"><?php echo (int)$cutoffRow['jumlah_harian']; ?></td><td class="text-end"><?php echo formatRupiah((float)$cutoffRow['total_masuk']); ?></td><td class="text-end"><?php echo formatRupiah((float)$cutoffRow['total_keluar']); ?></td><td class="text-end fw-semibold"><?php echo formatRupiah((float)$cutoffRow['saldo_akhir']); ?></td><td><button class="btn btn-sm btn-outline-success js-closing-cutoff-detail" type="button" data-kind="mingguan" data-detail="<?php echo htmlspecialchars((string)$cutDetail,ENT_QUOTES,'UTF-8'); ?>"><i class="ti ti-eye me-1"></i>Lihat</button></td></tr>
                                <?php endforeach; ?>
                                <?php if (!$cutoffReviewMingguan): ?><tr><td colspan="8" class="text-center text-muted py-3">Belum ada Cut Off Mingguan pada bulan ini.</td></tr><?php endif; ?>
                            </tbody></table></div></div>
                        </div>
                    </div>
                </section>
                <div class="modal fade" id="closingCutoffDetailModal" tabindex="-1" aria-labelledby="closingCutoffDetailTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content"><div class="modal-header"><h2 class="modal-title h5" id="closingCutoffDetailTitle">Rincian Cut Off</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div><div class="modal-body"><div id="closingCutoffDetailMeta" class="mb-3"></div><div class="table-responsive"><table class="table table-sm align-middle"><thead id="closingCutoffDetailHead"></thead><tbody id="closingCutoffDetailBody"></tbody></table></div><div id="closingCutoffDetailItems" class="mt-3"></div></div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button></div></div></div></div>
                <?php endif; ?>

                <div class="alert alert-info ui-cl-info" role="status" data-ui-toast-skip>
                    <i class="ti ti-info-circle me-1" aria-hidden="true"></i>
                    Setelah periode dikunci, pembayaran dan pembatalan untuk tanggal dalam bulan tersebut tidak dapat diubah.
                    Admin dapat membuka kunci bila perlu koreksi atau backdate.
                    <?php if ($bulanBerjalanTerkunci): ?>
                    <strong class="ms-1">Bulan berjalan sudah terkunci.</strong>
                    <?php endif; ?>
                </div>

                <div class="ui-cl-kpi">
                <?php ui_stat_grid([
                    ['label' => 'Periode terkunci', 'value' => $totalTerkunci, 'tone' => 'success', 'icon' => 'ti ti-lock', 'hint' => 'Riwayat closing'],
                    ['label' => 'Pembayaran dikunci', 'value' => $totalPembayaran, 'tone' => 'primary', 'icon' => 'ti ti-receipt', 'hint' => 'Cicilan lunas'],
                    ['label' => 'Total nominal', 'value' => formatRupiah($totalNominal), 'tone' => 'warning', 'icon' => 'ti ti-cash', 'hint' => 'Pokok + denda'],
                    ['label' => 'Terakhir dikunci', 'value' => $terakhir ? $fmtBulan($terakhir['bulan']) : '—', 'tone' => 'info', 'icon' => 'ti ti-calendar-event', 'hint' => $terakhir ? formatTanggalUi($terakhir['ditutup_at'], true) : 'Belum ada'],
                ]); ?>
                </div>

                <?php if (can('closing.lock')): ?>
                <div class="card mb-3 ui-cl-lock">
                    <div class="card-header ui-dash-sec">
                        <span class="ui-dash-sec-title"><i class="ti ti-lock" aria-hidden="true"></i>Kunci periode baru</span>
                        <span class="ui-dash-sec-note">Admin saja</span>
                    </div>
                    <div class="card-body">
                        <form method="post" class="ui-cl-form" id="closingLockForm">
                            <?php echo layananToken(); ?>
                            <input type="hidden" name="tutup_closing" value="1">
                            <input type="hidden" name="ttd_bendahara" id="ttd_bendahara">
                            <input type="hidden" name="ttd_pengurus" id="ttd_pengurus">
                            <div class="ui-cl-form-grid">
                                <div class="ui-cl-field">
                                    <label class="form-label" for="closing_bulan">Bulan yang ditutup</label>
                                    <input type="month" id="closing_bulan" name="bulan" class="form-control" value="<?php echo htmlspecialchars($bulanDefault); ?>" max="<?php echo date('Y-m'); ?>" required>
                                </div>
                                <div class="ui-cl-field ui-cl-field-wide">
                                    <label class="form-label" for="closing_catatan">Catatan</label>
                                    <input id="closing_catatan" name="catatan" class="form-control" maxlength="500" placeholder="Contoh: Closing <?php echo htmlspecialchars($fmtBulan($bulanDefault)); ?>">
                                </div>
                                <div class="ui-cl-field ui-cl-field-action">
                                    <label class="form-label d-none d-md-block">&nbsp;</label>
                                    <button type="submit" class="btn btn-primary w-100" onclick="return confirm('Kunci periode ini? Perubahan angsuran di bulan tersebut akan diblokir.')">
                                        <i class="ti ti-lock me-1" aria-hidden="true"></i>Kunci periode
                                    </button>
                                    <a class="btn btn-outline-danger w-100 mt-2" id="closingPdfPreviewLink" target="_blank" rel="noopener" href="../admin/cetak_closing_angsuran.php?bulan=<?php echo htmlspecialchars($bulanDefault); ?>">
                                        <i class="ti ti-file-type-pdf me-1" aria-hidden="true"></i>Pratinjau PDF
                                    </a>
                                </div>
                            </div>
                            <div class="row g-3 mt-1">
                                <?php foreach ([['bendahara', 'Bendahara'], ['pengurus', 'Pengurus Koperasi']] as [$key, $label]): ?>
                                <div class="col-md-6">
                                    <label class="form-label" for="canvas_ttd_<?php echo $key; ?>">Tanda tangan <?php echo htmlspecialchars($label); ?> <span class="text-muted">(opsional)</span></label>
                                    <canvas id="canvas_ttd_<?php echo $key; ?>" width="700" height="180" style="width:100%;height:110px;border:1px solid #ced4da;border-radius:.5rem;background:#fff;touch-action:none"></canvas>
                                    <button type="button" class="btn btn-sm btn-outline-secondary mt-1" data-clear-signature="<?php echo $key; ?>">Hapus tanda tangan</button>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </form>
                        <div class="ui-cl-preview" id="closingPreview" data-locked='<?php echo htmlspecialchars(json_encode(array_keys($lockedSet), JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>' data-map='<?php echo htmlspecialchars(json_encode($previewMap, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>'>
                            <div class="ui-cl-preview-item">
                                <span>Pembayaran di bulan ini</span>
                                <strong data-preview="jumlah"><?php echo number_format((int)$previewDefault['jumlah'], 0, ',', '.'); ?></strong>
                            </div>
                            <div class="ui-cl-preview-item">
                                <span>Total pembayaran</span>
                                <strong data-preview="total"><?php echo formatRupiah((float)$previewDefault['total']); ?></strong>
                            </div>
                            <div class="ui-cl-preview-item is-status">
                                <span>Status</span>
                                <strong data-preview="status"><?php echo !empty($lockedSet[$bulanDefault]) ? 'Sudah terkunci' : 'Siap dikunci'; ?></strong>
                            </div>
                        </div>
                    </div>
                </div>
                <?php else: ?>
                <div class="alert alert-secondary ui-cl-info mb-3" role="status" data-ui-toast-skip>
                    <i class="ti ti-eye me-1" aria-hidden="true"></i>
                    Anda dapat melihat riwayat closing. Penguncian periode hanya dilakukan Admin.
                </div>
                <?php endif; ?>

                <div class="card ui-cl-daftar">
                    <div class="card-header ui-dash-sec">
                        <span class="ui-dash-sec-title"><i class="ti ti-history" aria-hidden="true"></i>Riwayat closing</span>
                        <span class="ui-dash-sec-note"><?php echo (int)count($closing); ?> periode</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive ui-table-scroll">
                            <table class="table table-hover table-sm align-middle mb-0 js-datatable" data-dt-page-length="10" data-dt-order="0,desc" data-empty-message="Belum ada periode yang ditutup.">
                                <thead>
                                    <tr>
                                        <th>Bulan</th>
                                        <th>Status</th>
                                        <th class="text-end">Jumlah pembayaran</th>
                                        <th class="text-end">Total angsuran</th>
                                        <th>Ditutup oleh</th>
                                        <th>Waktu</th>
                                        <th>Catatan</th>
                                        <th class="text-end">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($closing as $row): ?>
                                    <tr>
                                        <td data-order="<?php echo htmlspecialchars($row['bulan']); ?>">
                                            <strong class="ui-cl-bulan"><?php echo htmlspecialchars($fmtBulan($row['bulan'])); ?></strong>
                                            <small class="ui-cl-bulan-code"><?php echo htmlspecialchars($row['bulan']); ?></small>
                                        </td>
                                        <td>
                                            <?php if ($row['status'] === 'terkunci'): ?>
                                            <span class="badge bg-success"><i class="ti ti-lock me-1" aria-hidden="true"></i>Terkunci</span>
                                            <?php elseif ($row['status'] === 'dibuka'): ?>
                                            <span class="badge bg-warning text-dark"><i class="ti ti-lock-open me-1" aria-hidden="true"></i>Dibuka</span>
                                            <?php if (!empty($row['dibuka_at'])): ?>
                                            <br><small class="text-muted"><?php echo formatTanggalUi($row['dibuka_at'], true); ?></small>
                                            <?php endif; ?>
                                            <?php else: ?>
                                            <span class="badge bg-secondary"><?php echo htmlspecialchars(ucfirst((string)$row['status'])); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end fw-semibold"><?php echo number_format((int)$row['jumlah_pembayaran'], 0, ',', '.'); ?></td>
                                        <td class="text-end fw-semibold ui-cl-money"><?php echo formatRupiah((float)$row['total_pembayaran']); ?></td>
                                        <td><?php echo htmlspecialchars($row['nama_lengkap'] ?: '—'); ?></td>
                                        <td data-order="<?php echo htmlspecialchars((string)$row['ditutup_at']); ?>"><?php echo formatTanggalUi($row['ditutup_at'], true); ?></td>
                                        <td class="text-muted"><?php echo nl2br(htmlspecialchars($row['catatan'] ?: '—')); ?></td>
                                        <td class="text-end">
                                            <a class="btn btn-sm btn-outline-danger mb-1" target="_blank" rel="noopener" href="../admin/cetak_closing_keuangan.php?bulan=<?php echo rawurlencode((string)$row['bulan']); ?>"><i class="ti ti-file-type-pdf me-1" aria-hidden="true"></i>PDF Closing Bulanan</a>
                                            <a class="btn btn-sm btn-outline-secondary mb-1" target="_blank" rel="noopener" href="../admin/cetak_closing_angsuran.php?bulan=<?php echo rawurlencode((string)$row['bulan']); ?>"><i class="ti ti-file-type-pdf me-1" aria-hidden="true"></i>PDF Angsuran</a>
                                            <?php if (can('closing.unlock')): ?>
                                            <?php if ($row['status'] === 'terkunci'): ?>
                                            <button type="button" class="btn btn-sm btn-outline-warning"
                                                    data-bs-toggle="modal" data-bs-target="#bukaClosingModal"
                                                    data-bulan="<?php echo htmlspecialchars($row['bulan'], ENT_QUOTES, 'UTF-8'); ?>"
                                                    data-bulan-label="<?php echo htmlspecialchars($fmtBulan($row['bulan']), ENT_QUOTES, 'UTF-8'); ?>">
                                                <i class="ti ti-lock-open me-1" aria-hidden="true"></i>Buka kunci
                                            </button>
                                            <?php else: ?>
                                            <span class="text-muted">—</span>
                                            <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <?php if (can('closing.unlock')): ?>
                <div class="modal fade ui-tx-modal ui-modal-compact" id="bukaClosingModal" tabindex="-1" aria-labelledby="bukaClosingModalLabel" aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered">
                        <div class="modal-content">
                            <form method="post">
                                <?php echo layananToken(); ?>
                                <input type="hidden" name="buka_closing" value="1">
                                <input type="hidden" name="bulan" id="buka_closing_bulan" value="">
                                <div class="modal-header">
                                    <h5 class="modal-title" id="bukaClosingModalLabel"><i class="ti ti-lock-open me-1" aria-hidden="true"></i>Buka kunci periode</h5>
                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Tutup"></button>
                                </div>
                                <div class="modal-body">
                                    <p class="mb-2">Buka kunci periode <strong id="buka_closing_label">—</strong>?</p>
                                    <div class="alert alert-warning mb-3" role="status">
                                        <small><i class="ti ti-alert-triangle me-1" aria-hidden="true"></i>
                                        Setelah dibuka, angsuran dengan tanggal di bulan tersebut bisa diproses ulang / dikoreksi. Kunci lagi setelah selesai.</small>
                                    </div>
                                    <div class="mb-0">
                                        <label for="buka_closing_catatan" class="form-label">Alasan membuka kunci</label>
                                        <textarea name="catatan" id="buka_closing_catatan" class="form-control" rows="2" maxlength="500"
                                                  placeholder="Contoh: koreksi angsuran kelewat / backdate laporan" required></textarea>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                                    <button type="submit" class="btn btn-warning">
                                        <i class="ti ti-lock-open me-1" aria-hidden="true"></i>Ya, buka kunci
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        <?php include __DIR__ . '/layout/shell_end.php'; ?>
<script>
(function () {
  var bulanEl = document.getElementById('closing_bulan');
  var box = document.getElementById('closingPreview');
  if (bulanEl && box) {
    var map = {};
    var locked = {};
    try { map = JSON.parse(box.getAttribute('data-map') || '{}') || {}; } catch (e) { map = {}; }
    try {
      (JSON.parse(box.getAttribute('data-locked') || '[]') || []).forEach(function (b) { locked[b] = true; });
    } catch (e) { locked = {}; }
    function rp(n) {
      n = Math.round(Number(n) || 0);
      return 'Rp ' + n.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }
    function sync() {
      var b = bulanEl.value;
      var row = map[b] || { jumlah: 0, total: 0 };
      var j = box.querySelector('[data-preview="jumlah"]');
      var t = box.querySelector('[data-preview="total"]');
      var s = box.querySelector('[data-preview="status"]');
      if (j) j.textContent = Number(row.jumlah || 0).toLocaleString('id-ID');
      if (t) t.textContent = rp(row.total || 0);
      if (s) {
        s.textContent = locked[b] ? 'Sudah terkunci' : 'Siap dikunci';
        s.classList.toggle('is-locked', !!locked[b]);
      }
      var pdfLink = document.getElementById('closingPdfPreviewLink');
      if (pdfLink) pdfLink.href = '../admin/cetak_closing_angsuran.php?bulan=' + encodeURIComponent(b);
    }
    bulanEl.addEventListener('change', sync);
    sync();
  }

  var closingForm = document.getElementById('closingLockForm');
  if (closingForm) {
    ['bendahara', 'pengurus'].forEach(function (key) {
      var canvas = document.getElementById('canvas_ttd_' + key);
      var field = document.getElementById('ttd_' + key);
      if (!canvas || !field) return;
      var ctx = canvas.getContext('2d');
      ctx.strokeStyle = '#173f35'; ctx.lineWidth = 3; ctx.lineCap = 'round'; ctx.lineJoin = 'round';
      var drawing = false, signed = false;
      function point(e) { var r = canvas.getBoundingClientRect(); return {x:(e.clientX-r.left)*canvas.width/r.width,y:(e.clientY-r.top)*canvas.height/r.height}; }
      canvas.addEventListener('pointerdown', function(e) { drawing=true; signed=true; canvas.setPointerCapture(e.pointerId); var p=point(e); ctx.beginPath(); ctx.moveTo(p.x,p.y); });
      canvas.addEventListener('pointermove', function(e) { if (!drawing) return; var p=point(e); ctx.lineTo(p.x,p.y); ctx.stroke(); });
      function stop() { drawing=false; }
      canvas.addEventListener('pointerup', stop); canvas.addEventListener('pointercancel', stop);
      var clear = document.querySelector('[data-clear-signature="' + key + '"]');
      if (clear) clear.addEventListener('click', function() { ctx.clearRect(0,0,canvas.width,canvas.height); signed=false; field.value=''; });
      closingForm.addEventListener('submit', function() { field.value=signed ? canvas.toDataURL('image/png') : ''; });
    });
  }

  var bukaModal = document.getElementById('bukaClosingModal');
  if (bukaModal) {
    // Lepas dari page-wrapper (overflow/clip) agar modal fixed ke viewport, bukan ikut scroll konten.
    if (bukaModal.parentElement !== document.body) {
      document.body.appendChild(bukaModal);
    }
    bukaModal.addEventListener('show.bs.modal', function (event) {
      var btn = event.relatedTarget;
      if (!btn) return;
      var bulan = btn.getAttribute('data-bulan') || '';
      var label = btn.getAttribute('data-bulan-label') || bulan;
      var input = document.getElementById('buka_closing_bulan');
      var labelEl = document.getElementById('buka_closing_label');
      var catatan = document.getElementById('buka_closing_catatan');
      if (input) input.value = bulan;
      if (labelEl) labelEl.textContent = label;
      if (catatan) catatan.value = '';
    });
  }
})();
</script>
<?php if (isAdmin()): ?>
<script>
(function(){
  var modal=document.getElementById('closingCutoffDetailModal');if(!modal)return;
  document.body.appendChild(modal);
  var money=function(value){return 'Rp '+Math.round(Number(value)||0).toLocaleString('id-ID');};
  var dateLabel=function(value){if(!/^\d{4}-\d{2}-\d{2}$/.test(String(value||'')))return value||'—';return new Intl.DateTimeFormat('id-ID',{weekday:'long',day:'numeric',month:'long',year:'numeric'}).format(new Date(value+'T00:00:00'));};
  var statusLabel=function(value){return value==='diterima'?'Disetujui':(value==='ditolak'?'Ditolak':(value==='terkirim'?'Menunggu Admin':'Belum dikirim'));};
  var parse=function(value){try{return JSON.parse(value||'{}')||{};}catch(e){return {};}};
  var addRow=function(parent,values){var tr=document.createElement('tr');values.forEach(function(value){var td=document.createElement('td');td.textContent=String(value??'—');tr.appendChild(td);});parent.appendChild(tr);};
  document.querySelectorAll('.js-closing-cutoff-detail').forEach(function(button){button.addEventListener('click',function(){
    var row=parse(button.dataset.detail);var weekly=button.dataset.kind==='mingguan';var summary=parse(row.ringkasan_json);var dates=weekly?(summary.cutoff_harian||[]):[row];
    document.getElementById('closingCutoffDetailTitle').textContent=weekly?'Rincian Cut Off Mingguan':'Rincian Cut Off Harian';
    var meta=document.getElementById('closingCutoffDetailMeta');meta.replaceChildren();var paragraph=document.createElement('p');paragraph.className='mb-1 fw-semibold';paragraph.textContent=weekly?(dateLabel(row.periode_mulai)+' s.d. '+dateLabel(row.periode_selesai)):(dateLabel(row.tanggal)+' · '+(row.nama_teller||'Teller'));meta.appendChild(paragraph);
    var head=document.getElementById('closingCutoffDetailHead');var body=document.getElementById('closingCutoffDetailBody');head.replaceChildren();body.replaceChildren();var hr=document.createElement('tr');['Hari / tanggal','Status','Saldo awal','Masuk','Transfer','Keluar','Kas fisik'].forEach(function(label){var th=document.createElement('th');th.textContent=label;hr.appendChild(th);});head.appendChild(hr);
    dates.forEach(function(day){addRow(body,[dateLabel(day.tanggal),statusLabel(day.status),money(day.saldo_awal),money(day.total_masuk),money(day.transfer_non_tunai),money(day.total_keluar),money(day.saldo_fisik)]);});
    if(!dates.length){addRow(body,['Belum ada rincian Cut Off Harian','','','','','','']);}
    var items=document.getElementById('closingCutoffDetailItems');items.replaceChildren();var heading=document.createElement('h3');heading.className='h6';heading.textContent=weekly?'Ringkasan transaksi per hari':'Ringkasan transaksi';items.appendChild(heading);
    var itemTable=document.createElement('table');itemTable.className='table table-sm table-bordered align-middle';var itemHead=document.createElement('thead');var itemHeadRow=document.createElement('tr');(weekly?['Hari / tanggal','Transaksi','Jumlah','Nominal']:['Transaksi','Jumlah','Nominal']).forEach(function(label){var th=document.createElement('th');th.textContent=label;itemHeadRow.appendChild(th);});itemHead.appendChild(itemHeadRow);itemTable.appendChild(itemHead);var itemBody=document.createElement('tbody');
    dates.forEach(function(day){var daySummary=parse(day.ringkasan_json);var dayItems=daySummary.items||{};Object.values(dayItems).forEach(function(item){if(weekly)addRow(itemBody,[dateLabel(day.tanggal),item.label||'Transaksi',Number(item.count)||0,money(item.amount)]);else addRow(itemBody,[item.label||'Transaksi',Number(item.count)||0,money(item.amount)]);});});
    itemTable.appendChild(itemBody);items.appendChild(itemTable);
    if(!weekly){var cash=parse(row.rincian_uang_json);var cashEntries=Object.entries(cash);if(cashEntries.length){var cashTitle=document.createElement('h3');cashTitle.className='h6 mt-3';cashTitle.textContent='Rincian uang fisik';items.appendChild(cashTitle);var cashTable=document.createElement('table');cashTable.className='table table-sm table-bordered';var cashBody=document.createElement('tbody');cashEntries.forEach(function(entry){var denomination=entry[0]==='uang_kecil'?'Uang kecil / koin':'Rp '+Number(entry[0]).toLocaleString('id-ID');addRow(cashBody,[denomination,entry[0]==='uang_kecil'?money(entry[1]):(Number(entry[1])||0)+' lembar']);});cashTable.appendChild(cashBody);items.appendChild(cashTable);}}
    bootstrap.Modal.getOrCreateInstance(modal).show(button);
  });});
})();
</script>
<?php endif; ?>
</body>
</html>
