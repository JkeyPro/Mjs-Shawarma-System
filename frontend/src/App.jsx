import { useState } from 'react'
import './prototype.css'
import './App.css'

const customerNavigation = [
  { id: 'home', label: 'Home' },
  { id: 'menu', label: 'Menu' },
  { id: 'tracking', label: 'Track order' },
  { id: 'account', label: 'My account' },
]

const cashierNavigation = [
  { id: 'dashboard', label: 'Dashboard' },
  { id: 'pos', label: 'Point of sale' },
  { id: 'orders', label: 'Order management' },
  { id: 'payment', label: 'Payment' },
  { id: 'receipt', label: 'Receipt' },
  { id: 'cashier-account', label: 'Account' },
]

const managerNavigation = [
  { id: 'overview', label: 'Overview' },
  { id: 'locations', label: 'Locations' },
  { id: 'deployments', label: 'Cart deployments' },
  { id: 'inventory', label: 'Inventory' },
  { id: 'transfers', label: 'Stock transfers' },
  { id: 'reconciliation', label: 'Reconciliation' },
  { id: 'analytics', label: 'Analytics' },
  { id: 'activity', label: 'Activity log' },
  { id: 'manager-account', label: 'Account settings' },
]

const workspaceNames = {
  storefront: 'Customer site',
  cashier: 'Cashier',
  manager: 'Manager',
}

const pageDescriptions = {
  dashboard: 'Cashier workspace overview',
  pos: 'Build a point-of-sale order',
  orders: 'Manage incoming orders',
  payment: 'Review and record payment',
  receipt: 'Completed-order receipts',
  'cashier-account': 'Cashier account settings',
  overview: 'Business operations overview',
  locations: 'Manage permanent branches and event locations',
  deployments: 'Manage mobile-cart deployment records',
  inventory: 'Inventory accounts and stock balances',
  transfers: 'Move stock between inventory accounts',
  reconciliation: 'Review physical stock counts',
  analytics: 'Business performance reports',
  activity: 'Review recorded business actions',
  'manager-account': 'Manager account settings',
}

function WorkspaceSwitcher({ activeWorkspace, onSelect, className = '' }) {
  return (
    <div className={`workspace-switcher ${className}`} aria-label="Workspace preview">
      {Object.entries(workspaceNames).map(([workspace, label]) => (
        <button
          key={workspace}
          type="button"
          className={`button ghost small ${activeWorkspace === workspace ? 'active' : ''}`}
          aria-pressed={activeWorkspace === workspace}
          onClick={() => onSelect(workspace)}
        >
          {label}
        </button>
      ))}
    </div>
  )
}

function EmptyState({ symbol = '＋', title, description, action }) {
  return (
    <div className="empty-state">
      <div className="empty-symbol" aria-hidden="true">{symbol}</div>
      <h2>{title}</h2>
      <p className="muted">{description}</p>
      {action}
    </div>
  )
}

function Storefront({ activePage, onNavigate, onWorkspaceChange }) {
  const navigate = (page) => (event) => {
    event.preventDefault()
    onNavigate(page)
  }

  return (
    <>
      <header className="topbar">
        <a className="brand" href="#home" onClick={navigate('home')}>
          <img className="brand-mark" src="/images/mj-logo.png" alt="MJ's Shawarma" />
          <span>
            <span className="brand-name">MJ's Shawarma</span>
            <span className="brand-tag">ALWAYS BEST. FRESHLY MADE.</span>
          </span>
        </a>
        <nav className="main-nav" aria-label="Customer navigation">
          {customerNavigation.map(({ id, label }) => (
            <a
              key={id}
              href={`#${id}`}
              className={`nav-link ${activePage === id ? 'active' : ''}`}
              aria-current={activePage === id ? 'page' : undefined}
              onClick={navigate(id)}
            >
              {label}
            </a>
          ))}
        </nav>
        <WorkspaceSwitcher
          activeWorkspace="storefront"
          onSelect={onWorkspaceChange}
          className="storefront-switcher"
        />
        <button className="button cart-top" type="button" onClick={() => onNavigate('cart')}>
          Cart
        </button>
      </header>
      <div className="promo-strip">Freshly made. Always best.</div>

      {activePage === 'home' && (
        <main className="page">
          <section className="home-hero">
            <div className="hero-copy">
              <span className="eyebrow">Fresh off the grill</span>
              <h1>Your next bite.<br />Your new favorite.</h1>
              <p>Juicy shawarma, golden fries and a whole lot of flavor.</p>
              <button className="button" type="button" onClick={() => onNavigate('menu')}>
                Explore the menu →
              </button>
            </div>
            <div className="hero-photo" role="img" aria-label="Fresh shawarma wrap" />
          </section>
          <div className="section-head">
            <div>
              <h2>Our menu</h2>
              <span className="small-text muted">The menu will appear here when it is ready.</span>
            </div>
            <button className="text-button" type="button" onClick={() => onNavigate('menu')}>
              View menu →
            </button>
          </div>
          <section className="panel">
            <EmptyState
              title="No menu items yet"
              description="Products will appear here once they are added to the catalog."
            />
          </section>
          <section className="promo-card">
            <div>
              <h3>Offers and promotions</h3>
              <p>Available promotions will appear here when configured.</p>
            </div>
          </section>
        </main>
      )}

      {activePage === 'menu' && (
        <main className="page">
          <div className="page-heading">
            <div>
              <h1>Good food. Great choices.</h1>
              <p className="subtitle">The menu is ready to be set up.</p>
            </div>
          </div>
          <section className="panel">
            <EmptyState
              title="No products yet"
              description="Menu items will appear here once the catalog is connected."
            />
          </section>
        </main>
      )}

      {activePage === 'cart' && (
        <main className="page">
          <div className="page-heading">
            <div>
              <h1>Your cart</h1>
              <p className="subtitle">Your order will appear here.</p>
            </div>
          </div>
          <section className="panel">
            <EmptyState
              title="Your cart is empty"
              description="Choose an item from the menu to get started."
              action={<button className="button" type="button" onClick={() => onNavigate('menu')}>Browse the menu</button>}
            />
          </section>
        </main>
      )}

      {activePage === 'tracking' && (
        <main className="page">
          <div className="page-heading">
            <div>
              <h1>Track your order</h1>
              <p className="subtitle">Order progress will appear here.</p>
            </div>
          </div>
          <section className="panel">
            <EmptyState
              symbol="⌖"
              title="No active orders"
              description="There are no orders to track yet."
            />
          </section>
        </main>
      )}

      {activePage === 'account' && (
        <main className="page">
          <div className="page-heading">
            <div>
              <h1>My account</h1>
              <p className="subtitle">Your account details and order history will appear here.</p>
            </div>
          </div>
          <section className="panel">
            <EmptyState
              symbol="◎"
              title="Account setup is not connected yet"
              description="Customer profile and saved-address features will be available here."
            />
          </section>
        </main>
      )}

      <footer className="store-footer">
        <div>
          <strong>MJ's Shawarma</strong>
          <div className="muted">Big flavor. Made fresh. Always best.</div>
        </div>
        <div>Customer ordering preview</div>
      </footer>
    </>
  )
}

