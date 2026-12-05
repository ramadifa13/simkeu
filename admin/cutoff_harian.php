<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cutoff_harian_helper.php';
require_once __DIR__ . '/../includes/jurnal_harian_helper.php';

if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    exit('Halaman ini khusus Admin.');
}
if (!cutoffHarianSchemaAda($db) || !cutoffHarianSaldoAwalSchemaAda($db)) {
    $_SESSION['error'] = 'Skema Cut Off Harian dan saldo awal kas belum tersedia. Jalankan MIGRASI_UNIVERSAL.sql terlebih dahulu.';
}
$schemaReady = cutoffHarianSchemaAda($db) && cutoffHarianSaldoAwalSchemaAda($db);
$surplusSchemaReady = cutoffHarianSurplusSchemaAda($db);
if ($schemaReady && $surplusSchemaReady && $_SERVER['REQUEST_METHOD']==='POST' && (isset($_POST['surplus_insert']) || isset($_POST['surplus_cancel']))) {
    try {
        layananValidasiToken();
        $db->beginTransaction();
        $db->query('SELECT id FROM koperasi WHERE id=1 FOR UPDATE')->fetchColumn();
        if (isset($_POST['surplus_insert'])) {
            $tanggal=trim((string)($_POST['tanggal']??''));
            $amountRaw=str_replace([',',' '],['',''],trim((string)($_POST['nominal']??'')));
            $amount=is_numeric($amountRaw)?(float)$amountRaw:0.0;
            $bank=trim((string)($_POST['rekening_tujuan']??''));
            $reference=trim((string)($_POST['referensi']??''));
            $note=trim((string)($_POST['catatan']??''));
            $today=date('Y-m-d');
            $dateValid=preg_match('/^\d{4}-\d{2}-\d{2}$/',$tanggal) && checkdate((int)substr($tanggal,5,2),(int)substr($tanggal,8,2),(int)substr($tanggal,0,4));
            if (!$dateValid || $tanggal>$today) throw new Exception('Tanggal setoran harus tanggal yang valid dan tidak boleh di masa depan.');
            if ($amount<=0 || $amount>999999999999.99) throw new Exception('Nominal setoran harus lebih dari Rp0 dan dalam batas yang valid.');
            if ($bank==='' || mb_strlen($bank)>120) throw new Exception('Nama rekening tujuan wajib diisi (maksimal 120 karakter).');
            if (mb_strlen($reference)>100 || $note==='' || mb_strlen($note)>500) throw new Exception('Referensi maksimal 100 karakter dan catatan wajib diisi (maksimal 500 karakter).');
            $q=$db->prepare("SELECT COUNT(*) FROM teller_cutoff_harian WHERE tanggal>=? AND status IN ('terkirim','diterima')");
            $q->execute([$tanggal]);
            if ((int)$q->fetchColumn()>0) throw new Exception('Tanggal tersebut atau tanggal setelahnya sudah dikirim/disetujui. Setoran hanya dapat dicatat sebelum jurnal periode terkunci.');
            $q=$db->prepare("INSERT INTO kas_setoran_surplus(tanggal,nominal,rekening_tujuan,referensi,catatan,dibuat_oleh) VALUES(?,?,?,?,?,?)");
            $q->execute([$tanggal,$amount,$bank,$reference,$note,(int)$_SESSION['user_id']]);
            $_SESSION['success']='Setoran surplus dicatat. Perbarui Jurnal Harian tanggal tersebut sebelum Cut Off dikirim.';
        } else {
            $id=(int)($_POST['surplus_id']??0);$reason=trim((string)($_POST['alasan_batal']??''));
            if ($id<1 || mb_strlen($reason)<5 || mb_strlen($reason)>500) throw new Exception('Pilih setoran yang valid dan isi alasan pembatalan (5–500 karakter).');
            $q=$db->prepare("SELECT id,tanggal,status FROM kas_setoran_surplus WHERE id=? FOR UPDATE");
            $q->execute([$id]);$record=$q->fetch(PDO::FETCH_ASSOC);
            if (!$record || $record['status']!=='tercatat') throw new Exception('Setoran tidak ditemukan atau sudah dibatalkan.');
            $q=$db->prepare("SELECT COUNT(*) FROM teller_cutoff_harian WHERE tanggal>=? AND status IN ('terkirim','diterima')");
            $q->execute([$record['tanggal']]);
            if ((int)$q->fetchColumn()>0) throw new Exception('Setoran pada periode yang jurnalnya sudah terkirim/disetujui tidak dapat dibatalkan.');
            $q=$db->prepare("UPDATE kas_setoran_surplus SET status='dibatalkan',dibatalkan_oleh=?,dibatalkan_at=NOW(),alasan_batal=? WHERE id=? AND status='tercatat'");
            $q->execute([(int)$_SESSION['user_id'],$reason,$id]);
            $_SESSION['success']='Setoran surplus dibatalkan dengan jejak audit. Perbarui Jurnal Harian tanggal tersebut.';
        }
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $_SESSION['error']=$e->getMessage(); }
    header('Location: cutoff_harian.php'); exit;
}
if ($schemaReady && $_SERVER['REQUEST_METHOD']==='POST' && (isset($_POST['terima_cutoff']) || isset($_POST['tolak_cutoff']))) {
    try {
        layananValidasiToken();
        $id=(int)($_POST['cutoff_id']??0);
        if ($id < 1) throw new Exception('Data Cut Off tidak valid.');
        if (isset($_POST['tolak_cutoff'])) {
            $reason=trim((string)($_POST['alasan_penolakan']??''));
            if (mb_strlen($reason)<5) throw new Exception('Alasan penolakan wajib diisi minimal 5 karakter.');
            if (mb_strlen($reason)>2000) throw new Exception('Alasan penolakan maksimal 2.000 karakter.');
            $db->beginTransaction();
            $q=$db->prepare("SELECT jurnal_id,jurnal_versi FROM teller_cutoff_harian WHERE id=? AND status='terkirim' FOR UPDATE");
            $q->execute([$id]);$candidate=$q->fetch(PDO::FETCH_ASSOC);
            if (!$candidate) throw new Exception('Cut Off tidak ditemukan atau sudah diproses.');
            $q=$db->prepare("UPDATE teller_cutoff_harian SET status='ditolak',diterima_oleh=?,diterima_at=NOW(),alasan_penolakan=? WHERE id=? AND status='terkirim'");
            $q->execute([(int)$_SESSION['user_id'],$reason,$id]);
            if (!$q->rowCount()) throw new Exception('Cut Off tidak ditemukan atau sudah diproses.');
            if (!empty($candidate['jurnal_id'])) {
                $unlock=$db->prepare("UPDATE teller_jurnal_harian SET status='draft',terkunci_at=NULL,diperbarui_at=NOW() WHERE id=? AND versi=? AND status='terkunci'");
                $unlock->execute([(int)$candidate['jurnal_id'],(int)$candidate['jurnal_versi']]);
                if (!$unlock->rowCount()) throw new Exception('Cut Off ditolak, tetapi jurnal terkait gagal dibuka untuk revisi.');
            }
            $db->commit();
            $_SESSION['success']='Cut Off ditolak. Alasan sudah disimpan untuk ditindaklanjuti Teller.';
        } else {
            $db->beginTransaction();
            $db->query('SELECT id FROM koperasi WHERE id=1 FOR UPDATE')->fetchColumn();
            $q=$db->prepare("SELECT id,tanggal,selisih,jurnal_id,jurnal_versi FROM teller_cutoff_harian WHERE id=? AND status='terkirim' FOR UPDATE");
            $q->execute([$id]);
            $candidate=$q->fetch(PDO::FETCH_ASSOC);
            if (!$candidate) throw new Exception('Cut Off tidak ditemukan atau sudah diproses.');
            if (abs((float)$candidate['selisih'])>0.009) throw new Exception('Cut Off masih memiliki selisih; tidak dapat disetujui.');
            if (empty($candidate['jurnal_id'])) throw new Exception('Cut Off ini belum memiliki Jurnal Harian yang terhubung.');
            $journal=$db->prepare("SELECT status,versi FROM teller_jurnal_harian WHERE id=? FOR UPDATE");
            $journal->execute([(int)$candidate['jurnal_id']]);
            $journalState=$journal->fetch(PDO::FETCH_ASSOC);
            if (!$journalState || $journalState['status']!=='terkunci' || (int)$journalState['versi']!==(int)$candidate['jurnal_versi']) throw new Exception('Jurnal terkunci atau versinya tidak sesuai dengan Cut Off.');
            $tanggalAwal=cutoffHarianTanggalSaldoAwal($db,(string)$candidate['tanggal']);
            if ($tanggalAwal===null) throw new Exception('Saldo awal kas belum ditetapkan Admin untuk periode ini.');
            $pending=$db->prepare("SELECT COUNT(*) FROM teller_cutoff_harian WHERE tanggal>=? AND tanggal<? AND status<>'diterima'");
            $pending->execute([$tanggalAwal,$candidate['tanggal']]);
            if ((int)$pending->fetchColumn()>0) throw new Exception('Cut Off tanggal sebelumnya belum disetujui. Proses tanggal secara berurutan.');
            $q=$db->prepare("UPDATE teller_cutoff_harian SET status='diterima',diterima_oleh=?,diterima_at=NOW(),alasan_penolakan=NULL WHERE id=? AND status='terkirim'");
            $q->execute([(int)$_SESSION['user_id'],$id]);
            if (!$q->rowCount()) throw new Exception('Cut Off tidak ditemukan atau sudah diproses.');
            $approveJournal=$db->prepare("UPDATE teller_jurnal_harian SET status='diterima',diperbarui_at=NOW() WHERE id=? AND versi=? AND status='terkunci'");
            $approveJournal->execute([(int)$candidate['jurnal_id'],(int)$candidate['jurnal_versi']]);
            if (!$approveJournal->rowCount()) throw new Exception('Cut Off diproses, tetapi status jurnal gagal diperbarui.');
            $db->commit();
            $_SESSION['success']='Cut Off Harian disetujui dan diterima.';
        }
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $_SESSION['error']=$e->getMessage(); }
    header('Location: cutoff_harian.php'); exit;
}
$rows=$schemaReady
    ? $db->query("SELECT c.*,u.nama_lengkap AS nama_teller,b.nama_lengkap AS nama_bendahara
        FROM teller_cutoff_harian c LEFT JOIN users u ON u.id=c.teller_id
        LEFT JOIN users b ON b.id=c.diterima_oleh ORDER BY c.tanggal DESC,c.id DESC LIMIT 90")->fetchAll(PDO::FETCH_ASSOC)
    : [];
$jumlahMenunggu = count(array_filter($rows, static fn($r) => ($r['status'] ?? '') === 'terkirim'));
$jumlahDiterima = count(array_filter($rows, static fn($r) => ($r['status'] ?? '') === 'diterima'));
$jumlahDitolak = count(array_filter($rows, static fn($r) => ($r['status'] ?? '') === 'ditolak'));
$surplusRows = $surplusSchemaReady
    ? $db->query("SELECT s.*,u.nama_lengkap AS nama_admin FROM kas_setoran_surplus s LEFT JOIN users u ON u.id=s.dibuat_oleh ORDER BY s.tanggal DESC,s.id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC)
    : [];
$page_title='Cut Off Harian';$pageTitle='Cut Off Harian';$pageSubtitle='Penerimaan dan rekonsiliasi kas harian Teller';
?>
<!doctype html>
<html lang="id"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Cut Off Harian - <?= htmlspecialchars(APP_NAME,ENT_QUOTES,'UTF-8') ?></title>
<?php $uiAssetPrefix='../';include __DIR__ . '/../includes/layout/assets.php'; ?>
<link rel="stylesheet" href="../assets/css/cutoff-harian.css?v=8">
</head><body>
<?php include __DIR__ . '/../includes/layout/shell_start.php'; ?>
<div class="ui-tx-page ui-cutoff-page">
    <?php if (function_exists('ui_flash')) ui_flash(); ?>
    <nav class="cutoff-period-tabs" aria-label="Periode cut off">
        <a class="is-active" href="cutoff_harian.php" aria-current="page"><i class="ti ti-calendar-event"></i> Harian</a>
        <a href="cutoff_mingguan.php"><i class="ti ti-calendar-week"></i> Mingguan</a>
        <a href="cutoff_bulanan.php"><i class="ti ti-calendar-month"></i> Bulanan</a>
    </nav>
    <section class="cutoff-hero"><div><div class="cutoff-kicker">ADMIN</div><h1>Cut Off Harian Teller</h1><p>Periksa ringkasan transaksi, kas fisik, dan selisih sebelum konfirmasi.</p></div><span class="cutoff-hero-icon"><i class="ti ti-report-money"></i></span></section>
    <section class="card cutoff-admin-card mb-4">
      <header class="cutoff-admin-card-head"><div><h2>Setoran Surplus ke Rekening Kantor</h2><p>Catat setoran aktual dari uang lebih di laci. Jurnal akan mencatat Bank masuk dan Kas Tunai keluar pada tanggal setoran.</p></div><span class="cutoff-admin-range"><i class="ti ti-building-bank"></i> Admin</span></header>
      <?php if (!$surplusSchemaReady): ?><div class="alert alert-warning m-3 mb-0">Fitur belum aktif. Jalankan database/migrations/MIGRASI_UNIVERSAL.sql.</div><?php else: ?>
      <form method="post" class="p-3 pt-0">
        <?= layananToken() ?><input type="hidden" name="surplus_insert" value="1">
        <div class="row g-3 align-items-end">
          <div class="col-md-2"><label class="form-label" for="surplusDate">Tanggal setoran</label><input class="form-control" type="date" id="surplusDate" name="tanggal" max="<?= htmlspecialchars(date('Y-m-d'),ENT_QUOTES,'UTF-8') ?>" value="<?= htmlspecialchars(date('Y-m-d'),ENT_QUOTES,'UTF-8') ?>" required></div>
          <div class="col-md-2"><label class="form-label" for="surplusAmount">Nominal</label><input class="form-control" type="number" id="surplusAmount" name="nominal" min="1" step="0.01" required></div>
          <div class="col-md-3"><label class="form-label" for="surplusBank">Rekening tujuan</label><input class="form-control" type="text" id="surplusBank" name="rekening_tujuan" maxlength="120" placeholder="Contoh: BRI Koperasi" required></div>
          <div class="col-md-2"><label class="form-label" for="surplusReference">No. referensi</label><input class="form-control" type="text" id="surplusReference" name="referensi" maxlength="100" placeholder="Opsional"></div>
          <div class="col-md-3"><label class="form-label" for="surplusNote">Catatan</label><input class="form-control" type="text" id="surplusNote" name="catatan" maxlength="500" placeholder="Contoh: setoran surplus laci" required></div>
          <div class="col-12"><button class="btn btn-success" type="submit"><i class="ti ti-transfer me-1"></i>Catat Setoran Surplus</button><small class="text-muted ms-2">Catat setelah transfer benar-benar dilakukan. Setoran akan mengurangi saldo laci pada jurnal tanggal ini.</small></div>
        </div>
      </form>
      <div class="table-responsive cutoff-admin-table-wrap"><table class="table table-hover align-middle mb-0 cutoff-admin-table"><thead><tr><th>Tanggal</th><th>Nominal</th><th>Rekening tujuan</th><th>Referensi / Catatan</th><th>Status</th><th>Dicatat oleh</th><th>Aksi</th></tr></thead><tbody>
      <?php foreach($surplusRows as $surplusRow): ?><tr><td><?= htmlspecialchars((string)$surplusRow['tanggal'],ENT_QUOTES,'UTF-8') ?></td><td class="text-end fw-semibold"><?= formatRupiah((float)$surplusRow['nominal']) ?></td><td><?= htmlspecialchars((string)$surplusRow['rekening_tujuan'],ENT_QUOTES,'UTF-8') ?></td><td><?= htmlspecialchars(trim((string)$surplusRow['referensi'].(trim((string)$surplusRow['referensi'])!==''?' · ':'').(string)$surplusRow['catatan']),ENT_QUOTES,'UTF-8') ?></td><td><span class="badge <?= $surplusRow['status']==='tercatat'?'bg-success':'bg-secondary' ?>"><?= $surplusRow['status']==='tercatat'?'Tercatat':'Dibatalkan' ?></span><?php if ($surplusRow['status']==='dibatalkan' && !empty($surplusRow['alasan_batal'])): ?><small class="d-block text-muted"><?= htmlspecialchars((string)$surplusRow['alasan_batal'],ENT_QUOTES,'UTF-8') ?></small><?php endif; ?></td><td><?= htmlspecialchars((string)($surplusRow['nama_admin']??'Admin'),ENT_QUOTES,'UTF-8') ?></td><td><?php if ($surplusRow['status']==='tercatat'): ?><form method="post" onsubmit="return confirm('Batalkan catatan setoran ini? Jurnal akan berubah dan perlu diperbarui.');" class="d-flex gap-1"><?= layananToken() ?><input type="hidden" name="surplus_cancel" value="1"><input type="hidden" name="surplus_id" value="<?= (int)$surplusRow['id'] ?>"><input class="form-control form-control-sm" name="alasan_batal" maxlength="500" placeholder="Alasan pembatalan" required><button class="btn btn-sm btn-outline-danger" type="submit" aria-label="Batalkan setoran">Batalkan</button></form><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php if (!$surplusRows): ?><p class="text-muted p-3 mb-0">Belum ada riwayat setoran surplus.</p><?php endif; ?>
      <?php endif; ?>
    </section>
    <section class="cutoff-admin-stats" aria-label="Ringkasan cut off">
        <article class="cutoff-admin-stat"><span class="cutoff-admin-stat-icon is-pending"><i class="ti ti-clock"></i></span><div><small>Menunggu diperiksa</small><strong><?= $jumlahMenunggu ?></strong></div></article>
        <article class="cutoff-admin-stat"><span class="cutoff-admin-stat-icon is-accepted"><i class="ti ti-circle-check"></i></span><div><small>Sudah diterima</small><strong><?= $jumlahDiterima ?></strong></div></article>
        <article class="cutoff-admin-stat"><span class="cutoff-admin-stat-icon is-alert"><i class="ti ti-circle-x"></i></span><div><small>Ditolak</small><strong><?= $jumlahDitolak ?></strong></div></article>
        <article class="cutoff-admin-stat"><span class="cutoff-admin-stat-icon is-total"><i class="ti ti-history"></i></span><div><small>Riwayat ditampilkan</small><strong><?= count($rows) ?></strong></div></article>
    </section>
    <section class="card cutoff-admin-card">
      <header class="cutoff-admin-card-head"><div><h2>Riwayat Cut Off</h2><p>Menampilkan maksimal 90 pengiriman terbaru dari Teller.</p></div><span class="cutoff-admin-range"><i class="ti ti-calendar-event"></i> Terbaru</span></header>
      <div class="table-responsive cutoff-admin-table-wrap"><table class="table table-hover align-middle mb-0 cutoff-admin-table">
        <thead><tr><th>Tanggal</th><th>Teller</th><th class="text-end">Saldo Awal</th><th class="text-end">Masuk</th><th class="text-end">Keluar</th><th class="text-end">Saldo Sistem</th><th class="text-end">Kas Fisik</th><th class="text-end">Selisih</th><th>Status</th><th>Aksi / Rincian</th></tr></thead>
        <tbody>
        <?php foreach($rows as $row): $snapshot=json_decode((string)$row['ringkasan_json'],true)?:[];$cash=json_decode((string)$row['rincian_uang_json'],true)?:[];$balanced=abs((float)$row['selisih'])<0.01; ?>
        <tr>
            <td class="cutoff-admin-date"><strong><?= htmlspecialchars(cutoffHarianNamaTanggal((string)$row['tanggal']),ENT_QUOTES,'UTF-8') ?></strong><small><i class="ti ti-clock"></i> <?= htmlspecialchars(date('H.i',strtotime((string)$row['dikirim_at'])),ENT_QUOTES,'UTF-8') ?> WIB</small></td>
            <td><span class="cutoff-admin-teller"><i class="ti ti-user-circle"></i><?= htmlspecialchars((string)($row['nama_teller']??'Teller'),ENT_QUOTES,'UTF-8') ?></span></td>
            <td class="text-end"><?= formatRupiah((float)$row['saldo_awal']) ?></td>
            <td class="text-end"><?= formatRupiah((float)$row['total_masuk']) ?></td>
            <td class="text-end"><?= formatRupiah((float)$row['total_keluar']) ?></td>
            <td class="text-end fw-semibold"><?= formatRupiah((float)$row['saldo_seharusnya']) ?></td>
            <td class="text-end fw-semibold"><?= formatRupiah((float)$row['saldo_fisik']) ?></td>
            <td class="text-end <?= $balanced?'text-success':'text-danger' ?> fw-bold cutoff-admin-diff"><?= $balanced?'<i class="ti ti-check"></i> ':'' ?><?= formatRupiah((float)$row['selisih']) ?></td>
            <td><span class="cutoff-admin-status <?= $row['status']==='diterima'?'is-accepted':($row['status']==='ditolak'?'is-rejected':'is-pending') ?>"><i class="ti <?= $row['status']==='diterima'?'ti-circle-check':($row['status']==='ditolak'?'ti-circle-x':'ti-clock') ?>"></i><?= $row['status']==='diterima'?'Diterima':($row['status']==='ditolak'?'Ditolak':'Menunggu') ?></span></td>
            <td class="cutoff-admin-actions">
                <?php
                    $rawItems = $snapshot['items'] ?? $snapshot;
                    if (!is_array($rawItems) || !$rawItems) $rawItems = $snapshot;
                    $modalItems = [];
                    if (is_array($rawItems)) foreach ($rawItems as $item) {
                        if (!is_array($item) || !array_key_exists('amount',$item)) continue;
                        $modalItems[] = ['label'=>(string)($item['label']??'Transaksi'),'count'=>(int)($item['count']??0),'amount'=>(float)$item['amount']];
                    }
                    $detailModal = [
                        'id' => (int)$row['id'],
                        'status' => (string)$row['status'],
                        'tanggal' => cutoffHarianNamaTanggal((string)$row['tanggal']),
                        'teller' => (string)($row['nama_teller'] ?? 'Teller'),
                        'shift' => (string)($row['shift'] ?? '08.00 - 16.00 WIB'),
                        'lpm' => (string)($row['lpm'] ?? 'Minggu ke-1'),
                        'items' => $modalItems,
                        'totalMasuk' => (float)$row['total_masuk'],
                        'totalKeluar' => (float)$row['total_keluar'],
                        'saldoAwal' => (float)$row['saldo_awal'],
                        'saldoSistem' => (float)$row['saldo_seharusnya'],
                        'saldoFisik' => (float)$row['saldo_fisik'],
                        'selisih' => (float)$row['selisih'],
                        'transfer' => (float)$row['transfer_non_tunai'],
                        'cash' => $cash,
                        'catatan' => (string)($row['catatan'] ?? ''),
                        'alasanPenolakan' => (string)($row['alasan_penolakan'] ?? ''),
                        'reviewer' => (string)($row['nama_bendahara'] ?? ''),
                        'reviewedAt' => !empty($row['diterima_at']) ? date('d/m/Y H.i',strtotime((string)$row['diterima_at'])).' WIB' : '',
                    ];
                ?>
                <button type="button" class="btn btn-sm cutoff-admin-detail-btn js-cutoff-detail" data-detail="<?= htmlspecialchars(json_encode($detailModal, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE),ENT_QUOTES,'UTF-8') ?>"><i class="ti ti-list-details"></i> Rincian</button>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php if (!$rows): ?><div class="cutoff-admin-empty"><span><i class="ti ti-inbox"></i></span><strong>Belum ada Cut Off Harian</strong><p>Kiriman Teller akan muncul di sini setelah disimpan.</p></div><?php endif; ?>
    </section>
    <div class="modal fade cutoff-detail-modal" id="cutoffDetailModal" tabindex="-1" aria-labelledby="cutoffDetailTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header"><div><span class="cutoff-modal-kicker">DETAIL SETORAN KAS</span><h2 class="modal-title" id="cutoffDetailTitle">Rincian Cut Off</h2><p id="cutoffDetailSubtitle"></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
            <div class="modal-body">
                <div class="cutoff-history-modal-status"><span id="cutoffDetailStatus" class="cutoff-history-status"></span><span id="cutoffDetailReview"></span></div>
                <div class="cutoff-history-modal-stats">
                    <article><small>Total masuk</small><strong id="cutoffDetailTotalIn"></strong></article>
                    <article><small>Total keluar</small><strong id="cutoffDetailTotalOut"></strong></article>
                    <article><small>Saldo sistem</small><strong id="cutoffDetailSystem"></strong></article>
                    <article><small>Kas fisik</small><strong id="cutoffDetailPhysical"></strong></article>
                </div>
                <div id="cutoffDetailMeta" class="cutoff-modal-meta"></div>
                <div class="cutoff-history-modal-grid">
                    <section><h3>Ringkasan transaksi</h3><div id="cutoffDetailItems" class="cutoff-modal-list"></div></section>
                    <section><h3>Rincian uang fisik</h3><div id="cutoffDetailCash" class="cutoff-modal-cash"></div></section>
                </div>
                <section class="cutoff-admin-balance-section"><h3>Perhitungan kas</h3><div id="cutoffDetailBalance" class="cutoff-modal-list"></div></section>
                <div id="cutoffDetailNoteWrap" class="cutoff-modal-note-wrap" hidden><h3>Catatan Teller</h3><div id="cutoffDetailNote" class="cutoff-modal-note"></div></div>
                <div id="cutoffRejectionWrap" class="cutoff-modal-note-wrap" hidden><h3>Alasan penolakan</h3><div id="cutoffRejectionReason" class="cutoff-modal-note cutoff-modal-rejection"></div></div>
            </div>
            <div class="modal-footer cutoff-modal-footer"><form method="post" id="cutoffDecisionForm" class="cutoff-decision-form"><?= layananToken() ?><input type="hidden" name="cutoff_id" id="cutoffDecisionId"><div id="cutoffRejectReasonWrap" class="cutoff-reject-field"><label for="cutoffRejectReason">Alasan jika ditolak</label><textarea class="form-control" name="alasan_penolakan" id="cutoffRejectReason" rows="2" maxlength="2000" placeholder="Jelaskan bagian yang perlu diperbaiki Teller"></textarea></div><div class="cutoff-decision-actions"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Tutup</button><span id="cutoffDecisionButtons"><button type="submit" name="tolak_cutoff" value="1" class="btn cutoff-admin-reject"><i class="ti ti-x me-1"></i>Tolak</button><button type="submit" name="terima_cutoff" value="1" class="btn cutoff-admin-accept"><i class="ti ti-check me-1"></i>Setujui</button></span><span id="cutoffDecisionDone" class="cutoff-decision-done" hidden></span></div></form></div>
        </div></div>
    </div>
</div>
<?php include __DIR__ . '/../includes/layout/shell_end.php'; ?>
<script>
(function(){
  var modal=document.getElementById('cutoffDetailModal');if(!modal)return;
  // Letakkan modal langsung di body supaya tidak terpengaruh stacking context/overflow tabel.
  document.body.appendChild(modal);
  var modalInstance=(window.bootstrap&&window.bootstrap.Modal)?window.bootstrap.Modal.getOrCreateInstance(modal,{backdrop:true,keyboard:true,focus:true}):null;
  var money=function(value){return 'Rp '+Math.round(Number(value)||0).toLocaleString('id-ID');};
  var setText=function(el,value){el.textContent=String(value??'');};
  var row=function(parent,label,value){var item=document.createElement('div');item.className='cutoff-modal-row';var name=document.createElement('span');name.textContent=label;var amount=document.createElement('strong');amount.textContent=value;item.append(name,amount);parent.append(item);};
  document.querySelectorAll('.js-cutoff-detail').forEach(function(button){button.addEventListener('click',function(){
    var d;try{d=JSON.parse(button.dataset.detail||'{}')}catch(e){return;}
    setText(document.getElementById('cutoffDetailTitle'),'Rincian Cut Off · '+(d.tanggal||''));
    setText(document.getElementById('cutoffDetailSubtitle'),(d.teller||'Teller')+' · '+(d.shift||''));
    var state=d.status==='diterima'?'Diterima':(d.status==='ditolak'?'Ditolak':'Menunggu Admin');
    var statusEl=document.getElementById('cutoffDetailStatus');statusEl.className='cutoff-history-status '+(d.status==='diterima'?'is-approved':(d.status==='ditolak'?'is-rejected':'is-pending'));setText(statusEl,state);
    setText(document.getElementById('cutoffDetailReview'),d.reviewer?((d.status==='ditolak'?'Diproses oleh ':'Disetujui oleh ')+d.reviewer+(d.reviewedAt?' · '+d.reviewedAt:'')):'');
    setText(document.getElementById('cutoffDetailTotalIn'),money(d.totalMasuk));setText(document.getElementById('cutoffDetailTotalOut'),money(d.totalKeluar));setText(document.getElementById('cutoffDetailSystem'),money(d.saldoSistem));setText(document.getElementById('cutoffDetailPhysical'),money(d.saldoFisik));
    var meta=document.getElementById('cutoffDetailMeta');meta.replaceChildren();row(meta,'Tanggal Cut Off',d.tanggal||'-');row(meta,'Teller',d.teller||'-');row(meta,'Shift',d.shift||'-');row(meta,'Periode LPM',d.lpm||'-');row(meta,'Transfer non-tunai',money(d.transfer));
    var items=document.getElementById('cutoffDetailItems');items.replaceChildren();var list=Array.isArray(d.items)?d.items:[];list.forEach(function(item){row(items,(item.label||'Transaksi')+' · '+(Number(item.count)||0)+' transaksi',money(item.amount));});
    if(!list.length){row(items,'Total masuk tercatat',money(d.totalMasuk));row(items,'Total keluar tercatat',money(d.totalKeluar));}
    var cash=document.getElementById('cutoffDetailCash');cash.replaceChildren();var cashRows=Object.entries(d.cash||{});if(!cashRows.length){row(cash,'Rincian uang','Tidak tersedia')}else{cashRows.forEach(function(entry){var label=entry[0]==='uang_kecil'?'Uang kecil / koin':'Rp '+Number(entry[0]).toLocaleString('id-ID');var val=entry[0]==='uang_kecil'?money(entry[1]):(Number(entry[1])||0)+' lembar · '+money(Number(entry[0])*(Number(entry[1])||0));row(cash,label,val);});}
    var balance=document.getElementById('cutoffDetailBalance');balance.replaceChildren();row(balance,'Saldo awal kas',money(d.saldoAwal));row(balance,'+ Total masuk',money(d.totalMasuk));row(balance,'− Transfer non-tunai',money(d.transfer));row(balance,'− Total keluar',money(d.totalKeluar));row(balance,'Saldo seharusnya',money(d.saldoSistem));row(balance,'Kas fisik di laci',money(d.saldoFisik));row(balance,'Selisih',money(d.selisih));
    var noteWrap=document.getElementById('cutoffDetailNoteWrap');noteWrap.hidden=!(d.catatan||'').trim();setText(document.getElementById('cutoffDetailNote'),d.catatan||'');
    var rejectionWrap=document.getElementById('cutoffRejectionWrap');rejectionWrap.hidden=!(d.alasanPenolakan||'').trim();setText(document.getElementById('cutoffRejectionReason'),d.alasanPenolakan||'');
    document.getElementById('cutoffDecisionId').value=String(d.id||'');
    var pending=d.status==='terkirim';document.getElementById('cutoffDecisionButtons').hidden=!pending;
    document.getElementById('cutoffRejectReasonWrap').hidden=!pending;
    var done=document.getElementById('cutoffDecisionDone');done.hidden=pending;
    setText(done,d.status==='ditolak'?'Cut Off ditolak · '+(d.reviewer||''):'Cut Off sudah disetujui · '+(d.reviewer||''));
    document.getElementById('cutoffRejectReason').value='';
    if(modalInstance)modalInstance.show(button);
  });});
  document.getElementById('cutoffDecisionForm').addEventListener('submit',function(event){
    var submitter=event.submitter;
    if(submitter&&submitter.name==='tolak_cutoff'&&document.getElementById('cutoffRejectReason').value.trim().length<5){event.preventDefault();document.getElementById('cutoffRejectReason').setCustomValidity('Alasan penolakan wajib diisi minimal 5 karakter.');document.getElementById('cutoffRejectReason').reportValidity();return;}
    document.getElementById('cutoffRejectReason').setCustomValidity('');
  });
  document.getElementById('cutoffRejectReason').addEventListener('input',function(){this.setCustomValidity('');});
  modal.addEventListener('hidden.bs.modal',function(){
    if(document.querySelector('.modal.show'))return;
    document.body.classList.remove('modal-open');
    document.body.style.removeProperty('overflow');
    document.body.style.removeProperty('padding-right');
    document.querySelectorAll('.modal-backdrop').forEach(function(backdrop){backdrop.remove();});
  });
})();
</script>
</body></html>
