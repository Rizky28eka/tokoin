import { ApiError, apiPost } from './api'

export interface Approval {
  token: string
  approverName: string
}

/**
 * Minta persetujuan PIN Owner/Manager ke server. Selalu butuh sinyal: PIN diperiksa di server (dengan batas percobaan dan
 * kunci yang sama seperti login) dan TIDAK PERNAH disimpan di perangkat; yang kembali hanya token sekali pakai.
 */
export async function requestApproval(
  input: { username: string; pin: string; saleId: string },
  fetchImpl?: typeof fetch,
): Promise<Approval> {
  try {
    const r = await apiPost<{ token: string; approver: { name: string } }>(
      '/approvals',
      { username: input.username.trim(), pin: input.pin, purpose: 'void', sale_id: input.saleId },
      fetchImpl,
    )
    return { token: r.token, approverName: r.approver.name }
  } catch (e) {
    if (e instanceof ApiError) {
      if (e.status === 401) throw e
      if (e.status === 422) throw new Error('Persetujuan gagal. Periksa nama pengguna dan PIN penyetuju (Owner atau Manager).')
      if (e.status === 409) throw new Error('Struk belum tersinkron ke server. Tunggu sinkron selesai lalu coba lagi.')
      if (e.status === 429) throw new Error('Terlalu banyak percobaan. Tunggu sebentar.')
      throw new Error('Server tidak bisa dihubungi. Void butuh persetujuan online.')
    }
    throw new Error('Tidak ada sinyal. Void butuh persetujuan PIN manajer secara online.')
  }
}

/**
 * Persetujuan kasbon di atas batas atau untuk pelanggan menunggak. Sama seperti void: online, PIN tidak disimpan di perangkat;
 * token sekali pakai terikat ke pelanggan, jumlah kasbon, dan perangkat ini, dan hanya berlaku beberapa menit.
 */
export async function requestCreditApproval(
  input: { username: string; pin: string; customerId: number; amount: number },
  fetchImpl?: typeof fetch,
): Promise<Approval> {
  try {
    const r = await apiPost<{ token: string; approver: { name: string } }>(
      '/approvals',
      { username: input.username.trim(), pin: input.pin, purpose: 'credit', customer_id: input.customerId, amount: input.amount },
      fetchImpl,
    )
    return { token: r.token, approverName: r.approver.name }
  } catch (e) {
    if (e instanceof ApiError) {
      if (e.status === 401) throw e
      if (e.status === 422) throw new Error('Persetujuan gagal. Periksa nama pengguna dan PIN penyetuju (Owner atau Manager).')
      if (e.status === 429) throw new Error('Terlalu banyak percobaan. Tunggu sebentar.')
      throw new Error('Server tidak bisa dihubungi. Kasbon di atas batas butuh persetujuan online.')
    }
    throw new Error('Tidak ada sinyal. Kasbon di atas batas butuh persetujuan PIN manajer secara online.')
  }
}
