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
    $rows = $db->prepare("SELECT k.jenis,k.jumlah,k.keterangan,t.jenis_transaksi,js.kode_jenis
        FROM kas k
        LEFT JOIN transaksi t ON t.id=k.transaksi_id
        LEFT JOIN jenis_simpanan js ON js.id=t.jenis_simpanan_id
        WHERE DATE(k.tanggal)=? AND k.jumlah>0
          AND COALESCE(k.keterangan,'') NOT LIKE '%DIBATALKAN%'
        ORDER BY k.id");
    $rows->execute([$tanggal]);
    $data = [
        'angsuran'=>['label'=>'Angsuran Masuk (Tunai + Transfer)','count'=>0,'amount'=>0.0],
        'simpanan'=>['label'=>'Simpanan Masuk (Pokok/Wajib/Sukarela)','count'=>0,'amount'=>0.0],
        'pencairan'=>['label'=>'Pencairan Pinjaman Baru (Keluar)','count'=>0,'amount'=>0.0],
        'penarikan'=>['label'=>'Penarikan Simpanan (Keluar)','count'=>0,'amount'=>0.0],
        'denda'=>['label'=>'Biaya Admin / Denda Masuk','count'=>0,'amount'=>0.0],
        'lain_masuk'=>['label'=>'Penerimaan Kas Lain','count'=>0,'amount'=>0.0],
        'lain_keluar'=>['label'=>'Pengeluaran Kas Lain','count'=>0,'amount'=>0.0],
    ];
    $totalMasukKas = 0.0;
    $totalKeluarKas = 0.0;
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
            if (stripos($description, 'Pembayaran denda') !== false) $key = 'denda';
            elseif (stripos($description, 'Pembayaran angsuran') !== false || $code === 'ANG') $key = 'angsuran';
            elseif ($type === 'setoran' && !in_array($code, ['ANG','BONUS','SHU'], true)) $key = 'simpanan';
            else $key = 'lain_masuk';
        } elseif ($direction === 'keluar') {
            $totalKeluarKas += $amount;
            if (stripos($description, 'Pencairan Pinjaman') !== false) {
                $key = 'pencairan';
                $pencairanDalamKas += $amount;
            } elseif ($type === 'penarikan' && !in_array($code, ['BONUS','SHU'], true)) $key = 'penarikan';
            else $key = 'lain_keluar';
        }
        if ($key !== null) {
            $data[$key]['count']++;
            $data[$key]['amount'] += $amount;
        }
    }

    $pencairan = $db->prepare("SELECT COUNT(*),COALESCE(SUM(jumlah_pinjaman),0)
        FROM pinjaman WHERE tanggal_pencairan=?");
    $pencairan->execute([$tanggal]);
    $pencairanRow = $pencairan->fetch(PDO::FETCH_NUM) ?: [0,0];
    $data['pencairan']['count'] = max((int)$pencairanRow[0], (int)$data['pencairan']['count']);
    $data['pencairan']['amount'] = max((float)$pencairanRow[1], (float)$data['pencairan']['amount']);

    // Metode transfer ditampilkan terpisah dan dikeluarkan dari uang fisik di laci.
    // FIFO mengacu ke tanggal buku kas; transaksi lama tanpa tautan kas memakai tanggal pencatatan.
    $transfer = $db->prepare("SELECT COALESCE(SUM(lp.jumlah),0)
        FROM layanan_pembayaran lp
        LEFT JOIN pembayaran_angsuran pa ON pa.id=lp.pembayaran_angsuran_id
        LEFT JOIN kas k ON k.transaksi_id=COALESCE(lp.transaksi_id,pa.transaksi_id)
        WHERE lp.metode='transfer' AND lp.dibatalkan_at IS NULL
          AND ((k.id IS NOT NULL AND DATE(k.tanggal)=?) OR (k.id IS NULL AND DATE(lp.created_at)=?))");
    $transfer->execute([$tanggal,$tanggal]);
    $transferMasuk = (float)$transfer->fetchColumn();
    $transferDenda = $db->prepare("SELECT COALESCE(SUM(b.jumlah),0)
        FROM layanan_bayar_denda b JOIN kas k ON k.transaksi_id=b.transaksi_id
        WHERE b.metode='transfer' AND DATE(k.tanggal)=? AND k.jumlah>0");
    $transferDenda->execute([$tanggal]);
    $transferMasuk += (float)$transferDenda->fetchColumn();

    $totalMasuk = $totalMasukKas;
    // Pencairan biasanya dibaca dari tabel pinjaman. Jika juga masuk ke buku kas,
    // hitung nilai sumber yang lebih besar satu kali saja agar tidak dobel.
    $totalKeluar = $totalKeluarKas - $pencairanDalamKas + $data['pencairan']['amount'];
    return [
        'items'=>$data,
        'total_masuk'=>$totalMasuk,
        'total_keluar'=>$totalKeluar,
        'transfer_non_tunai'=>$transferMasuk,
        'saldo_kas_bersih'=>$totalMasuk-$transferMasuk-$totalKeluar,
        'test_fixture'=>$testFixture,
    ];
}

function cutoffHarianSaldoAwal(PDO $db, string $tanggal): ?float
{
    $q = $db->prepare("SELECT saldo_fisik FROM teller_cutoff_harian
        WHERE tanggal<? ORDER BY tanggal DESC,id DESC LIMIT 1");
    $q->execute([$tanggal]);
    $value = $q->fetchColumn();
    return $value === false ? null : (float)$value;
}

function cutoffHarianSchemaAda(PDO $db): bool
{
    $q = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='teller_cutoff_harian' AND COLUMN_NAME IN ('shift','lpm','alasan_penolakan')");
    return (int)$q->fetchColumn() === 3;
}
