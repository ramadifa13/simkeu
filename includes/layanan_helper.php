<?php
// Aturan layanan pinjaman dipakai bersama oleh Admin dan Teller.
function layananEscape($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }

function nomorWhatsApp($nomor) {
    $nomor = preg_replace('/[^0-9]/', '', (string) $nomor);
    if (substr($nomor, 0, 1) === '0') $nomor = '62' . substr($nomor, 1);
    elseif (substr($nomor, 0, 1) === '8') $nomor = '62' . $nomor;
    return preg_match('/^[1-9][0-9]{7,14}$/D', $nomor) ? $nomor : '';
}
function tombolWhatsApp($nomor, $pesan = '', $label = 'WhatsApp') {
    $nomor = nomorWhatsApp($nomor);
    if (!$nomor) return '';
    $iconOnly = trim((string)$label) === '';
    $class = $iconOnly
        ? 'btn btn-sm btn-outline-success service-wa-button ui-wa-icon'
        : 'btn btn-sm btn-outline-success mt-1 service-wa-button';
    $inner = $iconOnly
        ? '<i class="ti ti-brand-whatsapp" aria-hidden="true"></i><span class="visually-hidden">WhatsApp</span>'
        : '<i class="ti ti-brand-whatsapp me-1" aria-hidden="true"></i>' . layananEscape($label);
    return '<a class="' . $class . '" target="_blank" rel="noopener noreferrer" title="WhatsApp" aria-label="WhatsApp" href="https://wa.me/' . $nomor . '?text=' . rawurlencode($pesan) . '">' . $inner . '</a>';
}
function statusKolektibilitas($hari) {
    $hari = max(0, (int) $hari);
    // [label, bootstrap bg class] — kontras teks diatur CSS .ui-shell .badge
    if ($hari === 0) return ['KOL 1 - Lancar', 'success'];
    if ($hari <= 90) return ['KOL 2 - Dalam Perhatian Khusus', 'warning'];
    if ($hari <= 120) return ['KOL 3 - Kurang Lancar', 'warning'];
    if ($hari <= 180) return ['KOL 4 - Diragukan', 'danger'];
    return ['KOL 5 - Macet', 'dark'];
}

function statusKolektibilitasBadgeHtml($hari): string {
    [$label, $warna] = statusKolektibilitas($hari);
    $extra = ($warna === 'warning') ? ' text-dark' : '';
    return '<span class="badge bg-' . $warna . $extra . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
}
function layananToken() {
    if (empty($_SESSION['layanan_csrf'])) $_SESSION['layanan_csrf'] = bin2hex(random_bytes(32));
    return '<input type="hidden" name="csrf" value="' . layananEscape($_SESSION['layanan_csrf']) . '">';
}
function layananValidasiToken() {
    $token=$_POST['csrf'] ?? '';
    if (!is_string($token) || empty($_SESSION['layanan_csrf']) || !hash_equals($_SESSION['layanan_csrf'], $token)) {
        throw new Exception('Sesi formulir tidak valid. Muat ulang halaman.');
    }
}
function sinkronkanProteksiUpload() {
    if (function_exists('pastikanFolderUpload')) {
        foreach (['anggota', 'jaminan_kembali', 'pembayaran', 'jaminan', 'pencairan', 'perjanjian', 'profil', 'logo'] as $sub) {
            try {
                pastikanFolderUpload($sub);
            } catch (Exception $e) {
                // Jangan gagalkan halaman layanan hanya karena folder belum bisa dibuat.
            }
        }
        return;
    }
    $root = dirname(__DIR__) . '/uploads';
    if (!is_dir($root) && !@mkdir($root, 0755, true) && !is_dir($root)) {
        return;
    }
    $template = $root . '/anggota/.htaccess';
    if (!file_exists($template)) return;
    foreach (['jaminan_kembali', 'pembayaran', 'jaminan', 'pencairan'] as $sub) {
        $dir = $root . '/' . $sub;
        if (!is_dir($dir)) continue;
        $ht = $dir . '/.htaccess';
        if (!file_exists($ht)) {
            @copy($template, $ht);
        } else {
            $isi = @file_get_contents($ht);
            if ($isi !== false && strpos($isi, 'Require all denied') !== false && strpos($isi, 'FilesMatch') === false) {
                @copy($template, $ht);
            }
        }
    }
}

