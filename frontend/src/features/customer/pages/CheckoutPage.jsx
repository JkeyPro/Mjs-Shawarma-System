import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { MapPin, Wallet } from 'lucide-react'
import { api } from '../../../api/client.js'
import { useAuth } from '../../../auth/useAuth.js'
import { announceCartUpdated } from '../cartEvents.js'
import CheckoutAddressModal from '../components/CheckoutAddressModal.jsx'
import './CheckoutPage.css'

const peso = new Intl.NumberFormat('en-PH', {
  style: 'currency',
  currency: 'PHP',
})

export default function CheckoutPage({ onNavigate }) {
  const { user, loading } = useAuth()
  const [addresses, setAddresses] = useState([])
  const [barangays, setBarangays] = useState([])
  const [customerProfile, setCustomerProfile] = useState(null)
  const [addressModalOpen, setAddressModalOpen] = useState(false)
  const [cart, setCart] = useState(null)
  const [gcashInstructions, setGcashInstructions] = useState(null)
  const [selectedAddressId, setSelectedAddressId] = useState('')
  const [quoteResult, setQuoteResult] = useState(null)
  const [selectedInventoryAccountId, setSelectedInventoryAccountId] = useState('')
  const quote = quoteResult?.addressId === selectedAddressId ? quoteResult.data : null
  const [paymentMethod, setPaymentMethod] = useState('cod')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const submitInFlight = useRef(false)

  useEffect(() => {
    if (!user?.customer_profile) return
    let active = true
    Promise.all([
      api.get('/cart'),
      api.get('/addresses'),
      api.get('/payment-instructions/gcash'),
      api.get('/delivery/barangays'),
      api.get('/account/profile'),
    ])
      .then(([cartResponse, addressResponse, gcashResponse, barangayResponse, profileResponse]) => {
        if (!active) return
        setCart(cartResponse.data.cart)
        announceCartUpdated({ itemCount: cartResponse.data.summary?.item_count })
        setGcashInstructions(gcashResponse.data)
        if (!gcashResponse.data.configured) setPaymentMethod('cod')
        const currentAddresses = addressResponse.data.addresses
        setAddresses(currentAddresses)
        setBarangays(barangayResponse.data.barangays)
        setCustomerProfile(profileResponse.data.profile)
        let rememberedAddressId = ''
        try {
          rememberedAddressId = window.localStorage.getItem(`checkout-address-${user.customer_profile.id}`) ?? ''
        } catch {
          // Continue with the server's default address when browser storage is unavailable.
        }
        const defaultAddress = currentAddresses.find((address) => address.is_default)
        const rememberedAddress = currentAddresses.find((address) => String(address.id) === rememberedAddressId)
        setSelectedAddressId(String(rememberedAddress?.id ?? defaultAddress?.id ?? currentAddresses[0]?.id ?? ''))
        if (!currentAddresses.length) setAddressModalOpen(true)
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
    })
      .then(({ data }) => {
        if (active) {
          setQuoteResult({ addressId: selectedAddressId, data: data.quote })
          const options = data.quote.eligible_locations ?? []
          setSelectedInventoryAccountId((current) => options.some((option) => String(option.inventory_account_id) === current)
            ? current
            : String(options[0]?.inventory_account_id ?? ''))
          setError('')
        }
      })
      .catch((requestError) => {
        if (active) {
          setQuoteResult({ addressId: selectedAddressId, data: null })
          setSelectedInventoryAccountId('')
          setError(
            requestError.response?.data?.message
            ?? Object.values(requestError.response?.data?.errors ?? {})[0]?.[0]
            ?? 'An order total could not be calculated.',
          )
        }
      })
    return () => { active = false }
  }, [selectedAddressId])

  const submitOrder = async () => {
    if (submitInFlight.current) return
    if (!selectedAddressId) {
      setError('Choose or add a delivery address before placing your order.')
      setAddressModalOpen(true)
      return
    }
    if (!['cod', 'gcash'].includes(paymentMethod) || (paymentMethod === 'gcash' && !gcashInstructions?.configured)) {
      setError('Choose an available payment method before placing your order.')
      return
    }
    if (!selectedInventoryAccountId || !quote?.can_submit) {
      setError('Review your delivery option and order total before placing your order.')
      return
    }
    submitInFlight.current = true
    setBusy(true)
    setError('')
    try {
      await api.post('/checkout', {
        address_id: Number(selectedAddressId),
        payment_method: paymentMethod,
        selected_inventory_account_id: Number(selectedInventoryAccountId),
      })
      setCart((current) => current ? { ...current, items: [] } : current)
      announceCartUpdated({ itemCount: 0 })
      onNavigate('tracking')
    } catch (requestError) {
      setError(
        requestError.response?.data?.message
        ?? Object.values(requestError.response?.data?.errors ?? {})[0]?.[0]
        ?? 'Checkout could not be completed. Please review your cart and try again.',
      )
    } finally {
      submitInFlight.current = false
      setBusy(false)
    }
  }

  if (loading) return <main className="page checkout-page"><p role="status">Checking your account…</p></main>
  if (!user?.customer_profile) {
    return <main className="page checkout-page"><section className="panel panel-pad"><h1>Sign in to check out</h1><p className="subtitle">Your cart is connected to your customer account.</p><Link className="button" to="/login?returnTo=%2Fcheckout">Sign in</Link></section></main>
  }
  if (!cart?.items?.length && !error) {
    return <main className="page checkout-page"><section className="panel panel-pad"><h1>Your cart is empty</h1><button className="button" onClick={() => onNavigate('menu')} type="button">Browse the menu</button></section></main>
  }

  const selectedAddress = addresses.find((address) => String(address.id) === selectedAddressId)

  return (
    <main className="page checkout-page">
      <div className="page-heading">
        <div><h1>Checkout</h1><p className="subtitle">Your delivery address and total are verified by the server.</p></div>
      </div>
      {error && <p className="form-error" role="alert">{error}</p>}
      <div className="checkout-layout">
        <div className="grid">
          <section className="panel panel-pad">
            <div className="row"><h2>Delivery address</h2><button className="text-button" onClick={() => setAddressModalOpen(true)} type="button">{selectedAddress ? 'Change address' : 'Choose address'}</button></div>
            {selectedAddress ? (
              <div className="checkout-address-summary">
                <div className="checkout-address-summary-copy">
                  <strong><MapPin aria-hidden="true" size={16} /> {selectedAddress.label || selectedAddress.full_address}</strong>
                  <span>{selectedAddress.full_address}, {selectedAddress.barangay?.name}, Tagum City</span>
                  <span>{selectedAddress.recipient_mobile_number}</span>
                </div>
                <button className="button ghost small checkout-change-address" onClick={() => setAddressModalOpen(true)} type="button">Change</button>
              </div>
            ) : (
              <div className="checkout-select-address-prompt"><span>Add a Tagum City delivery address to see available options.</span><button className="button small" onClick={() => setAddressModalOpen(true)} type="button">Choose address</button></div>
            )}
            <div className="row">
              <span className="small-text muted">
                {quote?.distance_is_approximate
                  ? 'Recommended by approximate road distance from your barangay'
                  : 'Recommended by road distance'}
              </span>
            </div>
            {quote?.distance_is_approximate && <p className="small-text muted" role="status">Distances are approximate because this address has no exact map pin.</p>}
            {!quote?.eligible_locations?.length
              ? <p className="muted">Available options will appear after your address and cart are checked.</p>
              : <div className="fulfillment-options">
                {quote.eligible_locations.map((option, index) => (
                  <label className={`fulfillment-choice ${String(option.inventory_account_id) === selectedInventoryAccountId ? 'selected' : ''}`} key={option.inventory_account_id}>
                    <input checked={String(option.inventory_account_id) === selectedInventoryAccountId} name="fulfillment_location" onChange={() => setSelectedInventoryAccountId(String(option.inventory_account_id))} type="radio" />
                    <span>
                      <strong>{index === 0 ? 'Recommended · ' : ''}{option.mobile_cart_code || option.location_name}</strong><br />
                      <small className="muted">{option.mobile_cart_code ? `${option.location_name} · ` : ''}{option.distance_label}</small>
                    </span>
                  </label>
                ))}
              </div>}
            <p className="small-text muted">You can choose another available option. The server confirms its inventory and active deployment when you place the order.</p>
          </section>
          <section className="panel panel-pad">
            <h2><Wallet aria-hidden="true" size={19} /> Payment method</h2>
            <label className={`payment-choice ${paymentMethod === 'cod' ? 'selected' : ''}`}>
              <input checked={paymentMethod === 'cod'} name="payment_method" onChange={() => { setPaymentMethod('cod'); setError('') }} type="radio" value="cod" />
              <span><strong>Cash on delivery</strong><br /><small className="muted">Pay when your order arrives.</small></span>
            </label>
            <label className={`payment-choice ${paymentMethod === 'gcash' ? 'selected' : ''}`}>
              <input checked={paymentMethod === 'gcash'} disabled={!gcashInstructions?.configured} name="payment_method" onChange={() => { setPaymentMethod('gcash'); setError('') }} type="radio" value="gcash" />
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
          <h2>Total</h2>
          <SummaryRow label="Food subtotal" value={quote?.food_subtotal} />
          {selectedInventoryAccountId && quote?.eligible_locations?.some((option) => String(option.inventory_account_id) === selectedInventoryAccountId) && (
            <>
              <SummaryRow label="Delivery fee" value={quote?.delivery_fee} />
              <hr className="divider" />
              <div className="summary-row"><strong>Order total</strong><strong className="summary-total">{peso.format(Number(quote?.final_total ?? 0))}</strong></div>
            </>
          )}
          {quote?.minimum_order_enabled && <p className="small-text muted">Minimum eligible food subtotal: {peso.format(Number(quote.minimum_order_amount))}</p>}
          {quote && !quote.minimum_order_met && <p className="form-error">The eligible food subtotal does not meet the minimum order amount.</p>}
          {quote && quote.eligible_location_count === 0 && <p className="form-error">No active location currently has enough ingredients for this order.</p>}
          {paymentMethod === 'gcash' && <p className="small-text muted">No payment is processed by this website. After checkout, submit your payment reference and proof from your order history.</p>}
          <button aria-busy={busy} className="button block" disabled={!quote?.can_submit || !selectedInventoryAccountId || !selectedAddressId || busy || (paymentMethod === 'gcash' && !gcashInstructions?.configured)} onClick={submitOrder} type="button">
            {busy ? 'Submitting…' : 'Place order'}
          </button>
        </aside>
      </div>
      {addressModalOpen && (
        <CheckoutAddressModal
          addresses={addresses}
          barangays={barangays}
          mobileNumber={customerProfile?.mobile_number ?? ''}
          onAddressesChange={setAddresses}
          onClose={() => setAddressModalOpen(false)}
          onSelect={(addressId) => {
            setSelectedAddressId(addressId)
            try {
              window.localStorage.setItem(`checkout-address-${user.customer_profile.id}`, addressId)
            } catch {
              // Address selection still works for this checkout if storage is unavailable.
            }
            setAddressModalOpen(false)
            setError('')
          }}
          selectedAddressId={selectedAddressId}
        />
      )}
    </main>
  )
}

function SummaryRow({ label, value }) {
  return (
    <div className="summary-row">
      <span>{label}</span>
      <strong>{peso.format(Number(value ?? 0))}</strong>
    </div>
  )
}
