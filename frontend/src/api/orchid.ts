import axios from 'axios'
import type { InjectionKey } from 'vue'
import type { OrchidResponse } from '@/types/orchid'

export interface OrchidAdapter { getCareProposals(): Promise<OrchidResponse> }
export const orchidAdapterKey: InjectionKey<OrchidAdapter> = Symbol('orchidAdapter')
const client = axios.create({ baseURL: 'http://localhost', withCredentials: true })
export const orchidAdapter: OrchidAdapter = {
  async getCareProposals() {
    const { data } = await client.get<OrchidResponse>('/api/orchid/care-proposals')
    return data
  },
}
