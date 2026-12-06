import axios from 'axios'
import type { InjectionKey } from 'vue'
import type { OrchidResponse } from '@/types/orchid'

export type WorkPayload = Record<string, string | number>
export interface OrchidAdapter {
  getCareProposals(): Promise<OrchidResponse>
  recordFertilization(plantId: number, payload: WorkPayload): Promise<unknown>
  recordRepotting(plantId: number, payload: WorkPayload): Promise<unknown>
  recordMovement(plantId: number, payload: WorkPayload): Promise<unknown>
  recordWatering(plantId: number, payload: WorkPayload): Promise<unknown>
  recordMoistureCheck(plantId: number, payload: WorkPayload): Promise<unknown>
}
export const orchidAdapterKey: InjectionKey<OrchidAdapter> = Symbol('orchidAdapter')
const client = axios.create({ baseURL: 'http://localhost', withCredentials: true })
export const orchidAdapter: OrchidAdapter = {
  async getCareProposals() {
    const { data } = await client.get<OrchidResponse>('/api/orchid/care-proposals')
    return data
  },
  async recordFertilization(plantId, payload) { return (await client.post(`/api/orchid/plants/${plantId}/fertilizations`, payload)).data },
  async recordRepotting(plantId, payload) { return (await client.post(`/api/orchid/plants/${plantId}/repottings`, payload)).data },
  async recordMovement(plantId, payload) { return (await client.post(`/api/orchid/plants/${plantId}/moves`, payload)).data },
  async recordWatering(plantId, payload) { return (await client.post(`/api/orchid/plants/${plantId}/waterings`, payload)).data },
  async recordMoistureCheck(plantId, payload) { return (await client.post(`/api/orchid/plants/${plantId}/moisture-checks`, payload)).data },
}
