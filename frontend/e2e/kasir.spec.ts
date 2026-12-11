import { readFileSync } from 'node:fs'
import { expect, test, type Page } from '@playwright/test'

const seed = () => JSON.parse(readFileSync(process.env.E2E_SEED_FILE!, 'utf8')) as { deviceKey: string; pin: string }

/** Tiap tes memakai konteks peramban baru: masuk, buka shift, dan pastikan konsol bersih di akhir. */
let errors: string[] = []
test.beforeEach(async ({ page }) => {
  errors = []
  page.on('pageerror', (e) => errors.push(e.message))
  await page.goto('/')
  await page.getByLabel('Kunci perangkat').fill(seed().deviceKey)
  await page.getByLabel('Nama pengguna').fill('pemilik')
  await page.getByLabel('PIN').fill(seed().pin)
  await page.getByRole('button', { name: 'Masuk' }).click()
  await expect(product(page, 'Mie Goreng Indomie')).toBeVisible()
})
test.afterEach(() => expect(errors).toEqual([]))

const product = (page: Page, name: string) => page.getByRole('button', { name: new RegExp(`^${name}`) })
const noSidewaysScroll = async (page: Page) =>
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0)

/** Di ponsel keranjang tersembunyi di balik tombol bawah; di desktop selalu tampak. */
async function openCart(page: Page) {
  const pill = page.getByRole('button', { name: /^Keranjang ·/ })
  if (await pill.isVisible()) await pill.click()
}
const cart = (page: Page) => page.getByRole('region', { name: 'Keranjang' })

async function openShift(page: Page) {
  const shift = page.getByRole('button', { name: 'Buka shift' }).first()
  if (!(await shift.isVisible())) return // sudah dibuka tes sebelumnya (kasir yang sama di server)
  await shift.click()
  await page.getByLabel('Modal awal').fill('100000')
  await page.getByRole('dialog', { name: 'Shift' }).getByRole('button', { name: 'Buka shift' }).click()
  await expect(page.getByRole('dialog')).toHaveCount(0)
}

test('layar kasir muat tanpa geser ke samping, termasuk nama barang panjang', async ({ page }) => {
  await noSidewaysScroll(page)
  // header tidak boleh mendorong barang keluar dari layar pertama
  expect((await product(page, 'Mie Goreng Indomie').boundingBox())!.y).toBeLessThan(page.viewportSize()!.height * 0.65)
  await product(page, 'Sabun Mandi').scrollIntoViewIfNeeded()
  const box = (await product(page, 'Sabun Mandi').boundingBox())!
  expect(box.x).toBeGreaterThanOrEqual(0)
  expect(box.x + box.width).toBeLessThanOrEqual(page.viewportSize()!.width)
})

test('kamera dengan BarcodeDetector memasukkan barang ke keranjang sekali saja', async ({ page }) => {
  test.skip(!(await page.evaluate(() => 'BarcodeDetector' in window)), 'peramban ini tanpa BarcodeDetector')
  await page.getByRole('button', { name: 'Pindai dengan kamera' }).click()
  await expect(page.getByText('Mie Goreng Indomie masuk keranjang')).toBeVisible({ timeout: 10_000 })
  await page.waitForTimeout(800) // kamera membaca barcode yang sama berkali-kali; peredam harus menahannya
  await page.getByRole('button', { name: 'Selesai' }).click()
  await openCart(page)
  await expect(cart(page).getByLabel('Jumlah Mie Goreng Indomie')).toHaveValue('1')
})

test('kamera dengan cadangan ZXing (tanpa BarcodeDetector)', async ({ page }) => {
  await page.evaluate(() => delete (window as unknown as { BarcodeDetector?: unknown }).BarcodeDetector)
  await page.getByRole('button', { name: 'Pindai dengan kamera' }).click()
  await expect(page.getByText('Mie Goreng Indomie masuk keranjang')).toBeVisible({ timeout: 20_000 })
})

test('pemindai USB: ketikan cepat diakhiri Enter menambah barang', async ({ page }) => {
  await page.keyboard.type('8996001600269', { delay: 5 })
  await page.keyboard.press('Enter')
  await openCart(page)
  await expect(cart(page).getByLabel('Jumlah Teh Botol Sosro')).toHaveValue('1')
})

test('cari toleran salah ketik, favorit, lalu tahan dan lanjutkan dua keranjang', async ({ page }) => {
  const search = page.getByLabel('Cari barang')
  await search.fill('indome gorng')
  await expect(product(page, 'Mie Goreng Indomie')).toBeVisible()
  await expect(product(page, 'Teh Botol Sosro')).toHaveCount(0)
  await search.fill('')
  await page.getByRole('tab', { name: 'Favorit' }).click()
  await expect(product(page, 'Minyak Goreng 2 L')).toHaveCount(0)

  for (const name of ['Mie Goreng Indomie', 'Teh Botol Sosro']) {
    const pill = page.getByRole('button', { name: 'Tutup keranjang' })
    if (await pill.isVisible()) await pill.click()
    await product(page, name).click()
    await openCart(page)
    await cart(page).getByRole('button', { name: 'Tahan' }).click()
  }
  const close = page.getByRole('button', { name: 'Tutup keranjang' })
  if (await close.isVisible()) await close.click()
  await page.getByRole('button', { name: 'Ditahan (2)' }).click()
  await page.getByRole('button', { name: /^Tahan 1/ }).click()
  await openCart(page)
  await expect(cart(page).getByText('Mie Goreng Indomie')).toBeVisible()
  await expect(page.getByText('Ditahan (1)')).toHaveCount(1)
})

