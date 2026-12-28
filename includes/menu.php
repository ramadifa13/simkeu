<?php

function simkeu_menu_for_role(string $role): array
{
    if ($role === 'teller') {
        return [
            ['title' => 'Dashboard', 'icon' => 'ti ti-dashboard', 'href' => 'dashboard.php', 'pages' => ['dashboard.php']],
            [
                'title' => 'Data Anggota', 'icon' => 'ti ti-users',
                'pages' => ['anggota.php', 'tambah_anggota.php', 'detail_anggota.php'],
                'children' => [
                    ['title' => 'Daftar', 'icon' => 'ti ti-list', 'href' => 'anggota.php', 'pages' => ['anggota.php', 'detail_anggota.php', 'tambah_anggota.php']],
                ],
            ],
            [
                'title' => 'Transaksi', 'icon' => 'ti ti-arrows-exchange',
                'pages' => ['setoran.php', 'penarikan.php', 'pembelian.php'],
                'children' => [
                    ['title' => 'Setoran', 'icon' => 'ti ti-cash-banknote', 'href' => 'setoran.php', 'pages' => ['setoran.php']],
                    ['title' => 'Penarikan', 'icon' => 'ti ti-cash-off', 'href' => 'penarikan.php', 'pages' => ['penarikan.php']],
                    ['title' => 'Pembelian', 'icon' => 'ti ti-shopping-cart', 'href' => 'pembelian.php', 'pages' => ['pembelian.php']],
                ],
            ],
            [
                'title' => 'Peminjaman', 'icon' => 'ti ti-cash',
                'pages' => ['pengajuan.php', 'persetujuan.php', 'pencairan.php', 'angsuran.php', 'angsuran_rescheduling.php', 'detail_angsuran.php', 'denda.php', 'pelunasan.php', 'layanan.php', 'detail_layanan.php'],
                'children' => [
                    ['title' => 'Pengajuan', 'icon' => 'ti ti-file-plus', 'href' => 'pengajuan.php', 'pages' => ['pengajuan.php']],
                    ['title' => 'Persetujuan', 'icon' => 'ti ti-file-check', 'href' => 'persetujuan.php', 'pages' => ['persetujuan.php']],
                    ['title' => 'Pencairan', 'icon' => 'ti ti-cash-banknote', 'href' => 'pencairan.php', 'pages' => ['pencairan.php']],
                    ['title' => 'Angsuran', 'icon' => 'ti ti-calendar-due', 'href' => 'angsuran.php', 'pages' => ['angsuran.php', 'detail_angsuran.php']],
                    ['title' => 'Angsuran Reschedule', 'icon' => 'ti ti-calendar-plus', 'href' => 'angsuran_rescheduling.php', 'pages' => ['angsuran_rescheduling.php']],
                    ['title' => 'Denda', 'icon' => 'ti ti-coin', 'href' => 'denda.php', 'pages' => ['denda.php']],
                    ['title' => 'Pelunasan', 'icon' => 'ti ti-flag-check', 'href' => 'pelunasan.php', 'pages' => ['pelunasan.php']],
                    ['title' => 'Macet & Layanan', 'icon' => 'ti ti-alert-triangle', 'href' => 'layanan.php?tab=macet', 'pages' => ['layanan.php', 'detail_layanan.php']],
                ],
            ],
            [
                'title' => 'Fitur & Layanan', 'icon' => 'ti ti-apps',
                'pages' => ['transfer_angsuran.php', 'kol.php', 'lookup_internal.php', 'mutasi_angsuran.php', 'limit_pinjaman.php'],
                'children' => [
                    ['title' => 'Verifikasi Transfer', 'icon' => 'ti ti-building-bank', 'href' => 'transfer_angsuran.php', 'pages' => ['transfer_angsuran.php']],
                    ['title' => 'Monitoring KOL', 'icon' => 'ti ti-chart-dots', 'href' => 'kol.php', 'pages' => ['kol.php']],
                    ['title' => 'Pencocokan Identitas', 'icon' => 'ti ti-id-badge-2', 'href' => 'lookup_internal.php', 'pages' => ['lookup_internal.php']],
                    ['title' => 'Pindah Angsuran', 'icon' => 'ti ti-calendar-cog', 'href' => 'mutasi_angsuran.php?jenis=kelompok', 'pages' => ['mutasi_angsuran.php']],
                    ['title' => 'Limit Pinjaman Anggota', 'icon' => 'ti ti-adjustments', 'href' => 'limit_pinjaman.php', 'pages' => ['limit_pinjaman.php']],
                ],
            ],
            [
                'title' => 'Laporan', 'icon' => 'ti ti-chart-bar',
                'pages' => ['laporan_harian.php', 'laporan_periode.php', 'laporan_simpanan.php', 'laporan_lunas.php', 'laporan_denda.php', 'closing_angsuran.php'],
                'children' => [
                    ['title' => 'Harian', 'icon' => 'ti ti-calendar-stats', 'href' => 'laporan_harian.php', 'pages' => ['laporan_harian.php']],
                    ['title' => 'Keseluruhan / Periode', 'icon' => 'ti ti-calendar-month', 'href' => 'laporan_periode.php', 'pages' => ['laporan_periode.php']],
                    ['title' => 'Simpanan', 'icon' => 'ti ti-pig-money', 'href' => 'laporan_simpanan.php', 'pages' => ['laporan_simpanan.php']],
                    ['title' => 'Laporan Lunas', 'icon' => 'ti ti-circle-check', 'href' => 'laporan_lunas.php', 'pages' => ['laporan_lunas.php']],
                    ['title' => 'Laporan Denda', 'icon' => 'ti ti-receipt-2', 'href' => 'laporan_denda.php', 'pages' => ['laporan_denda.php']],
                    ['title' => 'Closing Angsuran', 'icon' => 'ti ti-calendar-off', 'href' => 'closing_angsuran.php', 'pages' => ['closing_angsuran.php']],
                ],
            ],
            [
                'title' => 'Cut Off', 'icon' => 'ti ti-cash-register',
                'pages' => ['jurnal_harian.php', 'cutoff_harian.php', 'cutoff_mingguan.php', 'cutoff_bulanan.php'],
                'children' => [
                    ['title' => 'Jurnal / Harian', 'icon' => 'ti ti-calendar-event', 'href' => 'jurnal_harian.php', 'pages' => ['jurnal_harian.php', 'cutoff_harian.php']],
                    ['title' => 'Mingguan', 'icon' => 'ti ti-calendar-week', 'href' => 'cutoff_mingguan.php', 'pages' => ['cutoff_mingguan.php']],
                    ['title' => 'Bulanan', 'icon' => 'ti ti-calendar-month', 'href' => 'cutoff_bulanan.php', 'pages' => ['cutoff_bulanan.php']],
                ],
            ],
            [
                'title' => 'Akun', 'icon' => 'ti ti-user-cog',
                'pages' => ['profil.php', 'ubah_password.php'],
                'children' => [
                    ['title' => 'Profil', 'icon' => 'ti ti-user', 'href' => 'profil.php', 'pages' => ['profil.php']],
                    ['title' => 'Password', 'icon' => 'ti ti-lock', 'href' => 'ubah_password.php', 'pages' => ['ubah_password.php']],
                ],
            ],
        ];
    }

    if ($role === 'admin') {
        return [
            ['title' => 'Dashboard', 'icon' => 'ti ti-dashboard', 'href' => 'dashboard.php', 'pages' => ['dashboard.php']],
            ['title' => 'Data Anggota', 'icon' => 'ti ti-users', 'href' => 'anggota.php', 'pages' => ['anggota.php', 'detail_anggota.php', 'export_anggota.php']],
            [
                'title' => 'Transaksi', 'icon' => 'ti ti-arrows-exchange',
                'pages' => ['setoran.php', 'penarikan.php', 'pembelian.php', 'koreksi.php'],
                'children' => [
                    ['title' => 'Setoran', 'icon' => 'ti ti-cash-banknote', 'href' => 'setoran.php', 'pages' => ['setoran.php']],
                    ['title' => 'Penarikan', 'icon' => 'ti ti-cash-off', 'href' => 'penarikan.php', 'pages' => ['penarikan.php']],
                    ['title' => 'Pembelian', 'icon' => 'ti ti-shopping-cart', 'href' => 'pembelian.php', 'pages' => ['pembelian.php']],
                    ['title' => 'Koreksi', 'icon' => 'ti ti-adjustments', 'href' => 'koreksi.php', 'pages' => ['koreksi.php']],
                ],
            ],
            [
                'title' => 'Pinjaman', 'icon' => 'ti ti-cash',
                'pages' => ['pengajuan.php', 'persetujuan.php', 'pencairan.php', 'angsuran.php', 'angsuran_rescheduling.php', 'detail_angsuran.php', 'denda.php', 'pelunasan.php', 'layanan.php', 'detail_layanan.php', 'kelompok_angsuran.php', 'kalender_libur.php', 'rescheduling.php'],
                'children' => [
                    ['title' => 'Pengajuan', 'icon' => 'ti ti-file-plus', 'href' => 'pengajuan.php', 'pages' => ['pengajuan.php']],
                    ['title' => 'Persetujuan', 'icon' => 'ti ti-file-check', 'href' => 'persetujuan.php', 'pages' => ['persetujuan.php']],
                    ['title' => 'Pencairan', 'icon' => 'ti ti-cash-banknote', 'href' => 'pencairan.php', 'pages' => ['pencairan.php']],
                    ['title' => 'Angsuran', 'icon' => 'ti ti-calendar-due', 'href' => 'angsuran.php', 'pages' => ['angsuran.php', 'detail_angsuran.php']],
                    ['title' => 'Angsuran Rescheduling', 'icon' => 'ti ti-calendar-plus', 'href' => 'angsuran_rescheduling.php', 'pages' => ['angsuran_rescheduling.php']],
                    ['title' => 'Denda', 'icon' => 'ti ti-coin', 'href' => 'denda.php', 'pages' => ['denda.php']],
                    ['title' => 'Pelunasan', 'icon' => 'ti ti-flag-check', 'href' => 'pelunasan.php', 'pages' => ['pelunasan.php']],
                    ['title' => 'Macet & Layanan', 'icon' => 'ti ti-alert-triangle', 'href' => 'layanan.php?tab=macet', 'pages' => ['layanan.php', 'detail_layanan.php']],
                    ['title' => 'Kalender Libur Angsuran', 'icon' => 'ti ti-calendar-off', 'href' => 'kalender_libur.php', 'pages' => ['kalender_libur.php']],
                    ['title' => 'Rescheduling', 'icon' => 'ti ti-calendar-plus', 'href' => 'rescheduling.php', 'pages' => ['rescheduling.php']],
                    ['title' => 'Kelompok Angsuran', 'icon' => 'ti ti-users-group', 'href' => 'kelompok_angsuran.php', 'pages' => ['kelompok_angsuran.php']],
                ],
            ],
            [
                'title' => 'Fitur & Layanan', 'icon' => 'ti ti-apps',
                'pages' => ['transfer_angsuran.php', 'kol.php', 'lookup_internal.php', 'mutasi_angsuran.php', 'limit_pinjaman.php'],
                'children' => [
                    ['title' => 'Verifikasi Angsuran', 'icon' => 'ti ti-building-bank', 'href' => 'transfer_angsuran.php', 'pages' => ['transfer_angsuran.php']],
                    ['title' => 'Monitoring KOL', 'icon' => 'ti ti-chart-dots', 'href' => 'kol.php', 'pages' => ['kol.php']],
                    ['title' => 'Pencocokan Identitas', 'icon' => 'ti ti-id-badge-2', 'href' => 'lookup_internal.php', 'pages' => ['lookup_internal.php']],
                    ['title' => 'Pindah Angsuran', 'icon' => 'ti ti-calendar-cog', 'href' => 'mutasi_angsuran.php?jenis=kelompok', 'pages' => ['mutasi_angsuran.php']],
                    ['title' => 'Limit Pinjaman Anggota', 'icon' => 'ti ti-adjustments', 'href' => 'limit_pinjaman.php', 'pages' => ['limit_pinjaman.php']],
                ],
            ],
            [
                'title' => 'Laporan', 'icon' => 'ti ti-chart-bar',
                'pages' => ['laporan_harian.php', 'laporan_periode.php', 'laporan_simpanan.php', 'laporan_transaksi.php', 'laporan_kas.php', 'kas_tambahan.php', 'laporan_pinjaman.php', 'laporan_angsuran.php', 'laporan_lunas.php', 'laporan_denda.php', 'closing_angsuran.php', 'closing_keuangan.php', 'laporan_laba.php'],
                'children' => [
                    ['title' => 'Harian', 'icon' => 'ti ti-calendar-stats', 'href' => 'laporan_harian.php', 'pages' => ['laporan_harian.php']],
                    ['title' => 'Keseluruhan / Periode', 'icon' => 'ti ti-calendar-month', 'href' => 'laporan_periode.php', 'pages' => ['laporan_periode.php']],
                    ['title' => 'Simpanan', 'icon' => 'ti ti-pig-money', 'href' => 'laporan_simpanan.php', 'pages' => ['laporan_simpanan.php']],
                    ['title' => 'Pinjaman', 'icon' => 'ti ti-report-money', 'href' => 'laporan_pinjaman.php', 'pages' => ['laporan_pinjaman.php']],
                    ['title' => 'Angsuran', 'icon' => 'ti ti-calendar-due', 'href' => 'laporan_angsuran.php', 'pages' => ['laporan_angsuran.php']],
                    ['title' => 'Laporan Lunas', 'icon' => 'ti ti-circle-check', 'href' => 'laporan_lunas.php', 'pages' => ['laporan_lunas.php']],
                    ['title' => 'Laporan Denda', 'icon' => 'ti ti-receipt-2', 'href' => 'laporan_denda.php', 'pages' => ['laporan_denda.php']],
                    ['title' => 'Closing Angsuran', 'icon' => 'ti ti-calendar-off', 'href' => 'closing_angsuran.php', 'pages' => ['closing_angsuran.php']],
                    ['title' => 'Laporan Closing', 'icon' => 'ti ti-report-money', 'href' => 'closing_keuangan.php', 'pages' => ['closing_keuangan.php']],
                    ['title' => 'Transaksi', 'icon' => 'ti ti-transfer', 'href' => 'laporan_transaksi.php', 'pages' => ['laporan_transaksi.php']],
                    ['title' => 'Kas', 'icon' => 'ti ti-wallet', 'href' => 'laporan_kas.php', 'pages' => ['laporan_kas.php']],
                    ['title' => 'Kas Tambahan', 'icon' => 'ti ti-cash-banknote', 'href' => 'kas_tambahan.php', 'pages' => ['kas_tambahan.php']],
                    ['title' => 'Laba & Kas Pinjaman', 'icon' => 'ti ti-chart-histogram', 'href' => 'laporan_laba.php', 'pages' => ['laporan_laba.php']],
                ],
            ],
            [
                'title' => 'Cut Off', 'icon' => 'ti ti-cash-register',
                'pages' => ['cutoff_harian.php', 'cutoff_mingguan.php', 'cutoff_bulanan.php', 'cutoff_mundur.php'],
                'children' => [
                    ['title' => 'Harian', 'icon' => 'ti ti-calendar-event', 'href' => 'cutoff_harian.php', 'pages' => ['cutoff_harian.php']],
                    ['title' => 'Mingguan', 'icon' => 'ti ti-calendar-week', 'href' => 'cutoff_mingguan.php', 'pages' => ['cutoff_mingguan.php']],
                    ['title' => 'Bulanan', 'icon' => 'ti ti-calendar-month', 'href' => 'cutoff_bulanan.php', 'pages' => ['cutoff_bulanan.php']],
                    ['title' => 'Aktivasi Cut Off Mundur', 'icon' => 'ti ti-calendar-plus', 'href' => 'cutoff_mundur.php', 'pages' => ['cutoff_mundur.php']],
                ],
            ],
            ['title' => 'Saldo Awal Kas', 'icon' => 'ti ti-wallet', 'href' => 'saldo_awal_kas.php', 'pages' => ['saldo_awal_kas.php']],
            ['title' => 'SHU', 'icon' => 'ti ti-calculator', 'href' => 'shu.php', 'pages' => ['shu.php', 'shu_anggota.php', 'shu_laporan.php']],
            [
                'title' => 'Data Master', 'icon' => 'ti ti-database',
                'pages' => ['jenis_simpanan.php', 'jenis_pinjaman.php', 'teller.php'],
                'children' => [
                    ['title' => 'Jenis Simpanan', 'icon' => 'ti ti-stack-2', 'href' => 'jenis_simpanan.php', 'pages' => ['jenis_simpanan.php']],
                    ['title' => 'Jenis Pinjaman', 'icon' => 'ti ti-stack-3', 'href' => 'jenis_pinjaman.php', 'pages' => ['jenis_pinjaman.php']],
                    ['title' => 'Data Teller', 'icon' => 'ti ti-user-star', 'href' => 'teller.php', 'pages' => ['teller.php']],
                ],
            ],
            [
                'title' => 'Pengaturan', 'icon' => 'ti ti-settings',
                'pages' => ['pengaturan.php', 'pengaturan_pinjaman.php', 'backup.php', 'import_migrasi.php'],
                'children' => [
                    ['title' => 'Profil Koperasi', 'icon' => 'ti ti-building-bank', 'href' => 'pengaturan.php', 'pages' => ['pengaturan.php']],
                    ['title' => 'Pinjaman', 'icon' => 'ti ti-settings-dollar', 'href' => 'pengaturan_pinjaman.php', 'pages' => ['pengaturan_pinjaman.php']],
                    ['title' => 'Backup', 'icon' => 'ti ti-database-export', 'href' => 'backup.php', 'pages' => ['backup.php']],
                    ['title' => 'Import Migrasi', 'icon' => 'ti ti-file-import', 'href' => 'import_migrasi.php', 'pages' => ['import_migrasi.php']],
                ],
            ],
        ];
    }

    // anggota
    return [
        ['title' => 'Dashboard', 'icon' => 'ti ti-dashboard', 'href' => 'dashboard.php', 'pages' => ['dashboard.php']],
        ['title' => 'Simpanan Saya', 'icon' => 'ti ti-pig-money', 'href' => 'simpanan.php', 'pages' => ['simpanan.php', 'riwayat_simpanan.php', 'cetak_buku.php']],
        ['title' => 'Pinjaman Saya', 'icon' => 'ti ti-cash', 'href' => 'pinjaman.php', 'pages' => ['pinjaman.php']],
        ['title' => 'Riwayat Transfer', 'icon' => 'ti ti-building-bank', 'href' => 'transfer_angsuran.php', 'pages' => ['transfer_angsuran.php']],
        ['title' => 'Waserda Saya', 'icon' => 'ti ti-building-store', 'href' => 'waserda.php', 'pages' => ['waserda.php']],
        ['title' => 'SHU Saya', 'icon' => 'ti ti-calculator', 'href' => 'shu_saya.php', 'pages' => ['shu_saya.php', 'kwitansi_shu.php']],
        [
            'title' => 'Akun Saya', 'icon' => 'ti ti-user',
            'pages' => ['profil.php', 'ganti_password.php'],
            'children' => [
                ['title' => 'Profil', 'icon' => 'ti ti-id', 'href' => 'profil.php', 'pages' => ['profil.php']],
                ['title' => 'Password', 'icon' => 'ti ti-lock', 'href' => 'ganti_password.php', 'pages' => ['ganti_password.php']],
            ],
        ],
    ];
}
