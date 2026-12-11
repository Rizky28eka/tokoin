# CI/CD

## CI
Berkas `.github/workflows/ci.yml` berjalan pada setiap push ke `main` dan pull request.
Isinya: backend (Pint, tes Laravel, composer audit) dan frontend (tes, build, npm audit).
CI harus hijau sebelum merilis.

## CD berbasis tag
Berkas `.github/workflows/release.yml` berjalan saat tag `v*` didorong, atau manual lewat
`workflow_dispatch` dengan input `dry_run` (bawaan `true`).

- Job `detect` memeriksa berkas manifest yang ada, lalu hanya job build yang relevan yang jalan.
- Hasil build: arsip sumber backend dan arsip web (hasil build PWA).
- Job `release` hanya jalan bila pemicunya tag dan `dry_run` bukan `true`; ia membuat GitHub Release
  dengan catatan otomatis dan melampirkan artefak.
- Bila tidak ada manifest, semua job build dilewati dan workflow tetap hijau.
- Tanpa Docker, kunci SSH, atau rahasia; deploy ke server tetap dikerjakan pemilik secara manual.

## Membuat rilis
1. Pastikan CI di `main` hijau.
2. Uji dulu: Actions, Release, Run workflow, biarkan `dry_run` aktif.
3. Beri tag dan dorong: `git tag v0.1.0 && git push origin v0.1.0`.
4. Periksa halaman Releases di GitHub.
