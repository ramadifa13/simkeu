<?php

function cutoffHarianNamaTanggal(string $tanggal): string
{
    $bulan = [1=>'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
    $hari = [1=>'Senin','Selasa','Rabu','Kamis','Jumat','Sabtu','Minggu'];
    $time = strtotime($tanggal);
    return ($hari[(int)date('N', $time)] ?? '') . ', ' . (int)date('j', $time) . ' ' . ($bulan[(int)date('n', $time)] ?? '') . ' ' . date('Y', $time);
}

function cutoffHarianRingkasan(PDO $db, string $tanggal): array
{
    $rows = $db->prepare("SELECT k.id,k.transaksi_id,k.jenis,k.jumlah,k.keterangan,t.jenis_transaksi,js.kode_jenis,
            CASE WHEN EXISTS (
                SELECT 1 FROM layanan_pembayaran lp
                LEFT JOIN pembayaran_angsuran pa ON pa.id=lp.pembayaran_angsuran_id
                WHERE COALESCE(lp.transaksi_id,pa.transaksi_id)=k.transaksi_id
                  AND lp.metode='transfer' AND lp.dibatalkan_at IS NULL
            ) OR EXISTS (
                SELECT 1 FROM layanan_bayar_denda bd
                WHERE bd.transaksi_id=k.transaksi_id AND bd.metode='transfer'
            ) THEN 1 ELSE 0 END AS non_tunai
        FROM kas k
        LEFT JOIN transaksi t ON t.id=k.transaksi_id
        LEFT JOIN jenis_simpanan js ON js.id=t.jenis_simpanan_id
        LEFT JOIN kas_saldo_awal sa ON sa.kas_id=k.id
        WHERE DATE(k.tanggal)=? AND k.jumlah>0
          AND sa.id IS NULL
          AND COALESCE(k.keterangan,'') NOT LIKE '%DIBATALKAN%'
        ORDER BY k.id");
    $rows->execute([$tanggal]);
    $data = [
        'angsuran'=>['label'=>'Angsuran Masuk (Tunai + Transfer)','count'=>0,'amount'=>0.0],
        'simpanan'=>['label'=>'Simpanan Masuk (Pokok/Wajib/Sukarela)','count'=>0,'amount'=>0.0],
        'pencairan'=>['label'=>'Pencairan Pinjaman Baru (Keluar)','count'=>0,'amount'=>0.0],
        'penarikan'=>['label'=>'Penarikan Simpanan (Keluar)','count'=>0,'amount'=>0.0],
        'denda'=>['label'=>'Denda Masuk','count'=>0,'amount'=>0.0],
        'surplus_setor'=>['label'=>'Setoran Surplus ke Rekening Kantor (Keluar)','count'=>0,'amount'=>0.0],
        'modal_tambahan'=>['label'=>'Tambahan Modal/Kas','count'=>0,'amount'=>0.0],
        'lain_masuk'=>['label'=>'Penerimaan Kas Lain','count'=>0,'amount'=>0.0],
        'lain_keluar'=>['label'=>'Pengeluaran Kas Lain','count'=>0,'amount'=>0.0],
    ];
    $totalMasukKas = 0.0;
    $totalKeluarKas = 0.0;
    $transferMasuk = 0.0;
    $pencairanDalamKas = 0.0;
    $testFixture = false;
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $amount = (float)$row['jumlah'];
        $direction = (string)$row['jenis'];
        $description = (string)($row['keterangan'] ?? '');
        if (stripos($description, 'TEST-CUTOFF-') !== false) $testFixture = true;
        $type = (string)($row['jenis_transaksi'] ?? '');
        $code = (string)($row['kode_jenis'] ?? '');
        $key = null;
        if ($direction === 'masuk') {
            $totalMasukKas += $amount;
            if ((int)$row['non_tunai'] === 1) $transferMasuk += $amount;
            if (stripos($description, 'Setoran modal tambahan') !== false) $key = 'modal_tambahan';
            elseif (stripos($description, 'Pembayaran denda') !== false) $key = 'denda';
            elseif (stripos($description, 'Pembayaran angsuran') !== false || stripos($description, 'Pembayaran angsuran FIFO') !== false || $code === 'ANG') $key = 'angsuran';
            elseif ($type === 'setoran' && !in_array($code, ['ANG','BONUS','SHU'], true)) $key = 'simpanan';
            else $key = 'lain_masuk';
        } elseif ($direction === 'keluar') {
            // Pencairan dipakai dari tabel pinjaman sebagai sumber otoritatif di bawah.
            if (stripos($description, 'Pencairan Pinjaman') !== false) {
                $pencairanDalamKas += $amount;
                continue;
            }
            $totalKeluarKas += $amount;
            if (stripos($description, 'Penarikan') !== false && $type === 'penarikan' && !in_array($code, ['BONUS','SHU'], true)) $key = 'penarikan';
            else $key = 'lain_keluar';
        }
        if ($key !== null) {
            $data[$key]['count']++;
            $data[$key]['amount'] += $amount;
        }
    }

    // Tabel pinjaman menjadi satu sumber pencairan agar laporan tidak menjumlahkan
    // nominal yang sama dari kas dan pinjaman. Pencairan migrasi yang belum aktif dikecualikan.
    $pencairan = $db->prepare("SELECT COUNT(*),COALESCE(SUM(jumlah_pinjaman),0)
        FROM pinjaman WHERE tanggal_pencairan=? AND status IN ('aktif','lunas','macet','reschedule')");
    $pencairan->execute([$tanggal]);
    $pencairanRow = $pencairan->fetch(PDO::FETCH_NUM) ?: [0,0];
    $data['pencairan']['count'] = max((int)$pencairanRow[0], $pencairanDalamKas > 0 ? 1 : 0);
    $data['pencairan']['amount'] = max((float)$pencairanRow[1], $pencairanDalamKas);
    $totalKeluarKas += $data['pencairan']['amount'];

    // Setoran surplus adalah perpindahan kas fisik ke bank pada tanggal setoran.
    // Saldo laci berkurang, sementara jurnal mencatat saldo bank bertambah.
    if (cutoffHarianSurplusSchemaAda($db)) {
        $surplus = $db->prepare("SELECT COUNT(*),COALESCE(SUM(nominal),0) FROM kas_setoran_surplus WHERE tanggal=? AND status='tercatat'");
        $surplus->execute([$tanggal]);
        $surplusRow = $surplus->fetch(PDO::FETCH_NUM) ?: [0,0];
        $data['surplus_setor']['count'] = (int)$surplusRow[0];
        $data['surplus_setor']['amount'] = (float)$surplusRow[1];
        $totalKeluarKas += (float)$surplusRow[1];
    }

    return [
        'items'=>$data,
        // Gross penerimaan tetap terlihat; transfer ditampilkan terpisah dan dikeluarkan
        // dari saldo laci pada saldo_kas_bersih.
        'total_masuk'=>$totalMasukKas,
        'total_masuk_tunai'=>max(0.0,$totalMasukKas-$transferMasuk),
        'total_keluar'=>$totalKeluarKas,
        'transfer_non_tunai'=>$transferMasuk,
        'saldo_kas_bersih'=>($totalMasukKas-$transferMasuk)-$totalKeluarKas,
        'test_fixture'=>$testFixture,
    ];
}

function cutoffHarianSurplusSchemaAda(PDO $db): bool
{
    $q = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kas_setoran_surplus'");
    return (int)$q->fetchColumn() > 0;
}

/** Return the only permitted opening balance for a cutoff date, or null if blocked. */
function cutoffHarianSaldoAwal(PDO $db, string $tanggal): ?float
{
    $opening = $db->prepare('SELECT id,tanggal_efektif,nominal FROM kas_saldo_awal WHERE tanggal_efektif<=? ORDER BY tanggal_efektif DESC,id DESC LIMIT 1');
    $opening->execute([$tanggal]);
    $baseline = $opening->fetch(PDO::FETCH_ASSOC);
    if (!$baseline) return null;

    $cutoff = $db->prepare("SELECT tanggal,status,saldo_fisik FROM teller_cutoff_harian
        WHERE tanggal>=? AND tanggal<? ORDER BY tanggal DESC,id DESC LIMIT 1");
    $cutoff->execute([$baseline['tanggal_efektif'] ?? $tanggal, $tanggal]);
    $previous = $cutoff->fetch(PDO::FETCH_ASSOC);
    if ($previous) {
        if ($previous['status'] !== 'diterima') return null;
        $surplusActivity = cutoffHarianSurplusSchemaAda($db)
            ? " + (SELECT COUNT(*) FROM kas_setoran_surplus ss WHERE ss.tanggal>? AND ss.tanggal<? AND ss.status='tercatat')"
            : '';
        $activity = $db->prepare("SELECT
            (SELECT COUNT(*) FROM kas k LEFT JOIN kas_saldo_awal sa ON sa.kas_id=k.id
             WHERE DATE(k.tanggal)>? AND DATE(k.tanggal)<? AND sa.id IS NULL)
            + (SELECT COUNT(*) FROM pinjaman p WHERE p.tanggal_pencairan>? AND p.tanggal_pencairan<? AND p.status IN ('aktif','lunas','macet','reschedule'))".$surplusActivity);
        $activityParams=[$previous['tanggal'],$tanggal,$previous['tanggal'],$tanggal];
        if ($surplusActivity!=='') array_push($activityParams,$previous['tanggal'],$tanggal);
        $activity->execute($activityParams);
        if ((int)$activity->fetchColumn() > 0) return null;
        return (float)$previous['saldo_fisik'];
    }

    // Opening hanya menjadi saldo awal bila belum ada aktivitas operasional pada
    // hari-hari sesudahnya. Jika ada aktivitas tanpa Cut Off yang disetujui, blokir.
    if ((string)$baseline['tanggal_efektif'] < $tanggal) {
        $surplusActivity = cutoffHarianSurplusSchemaAda($db)
            ? " + (SELECT COUNT(*) FROM kas_setoran_surplus ss WHERE ss.tanggal>=? AND ss.tanggal<? AND ss.status='tercatat')"
            : '';
        $activity = $db->prepare("SELECT
            (SELECT COUNT(*) FROM kas k LEFT JOIN kas_saldo_awal sa ON sa.kas_id=k.id
             WHERE DATE(k.tanggal)>=? AND DATE(k.tanggal)<? AND sa.id IS NULL)
            + (SELECT COUNT(*) FROM pinjaman p WHERE p.tanggal_pencairan>=? AND p.tanggal_pencairan<? AND p.status IN ('aktif','lunas','macet','reschedule'))".$surplusActivity);
        $activityParams=[$baseline['tanggal_efektif'],$tanggal,$baseline['tanggal_efektif'],$tanggal];
        if ($surplusActivity!=='') array_push($activityParams,$baseline['tanggal_efektif'],$tanggal);
        $activity->execute($activityParams);
        if ((int)$activity->fetchColumn() > 0) return null;
    }

    // Pada hari efektif (atau hari kosong tanpa mutasi), saldo pembukaan dibawa.
    return (float)$baseline['nominal'];
}

function cutoffHarianTanggalSaldoAwal(PDO $db, string $tanggal): ?string
{
    $q = $db->prepare('SELECT tanggal_efektif FROM kas_saldo_awal WHERE tanggal_efektif<=? ORDER BY tanggal_efektif DESC,id DESC LIMIT 1');
    $q->execute([$tanggal]);
    $value = $q->fetchColumn();
    return $value === false ? null : (string)$value;
}

function cutoffHarianSchemaAda(PDO $db): bool
{
    $q = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='teller_cutoff_harian' AND COLUMN_NAME IN ('shift','lpm','alasan_penolakan')");
    return (int)$q->fetchColumn() === 3;
}

function cutoffHarianSaldoAwalSchemaAda(PDO $db): bool
{
    $q = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('kas_saldo_awal','kas_percobaan_arsip','kas_reset_harian_log')");
    return (int)$q->fetchColumn() === 3;
}