function layananSiap($db) {
    sinkronkanProteksiUpload();
    static $cache=[];$key=spl_object_hash($db);
    if (!array_key_exists($key,$cache)) $cache[$key]=kolomAda($db,'layanan_audit','aksi')
        && kolomAda($db,'layanan_pembayaran','dibatalkan_at')
        && kolomAda($db,'layanan_bayar_denda','denda_akhir')
        && kolomAda($db,'layanan_pengaturan','denda_jaminan_per_juta')
        && kolomAda($db,'layanan_pengaturan','bonus_persen')
        && kolomAda($db,'layanan_lelang','kredit')
        && kolomAda($db,'layanan_pembayaran','bunga_diskon')
        && kolomAda($db,'layanan_pengajuan_hapus_denda','aktif');
    return $cache[$key];
}

/**
 * Setelah Reset Total, baris layanan_pengaturan id=1 hilang.
 * Pastikan selalu ada default agar tab denda/WA tidak error.
 */
function layananTemplateSuratLunasDefault() {
    return "SURAT KETERANGAN LUNAS\n\n"
        . "Dengan ini dinyatakan bahwa pinjaman {norek} atas nama {nama} telah LUNAS pada {tanggal}.\n"
        . "Seluruh kewajiban pokok, bunga, dan denda terkait pinjaman tersebut telah diselesaikan.";
}

function layananPastikanPengaturan($db) {
    if (!layananSiap($db)) {
        return false;
    }
    $waDenda = 'Yth {nama}, Anda telat {hari} hari, denda Rp {denda}. Mohon segera dibayar.';
    $waLunas = 'Yth {nama}, Selamat pinjaman {norek} LUNAS. Silakan hubungi kantor untuk pengambilan jaminan.';
    $surat = layananTemplateSuratLunasDefault();
    $bast = 'Jaminan pinjaman {norek} telah diperiksa fisiknya dan diserahkan kepada {nama} pada {tanggal}.';
    $ada = $db->query('SELECT id FROM layanan_pengaturan WHERE id=1')->fetchColumn();
    if (!$ada) {
        $db->prepare(
            'INSERT INTO layanan_pengaturan
             (id, diskon_pelunasan, pemutihan, wa_denda, wa_lunas, denda_jaminan_per_juta, surat_lunas, bast_jaminan, bonus_persen)
             VALUES (1, 10, 1, ?, ?, 10000, ?, ?, 0)'
        )->execute([$waDenda, $waLunas, $surat, $bast]);
        return true;
    }
    // Setelah reset/import parsial, template bisa string kosong — isi ulang default.
    $db->prepare(
        "UPDATE layanan_pengaturan SET
            surat_lunas = CASE WHEN TRIM(COALESCE(surat_lunas,''))='' THEN ? ELSE surat_lunas END,
            bast_jaminan = CASE WHEN TRIM(COALESCE(bast_jaminan,''))='' THEN ? ELSE bast_jaminan END
         WHERE id=1"
    )->execute([$surat, $bast]);
    return true;
}

/**
 * Jenis penutupan pinjaman untuk laporan/badge.
 * @return array{0:string,1:string} [label, bootstrap bg class]
 */
function layananJenisPenutupan(PDO $db, $pinjamanId) {
    $pinjamanId = (int) $pinjamanId;
    $pl = $db->prepare("SELECT id FROM layanan_pelunasan WHERE pinjaman_id=? AND status='selesai' LIMIT 1");
    $pl->execute([$pinjamanId]);
    if ($pl->fetchColumn()) {
        return ['Dipercepat', 'info'];
    }
    $ada = $db->prepare("SELECT COUNT(*) FROM angsuran WHERE pinjaman_id=? AND cara_bayar='pelunasan'");
    $ada->execute([$pinjamanId]);
    if ((int) $ada->fetchColumn() > 0) {
        return ['Pelunasan', 'success'];
    }
    $pd = $db->prepare('SELECT COUNT(*) FROM pelunasan_dini WHERE pinjaman_id=?');
    $pd->execute([$pinjamanId]);
    if ((int) $pd->fetchColumn() > 0) {
        return ['Pelunasan', 'success'];
    }
    return ['Lunas normal', 'secondary'];
}

/** Label status cicilan dari cara_bayar. */
function layananLabelCaraBayar($status, $caraBayar) {
    $status = strtolower(trim((string) $status));
    if ($status !== 'lunas') {
        $map = [
            'belum_bayar' => 'Belum bayar',
            'telat' => 'Telat',
            'sebagian' => 'Sebagian',
        ];
        return [$map[$status] ?? ucwords(str_replace('_', ' ', $status)), $status === 'telat' ? 'danger' : 'warning'];
    }
    $cara = strtolower(trim((string) $caraBayar));
    if ($cara === 'pelunasan') {
        return ['Pelunasan', 'success'];
    }
    return ['Lunas normal', 'primary'];
}

