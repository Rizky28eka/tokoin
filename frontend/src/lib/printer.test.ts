import { beforeEach, describe, expect, it, vi } from 'vitest'
import { CHUNK_SIZE, PrintError, bluetoothSupported, printBluetooth, resetPrinterConnection, sendInChunks } from './printer'

const bytes = (n: number) => Uint8Array.from({ length: n }, (_, i) => i % 256)

describe('sendInChunks', () => {
  it('memecah data menjadi paket berukuran maksimal dan mengirim semuanya berurutan', async () => {
    const got: Uint8Array[] = []
    await sendInChunks(async (c) => void got.push(c), bytes(250), 100)
    expect(got.map((c) => c.length)).toEqual([100, 100, 50])
    expect([...got.flatMap((c) => [...c])]).toEqual([...bytes(250)])
  })
  it('data kosong: tidak menulis apa pun', async () => {
    const w = vi.fn(async () => {})
    await sendInChunks(w, new Uint8Array())
    expect(w).not.toHaveBeenCalled()
  })
  it('printer terputus di tengah: galat membawa jumlah byte yang sudah terkirim', async () => {
    let n = 0
    const write = async () => {
      if (++n === 3) throw new Error('GATT disconnected')
    }
    const err = await sendInChunks(write, bytes(500), 100).catch((e) => e)
    expect(err).toBeInstanceOf(PrintError)
    expect(err.written).toBe(200)
    expect(err.message).toContain('terputus')
  })
  it('ukuran paket bawaan wajar untuk BLE', () => {
    expect(CHUNK_SIZE).toBeLessThanOrEqual(180)
  })
})

describe('printBluetooth', () => {
  beforeEach(resetPrinterConnection)

  function fakeNav(opts: { failWriteAt?: number; props?: { write: boolean; writeWithoutResponse: boolean } } = {}) {
    const written: number[] = []
    let calls = 0
    const ch = {
      properties: opts.props ?? { write: true, writeWithoutResponse: false },
      writeValue: vi.fn(async (v: Uint8Array) => {
        if (++calls === opts.failWriteAt) throw new Error('lost')
        written.push(v.length)
      }),
      writeValueWithoutResponse: vi.fn(async (v: Uint8Array) => void written.push(v.length)),
    }
    const gatt = { connected: false, connect: vi.fn(async () => { gatt.connected = true; return gatt }), getPrimaryServices: async () => [{ getCharacteristics: async () => [ch] }] }
    const requestDevice = vi.fn(async () => ({ gatt }))
    return { nav: { bluetooth: { requestDevice } }, written, requestDevice, gatt, ch }
  }

  it('tanpa dukungan Bluetooth: galat jelas, tidak melempar TypeError', async () => {
    expect(bluetoothSupported({})).toBe(false)
    expect(bluetoothSupported({ bluetooth: {} })).toBe(true)
    await expect(printBluetooth(bytes(10), {})).rejects.toMatchObject({ name: 'Error', written: 0 })
  })
  it('memilih printer sekali, lalu mencetak bergelombang', async () => {
    const f = fakeNav()
    await printBluetooth(bytes(250), f.nav)
    expect(f.written).toEqual([100, 100, 50])
    expect(f.requestDevice).toHaveBeenCalledTimes(1)
  })
  it('cetak kedua memakai sambungan yang sama (tidak memilih ulang)', async () => {
    const f = fakeNav()
    await printBluetooth(bytes(10), f.nav)
    await printBluetooth(bytes(10), f.nav)
    expect(f.requestDevice).toHaveBeenCalledTimes(1)
    expect(f.written).toEqual([10, 10])
  })
  it('lebih suka tulis tanpa respons bila didukung', async () => {
    const f = fakeNav({ props: { write: true, writeWithoutResponse: true } })
    await printBluetooth(bytes(10), f.nav)
    expect(f.ch.writeValueWithoutResponse).toHaveBeenCalled()
    expect(f.ch.writeValue).not.toHaveBeenCalled()
  })
  it('putus di tengah cetak: galat dengan jumlah terkirim, lalu cetak berikutnya menyambung ulang', async () => {
    const f = fakeNav({ failWriteAt: 2 })
    const err = await printBluetooth(bytes(300), f.nav).catch((e) => e)
    expect(err).toBeInstanceOf(PrintError)
    expect(err.written).toBe(100)

    f.gatt.connected = false
    await printBluetooth(bytes(10), f.nav)
    expect(f.gatt.connect).toHaveBeenCalledTimes(2)
  })
  it('pengguna membatalkan pemilihan printer: galat yang bisa ditampilkan', async () => {
    const nav = { bluetooth: { requestDevice: async () => { throw new Error('User cancelled') } } }
    await expect(printBluetooth(bytes(5), nav)).rejects.toThrow('Tidak bisa tersambung ke printer')
  })
})
