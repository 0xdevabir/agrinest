import type { Metadata, Viewport } from 'next'
import { Hind_Siliguri } from 'next/font/google'
import type { ReactNode } from 'react'
import { PwaRuntime } from '@/components/PwaRuntime'
import { AppProvider } from '@/lib/app'
import './globals.css'

// Three weights, not four: each one is another font file to fetch on 3G (500 renders as 400).
const bangla = Hind_Siliguri({ subsets: ['bengali', 'latin'], weight: ['400', '600', '700'], variable: '--font-bangla', display: 'swap' })

export const metadata: Metadata = {
  title: 'AgriNest',
  description: 'আপনার জমি, ফসল আর কৃষি কর্মকর্তা, এক ম্যাপে।',
  manifest: '/manifest.webmanifest',
  icons: {
    icon: [{ url: '/favicon.svg', type: 'image/svg+xml' }, { url: '/icon-192.png', sizes: '192x192', type: 'image/png' }],
    apple: [{ url: '/apple-touch-icon.png', sizes: '180x180' }],
  },
  appleWebApp: { capable: true, title: 'AgriNest', statusBarStyle: 'black-translucent' },
}

export const viewport: Viewport = {
  width: 'device-width',
  initialScale: 1,
  viewportFit: 'cover',
  themeColor: '#f1f1f1',
}

export default function RootLayout({ children }: { children: ReactNode }) {
  return (
    <html lang="bn" className={bangla.variable}>
      <body><AppProvider>{children}<PwaRuntime /></AppProvider></body>
    </html>
  )
}
