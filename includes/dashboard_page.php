<?php
/**
 * Dashboard staf (Admin & Teller) — satu layout, KPI & aksi sesuai role.
 * Teller: antrian kerja dulu. Admin: ringkasan operasional.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/ui/helpers.php';

if (!isLoggedIn()) {
    header('Location: ../login.php');
    exit;
}

$dashRole = isAdmin() ? 'admin' : (isTeller() ? 'teller' : '');
if ($dashRole === '') {
    http_response_code(403);
    exit('Akses ditolak.');
}

try {
    $d = dashboardLoadStaffData($db, $dashRole);
} catch (Throwable $e) {
    error_log('Dashboard error: ' . $e->getMessage());
    $d = dashboardLoadStaffDataDefaults($dashRole);
}

$nama = htmlspecialchars((string)($_SESSION['nama_lengkap'] ?? 'Pengguna'), ENT_QUOTES, 'UTF-8');
$isAdmin = $dashRole === 'admin';
$pageTitle = $isAdmin ? 'Dashboard Admin' : 'Dashboard Teller';

$setoranScopeHint = $isAdmin ? 'semua teller' : 'input saya';
$setoranHariIniHint = ((int)($d['setoran_hari_ini']['total_nasabah'] ?? 0)) . ' nasabah · '
    . ((int)$d['setoran_hari_ini']['total_transaksi']) . ' trx (' . $setoranScopeHint . ')';

$laba = $d['pertumbuhan_laba'] ?? [];
$labaPersen = (float)($laba['persen'] ?? 0);
$labaPersenTxt = number_format($labaPersen, 1, ',', '.') . '%';
$labaHint = trim(
    (string)($laba['bulan_label'] ?? '')
    . (!empty($laba['terkunci']) ? ' · terkunci' : ' · belum dikunci')
    . ' · Laba ' . formatRupiah((float)($laba['total_bunga'] ?? 0))
);
$finance = $d['dashboard_finance'] ?? [];
$simpananDetail = array_map(static function (array $row): array {
    return ['label' => (string)$row['nama_jenis'], 'value' => formatRupiah((float)$row['total_saldo']), 'note' => number_format((int)$row['jumlah_anggota']) . ' anggota'];
}, $d['simpanan_per_jenis'] ?? []);
$pencairanDetail = [
    ['label' => 'Pencairan pokok hari ini', 'value' => formatRupiah((float)($finance['pencairan_hari_ini'] ?? 0))],
    ['label' => 'Porsi dari total pencairan', 'value' => number_format((float)($finance['pencairan_hari_ini_persen'] ?? 0), 1, ',', '.') . '%'],
    ['label' => 'Total pokok dicairkan', 'value' => formatRupiah((float)($d['pinjaman_stats']['total_nominal'] ?? 0))],
];
$bungaDetail = [
    ['label' => 'Bunga AGT', 'value' => formatRupiah((float)($finance['bunga_agt'] ?? 0)), 'note' => number_format((float)($finance['total_bunga'] ?? 0) > 0 ? (float)$finance['bunga_agt'] / (float)$finance['total_bunga'] * 100 : 0, 1, ',', '.') . '%'],
    ['label' => 'Bunga AGTJ', 'value' => formatRupiah((float)($finance['bunga_agtj'] ?? 0)), 'note' => number_format((float)($finance['total_bunga'] ?? 0) > 0 ? (float)$finance['bunga_agtj'] / (float)$finance['total_bunga'] * 100 : 0, 1, ',', '.') . '%'],
];
$sisaBungaAGT = (float)($finance['sisa_bunga_agt'] ?? 0);
$sisaBungaAGTJ = (float)($finance['sisa_bunga_agtj'] ?? 0);
$sisaBungaTotal = $sisaBungaAGT + $sisaBungaAGTJ;
$piutangDetail = [
    ['label' => 'Sisa pokok pinjaman', 'value' => formatRupiah((float)($finance['piutang_pokok'] ?? 0))],
    ['label' => 'Sisa bunga AGT', 'value' => formatRupiah($sisaBungaAGT), 'note' => number_format($sisaBungaTotal > 0 ? $sisaBungaAGT / $sisaBungaTotal * 100 : 0, 1, ',', '.') . '%'],
    ['label' => 'Sisa bunga AGTJ', 'value' => formatRupiah($sisaBungaAGTJ), 'note' => number_format($sisaBungaTotal > 0 ? $sisaBungaAGTJ / $sisaBungaTotal * 100 : 0, 1, ',', '.') . '%'],
    ['label' => 'Total sisa bunga', 'value' => formatRupiah($sisaBungaTotal)],
];
if (!empty($finance['rincian_sisa_bunga_agtj'])) {
    $jadwalAGTJ = 0.0;
    $lunasAGTJ = 0.0;
    $terbayarAGTJ = 0.0;
    foreach ($finance['rincian_sisa_bunga_agtj'] as $loanInterest) {
        $jadwalAGTJ += (float)$loanInterest['bunga_jadwal'];
        $lunasAGTJ += (float)$loanInterest['bunga_lunas'];
        $terbayarAGTJ += (float)$loanInterest['bunga_terbayar'];
    }
    $piutangDetail[] = ['label' => 'Bunga AGTJ seluruh jadwal aktif', 'value' => formatRupiah($jadwalAGTJ)];
    $piutangDetail[] = ['label' => 'Bunga AGTJ angsuran lunas', 'value' => '- ' . formatRupiah($lunasAGTJ)];
    $piutangDetail[] = ['label' => 'Bunga AGTJ terbayar sebagian', 'value' => '- ' . formatRupiah($terbayarAGTJ)];
    foreach ($finance['rincian_sisa_bunga_agtj'] as $loanInterest) {
        $piutangDetail[] = [
            'label' => 'AGTJ · ' . (string)$loanInterest['nama_lengkap'] . ' (' . (string)$loanInterest['kode_pinjaman'] . ')',
            'value' => formatRupiah((float)$loanInterest['bunga_sisa']),
            'note' => 'Jadwal ' . formatRupiah((float)$loanInterest['bunga_jadwal']) . ' · lunas ' . formatRupiah((float)$loanInterest['bunga_lunas']) . ' · sebagian ' . formatRupiah((float)$loanInterest['bunga_terbayar']),
        ];
    }
}
$kasCutoff = $d['stat_kas']['rincian_cutoff'] ?? null;
$kasDetail = $kasCutoff ? [
    ['label' => 'Saldo awal per ' . $kasCutoff['tanggal_awal'], 'value' => formatRupiah((float)$kasCutoff['saldo_awal'])],
    ['label' => 'Total masuk dari Cut Off disetujui', 'value' => formatRupiah((float)$kasCutoff['masuk']), 'note' => (int)$kasCutoff['jumlah_hari'] . ' hari Cut Off'],
    ['label' => 'Transfer non tunai', 'value' => '- ' . formatRupiah((float)$kasCutoff['transfer']), 'note' => 'Masuk rekening, bukan kas laci'],
    ['label' => 'Total keluar', 'value' => '- ' . formatRupiah((float)$kasCutoff['keluar'])],
    ['label' => 'Saldo kas fisik', 'value' => formatRupiah((float)$d['stat_kas']['saldo'])],
] : [];
if ($kasCutoff && abs((float)($kasCutoff['selisih_rekonsiliasi'] ?? 0)) > 0.01) {
    $kasDetail[] = ['label' => 'Selisih dengan akumulasi Cut Off', 'value' => formatRupiah((float)$kasCutoff['selisih_rekonsiliasi']), 'note' => 'Periksa riwayat Cut Off Harian'];
}

$primaryKpis = $isAdmin
    ? [
        ['label' => 'Anggota', 'value' => number_format((int)$d['stat_anggota']['total']), 'countup' => (int)$d['stat_anggota']['total'], 'hint' => (int)$d['stat_anggota']['aktif'] . ' aktif', 'icon' => 'ti ti-users', 'tone' => 'primary'],
        ['label' => 'Total Simpanan', 'value' => formatRupiah($d['total_simpanan']), 'countup' => (float)$d['total_simpanan'], 'countup_prefix' => 'Rp ', 'hint' => 'Saldo per kategori', 'icon' => 'ti ti-pig-money', 'tone' => 'success', 'detail' => ['title' => 'Rincian Total Simpanan', 'items' => $simpananDetail]],
        ['label' => 'Setoran hari ini', 'value' => formatRupiah($d['setoran_hari_ini']['total_setoran']), 'countup' => (float)$d['setoran_hari_ini']['total_setoran'], 'countup_prefix' => 'Rp ', 'hint' => $setoranHariIniHint, 'icon' => 'ti ti-cash-banknote', 'tone' => 'success'],
        ['label' => 'Total Pencairan', 'value' => formatRupiah($d['pinjaman_stats']['total_nominal']), 'countup' => (float)$d['pinjaman_stats']['total_nominal'], 'countup_prefix' => 'Rp ', 'hint' => 'Pokok pinjaman dicairkan', 'icon' => 'ti ti-cash', 'tone' => 'danger', 'detail' => ['title' => 'Rincian Pencairan', 'items' => $pencairanDetail]],
        ['label' => 'Sisa tagihan', 'value' => formatRupiah($d['pinjaman_stats']['total_sisa']), 'countup' => (float)$d['pinjaman_stats']['total_sisa'], 'countup_prefix' => 'Rp ', 'hint' => 'Pokok + bunga', 'icon' => 'ti ti-hourglass', 'tone' => 'warning'],
        ['label' => 'Saldo Kas', 'value' => formatRupiah($d['stat_kas']['saldo']), 'countup' => (float)$d['stat_kas']['saldo'], 'countup_prefix' => 'Rp ', 'hint' => $isAdmin ? 'Snapshot Cut Off disetujui' : 'Tersedia', 'icon' => 'ti ti-wallet', 'tone' => 'info', 'detail' => $kasDetail ? ['title' => 'Rincian Saldo Kas Cut Off', 'items' => $kasDetail] : null],
        ['label' => 'Piutang', 'value' => formatRupiah((float)($finance['piutang_pokok'] ?? 0)), 'countup' => (float)($finance['piutang_pokok'] ?? 0), 'countup_prefix' => 'Rp ', 'hint' => 'Sisa pokok pinjaman', 'detail' => ['title' => 'Rincian Piutang & Sisa Bunga', 'items' => $piutangDetail]],
        ['label' => 'Saldo Awal', 'value' => formatRupiah((float)($finance['saldo_awal'] ?? 7000000)), 'countup' => (float)($finance['saldo_awal'] ?? 7000000), 'countup_prefix' => 'Rp ', 'hint' => 'Patokan modal kas', 'icon' => 'ti ti-coin', 'tone' => 'primary'],
        ['label' => 'Total Bunga', 'value' => formatRupiah((float)($finance['total_bunga'] ?? 0)), 'countup' => (float)($finance['total_bunga'] ?? 0), 'countup_prefix' => 'Rp ', 'hint' => 'Bunga angsuran lunas', 'icon' => 'ti ti-percentage', 'tone' => 'success', 'detail' => ['title' => 'Rincian Total Bunga', 'items' => $bungaDetail]],
        ['label' => 'Bank', 'value' => formatRupiah((float)($finance['bank_transfer'] ?? 0)), 'countup' => (float)($finance['bank_transfer'] ?? 0), 'countup_prefix' => 'Rp ', 'hint' => 'Angsuran melalui transfer', 'icon' => 'ti ti-building-bank', 'tone' => 'info'],
        ['label' => 'Total Aset', 'value' => formatRupiah((float)($finance['total_aset'] ?? 0)), 'countup' => (float)($finance['total_aset'] ?? 0), 'countup_prefix' => 'Rp ', 'hint' => 'Closing bulanan terkunci', 'icon' => 'ti ti-chart-pie', 'tone' => 'primary'],
        ['label' => 'Total SHU', 'value' => formatRupiah((float)($finance['shu'] ?? 0)), 'countup' => (float)($finance['shu'] ?? 0), 'countup_prefix' => 'Rp ', 'hint' => 'Hak SHU tercatat', 'icon' => 'ti ti-coins', 'tone' => 'warning'],
        ['label' => 'Waserda', 'value' => formatRupiah($d['waserda_stats']['total_nominal']), 'countup' => (float)$d['waserda_stats']['total_nominal'], 'countup_prefix' => 'Rp ', 'hint' => (int)$d['waserda_stats']['total_transaksi'] . ' trx', 'icon' => 'ti ti-building-store', 'tone' => 'success'],
        [
            'label' => 'Pertumbuhan laba',
            'value' => $labaPersenTxt,
            'countup' => $labaPersen,
            'countup_decimals' => 1,
            'countup_suffix' => '%',
            'hint' => $labaHint,
            'icon' => $labaPersen > 0 ? 'ti ti-trending-up' : 'ti ti-minus',
            'tone' => $labaPersen > 0 ? 'success' : 'secondary',
            'trend' => $labaPersen > 0 ? 'up' : 'flat',
            'meta' => 'Bunga / angsuran',
        ],
    ]
    : [
        ['label' => 'Trx hari ini', 'value' => number_format((int)$d['transaksi_hari_ini']['total_transaksi']), 'countup' => (int)$d['transaksi_hari_ini']['total_transaksi'], 'hint' => 'Kas input saya', 'icon' => 'ti ti-activity', 'tone' => 'primary'],
        ['label' => 'Setoran hari ini', 'value' => formatRupiah($d['setoran_hari_ini']['total_setoran']), 'countup' => (float)$d['setoran_hari_ini']['total_setoran'], 'countup_prefix' => 'Rp ', 'hint' => $setoranHariIniHint, 'icon' => 'ti ti-cash-banknote', 'tone' => 'success'],
        ['label' => 'Anggota aktif', 'value' => number_format((int)$d['stat_anggota']['aktif']), 'countup' => (int)$d['stat_anggota']['aktif'], 'hint' => 'dari ' . number_format((int)$d['stat_anggota']['total']), 'icon' => 'ti ti-users', 'tone' => 'info'],
    ];

$chartSeries = $d['pertumbuhan_series'] ?? [];
$chartLabels = array_column($chartSeries, 'label');
$chartBunga = array_map('floatval', array_column($chartSeries, 'bunga'));
$chartAngsuran = array_map('floatval', array_column($chartSeries, 'angsuran'));
$chartPersen = array_map('floatval', array_column($chartSeries, 'persen'));

$tren = $d['tren'] ?? ['noa' => [], 'telat' => [], 'denda' => [], 'macet' => []];

$dashDeltaBadge = static function (?float $delta, bool $naikBaik = true): string {
    if ($delta === null) {
        return '<span class="ui-tren-delta is-flat">bulan pertama</span>';
    }
    $naik = $delta > 0;
    $datar = abs($delta) < 0.05;
    if ($datar) {
        return '<span class="ui-tren-delta is-flat"><i class="ti ti-minus" aria-hidden="true"></i>0%</span>';
    }
    $baik = $naikBaik ? $naik : !$naik;
    $cls = $baik ? 'is-up' : 'is-down';
    $icon = $naik ? 'ti-trending-up' : 'ti-trending-down';
    $txt = ($naik ? '+' : '') . number_format($delta, 1, ',', '.') . '%';
    return '<span class="ui-tren-delta ' . $cls . '"><i class="ti ' . $icon . '" aria-hidden="true"></i>' . htmlspecialchars($txt) . ' <small>vs bln lalu</small></span>';
};

$trenLast = static function (array $series): array {
    return $series ? $series[count($series) - 1] : [];
};

$noaLast = $trenLast($tren['noa'] ?? []);
$telatLast = $trenLast($tren['telat'] ?? []);
$dendaLast = $trenLast($tren['denda'] ?? []);
$macetLast = $trenLast($tren['macet'] ?? []);

$workQueue = $isAdmin
    ? [
        ['label' => 'Pengajuan menunggu', 'value' => (int)$d['pengajuan_stats']['menunggu'], 'href' => 'persetujuan.php', 'tone' => 'warning', 'icon' => 'ti ti-file-check'],
        ['label' => 'Jatuh tempo 7 hari', 'value' => count($d['jatuh_tempo']), 'href' => 'angsuran.php', 'tone' => 'danger', 'icon' => 'ti ti-calendar-due'],
        ['label' => 'Siap cair', 'value' => (int)($d['siap_cair'] ?? 0), 'href' => 'pencairan.php', 'tone' => 'success', 'icon' => 'ti ti-cash-banknote'],
    ]
    : [
        ['label' => 'Pengajuan menunggu', 'value' => (int)$d['pengajuan_stats']['menunggu'], 'href' => 'persetujuan.php', 'tone' => 'warning', 'icon' => 'ti ti-file-check'],
        ['label' => 'Jatuh tempo 7 hari', 'value' => count($d['jatuh_tempo']), 'href' => 'angsuran.php', 'tone' => 'danger', 'icon' => 'ti ti-calendar-due'],
        ['label' => 'Siap cair', 'value' => (int)($d['siap_cair'] ?? 0), 'href' => 'pencairan.php', 'tone' => 'success', 'icon' => 'ti ti-cash-banknote'],
    ];

$quickActions = $isAdmin
    ? [
        ['href' => 'pengajuan.php', 'label' => 'Buat pengajuan', 'icon' => 'ti ti-file-plus', 'class' => 'btn-outline-warning'],
        ['href' => 'persetujuan.php', 'label' => 'Persetujuan', 'icon' => 'ti ti-file-check', 'class' => 'btn-outline-primary'],
        ['href' => 'angsuran.php', 'label' => 'Angsuran', 'icon' => 'ti ti-calendar-due', 'class' => 'btn-outline-primary'],
        ['href' => 'anggota.php', 'label' => 'Anggota', 'icon' => 'ti ti-users', 'class' => 'btn-outline-info'],
        ['href' => 'pembelian.php', 'label' => 'Waserda', 'icon' => 'ti ti-building-store', 'class' => 'btn-outline-success'],
        ['href' => 'laporan_kas.php', 'label' => 'Laporan kas', 'icon' => 'ti ti-wallet', 'class' => 'btn-outline-secondary'],
        ['href' => 'kol.php', 'label' => 'Monitoring KOL', 'icon' => 'ti ti-chart-dots', 'class' => 'btn-outline-danger'],
        ['href' => 'laporan_laba.php', 'label' => 'Laba & kas pinjaman', 'icon' => 'ti ti-chart-histogram', 'class' => 'btn-outline-info'],
    ]
    : [
        ['href' => 'setoran.php', 'label' => 'Setoran', 'icon' => 'ti ti-cash-banknote', 'class' => 'btn-outline-success'],
        ['href' => 'angsuran.php', 'label' => 'Angsuran', 'icon' => 'ti ti-calendar-due', 'class' => 'btn-outline-primary'],
        ['href' => 'pencairan.php', 'label' => 'Pencairan', 'icon' => 'ti ti-cash', 'class' => 'btn-outline-success'],
        ['href' => 'penarikan.php', 'label' => 'Penarikan', 'icon' => 'ti ti-cash-off', 'class' => 'btn-outline-warning'],
        ['href' => 'pembelian.php', 'label' => 'Waserda', 'icon' => 'ti ti-building-store', 'class' => 'btn-outline-success'],
        ['href' => 'anggota.php', 'label' => 'Anggota', 'icon' => 'ti ti-users', 'class' => 'btn-outline-secondary'],
    ];

?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($pageTitle); ?> - <?php echo htmlspecialchars(APP_NAME); ?></title>
    <?php $uiAssetPrefix = '../'; include __DIR__ . '/layout/assets.php'; ?>
</head>
<body>
<?php include __DIR__ . '/layout/shell_start.php'; ?>
            <div class="ui-dash-page">
            <header class="ui-dash-header">
                <div class="ui-dash-header-icon" aria-hidden="true"><i class="ti ti-dashboard"></i></div>
                <div class="ui-dash-header-copy">
                    <p class="ui-dash-eyebrow mb-0">Ringkasan operasional</p>
                    <h1 class="ui-dash-title"><?php echo htmlspecialchars($pageTitle); ?></h1>
                    <p class="ui-dash-meta mb-0">Halo, <?php echo $nama; ?> · <?php echo htmlspecialchars($d['tanggal']); ?></p>
                </div>
            </header>

            <?php if (!$isAdmin): ?>
            <section class="ui-work-queue mb-3" aria-label="Antrian kerja hari ini">
                <div class="ui-dash-sec">
                    <h3 class="ui-dash-sec-title"><i class="ti ti-list-check" aria-hidden="true"></i>Antrian kerja hari ini</h3>
                    <span class="ui-dash-sec-note">Tindak lanjut prioritas</span>
                </div>
                <div class="ui-dash-queue" data-count="<?php echo count($workQueue); ?>">
                    <?php foreach ($workQueue as $item): ?>
                        <a href="<?php echo htmlspecialchars($item['href']); ?>" class="ui-dash-attention tone-<?php echo htmlspecialchars($item['tone']); ?> text-decoration-none">
                            <span class="ui-dash-attention-icon"><i class="<?php echo htmlspecialchars($item['icon']); ?>"></i></span>
                            <div class="min-w-0 flex-fill">
                                <div class="small text-muted text-truncate"><?php echo htmlspecialchars($item['label']); ?></div>
                            </div>
                            <div class="fw-semibold"><span class="js-countup" data-countup="<?php echo (int)$item['value']; ?>"><?php echo number_format((int)$item['value']); ?></span></div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>
            <?php endif; ?>

            <?php ui_stat_grid($primaryKpis); ?>

            <?php if ($isAdmin): ?>
            <dialog class="dashboard-detail-dialog" id="dashboardDetailModal" aria-labelledby="dashboardDetailTitle">
                <div class="dashboard-detail-head"><h3 id="dashboardDetailTitle">Rincian</h3><button type="button" id="dashboardDetailClose" aria-label="Tutup">&times;</button></div>
                <div class="dashboard-detail-items" id="dashboardDetailItems"></div>
            </dialog>
            <?php endif; ?>

            <?php if ($isAdmin): ?>
            <section class="ui-dash-panel mb-3" aria-label="KPI antrian">
                <div class="ui-dash-sec">
                    <h3 class="ui-dash-sec-title"><i class="ti ti-activity" aria-hidden="true"></i>KPI antrian</h3>
                    <span class="ui-dash-sec-note">Prioritas hari ini</span>
                </div>
                <div class="ui-dash-queue" data-count="<?php echo count($workQueue); ?>">
                    <?php foreach ($workQueue as $item): ?>
                        <a href="<?php echo htmlspecialchars($item['href']); ?>" class="ui-dash-attention tone-<?php echo htmlspecialchars($item['tone']); ?> text-decoration-none">
                            <span class="ui-dash-attention-icon"><i class="<?php echo htmlspecialchars($item['icon']); ?>"></i></span>
                            <div class="min-w-0 flex-fill">
                                <div class="small text-muted text-truncate"><?php echo htmlspecialchars($item['label']); ?></div>
                            </div>
                            <div class="fw-semibold"><span class="js-countup" data-countup="<?php echo (int)$item['value']; ?>"><?php echo number_format((int)$item['value']); ?></span></div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="ui-tren-section mb-3" aria-label="Tren operasional 6 bulan">
                <div class="ui-dash-sec">
                    <h3 class="ui-dash-sec-title"><i class="ti ti-chart-area-line" aria-hidden="true"></i>Tren operasional</h3>
                    <span class="ui-dash-sec-note">Pantau naik/turun · 6 bulan</span>
                </div>
                <div class="ui-tren-grid">
                    <article class="card ui-tren-card" data-tren="noa">
                        <div class="ui-tren-head">
                            <div>
                                <p class="ui-tren-eyebrow mb-0">Pertumbuhan NOA</p>
                                <h4 class="ui-tren-title">Anggota / nasabah</h4>
                            </div>
                            <?php echo $dashDeltaBadge(isset($noaLast['delta']) ? (float)$noaLast['delta'] : null, true); ?>
                        </div>
                        <div class="ui-tren-kpi">
                            <div>
                                <span class="ui-tren-kpi-val js-countup" data-countup="<?php echo (int)($noaLast['baru'] ?? 0); ?>"><?php echo number_format((int)($noaLast['baru'] ?? 0)); ?></span>
                                <span class="ui-tren-kpi-lbl">baru bulan ini</span>
                            </div>
                            <div class="ui-tren-kpi-side">
                                <span class="ui-tren-kpi-val is-muted js-countup" data-countup="<?php echo (int)($noaLast['kumulatif'] ?? 0); ?>"><?php echo number_format((int)($noaLast['kumulatif'] ?? 0)); ?></span>
                                <span class="ui-tren-kpi-lbl">kumulatif</span>
                            </div>
                        </div>
                        <div id="dashTrenNoa" class="ui-tren-chart" role="img" aria-label="Grafik pertumbuhan anggota"></div>
                    </article>

                    <article class="card ui-tren-card" data-tren="telat">
                        <div class="ui-tren-head">
                            <div>
                                <p class="ui-tren-eyebrow mb-0">Kolektibilitas</p>
                                <h4 class="ui-tren-title">Telat angsuran</h4>
                            </div>
                            <?php echo $dashDeltaBadge(isset($telatLast['delta']) ? (float)$telatLast['delta'] : null, false); ?>
                        </div>
                        <div class="ui-tren-kpi">
                            <div>
                                <span class="ui-tren-kpi-val js-countup" data-countup="<?php echo (int)($telatLast['jumlah'] ?? 0); ?>"><?php echo number_format((int)($telatLast['jumlah'] ?? 0)); ?></span>
                                <span class="ui-tren-kpi-lbl">cicilan telat</span>
                            </div>
                            <div class="ui-tren-kpi-side">
                                <span class="ui-tren-kpi-val is-muted"><?php echo formatRupiah((float)($telatLast['nominal'] ?? 0)); ?></span>
                                <span class="ui-tren-kpi-lbl">nominal</span>
                            </div>
                        </div>
                        <div id="dashTrenTelat" class="ui-tren-chart" role="img" aria-label="Grafik telat angsuran"></div>
                    </article>

                    <article class="card ui-tren-card" data-tren="denda">
                        <div class="ui-tren-head">
                            <div>
                                <p class="ui-tren-eyebrow mb-0">Pendapatan denda</p>
                                <h4 class="ui-tren-title">Denda</h4>
                            </div>
                            <?php echo $dashDeltaBadge(isset($dendaLast['delta']) ? (float)$dendaLast['delta'] : null, true); ?>
                        </div>
                        <div class="ui-tren-kpi">
                            <div>
                                <span class="ui-tren-kpi-val"><?php echo formatRupiah((float)($dendaLast['terbentuk'] ?? 0)); ?></span>
                                <span class="ui-tren-kpi-lbl">terbentuk</span>
                            </div>
                            <div class="ui-tren-kpi-side">
                                <span class="ui-tren-kpi-val is-muted"><?php echo formatRupiah((float)($dendaLast['tertagih'] ?? 0)); ?></span>
                                <span class="ui-tren-kpi-lbl">tertagih</span>
                            </div>
                        </div>
                        <div id="dashTrenDenda" class="ui-tren-chart" role="img" aria-label="Grafik denda"></div>
                    </article>

                    <article class="card ui-tren-card" data-tren="macet">
                        <div class="ui-tren-head">
                            <div>
                                <p class="ui-tren-eyebrow mb-0">Risiko kredit</p>
                                <h4 class="ui-tren-title">Macet (≥7 hari)</h4>
                            </div>
                            <?php echo $dashDeltaBadge(isset($macetLast['delta']) ? (float)$macetLast['delta'] : null, false); ?>
                        </div>
                        <div class="ui-tren-kpi">
                            <div>
                                <span class="ui-tren-kpi-val js-countup" data-countup="<?php echo (int)($macetLast['jumlah'] ?? 0); ?>"><?php echo number_format((int)($macetLast['jumlah'] ?? 0)); ?></span>
                                <span class="ui-tren-kpi-lbl">pinjaman</span>
                            </div>
                            <div class="ui-tren-kpi-side">
                                <span class="ui-tren-kpi-val is-muted"><?php echo formatRupiah((float)($macetLast['nominal'] ?? 0)); ?></span>
                                <span class="ui-tren-kpi-lbl">tagihan macet</span>
                            </div>
                        </div>
                        <div id="dashTrenMacet" class="ui-tren-chart" role="img" aria-label="Grafik pinjaman macet"></div>
                    </article>
                </div>
            </section>

            <?php if ($chartSeries): ?>
            <section class="card ui-dash-panel ui-dash-growth" aria-label="Grafik pertumbuhan laba">
                <div class="card-header ui-dash-sec">
                    <span class="ui-dash-sec-title"><i class="ti ti-chart-bar" aria-hidden="true"></i>Grafik pertumbuhan laba</span>
                    <span class="ui-dash-sec-note">Bunga vs angsuran · 6 bulan</span>
                </div>
                <div class="card-body">
                    <div id="dashGrowthChart" class="ui-dash-growth-chart" role="img" aria-label="Grafik pertumbuhan laba bulanan"></div>
                </div>
            </section>
            <?php endif; ?>
            <section class="card ui-dash-panel mb-3" aria-label="Grafik ringkasan keuangan">
                <div class="card-header ui-dash-sec">
                    <span class="ui-dash-sec-title"><i class="ti ti-chart-bar" aria-hidden="true"></i>Grafik ringkasan keuangan</span>
                    <span class="ui-dash-sec-note">6 bulan terakhir</span>
                </div>
                <div class="card-body"><div id="dashFinanceChart" class="ui-dash-growth-chart" role="img" aria-label="Grafik simpanan, pencairan, bunga, dan transfer enam bulan terakhir"></div></div>
            </section>
            <?php endif; ?>

            <section class="ui-dash-panel" aria-label="Aksi cepat">
                <div class="ui-dash-sec">
                    <h3 class="ui-dash-sec-title"><i class="ti ti-bolt" aria-hidden="true"></i>Aksi cepat</h3>
                    <span class="ui-dash-sec-note">Pintasan transaksi</span>
                </div>
                <div class="ui-dash-actions" data-count="<?php echo count($quickActions); ?>">
                    <?php foreach ($quickActions as $i => $act):
                        $tone = ['primary','warning','info','success','danger','secondary'][$i % 6];
                        if (str_contains($act['class'] ?? '', 'success')) $tone = 'success';
                        elseif (str_contains($act['class'] ?? '', 'warning')) $tone = 'warning';
                        elseif (str_contains($act['class'] ?? '', 'info')) $tone = 'info';
                        elseif (str_contains($act['class'] ?? '', 'danger')) $tone = 'danger';
                        elseif (str_contains($act['class'] ?? '', 'primary')) $tone = 'primary';
                    ?>
                        <a class="ui-dash-action tone-<?php echo $tone; ?><?php echo $i === 0 ? ' is-primary' : ''; ?>" href="<?php echo htmlspecialchars($act['href']); ?>">
                            <span class="ui-dash-action-icon"><i class="<?php echo htmlspecialchars($act['icon']); ?>" aria-hidden="true"></i></span>
                            <span class="ui-dash-action-label"><?php echo htmlspecialchars($act['label']); ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>

            <?php if (!empty($d['simpanan_per_jenis']) && $isAdmin): ?>
            <div class="card ui-dash-panel">
                <div class="card-header ui-dash-sec"><span class="ui-dash-sec-title"><i class="ti ti-wallet" aria-hidden="true"></i>Saldo simpanan per jenis</span></div>
                <div class="table-responsive ui-table-scroll">
                    <table class="table table-vcenter table-sm mb-0 js-datatable" data-dt-plain>
                        <thead>
                            <tr><th>Jenis</th><th class="text-end">Saldo</th><th class="text-end">Anggota</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($d['simpanan_per_jenis'] as $s): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($s['nama_jenis']); ?></td>
                                <td class="text-end"><?php echo formatRupiah($s['total_saldo']); ?></td>
                                <td class="text-end"><?php echo number_format((int)$s['jumlah_anggota']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>

            <div class="row g-2 mb-3">
                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header ui-dash-sec">
                            <span class="ui-dash-sec-title"><i class="ti ti-calendar-due" aria-hidden="true"></i>Jatuh tempo (7 hari)</span>
                            <a href="angsuran.php" class="ui-dash-sec-link">Lihat semua</a>
                        </div>
                        <div class="table-responsive ui-table-scroll d-none d-md-block">
                            <table class="table table-vcenter table-sm mb-0 js-datatable" data-dt-plain>
                                <thead><tr><th>Anggota</th><th>Jatuh tempo</th><th class="text-end">Nominal</th></tr></thead>
                                <tbody>
                                <?php if (!$d['jatuh_tempo']): ?>
                                    <tr><td colspan="3" class="text-center text-muted py-3">Tidak ada angsuran jatuh tempo.</td></tr>
                                <?php else: foreach ($d['jatuh_tempo'] as $jt): ?>
                                    <tr>
                                        <td>
                                            <div class="fw-semibold"><?php echo htmlspecialchars($jt['nama_lengkap']); ?></div>
                                            <small class="text-muted"><?php echo htmlspecialchars($jt['kode_pinjaman']); ?></small>
                                        </td>
                                        <td><?php echo formatTanggalUi($jt['tanggal_jatuh_tempo']); ?></td>
                                        <td class="text-end"><?php echo formatRupiah((float)$jt['jumlah_angsuran'] + (float)($jt['denda'] ?? 0)); ?></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="ui-mobile-cards d-md-none">
                            <?php if (!$d['jatuh_tempo']): ?>
                                <div class="ui-dash-empty"><i class="ti ti-calendar-check"></i>Tidak ada angsuran jatuh tempo</div>
                            <?php else: foreach ($d['jatuh_tempo'] as $jt): ?>
                                <a class="ui-mobile-card" href="angsuran.php">
                                    <div class="ui-mobile-card-title"><?php echo htmlspecialchars($jt['nama_lengkap']); ?></div>
                                    <div class="ui-mobile-card-meta"><?php echo htmlspecialchars($jt['kode_pinjaman']); ?> · <?php echo formatTanggalUi($jt['tanggal_jatuh_tempo']); ?></div>
                                    <div class="ui-mobile-card-value"><?php echo formatRupiah((float)$jt['jumlah_angsuran'] + (float)($jt['denda'] ?? 0)); ?></div>
                                </a>
                            <?php endforeach; endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header ui-dash-sec">
                            <span class="ui-dash-sec-title"><i class="ti ti-cash" aria-hidden="true"></i>Pinjaman aktif</span>
                            <a href="pencairan.php" class="ui-dash-sec-link">Pencairan</a>
                        </div>
                        <div class="table-responsive ui-table-scroll d-none d-md-block">
                            <table class="table table-vcenter table-sm mb-0 js-datatable" data-dt-plain>
                                <thead><tr><th>Anggota</th><th>Progress</th><th class="text-end">Sisa</th></tr></thead>
                                <tbody>
                                <?php if (!$d['pinjaman_aktif']): ?>
                                    <tr><td colspan="3" class="text-center text-muted py-3">Belum ada pinjaman aktif.</td></tr>
                                <?php else: foreach ($d['pinjaman_aktif'] as $p): ?>
                                    <tr>
                                        <td>
                                            <div class="fw-semibold"><?php echo htmlspecialchars($p['nama_lengkap']); ?></div>
                                            <small class="text-muted"><?php echo htmlspecialchars($p['kode_pinjaman']); ?></small>
                                        </td>
                                        <td><?php echo (int)$p['angsuran_lunas']; ?>/<?php echo (int)$p['total_angsuran']; ?></td>
                                        <td class="text-end"><?php echo formatRupiah((float)$p['sisa_pokok'] + (float)$p['sisa_bunga']); ?></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="ui-mobile-cards d-md-none">
                            <?php if (!$d['pinjaman_aktif']): ?>
                                <div class="ui-dash-empty"><i class="ti ti-cash"></i>Belum ada pinjaman aktif</div>
                            <?php else: foreach ($d['pinjaman_aktif'] as $p): ?>
                                <div class="ui-mobile-card">
                                    <div class="ui-mobile-card-title"><?php echo htmlspecialchars($p['nama_lengkap']); ?></div>
                                    <div class="ui-mobile-card-meta"><?php echo htmlspecialchars($p['kode_pinjaman']); ?> · <?php echo (int)$p['angsuran_lunas']; ?>/<?php echo (int)$p['total_angsuran']; ?></div>
                                    <div class="ui-mobile-card-value"><?php echo formatRupiah((float)$p['sisa_pokok'] + (float)$p['sisa_bunga']); ?></div>
                                </div>
                            <?php endforeach; endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row g-2">
                <div class="col-lg-4">
                    <div class="card h-100">
                        <div class="card-header ui-dash-sec"><span class="ui-dash-sec-title"><i class="ti ti-exchange" aria-hidden="true"></i><?php echo $isAdmin ? 'Transaksi simpanan' : 'Transaksi saya'; ?></span></div>
                        <div class="list-group list-group-flush ui-dash-list">
                            <?php if (!$d['transaksi_terbaru']): ?>
                                <div class="list-group-item text-muted">Belum ada transaksi.</div>
                            <?php else: foreach ($d['transaksi_terbaru'] as $t): ?>
                                <div class="list-group-item">
                                    <div class="d-flex justify-content-between gap-2">
                                        <div>
                                            <div class="fw-semibold"><?php echo htmlspecialchars($t['nama_lengkap']); ?></div>
                                            <small class="text-muted"><?php echo htmlspecialchars($t['nama_jenis']); ?> · <?php echo formatTanggalUi($t['tanggal_transaksi'], true); ?></small>
                                        </div>
                                        <div class="text-end fw-semibold <?php echo ($t['jenis_transaksi'] ?? '') === 'setoran' ? 'text-success' : 'text-danger'; ?>">
                                            <?php echo formatRupiah($t['jumlah']); ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="card h-100">
                        <div class="card-header ui-dash-sec"><span class="ui-dash-sec-title"><i class="ti ti-receipt" aria-hidden="true"></i>Angsuran terbaru</span></div>
                        <div class="list-group list-group-flush ui-dash-list">
                            <?php if (!$d['angsuran_terbaru']): ?>
                                <div class="list-group-item text-muted">Belum ada pembayaran.</div>
                            <?php else: foreach ($d['angsuran_terbaru'] as $a): ?>
                                <div class="list-group-item">
                                    <div class="d-flex justify-content-between gap-2">
                                        <div>
                                            <div class="fw-semibold"><?php echo htmlspecialchars($a['nama_lengkap']); ?></div>
                                            <small class="text-muted"><?php echo htmlspecialchars($a['kode_pinjaman']); ?> · ke-<?php echo (int)$a['angsuran_ke']; ?></small>
                                        </div>
                                        <div class="text-end fw-semibold"><?php echo formatRupiah((float)$a['jumlah_angsuran'] + (float)($a['denda'] ?? 0)); ?></div>
                                    </div>
                                </div>
                            <?php endforeach; endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="card h-100">
                        <div class="card-header ui-dash-sec"><span class="ui-dash-sec-title"><i class="ti ti-building-store" aria-hidden="true"></i>Waserda terbaru</span></div>
                        <div class="list-group list-group-flush ui-dash-list">
                            <?php if (!$d['waserda_terbaru']): ?>
                                <div class="list-group-item text-muted">Belum ada transaksi waserda.</div>
                            <?php else: foreach ($d['waserda_terbaru'] as $w): ?>
                                <div class="list-group-item">
                                    <div class="d-flex justify-content-between gap-2">
                                        <div>
                                            <div class="fw-semibold"><?php echo htmlspecialchars($w['nama_lengkap']); ?></div>
                                            <small class="text-muted"><?php echo (int)($w['jml_item'] ?? 1); ?> item · <?php echo formatTanggalUi($w['created_at'], true); ?></small>
                                        </div>
                                        <div class="text-end fw-semibold"><?php echo formatRupiah($w['total_bayar']); ?></div>
                                    </div>
                                </div>
                            <?php endforeach; endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            </div>
<?php
$uiCharts = $isAdmin;
include __DIR__ . '/layout/shell_end.php';
?>
<script>
(function () {
  function formatId(n, decimals) {
    var fixed = Number(n).toFixed(decimals);
    var parts = fixed.split('.');
    parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    return decimals > 0 ? parts.join(',') : parts[0];
  }
  function formatShortRp(v) {
    if (v >= 1e9) return (v / 1e9).toFixed(1) + ' M';
    if (v >= 1e6) return (v / 1e6).toFixed(1) + ' jt';
    if (v >= 1e3) return (v / 1e3).toFixed(0) + ' rb';
    return String(Math.round(v));
  }
  function shortMonth(label) {
    if (!label) return '';
    var p = String(label).split(' ');
    return p[0] ? p[0].slice(0, 3) : label;
  }
  function animateCountup(el) {
    var target = parseFloat(el.getAttribute('data-countup') || '0');
    if (!isFinite(target)) return;
    var decimals = parseInt(el.getAttribute('data-decimals') || '0', 10) || 0;
    var prefix = el.getAttribute('data-prefix') || '';
    var suffix = el.getAttribute('data-suffix') || '';
    var start = 0;
    var duration = 1100;
    var t0 = null;
    function frame(ts) {
      if (t0 === null) t0 = ts;
      var p = Math.min(1, (ts - t0) / duration);
      var eased = 1 - Math.pow(1 - p, 3);
      var val = start + (target - start) * eased;
      el.textContent = prefix + formatId(val, decimals) + suffix;
      if (p < 1) requestAnimationFrame(frame);
      else el.textContent = prefix + formatId(target, decimals) + suffix;
    }
    el.textContent = prefix + formatId(0, decimals) + suffix;
    requestAnimationFrame(frame);
  }
  document.querySelectorAll('.js-countup').forEach(animateCountup);

  document.querySelectorAll('[data-dashboard-detail]').forEach(function (button) {
    button.addEventListener('click', function () {
      var data;
      try { data = JSON.parse(button.getAttribute('data-dashboard-detail') || '{}'); } catch (e) { return; }
      var title = document.getElementById('dashboardDetailTitle');
      var list = document.getElementById('dashboardDetailItems');
      var modalEl = document.getElementById('dashboardDetailModal');
      if (!title || !list || !modalEl) return;
      title.textContent = data.title || 'Rincian';
      list.replaceChildren();
      (data.items || []).forEach(function (item) {
        var row = document.createElement('div'); row.className = 'dashboard-detail-row';
        var wrap = document.createElement('div'); wrap.className = 'd-flex justify-content-between align-items-start gap-3 w-100';
        var label = document.createElement('span'); label.textContent = item.label || '';
        var valueWrap = document.createElement('span'); valueWrap.className = 'text-end';
        var value = document.createElement('strong'); value.textContent = item.value || '';
        valueWrap.appendChild(value);
        if (item.note) { var note = document.createElement('small'); note.className = 'd-block text-muted'; note.textContent = item.note; valueWrap.appendChild(note); }
        wrap.append(label, valueWrap); row.appendChild(wrap); list.appendChild(row);
      });
      if (typeof modalEl.showModal === 'function' && !modalEl.open) modalEl.showModal();
    });
  });
  var detailModal = document.getElementById('dashboardDetailModal');
  var detailClose = document.getElementById('dashboardDetailClose');
  if (detailModal && detailClose) detailClose.addEventListener('click', function () { detailModal.close(); });
  if (detailModal) detailModal.addEventListener('click', function (event) { if (event.target === detailModal) detailModal.close(); });

  if (typeof ApexCharts === 'undefined') return;

  var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var isNarrow = window.matchMedia && window.matchMedia('(max-width: 575.98px)').matches;
  var chartH = isNarrow ? 200 : 230;

  function baseChart(opts) {
    return Object.assign({
      chart: {
        height: chartH,
        toolbar: { show: false },
        fontFamily: 'inherit',
        animations: { enabled: !reduceMotion, speed: 700 },
        sparkline: { enabled: false },
        parentHeightOffset: 0
      },
      dataLabels: { enabled: false },
      grid: { borderColor: '#e2e8f0', strokeDashArray: 4, padding: { left: 8, right: 8, top: 0, bottom: 0 } },
      legend: { show: true, position: 'top', horizontalAlign: 'left', fontSize: '11px', markers: { width: 8, height: 8, radius: 2 }, itemMargin: { horizontal: 8 } },
      tooltip: { shared: true, intersect: false },
      xaxis: {
        labels: {
          style: { colors: '#94a3b8', fontSize: '11px' },
          formatter: shortMonth,
          rotate: isNarrow ? -45 : 0,
          hideOverlappingLabels: true
        },
        axisBorder: { show: false },
        axisTicks: { show: false }
      }
    }, opts);
  }

  var tren = <?php echo json_encode([
      'noa' => $tren['noa'] ?? [],
      'telat' => $tren['telat'] ?? [],
      'denda' => $tren['denda'] ?? [],
      'macet' => $tren['macet'] ?? [],
  ], JSON_UNESCAPED_UNICODE); ?>;

  function labelsOf(rows) {
    return (rows || []).map(function (r) { return r.label; });
  }

  var noaEl = document.getElementById('dashTrenNoa');
  if (noaEl && tren.noa && tren.noa.length) {
    new ApexCharts(noaEl, baseChart({
      chart: { type: 'area', height: chartH, toolbar: { show: false }, fontFamily: 'inherit', animations: { enabled: !reduceMotion, speed: 700 } },
      series: [
        { name: 'Anggota baru', type: 'column', data: tren.noa.map(function (r) { return r.baru; }) },
        { name: 'Kumulatif', type: 'area', data: tren.noa.map(function (r) { return r.kumulatif; }) }
      ],
      stroke: { width: [0, 3], curve: 'smooth' },
      fill: { type: ['solid', 'gradient'], gradient: { shadeIntensity: 1, opacityFrom: 0.35, opacityTo: 0.05, stops: [0, 90, 100] } },
      colors: ['#084229', '#0ea5e9'],
      plotOptions: { bar: { columnWidth: '42%', borderRadius: 4 } },
      xaxis: { categories: labelsOf(tren.noa), labels: { style: { colors: '#94a3b8', fontSize: '11px' }, formatter: shortMonth } },
      yaxis: [
        { seriesName: 'Anggota baru', labels: { style: { colors: '#94a3b8', fontSize: '11px' }, formatter: function (v) { return Math.round(v); } } },
        { opposite: true, seriesName: 'Kumulatif', labels: { style: { colors: '#94a3b8', fontSize: '11px' }, formatter: function (v) { return Math.round(v); } } }
      ],
      tooltip: { y: { formatter: function (v) { return formatId(v, 0) + ' orang'; } } }
    })).render();
  }

  var telatEl = document.getElementById('dashTrenTelat');
  if (telatEl && tren.telat && tren.telat.length) {
    new ApexCharts(telatEl, baseChart({
      chart: { type: 'bar', height: chartH, toolbar: { show: false }, fontFamily: 'inherit', animations: { enabled: !reduceMotion, speed: 700 } },
      series: [{ name: 'Cicilan telat', data: tren.telat.map(function (r) { return r.jumlah; }) }],
      colors: ['#f59e0b'],
      plotOptions: { bar: { borderRadius: 5, columnWidth: '48%', distributed: false } },
      legend: { show: false },
      xaxis: { categories: labelsOf(tren.telat), labels: { style: { colors: '#94a3b8', fontSize: '11px' }, formatter: shortMonth } },
      yaxis: { labels: { style: { colors: '#94a3b8', fontSize: '11px' }, formatter: function (v) { return Math.round(v); } }, forceNiceScale: true, min: 0 },
      tooltip: {
        y: {
          formatter: function (v, opts) {
            var row = tren.telat[opts.dataPointIndex] || {};
            return formatId(v, 0) + ' cicilan · Rp ' + formatId(row.nominal || 0, 0);
          }
        }
      }
    })).render();
  }

  var dendaEl = document.getElementById('dashTrenDenda');
  if (dendaEl && tren.denda && tren.denda.length) {
    new ApexCharts(dendaEl, baseChart({
      chart: { type: 'bar', height: chartH, toolbar: { show: false }, fontFamily: 'inherit', animations: { enabled: !reduceMotion, speed: 700 }, stacked: false },
      series: [
        { name: 'Terbentuk', data: tren.denda.map(function (r) { return r.terbentuk; }) },
        { name: 'Tertagih', data: tren.denda.map(function (r) { return r.tertagih; }) }
      ],
      colors: ['#ef4444', '#084229'],
      plotOptions: { bar: { borderRadius: 4, columnWidth: '55%' } },
      xaxis: { categories: labelsOf(tren.denda), labels: { style: { colors: '#94a3b8', fontSize: '11px' }, formatter: shortMonth } },
      yaxis: { labels: { style: { colors: '#94a3b8', fontSize: '11px' }, formatter: formatShortRp }, forceNiceScale: true, min: 0 },
      tooltip: { y: { formatter: function (v) { return 'Rp ' + formatId(v, 0); } } }
    })).render();
  }

  var macetEl = document.getElementById('dashTrenMacet');
  if (macetEl && tren.macet && tren.macet.length) {
    new ApexCharts(macetEl, baseChart({
      chart: { type: 'area', height: chartH, toolbar: { show: false }, fontFamily: 'inherit', animations: { enabled: !reduceMotion, speed: 700 } },
      series: [
        { name: 'Pinjaman macet', type: 'line', data: tren.macet.map(function (r) { return r.jumlah; }) },
        { name: 'Tagihan macet', type: 'area', data: tren.macet.map(function (r) { return r.nominal; }) }
      ],
      stroke: { width: [3, 0], curve: 'smooth' },
      fill: { type: ['solid', 'gradient'], gradient: { shadeIntensity: 1, opacityFrom: 0.28, opacityTo: 0.04, stops: [0, 90, 100] } },
      colors: ['#dc2626', '#fecaca'],
      markers: { size: [4, 0], strokeWidth: 0 },
      xaxis: { categories: labelsOf(tren.macet), labels: { style: { colors: '#94a3b8', fontSize: '11px' }, formatter: shortMonth } },
      yaxis: [
        { seriesName: 'Pinjaman macet', labels: { style: { colors: '#94a3b8', fontSize: '11px' }, formatter: function (v) { return Math.round(v); } }, min: 0, forceNiceScale: true },
        { opposite: true, seriesName: 'Tagihan macet', labels: { style: { colors: '#94a3b8', fontSize: '11px' }, formatter: formatShortRp }, min: 0 }
      ],
      tooltip: {
        y: {
          formatter: function (v, opts) {
            if (opts.seriesIndex === 0) return formatId(v, 0) + ' pinjaman';
            return 'Rp ' + formatId(v, 0);
          }
        }
      }
    })).render();
  }

  var chartEl = document.getElementById('dashGrowthChart');
  if (chartEl) {
    var labels = <?php echo json_encode($chartLabels, JSON_UNESCAPED_UNICODE); ?>;
    var bunga = <?php echo json_encode($chartBunga); ?>;
    var angsuran = <?php echo json_encode($chartAngsuran); ?>;
    var persen = <?php echo json_encode($chartPersen); ?>;
    if (labels && labels.length) {
      new ApexCharts(chartEl, {
        chart: { type: 'line', height: isNarrow ? 260 : 300, toolbar: { show: false }, fontFamily: 'inherit', animations: { enabled: !reduceMotion, speed: 800 } },
        series: [
          { name: 'Angsuran', type: 'column', data: angsuran },
          { name: 'Bunga (laba)', type: 'column', data: bunga },
          { name: 'Pertumbuhan %', type: 'line', data: persen }
        ],
        stroke: { width: [0, 0, 3], curve: 'smooth' },
        markers: { size: [0, 0, 4], strokeWidth: 0 },
        plotOptions: { bar: { columnWidth: '48%', borderRadius: 4 } },
        colors: ['#93c5fd', '#2563eb', '#084229'],
        dataLabels: { enabled: false },
        xaxis: { categories: labels, labels: { style: { colors: '#64748b' }, formatter: shortMonth } },
        yaxis: [
          {
            seriesName: 'Angsuran',
            title: { text: 'Nominal (Rp)', style: { color: '#64748b' } },
            labels: { formatter: formatShortRp }
          },
          { seriesName: 'Bunga (laba)', show: false },
          {
            opposite: true,
            seriesName: 'Pertumbuhan %',
            title: { text: 'Pertumbuhan %', style: { color: '#084229' } },
            labels: { formatter: function (v) { return Number(v).toFixed(0) + '%'; } },
            min: 0,
            max: Math.max(30, Math.ceil(Math.max.apply(null, persen.concat([0])) / 5) * 5)
          }
        ],
        legend: { position: 'top', horizontalAlign: 'left' },
        grid: { borderColor: '#e2e8f0', strokeDashArray: 4 },
        tooltip: {
          shared: true,
          y: {
            formatter: function (val, opts) {
              if (opts.seriesIndex === 2) return Number(val).toFixed(1) + '%';
              return 'Rp ' + formatId(val, 0);
            }
          }
        }
      }).render();
    }
  }

  var financeEl = document.getElementById('dashFinanceChart');
  var financeRows = <?php echo json_encode($finance['series'] ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_TAG | JSON_HEX_QUOT); ?>;
  if (financeEl && financeRows.length) {
    new ApexCharts(financeEl, baseChart({
      chart: { type: 'line', height: isNarrow ? 280 : 320, toolbar: { show: false }, fontFamily: 'inherit', animations: { enabled: !reduceMotion, speed: 750 } },
      series: [
        { name: 'Simpanan bersih', type: 'column', data: financeRows.map(function (r) { return Number(r.simpanan) || 0; }) },
        { name: 'Pencairan pokok', type: 'column', data: financeRows.map(function (r) { return Number(r.pencairan) || 0; }) },
        { name: 'Bunga diterima', type: 'line', data: financeRows.map(function (r) { return Number(r.bunga) || 0; }) },
        { name: 'Angsuran transfer', type: 'line', data: financeRows.map(function (r) { return Number(r.transfer) || 0; }) },
        { name: 'Total aset closing', type: 'line', data: financeRows.map(function (r) { return Number(r.aset) || 0; }) },
        { name: 'SHU tercatat', type: 'line', data: financeRows.map(function (r) { return Number(r.shu) || 0; }) },
        { name: 'Saldo Kas Cut Off', type: 'line', data: financeRows.map(function (r) { return Number(r.saldo_kas) || 0; }) }
      ],
      colors: ['#0f766e', '#f59e0b', '#2563eb', '#8b5cf6', '#084229', '#db2777', '#0891b2'],
      stroke: { width: [0, 0, 3, 3, 3, 3, 3], curve: 'smooth' },
      plotOptions: { bar: { columnWidth: '42%', borderRadius: 4 } },
      markers: { size: [0, 0, 3, 3, 3, 3, 3] },
      xaxis: { categories: financeRows.map(function (r) { return r.label; }), labels: { style: { colors: '#64748b' }, formatter: shortMonth } },
      yaxis: { labels: { formatter: formatShortRp }, forceNiceScale: true, min: 0 },
      tooltip: { shared: true, y: { formatter: function (v) { return 'Rp ' + formatId(v, 0); } } }
    })).render();
  }
})();
</script>
</body>
</html>
