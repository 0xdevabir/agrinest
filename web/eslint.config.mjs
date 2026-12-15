import { dirname } from 'node:path'
import { fileURLToPath } from 'node:url'
import { FlatCompat } from '@eslint/eslintrc'

const compat = new FlatCompat({ baseDirectory: dirname(fileURLToPath(import.meta.url)) })

const config = [
  { ignores: ['.next/**', 'node_modules/**', 'out/**', 'public/**', 'next-env.d.ts'] },
  ...compat.extends('next/core-web-vitals', 'next/typescript'),
  {
    // Existing code predates linting. These stay visible as warnings so CI is green
    // while the owning workstreams clean them up; tighten to 'error' afterwards.
    rules: {
      '@typescript-eslint/no-explicit-any': 'warn',
      '@typescript-eslint/no-unused-vars': ['warn', { argsIgnorePattern: '^_', varsIgnorePattern: '^_' }],
      // Scan photos are private, short-lived signed URLs and local blob previews; the
      // next/image optimizer would fetch and cache them server-side, so plain <img> is deliberate.
      '@next/next/no-img-element': 'off',
    },
  },
]

export default config
