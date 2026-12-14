  import { lazy, Suspense, useCallback, useEffect, useMemo, useState } from 'react'
import { AlertTriangle, CheckCircle2, History, MapPin, Package, Plus, RefreshCw, Truck, X } from 'lucide-react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, localDateTime } from '../pos/posHelpers.js'
const LazyTagumMapPicker = lazy(() => import('./TagumMapPicker.jsx'))

function MapLoading() {
  return <div className="tagum-map-picker map-loading" role="status">Loading map…</div>
}

function LazyMapPicker(props) {
  return <Suspense fallback={<MapLoading />}><LazyTagumMapPicker {...props} /></Suspense>
}

function TagumMapPicker(props) {
  return <LazyMapPicker {...props} />
}

const blankLocation = { location_code: '', name: '', location_type: 'temporary_event', latitude: '', longitude: '', coordinates_confirmed: false }

function manilaDateTimeInput(date) {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Manila',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(date)
  const values = Object.fromEntries(parts.map(({ type, value }) => [type, value]))
  return `${values.year}-${values.month}-${values.day}T${values.hour}:${values.minute}`
}

function endTimeFor(startAt) {
  if (!startAt) return ''
  const start = new Date(`${startAt}:00+08:00`)
  if (Number.isNaN(start.getTime())) return ''
  start.setHours(start.getHours() + 8)
  return manilaDateTimeInput(start)
}

function defaultDeploymentForm() {
  const scheduledStart = manilaDateTimeInput(new Date())
  return {
    mobile_cart_id: '',
    location_id: '',
    scheduled_start_at: scheduledStart,
    scheduled_end_at: endTimeFor(scheduledStart),
  }
}

function nextCartNumber(carts) {
  const used = new Set(carts.map((cart) => cart.asset_code))
  let number = 1
  while (used.has(`CART-${String(number).padStart(3, '0')}`)) number += 1
  return `CART-${String(number).padStart(3, '0')}`
}

