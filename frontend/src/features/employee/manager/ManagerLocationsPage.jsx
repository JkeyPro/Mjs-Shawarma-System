import { useCallback, useEffect, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, localDateTime } from '../pos/posHelpers.js'
import TagumMapPicker from './TagumMapPicker.jsx'

const blankLocation = {
  id: null,
  location_code: '',
  name: '',
  location_type: 'permanent_branch',
  status: 'active',
  latitude: '',
  longitude: '',
  coordinates_confirmed: false,
}
const blankCart = {
  id: null,
  asset_code: '',
  name: '',
  details: '',
  status: 'in_service',
  latitude: '',
  longitude: '',
  coordinates_confirmed: false,
}
export default function ManagerLocationsPage() {
  const [records, setRecords] = useState({ locations: [], mobile_carts: [], deployments: [] })
  const [locationForm, setLocationForm] = useState(blankLocation)
  const [cartForm, setCartForm] = useState(blankCart)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')
  const [locationSearch, setLocationSearch] = useState('')
  const [locationResults, setLocationResults] = useState([])
  const [searchingLocation, setSearchingLocation] = useState(false)

  const loadRecords = useCallback(async () => {
    const { data } = await api.get('/manager/locations', {
      params: { include_deployments: false },
    })
    setRecords(data)
  }, [])

  useEffect(() => {
    let active = true
    const controller = new AbortController()
    api.get('/manager/locations', {
      params: { include_deployments: false },
      signal: controller.signal,
    })
      .then(({ data }) => {
        if (active) setRecords(data)
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Locations could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => {
      active = false
      controller.abort()
    }
  }, [])

  const run = async (request, message) => {
    setBusy(true)
    setError('')
    setSuccess('')
    try {
      await request()
      await loadRecords()
      setSuccess(message)
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The location operation could not be completed.'))
    } finally {
      setBusy(false)
    }
  }

  const locationPayload = () => {
    const payload = {
      name: locationForm.name,
      status: locationForm.status,
      latitude: locationForm.latitude,
      longitude: locationForm.longitude,
      coordinates_confirmed: locationForm.coordinates_confirmed ? '1' : '0',
    }
    return payload
  }

  const saveLocation = (event) => {
    event.preventDefault()
    if (locationForm.latitude === '' || locationForm.longitude === '') {
      setError('Click the Tagum City map to pin this location.')
      return
    }
    if (!locationForm.coordinates_confirmed) {
      setError('Confirm the selected Tagum City map pin.')
      return
    }
    const payload = locationPayload()
    if (locationForm.id) {
      return run(
        () => api.put(`/manager/locations/${locationForm.id}`, payload),
        'Location updated.',
      ).then(() => setLocationForm(blankLocation))
    }
    return run(
      () => api.post('/manager/locations', {
        ...payload,
        location_code: locationForm.location_code,
        location_type: locationForm.location_type,
      }),
      'Location created with its inventory account.',
    ).then(() => setLocationForm(blankLocation))
  }

  const searchLocation = async () => {
    if (!locationSearch.trim()) return
    setSearchingLocation(true)
    setError('')
    try {
      const { data } = await api.post('/addresses/geocode', { text: `${locationSearch.trim()}, Tagum City` })
      setLocationResults(data.results ?? [])
      if (!data.results?.length) setError('No matching Tagum City location was found.')
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The location could not be found.'))
    } finally {
      setSearchingLocation(false)
    }
  }

  const saveCart = (event) => {
    event.preventDefault()
    if (cartForm.id && (cartForm.latitude === '' || cartForm.longitude === '')) {
      setError('Assign a Tagum City map pin before saving this cart location.')
      return
    }
    if (cartForm.id && !cartForm.coordinates_confirmed) {
      setError('Confirm the selected Tagum City map pin for this mobile cart.')
      return
    }
    const payload = { name: cartForm.name, details: cartForm.details, status: cartForm.status }
    if (cartForm.latitude !== '' || cartForm.longitude !== '') {
      payload.latitude = cartForm.latitude
      payload.longitude = cartForm.longitude
      payload.coordinates_confirmed = cartForm.coordinates_confirmed ? '1' : '0'
    }
    if (cartForm.id) {
      return run(
        () => api.put(`/manager/mobile-carts/${cartForm.id}`, payload),
        'Mobile cart updated.',
      ).then(() => setCartForm(blankCart))
    }
    const newCartPayload = { asset_code: cartForm.asset_code, name: cartForm.name, details: cartForm.details }
    if (cartForm.latitude !== '' || cartForm.longitude !== '') {
      newCartPayload.latitude = cartForm.latitude
      newCartPayload.longitude = cartForm.longitude
      newCartPayload.coordinates_confirmed = cartForm.coordinates_confirmed ? '1' : '0'
    }
    return run(
      () => api.post('/manager/mobile-carts', newCartPayload),
      'Cart created. Next, assign its deployment location below.',
    ).then(() => setCartForm(blankCart))
  }

  return (
    <div className="manager-forms">
      {error && <p className="form-error" role="alert">{error}</p>}
      {success && <p className="form-success" role="status">{success}</p>}
      {loading && <p className="small-text muted" role="status">Loading locations…</p>}
      <section className="panel panel-pad">
        <h2>Branches and event locations</h2>
        <p className="small-text muted">A new location receives one inventory account. Closing a location is permanent.</p>
        <div className="manager-order-list">
          {records.locations.map((location) => (
            <article className="manager-order-card" key={location.id}>
              <div className="manager-order-card-head">
                <div>
                  <strong>{location.name} · {location.location_code}</strong>
                  <p className="small-text muted">
                    {location.location_type.replaceAll('_', ' ')} · inventory account {location.inventory_account_id ?? 'missing'}
                  </p>
                </div>
                <span className={`pill ${location.status === 'active' ? 'green' : 'yellow'}`}>{location.status}</span>
              </div>
              <p className="small-text muted">
                Coordinates: {location.latitude ?? 'not set'}, {location.longitude ?? 'not set'}
                {location.routing_coordinates_confirmed_at
                  ? ` · confirmed ${localDateTime(location.routing_coordinates_confirmed_at)}`
                  : ' · not eligible for automatic routing'}
              </p>
              <div className="manager-order-actions">
                <button
                  className="button ghost small"
                  onClick={() => setLocationForm({
                    ...blankLocation,
                    id: location.id,
                    name: location.name,
                    status: location.status,
                    latitude: location.latitude ?? '',
                    longitude: location.longitude ?? '',
                    coordinates_confirmed: Boolean(location.routing_coordinates_confirmed_at),
                  })}
                  type="button"
                >
                  Edit location
                </button>
                {location.status === 'active' && (
                  <button
                    className="button ghost small"
                    disabled={busy}
                    onClick={() => run(
                      () => api.put(`/manager/locations/${location.id}`, { status: 'closed' }),
                      'Location closed.',
                    )}
                    type="button"
                  >
                    Close location
                  </button>
                )}
              </div>
            </article>
          ))}
          {!records.locations.length && <p className="muted">No locations configured.</p>}
        </div>
      </section>

      <section className="panel panel-pad">
        <h2>{locationForm.id ? 'Edit location' : 'Add location'}</h2>
        <form className="manager-form" onSubmit={saveLocation}>
          <div className="manager-form-grid">
            {!locationForm.id && <>
              <label>
                Location code
                <input className="input" maxLength={64} onChange={(event) => setLocationForm((current) => ({ ...current, location_code: event.target.value }))} required value={locationForm.location_code} />
              </label>
              <label>
                Location type
                <select className="select" onChange={(event) => setLocationForm((current) => ({ ...current, location_type: event.target.value }))} value={locationForm.location_type}>
                  <option value="permanent_branch">Permanent branch</option>
                  <option value="temporary_event">Temporary event</option>
                </select>
              </label>
            </>}
            <label>
              Name
              <input className="input" maxLength={150} onChange={(event) => setLocationForm((current) => ({ ...current, name: event.target.value }))} required value={locationForm.name} />
            </label>
            {locationForm.id && (
              <label>
                Status
                <select className="select" disabled={locationForm.status === 'closed'} onChange={(event) => setLocationForm((current) => ({ ...current, status: event.target.value }))} value={locationForm.status}>
                  <option value="active">Active</option>
                  <option value="closed">Closed</option>
                </select>
              </label>
            )}
          </div>
          <div className="location-search-row">
            <input className="input" onChange={(event) => setLocationSearch(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter') { event.preventDefault(); searchLocation() } }} placeholder="Search a Tagum City address" value={locationSearch} />
            <button className="button ghost" disabled={searchingLocation} onClick={searchLocation} type="button">{searchingLocation ? 'Searching…' : 'Find address'}</button>
          </div>
          {!!locationResults.length && (
            <div className="geocode-results" role="listbox" aria-label="Tagum City location suggestions">
              {locationResults.map((result, index) => (
                <button className="geocode-result" key={`${result.place_id ?? 'location'}-${index}`} onClick={() => {
                  setLocationForm((current) => ({ ...current, latitude: String(result.lat), longitude: String(result.lon), coordinates_confirmed: false }))
                  setLocationResults([])
                  setLocationSearch(result.formatted ?? locationSearch)
                }} type="button">
                  {result.formatted || `${result.lat}, ${result.lon}`}
                </button>
              ))}
            </div>
          )}
          <p className="small-text muted">Search an address or click inside Tagum City to place the location pin. You can adjust the pin before saving.</p>
          <TagumMapPicker
            latitude={locationForm.latitude}
            longitude={locationForm.longitude}
            onPin={({ lat, lon }) => setLocationForm((current) => ({
              ...current,
              latitude: String(lat),
              longitude: String(lon),
              coordinates_confirmed: false,
            }))}
          />
          {locationForm.latitude !== '' && locationForm.longitude !== '' && (
            <label className="address-choice">
              <input checked={locationForm.coordinates_confirmed} onChange={(event) => setLocationForm((current) => ({ ...current, coordinates_confirmed: event.target.checked }))} type="checkbox" />
              <span>I confirm this pin identifies the Tagum City delivery location.</span>
            </label>
          )}
          <div className="manager-action-buttons">
            <button className="button" disabled={busy} type="submit">{busy ? 'Saving…' : locationForm.id ? 'Save location' : 'Create location'}</button>
            {locationForm.id && <button className="button ghost" onClick={() => setLocationForm(blankLocation)} type="button">Cancel edit</button>}
          </div>
        </form>
      </section>

      <section className="panel panel-pad">
        <h2>Mobile carts</h2>
        <p className="small-text muted">Step 1: create the cart by name. Step 2: assign its Tagum City location using the map.</p>
        <div className="manager-order-list">
          {records.mobile_carts.map((cart) => (
            <article className="manager-order-card" key={cart.id}>
              <div className="manager-order-card-head">
                <div>
                  <strong>{cart.name ?? cart.asset_code}</strong>
                  <p className="small-text muted">
                    Inventory account {cart.inventory_account_id ?? 'missing'} · status changed {localDateTime(cart.status_changed_at)}
                  </p>
                </div>
                <span className={`pill ${cart.status === 'in_service' ? 'green' : 'yellow'}`}>{cart.status.replaceAll('_', ' ')}</span>
              </div>
              <p className="small-text muted">
                Coordinates: {cart.latitude ?? 'not set'}, {cart.longitude ?? 'not set'}
                {cart.routing_coordinates_confirmed_at
                  ? ` · confirmed ${localDateTime(cart.routing_coordinates_confirmed_at)}`
                  : ' · not eligible for automatic routing'}
              </p>
              {cart.details && <p className="small-text">{cart.details}</p>}
              <div className="manager-order-actions">
                <button
                  className="button ghost small"
                  onClick={() => setCartForm({
                    ...blankCart,
                    id: cart.id,
                    name: cart.name ?? cart.asset_code,
                    details: cart.details ?? '',
                    status: cart.status,
                    latitude: cart.latitude ?? '',
                    longitude: cart.longitude ?? '',
                    coordinates_confirmed: Boolean(cart.routing_coordinates_confirmed_at),
                  })}
                  type="button"
                >
                  {cart.latitude && cart.longitude ? 'Edit cart' : 'Assign location'}
                </button>
                {cart.status !== 'retired' && (
                  <>
                    {cart.status === 'in_service' && (
                      <button
                        className="button ghost small"
                        disabled={busy}
                        onClick={() => run(
                          () => api.put(`/manager/mobile-carts/${cart.id}`, { status: 'maintenance' }),
                          'Mobile cart placed in maintenance.',
                        )}
                        type="button"
                      >
                        Place in maintenance
                      </button>
                    )}
                    {cart.status === 'maintenance' && (
                      <button
                        className="button ghost small"
                        disabled={busy}
                        onClick={() => run(
                          () => api.put(`/manager/mobile-carts/${cart.id}`, { status: 'in_service' }),
                          'Mobile cart returned to service.',
                        )}
                        type="button"
                      >
                        Return to service
                      </button>
                    )}
                    <button
                      className="button ghost small"
                      disabled={busy}
                      onClick={() => run(
                        () => api.put(`/manager/mobile-carts/${cart.id}`, { status: 'retired' }),
                        'Mobile cart retired.',
                      )}
                      type="button"
                    >
                      Retire cart
                    </button>
                  </>
                )}
              </div>
            </article>
          ))}
          {!records.mobile_carts.length && <p className="muted">No mobile carts configured.</p>}
        </div>
      </section>

      <section className="panel panel-pad">
        <h2>{cartForm.id ? `Step 2 · Assign location to ${records.mobile_carts.find((cart) => cart.id === cartForm.id)?.name ?? 'mobile cart'}` : 'Step 1 · Create a mobile cart'}</h2>
        <p className="small-text muted">{cartForm.id ? 'Search an address or click the map to pin the cart, then confirm the location.' : 'Enter the cart name and details first. After saving, use Assign location on the cart card.'}</p>
        <form className="manager-form" onSubmit={saveCart}>
          <div className="manager-form-grid">
            {!cartForm.id && (
              <label>
                Asset code
                <input className="input" maxLength={64} onChange={(event) => setCartForm((current) => ({ ...current, asset_code: event.target.value }))} required value={cartForm.asset_code} />
              </label>
            )}
            {cartForm.id && (
              <label>
                Status
                <select className="select" disabled={cartForm.status === 'retired'} onChange={(event) => setCartForm((current) => ({ ...current, status: event.target.value }))} value={cartForm.status}>
                  <option value="in_service">In service</option>
                  <option value="maintenance">Maintenance</option>
                  <option value="retired">Retired</option>
                </select>
              </label>
            )}
            <label>
              Cart name
              <input className="input" maxLength={150} onChange={(event) => setCartForm((current) => ({ ...current, name: event.target.value }))} required value={cartForm.name} />
            </label>
            <label>
              Details
              <textarea className="input" maxLength={1000} onChange={(event) => setCartForm((current) => ({ ...current, details: event.target.value }))} placeholder="Vehicle, crew, or operating notes" rows="2" value={cartForm.details} />
            </label>
          </div>
          <p className="small-text muted">Pin the cart’s current operating position inside Tagum City. This position is used for nearest-cart recommendations.</p>
          {cartForm.id && <>
          <div className="location-search-row">
            <input className="input" onChange={(event) => setLocationSearch(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter') { event.preventDefault(); searchLocation() } }} placeholder="Search a Tagum City address" value={locationSearch} />
            <button className="button ghost" disabled={searchingLocation} onClick={searchLocation} type="button">{searchingLocation ? 'Searching…' : 'Find address'}</button>
          </div>
          {!!locationResults.length && (
            <div className="geocode-results" role="listbox" aria-label="Tagum City cart location suggestions">
              {locationResults.map((result, index) => (
                <button className="geocode-result" key={`${result.place_id ?? 'cart-location'}-${index}`} onClick={() => {
                  setCartForm((current) => ({ ...current, latitude: String(result.lat), longitude: String(result.lon), coordinates_confirmed: false }))
                  setLocationResults([])
                  setLocationSearch(result.formatted ?? locationSearch)
                }} type="button">
                  {result.formatted || `${result.lat}, ${result.lon}`}
                </button>
              ))}
            </div>
          )}
          <TagumMapPicker
            latitude={cartForm.latitude}
            longitude={cartForm.longitude}
            onPin={({ lat, lon }) => setCartForm((current) => ({
              ...current,
              latitude: String(lat),
              longitude: String(lon),
              coordinates_confirmed: false,
            }))}
          />
          {cartForm.latitude !== '' && cartForm.longitude !== '' && (
            <label className="address-choice">
              <input checked={cartForm.coordinates_confirmed} onChange={(event) => setCartForm((current) => ({ ...current, coordinates_confirmed: event.target.checked }))} type="checkbox" />
              <span>I confirm this pin identifies the mobile cart.</span>
            </label>
          )}
          </>}
          <div className="manager-action-buttons">
            <button className="button" disabled={busy} type="submit">{busy ? 'Saving…' : cartForm.id ? 'Save mobile cart' : 'Create mobile cart'}</button>
            {cartForm.id && <button className="button ghost" onClick={() => setCartForm(blankCart)} type="button">Cancel edit</button>}
          </div>
        </form>
      </section>
    </div>
  )
}
