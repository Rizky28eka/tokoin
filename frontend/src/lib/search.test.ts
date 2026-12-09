import { describe, expect, it } from 'vitest'
import type { LocalItem } from './db'
import { editDistance, rankItems } from './search'

let n = 0
const mk = (name: string, extra: Partial<LocalItem> = {}): LocalItem => ({
  id: ++n,
  code: null,
  name,
  nameLower: name.toLowerCase(),
  categoryId: null,
  baseUnitId: 1,
  price: 1000,
  conversions: [],
  priceTiers: [],
  isFavorite: false,
  isActive: true,
  stockQty: 0,
  barcodes: [],
  barcodeIndex: [],
  ...extra,
})

const items = [
  mk('Mie Goreng Indomie', { code: 'MIE-01', barcodeIndex: ['8998866200318'] }),
  mk('Teh Botol Sosro'),
  mk('Gula Pasir 1 kg'),
  mk('Minyak Goreng Bimoli 2 L', { isFavorite: true }),
  mk('Kopi Kapal Api'),
  mk('Susu Kental Manis', { isActive: false }),
]
const names = (q: string) => rankItems(items, q).map((i) => i.name)

describe('editDistance', () => {
  it('menghitung substitusi, sisip, hapus, dan tukar huruf bersebelahan', () => {
    expect(editDistance('goreng', 'goreng', 2)).toBe(0)
    expect(editDistance('gorang', 'goreng', 2)).toBe(1)
    expect(editDistance('gorng', 'goreng', 2)).toBe(1)
    expect(editDistance('gorneg', 'goreng', 2)).toBe(1)
  })
  it('berhenti di atas batas', () => {
    expect(editDistance('abc', 'xyzxyz', 1)).toBeGreaterThan(1)
  })
})

describe('rankItems', () => {
  it('kueri kosong menampilkan favorit', () => {
    expect(names('')).toEqual(['Minyak Goreng Bimoli 2 L'])
  })
  it('cocok awalan kata', () => {
    expect(names('teh')).toEqual(['Teh Botol Sosro'])
  })
  it('semua kata kueri harus cocok, urutan bebas', () => {
    expect(names('bimoli goreng')).toEqual(['Minyak Goreng Bimoli 2 L'])
    expect(names('goreng sosro')).toEqual([])
  })
  it('toleran salah ketik', () => {
    expect(names('gorang')).toContain('Mie Goreng Indomie')
    expect(names('indomei')).toEqual(['Mie Goreng Indomie'])
    expect(names('bimolo')).toEqual(['Minyak Goreng Bimoli 2 L'])
  })
  it('kata sangat pendek tidak menebak', () => {
    expect(names('te')).toEqual(['Teh Botol Sosro'])
    expect(names('tx')).toEqual([])
  })
  it('barcode dan kode persis di urutan teratas', () => {
    expect(names('8998866200318')).toEqual(['Mie Goreng Indomie'])
    expect(names('mie-01')).toEqual(['Mie Goreng Indomie'])
  })
  it('barang nonaktif tidak muncul', () => {
    expect(names('susu')).toEqual([])
  })
  it('favorit unggul bila skor sama', () => {
    expect(names('goreng')[0]).toBe('Minyak Goreng Bimoli 2 L')
  })
  it('batas jumlah hasil', () => {
    expect(rankItems(items, 'a', 2).length).toBeLessThanOrEqual(2)
  })
})
