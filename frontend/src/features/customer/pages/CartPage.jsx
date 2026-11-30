import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from '../../../api/client.js'
import { useAuth } from '../../../auth/useAuth.js'

const peso = new Intl.NumberFormat('en-PH', {
  style: 'currency',
  currency: 'PHP',
})

export default function CartPage({ onNavigate }) {
  const { user, loading } = useAuth()
  const [cart, setCart] = useState(null)
  const [summary, setSummary] = useState(null)
  const [error, setError] = useState('')

  const loadCart = useCallback(async () => {
    const { data } = await api.get('/cart')
    setCart(data.cart)
    setSummary(data.summary)
  }, [])

  useEffect(() => {
    if (!user?.customer_profile) return
    let active = true
    api.get('/cart')
      .then(({ data }) => {
        if (active) {
          setCart(data.cart)
          setSummary(data.summary)
        }
      })
      .catch((requestError) => {
        if (active) setError(requestError.response?.data?.message ?? 'Your cart could not be loaded.')
      })
    return () => { active = false }
  }, [user])

  const changeQuantity = async (item, quantity) => {
    setError('')
    try {
      if (quantity < 1) {
        await api.delete(`/cart/items/${item.id}`)
      } else {
        await api.patch(`/cart/items/${item.id}`, { quantity })
      }
      await loadCart()
    } catch (requestError) {
      setError(requestError.response?.data?.message ?? 'Your cart could not be updated.')
    }
  }

  if (loading) return <main className="page"><p role="status">Checking your account…</p></main>
  if (!user?.customer_profile) {
    return (
      <main className="page">
        <section className="panel panel-pad">
          <h1>Your saved cart</h1>
          <p className="subtitle">Sign in to view and manage your persistent cart.</p>
          <Link className="button" to="/login?returnTo=%2Fcart">Sign in</Link>
        </section>
      </main>
    )
  }

  return (
    <main className="page">
      <div className="page-heading">
        <div>
          <h1>Your cart</h1>
          <p className="subtitle">Items are priced using the current menu price.</p>
        </div>
      </div>
      {error && <p className="form-error" role="alert">{error}</p>}
      {!cart?.items?.length
        ? (
          <section className="panel panel-pad">
            <h2>Your cart is empty</h2>
            <p className="muted">Choose an item from the menu to get started.</p>
            <button className="button" onClick={() => onNavigate('menu')} type="button">Browse the menu</button>
          </section>
        )
        : (
          <div className="cart-layout">
            <section className="panel panel-pad" aria-label="Cart items">
              {cart.items.map((item) => (
                <article className="cart-line" key={item.id}>
                  <div className="product-photo product-photo-placeholder" role="img" aria-label={item.product.name}><span>MJ</span></div>
                  <div>
                    <strong>{item.product.name}</strong>
                    <p className="small-text muted">{peso.format(Number(item.product.base_price))} each</p>
                  </div>
                  <div className="quantity" aria-label={`Quantity ${item.quantity}`}>
                    <button aria-label={`Decrease ${item.product.name} quantity`} onClick={() => changeQuantity(item, item.quantity - 1)} type="button">−</button>
                    <strong>{item.quantity}</strong>
                    <button aria-label={`Increase ${item.product.name} quantity`} onClick={() => changeQuantity(item, item.quantity + 1)} type="button">+</button>
                  </div>
                  <strong className="price">{peso.format(Number(item.product.base_price) * item.quantity)}</strong>
                  <button className="remove-link" onClick={() => changeQuantity(item, 0)} type="button">Remove</button>
                </article>
              ))}
            </section>
            <aside className="panel panel-pad">
              <h2>Order summary</h2>
              <div className="summary-row"><span>Items</span><strong>{summary?.item_count ?? 0}</strong></div>
              <div className="summary-row"><span>Food subtotal</span><strong>{peso.format(Number(summary?.food_subtotal ?? 0))}</strong></div>
              <p className="small-text muted">Delivery fees and eligible promotions are calculated at checkout.</p>
              <button className="button block" onClick={() => onNavigate('checkout')} type="button">Continue to checkout</button>
            </aside>
          </div>
        )}
    </main>
  )
}
