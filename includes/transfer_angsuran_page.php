<?php
require_once __DIR__ . '/auth.php';
if (!isAdmin() && !isTeller()) {
    http_response_code(403);
    exit('Akses ditolak.');
}
require_once __DIR__ . '/pembaruan_helper.php';
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        layananValidasiToken();
        $id = (int) ($_POST['id'] ?? 0);
        $db->beginTransaction();
        if (isset($_POST['batalkan_fifo'])) {
            batalkanPembayaranFIFO($db, $id, (int) $_SESSION['user_id'], (string) ($_POST['catatan'] ?? ''));
            $db->commit();
            $_SESSION['success'] = 'Pembayaran FIFO dibatalkan dan kas, angsuran, serta pokok dipulihkan.';
            header('Location: transfer_angsuran.php');
            exit;
        }

        $q = $db->prepare("SELECT * FROM pembayaran_angsuran WHERE id = ? AND metode = 'transfer' AND jenis = 'anggota' AND status = 'menunggu' FOR UPDATE");
        $q->execute([$id]);
        $pembayaran = $q->fetch(PDO::FETCH_ASSOC);
        if (!$pembayaran) {
            throw new RuntimeException('Transfer tidak ditemukan atau sudah diproses.');
        }
        if (isset($_POST['terima'])) {
            $hasil = terapkanPembayaranAngsuran($db, (int) $pembayaran['pinjaman_id'], (float) $pembayaran['jumlah'], (int) $_SESSION['user_id'], 'transfer', 'anggota', $id);
            $_SESSION['success'] = 'Transfer diterima dan dialokasikan ke angsuran tertua. Kode kwitansi: ' . $hasil['pembayaran_id'] . '. Sisa pinjaman sudah diperbarui.';
        } else {
            $catatan = trim((string) ($_POST['catatan'] ?? ''));
            if (mb_strlen($catatan) > 2000) {
                throw new InvalidArgumentException('Catatan terlalu panjang.');
            }
            $db->prepare("UPDATE pembayaran_angsuran SET status = 'ditolak', diverifikasi_oleh = ?, diverifikasi_pada = NOW(), catatan = ? WHERE id = ?")
                ->execute([(int) $_SESSION['user_id'], $catatan ?: 'Bukti/referensi tidak dapat diverifikasi.', $id]);
            $_SESSION['success'] = 'Transfer ditolak; tidak ada perubahan kas atau angsuran.';
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $_SESSION['error'] = $e->getMessage();
    }
    header('Location: transfer_angsuran.php');
    exit;
}

$rows = $db->query("SELECT b.*, p.kode_pinjaman, a.nama_lengkap FROM pembayaran_angsuran b JOIN pinjaman p ON p.id = b.pinjaman_id JOIN anggota a ON a.id = b.anggota_id WHERE b.jenis = 'anggota' AND b.metode = 'transfer' AND b.status = 'menunggu' ORDER BY b.dibuat_pada")
    ->fetchAll(PDO::FETCH_ASSOC);
$diterima = $db->query("SELECT b.*, p.kode_pinjaman, a.nama_lengkap FROM pembayaran_angsuran b JOIN pinjaman p ON p.id = b.pinjaman_id JOIN anggota a ON a.id = b.anggota_id WHERE b.jenis = 'anggota' AND b.metode = 'transfer' AND b.status = 'diterima' AND b.transaksi_id IS NOT NULL ORDER BY b.id DESC LIMIT 100")
    ->fetchAll(PDO::FETCH_ASSOC);
