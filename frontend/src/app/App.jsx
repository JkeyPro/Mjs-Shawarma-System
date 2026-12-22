import { lazy, Suspense, useEffect, useRef } from 'react'
import { Link, Navigate, Outlet, useLocation, useNavigate, useOutletContext } from 'react-router-dom'
import EmptyState from '../components/feedback/EmptyState.jsx'
import { Storefront } from '../features/customer/Storefront.jsx'
import { useAuth } from '../auth/useAuth.js'
import PasswordChangePage from '../features/auth/PasswordChangePage.jsx'
import {
  customerRoutes,
  employeeRoutes,
  getRoutePath,
  getWorkspaceForPath,
  workspaceRoutes,
} from './paths.js'

const WorkspaceContent = lazy(() => import('../features/employee/WorkspaceContent.jsx'))
const CashierLayout = lazy(() => import('../layouts/CashierLayout.jsx'))
const ManagerLayout = lazy(() => import('../layouts/ManagerLayout.jsx'))

function navigateTo(navigate, routes, key) {
  navigate(getRoutePath(routes, key))
}

export function WorkspaceRouteLayout() {
  const location = useLocation()
  const navigate = useNavigate()
  const lastVisitedRoutes = useRef({ ...workspaceRoutes })
  const activeWorkspace = getWorkspaceForPath(location.pathname)
  const { user } = useAuth()

  useEffect(() => {
    if (activeWorkspace) {
      lastVisitedRoutes.current[activeWorkspace] = location.pathname
    }
  }, [activeWorkspace, location.pathname])

  const switchWorkspace = (workspace) => {
    if (workspace === activeWorkspace) {
      return
    }

    if (activeWorkspace) {
      lastVisitedRoutes.current[activeWorkspace] = location.pathname
    }

    navigate(getRoutePath(lastVisitedRoutes.current, workspace))
  }

  if (user?.employee?.must_change_password) {
    return <PasswordChangePage />
  }

  return <Outlet context={{ switchWorkspace }} />
}

export function CustomerPage({ page }) {
  const navigate = useNavigate()
  const location = useLocation()
  const productId = location.pathname.match(/^\/menu\/(\d+)$/)?.[1] ?? null
  const { switchWorkspace } = useOutletContext()

  return (
    <Storefront
      activePage={page}
      getPath={(nextPage) => getRoutePath(customerRoutes, nextPage)}
    onNavigate={(nextPage, options = {}) => {
      const path = getRoutePath(customerRoutes, nextPage)
      const returnTo = options.returnTo
        ? `?returnTo=${encodeURIComponent(options.returnTo)}`
        : ''
      navigate(`${path}${returnTo}`)
    }}
      onWorkspaceChange={switchWorkspace}
      productId={productId}
    />
  )
}

export function EmployeePage({ workspace, page }) {
  const navigate = useNavigate()
  const location = useLocation()
  const { user, loading } = useAuth()
  const { switchWorkspace } = useOutletContext()
  const routes = employeeRoutes[workspace]

  if (!routes) {
    throw new Error(`No employee routes are configured for "${workspace}".`)
  }

  if (loading) {
    return <main className="page"><p role="status">Checking your account…</p></main>
  }
  if (!user) {
    return <Navigate to={`/login?returnTo=${encodeURIComponent(location.pathname)}`} replace />
  }
  const roles = user.employee?.roles ?? []
  const requiredRole = workspace
  if (!roles.includes(requiredRole)) {
    return (
      <main className="page">
        <section className="panel panel-pad">
          <h1>Workspace access required</h1>
          <p className="subtitle">Your account is not authorized to open this workspace.</p>
        </section>
      </main>
    )
  }

  const Layout = workspace === 'manager' ? ManagerLayout : CashierLayout
  const onNavigate = (nextPage) => navigateTo(navigate, routes, nextPage)

  return (
    <Suspense fallback={<main className="page"><p role="status">Loading workspace…</p></main>}>
      <Layout
        page={page}
        onNavigate={onNavigate}
        onWorkspaceChange={switchWorkspace}
      >
        <WorkspaceContent workspace={workspace} page={page} onNavigate={onNavigate} />
      </Layout>
    </Suspense>
  )
}

export function NotFoundPage() {
  return (
    <main className="page">
      <section className="panel">
        <EmptyState
          title="Page not found"
          description="The page you are looking for does not exist."
          action={<Link className="button" to="/">Return to the customer home page</Link>}
        />
      </section>
    </main>
  )
}
