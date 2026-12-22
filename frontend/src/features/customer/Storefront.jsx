import { lazy, Suspense } from 'react'
import { workspaceNames } from '../../app/workspaceConfig.js'
import CustomerLayout from '../../layouts/CustomerLayout.jsx'

const AccountPage = lazy(() => import('./pages/AccountPage.jsx'))
const CartPage = lazy(() => import('./pages/CartPage.jsx'))
const HomePage = lazy(() => import('./pages/HomePage.jsx'))
const MenuPage = lazy(() => import('./pages/MenuPage.jsx'))
const TrackingPage = lazy(() => import('./pages/TrackingPage.jsx'))
const CheckoutPage = lazy(() => import('./pages/CheckoutPage.jsx'))
const AuthPage = lazy(() => import('./pages/AuthPage.jsx'))
const ProductPage = lazy(() => import('./pages/ProductPage.jsx'))

const customerNavigation = [
  { id: 'home', label: 'Home' },
  { id: 'menu', label: 'Menu' },
  { id: 'tracking', label: 'Orders' },
  { id: 'account', label: 'My account' },
]

export function Storefront({ activePage, onNavigate, onWorkspaceChange, getPath, productId }) {
  return (
    <CustomerLayout
      activePage={activePage}
      getPath={getPath}
      navigation={customerNavigation}
      onNavigate={onNavigate}
      onWorkspaceChange={onWorkspaceChange}
      workspaces={workspaceNames}
    >
      <Suspense fallback={<main className="page" aria-busy="true"><p className="muted" role="status">Loading page…</p></main>}>
        <StorefrontContent activePage={activePage} onNavigate={onNavigate} productId={productId} />
      </Suspense>
    </CustomerLayout>
  )
}

function StorefrontContent({ activePage, onNavigate, productId }) {
  return (
    <>
      {activePage === 'home' && <HomePage onNavigate={onNavigate} />}

      {(activePage === 'menu' || activePage === 'product') && (
        activePage === 'product'
          ? <ProductPage productId={productId} onNavigate={onNavigate} />
          : <MenuPage onNavigate={onNavigate} />
      )}

      {activePage === 'cart' && <CartPage onNavigate={onNavigate} />}

      {activePage === 'tracking' && <TrackingPage onNavigate={onNavigate} />}

      {activePage === 'account' && <AccountPage onNavigate={onNavigate} />}

      {activePage === 'checkout' && <CheckoutPage onNavigate={onNavigate} />}

      {activePage === 'login' && <AuthPage mode="login" />}

      {activePage === 'register' && <AuthPage mode="register" />}
    </>
  )
}
