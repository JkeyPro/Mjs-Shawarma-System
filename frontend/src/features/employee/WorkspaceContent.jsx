import { lazy, Suspense } from 'react'
import EmptyState from '../../components/feedback/EmptyState.jsx'
import EmployeeAccountPage from './EmployeeAccountPage.jsx'

const ManagerOrdersPage = lazy(() => import('./manager/ManagerOrdersPage.jsx'))
const ManagerOverviewPage = lazy(() => import('./manager/ManagerOverviewPage.jsx'))
const ManagerProductsPage = lazy(() => import('./manager/ManagerProductsPage.jsx'))
const ManagerAnalyticsPage = lazy(() => import('./manager/ManagerAnalyticsPage.jsx'))
const ManagerDeploymentsPage = lazy(() => import('./manager/ManagerCartDeploymentsPage.jsx'))
const ManagerInventoryPage = lazy(() => import('./manager/ManagerInventoryPage.jsx'))
const ManagerLocationsPage = lazy(() => import('./manager/ManagerLocationsPage.jsx'))
const ManagerRefundsPage = lazy(() => import('./manager/ManagerRefundsPage.jsx'))
const ManagerSettingsPage = lazy(() => import('./manager/ManagerSettingsPage.jsx'))
const ManagerStaffPage = lazy(() => import('./manager/ManagerStaffPage.jsx'))
const ManagerZonesPage = lazy(() => import('./manager/ManagerZonesPage.jsx'))
const PosOrdersPage = lazy(() => import('./pos/PosOrdersPage.jsx'))
const PosTerminalPage = lazy(() => import('./pos/PosTerminalPage.jsx'))
const PosReceiptsPage = lazy(() => import('./pos/PosReceiptsPage.jsx'))
const CashierDashboardPage = lazy(() => import('./pos/CashierDashboardPage.jsx'))

function loadedPage(page) {
  return (
    <Suspense fallback={<section className="panel panel-pad"><p role="status">Loading workspace…</p></section>}>
      {page}
    </Suspense>
  )
}

export default function WorkspaceContent({ workspace, page, onNavigate }) {
  if (workspace === 'cashier' && page === 'pos') {
    return loadedPage(<PosTerminalPage />)
  }

  if (workspace === 'cashier' && page === 'orders') {
    return loadedPage(<PosOrdersPage />)
  }

  if (workspace === 'cashier' && page === 'receipt') {
    return loadedPage(<PosReceiptsPage />)
  }

  if (workspace === 'cashier' && page === 'dashboard') {
    return loadedPage(<CashierDashboardPage />)
  }

  if (workspace === 'cashier' && page === 'cashier-account') {
    return loadedPage(<EmployeeAccountPage />)
  }

  if (workspace === 'manager' && page === 'orders') {
    return loadedPage(<ManagerOrdersPage />)
  }

  if (workspace === 'manager' && page === 'overview') {
    return loadedPage(<ManagerOverviewPage onNavigate={onNavigate} />)
  }

  if (workspace === 'manager' && page === 'analytics') {
    return loadedPage(<ManagerAnalyticsPage />)
  }

  if (workspace === 'manager' && page === 'refunds') {
    return loadedPage(<ManagerRefundsPage />)
  }

  if (workspace === 'manager' && page === 'settings') {
    return loadedPage(<ManagerSettingsPage />)
  }

  if (workspace === 'manager' && page === 'locations') {
    return loadedPage(<ManagerLocationsPage />)
  }

  if (workspace === 'manager' && page === 'deployments') {
    return loadedPage(<ManagerDeploymentsPage />)
  }

  if (workspace === 'manager' && page === 'inventory') {
    return loadedPage(<ManagerInventoryPage />)
  }

  if (workspace === 'manager' && page === 'products') {
    return loadedPage(<ManagerProductsPage />)
  }

  if (workspace === 'manager' && page === 'staff') {
    return loadedPage(<ManagerStaffPage />)
  }

  if (workspace === 'manager' && page === 'zones') {
    return loadedPage(<ManagerZonesPage />)
  }

  const titles = {
    orders: 'No orders yet',
    payment: 'No payment to review',
    receipt: 'No completed receipts',
    'cashier-account': 'Account setup is not connected yet',
    locations: 'No locations configured',
    deployments: 'No cart deployments yet',
    inventory: 'No inventory accounts yet',
    transfers: 'No stock transfers yet',
    reconciliation: 'No stock counts to reconcile',
    analytics: 'No reporting data yet',
    activity: 'No activity records yet',
    'manager-account': 'Account settings are not connected yet',
  }

  return (
    <section className="panel">
      <EmptyState
        title={titles[page] || 'Nothing here yet'}
        description="This workspace is a design preview. No business records have been added."
        action={workspace === 'cashier' && page === 'orders'
          ? <button className="button" type="button" onClick={() => onNavigate('pos')}>Open point of sale</button>
          : null}
      />
    </section>
  )
}
