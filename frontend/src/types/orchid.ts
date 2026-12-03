export type Urgency = 'high' | 'medium' | 'low' | null
export interface Proposal {
  action: string
  status?: string
  due_on: string | null
  reasons: { type: string; text: string }[]
  unconfirmed: string[]
  uncertainty: string | null
  urgency: Exclude<Urgency, 'high'>
  evidence: unknown
}
export interface OrchidItem {
  plant: { id: number; name: string; category: string | null }
  zone: { id: number; name: string; environment: string | null } | null
  urgency: Urgency
  proposals: {
    watering: Proposal & { next_check_on: string | null }
    fertilizing: Proposal
    repotting: Proposal
    movement: Proposal & { calculated_at: string | null; destination_candidates: unknown }
  }
}
export interface OrchidResponse { as_of: string; items: OrchidItem[] }
