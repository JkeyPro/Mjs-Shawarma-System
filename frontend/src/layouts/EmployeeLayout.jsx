import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useAuth } from '../auth/useAuth.js'
import WorkspaceSwitcher from '../components/navigation/WorkspaceSwitcher.jsx'
import {
  employeeWorkspaceConfig,
  pageDescriptions,
  workspaceNames,
} from '../app/workspaceConfig.js'

export default function EmployeeLayout({
  children,
  onNavigate,
  onWorkspaceChange,
  page,
  workspace,
}) {
  const isManager = workspace === 'manager'
  const { heading, navigation } = employeeWorkspaceConfig[workspace]
  const title = navigation.find((item) => item.id === page)?.label || 'Workspace'
  const { user, logout } = useAuth()
  const navigate = useNavigate()
  const [logoutError, setLogoutError] = useState('')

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
          <small>{heading}</small>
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
          <strong>{user?.employee?.full_name ?? user?.name ?? workspaceNames[workspace]}</strong>
          <div className="small-text">{workspaceNames[workspace]} workspace</div>
          <button className="text-button" type="button" onClick={() => onWorkspaceChange('storefront')}>
            Switch to customer site →
          </button>
          <button className="text-button" type="button" onClick={signOut}>Sign out</button>
          {logoutError && <p className="small-text" role="alert">{logoutError}</p>}
        </div>
      </aside>
      <div className="cashier-main">
        <header className="cashier-topline">
          <strong>{title}</strong>
          <span className="small-text muted">Live operations</span>
          <WorkspaceSwitcher
            activeWorkspace={workspace}
            onSelect={onWorkspaceChange}
            workspaces={workspaceNames}
          />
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
