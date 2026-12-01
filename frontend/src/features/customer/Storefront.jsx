import AccountPage from './pages/AccountPage.jsx'
import CartPage from './pages/CartPage.jsx'
import HomePage from './pages/HomePage.jsx'
import MenuPage from './pages/MenuPage.jsx'
import TrackingPage from './pages/TrackingPage.jsx'
import CheckoutPage from './pages/CheckoutPage.jsx'
import AuthPage from './pages/AuthPage.jsx'
import ProductPage from './pages/ProductPage.jsx'
import { workspaceNames } from '../../app/workspaceConfig.js'
import CustomerLayout from '../../layouts/CustomerLayout.jsx'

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
      <StorefrontContent activePage={activePage} onNavigate={onNavigate} productId={productId} />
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
