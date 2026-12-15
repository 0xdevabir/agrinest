import type { TabIcon } from '@/components/tab-icons'
import type { Role } from './app'

/**
 * Pages reached from the "আরও / More" tab (see TabBar in components/ui.tsx).
 * The tab bar keeps the 2–4 main places per role; everything else goes here.
 *
 * To add a page: append ONE line below. `roles` limits who sees it (omit for everyone).
 * Pick an icon from TabIcon in components/tab-icons.tsx, or add a 24×24 stroke path there.
 * `badge: 'alerts'` shows the unread-alerts count next to the entry.
 */
export type MoreLink = { href: string; icon: TabIcon; bn: string; en: string; roles?: Role[]; badge?: 'alerts' }

export const MORE_LINKS: MoreLink[] = [
  { href: '/alerts', icon: 'bell', bn: 'বিজ্ঞপ্তি', en: 'Notifications', badge: 'alerts' },
  { href: '/prices', icon: 'price', bn: 'বাজারদর', en: 'Market prices', roles: ['farmer', 'agent', 'officer', 'buyer', 'admin'] },
  { href: '/privacy', icon: 'lock', bn: 'গোপনীয়তা ও সম্মতি', en: 'Privacy & consent' },
  { href: '/passport', icon: 'badge', bn: 'কৃষি পাসপোর্ট', en: 'Krishi Passport', roles: ['farmer'] },
  { href: '/ledger', icon: 'price', bn: 'খরচ-আয়ের খাতা', en: 'Farm diary', roles: ['farmer'] },
  { href: '/incentives', icon: 'badge', bn: 'প্রণোদনা', en: 'Incentives', roles: ['farmer', 'officer', 'admin'] },
  { href: '/broadcast', icon: 'bell', bn: 'পরামর্শ পাঠান', en: 'Send advisory', roles: ['officer'] },
  { href: '/fertilizer', icon: 'field', bn: 'সার হিসাব', en: 'Fertilizer calculator', roles: ['farmer', 'agent', 'officer'] },
  { href: '/outbreaks', icon: 'shield', bn: 'রোগ রাডার', en: 'Outbreak radar', roles: ['farmer', 'agent', 'officer', 'admin'] },
  { href: '/disaster', icon: 'shield', bn: 'দুর্যোগ সুরক্ষা', en: 'Disaster Shield', roles: ['officer', 'admin', 'agent'] },
  // Other workstreams: add your page on its own line here (assistant, outbreaks, disaster, passport…).
]

export function moreLinksFor(role: Role | undefined): MoreLink[] {
  return role ? MORE_LINKS.filter((l) => !l.roles || l.roles.includes(role)) : []
}