test('jual tunai sampai struk, tombol di lembar terjangkau, dan penjualan sampai ke server', async ({ page }) => {
  await openShift(page)
  await product(page, 'Mie Goreng Indomie').click()
  await openCart(page)
  await cart(page).getByRole('button', { name: 'Bayar' }).click()
  const pay = page.getByRole('dialog', { name: 'Pembayaran' })
  await pay.getByRole('button', { name: 'Uang pas' }).click()
  await noSidewaysScroll(page)
  const sent = page.waitForResponse((r) => r.url().endsWith('/api/sync') && r.request().postData()!.includes('"sale"'))
  await pay.getByRole('button', { name: 'Simpan penjualan' }).click()
  expect((await (await sent).json()).results[0].status).toBe('acknowledged')
  const receipt = page.getByRole('dialog', { name: 'Struk' })
  await expect(receipt).toContainText('TKN-U1-')
  await expect(page.getByText('Penjualan gagal disimpan')).toHaveCount(0)
  await receipt.getByRole('button', { name: 'Selesai' }).click()
  await expect(page.getByRole('dialog')).toHaveCount(0)

  // tutup shift: proyek berikutnya memakai peramban baru untuk kasir yang sama
  await page.getByRole('button', { name: 'Shift', exact: true }).click()
  const shift = page.getByRole('dialog', { name: 'Shift' })
  await shift.getByLabel('Uang di laci').fill('103500')
  await noSidewaysScroll(page)
  await shift.getByRole('button', { name: 'Tutup shift' }).click()
  const closed = page.waitForResponse((r) => r.url().endsWith('/api/sync') && r.request().postData()!.includes('shift_close'))
  await shift.getByRole('button', { name: 'Ya, tutup shift' }).click()
  expect((await (await closed).json()).results[0].status).toBe('acknowledged')
})

test('papan ketik saja: tambah barang, bayar, Esc menutup dan fokus kembali', async ({ page, isMobile }) => {
  test.skip(isMobile, 'papan ketik fisik hanya di desktop')
  await openShift(page)
  await product(page, 'Mie Goreng Indomie').focus()
  await page.keyboard.press('Enter')
  const bayar = cart(page).getByRole('button', { name: 'Bayar' })
  await expect(bayar).toBeEnabled() // tombol nonaktif tidak bisa difokuskan
  await bayar.focus()
  await page.keyboard.press('Enter')
  const pay = page.getByRole('dialog', { name: 'Pembayaran' })
  await expect(pay).toBeVisible()
  for (let i = 0; i < 12; i++) {
    await page.keyboard.press('Tab')
    expect(await pay.evaluate((d) => d.contains(document.activeElement))).toBe(true) // fokus terkunci di lembar
  }
  await page.keyboard.press('Escape')
  await expect(pay).toHaveCount(0)
  await expect(bayar).toBeFocused()
})

test('pemasangan baru saat shift masih terbuka: shift dilanjutkan, bisa berjualan dan ditutup', async ({ page, browser }) => {
  // shift bisa sudah terbuka dari tes sebelumnya (dilanjutkan saat masuk) atau dibuka di sini
  if (await page.getByRole('button', { name: 'Buka shift' }).first().isVisible()) {
    const opened = page.waitForResponse((r) => r.url().endsWith('/api/sync') && r.request().postData()!.includes('shift_open'))
    await openShift(page)
    expect((await (await opened).json()).results[0].status).toBe('acknowledged')
  }

  const fresh = await browser.newContext() // data peramban kosong, kunci perangkat sama
  const second = await fresh.newPage()
  second.on('pageerror', (e) => errors.push(e.message))
  await second.goto(page.url())
  await second.getByLabel('Kunci perangkat').fill(seed().deviceKey)
  await second.getByLabel('Nama pengguna').fill('pemilik')
  await second.getByLabel('PIN').fill(seed().pin)
  await second.getByRole('button', { name: 'Masuk' }).click()

  const results: string[] = []
  second.on('response', async (r) => {
    if (r.url().endsWith('/api/sync')) results.push(...(await r.json()).results.map((x: { status: string }) => x.status))
  })
  await product(second, 'Mie Goreng Indomie').click()
  await openCart(second)
  await cart(second).getByRole('button', { name: 'Bayar' }).click()
  const pay = second.getByRole('dialog', { name: 'Pembayaran' })
  await pay.getByRole('button', { name: 'Uang pas' }).click()
  await pay.getByRole('button', { name: 'Simpan penjualan' }).click()
  await second.getByRole('dialog', { name: 'Struk' }).getByRole('button', { name: 'Selesai' }).click()

  await second.getByRole('button', { name: 'Shift', exact: true }).click()
  const shift = second.getByRole('dialog', { name: 'Shift' })
  await expect(shift.getByText('Shift ini dilanjutkan dari server')).toBeVisible()
  await shift.getByLabel('Uang di laci').fill('103500')
  await shift.getByRole('button', { name: 'Tutup shift' }).click()
  await shift.getByRole('button', { name: 'Ya, tutup shift' }).click()
  await expect.poll(() => results).toEqual(['acknowledged', 'acknowledged']) // penjualan dan tutup shift
  await fresh.close()
})
