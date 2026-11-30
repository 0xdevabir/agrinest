'use client'

import { usePathname, useRouter } from 'next/navigation'
import { useEffect, type ReactNode } from 'react'
import { ConsentGate } from '@/components/consent'
import { FieldBackdrop } from '@/components/FieldBackdrop'
import { NetworkStatus } from '@/components/network'
import { TabBar } from '@/components/ui'
import { useApp } from '@/lib/app'

export default function AppLayout({ children }: { children: ReactNode }) {
  const { user, ready } = useApp()
  const router = useRouter()
  const path = usePathname()

  useEffect(() => { if (ready && !user) router.replace('/login') }, [ready, user, router])

  if (!user) return <div className="login"><FieldBackdrop /></div>
  return <><div className="app-main" key={path}>{children}</div><NetworkStatus /><TabBar /><ConsentGate /></>
}
