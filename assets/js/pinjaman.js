/**
 * Preview perhitungan pinjaman di form.
 * HARUS sama dengan hitungPinjaman() di includes/pinjaman_helper.php.
 */
function hitungJumlahCicilan(tenorBulan, frekuensi) {
    tenorBulan = parseInt(tenorBulan, 10) || 0;
    if (frekuensi === 'mingguan') return tenorBulan * 4;
    if (frekuensi === 'dua_mingguan') return tenorBulan * 2;
    return tenorBulan;
}

function biayaMingguanGadai(pokok) {
    if (pokok < 1000000 || pokok % 1000000 !== 0) return null;
    return (pokok / 1000000) * 10000;
}

function hitungPinjamanGadai(pokok, bungaDasar, tenorBulan, frekuensi) {
    var biaya = biayaMingguanGadai(pokok);
    if (biaya === null) return null;
    // Biaya tetap dihitung untuk setiap minggu tenor, terlepas dari frekuensi setoran.
    var tambahanMingguan = biaya * Math.max(0, parseInt(tenorBulan, 10) || 0) * 4;
    var tambahanTenor = tenorBulan > 2 ? (pokok / 1000000) * 10000 * tenorBulan : 0;
    var bungaDasarNominal = Math.round(pokok * bungaDasar / 100);
    var tambahan = tambahanMingguan + tambahanTenor;
    var total = pokok + bungaDasarNominal + tambahan;
    var jumlahCicilan = hitungJumlahCicilan(tenorBulan, frekuensi);
    var cicilan = Math.round(total / jumlahCicilan);
    var pokokCicilan = Math.round(pokok / jumlahCicilan);
    var rincian = [], sumJumlah = 0, sumPokok = 0;
    for (var i = 1; i <= jumlahCicilan; i++) {
        var jumlah = i < jumlahCicilan ? cicilan : total - sumJumlah;
        var pokokI = i < jumlahCicilan ? pokokCicilan : pokok - sumPokok;
        rincian.push({ke:i,pokok:pokokI,bunga:jumlah-pokokI,jumlah:jumlah});
        sumJumlah += jumlah; sumPokok += pokokI;
    }
    var hasil = {pokok:pokok,bungaPersen:((bungaDasarNominal+tambahan)/pokok)*100,frekuensi:frekuensi,tenor:tenorBulan,jumlahCicilan:jumlahCicilan,totalBunga:bungaDasarNominal+tambahan,total:total,angsuran:rincian[0].jumlah,rincian:rincian};
    hasil.biayaMingguanGadai = biaya;
    hasil.biayaTenorGadai = tambahanTenor;
    hasil.totalBungaDasarGadai = Math.round(Number(pokok) * Number(bungaDasar) / 100);
    hasil.tambahanGadai = tambahan;
    hasil.tambahanMingguanGadai = tambahanMingguan;
    hasil.tambahanTenorGadai = tambahanTenor;
    return hasil;
}

function hitungPinjaman(pokok, bungaPersen, tenorBulan, frekuensi, skema) {
    pokok = parseFloat(pokok) || 0;
    bungaPersen = parseFloat(bungaPersen) || 0;
    tenorBulan = parseInt(tenorBulan, 10) || 0;
    frekuensi = ['bulanan', 'mingguan', 'dua_mingguan'].indexOf(frekuensi) !== -1 ? frekuensi : 'bulanan';
    skema = skema === 'tahunan' ? 'tahunan' : 'flat';
    var n = Math.max(1, hitungJumlahCicilan(tenorBulan, frekuensi));
    var rincian = [];
    var totalBunga, total, i;

    if (skema === 'tahunan') {
        totalBunga = pokok * (bungaPersen / 100) * (tenorBulan / 12);
        total = pokok + totalBunga;
        for (i = 1; i <= n; i++) {
            rincian.push({ ke: i, pokok: pokok / n, bunga: totalBunga / n, jumlah: total / n });
        }
    } else {
        totalBunga = Math.round(pokok * bungaPersen / 100);
        total = pokok + totalBunga;
        var cicilan = Math.round(total / n);
        var pokokCicilan = Math.round(pokok / n);
        var sumJumlah = 0, sumPokok = 0;
        for (i = 1; i <= n; i++) {
            var jumlah = i < n ? cicilan : total - sumJumlah;
            var pokokI = i < n ? pokokCicilan : pokok - sumPokok;
            sumJumlah += jumlah;
            sumPokok += pokokI;
            rincian.push({ ke: i, pokok: pokokI, bunga: jumlah - pokokI, jumlah: jumlah });
        }
    }

    return {
        pokok: pokok, bungaPersen: bungaPersen, skema: skema, frekuensi: frekuensi,
        tenor: tenorBulan, jumlahCicilan: n, totalBunga: totalBunga, total: total,
        angsuran: rincian[0].jumlah, rincian: rincian
    };
}

function labelPeriode(frekuensi) {
    if (frekuensi === 'mingguan') return 'Minggu';
    if (frekuensi === 'dua_mingguan') return '2 Minggu';
    return 'Bulan';
}
