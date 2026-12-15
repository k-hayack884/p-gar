import axios from 'axios'
import type { InjectionKey } from 'vue'
import type { PushPublicKeyResponse, PushSubscriptionRequest, PushSubscriptionResponse } from '@/types/push'

export interface PushAdapter {
  getPublicKey(): Promise<string>
  subscribe(body: PushSubscriptionRequest): Promise<PushSubscriptionResponse>
  unsubscribe(id: number): Promise<void>
}
export const pushAdapterKey: InjectionKey<PushAdapter> = Symbol('pushAdapter')
const client = axios.create({ baseURL: 'http://localhost', withCredentials: true })
export const pushAdapter: PushAdapter = {
  async getPublicKey() { return (await client.get<PushPublicKeyResponse>('/api/orchid/push/public-key')).data.public_key },
  async subscribe(body) { return (await client.post<PushSubscriptionResponse>('/api/orchid/push/subscriptions', body)).data },
  async unsubscribe(id) {
    // 404 は『もう無い』ときだけ成功扱い。パスの誤りは push-api.spec のパス期待値で検出する
    try { await client.delete(`/api/orchid/push/subscriptions/${id}`) }
    catch (e) { if (!(axios.isAxiosError(e) && e.response?.status === 404)) throw e }
  },
}
