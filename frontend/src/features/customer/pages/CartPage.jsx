import { useCallback, useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { Minus, Plus } from 'lucide-react'
import { api } from '../../../api/client.js'
import { useAuth } from '../../../auth/useAuth.js'
import { announceCartUpdated } from '../cartEvents.js'
import { productImageUrl } from '../productImageUrl.js'

const peso = new Intl.NumberFormat('en-PH', {
  style: 'currency',
  currency: 'PHP',
})

export default function CartPage({ onNavigate }) {
  const { user, loading } = useAuth()
  const userId = user?.id ?? null
  const hasCustomerProfile = Boolean(user?.customer_profile)
  const [cart, setCart] = useState(null)
  const [summary, setSummary] = useState(null)
  const [error, setError] = useState('')
  const [cartLoading, setCartLoading] = useState(true)
  const [cartUserId, setCartUserId] = useState(null)
  const [updating, setUpdating] = useState(false)
  const [removingItemId, setRemovingItemId] = useState(null)
  const updateInFlight = useRef(false)
  const isCartLoading = cartLoading || cartUserId !== userId

  const loadCart = useCallback(async () => {
    const { data } = await api.get('/cart')
    setCart(data.cart)
    setSummary(data.summary)
    setError('')
    announceCartUpdated({ itemCount: data.summary?.item_count })
  }, [])

  const retryCart = async () => {
    if (updateInFlight.current) return
    updateInFlight.current = true
    setCartLoading(true)
    setError('')
    try {
      await loadCart()
    } catch (requestError) {
      setError(requestError.response?.data?.message ?? 'Your cart could not be loaded.')
    } finally {
      updateInFlight.current = false
      setCartLoading(false)
    }
  }

  useEffect(() => {
    if (!hasCustomerProfile) return
    let active = true
    api.get('/cart')
      .then(({ data }) => {
        if (active) {
          setCart(data.cart)
          setSummary(data.summary)
          setError('')
          announceCartUpdated({ itemCount: data.summary?.item_count })
        }
      })
      .catch((requestError) => {
        if (active) setError(requestError.response?.data?.message ?? 'Your cart could not be loaded.')
      })
      .finally(() => {
        if (active) {
          setCartUserId(userId)
          setCartLoading(false)
        }
      })
    return () => { active = false }
  }, [hasCustomerProfile, user?.customer_profile?.id, userId])

  const changeQuantity = async (item, quantity) => {
    if (updateInFlight.current) return
    updateInFlight.current = true
    setUpdating(true)
    setError('')
    if (quantity < 1) setRemovingItemId(item.id)
    try {
      if (quantity < 1) {
        await api.delete(`/cart/items/${item.id}`)
        if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
          await new Promise((resolve) => window.setTimeout(resolve, 180))
        }
      } else {
        await api.patch(`/cart/items/${item.id}`, { quantity })
      }
      await loadCart()
    } catch (requestError) {
      setError(requestError.response?.data?.message ?? 'Your cart could not be updated.')
    } finally {
      updateInFlight.current = false
      setUpdating(false)
      setRemovingItemId(null)
    }
  }

  if (loading) return <main className="page"><p role="status">Checking your account…</p></main>
  if (!user?.customer_profile) {
    return (
      <main className="page cart-page">
        <section className="panel panel-pad">
          <h1>Your saved cart</h1>
          <p className="subtitle">Sign in to view and manage your persistent cart.</p>
          <Link className="button" to="/login?returnTo=%2Fcart">Sign in</Link>
        </section>
      </main>
    )
  }
  if (isCartLoading) {
    return (
      <main className="page cart-page">
        <div className="page-heading"><div><h1>Your cart</h1><p className="subtitle">Loading your saved items…</p></div></div>
        <section className="cart-loading" aria-label="Loading cart" aria-busy="true">
          <span className="sr-only" role="status">Loading your cart…</span>
          <span className="loading-skeleton cart-loading-line" />
          <span className="loading-skeleton cart-loading-line" />
          <span className="loading-skeleton cart-loading-summary" />
        </section>
      </main>
    )
  }

  return (
    <main className="page cart-page">
      <div className="page-heading cart-heading">
        <div>
          <span className="eyebrow">Ready when you are</span>
          <h1>Your cart</h1>
          <p className="subtitle">Items are priced using the current menu price.</p>
        </div>
      </div>
      {error && (
        <div className="storefront-error cart-error" role="alert">
          <p>{error}</p>
          {!cart && <button className="text-button" disabled={cartLoading} onClick={retryCart} type="button">Try again</button>}
        </div>
      )}
      {!cart?.items?.length && !error
        ? (
          <section className="panel panel-pad empty-state cart-empty-state">
            <div className="cart-empty-visual" aria-hidden="true">
              <svg viewBox="0 0 96 76" fill="none">
                <path d="M17 25h62l-6 39H24l-7-39Z" />
                <path d="m31 25 8-15m26 15-8-15M14 25h68" />
                <path d="M36 40v12m12-12v12m12-12v12" />
              </svg>
              <span />
            </div>
            <h2>Your cart is empty</h2>
            <p className="muted">Choose an item from the menu to get started.</p>
            <button className="button" onClick={() => onNavigate('menu')} type="button">Browse the menu</button>
          </section>
        )
        : cart?.items?.length > 0
          ? (
          <div className="cart-layout">
            <section className="panel panel-pad cart-items" aria-label="Cart items" aria-busy={updating}>
              {cart.items.map((item) => (
                <article className={`cart-line${removingItemId === item.id ? ' cart-line-removing' : ''}`} key={item.id}>
                  {item.product.image_path
                    ? <img className="cart-product-photo" src={productImageUrl(item.product.image_path)} alt={item.product.name} />
                    : <div className="product-photo product-photo-placeholder cart-product-photo" role="img" aria-label={item.product.name}><span>MJ</span></div>}
                  <div className="cart-item-info">
                    <strong className="cart-product-name">{item.product.name}</strong>
                    <p className="small-text muted">{peso.format(Number(item.product.base_price))} each</p>
                  </div>
                  <div className="quantity" role="group" aria-label={`Quantity ${item.quantity}`}>
                    <button aria-label={`Decrease ${item.product.name} quantity`} title={`Decrease ${item.product.name} quantity`} disabled={updating} onClick={() => changeQuantity(item, item.quantity - 1)} type="button"><Minus aria-hidden="true" size={15} strokeWidth={2} /></button>
                    <strong key={item.quantity} aria-live="polite">{item.quantity}</strong>
                    <button aria-label={`Increase ${item.product.name} quantity`} title={`Increase ${item.product.name} quantity`} disabled={updating} onClick={() => changeQuantity(item, item.quantity + 1)} type="button"><Plus aria-hidden="true" size={15} strokeWidth={2} /></button>
                  </div>
                  <button className="remove-link" aria-label={`Remove ${item.product.name} from cart`} disabled={updating} onClick={() => changeQuantity(item, 0)} type="button">
                    {removingItemId === item.id ? 'Removing…' : 'Remove'}
                  </button>
                </article>
              ))}
            </section>
            <aside className="panel panel-pad">
              <h2>Order summary</h2>
              <div className="summary-row"><span>Items</span><strong key={summary?.item_count}>{summary?.item_count ?? 0}</strong></div>
              <div className="summary-row"><span>Food subtotal</span><strong key={summary?.food_subtotal}>{peso.format(Number(summary?.food_subtotal ?? 0))}</strong></div>
              <p className="small-text muted">Delivery fees are calculated at checkout.</p>
              <button className="button block" disabled={updating} onClick={() => onNavigate('checkout')} type="button">Continue to checkout</button>
            </aside>
          </div>
          )
          : null}
    </main>
  )
}