/**
 * Label ketepatan jadwal cicilan (terpisah dari status pembayaran).
 * @return array{0:string,1:string} [label, tone]
 */
function layananLabelKetepatanCicilan(array $angsuran, int $hariTelat): array {
    $sudahBayar = !empty($angsuran['tanggal_bayar']) || strtolower((string)($angsuran['status'] ?? '')) === 'lunas';
    if (!$sudahBayar && $hariTelat === 0) {
        return ['Belum jatuh tempo', 'info'];
    }
    if ($hariTelat === 0) {
        return ['Tepat waktu', 'success'];
    }
    if ($hariTelat <= 3) {
        return [$hariTelat . ' hari terlambat', 'warning'];
    }
    return [$hariTelat . ' hari terlambat', 'danger'];
}
function layananSimpanFoto($foto, $folder) {
    if (!in_array($folder, ['pembayaran', 'jaminan_kembali'], true)) {
        throw new Exception('Folder bukti tidak valid.');
    }
    return simpanFotoUpload($foto, $folder);
}
function layananPrioritasLayak($db,$anggota) {
    $s=$db->prepare("SELECT p.id, (SELECT COUNT(*) FROM angsuran a WHERE a.pinjaman_id=p.id AND (a.status<>'lunas' OR a.tanggal_bayar IS NULL OR DATE(a.tanggal_bayar)>a.tanggal_jatuh_tempo)) telat FROM pinjaman p WHERE p.anggota_id=? AND p.status='lunas' AND EXISTS(SELECT 1 FROM angsuran ax WHERE ax.pinjaman_id=p.id) ORDER BY p.tanggal_lunas DESC,p.id DESC LIMIT 2");
    $s->execute([$anggota]);$rows=$s->fetchAll(PDO::FETCH_ASSOC);
    return count($rows)===2 && !(int)$rows[0]['telat'] && !(int)$rows[1]['telat'];
}
function layananAudit($db, $pinjaman, $aksi, $detail) {
    $db->prepare('INSERT INTO layanan_audit (pinjaman_id,user_id,aksi,detail) VALUES (?,?,?,?)')
        ->execute([$pinjaman, $_SESSION['user_id'], $aksi, $detail]);
}

