import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from '../../../api/client.js'
import { useAuth } from '../../../auth/useAuth.js'

const peso = new Intl.NumberFormat('en-PH', {
  style: 'currency',
  currency: 'PHP',
})

export default function CheckoutPage({ onNavigate }) {
  const { user, loading } = useAuth()
  const [addresses, setAddresses] = useState([])
  const [cart, setCart] = useState(null)
  const [gcashInstructions, setGcashInstructions] = useState(null)
  const [selectedAddressId, setSelectedAddressId] = useState('')
  const [promotionText, setPromotionText] = useState('')
  const [promotionCodes, setPromotionCodes] = useState([])
  const [quoteResult, setQuoteResult] = useState(null)
  const quote = quoteResult?.addressId === selectedAddressId ? quoteResult.data : null
  const [paymentMethod, setPaymentMethod] = useState('cod')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    if (!user?.customer_profile) return
    let active = true
    Promise.all([
      api.get('/cart'),
      api.get('/addresses'),
      api.get('/payment-instructions/gcash'),
    ])
      .then(([cartResponse, addressResponse, gcashResponse]) => {
        if (!active) return
        setCart(cartResponse.data.cart)
        setGcashInstructions(gcashResponse.data)
        if (!gcashResponse.data.configured) setPaymentMethod('cod')
        const currentAddresses = addressResponse.data.addresses
        setAddresses(currentAddresses)
        const defaultAddress = currentAddresses.find((address) => address.is_default)
        setSelectedAddressId(String(defaultAddress?.id ?? currentAddresses[0]?.id ?? ''))
      })
      .catch((requestError) => {
        if (active) setError(requestError.response?.data?.message ?? 'Checkout information could not be loaded.')
      })
    return () => { active = false }
  }, [user])

  useEffect(() => {
    if (!selectedAddressId) {
      return
    }
    let active = true
    api.post('/checkout/quote', {
      address_id: Number(selectedAddressId),
      promotion_codes: promotionCodes,
    })
      .then(({ data }) => {
        if (active) {
          setQuoteResult({ addressId: selectedAddressId, data: data.quote })
          setError('')
        }
      })
      .catch((requestError) => {
        if (active) {
          setQuoteResult({ addressId: selectedAddressId, data: null })
          setError(requestError.response?.data?.message ?? 'An order total could not be calculated.')
        }
      })
    return () => { active = false }
  }, [selectedAddressId, promotionCodes])

  const applyPromotions = () => {
    const codes = [...new Set(promotionText.split(',').map((code) => code.trim()).filter(Boolean))]
    if (codes.length > 2) {
      setError('At most one product promotion and one free-delivery promotion may be applied.')
      return
    }
    setError('')
    setPromotionCodes(codes)
  }

  const submitOrder = async () => {
    setBusy(true)
    setError('')
    try {
      await api.post('/checkout', {
        address_id: Number(selectedAddressId),
        payment_method: paymentMethod,
        promotion_codes: promotionCodes,
      })
      onNavigate('tracking')
    } catch (requestError) {
      setError(
        requestError.response?.data?.message
        ?? Object.values(requestError.response?.data?.errors ?? {})[0]?.[0]
        ?? 'Checkout could not be completed. Please review your cart and try again.',
      )
    } finally {
      setBusy(false)
    }
  }

  if (loading) return <main className="page"><p role="status">Checking your account…</p></main>
  if (!user?.customer_profile) {
    return <main className="page"><section className="panel panel-pad"><h1>Sign in to check out</h1><p className="subtitle">Your cart is connected to your customer account.</p><Link className="button" to="/login?returnTo=%2Fcheckout">Sign in</Link></section></main>
  }
  if (!cart?.items?.length && !error) {
    return <main className="page"><section className="panel panel-pad"><h1>Your cart is empty</h1><button className="button" onClick={() => onNavigate('menu')} type="button">Browse the menu</button></section></main>
  }

  return (
    <main className="page">
      <div className="page-heading">
        <div><h1>Checkout</h1><p className="subtitle">Your delivery address and total are verified by the server.</p></div>
      </div>
      {error && <p className="form-error" role="alert">{error}</p>}
      <div className="checkout-layout">
        <div className="grid">
          <section className="panel panel-pad">
            <div className="row"><h2>Delivery address</h2><Link className="text-button" to="/account">Manage addresses</Link></div>
            {!addresses.length
              ? <p className="muted">Add and confirm a covered delivery address before ordering.</p>
              : addresses.map((address) => (
                <label className={`address-choice ${String(address.id) === selectedAddressId ? 'selected' : ''}`} key={address.id}>
                  <input checked={String(address.id) === selectedAddressId} name="address" onChange={() => setSelectedAddressId(String(address.id))} type="radio" />
                  <span><strong>{address.label || address.recipient_full_name}</strong><br />{address.full_address}, {address.barangay?.name}</span>
                  {address.is_default && <small className="pill yellow">Default</small>}
                </label>
              ))}
          </section>
          <section className="panel panel-pad">
            <h2>Promotion codes</h2>
            <div className="promotion-entry">
              <input className="input" onChange={(event) => setPromotionText(event.target.value)} placeholder="Enter codes, separated by commas" value={promotionText} />
              <button className="button ghost" onClick={applyPromotions} type="button">Apply</button>
            </div>
            <p className="small-text muted">Promotions are checked for your account and current cart. Product and free-delivery promotions may combine.</p>
          </section>
          <section className="panel panel-pad">
            <h2>Payment method</h2>
            <label className={`payment-choice ${paymentMethod === 'cod' ? 'selected' : ''}`}>
              <input checked={paymentMethod === 'cod'} name="payment_method" onChange={() => setPaymentMethod('cod')} type="radio" value="cod" />
              <span><strong>Cash on delivery</strong><br /><small className="muted">Pay when your order arrives.</small></span>
            </label>
            <label className={`payment-choice ${paymentMethod === 'gcash' ? 'selected' : ''}`}>
              <input checked={paymentMethod === 'gcash'} disabled={!gcashInstructions?.configured} name="payment_method" onChange={() => setPaymentMethod('gcash')} type="radio" value="gcash" />
              <span>
                <strong>Manual GCash</strong><br />
                {gcashInstructions?.configured
                  ? <small className="muted">Send payment to {gcashInstructions.display_name}, {gcashInstructions.mobile_number}. Your order remains pending until payment is reviewed.</small>
                  : <small className="muted">Manual GCash is unavailable until payment instructions are configured.</small>}
              </span>
            </label>
          </section>
        </div>
        <aside className="panel panel-pad order-summary">
          <h2>Price breakdown</h2>
          <SummaryRow label="Food subtotal" value={quote?.food_subtotal} />
          <SummaryRow label="Product discount" value={quote?.product_discount} negative />
          <SummaryRow label="Delivery fee" value={quote?.delivery_fee} />
          <SummaryRow label="Free-delivery discount" value={quote?.free_delivery_discount} negative />
          <hr className="divider" />
          <div className="summary-row"><strong>Total</strong><strong className="summary-total">{peso.format(Number(quote?.final_total ?? 0))}</strong></div>
          {quote?.minimum_order_enabled && <p className="small-text muted">Minimum eligible food subtotal: {peso.format(Number(quote.minimum_order_amount))}</p>}
          {quote && !quote.minimum_order_met && <p className="form-error">The eligible food subtotal does not meet the minimum order amount.</p>}
          {quote && quote.eligible_location_count === 0 && <p className="form-error">No active location currently has enough ingredients for this order.</p>}
          {paymentMethod === 'gcash' && <p className="small-text muted">No payment is processed by this website. After checkout, submit your payment reference and proof from your order history.</p>}
          <button className="button block" disabled={!quote?.can_submit || !selectedAddressId || busy || (paymentMethod === 'gcash' && !gcashInstructions?.configured)} onClick={submitOrder} type="button">
            {busy ? 'Submitting…' : 'Place order'}
          </button>
        </aside>
      </div>
    </main>
  )
}

function SummaryRow({ label, value, negative = false }) {
  return (
    <div className="summary-row">
      <span>{label}</span>
      <strong>{negative ? '−' : ''}{peso.format(Number(value ?? 0))}</strong>
    </div>
  )
}
