import { useEffect, useMemo, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, peso } from './posHelpers.js'

export default function PosTerminalPage() {
  const [products, setProducts] = useState([])
  const [locations, setLocations] = useState([])
  const [inventoryAccountId, setInventoryAccountId] = useState('')
  const [cart, setCart] = useState({})
  const [search, setSearch] = useState('')
  const [paymentMethod, setPaymentMethod] = useState('cash')
  const [customerQuery, setCustomerQuery] = useState('')
  const [customers, setCustomers] = useState([])
  const [customer, setCustomer] = useState(null)
  const [gcashDraft, setGcashDraft] = useState({ reference: '', evidence: null })
  const [pendingGcashOrder, setPendingGcashOrder] = useState(null)
  const [notice, setNotice] = useState('')
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    let active = true
    Promise.all([
      api.get('/products', { params: { per_page: 48 } }),
      api.get('/pos/locations'),
    ])
      .then(([productResponse, locationResponse]) => {
        if (!active) return
        setProducts(productResponse.data.products.data)
        const availableLocations = locationResponse.data.locations
        setLocations(availableLocations)
        setInventoryAccountId(String(availableLocations[0]?.inventory_account_id ?? ''))
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'POS information could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => { active = false }
  }, [])

  const visibleProducts = useMemo(() => {
    const normalizedSearch = search.trim().toLocaleLowerCase()
    if (!normalizedSearch) return products
    return products.filter((product) =>
      `${product.name} ${product.description ?? ''}`.toLocaleLowerCase().includes(normalizedSearch),
    )
  }, [products, search])

  const cartItems = useMemo(
    () => Object.values(cart).filter((line) => line.quantity > 0),
    [cart],
  )
  const total = cartItems.reduce(
    (sum, line) => sum + Number(line.product.base_price) * line.quantity,
    0,
  )

  const changeQuantity = (product, delta) => {
    setCart((current) => {
      const quantity = Math.max(0, (current[product.id]?.quantity ?? 0) + delta)
      const next = { ...current }
      if (quantity === 0) delete next[product.id]
      else next[product.id] = { product, quantity }
      return next
    })
  }

  const searchCustomers = async (event) => {
    event.preventDefault()
    setError('')
    try {
      const { data } = await api.get('/pos/customers', {
        params: { query: customerQuery.trim() },
      })
      setCustomers(data.customers)
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'Customer search could not be completed.'))
    }
  }

  const createOrder = async () => {
    setBusy(true)
    setError('')
    setNotice('')
    try {
      const { data } = await api.post('/pos/orders', {
        inventory_account_id: Number(inventoryAccountId),
        ...(customer ? { customer_profile_id: customer.customer_profile_id } : {}),
        payment_method: paymentMethod,
        items: cartItems.map(({ product, quantity }) => ({
          product_id: Number(product.id),
          quantity,
        })),
      })
      setCart({})
      setCustomer(null)
      setCustomers([])
      setCustomerQuery('')
      if (data.order.payment_method === 'gcash') {
        setPendingGcashOrder(data.order)
        setNotice(`Order ${data.order.order_number} is awaiting GCash verification. Submit the cashier-recorded reference and evidence below.`)
      } else {
        setPendingGcashOrder(null)
        setNotice(`Cash payment recorded. Order ${data.order.order_number} is confirmed.`)
      }
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The POS order could not be created.'))
    } finally {
      setBusy(false)
    }
  }

  const submitGcashAttempt = async (event) => {
    event.preventDefault()
    if (!pendingGcashOrder || !gcashDraft.reference.trim() || !gcashDraft.evidence) {
      setError('Enter the GCash reference number and select payment evidence.')
      return
    }

    const formData = new FormData()
    formData.append('gcash_reference', gcashDraft.reference.trim())
    formData.append('evidence', gcashDraft.evidence)
    setBusy(true)
    setError('')
    try {
      await api.post(`/pos/orders/${pendingGcashOrder.id}/gcash-attempt`, formData)
      setNotice(`GCash evidence for ${pendingGcashOrder.order_number} was submitted for review.`)
      setPendingGcashOrder(null)
      setGcashDraft({ reference: '', evidence: null })
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'GCash evidence could not be submitted.'))
    } finally {
      setBusy(false)
    }
  }

  if (loading) {
    return <section className="panel panel-pad"><p role="status">Loading point of sale…</p></section>
  }

  return (
    <div className="pos-layout pos-terminal">
      <section className="panel panel-pad">
        <div className="row pos-panel-heading">
          <div>
            <h2>Products</h2>
            <p className="small-text muted">Prices are revalidated by the server when the order is submitted.</p>
          </div>
          <label className="pos-search">
            <span className="sr-only">Search products</span>
            <input
              className="input"
              onChange={(event) => setSearch(event.target.value)}
              placeholder="Search products"
              type="search"
              value={search}
            />
          </label>
        </div>
        {error && <p className="form-error" role="alert">{error}</p>}
        {!locations.length
          ? <p className="form-error" role="alert">No active POS location is assigned or available.</p>
          : (
            <div className="pos-products">
              {visibleProducts.map((product) => (
                <article className="pos-product-card" key={product.id}>
                  <div className="pos-product-symbol" aria-hidden="true">MJ</div>
                  <strong>{product.name}</strong>
                  {product.description && <p className="small-text muted">{product.description}</p>}
                  <div className="row">
                    <span className="price">{peso.format(Number(product.base_price))}</span>
                    <button
                      aria-label={`Add ${product.name}`}
                      className="add-button"
                      onClick={() => changeQuantity(product, 1)}
                      type="button"
                    >+</button>
                  </div>
                </article>
              ))}
              {!visibleProducts.length && <p className="muted">No matching products are available.</p>}
            </div>
          )}
      </section>

      <aside className="panel panel-pad pos-current-order">
        <h2>Current order</h2>
        <div className="form-field">
          <label htmlFor="pos-location">Preparing location</label>
          <select
            className="select"
            id="pos-location"
            onChange={(event) => setInventoryAccountId(event.target.value)}
            value={inventoryAccountId}
          >
            {locations.map((location) => (
              <option key={location.inventory_account_id} value={location.inventory_account_id}>
                {location.label}
              </option>
            ))}
          </select>
        </div>

        <section className="pos-customer-select">
          <div className="row">
            <strong>Customer</strong>
            {customer && <button className="text-button" onClick={() => setCustomer(null)} type="button">Clear</button>}
          </div>
          {customer
            ? <p className="small-text">{customer.full_name} · {customer.mobile_number || customer.email}</p>
            : (
              <>
                <form className="pos-customer-search" onSubmit={searchCustomers}>
                  <input
                    className="input"
                    minLength={3}
                    onChange={(event) => setCustomerQuery(event.target.value)}
                    placeholder="Optional: find a customer"
                    value={customerQuery}
                  />
                  <button className="button ghost small" disabled={customerQuery.trim().length < 3} type="submit">Find</button>
                </form>
                {customers.map((result) => (
                  <button
                    className="pos-customer-result"
                    key={result.customer_profile_id}
                    onClick={() => setCustomer(result)}
                    type="button"
                  >
                    {result.full_name}<small>{result.mobile_number || result.email}</small>
                  </button>
                ))}
              </>
            )}
        </section>

        <div className="pos-cart-lines">
          {!cartItems.length && <p className="muted">Add products to start an order.</p>}
          {cartItems.map(({ product, quantity }) => (
            <div className="pos-order-line" key={product.id}>
              <div className="pos-product-mini" aria-hidden="true">MJ</div>
              <div>
                <strong>{product.name}</strong>
                <small className="muted">{peso.format(Number(product.base_price))} each</small>
              </div>
              <div className="quantity">
                <button aria-label={`Remove one ${product.name}`} onClick={() => changeQuantity(product, -1)} type="button">−</button>
                <strong>{quantity}</strong>
                <button aria-label={`Add one ${product.name}`} onClick={() => changeQuantity(product, 1)} type="button">+</button>
              </div>
            </div>
          ))}
        </div>

        <div className="pos-payment-choice">
          <span className="small-text muted">Payment method</span>
          <div className="segmented">
            <button className={paymentMethod === 'cash' ? 'active' : ''} onClick={() => setPaymentMethod('cash')} type="button">Cash</button>
            <button className={paymentMethod === 'gcash' ? 'active' : ''} onClick={() => setPaymentMethod('gcash')} type="button">Manual GCash</button>
          </div>
        </div>
        <div className="summary-row"><strong>Total</strong><strong className="summary-total">{peso.format(total)}</strong></div>
        <button
          className="button block"
          disabled={!cartItems.length || !inventoryAccountId || busy || Boolean(pendingGcashOrder)}
          onClick={createOrder}
          type="button"
        >
          {busy ? 'Submitting…' : 'Create POS order'}
        </button>
        {pendingGcashOrder && (
          <form className="gcash-proof-form pos-gcash-form" onSubmit={submitGcashAttempt}>
            <strong>Manual GCash evidence</strong>
            <span className="small-text">Order {pendingGcashOrder.order_number}</span>
            <label className="small-text" htmlFor="pos-gcash-reference">Reference number</label>
            <input
              className="input"
              id="pos-gcash-reference"
              maxLength={128}
              onChange={(event) => setGcashDraft((draft) => ({ ...draft, reference: event.target.value }))}
              required
              value={gcashDraft.reference}
            />
            <label className="small-text" htmlFor="pos-gcash-evidence">Payment evidence (JPG, PNG, or WebP; up to 5 MB)</label>
            <input
              accept="image/jpeg,image/png,image/webp"
              id="pos-gcash-evidence"
              onChange={(event) => setGcashDraft((draft) => ({ ...draft, evidence: event.target.files?.[0] ?? null }))}
              required
              type="file"
            />
            <button className="button small" disabled={busy} type="submit">Submit for review</button>
          </form>
        )}
        {notice && <p className="form-success" role="status">{notice}</p>}
      </aside>
    </div>
  )
}
