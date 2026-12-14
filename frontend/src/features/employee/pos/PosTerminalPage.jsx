import { useEffect, useMemo, useState } from 'react'
import { Minus, Plus } from 'lucide-react'
import { useNavigate } from 'react-router-dom'
import { api } from '../../../api/client.js'
import { productImageUrl } from '../../customer/productImageUrl.js'
import useDebouncedValue from '../../../hooks/useDebouncedValue.js'
import { apiErrorMessage, peso } from './posHelpers.js'

export default function PosTerminalPage() {
  const navigate = useNavigate()
  const [products, setProducts] = useState([])
  const [productPage, setProductPage] = useState(1)
  const [productPagination, setProductPagination] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [productLoading, setProductLoading] = useState(true)
  const [productError, setProductError] = useState('')
  const [locations, setLocations] = useState([])
  const [inventoryAccountId, setInventoryAccountId] = useState('')
  const [cart, setCart] = useState({})
  const [search, setSearch] = useState('')
  const searchTerm = search.trim()
  const debouncedSearch = useDebouncedValue(searchTerm)
  const [paymentMethod, setPaymentMethod] = useState('cash')
  const [gcashDraft, setGcashDraft] = useState({ reference: '', evidence: null })
  const [pendingGcashOrder, setPendingGcashOrder] = useState(null)
  const [confirmationOpen, setConfirmationOpen] = useState(false)
  const [cashReceived, setCashReceived] = useState('')
  const [notice, setNotice] = useState('')
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    let active = true
    api.get('/pos/locations')
      .then(({ data }) => {
        if (!active) return
        const availableLocations = data.locations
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

  useEffect(() => {
    if (searchTerm !== debouncedSearch) return undefined

    const controller = new AbortController()
    api.get('/products', {
      params: {
        per_page: 48,
        page: productPage,
        ...(debouncedSearch ? { search: debouncedSearch } : {}),
      },
      signal: controller.signal,
    })
      .then(({ data }) => {
        if (controller.signal.aborted) return
        setProducts(data.products.data)
        setProductPagination({
          current_page: data.products.current_page,
          last_page: data.products.last_page,
          total: data.products.total,
        })
      })
      .catch((requestError) => {
        if (!controller.signal.aborted) setProductError(apiErrorMessage(requestError, 'POS products could not be loaded.'))
      })
      .finally(() => {
        if (!controller.signal.aborted) setProductLoading(false)
      })
    return () => controller.abort()
  }, [productPage, searchTerm, debouncedSearch])

  const cartItems = useMemo(
    () => Object.values(cart).filter((line) => line.quantity > 0),
    [cart],
  )
  const estimatedTotal = cartItems.reduce(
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

  const createOrder = async () => {
    setBusy(true)
    setError('')
    setNotice('')
    try {
      const { data } = await api.post('/pos/orders', {
        inventory_account_id: Number(inventoryAccountId),
        payment_method: paymentMethod,
        cash_received: paymentMethod === 'cash' ? cashReceived : null,
        items: cartItems.map(({ product, quantity }) => ({
          product_id: Number(product.id),
          quantity,
        })),
      })
      setCart({})
      if (data.order.payment_method === 'gcash') {
        setPendingGcashOrder(data.order)
        setNotice(`Order ${data.order.order_number} is awaiting GCash verification. Submit the cashier-recorded reference and evidence below.`)
      } else {
        setPendingGcashOrder(null)
        setNotice(`Cash payment recorded. Order ${data.order.order_number} is confirmed.`)
      }
      return data.order
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The POS order could not be created.'))
      return false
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
              onChange={(event) => {
                const nextSearch = event.target.value
                if (nextSearch.trim() !== searchTerm) {
                  setProductError('')
                  setProductLoading(true)
                  setProductPage(1)
                }
                setSearch(nextSearch)
              }}
              placeholder="Search products"
              type="search"
              value={search}
            />
          </label>
        </div>
        {error && <p className="form-error" role="alert">{error}</p>}
        {productError && <p className="form-error" role="alert">{productError}</p>}
        {!locations.length
          ? <p className="form-error" role="alert">No active POS location is assigned or available.</p>
          : (
            <div className="pos-products">
              {productLoading && <p className="muted" role="status">Loading products…</p>}
              {!productLoading && !productError && products.map((product) => (
                <article className="pos-product-card" key={product.id}>
                  {product.image_path
                    ? <img className="pos-product-image" src={productImageUrl(product.image_path)} alt={product.name} loading="lazy" decoding="async" />
                    : <div className="pos-product-symbol" aria-hidden="true">MJ</div>}
                  <strong>{product.name}</strong>
                  {product.description && <p className="small-text muted">{product.description}</p>}
                  <div className="row">
                    <span className="price">{peso.format(Number(product.base_price))}</span>
                    <button
                      aria-label={`Add ${product.name}`}
                      title={`Add ${product.name}`}
                      className="add-button"
                      onClick={() => changeQuantity(product, 1)}
                      type="button"
                    ><Plus aria-hidden="true" size={18} strokeWidth={1.9} /></button>
                  </div>
                </article>
              ))}
            {!productLoading && !products.length && !productError && <p className="muted">No matching products are available.</p>}
            </div>
          )}
        {productPagination.last_page > 1 && (
          <div className="row" aria-label="POS product pages">
            <span className="small-text muted">Page {productPagination.current_page} of {productPagination.last_page} · {productPagination.total} products</span>
            <button className="button ghost small" disabled={productLoading || productPage <= 1} onClick={() => { setProductError(''); setProductLoading(true); setProductPage((current) => current - 1) }} type="button">Previous</button>
            <button className="button ghost small" disabled={productLoading || productPage >= productPagination.last_page} onClick={() => { setProductError(''); setProductLoading(true); setProductPage((current) => current + 1) }} type="button">Next</button>
          </div>
        )}
      </section>

      <aside className="panel panel-pad pos-current-order">
        <h2>Current order</h2>
        {locations.length > 0 && (
          <p className="small-text muted">Stock location: {locations.find((location) => String(location.inventory_account_id) === inventoryAccountId)?.label ?? locations[0].label}</p>
        )}
        <div className="pos-cart-lines">
          {!cartItems.length && <p className="muted">Add products to start an order.</p>}
          {cartItems.map(({ product, quantity }) => (
            <div className="pos-order-line" key={product.id}>
              {product.image_path
                ? <img className="pos-product-mini pos-product-mini-image" src={productImageUrl(product.image_path)} alt="" />
                : <div className="pos-product-mini" aria-hidden="true">MJ</div>}
              <div>
                <strong>{product.name}</strong>
                <small className="muted">{peso.format(Number(product.base_price))} each</small>
              </div>
              <div className="quantity">
                <button aria-label={`Remove one ${product.name}`} title={`Remove one ${product.name}`} onClick={() => changeQuantity(product, -1)} type="button"><Minus aria-hidden="true" size={15} strokeWidth={2} /></button>
                <strong>{quantity}</strong>
                <button aria-label={`Add one ${product.name}`} title={`Add one ${product.name}`} onClick={() => changeQuantity(product, 1)} type="button"><Plus aria-hidden="true" size={15} strokeWidth={2} /></button>
              </div>
            </div>
          ))}
        </div>

        <div className="pos-payment-choice">
          <span className="small-text muted">Payment method</span>
          <div className="segmented">
            <button className={paymentMethod === 'cash' ? 'active' : ''} onClick={() => setPaymentMethod('cash')} type="button">Cash</button>
            <button
              aria-disabled="true"
              className="disabled"
              disabled
              title="E-Payment is not available yet"
              type="button"
            >
              E-Payment
            </button>
          </div>
        </div>
        <div className="summary-row"><strong>Estimated total</strong><strong className="summary-total">{peso.format(estimatedTotal)}</strong></div>
        <p className="small-text muted">The server validates prices and records the authoritative total when you submit.</p>
        <button
          className="button block"
          disabled={!cartItems.length || !inventoryAccountId || busy || Boolean(pendingGcashOrder)}
          onClick={() => {
            setCashReceived(paymentMethod === 'cash' ? '' : '')
            setConfirmationOpen(true)
          }}
          type="button"
        >
          Create POS order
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
      {confirmationOpen && (
        <PosOrderConfirmationModal
          busy={busy}
          cashReceived={cashReceived}
          cartItems={cartItems}
          onChangeQuantity={changeQuantity}
          onCashReceivedChange={setCashReceived}
          onClose={() => { if (!busy) setConfirmationOpen(false) }}
          onConfirm={async () => {
            const createdOrder = await createOrder()
            if (createdOrder) {
              setConfirmationOpen(false)
              if (createdOrder.payment_method !== 'gcash') {
                navigate('/cashier/orders', { state: { focusOrderId: createdOrder.id } })
              }
            }
          }}
          paymentMethod={paymentMethod}
          total={estimatedTotal}
        />
      )}
    </div>
  )
}

function PosOrderConfirmationModal({ busy, cashReceived, cartItems, onChangeQuantity, onCashReceivedChange, onClose, onConfirm, paymentMethod, total }) {
  const received = Number(cashReceived)
  const change = Math.max(0, received - total)
  const cashValid = paymentMethod !== 'cash' || (Number.isFinite(received) && received >= total)

  return (
    <div className="pos-confirmation-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget && !busy) onClose() }}>
      <section aria-labelledby="pos-confirmation-title" aria-modal="true" className="pos-confirmation-modal" role="dialog">
        <div className="pos-confirmation-header">
          <div><p className="eyebrow">POS CHECKOUT</p><h2 id="pos-confirmation-title">Order Confirmation</h2></div>
          <button aria-label="Close order confirmation" className="icon-button" disabled={busy} onClick={onClose} type="button">×</button>
        </div>
        <div className="pos-confirmation-items">
          <div className="pos-confirmation-items-heading">
            <strong>Items in this order</strong>
            <span className="small-text muted">{cartItems.length} {cartItems.length === 1 ? 'product' : 'products'}</span>
          </div>
          {!cartItems.length && <p className="small-text muted">No products selected. Close this window and add a product first.</p>}
          {cartItems.map(({ product, quantity }) => (
            <div className="pos-confirmation-item" key={product.id}>
              {product.image_path
                ? <img className="pos-confirmation-item-image" src={productImageUrl(product.image_path)} alt="" />
                : <div className="pos-confirmation-item-image pos-product-mini" aria-hidden="true">MJ</div>}
              <div className="pos-confirmation-item-copy">
                <strong>{product.name}</strong>
                <span className="small-text muted">{peso.format(Number(product.base_price))} each</span>
              </div>
              <div className="pos-confirmation-item-controls">
                <button aria-label={`Remove one ${product.name}`} className="quantity-button" disabled={busy} onClick={() => onChangeQuantity(product, -1)} title={`Remove one ${product.name}`} type="button"><Minus aria-hidden="true" size={15} strokeWidth={2} /></button>
                <strong aria-label={`${quantity} ${product.name}`}>{quantity}</strong>
                <button aria-label={`Add one ${product.name}`} className="quantity-button" disabled={busy} onClick={() => onChangeQuantity(product, 1)} title={`Add one ${product.name}`} type="button"><Plus aria-hidden="true" size={15} strokeWidth={2} /></button>
              </div>
              <strong className="pos-confirmation-item-total">{peso.format(Number(product.base_price) * quantity)}</strong>
              <button aria-label={`Remove ${product.name} from order`} className="text-button pos-confirmation-remove" disabled={busy} onClick={() => onChangeQuantity(product, -quantity)} type="button">Remove</button>
            </div>
          ))}
        </div>
        <div className="pos-confirmation-summary"><span>Total amount</span><strong>{peso.format(total)}</strong></div>
        {paymentMethod === 'cash' ? (
          <>
            <label className="small-text" htmlFor="pos-cash-received">Cash received</label>
            <input
              autoFocus
              className="input pos-cash-input"
              id="pos-cash-received"
              min={total}
              onChange={(event) => onCashReceivedChange(event.target.value)}
              placeholder="Enter customer payment"
              step="0.01"
              type="number"
              value={cashReceived}
            />
            <div className="pos-change-row"><span>Change</span><strong className={cashValid ? '' : 'is-invalid'}>{cashValid ? peso.format(change) : 'Insufficient cash'}</strong></div>
          </>
        ) : (
          <p className="small-text muted">Manual GCash payment will be submitted for verification after the order is created.</p>
        )}
        <div className="pos-confirmation-actions"><button className="button ghost" disabled={busy} onClick={onClose} type="button">Cancel</button><button className="button" disabled={busy || !cartItems.length || !cashValid} onClick={onConfirm} type="button">{busy ? 'Creating…' : 'Confirm order'}</button></div>
      </section>
    </div>
  )
}
