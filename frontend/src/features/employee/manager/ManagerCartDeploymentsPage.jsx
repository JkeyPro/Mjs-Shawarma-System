import { lazy, Suspense, useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { AlertTriangle, CheckCircle2, History, MapPin, Package, RefreshCw, Truck, X } from 'lucide-react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, localDateTime } from '../pos/posHelpers.js'
const LazyTagumMapPicker = lazy(() => import('./TagumMapPicker.jsx'))

function MapLoading() {
  return <div className="tagum-map-picker map-loading" role="status">Loading map…</div>
}

function DeploymentScheduleModal({ busy, form, onChange, onClose, onSubmit }) {
  const closeButtonRef = useRef(null)

  useEffect(() => {
    closeButtonRef.current?.focus()
    const handleKeyDown = (event) => {
      if (event.key === 'Escape' && !busy) onClose()
    }
    window.addEventListener('keydown', handleKeyDown)
    return () => window.removeEventListener('keydown', handleKeyDown)
  }, [busy, onClose])

  return (
    <div className="modal-backdrop schedule-modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget && !busy) onClose() }}>
      <section aria-labelledby="schedule-modal-title" aria-modal="true" className="manager-modal schedule-modal" role="dialog">
        <div className="manager-modal-head">
          <div>
            <p className="eyebrow">PLANNED DEPLOYMENT</p>
            <h2 id="schedule-modal-title">Edit deployment schedule</h2>
            <p className="small-text muted">PostgreSQL will continue to validate overlapping schedules and active deployment rules.</p>
          </div>
          <button ref={closeButtonRef} aria-label="Close schedule editor" className="icon-button" disabled={busy} onClick={onClose} type="button"><X size={20} /></button>
        </div>
        <form className="manager-form schedule-form" onSubmit={onSubmit}>
          <label>Scheduled start (Asia/Manila)
            <input className="input" onChange={(event) => onChange((current) => ({ ...current, scheduled_start_at: event.target.value }))} required type="datetime-local" value={form.scheduled_start_at} />
          </label>
          <label>Scheduled end (Asia/Manila)
            <input className="input" min={form.scheduled_start_at} onChange={(event) => onChange((current) => ({ ...current, scheduled_end_at: event.target.value }))} required type="datetime-local" value={form.scheduled_end_at} />
          </label>
          <div className="manager-action-buttons">
            <button className="button ghost" disabled={busy} onClick={onClose} type="button">Cancel</button>
            <button className="button" disabled={busy} type="submit">{busy ? 'Saving…' : 'Save schedule'}</button>
          </div>
        </form>
      </section>
    </div>
  )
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

function scheduleFormFor(deployment) {
  return {
    id: deployment.id,
    scheduled_start_at: manilaDateTimeInput(new Date(deployment.scheduled_start_at)),
    scheduled_end_at: manilaDateTimeInput(new Date(deployment.scheduled_end_at)),
  }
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
  const [showBranchForm, setShowBranchForm] = useState(false)
  const [showDeployPrompt, setShowDeployPrompt] = useState(false)
  const [showDeploymentForm, setShowDeploymentForm] = useState(false)
  const [activePanel, setActivePanel] = useState(null)
  const [selectedCart, setSelectedCart] = useState(null)
  const [cartInventory, setCartInventory] = useState(null)
  const [loading, setLoading] = useState(true)
  const [modalLoading, setModalLoading] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')
  const [scheduleForm, setScheduleForm] = useState(null)
  const geocodeRequestRef = useRef(null)
  const geocodeSequenceRef = useRef(0)
  const lastGeocodeQueryRef = useRef('')
  const focusReturnRef = useRef(null)

  const loadRecords = useCallback(async () => {
    const { data } = await api.get('/manager/locations')
    setRecords(data)
  }, [])

  const refreshRecords = useCallback(async () => {
    setLoading(true)
    setError('')
    try {
      await loadRecords()
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'Cart records could not be refreshed.'))
    } finally {
      setLoading(false)
    }
  }, [loadRecords])

  useEffect(() => {
    let active = true
    api.get('/manager/locations')
      .then(({ data }) => {
        if (active) setRecords(data)
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Cart records could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => { active = false }
  }, [loadRecords])

  useEffect(() => {
    if (!selectedCart || scheduleForm) return undefined
    const closeButton = document.querySelector('[aria-label="Close cart dashboard"]')
    closeButton?.focus()
    const handleKeyDown = (event) => {
      if (event.key === 'Escape') setSelectedCart(null)
    }
    window.addEventListener('keydown', handleKeyDown)
    return () => window.removeEventListener('keydown', handleKeyDown)
  }, [scheduleForm, selectedCart])

  useEffect(() => {
    if (selectedCart || scheduleForm) return undefined
    focusReturnRef.current?.focus?.()
    focusReturnRef.current = null
    return undefined
  }, [scheduleForm, selectedCart])

  const run = async (request, message) => {
    setBusy(true)
    setError('')
    setSuccess('')
    try {
      const response = await request()
      await loadRecords()
      setSuccess(message)
      return response?.data ?? true
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The cart operation could not be completed.'))
      return false
    } finally {
      setBusy(false)
    }
  }

  const retireCart = async (cart) => {
    if (!window.confirm(`Retire ${cart.name ?? cart.asset_code}? Its inventory and order history will be preserved.`)) return
    const result = await run(
      () => api.put(`/manager/mobile-carts/${cart.id}`, { status: 'retired' }),
      `${cart.name ?? cart.asset_code} retired. Historical records were kept.`,
    )
    if (result) setSelectedCart(null)
  }

  const closeBranch = async (branch) => {
    if (!window.confirm(`Close ${branch.name}? Its inventory and historical records will be preserved.`)) return
    await run(
      () => api.put(`/manager/locations/${branch.id}`, { status: 'closed' }),
      `${branch.name} closed. Historical records were kept.`,
    )
  }

  const createCart = async (event) => {
    event.preventDefault()
    const payload = { ...cartForm }
    const created = await run(() => api.post('/manager/mobile-carts', payload), 'Cart created.')
    if (created) {
      setCartForm({ asset_code: '', name: '', details: '' })
      setDeploymentForm({ ...defaultDeploymentForm(), mobile_cart_id: String(created.mobile_cart_id) })
      setShowDeployPrompt(true)
      setShowDeploymentForm(false)
      setActivePanel(null)
    }
  }

  const createLocation = async (event, locationType = 'temporary_event') => {
    event.preventDefault()
    if (!locationForm.latitude || !locationForm.longitude) {
      setError('Pin the deployment location on the Tagum City map.')
      return
    }
    setBusy(true)
    setError('')
    try {
      const { data } = await api.post('/manager/locations', {
        ...locationForm,
        location_type: locationType,
        coordinates_confirmed: locationForm.coordinates_confirmed,
      })
      await loadRecords()
      if (locationType === 'temporary_event') {
        setDeploymentForm((current) => ({ ...current, location_id: String(data.location_id) }))
      }
      setLocationForm(blankLocation)
      setLocationSearch('')
      setLocationResults([])
      setShowLocationForm(false)
      setShowBranchForm(false)
      setActivePanel(null)
      setSuccess(locationType === 'permanent_branch' ? 'Permanent branch created.' : 'Deployment location created and selected.')
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The deployment location could not be created.'))
    } finally {
      setBusy(false)
    }
  }

  const geocodeLocation = useCallback(async (value, force = false) => {
    const query = value.trim()
    if (query.length < 3) return
    if (geocodeRequestRef.current?.query === query) return geocodeRequestRef.current.promise
    if (!force && lastGeocodeQueryRef.current === query) return

    const sequence = ++geocodeSequenceRef.current
    lastGeocodeQueryRef.current = query
    setSearchingLocation(true)
    setError('')
    const promise = api.post('/addresses/geocode', { text: `${query}, Tagum City` })
      .then(({ data }) => {
        if (sequence !== geocodeSequenceRef.current) return
        setLocationResults(data.results ?? [])
        if (!data.results?.length) setError('No matching Tagum City location was found.')
      })
      .catch((requestError) => {
        if (sequence === geocodeSequenceRef.current) setError(apiErrorMessage(requestError, 'The address could not be found.'))
      })
      .finally(() => {
        if (sequence === geocodeSequenceRef.current) setSearchingLocation(false)
        if (geocodeRequestRef.current?.promise === promise) geocodeRequestRef.current = null
      })
    geocodeRequestRef.current = { query, promise }
    return promise
  }, [])

  const searchLocation = () => geocodeLocation(locationSearch, true)

  useEffect(() => {
    const query = locationSearch.trim()
    const timer = window.setTimeout(async () => {
      if ((!showLocationForm && !showBranchForm) || query.length < 3) {
        setLocationResults([])
        setSearchingLocation(false)
        return
      }
      setSearchingLocation(true)
      await geocodeLocation(query)
    }, query.length < 3 ? 0 : 350)

    return () => {
      window.clearTimeout(timer)
    }
  }, [geocodeLocation, locationSearch, showBranchForm, showLocationForm])

  useEffect(() => {
    if (locationForm.latitude && locationForm.longitude && !locationForm.coordinates_confirmed) {
      setLocationForm((current) => ({ ...current, coordinates_confirmed: true }))
    }
  }, [locationForm.latitude, locationForm.longitude, locationForm.coordinates_confirmed])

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
    if (scheduled) {
      setDeploymentForm(defaultDeploymentForm())
      setShowDeploymentForm(false)
      setShowLocationForm(false)
      setActivePanel(null)
    }
  }

  const openCart = async (cart) => {
    focusReturnRef.current = document.activeElement
    setSelectedCart(cart)
    const plannedDeployment = records.deployments.find((deployment) => Number(deployment.mobile_cart_id) === Number(cart.id) && deployment.status === 'planned')
    setScheduleForm(plannedDeployment ? scheduleFormFor(plannedDeployment) : null)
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

  const updateSchedule = async (event) => {
    event.preventDefault()
    if (!scheduleForm || scheduleForm.scheduled_end_at <= scheduleForm.scheduled_start_at) {
      setError('Scheduled end must be later than scheduled start.')
      return
    }
    const updated = await run(
      () => api.put(`/manager/deployments/${scheduleForm.id}`, {
        scheduled_start_at: scheduleForm.scheduled_start_at,
        scheduled_end_at: scheduleForm.scheduled_end_at,
      }),
      'Deployment schedule updated.',
    )
    if (updated) setScheduleForm(null)
  }

  const activeLocations = records.locations.filter((location) => location.status === 'active')
  const availableCarts = records.mobile_carts.filter((cart) => cart.status === 'in_service')
  const selectedLocation = records.locations.find((location) => String(location.id) === String(deploymentForm.location_id))
  const activeDeployment = (cartId) => records.deployments.find((deployment) => Number(deployment.mobile_cart_id) === Number(cartId) && deployment.status === 'active')
  const plannedDeployment = (cartId) => records.deployments.find((deployment) => Number(deployment.mobile_cart_id) === Number(cartId) && deployment.status === 'planned')
  const selectedActiveDeployment = selectedCart ? activeDeployment(selectedCart.id) : null
  const selectedDeployment = selectedCart ? (selectedActiveDeployment ?? plannedDeployment(selectedCart.id)) : null
  const balances = useMemo(() => cartInventory?.balances ?? [], [cartInventory])

  return (
    <>
      <div className="manager-forms cart-deployments-page">
      <section className="cart-deployment-hero panel panel-pad">
        <div><p className="eyebrow">MOBILE CART OPERATIONS</p><h2>One place to run every cart</h2><p className="small-text muted">Create a cart, choose where it will operate, deploy it, and monitor its dedicated stock.</p></div>
        <button className="button ghost small" disabled={loading} onClick={refreshRecords} type="button"><RefreshCw size={15} /> {loading ? 'Refreshing…' : 'Refresh'}</button>
      </section>
      {error && <p className="form-error" role="alert">{error}</p>}
      {success && <p className="form-success" role="status">{success}</p>}
      <div className="cart-flow-steps">
        <button className={`cart-flow-step${activePanel === 'create' ? ' active' : ''}`} onClick={() => { setActivePanel('create'); setError('') }} type="button"><b>1</b><span><strong>Create cart</strong><small>Name and identify your cart</small></span></button>
        <button className={`cart-flow-step${activePanel === 'branch' ? ' active' : ''}`} onClick={() => { setLocationForm({ ...blankLocation, location_type: 'permanent_branch' }); setLocationSearch(''); setLocationResults([]); setShowBranchForm(true); setActivePanel('branch'); setError('') }} type="button"><b>2</b><span><strong>Create branch</strong><small>Name, code, and map pin</small></span></button>
        <button className={`cart-flow-step${activePanel === 'deploy' ? ' active' : ''}`} onClick={() => { setActivePanel('deploy'); setShowDeploymentForm(true); setError('') }} type="button"><b>3</b><span><strong>Deploy cart</strong><small>Pin a location and schedule</small></span></button>
        <button className={`cart-flow-step${activePanel === 'manage' ? ' active' : ''}`} onClick={() => { setActivePanel('manage'); setError('') }} type="button"><b>4</b><span><strong>Cart/Branch</strong><small>Manage locations, stock, and status</small></span></button>
      </div>

      {activePanel === 'create' && <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget && !busy) setActivePanel(null) }}><section aria-labelledby="create-cart-title" aria-modal="true" className="manager-modal" role="dialog"><div className="manager-modal-head"><div><p className="eyebrow">STEP 1 · CART SETUP</p><h2 id="create-cart-title">Create a mobile cart</h2><p className="small-text muted">Each cart receives its own inventory account automatically.</p></div><button aria-label="Close create cart" className="icon-button" disabled={busy} onClick={() => setActivePanel(null)} type="button"><X size={20} /></button></div><form className="manager-form" onSubmit={createCart}><div className="manager-form-grid"><label>Cart number<input className="input" onChange={(event) => setCartForm((current) => ({ ...current, asset_code: event.target.value }))} required value={cartForm.asset_code} /></label><label>Cart name<input className="input" maxLength={150} onChange={(event) => setCartForm((current) => ({ ...current, name: event.target.value }))} placeholder="Downtown Shawarma Cart" required value={cartForm.name} /></label><label>Details<textarea className="input" maxLength={1000} onChange={(event) => setCartForm((current) => ({ ...current, details: event.target.value }))} placeholder="Crew, vehicle, or operating notes" rows="2" value={cartForm.details} /></label></div><div className="manager-action-buttons"><button className="button ghost" disabled={busy} onClick={() => setActivePanel(null)} type="button">Cancel</button><button className="button" disabled={busy} type="submit">{busy ? 'Creating…' : 'Create cart'}</button></div></form></section></div>}

      {activePanel === 'branch' && showBranchForm && <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget && !busy) { setShowBranchForm(false); setActivePanel(null) } }}><section aria-labelledby="create-branch-title" aria-modal="true" className="manager-modal cart-deploy-modal" role="dialog"><div className="manager-modal-head"><div><p className="eyebrow">BRANCH SETUP</p><h2 id="create-branch-title">Create a permanent branch</h2><p className="small-text muted">A branch gets its own inventory account. Choose its exact location on the Tagum City map.</p></div><button aria-label="Close branch setup" className="icon-button" disabled={busy} onClick={() => { setShowBranchForm(false); setActivePanel(null) }} type="button"><X size={20} /></button></div><form className="manager-form" onSubmit={(event) => createLocation(event, 'permanent_branch')}><div className="manager-form-grid"><label>Branch code<input className="input" maxLength={64} onChange={(event) => setLocationForm((current) => ({ ...current, location_code: event.target.value }))} placeholder="TAGUM-MAIN" required value={locationForm.location_code} /></label><label>Branch name<input className="input" maxLength={150} onChange={(event) => setLocationForm((current) => ({ ...current, name: event.target.value }))} placeholder="Tagum Main Branch" required value={locationForm.name} /></label></div><div className="location-search-row"><input className="input" onChange={(event) => setLocationSearch(event.target.value)} placeholder="Search a Tagum City address" value={locationSearch} /><button className="button ghost" disabled={busy} onClick={searchLocation} type="button">{searchingLocation ? 'Searching…' : 'Find address'}</button></div>{!!locationResults.length && <div className="geocode-results">{locationResults.map((result, index) => <button className="geocode-result" key={`${result.place_id ?? 'branch'}-${index}`} onClick={() => { setLocationForm((current) => ({ ...current, latitude: String(result.lat), longitude: String(result.lon), coordinates_confirmed: false })); setLocationResults([]) }} type="button">{result.formatted || `${result.lat}, ${result.lon}`}</button>)}</div>}<TagumMapPicker latitude={locationForm.latitude} longitude={locationForm.longitude} onPin={({ lat, lon }) => setLocationForm((current) => ({ ...current, latitude: String(lat), longitude: String(lon), coordinates_confirmed: false }))} /><label className="address-choice"><input checked={locationForm.coordinates_confirmed} disabled={!locationForm.latitude || !locationForm.longitude} onChange={(event) => setLocationForm((current) => ({ ...current, coordinates_confirmed: event.target.checked }))} required type="checkbox" /><span>I confirm this pin is the permanent Tagum City branch location.</span></label><div className="manager-action-buttons"><button className="button ghost" disabled={busy} onClick={() => { setShowBranchForm(false); setActivePanel(null) }} type="button">Cancel</button><button className="button" disabled={busy || !locationForm.coordinates_confirmed} type="submit">{busy ? 'Saving…' : 'Create branch'}</button></div></form></section></div>}

      {showDeployPrompt && <div className="modal-backdrop"><section aria-labelledby="created-cart-prompt-title" aria-modal="true" className="manager-modal" role="dialog"><div className="manager-modal-head"><div><p className="eyebrow">CART CREATED</p><h2 id="created-cart-prompt-title">Would you like to deploy this cart now?</h2><p className="small-text muted">Choose a location and schedule when this cart should operate. You can also finish now and deploy it later.</p></div></div><div className="manager-action-buttons"><button className="button" onClick={() => { setShowDeployPrompt(false); setActivePanel('deploy'); setShowDeploymentForm(true) }} type="button"><Truck size={16} /> Deploy now</button><button className="button ghost" onClick={() => setShowDeployPrompt(false)} type="button">Finish for now</button></div></section></div>}

      {activePanel === 'deploy' && showDeploymentForm && <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget && !busy) { setActivePanel(null); setShowDeploymentForm(false); setShowLocationForm(false) } }}><section aria-labelledby="deploy-cart-title" aria-modal="true" className="manager-modal cart-deploy-modal" role="dialog">
        <div className="manager-modal-head"><div><p className="eyebrow">STEP 2 · DEPLOYMENT</p><h2 id="deploy-cart-title"><MapPin size={20} /> Deploy a cart</h2><p className="small-text muted">Select an existing cart and location, then schedule the deployment start and end.</p></div><button aria-label="Close deploy cart" className="icon-button" disabled={busy} onClick={() => { setActivePanel(null); setShowDeploymentForm(false); setShowLocationForm(false) }} type="button"><X size={20} /></button></div>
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
      </section></div>}

      {activePanel === 'manage' && <section className="panel panel-pad">
        <div className="manager-page-head"><div><h2><Truck size={20} /> Cart/Branch</h2><p className="small-text muted">Review permanent branches and mobile carts. Cart and branch records are archived to preserve history.</p></div><span className="pill green">{records.locations.filter((location) => location.location_type === 'permanent_branch').length} branches · {records.mobile_carts.length} carts</span></div>
        {loading && <p className="muted" role="status">Loading branches and carts…</p>}
        {!loading && !records.locations.some((location) => location.location_type === 'permanent_branch') && !records.mobile_carts.length && <div className="empty-state"><Truck size={28} /><strong>No branches or carts yet</strong><span>Create a branch or mobile cart to begin.</span></div>}
        <div className="cart-card-grid">
          {records.locations.filter((location) => location.location_type === 'permanent_branch').map((branch) => <article className="mobile-cart-card" key={`branch-${branch.id}`}>
            <span className="mobile-cart-card-top"><span className="cart-icon"><MapPin size={22} /></span><span className={`pill ${branch.status === 'active' ? 'green' : 'yellow'}`}>{branch.status}</span></span>
            <strong>{branch.name}</strong><span className="small-text muted">{branch.location_code} · Permanent branch</span>
            <span className="mobile-cart-card-location"><Package size={14} />{branch.inventory_account_active ? `Inventory account #${branch.inventory_account_id}` : 'Inventory account unavailable'}</span>
            {branch.status === 'active' && <button className="button ghost small" disabled={busy} onClick={() => closeBranch(branch)} type="button">Close branch</button>}
          </article>)}
          {records.mobile_carts.map((cart) => {
            const deployment = activeDeployment(cart.id)
            const scheduledDeployment = plannedDeployment(cart.id)
            return <article className="mobile-cart-card" key={cart.id}>
              <span className="mobile-cart-card-top"><span className="cart-icon"><Truck size={22} /></span><span className={`pill ${cart.status === 'in_service' ? 'green' : 'yellow'}`}>{cart.status.replaceAll('_', ' ')}</span></span>
              <strong>{cart.name ?? cart.asset_code}</strong><span className="small-text muted">{cart.asset_code}</span>
              {cart.details && <span className="cart-card-details">{cart.details}</span>}
              <span className="mobile-cart-card-location"><MapPin size={14} />{deployment?.location_name ?? 'No active deployment'}</span>
              {scheduledDeployment && !deployment && <span className="small-text muted">Scheduled at {scheduledDeployment.location_name}</span>}
              <button className="button ghost small" onClick={() => openCart(cart)} type="button">Open cart dashboard</button>
              {cart.status !== 'retired' && <button className="button ghost small" disabled={busy} onClick={() => retireCart(cart)} type="button">Retire cart</button>}
            </article>
          })}
        </div>
      </section>}

      {selectedCart && <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) setSelectedCart(null) }}><section className="manager-modal cart-detail-modal" role="dialog" aria-modal="true" aria-labelledby="cart-modal-title"><div className="manager-modal-head"><div><p className="eyebrow">CART DASHBOARD</p><h2 id="cart-modal-title">{selectedCart.name ?? selectedCart.asset_code}</h2><p className="small-text muted">{selectedCart.asset_code} · {selectedCart.details || 'No additional details'}</p></div><button aria-label="Close cart dashboard" className="icon-button" onClick={() => setSelectedCart(null)} type="button"><X size={20} /></button></div><div className="cart-detail-grid"><div className="cart-detail-main"><div className="detail-section"><div className="detail-section-title"><MapPin size={18} /><h3>Current deployment</h3></div>{selectedDeployment ? <><div className="detail-highlight"><strong>{selectedDeployment.location_name}</strong><span className={`pill ${selectedDeployment.status === 'active' ? 'green' : 'yellow'}`}>{selectedDeployment.status}</span><small>{localDateTime(selectedDeployment.scheduled_start_at)} – {localDateTime(selectedDeployment.scheduled_end_at)}</small></div><TagumMapPicker latitude={selectedDeployment.location_latitude ?? selectedCart.latitude} longitude={selectedDeployment.location_longitude ?? selectedCart.longitude} onPin={() => {}} /><div className="manager-action-buttons">{selectedDeployment.status === 'planned' && <button className="button" disabled={busy} onClick={() => changeDeployment(selectedDeployment, 'activate')} type="button"><CheckCircle2 size={16} /> Activate</button>}{selectedDeployment.status === 'active' && <button className="button ghost" disabled={busy} onClick={() => changeDeployment(selectedDeployment, 'close')} type="button">Close deployment</button>}{selectedDeployment.status === 'planned' && <button className="button ghost" disabled={busy} onClick={() => changeDeployment(selectedDeployment, 'cancel')} type="button">Cancel</button>}</div></> : <div className="empty-state compact"><MapPin size={22} /><span>This cart has no deployment yet.</span></div>}</div><div className="detail-section"><div className="detail-section-title"><Package size={18} /><h3>Dedicated inventory</h3></div>{modalLoading && <p className="muted">Loading stock…</p>}{!modalLoading && <>{!balances.length && <p className="muted">No stock recorded for this cart yet.</p>}<div className="cart-stock-list">{balances.map((balance) => <div className={`cart-stock-row ${Number(balance.available_quantity) <= 5 ? 'low-stock' : ''}`} key={balance.ingredient_id}><span><strong>{balance.ingredient_name}</strong><small>{balance.ingredient_code}</small></span><span><strong>{balance.available_quantity} {balance.unit}</strong><small>{Number(balance.available_quantity) <= 5 ? <><AlertTriangle size={13} /> Low stock</> : 'Available'}</small></span></div>)}</div></>}</div></div><aside className="cart-detail-side"><div className="detail-section"><div className="detail-section-title"><History size={18} /><h3>Deployment history</h3></div>{records.deployments.filter((deployment) => deployment.mobile_cart_id === selectedCart.id).map((deployment) => <div className="history-row" key={deployment.id}><strong>{deployment.location_name}</strong><span className={`pill ${deployment.status === 'active' ? 'green' : 'yellow'}`}>{deployment.status}</span><small>{localDateTime(deployment.scheduled_start_at)}</small></div>)}{!records.deployments.some((deployment) => deployment.mobile_cart_id === selectedCart.id) && <p className="muted">No deployment history yet.</p>}</div><div className="detail-section"><div className="detail-section-title"><History size={18} /><h3>Inventory movements</h3></div>{(cartInventory?.transactions ?? []).slice(0, 8).map((transaction) => <div className="history-row" key={transaction.id}><strong>{transaction.ingredient_name}</strong><span>{transaction.quantity_change} {transaction.unit}</span><small>{transaction.transaction_type.replaceAll('_', ' ')} · {localDateTime(transaction.occurred_at)}</small></div>)}{!cartInventory?.transactions?.length && <p className="muted">No inventory movements yet.</p>}</div><p className="small-text muted">Stock is isolated to this cart’s inventory account. Use Manager → Inventory to receive, transfer, or reconcile stock.</p></aside></div></section></div>}
      </div>
      {scheduleForm && <DeploymentScheduleModal
        busy={busy}
        form={scheduleForm}
        onChange={setScheduleForm}
        onClose={() => { if (!busy) setScheduleForm(null) }}
        onSubmit={updateSchedule}
      />}
    </>
  )
}
