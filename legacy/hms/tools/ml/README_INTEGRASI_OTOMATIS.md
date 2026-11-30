# Integrasi M3 Python otomatis ke SIMRS

## Setup satu kali pada Windows/XAMPP
1. Pastikan Python 3 terpasang dan dapat dijalankan oleh akun Windows yang menjalankan Apache.
2. Jalankan `tools/ml/SETUP_PYTHON_WINDOWS.bat` sekali (memasang pandas, numpy, scikit-learn, matplotlib, joblib).
3. Pastikan folder `tools/ml/data` dan `tools/ml/output` dapat ditulis oleh Apache.
4. Buka M3 di SIMRS, pilih rentang tanggal, tekan **Jalankan M3**.

Tombol tersebut melakukan ekstraksi query database langsung ke CSV lokal dan memanggil script training/profiling melalui PHP. CSV export dan database sumber tetap read-only; tidak ada perubahan schema/row klinis.

## Ketentuan
- Dataset: kunjungan Rawat Jalan yang memiliki served_at dan completed_at valid, durasi 1 menit sampai 24 jam.
- Minimum pelatihan: 20 baris valid; kurang dari itu hanya profiling/status insufficient-data, bukan metrik palsu.
- Model: Linear Regression, Random Forest, AdaBoost Regression; MAE, RMSE, R2, holdout kronologis dan TimeSeriesSplit.
- M5/M6 hanya menampilkan rekomendasi ML bila artefak M3 aktif dan valid.
- Setup Python perlu satu kali; bukan training manual terpisah setiap kali.

## Troubleshooting
Jika tombol melaporkan Python tidak dapat dijalankan, periksa PATH Python pada lingkungan Apache/XAMPP dan permission folder tools/ml. Bila dependency belum ada, jalankan batch setup. Tidak ada instalasi paket otomatis dari request web untuk alasan keamanan.
