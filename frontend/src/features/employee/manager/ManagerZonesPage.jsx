import { useCallback, useEffect, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, peso } from '../pos/posHelpers.js'

const emptyZone = () => ({
  id: null,
  name: '',
  fixed_delivery_fee: '0.00',
  is_active: false,
  barangay_ids: [],
})

const emptyBarangay = () => ({
  id: null,
  name: '',
  code: '',
  is_active: true,
})

export default function ManagerZonesPage() {
  const [coverage, setCoverage] = useState({
    zones: [],
    zone_barangays: [],
    barangays: [],
    overlapping_active_barangay_ids: [],
  })
  const [zoneForm, setZoneForm] = useState(emptyZone)
  const [barangayForm, setBarangayForm] = useState(emptyBarangay)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')

  const loadCoverage = useCallback(async () => {
    const { data } = await api.get('/manager/delivery-zones')
    setCoverage(data)
  }, [])

  useEffect(() => {
    let active = true
    const controller = new AbortController()
    api.get('/manager/delivery-zones', { signal: controller.signal })
      .then(({ data }) => {
        if (active) setCoverage(data)
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Delivery coverage could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => {
      active = false
      controller.abort()
    }
  }, [])

  const editZone = (zone) => {
    setError('')
    setSuccess('')
    setZoneForm({
      id: zone.id,
      name: zone.name,
      fixed_delivery_fee: zone.fixed_delivery_fee,
      is_active: zone.is_active,
      barangay_ids: coverage.zone_barangays
        .filter((item) => Number(item.delivery_zone_id) === Number(zone.id))
        .map((item) => Number(item.barangay_id)),
    })
  }

  const toggleBarangay = (barangayId) => {
    setZoneForm((current) => ({
      ...current,
      barangay_ids: current.barangay_ids.includes(Number(barangayId))
        ? current.barangay_ids.filter((id) => id !== Number(barangayId))
        : [...current.barangay_ids, Number(barangayId)],
    }))
  }

  const saveZone = async (event) => {
    event.preventDefault()
    setBusy(true)
    setError('')
    setSuccess('')
    try {
      if (zoneForm.id) {
        await api.put(`/manager/delivery-zones/${zoneForm.id}`, zoneForm)
      } else {
        await api.post('/manager/delivery-zones', zoneForm)
      }
      await loadCoverage()
      setZoneForm(emptyZone())
      setSuccess('Delivery zone saved. Existing order delivery fees are unchanged.')
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The delivery zone could not be saved.'))
    } finally {
      setBusy(false)
    }
  }

  const saveBarangay = async (event) => {
    event.preventDefault()
    setBusy(true)
    setError('')
    setSuccess('')
    try {
      if (barangayForm.id) {
        await api.put(`/manager/barangays/${barangayForm.id}`, barangayForm)
      } else {
        await api.post('/manager/barangays', barangayForm)
      }
      await loadCoverage()
      setBarangayForm(emptyBarangay())
      setSuccess('Barangay saved.')
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The barangay could not be saved.'))
    } finally {
      setBusy(false)
    }
  }

  if (loading) {
    return <section className="panel panel-pad"><p role="status">Loading delivery coverage…</p></section>
  }

  const overlapIds = new Set(coverage.overlapping_active_barangay_ids.map(Number))
  return (
    <div className="manager-forms">
      <section className="panel panel-pad">
        <div className="row manager-page-head">
          <div>
            <h2>Tagum City delivery zones</h2>
            <p className="small-text muted">
              Set a fixed delivery fee and assign each barangay to at most one active zone.
              Fee changes affect new orders only.
            </p>
          </div>
          <button
            className="button ghost small"
            onClick={() => setZoneForm(emptyZone())}
            type="button"
          >
            New zone
          </button>
        </div>
        {error && <p className="form-error" role="alert">{error}</p>}
        {success && <p className="form-success" role="status">{success}</p>}
        {overlapIds.size > 0 && (
          <p className="form-error" role="alert">
            Existing coverage has {overlapIds.size} overlap(s). Resolve them before activating affected zones.
          </p>
        )}
        {!coverage.zones.length && <p className="muted">No delivery zones have been configured.</p>}
        <div className="manager-order-list">
          {coverage.zones.map((zone) => {
            const barangays = coverage.zone_barangays.filter(
              (item) => Number(item.delivery_zone_id) === Number(zone.id),
            )
            return (
              <article className="manager-order-card" key={zone.id}>
                <div className="manager-order-card-head">
                  <div>
                    <strong>{zone.name}</strong>
                    <p className="small-text muted">
                      {zone.is_active ? 'Active' : 'Inactive'} · updated by {zone.updated_by ?? 'Unknown'}
                    </p>
                  </div>
                  <strong>{peso.format(Number(zone.fixed_delivery_fee))}</strong>
                </div>
                <p className="small-text muted">
                  Barangays: {barangays.map((item) => item.barangay_name).join(', ') || 'None assigned'}
                </p>
                <button className="button ghost small" onClick={() => editZone(zone)} type="button">
                  Edit zone
                </button>
              </article>
            )
          })}
        </div>
      </section>

      <section className="panel panel-pad">
        <h2>{zoneForm.id ? 'Edit delivery zone' : 'Create delivery zone'}</h2>
        <form className="manager-form" onSubmit={saveZone}>
          <div className="manager-form-grid">
            <label>
              Zone name
              <input
                className="input"
                maxLength={150}
                onChange={(event) => setZoneForm((current) => ({ ...current, name: event.target.value }))}
                required
                value={zoneForm.name}
              />
            </label>
            <label>
              Fixed delivery fee (PHP)
              <input
                className="input"
                min="0"
                onChange={(event) => setZoneForm((current) => ({
                  ...current,
                  fixed_delivery_fee: event.target.value,
                }))}
                required
                step="0.01"
                type="number"
                value={zoneForm.fixed_delivery_fee}
              />
            </label>
          </div>
          <label className="check-row">
            <input
              checked={zoneForm.is_active}
              onChange={(event) => setZoneForm((current) => ({ ...current, is_active: event.target.checked }))}
              type="checkbox"
            />
            Active for online checkout
          </label>
          <fieldset className="manager-form">
            <legend>Barangay coverage</legend>
            {!coverage.barangays.length && <p className="muted">Create a barangay before assigning coverage.</p>}
            <div className="manager-form-grid">
              {coverage.barangays.map((barangay) => (
                <label className="check-row" key={barangay.id}>
                  <input
                    checked={zoneForm.barangay_ids.includes(Number(barangay.id))}
                    onChange={() => toggleBarangay(barangay.id)}
                    type="checkbox"
                  />
                  {barangay.name}{!barangay.is_active ? ' (inactive)' : ''}
                </label>
              ))}
            </div>
          </fieldset>
          <div className="manager-action-buttons">
            <button className="button small" disabled={busy} type="submit">
              {busy ? 'Saving…' : 'Save zone'}
            </button>
            <button
              className="button ghost small"
              onClick={() => setZoneForm(emptyZone())}
              type="button"
            >
              Clear
            </button>
          </div>
        </form>
      </section>

      <section className="panel panel-pad">
        <h2>Tagum City barangay directory</h2>
        <p className="small-text muted">The official 23 Tagum City barangays are preloaded. Inactive barangays remain on saved addresses but cannot be used for new checkout.</p>
        <div className="manager-order-list">
          {coverage.barangays.map((barangay) => (
            <div className="manager-subrecord" key={barangay.id}>
              <span>
                {barangay.name} {barangay.code ? `· ${barangay.code}` : ''}
                {barangay.active_delivery_zone_name
                  ? ` · ${barangay.active_delivery_zone_name}`
                  : ' · No active coverage'}
              </span>
              <span>{barangay.is_active ? 'Active' : 'Inactive'}</span>
              {overlapIds.has(Number(barangay.id)) && <strong className="form-error">Overlapping active zones</strong>}
              <button
                className="button ghost small"
                onClick={() => {
                  setError('')
                  setSuccess('')
                  setBarangayForm({
                    id: barangay.id,
                    name: barangay.name,
                    code: barangay.code ?? '',
                    is_active: barangay.is_active,
                  })
                }}
                type="button"
              >
                Edit
              </button>
            </div>
          ))}
          {!coverage.barangays.length && <p className="muted">No barangays configured.</p>}
        </div>
        {barangayForm.id && (
          <form className="manager-form" onSubmit={saveBarangay}>
          <h3>Edit barangay</h3>
          <div className="manager-form-grid">
            <label>
              Barangay name
              <input
                className="input"
                maxLength={150}
                onChange={(event) => setBarangayForm((current) => ({ ...current, name: event.target.value }))}
                required
                value={barangayForm.name}
              />
            </label>
            <label>
              Code (optional)
              <input
                className="input"
                maxLength={64}
                onChange={(event) => setBarangayForm((current) => ({ ...current, code: event.target.value }))}
                value={barangayForm.code}
              />
            </label>
          </div>
          <label className="check-row">
            <input
              checked={barangayForm.is_active}
              onChange={(event) => setBarangayForm((current) => ({
                ...current,
                is_active: event.target.checked,
              }))}
              type="checkbox"
            />
            Active for new addresses and checkout
          </label>
          <div className="manager-action-buttons">
            <button className="button small" disabled={busy} type="submit">
              {busy ? 'Saving…' : 'Save barangay'}
            </button>
            <button
              className="button ghost small"
              onClick={() => setBarangayForm(emptyBarangay())}
              type="button"
            >
              Clear
            </button>
          </div>
          </form>
        )}
      </section>
    </div>
  )
}
