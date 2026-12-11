import { describe, expect, it } from 'vitest'
import type { DBCoreCursor } from 'dexie'
import { wrapCursor } from './db'

/** Meniru objek host peramban: setiap anggota menolak dipanggil dengan `this` selain objek aslinya. */
class HostCursor {
  calls: string[] = []
  #brand = true
  trans = {} as DBCoreCursor['trans']
  get key() { return this.#brand ? 1 : 0 }
  get primaryKey() { return this.#brand ? 1 : 0 }
  get value() { return this.#brand ? { sealed: 'x' } : null }
  done = false
  continue() { if (this.#brand) this.calls.push('continue') }
  continuePrimaryKey() { if (this.#brand) this.calls.push('continuePrimaryKey') }
  advance() { if (this.#brand) this.calls.push('advance') }
  start(onNext: () => void) { if (this.#brand) { this.calls.push('start'); onNext() } return Promise.resolve() }
  stop() { if (this.#brand) this.calls.push('stop') }
  next() { return Promise.resolve(this.#brand ? (this as unknown as DBCoreCursor) : (null as never)) }
  fail() { if (this.#brand) this.calls.push('fail') }
}

const unlock = <T>(_v: T) => 'terbuka' as unknown as T

describe('wrapCursor', () => {
  it('semua anggota dipanggil pada kursor asli (tanpa "Illegal invocation") dan value terdekripsi', async () => {
    const host = new HostCursor()
    const w = wrapCursor(host as unknown as DBCoreCursor, unlock)
    expect([w.key, w.primaryKey, w.value, w.done]).toEqual([1, 1, 'terbuka', false])
    let seen: unknown
    await w.start(() => (seen = w.value))
    w.continue()
    w.continuePrimaryKey(1, 1)
    w.advance(1)
    w.stop()
    w.fail(new Error('x'))
    expect(seen).toBe('terbuka')
    expect(host.calls).toEqual(['start', 'continue', 'continuePrimaryKey', 'advance', 'stop', 'fail'])
    expect((await w.next()).value).toBe('terbuka')
  })

  it('cara lama (turunan lewat Object.create) memang gagal pada objek host', () => {
    const derived = Object.create(new HostCursor()) as HostCursor
    expect(() => derived.continue()).toThrow(TypeError)
  })
})
