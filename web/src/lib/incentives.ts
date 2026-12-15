import { fetchBlob } from './disaster'

export type Item = { name_bn: string; name_en?: string | null; qty: number; unit: string }
export type Program = {
  id: number; name_bn: string; name_en: string; crop: string; district: string | null; upazila: string | null
  min_acres: number; max_acres: number | null; items: Item[]; status: 'open' | 'closed'; ends_on: string | null
  counts?: { eligible: number; approved: number; distributed: number }
}
export type Beneficiary = {
  id: number; farmer: string | null; village: string | null; union: string | null; field: string | null
  acres: number; status: 'eligible' | 'approved' | 'rejected' | 'distributed'; flags: string[]; reason: string | null; distributed_at: string | null
}

export async function downloadIncentiveCsv(id: number) {
  const url = URL.createObjectURL(await fetchBlob(`/incentives/${id}/export.csv`))
  const a = document.createElement('a')
  a.href = url
  a.download = `incentive-${id}-${new Date().toISOString().slice(0, 10)}.csv`
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(url), 10_000)
}