function WorkspaceContent({ workspace, page, onNavigate }) {
  if (workspace === 'cashier' && page === 'pos') {
    return (
      <div className="pos-layout">
        <section className="panel panel-pad">
          <h3>Products</h3>
          <EmptyState
            title="No products available"
            description="Products will appear here when the catalog is set up."
          />
        </section>
        <aside className="panel panel-pad">
          <h3>Current order</h3>
          <EmptyState
            title="No items selected"
            description="Selected items will appear here."
          />
        </aside>
      </div>
    )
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

  if (workspace === 'manager' && page === 'overview') {
    return (
      <div className="manager-grid">
        <section className="panel panel-pad">
          <h3>Business overview</h3>
          <EmptyState title="No business data yet" description="Configured operations will appear here." />
        </section>
        <section className="panel panel-pad">
          <h3>Needs attention</h3>
          <EmptyState title="Nothing to review yet" description="Important updates will appear here." />
        </section>
      </div>
    )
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

function EmployeeWorkspace({ workspace, page, onNavigate, onWorkspaceChange }) {
  const isManager = workspace === 'manager'
  const navigation = isManager ? managerNavigation : cashierNavigation
  const title = navigation.find((item) => item.id === page)?.label || 'Workspace'

  return (
    <div className="cashier-shell">
      <aside className={`cashier-sidebar ${isManager ? 'manager-sidebar' : ''}`}>
        <div className="cashier-brand">
          <img className="cashier-logo" src="/images/mj-logo.png" alt="MJ's Shawarma" />
          {isManager && <strong>MJ's<br />SHAWARMA</strong>}
          <small>{isManager ? 'MANAGER WORKSPACE' : 'CASHIER WORKSPACE'}</small>
        </div>
        <nav className="cashier-nav" aria-label={`${workspaceNames[workspace]} navigation`}>
          {navigation.map(({ id, label }) => (
            <button
              key={id}
              type="button"
              className={page === id ? 'active' : ''}
              aria-current={page === id ? 'page' : undefined}
              onClick={() => onNavigate(id)}
            >
              {label}
            </button>
          ))}
        </nav>
        <div className="cashier-user">
          <strong>{workspaceNames[workspace]} preview</strong>
          <div className="small-text">No employee account connected</div>
          <button className="text-button" type="button" onClick={() => onWorkspaceChange('storefront')}>
            Switch to customer site →
          </button>
        </div>
      </aside>
      <div className="cashier-main">
        <header className="cashier-topline">
          <strong>{title}</strong>
          <span className="small-text muted">Workspace preview · No live data</span>
          <WorkspaceSwitcher activeWorkspace={workspace} onSelect={onWorkspaceChange} />
        </header>
        <main className="cashier-content">
          <div className="cashier-page-title">
            <p className="eyebrow">{isManager ? 'MANAGEMENT WORKSPACE' : 'CASHIER WORKSPACE'}</p>
            <h1>{title}</h1>
            <p className="subtitle">{pageDescriptions[page]}</p>
          </div>
          <WorkspaceContent workspace={workspace} page={page} onNavigate={onNavigate} />
        </main>
      </div>
    </div>
  )
}

function App() {
  const [workspace, setWorkspace] = useState('storefront')
  const [customerPage, setCustomerPage] = useState('home')
  const [cashierPage, setCashierPage] = useState('dashboard')
  const [managerPage, setManagerPage] = useState('overview')

  const selectWorkspace = (nextWorkspace) => setWorkspace(nextWorkspace)
  const selectEmployeePage = (page) => {
    if (workspace === 'manager') {
      setManagerPage(page)
    } else {
      setCashierPage(page)
    }
  }

  if (workspace === 'storefront') {
    return (
      <Storefront
        activePage={customerPage}
        onNavigate={setCustomerPage}
        onWorkspaceChange={selectWorkspace}
      />
    )
  }

  return (
    <EmployeeWorkspace
      workspace={workspace}
      page={workspace === 'manager' ? managerPage : cashierPage}
      onNavigate={selectEmployeePage}
      onWorkspaceChange={selectWorkspace}
    />
  )
}

export default App
