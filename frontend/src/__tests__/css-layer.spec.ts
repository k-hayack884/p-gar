// @vitest-environment node
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// 効果の証明は計算済みスタイルの実測が主。ここは base.css を層に入れ忘れる退行の早期検知だけ
const mainCss = readFileSync(fileURLToPath(new URL('../assets/main.css', import.meta.url)), 'utf8')

describe('main.css', () => {
  it('base.css を base 層に入れ、Tailwind のユーティリティが勝てるようにする', () => {
    expect(mainCss).toMatch(/@import\s+['"]\.\/base\.css['"]\s+layer\(base\)\s*;/)
  })
})
