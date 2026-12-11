import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { pickupDates, slotsFor, validateFulfillment } from '../lib/public-orders'
import OrderSheet from './OrderSheet.vue'

const shop = { pickup_slots: ['00:00-23:59'], zones: [{ id: 3, name: 'Melati', fee: 5000 }] }
const lines = [{ publicId: 'p1', name: 'Mie', unit: 'pcs', unitPrice: 3500, qty: 2 }]
let body: Record<string, unknown> = {}

afterEach(() => vi.unstubAllGlobals())

function open() {
  vi.stubGlobal('fetch', vi.fn(async (_u: string, init: RequestInit) => {
    body = JSON.parse(init.body as string)
    return new Response(JSON.stringify({ code: 'PSN-1', total: 12000, lines: [], whatsapp_url: null, duplicate: false, fulfillment: 'delivery', delivery_zone: 'Melati', delivery_fee: 5000, address: 'Jl. Melati 3' }), { status: 201 })
  }))
  return mount(OrderSheet, { props: { lines, shop } })
}
async function contact(w: ReturnType<typeof open>) {
  await w.find('input[aria-label="Nama"]').setValue('Sari')
  await w.find('input[aria-label="Nomor WhatsApp"]').setValue('081234567890')
  await w.find('[role=checkbox]').trigger('click')
}

describe('pilihan pengambilan di katalog', () => {
  it('antar: ongkos tampil di perkiraan total; yang dikirim hanya zona dan alamat', async () => {
    const w = open()
    await contact(w)
    await w.find('[role=radio][aria-label="Antar ke alamat"]').trigger('click')
    await w.find('select[aria-label="Zona antar"]').setValue(3)
    await w.find('input[aria-label="Alamat antar"]').setValue('Jl. Melati 3')
    expect(w.text()).toContain('Rp 12.000')
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(body).toMatchObject({ fulfillment: 'delivery', zone_id: 3, address: 'Jl. Melati 3' })
    expect(body).not.toHaveProperty('delivery_fee')
    expect(body).not.toHaveProperty('total')
    expect(w.find('[data-fulfilment]').text()).toContain('Diantar ke Melati')
  })

  it('ambil tanpa jam ditahan di perangkat dengan pesan', async () => {
    body = {}
    const w = open()
    await contact(w)
    await w.find('form').trigger('submit')
    await flushPromises()
    expect(w.find('[role=alert]').text()).toContain('Pilih jam ambil')
    expect(body).toEqual({})
  })

  it('jam hari ini yang sudah berakhir tidak ditawarkan; tanggal hanya 8 hari', () => {
    const now = new Date(2026, 11, 9, 10, 0)
    expect(slotsFor('2026-12-09', ['08:00-09:00', '14:00-16:00'], now)).toEqual(['14:00-16:00'])
    expect(slotsFor('2026-12-10', ['08:00-09:00'], now)).toEqual(['08:00-09:00'])
    expect(pickupDates(now)).toHaveLength(8)
    expect(validateFulfillment({ mode: 'delivery', date: '', slot: '', zoneId: 9, address: 'Jl. Melati' }, shop)).toBe('Pilih zona antar.')
    expect(validateFulfillment({ mode: 'pickup', date: '', slot: '', zoneId: null, address: '' }, {})).toBeNull()
  })
})
