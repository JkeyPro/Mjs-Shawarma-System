import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import {
  ArrowLeftRight,
  ChartNoAxesCombined,
  CircleUserRound,
  ClipboardCheck,
  ClipboardList,
  CreditCard,
  LayoutDashboard,
  LogOut,
  MapPin,
  Package,
  ReceiptText,
  Settings,
  ShoppingBag,
  Truck,
  Users,
  UtensilsCrossed,
} from 'lucide-react'
import { useAuth } from '../auth/useAuth.js'
import { api } from '../api/client.js'
import {
  employeeWorkspaceConfig,
  pageDescriptions,
  workspaceNames,
} from '../app/workspaceConfig.js'

const navigationIcons = {
  dashboard: LayoutDashboard,
  pos: ShoppingBag,
  orders: ClipboardList,
  preparation: ClipboardCheck,
  payment: CreditCard,
  receipt: ReceiptText,
  'cashier-account': CircleUserRound,
  overview: LayoutDashboard,
  refunds: ArrowLeftRight,
  locations: MapPin,
  deployments: Truck,
  inventory: Package,
  products: UtensilsCrossed,
  staff: Users,
  zones: MapPin,
  analytics: ChartNoAxesCombined,
  settings: Settings,
  queue: ClipboardCheck,
}

export default function EmployeeLayout({
  children,
  onNavigate,
  page,
  workspace,
}) {
  const isManager = workspace === 'manager'
  const isCashier = workspace === 'cashier'
  const { heading, navigation } = employeeWorkspaceConfig[workspace]
  const title = navigation.find((item) => item.id === page)?.label || 'Workspace'
  const { user, logout } = useAuth()
  const navigate = useNavigate()
  const [logoutError, setLogoutError] = useState('')
  const [currentDateTime, setCurrentDateTime] = useState(() => new Date())
  const [activeOrderCount, setActiveOrderCount] = useState(0)
  const accountName = user?.employee?.full_name ?? user?.name ?? workspaceNames[workspace]
  const firstName = accountName.trim().split(/\s+/)[0]

  useEffect(() => {
    if (!isCashier) return undefined

    const timer = window.setInterval(() => setCurrentDateTime(new Date()), 1000)
    return () => window.clearInterval(timer)
  }, [isCashier])

  useEffect(() => {
    if (!isCashier) return undefined
    let active = true
    const loadOrderCount = async () => {
      try {
        const { data } = await api.get('/pos/orders', { params: { channel: 'all', active_only: true } })
        if (active) setActiveOrderCount(Number(data.orders.total ?? 0))
      } catch {
        // Navigation remains available if the count request is unavailable.
      }
    }
    loadOrderCount()
    const timer = window.setInterval(loadOrderCount, 5_000)
    return () => { active = false; window.clearInterval(timer) }
  }, [isCashier])

  const dateTimeLabel = new Intl.DateTimeFormat('en-PH', {
    dateStyle: 'medium',
    timeStyle: 'medium',
    timeZone: 'Asia/Manila',
  }).format(currentDateTime)

  const signOut = async () => {
    setLogoutError('')
    try {
      await logout()
      navigate('/login')
    } catch {
      setLogoutError('You could not be signed out. Please try again.')
    }
  }

  return (
    <div className="cashier-shell">
      <aside className={`cashier-sidebar ${isManager ? 'manager-sidebar' : ''}`}>
        <div className="cashier-brand">
          <img className="cashier-logo" src="/images/mj-logo.png" alt="MJ's Shawarma" />
          {isManager && <strong>MJ's<br />SHAWARMA</strong>}
          <small>{firstName}</small>
        </div>
        <nav className="cashier-nav" aria-label={`${workspaceNames[workspace]} navigation`}>
          {navigation.map(({ id, label }) => {
            const Icon = navigationIcons[id]
            return (
              <button
                key={id}
                type="button"
                className={page === id ? 'active' : ''}
                aria-current={page === id ? 'page' : undefined}
                onClick={() => onNavigate(id)}
              >
                <Icon aria-hidden="true" size={20} strokeWidth={1.9} />
                <span className="cashier-nav-label">{label}</span>
                {isCashier && id === 'orders' && activeOrderCount > 0 && <span className="cashier-nav-count">{activeOrderCount}</span>}
              </button>
            )
          })}
        </nav>
        <div className="cashier-user">
          <button
            aria-label="Sign out"
            className="text-button sign-out-button"
            onClick={signOut}
            type="button"
          >
            <LogOut aria-hidden="true" size={15} strokeWidth={2.2} />
            <span>Sign out</span>
          </button>
          {logoutError && <p className="small-text" role="alert">{logoutError}</p>}
        </div>
      </aside>
      <div className="cashier-main">
        <header className="cashier-topline">
          <strong>{title}</strong>
          <span className="small-text muted">{isCashier ? dateTimeLabel : 'Live operations'}</span>
        </header>
        <main className="cashier-content">
          <div className="cashier-page-title">
            <p className="eyebrow">{heading}</p>
            <h1>{title}</h1>
            <p className="subtitle">{pageDescriptions[page]}</p>
          </div>
          {children}
        </main>
      </div>
    </div>
  )
}