$totalMenunggu = array_sum(array_map(static fn(array $r): float => (float) $r['jumlah'], $rows));
?>
<!doctype html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Verifikasi Transfer Angsuran</title>
    <?php $uiAssetPrefix = '../';
    include __DIR__ . '/layout/assets.php'; ?>
    <style>
        .tf-admin {
            --ta-green: #07432a;
            --ta-ink: #172a21;
            --ta-muted: #64746b;
            color: var(--ta-ink);
            max-width: 1500px;
            margin: 0 auto 32px
        }

        .tf-admin-hero {
            position: relative;
            overflow: hidden;
            display: flex;
            align-items: center;
            gap: 16px;
            padding: clamp(18px, 3vw, 28px);
            border-radius: 20px;
            background: linear-gradient(120deg, #063b27, #07432a 66%, #0c6542);
            color: white;
            box-shadow: 0 14px 32px #07432a20
        }

        .tf-admin-hero:after {
            content: "";
            position: absolute;
            width: 200px;
            height: 200px;
            right: -60px;
            top: -110px;
            border: 1px solid #ffffff30;
            border-radius: 50%;
            box-shadow: 0 0 0 25px #ffffff0b, 0 0 0 52px #ffffff07
        }

        .tf-admin-icon {
            display: grid;
            place-items: center;
            flex: 0 0 52px;
            width: 52px;
            height: 52px;
            border: 1px solid #ffffff35;
            border-radius: 16px;
            background: #ffffff15;
            font-size: 25px
        }

        .tf-admin-hero h1 {
            font-size: clamp(1.2rem, 2.4vw, 1.7rem);
            font-weight: 800;
            margin: 0
        }

        .tf-admin-hero p {
            color: #d8e8df;
            margin: 5px 0 0
        }

        .tf-admin-hero-copy {
            position: relative;
            z-index: 1;
            min-width: 0
        }

        .tf-admin-kpis {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 12px;
            margin: 16px 0
        }

        .tf-admin-kpi {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 0;
            padding: 15px 17px;
            border: 1px solid #e1e9e4;
            border-radius: 16px;
            background: #fff;
            box-shadow: 0 5px 18px #173c2a08
        }

        .tf-admin-kpi-icon {
            display: grid;
            place-items: center;
            flex: 0 0 42px;
            width: 42px;
            height: 42px;
            border-radius: 13px;
            background: #eaf4ed;
            color: var(--ta-green);
            font-size: 20px
        }

        .tf-admin-kpi-label {
            display: block;
            color: var(--ta-muted);
            font-size: .8rem
        }

        .tf-admin-kpi strong {
            display: block;
            font-size: 1.1rem;
            font-variant-numeric: tabular-nums
        }

        .tf-admin-panel {
            overflow: hidden;
            border: 1px solid #e0e8e3;
            border-radius: 18px;
            background: white;
            box-shadow: 0 8px 26px #173c2a0b
        }

        .tf-admin-panel-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            padding: 16px 19px;
            border-bottom: 1px solid #e8eeea
        }

        .tf-admin-panel-title {
            display: flex;
            align-items: center;
            gap: 9px;
            margin: 0;
            font-size: 1.05rem;
            font-weight: 800
        }

        .tf-admin-panel-title i {
            color: var(--ta-green);
            font-size: 1.2rem
        }

        .tf-admin-count {
            display: inline-flex;
            padding: 5px 10px;
            border-radius: 20px;
            background: #fff4c7;
            color: #6d5800;
            font-size: .78rem;
            font-weight: 800
        }

        .tf-admin-search {
            position: relative;
            width: min(100%, 320px)
        }

        .tf-admin-search i {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: #718078
        }

        .tf-admin-search input {
            padding-left: 36px;
            border-radius: 10px;
            border-color: #dce5df;
            min-height: 40px
        }

        .tf-admin-table-wrap {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            overscroll-behavior-inline: contain
        }

        .tf-admin-table {
            width: 100%;
            min-width: 980px;
            margin: 0
        }

        .tf-admin-table thead th {
            padding: 12px 14px;
            background: #f7faf8;
            color: #617168;
            font-size: .73rem;
            letter-spacing: .045em;
            text-transform: uppercase;
            white-space: nowrap;
            border-bottom: 1px solid #e5ece7
        }

        .tf-admin-table tbody td {
            padding: 14px;
            vertical-align: middle;
            border-color: #edf1ee
        }

        .tf-admin-table tbody tr:hover {
            background: #fbfdfb
        }

        .tf-admin-name {
            display: block;
            font-weight: 750
        }

        .tf-admin-sub {
            display: block;
            margin-top: 3px;
            color: var(--ta-muted);
            font-size: .8rem
        }

        .tf-admin-code {
            display: inline-flex;
            padding: 4px 8px;
            border-radius: 8px;
            background: #f0f4f1;
            color: #34473b;
            font-size: .8rem;
            font-weight: 700
        }

        .tf-admin-amount {
            font-weight: 800;
            white-space: nowrap;
            font-variant-numeric: tabular-nums
        }

        .tf-admin-ref {
            max-width: 220px;
            overflow-wrap: anywhere;
            color: #43554b;
            font-size: .86rem
        }

        .tf-admin-date {
            white-space: nowrap;
            color: #56675e;
            font-size: .82rem
        }

        .tf-admin-actions {
            display: flex;
            align-items: center;
            gap: 7px
        }

        .tf-admin-actions form {
            margin: 0
        }

        .tf-admin-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            min-height: 38px;
            border-radius: 10px;
            font-weight: 750;
            white-space: nowrap
        }

        .tf-admin-proof {
            border: 0;
            background: #eaf4ed;
            color: var(--ta-green)
        }

        .tf-admin-proof:hover {
            background: #dcece1;
            color: #063b27
        }

        .tf-admin-empty {
            padding: 38px 20px;
            text-align: center;
            color: var(--ta-muted)
        }

        .tf-admin-empty i {
            display: block;
            margin-bottom: 8px;
            font-size: 2rem;
            color: #96a79c
        }

        .tf-admin-empty strong {
            display: block;
            color: #304137
        }

        .tf-admin-empty p {
            margin: 4px 0 0
        }

        .tf-admin-history {
            margin-top: 20px
        }

        .tf-admin-history .tf-admin-table {
            min-width: 900px
        }

        .tf-admin-cancel {
            display: flex;
            align-items: center;
            gap: 7px;
            min-width: 310px
        }

        .tf-admin-cancel input {
            min-width: 150px;
            border-radius: 9px
        }

        .tf-proof-modal .modal-dialog {
            width: calc(100% - 1.5rem);
            max-width: 960px;
            margin: .75rem auto
        }

        .tf-proof-modal .modal-content {
            max-height: calc(100dvh - 1.5rem);
            overflow: hidden;
            border: 0;
            border-radius: 18px
        }

        .tf-proof-modal .modal-header {
            flex: 0 0 auto;
            background: #f6faf7;
            border-bottom: 1px solid #e8efea
        }

        .tf-proof-modal .modal-body {
            min-height: 0;
            overflow: auto;
            padding: 0
        }

        .tf-proof-stage {
            display: grid;
            place-items: center;
            min-height: 120px;
            max-height: calc(100dvh - 190px);
            overflow: auto;
            background: #101814;
            padding: 12px
        }

        .tf-proof-stage img {
            display: block;
            max-width: 100%;
            max-height: calc(100dvh - 220px);
            object-fit: contain;
            border-radius: 8px
        }

        .tf-proof-modal .modal-footer {
            flex: 0 0 auto
        }

        .tf-proof-modal .tf-proof-close {
            min-width: 88px
        }

        .tf-reject-modal .modal-content {
            border: 0;
            border-radius: 18px
        }

        .tf-reject-modal .modal-header {
            background: #fff6f6
        }

        @media(max-width:700px) {
            .tf-admin {
                width: calc(100% - .75rem)
            }

            .tf-admin-kpis {
                grid-template-columns: 1fr
            }

            .tf-admin-kpi {
                padding: 12px 14px
            }

            .tf-admin-hero {
                align-items: flex-start;
                border-radius: 16px
            }

            .tf-admin-icon {
                flex-basis: 44px;
                width: 44px;
                height: 44px;
                font-size: 21px
            }

            .tf-admin-panel-head {
                padding: 14px
            }

            .tf-admin-search {
                width: 100%
            }

            .tf-admin-history {
                margin-top: 14px
            }
        }
    </style>
