/**
 * Adaptor printer termal lewat Web Bluetooth. Dapat dimatikan lewat pengaturan (`printer_enabled`);
 * tanpa printer, struk tetap bisa dilihat, diunduh sebagai PDF, atau dikirim lewat WhatsApp.
 */

export class PrintError extends Error {
  /** byte yang sudah terkirim sebelum gagal (struk bisa tercetak sebagian) */
  written: number

  constructor(message: string, written: number) {
    super(message)
    this.written = written
  }
}

export const CHUNK_SIZE = 100

/** Kirim data bergelombang: banyak printer murah hanya menerima paket kecil per tulis. */
export async function sendInChunks(
  write: (chunk: Uint8Array) => Promise<void>,
  bytes: Uint8Array,
  size = CHUNK_SIZE,
): Promise<void> {
  let written = 0
  while (written < bytes.length) {
    const chunk = bytes.slice(written, written + size)
    try {
      await write(chunk)
    } catch (e) {
      throw new PrintError(`Printer terputus di tengah cetak: ${(e as Error).message}`, written)
    }
    written += chunk.length
  }
}

export function bluetoothSupported(nav: object = navigator): boolean {
  return !!(nav as { bluetooth?: unknown }).bluetooth
}

// UUID layanan printer termal yang umum (BLE serial).
const SERVICES = [
  '000018f0-0000-1000-8000-00805f9b34fb',
  '49535343-fe7d-4ae5-8fa9-9fafd205e455',
  'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
  '0000ff00-0000-1000-8000-00805f9b34fb',
]

interface Characteristic {
  properties: { write: boolean; writeWithoutResponse: boolean }
  writeValue(v: BufferSource): Promise<void>
  writeValueWithoutResponse?(v: BufferSource): Promise<void>
}
interface Gatt {
  connected: boolean
  connect(): Promise<Gatt>
  getPrimaryServices(): Promise<{ getCharacteristics(): Promise<Characteristic[]> }[]>
}
interface BtDevice {
  gatt?: Gatt
}

let cached: { device: BtDevice; write: (c: Uint8Array) => Promise<void> } | null = null

async function findWriter(gatt: Gatt): Promise<(c: Uint8Array) => Promise<void>> {
  for (const service of await gatt.getPrimaryServices()) {
    for (const ch of await service.getCharacteristics()) {
      if (ch.properties.writeWithoutResponse && ch.writeValueWithoutResponse)
        return (c) => ch.writeValueWithoutResponse!(c as BufferSource)
      if (ch.properties.write) return (c) => ch.writeValue(c as BufferSource)
    }
  }
  throw new Error('Printer tidak punya saluran tulis yang dikenal')
}

/** Pilih printer (sekali) lalu cetak. Sambungan diingat selama aplikasi terbuka dan disambung ulang bila putus. */
export async function printBluetooth(bytes: Uint8Array, nav: object = navigator): Promise<void> {
  const bt = (nav as { bluetooth?: unknown }).bluetooth as
    | { requestDevice(o: unknown): Promise<BtDevice> }
    | undefined
  if (!bt) throw new PrintError('Peramban ini tidak mendukung Bluetooth. Gunakan Chrome di Android.', 0)

  if (!cached || !cached.device.gatt?.connected) {
    try {
      const device = cached?.device ?? (await bt.requestDevice({ acceptAllDevices: true, optionalServices: SERVICES }))
      const gatt = await device.gatt!.connect()
      cached = { device, write: await findWriter(gatt) }
    } catch (e) {
      cached = null
      throw new PrintError(`Tidak bisa tersambung ke printer: ${(e as Error).message}`, 0)
    }
  }
  try {
    await sendInChunks(cached.write, bytes)
  } catch (e) {
    cached = null // paksa sambung ulang pada percobaan berikutnya
    throw e
  }
}

export function resetPrinterConnection(): void {
  cached = null
}
