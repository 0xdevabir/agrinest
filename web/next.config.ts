import type { NextConfig } from 'next'

const nextConfig: NextConfig = {
  output: 'standalone',
  async rewrites() {
    const api = process.env.API_PROXY_TARGET || 'http://127.0.0.1:8000'
    return [
      { source: '/api/:path*', destination: `${api}/api/:path*` },
      { source: '/storage/:path*', destination: `${api}/storage/:path*` },
    ]
  },
  // The service worker must never be served stale, or a fixed bug lives on in every phone.
  async headers() {
    return [
      {
        source: '/sw.js',
        headers: [
          { key: 'Cache-Control', value: 'no-cache, no-store, must-revalidate' },
          { key: 'Service-Worker-Allowed', value: '/' },
        ],
      },
    ]
  },
}

export default nextConfig
