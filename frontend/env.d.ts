/// <reference types="vite/client" />

interface ImportMetaEnv {
  // 未設定は http://localhost。空文字は相対パス（同一オリジン）。
  readonly VITE_API_BASE_URL?: string
}
