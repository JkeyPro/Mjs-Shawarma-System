import { lazy, Suspense } from 'react'
import EmptyState from '../../components/feedback/EmptyState.jsx'

const ManagerOrdersPage = lazy(() => import('./manager/ManagerOrdersPage.jsx'))
const ManagerOverviewPage = lazy(() => import('./manager/ManagerOverviewPage.jsx'))
const ManagerAnalyticsPage = lazy(() => import('./manager/ManagerAnalyticsPage.jsx'))
const ManagerDeploymentsPage = lazy(() => import('./manager/ManagerDeploymentsPage.jsx'))
const ManagerInventoryPage = lazy(() => import('./manager/ManagerInventoryPage.jsx'))
const ManagerLocationsPage = lazy(() => import('./manager/ManagerLocationsPage.jsx'))
const ManagerPromotionsPage = lazy(() => import('./manager/ManagerPromotionsPage.jsx'))
const ManagerRefundsPage = lazy(() => import('./manager/ManagerRefundsPage.jsx'))
const ManagerSettingsPage = lazy(() => import('./manager/ManagerSettingsPage.jsx'))
const ManagerStaffPage = lazy(() => import('./manager/ManagerStaffPage.jsx'))
const ManagerZonesPage = lazy(() => import('./manager/ManagerZonesPage.jsx'))
const PosOrdersPage = lazy(() => import('./pos/PosOrdersPage.jsx'))
const PosPaymentsPage = lazy(() => import('./pos/PosPaymentsPage.jsx'))
const PosTerminalPage = lazy(() => import('./pos/PosTerminalPage.jsx'))
const KitchenOrdersPage = lazy(() => import('./kitchen/KitchenOrdersPage.jsx'))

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

  if (workspace === 'cashier' && page === 'payment') {
    return loadedPage(<PosPaymentsPage />)
  }

  if (workspace === 'kitchen' && page === 'queue') {
    return loadedPage(<KitchenOrdersPage />)
  }

  if (workspace === 'cashier' && page === 'dashboard') {
    return (
      <div className="dashboard-grid">
        <section className="panel panel-pad">
          <h3>Shift overview</h3>
          <EmptyState title="No shift data yet" description="Workspace activity will appear here." />
        </section>
        <section className="panel panel-pad">
          <h3>Live queue</h3>
          <EmptyState title="No orders in the queue" description="Incoming orders will appear here." />
        </section>
      </div>
    )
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

  if (workspace === 'manager' && page === 'promotions') {
    return loadedPage(<ManagerPromotionsPage />)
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