export default function ManagerCartDeploymentsPage() {
  const [records, setRecords] = useState({ locations: [], mobile_carts: [], deployments: [] })
  const [cartForm, setCartForm] = useState({ asset_code: '', name: '', details: '' })
  const [deploymentForm, setDeploymentForm] = useState(defaultDeploymentForm)
  const [locationForm, setLocationForm] = useState(blankLocation)
  const [locationSearch, setLocationSearch] = useState('')
  const [locationResults, setLocationResults] = useState([])
  const [searchingLocation, setSearchingLocation] = useState(false)
  const [showLocationForm, setShowLocationForm] = useState(false)
  const [selectedCart, setSelectedCart] = useState(null)
  const [cartInventory, setCartInventory] = useState(null)
  const [loading, setLoading] = useState(true)
  const [modalLoading, setModalLoading] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')

  const loadRecords = useCallback(async () => {
    const { data } = await api.get('/manager/locations')
    setRecords(data)
  }, [])

  useEffect(() => {
    let active = true
    api.get('/manager/locations')
      .then(({ data }) => { if (active) setRecords(data) })
      .catch((requestError) => { if (active) setError(apiErrorMessage(requestError, 'Cart records could not be loaded.')) })
      .finally(() => { if (active) setLoading(false) })
    return () => { active = false }
  }, [])

  const run = async (request, message) => {
    setBusy(true)
    setError('')
    setSuccess('')
    try {
      await request()
      await loadRecords()
      setSuccess(message)
      return true
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The cart operation could not be completed.'))
      return false
    } finally {
      setBusy(false)
    }
  }

  const createCart = async (event) => {
    event.preventDefault()
    const payload = { ...cartForm, asset_code: cartForm.asset_code || nextCartNumber(records.mobile_carts) }
    const created = await run(() => api.post('/manager/mobile-carts', payload), 'Cart created. Continue to Step 2 to deploy it.')
    if (created) setCartForm({ asset_code: '', name: '', details: '' })
  }

  const createLocation = async (event) => {
    event.preventDefault()
    if (!locationForm.latitude || !locationForm.longitude || !locationForm.coordinates_confirmed) {
      setError('Pin the deployment location on the Tagum City map and confirm it.')
      return
    }
    setBusy(true)
    setError('')
    try {
      const { data } = await api.post('/manager/locations', {
        ...locationForm,
        coordinates_confirmed: locationForm.coordinates_confirmed ? '1' : '0',
      })
      await loadRecords()
      setDeploymentForm((current) => ({ ...current, location_id: String(data.location_id) }))
      setLocationForm(blankLocation)
      setLocationSearch('')
      setLocationResults([])
      setShowLocationForm(false)
      setSuccess('Deployment location created and selected.')
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The deployment location could not be created.'))
    } finally {
      setBusy(false)
    }
  }

  const searchLocation = async () => {
    if (!locationSearch.trim()) return
    try {
      const { data } = await api.post('/addresses/geocode', { text: `${locationSearch.trim()}, Tagum City` })
      setLocationResults(data.results ?? [])
      if (!data.results?.length) setError('No matching Tagum City location was found.')
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The address could not be found.'))
    }
  }

  useEffect(() => {
    const query = locationSearch.trim()
    if (!showLocationForm || query.length < 3) {
      setLocationResults([])
      setSearchingLocation(false)
      return undefined
    }

    let active = true
    const timer = window.setTimeout(async () => {
      setSearchingLocation(true)
      try {
        const { data } = await api.post('/addresses/geocode', { text: `${query}, Tagum City` })
        if (active) setLocationResults(data.results ?? [])
      } catch (requestError) {
        if (active) setError(apiErrorMessage(requestError, 'The address could not be found.'))
      } finally {
        if (active) setSearchingLocation(false)
      }
    }, 350)

    return () => {
      active = false
      window.clearTimeout(timer)
    }
  }, [locationSearch, showLocationForm])

  const deployCart = async (event) => {
    event.preventDefault()
    if (deploymentForm.scheduled_end_at <= deploymentForm.scheduled_start_at) {
      setError('Scheduled end must be later than scheduled start.')
      return
    }
    const scheduled = await run(() => api.post('/manager/deployments', {
      ...deploymentForm,
      mobile_cart_id: Number(deploymentForm.mobile_cart_id),
      location_id: Number(deploymentForm.location_id),
    }), 'Cart deployment scheduled. Activate it when the cart is ready.')
    if (scheduled) setDeploymentForm(defaultDeploymentForm())
  }

  const openCart = async (cart) => {
    setSelectedCart(cart)
    setCartInventory(null)
    setModalLoading(true)
    try {
      const { data } = await api.get('/manager/inventory', { params: { inventory_account_id: cart.inventory_account_id } })
      setCartInventory(data)
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'Cart inventory could not be loaded.'))
    } finally {
      setModalLoading(false)
    }
  }

  const changeDeployment = (deployment, action) => run(
    () => api.post(`/manager/deployments/${deployment.id}/${action}`),
    `Deployment ${action === 'activate' ? 'activated' : `${action}d`}.`,
  )

  const activeLocations = records.locations.filter((location) => location.status === 'active')
  const availableCarts = records.mobile_carts.filter((cart) => cart.status === 'in_service')
  const selectedLocation = records.locations.find((location) => String(location.id) === String(deploymentForm.location_id))
  const currentDeployment = (cartId) => records.deployments.find((deployment) => Number(deployment.mobile_cart_id) === Number(cartId) && deployment.status === 'active')
    ?? records.deployments.find((deployment) => Number(deployment.mobile_cart_id) === Number(cartId))
  const selectedDeployment = selectedCart ? currentDeployment(selectedCart.id) : null
  const balances = useMemo(() => cartInventory?.balances ?? [], [cartInventory])

  return (
    <div className="manager-forms cart-deployments-page">
      <section className="cart-deployment-hero panel panel-pad">
        <div><p className="eyebrow">MOBILE CART OPERATIONS</p><h2>One place to run every cart</h2><p className="small-text muted">Create a cart, choose where it will operate, deploy it, and monitor its dedicated stock.</p></div>
        <button className="button ghost small" onClick={() => { setLoading(true); loadRecords().finally(() => setLoading(false)) }} type="button"><RefreshCw size={15} /> Refresh</button>
      </section>
      {error && <p className="form-error" role="alert">{error}</p>}
      {success && <p className="form-success" role="status">{success}</p>}
      <div className="cart-flow-steps"><span className="cart-flow-step active"><b>1</b><span><strong>Create cart</strong><small>Name and identify your cart</small></span></span><span className="cart-flow-step"><b>2</b><span><strong>Deploy cart</strong><small>Pin a location and schedule</small></span></span><span className="cart-flow-step"><b>3</b><span><strong>Manage cart</strong><small>Stock, history, and status</small></span></span></div>

      <section className="panel panel-pad">
        <div className="manager-page-head"><div><h2><Plus size={20} /> Create a mobile cart</h2><p className="small-text muted">Each cart receives its own inventory account automatically.</p></div></div>
        <form className="manager-form" onSubmit={createCart}><div className="manager-form-grid"><label>Cart number<div className="input-with-action"><input className="input" onChange={(event) => setCartForm((current) => ({ ...current, asset_code: event.target.value }))} required value={cartForm.asset_code || nextCartNumber(records.mobile_carts)} /><button className="button ghost small" onClick={() => setCartForm((current) => ({ ...current, asset_code: nextCartNumber(records.mobile_carts) }))} type="button">Generate</button></div></label><label>Cart name<input className="input" maxLength={150} onChange={(event) => setCartForm((current) => ({ ...current, name: event.target.value }))} placeholder="Downtown Shawarma Cart" required value={cartForm.name} /></label><label>Details<textarea className="input" maxLength={1000} onChange={(event) => setCartForm((current) => ({ ...current, details: event.target.value }))} placeholder="Crew, vehicle, or operating notes" rows="2" value={cartForm.details} /></label></div><button className="button" disabled={busy} type="submit">{busy ? 'Creating…' : 'Create cart'}</button></form>
      </section>

      <section className="panel panel-pad">
        <div className="manager-page-head"><div><h2><MapPin size={20} /> Deploy a cart</h2><p className="small-text muted">Select an existing cart and location, or create a new pinned Tagum City location.</p></div></div>
        <form className="manager-form" onSubmit={deployCart}>
          <div className="manager-form-grid">
            <label>Cart
              <select className="select" onChange={(event) => setDeploymentForm((current) => ({ ...current, mobile_cart_id: event.target.value }))} required value={deploymentForm.mobile_cart_id}>
                <option value="">Select an in-service cart</option>
                {availableCarts.map((cart) => <option key={cart.id} value={cart.id}>{cart.name ?? cart.asset_code} · {cart.asset_code}</option>)}
              </select>
            </label>
            <label>Deployment location
              <select className="select" onChange={(event) => setDeploymentForm((current) => ({ ...current, location_id: event.target.value }))} required value={deploymentForm.location_id}>
                <option value="">Select an active location</option>
                {activeLocations.map((location) => <option key={location.id} value={location.id}>{location.name}</option>)}
              </select>
            </label>
            <label>Scheduled start (Asia/Manila)
              <input className="input" onChange={(event) => setDeploymentForm((current) => ({ ...current, scheduled_start_at: event.target.value, scheduled_end_at: endTimeFor(event.target.value) }))} required type="datetime-local" value={deploymentForm.scheduled_start_at} />
            </label>
            <label>Scheduled end (Asia/Manila)
              <input className="input" min={deploymentForm.scheduled_start_at} onChange={(event) => setDeploymentForm((current) => ({ ...current, scheduled_end_at: event.target.value }))} required type="datetime-local" value={deploymentForm.scheduled_end_at} />
            </label>
          </div>
          {selectedLocation && <div className="deployment-location-preview"><strong>{selectedLocation.name}</strong><Suspense fallback={<MapLoading />}><TagumMapPicker latitude={selectedLocation.latitude} longitude={selectedLocation.longitude} onPin={() => {}} /></Suspense></div>}
          <div className="manager-action-buttons">
            <button className="button" disabled={busy || !availableCarts.length || !activeLocations.length} type="submit"><Truck size={16} /> {busy ? 'Scheduling…' : 'Schedule deployment'}</button>
            <button className="button ghost" onClick={() => setShowLocationForm((current) => !current)} type="button"><MapPin size={16} /> {showLocationForm ? 'Close location form' : 'Create deployment location'}</button>
          </div>
          {!availableCarts.length && <p className="small-text muted">Create an in-service cart in Step 1 before scheduling.</p>}
          {!!records.mobile_carts.length && !activeLocations.length && <p className="small-text muted">Create a confirmed deployment location before scheduling.</p>}
        </form>
        {showLocationForm && <form className="inline-location-form" onSubmit={createLocation}><h3>New deployment location</h3><div className="manager-form-grid"><label>Location code<input className="input" onChange={(event) => setLocationForm((current) => ({ ...current, location_code: event.target.value }))} placeholder="DOWNTOWN-CART" required value={locationForm.location_code} /></label><label>Location name<input className="input" onChange={(event) => setLocationForm((current) => ({ ...current, name: event.target.value }))} placeholder="Downtown cart stop" required value={locationForm.name} /></label></div><div className="location-search-row"><input className="input" onChange={(event) => setLocationSearch(event.target.value)} placeholder="Search a Tagum City address" value={locationSearch} /><button className="button ghost" onClick={searchLocation} type="button">{searchingLocation ? 'Searching…' : 'Find address'}</button></div>{!!locationResults.length && <div className="geocode-results">{locationResults.map((result, index) => <button className="geocode-result" key={`${result.place_id ?? 'location'}-${index}`} onClick={() => { setLocationForm((current) => ({ ...current, latitude: String(result.lat), longitude: String(result.lon), coordinates_confirmed: false })); setLocationResults([]) }} type="button">{result.formatted || `${result.lat}, ${result.lon}`}</button>)}</div>}<TagumMapPicker latitude={locationForm.latitude} longitude={locationForm.longitude} onPin={({ lat, lon }) => setLocationForm((current) => ({ ...current, latitude: String(lat), longitude: String(lon), coordinates_confirmed: false }))} />{locationForm.latitude && <label className="address-choice"><input checked={locationForm.coordinates_confirmed} onChange={(event) => setLocationForm((current) => ({ ...current, latitude: locationForm.latitude, longitude: locationForm.longitude, coordinates_confirmed: event.target.checked }))} required type="checkbox" /><span>I confirm this pin identifies the Tagum City deployment location.</span></label>}<button className="button" disabled={busy || !locationForm.coordinates_confirmed} type="submit">Save location</button></form>}
      </section>

      <section className="panel panel-pad"><div className="manager-page-head"><div><h2><Truck size={20} /> Manage carts</h2><p className="small-text muted">Click any cart to open its complete operating dashboard.</p></div><span className="pill green">{records.mobile_carts.length} cart{records.mobile_carts.length === 1 ? '' : 's'}</span></div>{loading && <p className="muted" role="status">Loading carts…</p>}{!loading && !records.mobile_carts.length && <div className="empty-state"><Truck size={28} /><strong>No mobile carts yet</strong><span>Create your first cart above to begin deployment.</span></div>}<div className="cart-card-grid">{records.mobile_carts.map((cart) => { const deployment = currentDeployment(cart.id); return <button className="mobile-cart-card" key={cart.id} onClick={() => openCart(cart)} type="button"><span className="mobile-cart-card-top"><span className="cart-icon"><Truck size={22} /></span><span className={`pill ${cart.status === 'in_service' ? 'green' : 'yellow'}`}>{cart.status.replaceAll('_', ' ')}</span></span><strong>{cart.name ?? cart.asset_code}</strong><span className="small-text muted">{cart.asset_code}</span>{cart.details && <span className="cart-card-details">{cart.details}</span>}<span className="mobile-cart-card-location"><MapPin size={14} />{deployment?.location_name ?? 'No active deployment'}</span><span className="button ghost small">Open cart dashboard</span></button> })}</div></section>

      {selectedCart && <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) setSelectedCart(null) }}><section className="manager-modal cart-detail-modal" role="dialog" aria-modal="true" aria-labelledby="cart-modal-title"><div className="manager-modal-head"><div><p className="eyebrow">CART DASHBOARD</p><h2 id="cart-modal-title">{selectedCart.name ?? selectedCart.asset_code}</h2><p className="small-text muted">{selectedCart.asset_code} · {selectedCart.details || 'No additional details'}</p></div><button aria-label="Close cart dashboard" className="icon-button" onClick={() => setSelectedCart(null)} type="button"><X size={20} /></button></div><div className="cart-detail-grid"><div className="cart-detail-main"><div className="detail-section"><div className="detail-section-title"><MapPin size={18} /><h3>Current deployment</h3></div>{selectedDeployment ? <><div className="detail-highlight"><strong>{selectedDeployment.location_name}</strong><span className={`pill ${selectedDeployment.status === 'active' ? 'green' : 'yellow'}`}>{selectedDeployment.status}</span><small>{localDateTime(selectedDeployment.scheduled_start_at)} – {localDateTime(selectedDeployment.scheduled_end_at)}</small></div><TagumMapPicker latitude={selectedDeployment.location_latitude ?? selectedCart.latitude} longitude={selectedDeployment.location_longitude ?? selectedCart.longitude} onPin={() => {}} /><div className="manager-action-buttons">{selectedDeployment.status === 'planned' && <button className="button" disabled={busy} onClick={() => changeDeployment(selectedDeployment, 'activate')} type="button"><CheckCircle2 size={16} /> Activate</button>}{selectedDeployment.status === 'active' && <button className="button ghost" disabled={busy} onClick={() => changeDeployment(selectedDeployment, 'close')} type="button">Close deployment</button>}{selectedDeployment.status === 'planned' && <button className="button ghost" disabled={busy} onClick={() => changeDeployment(selectedDeployment, 'cancel')} type="button">Cancel</button>}</div></> : <div className="empty-state compact"><MapPin size={22} /><span>This cart has no deployment yet.</span></div>}</div><div className="detail-section"><div className="detail-section-title"><Package size={18} /><h3>Dedicated inventory</h3></div>{modalLoading && <p className="muted">Loading stock…</p>}{!modalLoading && <>{!balances.length && <p className="muted">No stock recorded for this cart yet.</p>}<div className="cart-stock-list">{balances.map((balance) => <div className={`cart-stock-row ${Number(balance.available_quantity) <= 5 ? 'low-stock' : ''}`} key={balance.ingredient_id}><span><strong>{balance.ingredient_name}</strong><small>{balance.ingredient_code}</small></span><span><strong>{balance.available_quantity} {balance.unit}</strong><small>{Number(balance.available_quantity) <= 5 ? <><AlertTriangle size={13} /> Low stock</> : 'Available'}</small></span></div>)}</div></>}</div></div><aside className="cart-detail-side"><div className="detail-section"><div className="detail-section-title"><History size={18} /><h3>Deployment history</h3></div>{records.deployments.filter((deployment) => deployment.mobile_cart_id === selectedCart.id).map((deployment) => <div className="history-row" key={deployment.id}><strong>{deployment.location_name}</strong><span className={`pill ${deployment.status === 'active' ? 'green' : 'yellow'}`}>{deployment.status}</span><small>{localDateTime(deployment.scheduled_start_at)}</small></div>)}{!records.deployments.some((deployment) => deployment.mobile_cart_id === selectedCart.id) && <p className="muted">No deployment history yet.</p>}</div><div className="detail-section"><div className="detail-section-title"><History size={18} /><h3>Inventory movements</h3></div>{(cartInventory?.transactions ?? []).slice(0, 8).map((transaction) => <div className="history-row" key={transaction.id}><strong>{transaction.ingredient_name}</strong><span>{transaction.quantity_change} {transaction.unit}</span><small>{transaction.transaction_type.replaceAll('_', ' ')} · {localDateTime(transaction.occurred_at)}</small></div>)}{!cartInventory?.transactions?.length && <p className="muted">No inventory movements yet.</p>}</div><p className="small-text muted">Stock is isolated to this cart’s inventory account. Use Manager → Inventory to receive, transfer, or reconcile stock.</p></aside></div></section></div>}
    </div>
  )
}
