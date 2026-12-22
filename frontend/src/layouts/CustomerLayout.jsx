import { Link } from 'react-router-dom'
import { useCallback, useEffect, useRef, useState } from 'react'
import { ChevronRight, CircleCheck, ClipboardList, House, Menu, ShoppingBag, UserRound, UtensilsCrossed, X } from 'lucide-react'
import { useAuth } from '../auth/useAuth.js'
import { api } from '../api/client.js'
import { CART_UPDATED_EVENT } from '../features/customer/cartEvents.js'
import useScrollEffects from '../hooks/useScrollEffects.js'

const promoMessages = [
  'Freshly made. Always best.',
  'Big flavor, prepared fresh for you.',
  'Craving shawarma? We have you covered.',
]

export default function CustomerLayout({
  activePage,
  children,
  getPath,
  navigation,
  onNavigate,
}) {
  const { user, logout, error: authError } = useAuth()
  const [logoutError, setLogoutError] = useState('')
  const [navigationOpen, setNavigationOpen] = useState(false)
  const [cartCount, setCartCount] = useState(null)
  const [cartCountError, setCartCountError] = useState('')
  const [cartAnimationKey, setCartAnimationKey] = useState(0)
  const [cartToast, setCartToast] = useState('')
  const [promoIndex, setPromoIndex] = useState(0)
  const [promoVisible, setPromoVisible] = useState(true)
  const previousCartCount = useRef(null)
  const cartToastTimeout = useRef(null)
  const promoHideTimeout = useRef(null)
  const menuToggleRef = useRef(null)
  const menuCloseRef = useRef(null)
  const navigationPanelRef = useRef(null)
  const scrollRootRef = useRef(null)
  useScrollEffects(scrollRootRef)
  const hasCustomerProfile = Boolean(user?.customer_profile)
  const cartIdentity = user?.customer_profile?.id ?? user?.id ?? null

  useEffect(() => {
    const hidePromo = () => {
      if (promoHideTimeout.current !== null) window.clearTimeout(promoHideTimeout.current)
      promoHideTimeout.current = window.setTimeout(() => {
        setPromoVisible(false)
        promoHideTimeout.current = null
      }, 5000)
    }

    hidePromo()
    const rotationTimer = window.setInterval(() => {
      setPromoIndex((current) => (current + 1) % promoMessages.length)
      setPromoVisible(true)
      hidePromo()
    }, 120000)

    return () => {
      window.clearInterval(rotationTimer)
      if (promoHideTimeout.current !== null) window.clearTimeout(promoHideTimeout.current)
    }
  }, [])

  const closeNavigation = useCallback(() => {
    setNavigationOpen(false)
    menuToggleRef.current?.focus()
  }, [])

  const signOut = async () => {
    setLogoutError('')
    try {
      await logout()
    } catch {
      setLogoutError('Sign out could not be completed. Please retry.')
    }
  }

  useEffect(() => {
    let active = true

    const updateCartCount = (count) => {
      if (!Number.isSafeInteger(count) || count < 0) {
        setCartCount(null)
        setCartCountError('Your cart quantity could not be refreshed.')
        return
      }

      if (previousCartCount.current !== null && previousCartCount.current !== count) {
        setCartAnimationKey((current) => current + 1)
      }
      previousCartCount.current = count
      setCartCount(count)
      setCartCountError('')
    }

    const refreshCartCount = async () => {
      try {
        const { data } = await api.get('/cart')
        if (active) updateCartCount(data.summary?.item_count)
      } catch (requestError) {
        if (active) {
          setCartCount(null)
          setCartCountError(requestError.response?.data?.message ?? 'Your cart quantity could not be refreshed.')
        }
      }
    }

    const onCartUpdated = (event) => {
      const { itemCount, productName } = event.detail ?? {}
      if (Number.isSafeInteger(itemCount) && itemCount >= 0) {
        updateCartCount(itemCount)
      } else if (hasCustomerProfile) {
        void refreshCartCount()
      }

      if (productName) {
        setCartToast(`${productName} added to your cart.`)
        if (cartToastTimeout.current !== null) clearTimeout(cartToastTimeout.current)
        cartToastTimeout.current = window.setTimeout(() => {
          setCartToast('')
          cartToastTimeout.current = null
        }, 2400)
      }
    }

    window.addEventListener(CART_UPDATED_EVENT, onCartUpdated)
    if (!hasCustomerProfile) {
      previousCartCount.current = null
    } else if (activePage !== 'cart' && activePage !== 'checkout') {
      void refreshCartCount()
    }

    return () => {
      active = false
      window.removeEventListener(CART_UPDATED_EVENT, onCartUpdated)
    }
  }, [activePage, cartIdentity, hasCustomerProfile])

  useEffect(() => () => {
    if (cartToastTimeout.current !== null) clearTimeout(cartToastTimeout.current)
  }, [])

  useEffect(() => {
    if (!navigationOpen) return

    menuCloseRef.current?.focus()

    const handleNavigationKeyDown = (event) => {
      if (event.key === 'Escape') {
        closeNavigation()
        return
      }

      if (event.key !== 'Tab') return
      const focusableElements = navigationPanelRef.current?.querySelectorAll('button:not(:disabled), a[href]')
      if (!focusableElements?.length) return

      const firstElement = focusableElements[0]
      const lastElement = focusableElements[focusableElements.length - 1]
      if (event.shiftKey && document.activeElement === firstElement) {
        event.preventDefault()
        lastElement.focus()
      } else if (!event.shiftKey && document.activeElement === lastElement) {
        event.preventDefault()
        firstElement.focus()
      }
    }

    window.addEventListener('keydown', handleNavigationKeyDown)
    return () => window.removeEventListener('keydown', handleNavigationKeyDown)
  }, [closeNavigation, navigationOpen])

  const visibleCartCount = hasCustomerProfile ? cartCount : null
  const visibleCartCountError = hasCustomerProfile ? cartCountError : ''

  return (
    <div className="storefront-shell" ref={scrollRootRef}>
      <header className="topbar">
        <button
          ref={menuToggleRef}
          aria-controls="storefront-navigation"
          aria-expanded={navigationOpen}
          aria-label={navigationOpen ? 'Close navigation menu' : 'Open navigation menu'}
          title={navigationOpen ? 'Close navigation menu' : 'Open navigation menu'}
          className={`menu-toggle${navigationOpen ? ' is-open' : ''}`}
          onClick={() => setNavigationOpen((isOpen) => !isOpen)}
          type="button"
        >
          {navigationOpen
            ? <X aria-hidden="true" size={21} strokeWidth={1.9} />
            : <Menu aria-hidden="true" size={21} strokeWidth={1.9} />}
        </button>
        <Link className="brand" to={getPath('home')}>
          <img className="brand-mark" src="/images/mj-logo.png" alt="MJ's Shawarma" />
          <span>
            <span className="brand-name">MJ's Shawarma</span>
            <span className="brand-tag">ALWAYS BEST. FRESHLY MADE.</span>
          </span>
        </Link>
        <div className="customer-actions">
          {user
            ? <button className="text-button" type="button" onClick={signOut}>Sign out</button>
            : <Link className="text-button" to={getPath('login')}>Sign in</Link>}
          <button
            aria-label={visibleCartCount === null ? 'Open cart' : `Open cart, ${visibleCartCount} ${visibleCartCount === 1 ? 'item' : 'items'}`}
            className="button cart-top"
            type="button"
            onClick={() => onNavigate('cart')}
          >
            <span className={`cart-top-icon${cartAnimationKey ? ' is-bouncing' : ''}`} key={cartAnimationKey} aria-hidden="true">
              <ShoppingBag size={19} strokeWidth={1.9} />
            </span>
            <span>Cart</span>
            {visibleCartCount > 0 && (
              <span className="cart-count" key={`${cartAnimationKey}-${visibleCartCount}`} aria-hidden="true">
                {visibleCartCount > 99 ? '99+' : visibleCartCount}
              </span>
            )}
          </button>
        </div>
      </header>
      <div className={`storefront-drawer${navigationOpen ? ' is-open' : ''}`} aria-hidden={!navigationOpen}>
        <button
          aria-label="Close navigation menu"
          className="storefront-drawer-backdrop"
          onClick={closeNavigation}
          tabIndex={navigationOpen ? 0 : -1}
          type="button"
        />
        <aside
          ref={navigationPanelRef}
          aria-label="Customer navigation"
          aria-modal="true"
          className="storefront-sidebar"
          inert={!navigationOpen}
          id="storefront-navigation"
          role="dialog"
        >
          <div className="storefront-sidebar-heading">
            <span>Explore MJ's</span>
            <button
              ref={menuCloseRef}
              aria-label="Close navigation menu"
              className="storefront-sidebar-close"
              title="Close navigation menu"
              onClick={closeNavigation}
              type="button"
            >
              <X aria-hidden="true" size={20} strokeWidth={1.9} />
            </button>
          </div>
          <nav className="storefront-sidebar-links" aria-label="Customer navigation links">
            {navigation.map(({ id, label }) => {
              const Icon = id === 'home' ? House : id === 'menu' ? UtensilsCrossed : id === 'account' ? UserRound : ClipboardList
              return (
                <Link
                  key={id}
                  to={getPath(id)}
                  aria-current={activePage === id ? 'page' : undefined}
                  className={`storefront-sidebar-link${activePage === id ? ' active' : ''}`}
                  onClick={closeNavigation}
                >
                  <span className="storefront-sidebar-main">
                    <Icon aria-hidden="true" size={20} strokeWidth={1.9} />
                    <span>{id === 'account' ? 'My Account' : label}</span>
                  </span>
                  <ChevronRight className="storefront-sidebar-arrow" aria-hidden="true" size={18} strokeWidth={1.9} />
                </Link>
              )
            })}
          </nav>
          <div className="storefront-sidebar-auth">
            {user
              ? <button className="storefront-sidebar-auth-link" onClick={() => { closeNavigation(); void signOut() }} type="button">Sign out</button>
              : <Link className="storefront-sidebar-auth-link" onClick={closeNavigation} to={getPath('login')}>Sign in</Link>}
          </div>
          <div className="storefront-sidebar-note">Freshly made. Always best.</div>
        </aside>
      </div>
      {promoVisible && <div className="promo-strip" role="status" aria-live="polite">{promoMessages[promoIndex]}</div>}
      {authError && <p className="form-error customer-alert" role="alert">{authError}</p>}
      {logoutError && <p className="form-error customer-alert" role="alert">{logoutError}</p>}
      {visibleCartCountError && <p className="form-error customer-alert" role="alert">{visibleCartCountError}</p>}
      {children}
      {cartToast && <div className="cart-toast" role="status" aria-live="polite"><CircleCheck aria-hidden="true" size={18} strokeWidth={1.9} />{cartToast}</div>}
      <footer className="store-footer">
        <div>
          <strong>MJ's Shawarma</strong>
          <div className="muted">Big flavor. Made fresh. Always best.</div>
        </div>
        <div>Customer ordering preview</div>
      </footer>
    </div>
  )
}
