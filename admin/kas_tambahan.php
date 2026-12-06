<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/layanan_helper.php';
require_once __DIR__ . '/../includes/cutoff_harian_helper.php';

if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    exit('Halaman ini khusus Admin.');
}

$error = '';
$success = '';
$tanggal = (string)($_POST['tanggal'] ?? date('Y-m-d'));
$nominal = (string)($_POST['nominal'] ?? '');
$catatan = trim((string)($_POST['catatan'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        layananValidasiToken();
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $tanggal);
        if (!$parsed || $parsed->format('Y-m-d') !== $tanggal) {
            throw new RuntimeException('Tanggal transaksi tidak valid.');
        }
        $amount = filter_var($nominal, FILTER_VALIDATE_INT);
        if ($amount === false || $amount < 1) {
            throw new RuntimeException('Nominal tambahan harus lebih dari Rp0 dan berupa angka bulat.');
        }
        if (mb_strlen($catatan) < 5 || mb_strlen($catatan) > 250) {
            throw new RuntimeException('Catatan wajib diisi 5–250 karakter.');
        }

        $db->beginTransaction();
        $db->query('SELECT id FROM koperasi WHERE id=1 FOR UPDATE')->fetchColumn();

        $latest = $db->query('SELECT id, saldo_sesudah, tanggal FROM kas ORDER BY id DESC LIMIT 1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
        if ($latest && $tanggal < substr((string)$latest['tanggal'], 0, 10)) {
            throw new RuntimeException('Tanggal tambahan tidak boleh lebih lama dari transaksi kas terakhir (' . substr((string)$latest['tanggal'], 0, 10) . ').');
        }
        if ($db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='teller_cutoff_harian'")->fetchColumn()) {
            $approved = $db->prepare("SELECT COUNT(*) FROM teller_cutoff_harian WHERE tanggal=? AND status='diterima'");
            $approved->execute([$tanggal]);
            if ((int)$approved->fetchColumn() > 0) {
                throw new RuntimeException('Tanggal tersebut sudah Cut Off dan disetujui Admin, sehingga kasnya terkunci. Catat tambahan dana pada tanggal operasional berikutnya.');
            }
        }

        if ($latest) {
            $before = (float)$latest['saldo_sesudah'];
        } else {
            $before = cutoffHarianSaldoAwal($db, $tanggal);
            if ($before === null) $before = 0.0;
        }
        $description = 'Setoran modal tambahan - ' . $catatan . ' (dicatat Admin #' . (int)$_SESSION['user_id'] . ')';
        $insert = $db->prepare("INSERT INTO kas (transaksi_id, jenis, jumlah, saldo_sebelum, saldo_sesudah, keterangan, tanggal) VALUES (0, 'masuk', ?, ?, ?, ?, ?)");
        $insert->execute([$amount, $before, $before + $amount, $description, $tanggal . ' ' . date('H:i:s')]);
        $db->commit();

        $success = 'Tambahan kas sebesar Rp ' . number_format($amount, 0, ',', '.') . ' berhasil dicatat. Saldo kas menjadi Rp ' . number_format($before + $amount, 0, ',', '.') . '.';
        $nominal = '';
        $catatan = '';
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $error = $e->getMessage();
    }
}

$last = $db->query('SELECT saldo_sesudah, tanggal FROM kas ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$saldoTercatat = $last ? (float)$last['saldo_sesudah'] : (float)(cutoffHarianSaldoAwal($db, $tanggal) ?? 0);
$pageTitle = 'Kas Tambahan';
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kas Tambahan</title>
    <?php $uiAssetPrefix='../'; include __DIR__ . '/../includes/layout/assets.php'; ?>
</head>
<body>
<?php include __DIR__ . '/../includes/layout/shell_start.php'; ?>
<div class="ui-tx-page">
    <header class="ui-dash-header">
        <div class="ui-dash-header-icon"><i class="ti ti-cash-banknote"></i></div>
        <div class="ui-dash-header-copy">
            <p class="ui-dash-eyebrow mb-0">Kas · Admin</p>
            <h1 class="ui-dash-title">Kas Tambahan</h1>
            <p class="ui-dash-meta mb-0">Catat dana tunai tambahan/modal yang benar-benar masuk ke laci kas.</p>
        </div>
    </header>

    <?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($success !== ''): ?><div class="alert alert-success" role="status"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

    <div class="row g-3">
        <div class="col-12 col-xl-4">
            <section class="card h-100"><div class="card-body">
                <div class="text-muted">Saldo kas tercatat saat ini</div>
                <div class="h2 mt-2 mb-1">Rp <?= number_format($saldoTercatat, 0, ',', '.') ?></div>
                <?php if ($last): ?><div class="small text-muted">Mutasi terakhir: <?= htmlspecialchars((string)$last['tanggal'], ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
                <hr>
                <p class="small text-muted mb-0">Saldo awal tetap Rp7.000.000 sebagai patokan. Dana tambahan dicatat sebagai mutasi kas masuk dan ikut perhitungan Cut Off pada tanggal transaksi.</p>
            </div></section>
        </div>
        <div class="col-12 col-xl-8">
            <section class="card"><div class="card-header"><h2 class="h3 card-title mb-0">Input Dana Tambahan</h2></div>
                <form method="post" class="card-body">
                    <?= layananToken() ?>
                    <div class="row g-3">
                        <div class="col-md-6"><label for="tanggal" class="form-label">Tanggal dana diterima</label><input type="date" class="form-control" id="tanggal" name="tanggal" value="<?= htmlspecialchars($tanggal, ENT_QUOTES, 'UTF-8') ?>" required></div>
                        <div class="col-md-6"><label for="nominal" class="form-label">Nominal</label><div class="input-group"><span class="input-group-text">Rp</span><input type="number" min="1" step="1" class="form-control" id="nominal" name="nominal" value="<?= htmlspecialchars($nominal, ENT_QUOTES, 'UTF-8') ?>" placeholder="Contoh: 5000000" required></div></div>
                        <div class="col-12"><label for="catatan" class="form-label">Catatan sumber dana</label><textarea class="form-control" id="catatan" name="catatan" rows="3" minlength="5" maxlength="250" placeholder="Contoh: tambahan modal untuk pencairan pinjaman" required><?= htmlspecialchars($catatan, ENT_QUOTES, 'UTF-8') ?></textarea></div>
                    </div>
                    <div class="alert alert-info mt-3 mb-3">Masukkan hanya uang yang benar-benar sudah tersedia secara fisik. Jangan mengubah transaksi angsuran untuk menutup kekurangan kas.</div>
                    <div class="d-flex flex-wrap gap-2"><button type="submit" class="btn btn-primary"><i class="ti ti-device-floppy me-1"></i>Simpan Tambahan Kas</button><a href="laporan_kas.php" class="btn btn-outline-secondary">Lihat riwayat kas</a></div>
                </form>
            </section>
        </div>
    </div>
</div>
<?php include __DIR__ . '/../includes/layout/shell_end.php'; ?>
</body>
</html>