/** Jumlah pekerjaan pinjaman yang perlu terlihat tanpa membuka submenu. */
function layananHitungNotifikasi($db, $role, $userId = 0) {
    $hasil = [
        'pengajuan'=>0, 'persetujuan'=>0, 'pencairan'=>0, 'pembatalan'=>0,
        'hapus_denda'=>0, 'pelunasan_dini'=>0, 'jaminan_kembali'=>0,
        'tunda_cair'=>0, 'tc_ditolak'=>0, 'prioritas'=>0, 'laporan_macet'=>0, 'pembayaran_denda'=>0, 'layanan'=>0, 'total'=>0,
        'pelunasan_disetujui'=>0, 'jaminan_disetujui'=>0,
        'pengajuan_menunggu'=>0, 'pengajuan_disetujui'=>0, 'pengajuan_ditolak'=>0, 'pengajuan_dicairkan'=>0, 'pengajuan_batal_cair'=>0,
        'jatuh_tempo'=>0, 'terlambat'=>0, 'denda_tertunggak'=>0,
        'anggota_pengajuan'=>0, 'anggota_pencairan'=>0, 'anggota_batal_cair'=>0, 'anggota_jatuh_tempo'=>0,
        'anggota_terlambat'=>0, 'anggota_denda'=>0, 'anggota_jaminan'=>0,
        'transfer_menunggu'=>0, 'mutasi_menunggu'=>0, 'mutasi_keputusan'=>0, 'transfer_status'=>0,
        'cutoff_menunggu'=>0, 'cutoff_disetujui'=>0, 'cutoff_ditolak'=>0,
    ];
    if ($role === 'anggota') {
        $anggota=$db->prepare('SELECT id FROM anggota WHERE user_id=? LIMIT 1');
        $anggota->execute([(int)$userId]);$anggotaId=(int)$anggota->fetchColumn();
        if (!$anggotaId) return $hasil;
        $queries=[
            'anggota_pengajuan'=>"SELECT COUNT(*) FROM pengajuan_pinjaman WHERE anggota_id=? AND status='menunggu'",
            'anggota_pencairan'=>"SELECT COUNT(*) FROM pengajuan_pinjaman pp WHERE pp.anggota_id=? AND pp.status='disetujui' AND NOT EXISTS(SELECT 1 FROM pinjaman p WHERE p.pengajuan_id=pp.id)",
            'anggota_batal_cair'=>"SELECT COUNT(*) FROM pengajuan_pinjaman WHERE anggota_id=? AND status='batal_cair'",
            'anggota_jatuh_tempo'=>"SELECT COUNT(*) FROM angsuran a JOIN pinjaman p ON p.id=a.pinjaman_id WHERE p.anggota_id=? AND p.status='aktif' AND a.status<>'lunas' AND a.tanggal_jatuh_tempo BETWEEN CURDATE() AND DATE_ADD(CURDATE(),INTERVAL 7 DAY)",
            'anggota_terlambat'=>"SELECT COUNT(*) FROM angsuran a JOIN pinjaman p ON p.id=a.pinjaman_id WHERE p.anggota_id=? AND p.status='aktif' AND a.status<>'lunas' AND a.tanggal_jatuh_tempo<CURDATE()",
            'anggota_denda'=>"SELECT COUNT(*) FROM angsuran a JOIN pinjaman p ON p.id=a.pinjaman_id WHERE p.anggota_id=? AND a.status<>'lunas' AND a.denda>COALESCE((SELECT SUM(b.jumlah) FROM layanan_bayar_denda b WHERE b.angsuran_id=a.id),0)",
            'anggota_jaminan'=>"SELECT COUNT(*) FROM layanan_jaminan_kembali k JOIN pinjaman p ON p.id=k.pinjaman_id WHERE p.anggota_id=? AND k.status IN ('menunggu','pengecekan','disetujui','ditolak','diserahkan')",
            'transfer_status'=>"SELECT COUNT(*) FROM pembayaran_angsuran WHERE anggota_id=? AND jenis='anggota' AND metode='transfer' AND status IN ('diterima','ditolak')",
        ];
        foreach($queries as $key=>$sql){$stmt=$db->prepare($sql);$stmt->execute([$anggotaId]);$hasil[$key]=(int)$stmt->fetchColumn();}
        $hasil['detail'] = [
            'anggota_pengajuan' => (int)$db->query("SELECT id FROM pengajuan_pinjaman WHERE anggota_id=".(int)$anggotaId." AND status='menunggu' ORDER BY id DESC LIMIT 1")->fetchColumn(),
            'anggota_pencairan' => (int)$db->query("SELECT pp.id FROM pengajuan_pinjaman pp WHERE pp.anggota_id=".(int)$anggotaId." AND pp.status='disetujui' AND NOT EXISTS(SELECT 1 FROM pinjaman p WHERE p.pengajuan_id=pp.id) ORDER BY pp.id DESC LIMIT 1")->fetchColumn(),
            'anggota_batal_cair' => (int)$db->query("SELECT id FROM pengajuan_pinjaman WHERE anggota_id=".(int)$anggotaId." AND status='batal_cair' ORDER BY tanggal_persetujuan DESC, id DESC LIMIT 1")->fetchColumn(),
            'anggota_jaminan' => (int)$db->query("SELECT k.pinjaman_id FROM layanan_jaminan_kembali k JOIN pinjaman p ON p.id=k.pinjaman_id WHERE p.anggota_id=".(int)$anggotaId." AND k.status IN ('menunggu','pengecekan','disetujui','ditolak','diserahkan') ORDER BY COALESCE(k.diperiksa_at,k.diserahkan_at) DESC,k.id DESC LIMIT 1")->fetchColumn(),
            'transfer_status' => (int)$db->query("SELECT id FROM pembayaran_angsuran WHERE anggota_id=".(int)$anggotaId." AND jenis='anggota' AND metode='transfer' AND status IN ('diterima','ditolak') ORDER BY diverifikasi_pada DESC,id DESC LIMIT 1")->fetchColumn(),
        ];
        $hasil['total']=array_sum(array_intersect_key($hasil,$queries));
        return $hasil;
    }
    $hasil['pengajuan']=(int)$db->query("SELECT COUNT(*) FROM pengajuan_pinjaman WHERE status='menunggu'")->fetchColumn();
    $hasil['persetujuan']=$hasil['pengajuan'];
    $hasil['pencairan']=(int)$db->query("SELECT COUNT(*) FROM pengajuan_pinjaman pp WHERE pp.status='disetujui' AND NOT EXISTS(SELECT 1 FROM pinjaman p WHERE p.pengajuan_id=pp.id)")->fetchColumn();
    $hasil['jatuh_tempo']=(int)$db->query("SELECT COUNT(*) FROM angsuran a JOIN pinjaman p ON p.id=a.pinjaman_id WHERE p.status='aktif' AND a.status<>'lunas' AND a.tanggal_jatuh_tempo BETWEEN CURDATE() AND DATE_ADD(CURDATE(),INTERVAL 7 DAY)")->fetchColumn();
    $hasil['terlambat']=(int)$db->query("SELECT COUNT(*) FROM angsuran a JOIN pinjaman p ON p.id=a.pinjaman_id WHERE p.status='aktif' AND a.status<>'lunas' AND a.tanggal_jatuh_tempo<CURDATE()")->fetchColumn();
    $hasil['denda_tertunggak']=(int)$db->query("SELECT COUNT(*) FROM angsuran a JOIN pinjaman p ON p.id=a.pinjaman_id WHERE p.status='aktif' AND a.status<>'lunas' AND a.denda>COALESCE((SELECT SUM(b.jumlah) FROM layanan_bayar_denda b WHERE b.angsuran_id=a.id),0)")->fetchColumn();
    if ($role === 'admin') {
        // Pencairan dan penagihan adalah tindakan Teller, sehingga tidak menjadi notifikasi Admin.
        $hasil['pencairan']=0;$hasil['jatuh_tempo']=0;$hasil['terlambat']=0;$hasil['denda_tertunggak']=0;
        $hasil['pembatalan']=function_exists('jumlahPengajuanPembatalan') ? (int)jumlahPengajuanPembatalan($db) : 0;
        foreach ([
            'tunda_cair'=>'layanan_tunda_cair',
            'hapus_denda'=>'layanan_pengajuan_hapus_denda',
            'pelunasan_dini'=>'layanan_pelunasan',
            'jaminan_kembali'=>'layanan_jaminan_kembali',
            'prioritas'=>'layanan_prioritas',
            'laporan_macet'=>'layanan_laporan_macet',
        ] as $key=>$table) {
            $hasil[$key]=(int)$db->query("SELECT COUNT(*) FROM $table WHERE status='menunggu'")->fetchColumn();
            $hasil['layanan']+=$hasil[$key];
        }
        $hasil['pembayaran_denda']=(int)$db->query('SELECT COUNT(*) FROM layanan_bayar_denda WHERE approved_by IS NULL')->fetchColumn();
        $hasil['layanan']+=$hasil['pembayaran_denda'];
        $hasil['transfer_menunggu']=(int)$db->query("SELECT COUNT(*) FROM pembayaran_angsuran WHERE jenis='anggota' AND metode='transfer' AND status='menunggu'")->fetchColumn();
        $hasil['mutasi_menunggu']=(int)$db->query("SELECT COUNT(*) FROM pengajuan_mutasi_angsuran WHERE jenis='hari' AND status='menunggu'")->fetchColumn();
        $hasil['cutoff_menunggu']=(int)$db->query("SELECT COUNT(*) FROM teller_cutoff_harian WHERE status='terkirim'")->fetchColumn();
        // Persetujuan adalah tampilan dari pengajuan yang sama, jadi jangan dihitung dua kali.
        $hasil['total']=$hasil['persetujuan']+$hasil['pembatalan']+$hasil['layanan']+$hasil['transfer_menunggu']+$hasil['mutasi_menunggu']+$hasil['cutoff_menunggu'];
        $hasil['detail'] = [
            'persetujuan'=>(int)$db->query("SELECT id FROM pengajuan_pinjaman WHERE status='menunggu' ORDER BY id DESC LIMIT 1")->fetchColumn(),
            'pembatalan'=>(int)$db->query("SELECT x.pinjaman_id FROM pengajuan_pembatalan_angsuran pb JOIN angsuran x ON x.id=pb.angsuran_id WHERE pb.status='menunggu' ORDER BY pb.id DESC LIMIT 1")->fetchColumn(),
            'pembayaran_denda'=>(int)$db->query("SELECT pinjaman_id FROM layanan_bayar_denda WHERE approved_by IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn(),
            'transfer_menunggu'=>(int)$db->query("SELECT id FROM pembayaran_angsuran WHERE jenis='anggota' AND metode='transfer' AND status='menunggu' ORDER BY dibuat_pada LIMIT 1")->fetchColumn(),
            'mutasi_menunggu'=>(int)$db->query("SELECT id FROM pengajuan_mutasi_angsuran WHERE jenis='hari' AND status='menunggu' ORDER BY diajukan_pada LIMIT 1")->fetchColumn(),
            'cutoff_menunggu'=>(int)$db->query("SELECT id FROM teller_cutoff_harian WHERE status='terkirim' ORDER BY tanggal,id LIMIT 1")->fetchColumn(),
        ];
        foreach (['tunda_cair'=>'layanan_tunda_cair','hapus_denda'=>'layanan_pengajuan_hapus_denda','pelunasan_dini'=>'layanan_pelunasan','jaminan_kembali'=>'layanan_jaminan_kembali','prioritas'=>'layanan_prioritas','laporan_macet'=>'layanan_laporan_macet'] as $key=>$table) {
            $col = $key === 'tunda_cair' ? 'id' : 'pinjaman_id';
            $hasil['detail'][$key]=(int)$db->query("SELECT $col FROM $table WHERE status='menunggu' ORDER BY id DESC LIMIT 1")->fetchColumn();
        }
    } else {
        // Persetujuan pengajuan adalah tindakan Admin, bukan Teller.
        $hasil['pengajuan']=0;$hasil['persetujuan']=0;
        $keputusan=function_exists('jumlahKeputusanPembatalanTeller')
            ? jumlahKeputusanPembatalanTeller($db,(int)$userId) : ['disetujui'=>0,'ditolak'=>0];
        $hasil['pembatalan']=(int)($keputusan['disetujui']??0)+(int)($keputusan['ditolak']??0);
        $stmt=$db->prepare("SELECT COUNT(*) FROM layanan_pelunasan WHERE user_id=? AND status='disetujui'");$stmt->execute([(int)$userId]);$hasil['pelunasan_disetujui']=(int)$stmt->fetchColumn();
        $stmt=$db->prepare("SELECT COUNT(*) FROM layanan_jaminan_kembali WHERE user_id=? AND status='disetujui'");$stmt->execute([(int)$userId]);$hasil['jaminan_disetujui']=(int)$stmt->fetchColumn();
        $hasil['transfer_menunggu']=(int)$db->query("SELECT COUNT(*) FROM pembayaran_angsuran WHERE jenis='anggota' AND metode='transfer' AND status='menunggu'")->fetchColumn();
        $stmt=$db->prepare("SELECT COUNT(*) FROM pengajuan_mutasi_angsuran WHERE jenis='hari' AND diajukan_oleh=? AND status IN ('disetujui','ditolak')");$stmt->execute([(int)$userId]);$hasil['mutasi_keputusan']=(int)$stmt->fetchColumn();
        $stmt=$db->prepare("SELECT COUNT(*) FROM teller_cutoff_harian WHERE teller_id=? AND status='diterima' AND diterima_at>=DATE_SUB(NOW(),INTERVAL 7 DAY)");$stmt->execute([(int)$userId]);$hasil['cutoff_disetujui']=(int)$stmt->fetchColumn();
        $stmt=$db->prepare("SELECT COUNT(*) FROM teller_cutoff_harian WHERE teller_id=? AND status='ditolak'");$stmt->execute([(int)$userId]);$hasil['cutoff_ditolak']=(int)$stmt->fetchColumn();
        foreach (['menunggu','disetujui','ditolak','dicairkan','batal_cair'] as $statusPengajuan) {
            $stmt=$db->prepare('SELECT COUNT(*) FROM pengajuan_pinjaman WHERE user_id=? AND status=?');
            $stmt->execute([(int)$userId,$statusPengajuan]);
            $hasil['pengajuan_'.$statusPengajuan]=(int)$stmt->fetchColumn();
        }
        $stmtTcDitolak = $db->prepare("SELECT COUNT(*) FROM layanan_tunda_cair tc JOIN pengajuan_pinjaman pp ON pp.id=tc.pengajuan_id WHERE tc.user_id=? AND tc.status='ditolak' AND pp.status='disetujui' AND NOT EXISTS (SELECT 1 FROM pinjaman p WHERE p.pengajuan_id=pp.id)");
        $stmtTcDitolak->execute([(int)$userId]);
        $hasil['tc_ditolak']=(int)$stmtTcDitolak->fetchColumn();
        $hasil['total']=$hasil['pencairan']+$hasil['pembatalan']+$hasil['pelunasan_disetujui']+$hasil['jaminan_disetujui']+$hasil['tc_ditolak']+$hasil['jatuh_tempo']+$hasil['terlambat']+$hasil['denda_tertunggak']+$hasil['pengajuan_menunggu']+$hasil['pengajuan_disetujui']+$hasil['pengajuan_ditolak']+$hasil['pengajuan_dicairkan']+$hasil['pengajuan_batal_cair']+$hasil['transfer_menunggu']+$hasil['mutasi_keputusan']+$hasil['cutoff_disetujui']+$hasil['cutoff_ditolak'];
        $stmtTcDitolakDetail = $db->prepare("SELECT pp.id FROM layanan_tunda_cair tc JOIN pengajuan_pinjaman pp ON pp.id=tc.pengajuan_id WHERE tc.user_id=? AND tc.status='ditolak' AND pp.status='disetujui' AND NOT EXISTS (SELECT 1 FROM pinjaman p WHERE p.pengajuan_id=pp.id) ORDER BY tc.diputuskan_at DESC, tc.id DESC LIMIT 1");
        $stmtTcDitolakDetail->execute([(int)$userId]);
        $hasil['detail'] = [
            'pencairan'=>(int)$db->query("SELECT pp.id FROM pengajuan_pinjaman pp WHERE pp.status='disetujui' AND NOT EXISTS(SELECT 1 FROM pinjaman p WHERE p.pengajuan_id=pp.id) ORDER BY pp.id DESC LIMIT 1")->fetchColumn(),
            'tc_ditolak'=>(int)$stmtTcDitolakDetail->fetchColumn(),
            'transfer_menunggu'=>(int)$db->query("SELECT id FROM pembayaran_angsuran WHERE jenis='anggota' AND metode='transfer' AND status='menunggu' ORDER BY dibuat_pada LIMIT 1")->fetchColumn(),
        ];
        $stmt=$db->prepare("SELECT id FROM teller_cutoff_harian WHERE teller_id=? AND status='diterima' AND diterima_at>=DATE_SUB(NOW(),INTERVAL 7 DAY) ORDER BY diterima_at DESC,id DESC LIMIT 1");$stmt->execute([(int)$userId]);$hasil['detail']['cutoff_disetujui']=(int)$stmt->fetchColumn();
        $stmt=$db->prepare("SELECT id FROM teller_cutoff_harian WHERE teller_id=? AND status='ditolak' ORDER BY diterima_at DESC,id DESC LIMIT 1");$stmt->execute([(int)$userId]);$hasil['detail']['cutoff_ditolak']=(int)$stmt->fetchColumn();
        $stmtMutasiKeputusan=$db->prepare("SELECT id FROM pengajuan_mutasi_angsuran WHERE jenis='hari' AND diajukan_oleh=? AND status IN ('disetujui','ditolak') ORDER BY diputuskan_pada DESC,id DESC LIMIT 1");$stmtMutasiKeputusan->execute([(int)$userId]);$hasil['detail']['mutasi_keputusan']=(int)$stmtMutasiKeputusan->fetchColumn();
        foreach (['menunggu','disetujui','ditolak','dicairkan','batal_cair'] as $statusPengajuan) {
            $stmt=$db->prepare('SELECT id FROM pengajuan_pinjaman WHERE user_id=? AND status=? ORDER BY tanggal_persetujuan DESC,id DESC LIMIT 1');
            $stmt->execute([(int)$userId,$statusPengajuan]);
            $hasil['detail']['pengajuan_'.$statusPengajuan]=(int)$stmt->fetchColumn();
        }
    }
    return $hasil;
}
function layananAdmin() {
    if (!isAdmin()) throw new Exception('Tindakan ini hanya untuk Admin.');
}
function layananNominal($value, $bolehNol = false) {
    if (!is_scalar($value) || !preg_match('/^\d{1,12}(\.\d{1,2})?$/D', (string) $value) || (!$bolehNol && (float) $value <= 0)) {
        throw new Exception('Nominal tidak valid. Gunakan angka positif tanpa pemisah ribuan.');
    }
    return round((float) $value, 2);
}
function layananPinjaman($db, $id) {
    $stmt = $db->prepare('SELECT p.*, jp.memerlukan_jaminan FROM pinjaman p JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id WHERE p.id=? FOR UPDATE');
    $stmt->execute([(int) $id]);
    $p = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$p) throw new Exception('Pinjaman tidak ditemukan.');
    return $p;
}
function layananSisa($db, $id, $diskon = 0) {
    $stmt = $db->prepare("SELECT COALESCE(SUM(pokok),0) pokok, COALESCE(SUM(bunga),0) bunga, COALESCE(SUM(denda),0) denda, COUNT(*) jumlah FROM angsuran WHERE pinjaman_id=? AND status<>'lunas'");
    $stmt->execute([$id]);
    $s = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt = $db->prepare("SELECT COALESCE(SUM(b.jumlah),0) FROM layanan_bayar_denda b JOIN angsuran a ON a.id=b.angsuran_id WHERE a.pinjaman_id=? AND a.status<>'lunas'");
    $stmt->execute([$id]);
    $s['denda_dibayar'] = (float) $stmt->fetchColumn();
    $s['diskon_bunga'] = round((float) $s['bunga'] * max(0, min(100, (float) $diskon)) / 100, 2);
    $s['kredit_lelang']=layananKreditLelang($db,$id);
    $s['sebelum_kredit']=round($s['pokok']+$s['bunga']-$s['diskon_bunga']+max(0,$s['denda']-$s['denda_dibayar']),2);
    $s['kredit_terpakai']=min($s['kredit_lelang'],$s['sebelum_kredit']);
    $s['total'] = max(0,round($s['sebelum_kredit']-$s['kredit_terpakai'],2));
    return $s;
}
// Kas dan transaksi selalu dicatat dalam transaksi DB milik pemanggil.
function layananCatatKas($db, $p, $jumlah, $keterangan) {
    $stmt = $db->query("SELECT id FROM jenis_simpanan WHERE kode_jenis='ANG'");
    $jenis = $stmt->fetchColumn();
    if (!$jenis) {
        $db->exec("INSERT INTO jenis_simpanan (kode_jenis,nama_jenis,deskripsi,status) VALUES ('ANG','Pembayaran Angsuran','Pembayaran pinjaman','aktif')");
        $jenis = $db->lastInsertId();
    }
    // Mutex transaksi kas, termasuk ketika tabel kas belum mempunyai baris.
    $db->query('SELECT id FROM koperasi WHERE id=1 FOR UPDATE')->fetchColumn();
    $saldo = (float) $db->query('SELECT saldo_sesudah FROM kas ORDER BY id DESC LIMIT 1 FOR UPDATE')->fetchColumn();
    $kode = 'LYN-' . bin2hex(random_bytes(8));
    $db->prepare("INSERT INTO transaksi (kode_transaksi,anggota_id,jenis_simpanan_id,jenis_transaksi,jumlah,saldo_sebelum,saldo_sesudah,keterangan,user_id,tanggal_transaksi) VALUES (?,?,?,'setoran',?,0,?,?,?,NOW())")
        ->execute([$kode,$p['anggota_id'],$jenis,$jumlah,$jumlah,$keterangan,$_SESSION['user_id']]);
    $id = $db->lastInsertId();
    $db->prepare("INSERT INTO kas (transaksi_id,jenis,jumlah,saldo_sebelum,saldo_sesudah,keterangan,tanggal) VALUES (?,'masuk',?,?,?,?,NOW())")
        ->execute([$id,$jumlah,$saldo,$saldo+$jumlah,$keterangan]);
    $stmt=$db->prepare('SELECT id FROM simpanan WHERE anggota_id=? AND jenis_simpanan_id=? FOR UPDATE');
    $stmt->execute([$p['anggota_id'],$jenis]);$sid=$stmt->fetchColumn();
    if ($sid) $db->prepare('UPDATE simpanan SET saldo=saldo+? WHERE id=?')->execute([$jumlah,$sid]);
    else $db->prepare('INSERT INTO simpanan (anggota_id,jenis_simpanan_id,saldo) VALUES (?,?,?)')->execute([$p['anggota_id'],$jenis,$jumlah]);
    return $id;
}
function layananDaftar($db) {
    return $db->query("SELECT p.*, ag.nama_lengkap,ag.kode_anggota,ag.ktp,ag.foto_ktp,ag.telepon,jp.memerlukan_jaminan,
        (SELECT COALESCE(SUM(ax.jumlah_angsuran),0) FROM angsuran ax WHERE ax.pinjaman_id=p.id) total_balik,
        COALESCE(s.sisa,0) sisa_tagihan, COALESCE(s.denda,0) sisa_denda, COALESCE(s.jumlah,0) sisa_cicilan,
        s.jatuh_tempo, s.terakhir, GREATEST(0,COALESCE(DATEDIFF(CURDATE(),s.jatuh_tempo),0)) hari_telat,
        j.nilai_taksiran,j.status_jaminan,j.foto_barang,j.foto_nasabah_barang,ro.pinjaman_id AS repeat_selesai
        FROM pinjaman p JOIN anggota ag ON ag.id=p.anggota_id JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id
        LEFT JOIN (SELECT pinjaman_id, SUM(jumlah_angsuran+denda) sisa,SUM(jumlah_angsuran) total_balik,SUM(denda) denda,COUNT(*) jumlah,
        MIN(tanggal_jatuh_tempo) jatuh_tempo,MAX(tanggal_jatuh_tempo) terakhir FROM angsuran WHERE status<>'lunas' GROUP BY pinjaman_id) s ON s.pinjaman_id=p.id
        LEFT JOIN layanan_repeat_order ro ON ro.pinjaman_id=p.id LEFT JOIN jaminan_pinjaman j ON j.pinjaman_id=p.id ORDER BY hari_telat DESC,p.id DESC")->fetchAll(PDO::FETCH_ASSOC);
}