</head>

<body>
    <?php include __DIR__ . '/layout/shell_start.php'; ?>
    <main class="ui-tx-page tf-admin">
        <header class="tf-admin-hero">
            <div class="tf-admin-icon"><i class="ti ti-building-bank" aria-hidden="true"></i></div>
            <div class="tf-admin-hero-copy">
                <h1>Verifikasi Transfer Angsuran</h1>
                <p>Periksa bukti dan referensi sebelum menerima pembayaran. Saldo kas berubah setelah pembayaran diterima.</p>
            </div>
        </header>
        <?php ui_flash(); ?>
        <section class="tf-admin-kpis" aria-label="Ringkasan transfer">
            <article class="tf-admin-kpi"><span class="tf-admin-kpi-icon"><i class="ti ti-hourglass" aria-hidden="true"></i></span><span><span class="tf-admin-kpi-label">Menunggu verifikasi</span><strong><?= count($rows) ?> transfer</strong></span></article>
            <article class="tf-admin-kpi"><span class="tf-admin-kpi-icon"><i class="ti ti-cash" aria-hidden="true"></i></span><span><span class="tf-admin-kpi-label">Total nominal menunggu</span><strong><?= formatRupiah($totalMenunggu) ?></strong></span></article>
            <article class="tf-admin-kpi"><span class="tf-admin-kpi-icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span><span><span class="tf-admin-kpi-label">Riwayat diterima</span><strong><?= count($diterima) ?> transaksi terbaru</strong></span></article>
        </section>

        <section class="tf-admin-panel" aria-labelledby="transferPendingTitle">
            <div class="tf-admin-panel-head">
                <h2 class="tf-admin-panel-title" id="transferPendingTitle"><i class="ti ti-receipt-check" aria-hidden="true"></i>Perlu diverifikasi</h2><label class="tf-admin-search"><i class="ti ti-search" aria-hidden="true"></i><input id="cariTransfer" type="search" class="form-control" placeholder="Cari nama, pinjaman, atau referensi" aria-label="Cari transfer"></label><span class="tf-admin-count"><?= count($rows) ?> menunggu</span>
            </div>
            <?php if (!$rows): ?><div class="tf-admin-empty"><i class="ti ti-inbox" aria-hidden="true"></i><strong>Tidak ada transfer yang menunggu</strong>
                    <p>Pengajuan baru dari anggota akan tampil di bagian ini.</p>
                </div>
            <?php else: ?><div class="tf-admin-table-wrap">
                    <table class="table tf-admin-table">
                        <thead>
                            <tr>
                                <th>Anggota</th>
                                <th>Pinjaman</th>
                                <th>Nominal</th>
                                <th>Referensi / kanal</th>
                                <th>Bukti</th>
                                <th>Diajukan</th>
                                <th>Keputusan</th>
                            </tr>
                        </thead>
                        <tbody id="transferPendingRows">
                            <?php foreach ($rows as $r): $buktiUrl = !empty($r['bukti']) ? urlFoto($r['bukti']) : '';
                                $cariText = strtolower($r['nama_lengkap'] . ' ' . $r['kode_pinjaman'] . ' ' . ($r['referensi'] ?? '')); ?>
                                <tr data-transfer-row data-search="<?= htmlspecialchars($cariText, ENT_QUOTES, 'UTF-8') ?>">
                                    <td><span class="tf-admin-name"><?= htmlspecialchars($r['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?></span><span class="tf-admin-sub">Anggota koperasi</span></td>
                                    <td><span class="tf-admin-code"><?= htmlspecialchars($r['kode_pinjaman'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td><span class="tf-admin-amount"><?= formatRupiah($r['jumlah']) ?></span></td>
                                    <td>
                                        <div class="tf-admin-ref"><?= htmlspecialchars($r['referensi'] ?? '—', ENT_QUOTES, 'UTF-8') ?></div>
                                    </td>
                                    <td><?php if ($buktiUrl): ?><button type="button" class="btn tf-admin-btn tf-admin-proof js-preview-bukti" data-image="<?= htmlspecialchars($buktiUrl, ENT_QUOTES, 'UTF-8') ?>" data-name="<?= htmlspecialchars($r['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?>" data-kode="<?= htmlspecialchars($r['kode_pinjaman'], ENT_QUOTES, 'UTF-8') ?>"><i class="ti ti-photo" aria-hidden="true"></i>Lihat bukti</button><?php else: ?><span class="text-muted">Tidak ada</span><?php endif; ?></td>
                                    <td class="tf-admin-date"><?= htmlspecialchars(formatTanggalUi($r['dibuat_pada'], true), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <div class="tf-admin-actions">
                                            <form method="post"><?= layananToken() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button class="btn btn-success tf-admin-btn" name="terima" value="1" onclick="return confirm('Terima transfer ini dan catat ke kas?')"><i class="ti ti-check" aria-hidden="true"></i>Terima</button></form><button type="button" class="btn btn-outline-danger tf-admin-btn js-buka-tolak" data-id="<?= (int) $r['id'] ?>" data-nama="<?= htmlspecialchars($r['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?>"><i class="ti ti-x" aria-hidden="true"></i>Tolak</button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <tr id="transferSearchEmpty" hidden>
                                <td colspan="7" class="text-center text-muted py-4">Tidak ada transfer yang cocok dengan pencarian.</td>
                            </tr>
                        </tbody>
                    </table>
                </div><?php endif; ?>
        </section>

        <section class="tf-admin-panel tf-admin-history" aria-labelledby="transferAcceptedTitle">
            <div class="tf-admin-panel-head">
                <h2 class="tf-admin-panel-title" id="transferAcceptedTitle"><i class="ti ti-circle-check" aria-hidden="true"></i>Transfer diterima</h2><span class="tf-admin-count"><?= count($diterima) ?> transaksi terbaru</span>
            </div>
            <?php if (!$diterima): ?><div class="tf-admin-empty"><i class="ti ti-history" aria-hidden="true"></i><strong>Belum ada transfer diterima</strong>
                    <p>Transfer yang telah diverifikasi akan tercatat di sini.</p>
                </div>
            <?php else: ?><div class="tf-admin-table-wrap">
                    <table class="table tf-admin-table">
                        <thead>
                            <tr>
                                <th>Anggota</th>
                                <th>Pinjaman</th>
                                <th>Nominal</th>
                                <th>Referensi / kanal</th>
                                <th>Diverifikasi</th><?php if (isAdmin()): ?><th>Koreksi</th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($diterima as $r): ?><tr>
                                    <td><span class="tf-admin-name"><?= htmlspecialchars($r['nama_lengkap'], ENT_QUOTES, 'UTF-8') ?></span><span class="badge bg-success mt-1">Diterima</span></td>
                                    <td><span class="tf-admin-code"><?= htmlspecialchars($r['kode_pinjaman'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td><span class="tf-admin-amount"><?= formatRupiah($r['jumlah']) ?></span></td>
                                    <td>
                                        <div class="tf-admin-ref"><?= htmlspecialchars($r['referensi'] ?? '—', ENT_QUOTES, 'UTF-8') ?></div>
                                    </td>
                                    <td class="tf-admin-date"><?= htmlspecialchars(formatTanggalUi($r['diverifikasi_pada'] ?? $r['dibuat_pada'], true), ENT_QUOTES, 'UTF-8') ?></td><?php if (isAdmin()): ?><td>
                                            <form method="post" class="tf-admin-cancel"><?= layananToken() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input name="catatan" class="form-control form-control-sm" minlength="5" placeholder="Alasan pembatalan" required><button class="btn btn-sm btn-outline-danger tf-admin-btn" name="batalkan_fifo" value="1" onclick="return confirm('Batalkan setoran dan pulihkan seluruh alokasi?')"><i class="ti ti-arrow-back-up" aria-hidden="true"></i>Batalkan</button></form>
                                        </td><?php endif; ?>
                                </tr><?php endforeach; ?>
                        </tbody>
                    </table>
                </div><?php endif; ?>
        </section>
    </main>
    <?php include __DIR__ . '/layout/shell_end.php'; ?>

    <div class="modal fade tf-proof-modal" id="previewBuktiModal" tabindex="-1" aria-labelledby="previewBuktiTitle" aria-hidden="true" data-bs-backdrop="true" data-bs-keyboard="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title fs-5" id="previewBuktiTitle">Bukti transfer</h2>
                        <div class="small text-muted" id="previewBuktiMeta"></div>
                    </div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <div class="tf-proof-stage"><img id="previewBuktiImage" src="" alt="Bukti transfer anggota">
                        <div id="previewBuktiError" class="text-white text-center" hidden>Bukti tidak dapat ditampilkan. Silakan buka gambar di tab baru.</div>
                    </div>
                </div>
                <div class="modal-footer"><a id="bukaBuktiTab" class="btn btn-outline-success" href="#" target="_blank" rel="noopener"><i class="ti ti-external-link me-1"></i>Buka tab baru</a><button type="button" class="btn btn-success tf-proof-close" data-bs-dismiss="modal">Tutup</button></div>
            </div>
        </div>
    </div>
    <div class="modal fade tf-reject-modal" id="tolakTransferModal" tabindex="-1" aria-labelledby="tolakTransferTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="post"><?= layananToken() ?><input type="hidden" name="id" id="tolakTransferId">
                    <div class="modal-header">
                        <div>
                            <h2 class="modal-title fs-5" id="tolakTransferTitle">Tolak transfer</h2>
                            <p class="text-muted small mb-0" id="tolakTransferMeta"></p>
                        </div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body"><label class="form-label fw-semibold" for="alasanTolakTransfer">Alasan penolakan</label><textarea class="form-control" id="alasanTolakTransfer" name="catatan" rows="3" maxlength="2000" placeholder="Contoh: nominal pada bukti tidak sesuai tagihan" required></textarea></div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Kembali</button><button type="submit" name="tolak" value="1" class="btn btn-danger"><i class="ti ti-x me-1"></i>Tolak transfer</button></div>
                </form>
            </div>
        </div>
    </div>
    <script>
        document.querySelectorAll('.js-preview-bukti').forEach((button) => button.addEventListener('click', () => {
            const src = button.dataset.image || '';
            const image = document.getElementById('previewBuktiImage');
            const error = document.getElementById('previewBuktiError');
            image.hidden = false;
            error.hidden = true;
            image.src = src;
            document.getElementById('bukaBuktiTab').href = src;
            document.getElementById('previewBuktiMeta').textContent = (button.dataset.name || '') + ' · ' + (button.dataset.kode || '');
            bootstrap.Modal.getOrCreateInstance(document.getElementById('previewBuktiModal'), {
                backdrop: true,
                keyboard: true,
                focus: true
            }).show(button);
        }));
        document.getElementById('previewBuktiImage')?.addEventListener('error', () => {
            document.getElementById('previewBuktiImage').hidden = true;
            document.getElementById('previewBuktiError').hidden = false;
        });
        document.getElementById('previewBuktiModal')?.addEventListener('hidden.bs.modal', () => {
            document.getElementById('previewBuktiImage').removeAttribute('src');
        });
        document.querySelectorAll('.js-buka-tolak').forEach((button) => button.addEventListener('click', () => {
            document.getElementById('tolakTransferId').value = button.dataset.id || '';
            document.getElementById('tolakTransferMeta').textContent = 'Pengajuan dari ' + (button.dataset.nama || 'anggota');
            document.getElementById('alasanTolakTransfer').value = '';
            bootstrap.Modal.getOrCreateInstance(document.getElementById('tolakTransferModal')).show();
        }));
        const cariTransfer = document.getElementById('cariTransfer');
        if (cariTransfer) {
            cariTransfer.addEventListener('input', () => {
                const q = cariTransfer.value.trim().toLowerCase();
                let shown = 0;
                document.querySelectorAll('[data-transfer-row]').forEach((row) => {
                    const match = !q || (row.dataset.search || '').includes(q);
                    row.hidden = !match;
                    if (match) shown++;
                });
                const empty = document.getElementById('transferSearchEmpty');
                if (empty) empty.hidden = shown > 0;
            });
        }
    </script>
</body>

</html>
