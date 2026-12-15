// backend/app/Http/Controllers/Orchid/PushSubscriptionController.php の応答の形
export interface PushPublicKeyResponse { public_key: string }
export interface PushSubscriptionResponse { id: number, active: boolean, created_at: string }
export interface PushSubscriptionRequest { endpoint: string, keys: { p256dh: string, auth: string } }
export interface StoredPushSubscription { id: number, public_key: string }
