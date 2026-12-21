1. PPN tidak dikembalikan

Analogi: Anda membayar harga barang plus pajak, tetapi saat retur kasir hanya mengembalikan harga barangnya.

Bahasa user: "Uang yang kembali kurang. Refund 1 laptop seharusnya Rp16.306.700, tetapi hanya Rp14.690.721."

Teknis: DiscountAllocationService menghitung harga dikurangi diskon, tanpa PPN 11%.

2. Selisih pembulatan

Analogi: Potongan untuk 3 barang dibagi rata, hasilnya berkoma. Kalau dibulatkan ke atas setiap kali retur, jumlahnya jadi lebih 1 rupiah.

Bahasa user: "Retur sekaligus dan retur dicicil sekarang hasil totalnya sama."

Teknis: Nilai refund = nilai kumulatif sesudah retur dikurangi nilai kumulatif sebelumnya. Hasilnya juga dibatasi oleh max_refundable.

3. Barang retur masuk ke rak jual

Analogi: Barang kembalian langsung dipajang lagi padahal belum dicek rusak atau tidak.

Bahasa user: "Barang retur ditahan dulu untuk diperiksa."

Teknis: Jumlahnya ditambahkan ke stock_quarantine, bukan stock_on_hand.

4. Deadlock

Analogi: Dua petugas butuh buku stok A dan B. Satu memegang A sambil menunggu B, yang lain memegang B sambil menunggu A. Keduanya macet. Solusinya, semua wajib mengambil A dulu.

Bahasa user: "Refund tidak lagi gagal saat beberapa diproses bersamaan."

Teknis: lockForUpdate() diurutkan berdasarkan warehouse_id lalu product_id.

5. Tombol diklik dua kali

Analogi: Satu nota retur diserahkan dua kali. Kasir yang teliti melihat nomor notanya sudah diproses, jadi tidak membayar lagi.

Bahasa user: "Kalau terkirim dua kali, uang tetap dikembalikan sekali."

Teknis: idempotency_key disimpan di tabel dengan unique index.

6. Gagal di tengah jalan

Analogi: Transfer bank: kalau uang gagal masuk ke penerima, saldo pengirim tidak boleh terpotong.

Bahasa user: "Refund berhasil seluruhnya atau batal seluruhnya."

Teknis: Stok, order, limit kredit, dan ledger diubah dalam satu DB::transaction.

Versi satu kalimat: "Nominal refund sekarang sesuai dengan yang dibayar, barang retur dicek dulu, dan proses bersamaan atau klik ganda tidak lagi membuat data kacau."
