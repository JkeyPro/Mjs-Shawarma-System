import { Link } from 'react-router-dom'
import { useState } from 'react'
import WorkspaceSwitcher from '../components/navigation/WorkspaceSwitcher.jsx'
import { useAuth } from '../auth/useAuth.js'

export default function CustomerLayout({
  activePage,
  children,
  getPath,
  navigation,
  onNavigate,
  onWorkspaceChange,
  workspaces,
}) {
  const { user, logout, error: authError } = useAuth()
  const roles = user?.employee?.roles ?? []
  const [logoutError, setLogoutError] = useState('')
  const availableWorkspaces = Object.fromEntries(
    Object.entries(workspaces).filter(([workspace]) =>
      workspace === 'storefront' || roles.includes(workspace),
    ),
  )

  const signOut = async () => {
    setLogoutError('')
    try {
      await logout()
    } catch {
      setLogoutError('Sign out could not be completed. Please retry.')
    }
  }

  return (
    <>
      <header className="topbar">
        <Link className="brand" to={getPath('home')}>
          <img className="brand-mark" src="/images/mj-logo.png" alt="MJ's Shawarma" />
          <span>
            <span className="brand-name">MJ's Shawarma</span>
            <span className="brand-tag">ALWAYS BEST. FRESHLY MADE.</span>
          </span>
        </Link>
        <nav className="main-nav" aria-label="Customer navigation">
          {navigation.map(({ id, label }) => (
            <Link
              key={id}
              to={getPath(id)}
              className={`nav-link ${activePage === id ? 'active' : ''}`}
              aria-current={activePage === id ? 'page' : undefined}
            >
              {label}
            </Link>
          ))}
        </nav>
        <WorkspaceSwitcher
          activeWorkspace="storefront"
          onSelect={onWorkspaceChange}
          workspaces={availableWorkspaces}
          className="storefront-switcher"
        />
        <div className="customer-actions">
          {user
            ? <button className="text-button" type="button" onClick={signOut}>Sign out</button>
            : <Link className="text-button" to={getPath('login')}>Sign in</Link>}
          <button className="button cart-top" type="button" onClick={() => onNavigate('cart')}>
            Cart
          </button>
        </div>
      </header>
      <div className="promo-strip">Freshly made. Always best.</div>
      {authError && <p className="form-error customer-alert" role="alert">{authError}</p>}
      {logoutError && <p className="form-error customer-alert" role="alert">{logoutError}</p>}
      {children}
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
