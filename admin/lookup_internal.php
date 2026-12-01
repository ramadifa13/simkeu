<?php
require_once __DIR__ . '/../includes/dokumen_anggota.php';
require_once __DIR__ . '/../includes/auth.php';

if (!isAdmin() && !isTeller()) {
    http_response_code(403);
    exit('Khusus Admin/Teller.');
}

require_once __DIR__ . '/../includes/pembaruan_helper.php';
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$profilKoperasiLookup = ['nama' => APP_NAME];
try {
    $profilKoperasiLookup = $db->query('SELECT nama FROM koperasi WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: $profilKoperasiLookup;
} catch (Throwable $e) {
    error_log('Gagal membaca profil koperasi untuk pencocokan identitas: ' . $e->getMessage());
}

$pesan = '';
$hasil = [];
$queryCari = '';
$isNik = false;
$queryAman = '';
$fotoMap = [];
$pinjamanPerAnggota = [];
$jadwalPerPinjaman = [];
$limitTercapai = false;
$tidakDitemukan = false;
$normalisasiSpasi = static fn(string $v): string => trim((string) preg_replace('/\s+/u', ' ', $v));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $queryCari = $normalisasiSpasi((string) ($_POST['q'] ?? ''));
    $digitCari = preg_replace('/\D/', '', $queryCari);
    $isNik = strlen($digitCari) === 16;
    $queryAman = $isNik ? '••••••••••••' . substr($digitCari, -4) : $queryCari;

    try {
        layananValidasiToken();
        if ($queryCari === '' || (!$isNik && mb_strlen($queryCari) < 3)) {
            throw new InvalidArgumentException('Masukkan minimal 3 karakter nama/kode anggota, atau NIK 16 digit.');
        }

        $audit = $db->prepare('SELECT COUNT(*) FROM lookup_internal_audit WHERE user_id = ? AND dibuat_pada >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
        $audit->execute([(int) $_SESSION['user_id']]);
        if ((int) $audit->fetchColumn() >= 10) {
            $limitTercapai = true;
            throw new RuntimeException('Batas pencarian tercapai. Coba lagi setelah 15 menit.');
        }

        if ($isNik) {
            $q = $db->prepare("SELECT a.id,a.kode_anggota,a.nama_lengkap,a.status,a.ktp,a.tempat_lahir,a.tanggal_lahir,a.pekerjaan,a.jenis_kelamin,a.telepon,a.alamat,a.tanggal_daftar
                FROM anggota a
                WHERE REGEXP_REPLACE(COALESCE(a.ktp,''),'[^0-9]','') = ?
                ORDER BY a.id DESC LIMIT 15");
            $q->execute([$digitCari]);
        } else {
            $like = '%' . $queryCari . '%';
            $q = $db->prepare("SELECT a.id,a.kode_anggota,a.nama_lengkap,a.status,a.ktp,a.tempat_lahir,a.tanggal_lahir,a.pekerjaan,a.jenis_kelamin,a.telepon,a.alamat,a.tanggal_daftar
                FROM anggota a
                WHERE a.nama_lengkap LIKE ? OR a.kode_anggota LIKE ?
                ORDER BY CASE WHEN a.kode_anggota = ? THEN 0 WHEN a.nama_lengkap = ? THEN 1 ELSE 2 END,a.nama_lengkap
                LIMIT 15");
            $q->execute([$like, $like, $queryCari, $queryCari]);
        }
        $hasil = $q->fetchAll(PDO::FETCH_ASSOC);

        $lastFour = $isNik ? substr($digitCari, -4) : '----';
        if ($hasil) {
            $log = $db->prepare("INSERT INTO lookup_internal_audit(user_id,anggota_id,hasil,nik_4_terakhir) VALUES(?,?,'cocok',?)");
            foreach ($hasil as $anggota) {
                $log->execute([(int) $_SESSION['user_id'], (int) $anggota['id'], $lastFour]);
            }
        } else {
            $db->prepare("INSERT INTO lookup_internal_audit(user_id,anggota_id,hasil,nik_4_terakhir) VALUES(?,NULL,'tidak_cocok',?)")
                ->execute([(int) $_SESSION['user_id'], $lastFour]);
            $tidakDitemukan = true;
            $pesan = 'Data tidak ditemukan. Periksa ejaan nama, kode anggota, atau NIK yang dimasukkan.';
        }
    } catch (Throwable $e) {
        $pesan = $e->getMessage();
        $hasil = [];
    }
}

if ($hasil) {
    $idsAnggota = array_map('intval', array_column($hasil, 'id'));
    $fotoMap = fotoNasabahAnggotaMap($db, $idsAnggota);

    $pinjamanQ = $db->prepare("SELECT p.id,p.anggota_id,p.kode_pinjaman,p.status,p.jumlah_pinjaman,p.sisa_pokok,p.total_pinjaman,p.tanggal_pencairan,p.jatuh_tempo,p.frekuensi,
            COUNT(a.id) AS total_angsuran,
            COALESCE(SUM(CASE WHEN a.status='lunas' OR a.jumlah_terbayar>=a.jumlah_angsuran-0.005 THEN 1 ELSE 0 END),0) AS angsuran_terbayar,
            COALESCE(SUM(CASE WHEN a.status<>'lunas' AND a.jumlah_terbayar<a.jumlah_angsuran-0.005 THEN GREATEST(a.jumlah_angsuran-a.jumlah_terbayar,0) ELSE 0 END),0) AS sisa_angsuran,
            COALESCE(SUM(CASE WHEN a.status<>'lunas' AND a.jumlah_terbayar<a.jumlah_angsuran-0.005 AND a.tanggal_jatuh_tempo<CURDATE() THEN GREATEST(a.jumlah_angsuran-a.jumlah_terbayar,0) ELSE 0 END),0) AS total_tunggakan,
            (SELECT ax.angsuran_ke FROM angsuran ax WHERE ax.pinjaman_id=p.id AND ax.status<>'lunas' AND ax.jumlah_terbayar<ax.jumlah_angsuran-0.005 ORDER BY ax.tanggal_jatuh_tempo,ax.angsuran_ke LIMIT 1) AS berikutnya_ke,
            (SELECT ax.tanggal_jatuh_tempo FROM angsuran ax WHERE ax.pinjaman_id=p.id AND ax.status<>'lunas' AND ax.jumlah_terbayar<ax.jumlah_angsuran-0.005 ORDER BY ax.tanggal_jatuh_tempo,ax.angsuran_ke LIMIT 1) AS berikutnya_tempo,
            (SELECT GREATEST(ax.jumlah_angsuran-ax.jumlah_terbayar,0) FROM angsuran ax WHERE ax.pinjaman_id=p.id AND ax.status<>'lunas' AND ax.jumlah_terbayar<ax.jumlah_angsuran-0.005 ORDER BY ax.tanggal_jatuh_tempo,ax.angsuran_ke LIMIT 1) AS berikutnya_nominal
        FROM pinjaman p LEFT JOIN angsuran a ON a.pinjaman_id=p.id
        WHERE p.anggota_id=?
        GROUP BY p.id,p.anggota_id,p.kode_pinjaman,p.status,p.jumlah_pinjaman,p.sisa_pokok,p.total_pinjaman,p.tanggal_pencairan,p.jatuh_tempo,p.frekuensi
        ORDER BY p.id DESC LIMIT 30");
    $jadwalQ = $db->prepare("SELECT angsuran_ke,tanggal_jatuh_tempo,jumlah_angsuran,jumlah_terbayar,tanggal_bayar,status
        FROM angsuran WHERE pinjaman_id=? ORDER BY angsuran_ke");

    foreach ($hasil as &$anggota) {
        $pinjamanQ->execute([(int) $anggota['id']]);
        $pinjamanPerAnggota[(int) $anggota['id']] = $pinjamanQ->fetchAll(PDO::FETCH_ASSOC);
        foreach ($pinjamanPerAnggota[(int) $anggota['id']] as $pinjaman) {
            $jadwalQ->execute([(int) $pinjaman['id']]);
            $jadwalPerPinjaman[(int) $pinjaman['id']] = $jadwalQ->fetchAll(PDO::FETCH_ASSOC);
        }
    }
    unset($anggota);
}

$formatUang = static fn($nilai): string => 'Rp ' . number_format((float) $nilai, 0, ',', '.');
$inisial = static function (string $nama): string {
    $bagian = preg_split('/\s+/u', trim($nama), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $awal = '';
    foreach (array_slice($bagian, 0, 2) as $kata) $awal .= mb_strtoupper(mb_substr($kata, 0, 1));
    return $awal ?: '?';
};
$labelStatus = static function (string $status): string {
    return match ($status) {
        'aktif' => 'Aktif', 'macet' => 'Macet', 'lunas' => 'Lunas',
        default => ucwords(str_replace('_', ' ', $status ?: 'Tidak diketahui')),
    };
};
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Pencocokan Identitas</title>
    <?php $uiAssetPrefix = '../'; include __DIR__ . '/../includes/layout/assets.php'; ?>
    <link rel="stylesheet" href="../assets/css/lookup-internal.css?v=1">
</head>
<body>
<?php include __DIR__ . '/../includes/layout/shell_start.php'; ?>
<main class="ui-tx-page ui-lookup-page">
    <header class="ui-lookup-hero">
        <div class="ui-lookup-brand-icon"><i class="ti ti-id-badge-2" aria-hidden="true"></i></div>
        <div>
            <p class="ui-lookup-eyebrow"><?= htmlspecialchars($profilKoperasiLookup['nama'] ?? APP_NAME, ENT_QUOTES, 'UTF-8') ?></p>
            <h1>Sistem Cek Nasabah</h1>
            <p class="ui-lookup-subtitle">Pencocokan identitas dan status pinjaman dari data internal koperasi.</p>
        </div>
        <span class="ui-lookup-live"><i></i> Data internal</span>
    </header>

    <section class="ui-lookup-search-wrap" aria-label="Pencarian anggota">
        <form method="post" class="ui-lookup-search" autocomplete="off">
            <?= layananToken() ?>
            <label class="visually-hidden" for="lookupQuery">Nama, nomor anggota, atau NIK</label>
            <i class="ti ti-search" aria-hidden="true"></i>
            <input id="lookupQuery" name="q" type="search" maxlength="160" required value="<?= htmlspecialchars($queryAman, ENT_QUOTES, 'UTF-8') ?>" placeholder="Cari nama, nomor anggota, atau NIK 16 digit">
            <button type="submit"><i class="ti ti-search me-1" aria-hidden="true"></i>Cari</button>
        </form>
        <div class="ui-lookup-search-hint"><i class="ti ti-lock-check" aria-hidden="true"></i> Pencarian dicatat untuk keamanan. NIK penuh tidak disimpan dan hanya ditampilkan tersamarkan.</div>
    </section>

    <?php if ($pesan !== ''): ?>
        <div class="ui-lookup-alert <?= $hasil ? 'is-success' : ($limitTercapai ? 'is-warning' : 'is-danger') ?>" role="status">
            <span class="ui-lookup-alert-icon"><i class="ti <?= $hasil ? 'ti-circle-check' : ($limitTercapai ? 'ti-clock' : 'ti-alert-circle') ?>" aria-hidden="true"></i></span>
            <div><strong><?= $hasil ? 'Pencocokan selesai' : ($limitTercapai ? 'Batas pencarian sementara' : 'Data belum cocok') ?></strong><p><?= htmlspecialchars($pesan, ENT_QUOTES, 'UTF-8') ?></p></div>
        </div>
    <?php endif; ?>

    <?php if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$limitTercapai && $pesan === '' && $hasil): ?>
        <div class="ui-lookup-result-heading">
            <div><span class="ui-lookup-kicker">Hasil pencocokan</span><h2><?= count($hasil) ?> data anggota ditemukan</h2></div>
            <span class="ui-lookup-query-chip"><i class="ti ti-check" aria-hidden="true"></i> <?= htmlspecialchars($queryAman, ENT_QUOTES, 'UTF-8') ?></span>
        </div>

        <?php foreach ($hasil as $index => $anggota):
            $idAnggota = (int) $anggota['id'];
            $pinjamanAnggota = $pinjamanPerAnggota[$idAnggota] ?? [];
            $foto = (string) ($fotoMap[$idAnggota] ?? '');
            $fotoValid = $foto !== '' && fotoFileAda($foto);
        ?>
            <article class="ui-lookup-member">
                <div class="ui-lookup-member-head">
                    <span class="ui-lookup-member-index">Nasabah <?= (int) $index + 1 ?></span>
                    <span class="ui-lookup-member-status <?= ($anggota['status'] ?? '') === 'aktif' ? 'is-active' : 'is-muted' ?>"><i class="ti ti-circle-check" aria-hidden="true"></i><?= htmlspecialchars($labelStatus((string) ($anggota['status'] ?? '')), ENT_QUOTES, 'UTF-8') ?></span>
                    <div class="ui-lookup-member-identity">
                        <span class="ui-lookup-photo">
                            <?php if ($fotoValid): ?>
                                <img src="<?= htmlspecialchars(urlFoto($foto), ENT_QUOTES, 'UTF-8') ?>" alt="Foto <?= htmlspecialchars($anggota['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?>" loading="lazy" onerror="this.remove();this.parentElement.classList.add('is-placeholder');this.parentElement.textContent=<?= htmlspecialchars(json_encode($inisial((string) $anggota['nama_lengkap']), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">
                            <?php else: ?>
                                <span><?= htmlspecialchars($inisial((string) $anggota['nama_lengkap']), ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endif; ?>
                        </span>
                        <div class="ui-lookup-member-name"><h3><?= htmlspecialchars($anggota['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?></h3><p>No. Anggota: <strong><?= htmlspecialchars($anggota['kode_anggota'] ?: '—', ENT_QUOTES, 'UTF-8') ?></strong><?php if ($isNik): ?> <span class="ui-lookup-nik">· NIK <?= htmlspecialchars($queryAman, ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?></p></div>
                    </div>
                    <div class="ui-lookup-member-contact"><span><i class="ti ti-phone" aria-hidden="true"></i><?= htmlspecialchars($anggota['telepon'] ?: 'Nomor telepon belum tersedia', ENT_QUOTES, 'UTF-8') ?></span><span><i class="ti ti-calendar-event" aria-hidden="true"></i>Bergabung <?= !empty($anggota['tanggal_daftar']) ? htmlspecialchars(formatTanggalUi($anggota['tanggal_daftar']), ENT_QUOTES, 'UTF-8') : '—' ?></span></div>
                </div>

                <div class="ui-lookup-loans">
                    <?php if (!$pinjamanAnggota): ?>
                        <div class="ui-lookup-empty-loan"><i class="ti ti-info-circle" aria-hidden="true"></i><div><strong>Belum ada riwayat pinjaman</strong><span>Data identitas anggota cocok, tetapi belum ada pinjaman yang tercatat.</span></div></div>
                    <?php else: foreach ($pinjamanAnggota as $pinjaman):
                        $idPinjaman = (int) $pinjaman['id'];
                        $total = (int) $pinjaman['total_angsuran'];
                        $terbayar = (int) $pinjaman['angsuran_terbayar'];
                        $persen = $total > 0 ? min(100, (int) round($terbayar * 100 / $total)) : 0;
                        $lunas = ($pinjaman['status'] ?? '') === 'lunas' || ($total > 0 && $terbayar >= $total);
                        $macet = ($pinjaman['status'] ?? '') === 'macet';
                    ?>
                        <section class="ui-lookup-loan <?= $lunas ? 'is-paid' : ($macet ? 'is-overdue' : '') ?>">
                            <div class="ui-lookup-loan-top"><div><span class="ui-lookup-loan-label">Pinjaman <?= htmlspecialchars($pinjaman['kode_pinjaman'], ENT_QUOTES, 'UTF-8') ?></span><strong><?= $formatUang($pinjaman['jumlah_pinjaman']) ?> <small>· <?= htmlspecialchars($pinjaman['frekuensi'] ?: 'angsuran', ENT_QUOTES, 'UTF-8') ?></small></strong></div><span class="ui-lookup-loan-badge <?= $lunas ? 'is-paid' : ($macet ? 'is-overdue' : 'is-active') ?>"><?= $lunas ? 'Lunas' : ($macet ? 'Perlu perhatian' : 'Masih ada angsuran') ?></span></div>
                            <div class="ui-lookup-progress" role="progressbar" aria-label="Progres pembayaran" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $persen ?>"><span style="width:<?= $persen ?>%"></span></div>
                            <div class="ui-lookup-progress-caption">Terbayar <?= $terbayar ?> dari <?= $total ?> angsuran (<?= $persen ?>%)</div>
                            <div class="ui-lookup-facts">
                                <div><span>Angsuran berikutnya</span><strong><?= $lunas ? ($total . ' dari ' . $total . ' · Selesai') : (!empty($pinjaman['berikutnya_ke']) ? (int) $pinjaman['berikutnya_ke'] . ' dari ' . $total : '—') ?></strong></div>
                                <div><span>Jatuh tempo berikutnya</span><strong class="<?= !$lunas && !empty($pinjaman['berikutnya_tempo']) && $pinjaman['berikutnya_tempo'] < date('Y-m-d') ? 'is-late' : '' ?>"><?= !$lunas && !empty($pinjaman['berikutnya_tempo']) ? htmlspecialchars(formatTanggalUi($pinjaman['berikutnya_tempo']), ENT_QUOTES, 'UTF-8') : '— Tidak ada —' ?></strong></div>
                                <div><span>Nominal angsuran berikutnya</span><strong><?= !$lunas && $pinjaman['berikutnya_nominal'] !== null ? $formatUang($pinjaman['berikutnya_nominal']) : 'Rp 0' ?></strong></div>
                                <div><span>Total tunggakan</span><strong class="<?= (float) $pinjaman['total_tunggakan'] > 0 ? 'is-late' : '' ?>"><?= $formatUang($pinjaman['total_tunggakan']) ?> · <?= (float) $pinjaman['total_tunggakan'] > 0 ? 'Perlu dibayar' : 'Lancar' ?></strong></div>
                                <div><span>Sisa angsuran</span><strong><?= $formatUang($pinjaman['sisa_angsuran']) ?></strong></div>
                                <div><span>Status pinjaman</span><strong><?= htmlspecialchars($labelStatus((string) $pinjaman['status']), ENT_QUOTES, 'UTF-8') ?></strong></div>
                            </div>
                            <button type="button" class="ui-lookup-detail-button" data-bs-toggle="modal" data-bs-target="#lookupLoan<?= $idPinjaman ?>"><i class="ti ti-eye" aria-hidden="true"></i>Lihat detail pinjaman dan jadwal angsuran</button>
                        </section>

                        <div class="modal fade ui-lookup-modal" id="lookupLoan<?= $idPinjaman ?>" tabindex="-1" aria-labelledby="lookupLoanTitle<?= $idPinjaman ?>" aria-hidden="true">
                            <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
                                <div class="modal-header"><div><span class="ui-lookup-kicker">Informasi lengkap nasabah</span><h2 class="modal-title" id="lookupLoanTitle<?= $idPinjaman ?>"><?= htmlspecialchars($anggota['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?></h2><p><?= htmlspecialchars($pinjaman['kode_pinjaman'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($labelStatus((string) $pinjaman['status']), ENT_QUOTES, 'UTF-8') ?></p></div><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
                                <div class="modal-body">
                                    <div class="ui-lookup-modal-profile">
                                        <div class="ui-lookup-photo ui-lookup-photo-large"><?php if ($fotoValid): ?><img src="<?= htmlspecialchars(urlFoto($foto), ENT_QUOTES, 'UTF-8') ?>" alt="Foto <?= htmlspecialchars($anggota['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?>"><?php else: ?><span><?= htmlspecialchars($inisial((string) $anggota['nama_lengkap']), ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?></div>
                                        <div><span>Anggota <?= htmlspecialchars($anggota['kode_anggota'] ?: '—', ENT_QUOTES, 'UTF-8') ?></span><strong><?= htmlspecialchars($anggota['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?></strong><small><?= htmlspecialchars($anggota['telepon'] ?: 'Nomor telepon belum tersedia', ENT_QUOTES, 'UTF-8') ?></small></div>
                                        <span class="ui-lookup-loan-badge <?= $lunas ? 'is-paid' : ($macet ? 'is-overdue' : 'is-active') ?>"><?= $lunas ? 'Lunas' : ($macet ? 'Perlu perhatian' : 'Masih ada angsuran') ?></span>
                                    </div>
                                    <div class="ui-lookup-modal-grid">
                                        <section><h3><i class="ti ti-id" aria-hidden="true"></i> Informasi pribadi</h3><dl>
                                            <div><dt>Nama lengkap</dt><dd><?= htmlspecialchars($anggota['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                                            <div><dt>Tempat/tanggal lahir</dt><dd><?= htmlspecialchars(trim(($anggota['tempat_lahir'] ?? '') . ' · ' . ($anggota['tanggal_lahir'] ?? ''), ' ·'), ENT_QUOTES, 'UTF-8') ?: '—' ?></dd></div>
                                            <div><dt>Pekerjaan</dt><dd><?= htmlspecialchars($anggota['pekerjaan'] ?: '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                                            <div><dt>Jenis kelamin</dt><dd><?= htmlspecialchars($anggota['jenis_kelamin'] ?: '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                                            <div><dt>Alamat</dt><dd><?= htmlspecialchars($anggota['alamat'] ?: '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                                        </dl></section>
                                        <section><h3><i class="ti ti-chart-bar" aria-hidden="true"></i> Informasi angsuran</h3><dl>
                                            <div><dt>Jumlah pinjaman</dt><dd><?= $formatUang($pinjaman['jumlah_pinjaman']) ?></dd></div>
                                            <div><dt>Tanggal pencairan</dt><dd><?= !empty($pinjaman['tanggal_pencairan']) ? htmlspecialchars(formatTanggalUi($pinjaman['tanggal_pencairan']), ENT_QUOTES, 'UTF-8') : '—' ?></dd></div>
                                            <div><dt>Progres pembayaran</dt><dd><?= $terbayar ?> dari <?= $total ?> angsuran (<?= $persen ?>%)</dd></div>
                                            <div><dt>Sisa pokok</dt><dd><?= $formatUang($pinjaman['sisa_pokok']) ?></dd></div>
                                            <div><dt>Total tunggakan</dt><dd><?= $formatUang($pinjaman['total_tunggakan']) ?></dd></div>
                                        </dl></section>
                                    </div>
                                    <section class="ui-lookup-schedule"><div class="ui-lookup-schedule-title"><h3><i class="ti ti-calendar-dollar" aria-hidden="true"></i> Jadwal angsuran</h3><span><?= $total ?> angsuran</span></div>
                                        <?php $jadwal = $jadwalPerPinjaman[$idPinjaman] ?? []; if (!$jadwal): ?><p class="ui-lookup-schedule-empty">Jadwal angsuran belum tersedia.</p><?php else: ?>
                                            <div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>Ke</th><th>Jatuh tempo</th><th>Tagihan</th><th>Terbayar</th><th>Tanggal bayar</th><th>Status</th></tr></thead><tbody>
                                                <?php foreach ($jadwal as $baris): $barisLunas = $baris['status'] === 'lunas' || (float) $baris['jumlah_terbayar'] >= (float) $baris['jumlah_angsuran'] - 0.005; ?>
                                                    <tr><td><?= (int) $baris['angsuran_ke'] ?></td><td><?= htmlspecialchars(formatTanggalUi($baris['tanggal_jatuh_tempo']), ENT_QUOTES, 'UTF-8') ?></td><td><?= $formatUang($baris['jumlah_angsuran']) ?></td><td><?= $formatUang($baris['jumlah_terbayar']) ?></td><td><?= !empty($baris['tanggal_bayar']) ? htmlspecialchars(formatTanggalUi($baris['tanggal_bayar']), ENT_QUOTES, 'UTF-8') : '—' ?></td><td><span class="ui-lookup-schedule-status <?= $barisLunas ? 'is-paid' : 'is-unpaid' ?>"><?= $barisLunas ? 'Lunas' : 'Belum lunas' ?></span></td></tr>
                                                <?php endforeach; ?>
                                            </tbody></table></div>
                                        <?php endif; ?>
                                    </section>
                                </div>
                                <div class="modal-footer"><span><i class="ti ti-shield-check" aria-hidden="true"></i> Informasi ditampilkan dari data internal koperasi.</span><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Tutup</button></div>
                            </div></div>
                        </div>
                    <?php endforeach; endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    <?php elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $tidakDitemukan): ?>
        <section class="ui-lookup-not-found">
            <span class="ui-lookup-not-found-icon"><i class="ti ti-user-question" aria-hidden="true"></i></span>
            <span class="ui-lookup-kicker">Hasil pencarian</span>
            <h2>Data tidak ditemukan</h2>
            <p><?= htmlspecialchars($queryAman, ENT_QUOTES, 'UTF-8') ?> belum cocok dengan data anggota koperasi. Periksa kembali nama, kode anggota, atau NIK.</p>
            <div class="ui-lookup-checks">
                <h3>Hasil pengecekan sistem</h3>
                <div><i class="ti ti-x" aria-hidden="true"></i><span>Data anggota</span><strong>Tidak ditemukan berdasarkan pencarian ini</strong></div>
                <div><i class="ti ti-info-circle" aria-hidden="true"></i><span>Riwayat pinjaman</span><strong>Belum dapat dipastikan sebelum identitas ditemukan</strong></div>
                <div><i class="ti ti-info-circle" aria-hidden="true"></i><span>Riwayat simpanan</span><strong>Belum dapat dipastikan sebelum identitas ditemukan</strong></div>
            </div>
            <div class="ui-lookup-help"><strong>Langkah berikutnya</strong><span>Periksa ejaan nama atau masukkan nomor anggota/NIK yang benar. Jika nasabah merasa sudah terdaftar, minta Admin memeriksa data identitas secara manual.</span></div>
        </section>
    <?php endif; ?>

    <footer class="ui-lookup-footer"><i class="ti ti-shield-lock" aria-hidden="true"></i> Data pribadi hanya digunakan untuk verifikasi internal. Pencarian dibatasi 10 kali per petugas dalam 15 menit.</footer>
</main>
<?php include __DIR__ . '/../includes/layout/shell_end.php'; ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.ui-lookup-modal').forEach(function (modal) {
        if (modal.parentElement !== document.body) document.body.appendChild(modal);
    });
});
</script>
</body>
</html>
