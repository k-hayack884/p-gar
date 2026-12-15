import axios from 'axios'

// 未設定は従来どおり http://localhost。空文字を指定すると相対パス（同一オリジン）になる。
const baseURL = import.meta.env.VITE_API_BASE_URL ?? 'http://localhost'

export function createApiClient() {
  return axios.create({ baseURL, withCredentials: true })
}
