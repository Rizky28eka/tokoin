import { randomInt } from 'node:crypto'
import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { defineConfig, devices } from '@playwright/test'
import { writeBarcodeVideo } from './e2e/camera'

const tmp = fileURLToPath(new URL('./test-results-e2e', import.meta.url))
mkdirSync(tmp, { recursive: true })
const video = `${tmp}/barcode.y4m`
writeBarcodeVideo(video, '8998866200318')

// PIN acak per lari; ditulis ke berkas sementara oleh seed, tidak pernah ke repositori.
process.env.E2E_PIN ??= String(randomInt(100000, 999999))
process.env.E2E_SEED_FILE = `${tmp}/seed.json`
const db = `${tmp}/e2e.sqlite`
const api = 'http://127.0.0.1:8099'

export default defineConfig({
  testDir: './e2e',
  testMatch: '*.spec.ts',
  workers: 1,
  fullyParallel: false,
  outputDir: `${tmp}/artifacts`,
  use: {
    baseURL: 'http://localhost:5199',
    // Chrome terpasang (bukan unduhan Playwright) agar BarcodeDetector asli tersedia
    channel: 'chrome',
    permissions: ['camera'],
    launchOptions: { args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', `--use-file-for-fake-video-capture=${video}`] },
    screenshot: 'only-on-failure',
  },
  projects: [
    { name: 'ponsel', use: { viewport: devices['Pixel 7'].viewport, isMobile: true, hasTouch: true } },
    { name: 'ponsel-kecil', use: { viewport: { width: 360, height: 640 }, isMobile: true, hasTouch: true } },
    { name: 'desktop', use: { viewport: { width: 1280, height: 800 } } },
  ],
  webServer: [
    {
      command: `touch ${db} && php ../../frontend/e2e/seed.php ${tmp}/seed.json ${process.env.E2E_PIN} && php -S 127.0.0.1:8099 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php`,
      cwd: '../backend/public',
      url: `${api}/up`,
      // CACHE_STORE=array: tiap tes masuk ulang, pembatas laju login (10/menit) diuji di tes backend, bukan di sini
      env: { DB_CONNECTION: 'sqlite', DB_DATABASE: db, CACHE_STORE: 'array' },
      reuseExistingServer: false,
    },
    { command: 'npx vite --port 5199 --strictPort --bypass-lock', url: 'http://localhost:5199', env: { API_PROXY_TARGET: api }, reuseExistingServer: false },
  ],
})
