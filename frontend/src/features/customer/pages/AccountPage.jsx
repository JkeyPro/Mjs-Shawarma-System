import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { History, MapPin, Search, UserRound } from 'lucide-react'
import { api } from '../../../api/client.js'
import { useAuth } from '../../../auth/useAuth.js'

const emptyAddress = {
  label: '',
  recipient_full_name: '',
  recipient_mobile_number: '',
  full_address: '',
  barangay_id: '',
  landmark: '',
  delivery_instructions: '',
  latitude: '',
  longitude: '',
  is_default: false,
}

export default function AccountPage({ onNavigate }) {
  const { user, loading } = useAuth()
  const [tab, setTab] = useState('profile')
  const [profile, setProfile] = useState(null)
  const [addresses, setAddresses] = useState([])
  const [orders, setOrders] = useState([])
  const [orderPage, setOrderPage] = useState(1)
  const [orderPagination, setOrderPagination] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [barangays, setBarangays] = useState([])
  const [form, setForm] = useState(emptyAddress)
  const [editingAddressId, setEditingAddressId] = useState(null)
  const [geocodeText, setGeocodeText] = useState('')
  const [geocodeResults, setGeocodeResults] = useState([])
  const [selectedPin, setSelectedPin] = useState(null)
  const [pinConfirmed, setPinConfirmed] = useState(false)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)

  const loadAccount = useCallback(async () => {
    const [profileResponse, addressResponse, orderResponse] = await Promise.all([
      api.get('/account/profile'),
      api.get('/addresses'),
      api.get('/orders', { params: { page: orderPage } }),
    ])
    setProfile(profileResponse.data.profile)
    setAddresses(addressResponse.data.addresses)
    setOrders(orderResponse.data.orders.data)
    setOrderPagination({
      current_page: orderResponse.data.orders.current_page,
      last_page: orderResponse.data.orders.last_page,
      total: orderResponse.data.orders.total,
    })
  }, [orderPage])

  useEffect(() => {
    if (!user?.customer_profile) return
    let active = true
    Promise.all([
      api.get('/account/profile'),
      api.get('/addresses'),
      api.get('/orders', { params: { page: orderPage } }),
    ])
      .then(([profileResponse, addressResponse, orderResponse]) => {
        if (!active) return
        setProfile(profileResponse.data.profile)
        setAddresses(addressResponse.data.addresses)
        setOrders(orderResponse.data.orders.data)
        setOrderPagination({
          current_page: orderResponse.data.orders.current_page,
          last_page: orderResponse.data.orders.last_page,
          total: orderResponse.data.orders.total,
        })
      })
      .catch((requestError) => {
        if (active) setError(requestError.response?.data?.message ?? 'Your account information could not be loaded.')
      })
    api.get('/delivery/barangays')
      .then(({ data }) => { if (active) setBarangays(data.barangays) })
      .catch((requestError) => { if (active) setError(requestError.response?.data?.message ?? 'Delivery areas could not be loaded.') })
    return () => { active = false }
  }, [user, orderPage])

  const saveProfile = async (event) => {
    event.preventDefault()
    setBusy(true)
    setError('')
    setMessage('')
    try {
      const { data } = await api.put('/account/profile', {
        full_name: profile.full_name,
        mobile_number: profile.mobile_number,
      })
      setProfile(data.profile)
      setMessage('Your profile was updated.')
    } catch (requestError) {
      setError(requestError.response?.data?.message ?? 'Your profile could not be saved.')
    } finally {
      setBusy(false)
    }
  }

  const editAddress = (address) => {
    setEditingAddressId(address.id)
    setForm({
      label: address.label ?? '',
      recipient_full_name: address.recipient_full_name,
      recipient_mobile_number: address.recipient_mobile_number,
      full_address: address.full_address,
      barangay_id: String(address.barangay_id),
      landmark: address.landmark ?? '',
      delivery_instructions: address.delivery_instructions ?? '',
      latitude: address.latitude ?? '',
      longitude: address.longitude ?? '',
      is_default: address.is_default,
    })
    setGeocodeText('')
    setGeocodeResults([])
    setSelectedPin(address.latitude && address.longitude
      ? { lat: Number(address.latitude), lon: Number(address.longitude), formatted: 'Previously confirmed delivery pin' }
      : null)
    setPinConfirmed(Boolean(address.map_pin_confirmed_at))
  }

  const resetAddressForm = () => {
    setForm(emptyAddress)
    setEditingAddressId(null)
    setGeocodeText('')
    setGeocodeResults([])
    setSelectedPin(null)
    setPinConfirmed(false)
  }

  const updateAddressField = (event) => {
    const { name, value, type, checked } = event.target
    setForm((current) => ({ ...current, [name]: type === 'checkbox' ? checked : value }))
    if (name === 'full_address' || name === 'barangay_id') {
      setSelectedPin(null)
      setPinConfirmed(false)
    }
  }

  const searchAddress = async (event) => {
    event?.preventDefault()
    setError('')
    try {
      const { data } = await api.post('/addresses/geocode', { text: geocodeText || form.full_address })
      setGeocodeResults(data.results)
      if (!data.results.length) setError('No matching map locations were found. Try a more specific address.')
    } catch (requestError) {
      setError(requestError.response?.data?.message ?? 'The address could not be geocoded.')
    }
  }

  const saveAddress = async (event) => {
    event.preventDefault()
    if (!selectedPin || !pinConfirmed) {
      setError('Select and confirm the geocoded map pin before saving this address.')
      return
    }
    setBusy(true)
    setError('')
    setMessage('')
    try {
      const payload = {
        ...form,
        barangay_id: Number(form.barangay_id),
        latitude: selectedPin.lat,
        longitude: selectedPin.lon,
        map_pin_confirmed: true,
      }
      if (editingAddressId) {
        await api.put(`/addresses/${editingAddressId}`, payload)
      } else {
        await api.post('/addresses', payload)
      }
      await loadAccount()
      resetAddressForm()
      setMessage('Your delivery address was saved.')
    } catch (requestError) {
      setError(requestError.response?.data?.message ?? 'Your address could not be saved.')
    } finally {
      setBusy(false)
    }
  }

  const setDefault = async (addressId) => {
    setError('')
    try {
      await api.patch(`/addresses/${addressId}/default`)
      await loadAccount()
      setMessage('Your default address was updated.')
    } catch (requestError) {
      setError(requestError.response?.data?.message ?? 'The default address could not be updated.')
    }
  }

  if (loading) return <main className="page"><p role="status">Checking your account...</p></main>
  if (!user?.customer_profile) {
    return (
      <main className="page">
        <section className="panel panel-pad">
          <h1>My account</h1>
          <p className="subtitle">Sign in to manage your details, saved delivery addresses, and order history.</p>
          <Link className="button" to="/login?returnTo=%2Faccount">Sign in</Link>
        </section>
      </main>
    )
  }

  return (
    <main className="page">
      <div className="page-heading"><div><h1>My account</h1><p className="subtitle">Manage your profile, delivery addresses, and orders.</p></div></div>
      {error && <p className="form-error" role="alert">{error}</p>}
      {message && <p className="form-success" role="status">{message}</p>}
      <div className="account-layout">
        <nav className="account-menu panel panel-pad" aria-label="Account sections">
          {[
            ['profile', 'Profile', UserRound],
            ['addresses', 'Saved addresses', MapPin],
            ['orders', 'Order history', History],
          ].map(([key, label, Icon]) => (
            <button className={tab === key ? 'active' : ''} key={key} onClick={() => setTab(key)} type="button">
              <Icon aria-hidden="true" size={18} strokeWidth={1.9} />{label}
            </button>
          ))}
        </nav>

        {tab === 'profile' && profile && (
          <section className="panel panel-pad">
            <h2>Profile details</h2>
            <form onSubmit={saveProfile}>
              <div className="form-field"><label htmlFor="account-name">Full name</label><input className="input" id="account-name" onChange={(event) => setProfile({ ...profile, full_name: event.target.value })} required value={profile.full_name} /></div>
              <div className="form-field"><label htmlFor="account-mobile">Mobile number</label><input className="input" id="account-mobile" onChange={(event) => setProfile({ ...profile, mobile_number: event.target.value })} required value={profile.mobile_number ?? ''} /></div>
              <div className="form-field"><label htmlFor="account-email">Email</label><input className="input" id="account-email" readOnly value={profile.user?.email ?? ''} /></div>
              <button className="button" disabled={busy} type="submit">{busy ? 'Saving...' : 'Save profile'}</button>
            </form>
          </section>
        )}

        {tab === 'addresses' && (
          <section className="grid">
            <div className="panel panel-pad">
              <h2>{editingAddressId ? 'Edit delivery address' : 'Add a delivery address'}</h2>
              <form onSubmit={saveAddress}>
                <div className="form-field"><label htmlFor="address-label">Address label</label><input className="input" id="address-label" name="label" onChange={updateAddressField} placeholder="Home, work..." value={form.label} /></div>
                <div className="form-field"><label htmlFor="recipient-name">Recipient full name</label><input className="input" id="recipient-name" name="recipient_full_name" onChange={updateAddressField} required value={form.recipient_full_name} /></div>
                <div className="form-field"><label htmlFor="recipient-mobile">Recipient mobile number</label><input className="input" id="recipient-mobile" name="recipient_mobile_number" onChange={updateAddressField} required value={form.recipient_mobile_number} /></div>
                <div className="form-field"><label htmlFor="full-address">Street and address details</label><textarea className="textarea" id="full-address" name="full_address" onChange={updateAddressField} required value={form.full_address} /></div>
                <div className="form-field"><label htmlFor="barangay">Tagum City barangay</label><select className="select" id="barangay" name="barangay_id" onChange={updateAddressField} required value={form.barangay_id}><option value="">Select a Tagum City barangay</option>{barangays.map((barangay) => <option key={barangay.id} value={barangay.id}>{barangay.name} - {barangay.delivery_zone_name} (PHP {barangay.fixed_delivery_fee})</option>)}</select></div>
                <div className="form-field"><label htmlFor="landmark">Landmark (optional)</label><input className="input" id="landmark" name="landmark" onChange={updateAddressField} value={form.landmark} /></div>
                <div className="form-field"><label htmlFor="delivery-instructions">Delivery instructions (optional)</label><textarea className="textarea" id="delivery-instructions" name="delivery_instructions" onChange={updateAddressField} value={form.delivery_instructions} /></div>
                <label className="checkbox-field"><input checked={form.is_default} name="is_default" onChange={updateAddressField} type="checkbox" /> Set as my default address</label>

                <div className="address-geocode">
                  <label className="form-field" htmlFor="geocode-query">Find the delivery map pin</label>
                  <input className="input" id="geocode-query" onChange={(event) => setGeocodeText(event.target.value)} placeholder="Search using your full address" value={geocodeText} />
                  <button className="button ghost small" onClick={searchAddress} type="button">
                    <Search aria-hidden="true" size={16} strokeWidth={1.9} />Search map locations
                  </button>
                </div>
                {!!geocodeResults.length && (
                  <div className="geocode-results" role="group" aria-label="Geocoded map locations">
                    {geocodeResults.map((result, index) => (
                      <button className="geocode-result" key={`${result.place_id ?? 'pin'}-${index}`} onClick={() => { setSelectedPin(result); setPinConfirmed(false); setForm((current) => ({ ...current, latitude: result.lat, longitude: result.lon })) }} type="button">
                        <strong>{result.formatted || 'Map location'}</strong><small>{result.lat}, {result.lon}</small>
                      </button>
                    ))}
                  </div>
                )}
                {selectedPin && (
                  <div className="address-pin-card">
                    <strong>{selectedPin.formatted}</strong>
                    <span>Map pin: {selectedPin.lat}, {selectedPin.lon}</span>
                    <button className={`button small ${pinConfirmed ? 'yellow' : 'ghost'}`} onClick={() => setPinConfirmed(true)} type="button">
                      {pinConfirmed ? 'Map pin confirmed' : 'Confirm this map pin'}
                    </button>
                  </div>
                )}
                <button className="button" disabled={busy || !pinConfirmed} type="submit">{busy ? 'Saving...' : editingAddressId ? 'Save address changes' : 'Save address'}</button>
                {editingAddressId && <button className="button ghost address-cancel" onClick={resetAddressForm} type="button">Stop editing</button>}
              </form>
            </div>
            <div className="panel panel-pad">
              <div className="row"><h2>Saved addresses</h2><span className="pill">{addresses.length}</span></div>
              {!addresses.length && <p className="muted">No saved addresses yet.</p>}
              {addresses.map((address) => (
                <article className="saved-address" key={address.id}>
                  <div className="row"><strong>{address.label || address.recipient_full_name}</strong>{address.is_default && <span className="pill yellow">Default</span>}</div>
                  <p>{address.full_address}, {address.barangay?.name}</p>
                  <p className="small-text muted">{address.recipient_full_name} · {address.recipient_mobile_number}</p>
                  <div className="row">
                    <button className="text-button" onClick={() => editAddress(address)} type="button">Edit</button>
                    {!address.is_default && <button className="text-button" onClick={() => setDefault(address.id)} type="button">Make default</button>}
                  </div>
                </article>
              ))}
            </div>
          </section>
        )}

        {tab === 'orders' && (
          <section className="panel panel-pad">
            <div className="row"><h2>Order history</h2><button className="text-button" onClick={() => onNavigate('tracking')} type="button">Track orders</button></div>
            {!orders.length && <p className="muted">Your completed and current orders will appear here.</p>}
            <div className="order-list">
              {orders.map((order) => <OrderHistoryRow key={order.id} order={order} onNavigate={onNavigate} />)}
            </div>
            {orderPagination.total > 0 && (
              <div className="row" aria-label="Order history pages">
                <span className="small-text muted">Page {orderPagination.current_page} of {orderPagination.last_page} · {orderPagination.total} orders</span>
                <button className="button ghost small" disabled={orderPage <= 1} onClick={() => { setError(''); setOrderPage((current) => current - 1) }} type="button">Previous</button>
                <button className="button ghost small" disabled={orderPage >= orderPagination.last_page} onClick={() => { setError(''); setOrderPage((current) => current + 1) }} type="button">Next</button>
              </div>
            )}
          </section>
        )}
      </div>
    </main>
  )
}

function OrderHistoryRow({ order, onNavigate }) {
  return (
    <article className="history-order">
      <div className="row"><strong>Order {order.order_number}</strong><span className="pill">{order.status.replaceAll('_', ' ')}</span></div>
      <p className="small-text muted">{new Date(order.submitted_at).toLocaleString('en-PH', { timeZone: 'Asia/Manila' })}</p>
      <p>{order.items.map((item) => `${item.quantity} × ${item.product_name_snapshot}`).join(', ')}</p>
      <div className="row">
        <strong>PHP {order.final_total_snapshot}</strong>
        <button className="text-button" onClick={() => onNavigate('tracking')} type="button">View tracking</button>
      </div>
    </article>
  )
}
