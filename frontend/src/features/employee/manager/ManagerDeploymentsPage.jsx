import { useCallback, useEffect, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, localDateTime } from '../pos/posHelpers.js'

function manilaDateTime(value) {
  if (!value) return ''
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Manila',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(new Date(value))
  const values = Object.fromEntries(parts.map(({ type, value: part }) => [type, part]))
  return `${values.year}-${values.month}-${values.day}T${values.hour}:${values.minute}`
}

function defaultScheduleTime() {
  return new Date(Date.now() + 8 * 60 * 60 * 1000).toISOString().slice(0, 16)
}

export default function ManagerDeploymentsPage() {
  const [records, setRecords] = useState({ locations: [], mobile_carts: [], deployments: [] })
  const [form, setForm] = useState({
    id: null,
    mobile_cart_id: '',
    location_id: '',
    scheduled_start_at: defaultScheduleTime(),
    scheduled_end_at: '',
    status: 'planned',
  })
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')

  const loadRecords = useCallback(async () => {
    const { data } = await api.get('/manager/locations')
    setRecords(data)
  }, [])

  useEffect(() => {
    let active = true
    const controller = new AbortController()
    api.get('/manager/locations', { signal: controller.signal })
      .then(({ data }) => {
        if (active) setRecords(data)
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Deployment records could not be loaded.'))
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
      setError(apiErrorMessage(requestError, 'The deployment operation could not be completed.'))
    } finally {
      setBusy(false)
    }
  }

  const save = (event) => {
    event.preventDefault()
    const payload = {
      scheduled_start_at: form.scheduled_start_at,
      scheduled_end_at: form.scheduled_end_at,
    }
    if (form.id) {
      return run(
        () => api.put(`/manager/deployments/${form.id}`, payload),
        'Deployment schedule updated.',
      ).then(() => setForm((current) => ({ ...current, id: null })))
    }
    return run(
      () => api.post('/manager/deployments', {
        ...payload,
        mobile_cart_id: Number(form.mobile_cart_id),
        location_id: Number(form.location_id),
      }),
      'Deployment planned.',
    ).then(() => setForm({
      id: null,
      mobile_cart_id: '',
      location_id: '',
      scheduled_start_at: defaultScheduleTime(),
      scheduled_end_at: '',
      status: 'planned',
    }))
  }

  const availableCarts = records.mobile_carts.filter((cart) => cart.status === 'in_service')
  const availableLocations = records.locations.filter((location) => location.status === 'active')
  const canPlanDeployment = availableCarts.length > 0 && availableLocations.length > 0

  return (
    <div className="manager-forms">
      <section className="panel panel-pad">
        <h2>Mobile-cart deployments</h2>
        <p className="small-text muted">Overlapping schedules are rejected by PostgreSQL. Active deployments must remain inside an active location's schedule.</p>
        {loading && <p className="small-text muted" role="status">Loading deployments…</p>}
        {error && <p className="form-error" role="alert">{error}</p>}
        {success && <p className="form-success" role="status">{success}</p>}
        <div className="manager-order-list">
          {records.deployments.map((deployment) => (
            <article className="manager-order-card" key={deployment.id}>
              <div className="manager-order-card-head">
                <div>
                  <strong>{deployment.asset_code} → {deployment.location_name}</strong>
                  <p className="small-text muted">
                    {localDateTime(deployment.scheduled_start_at)} – {localDateTime(deployment.scheduled_end_at)}
                  </p>
                </div>
                <span className={`pill ${deployment.status === 'active' ? 'green' : 'yellow'}`}>{deployment.status}</span>
              </div>
              {deployment.started_at && <p className="small-text muted">Started {localDateTime(deployment.started_at)}</p>}
              {deployment.closed_at && <p className="small-text muted">Closed {localDateTime(deployment.closed_at)}</p>}
              {deployment.cancelled_at && <p className="small-text muted">Cancelled {localDateTime(deployment.cancelled_at)}</p>}
              <div className="manager-order-actions">
                {deployment.status === 'planned' && (
                  <>
                    <button
                      className="button ghost small"
                      onClick={() => setForm({
                        id: deployment.id,
                        mobile_cart_id: String(deployment.mobile_cart_id),
                        location_id: String(deployment.location_id),
                        scheduled_start_at: manilaDateTime(deployment.scheduled_start_at),
                        scheduled_end_at: manilaDateTime(deployment.scheduled_end_at),
                        status: deployment.status,
                      })}
                      type="button"
                    >
                      Edit schedule
                    </button>
                    <button
                      className="button small"
                      disabled={busy}
                      onClick={() => run(
                        () => api.post(`/manager/deployments/${deployment.id}/activate`),
                        'Deployment activated.',
                      )}
                      type="button"
                    >
                      Activate
                    </button>
                    <button
                      className="button ghost small"
                      disabled={busy}
                      onClick={() => run(
                        () => api.post(`/manager/deployments/${deployment.id}/cancel`),
                        'Deployment cancelled.',
                      )}
                      type="button"
                    >
                      Cancel deployment
                    </button>
                  </>
                )}
                {deployment.status === 'active' && (
                  <>
                    <button
                      className="button ghost small"
                      onClick={() => setForm({
                        id: deployment.id,
                        mobile_cart_id: String(deployment.mobile_cart_id),
                        location_id: String(deployment.location_id),
                        scheduled_start_at: manilaDateTime(deployment.scheduled_start_at),
                        scheduled_end_at: manilaDateTime(deployment.scheduled_end_at),
                        status: deployment.status,
                      })}
                      type="button"
                    >
                      Extend schedule
                    </button>
                    <button
                      className="button ghost small"
                      disabled={busy}
                      onClick={() => run(
                        () => api.post(`/manager/deployments/${deployment.id}/close`),
                        'Deployment closed.',
                      )}
                      type="button"
                    >
                      Close deployment
                    </button>
                  </>
                )}
              </div>
            </article>
          ))}
          {!records.deployments.length && <p className="muted">No cart deployments have been scheduled.</p>}
        </div>
      </section>

      <section className="panel panel-pad">
        <h2>{form.id ? (form.status === 'active' ? 'Extend active deployment' : 'Edit planned deployment') : 'Plan deployment'}</h2>
        {!form.id && !loading && availableCarts.length === 0 && (
          <p className="form-error" role="alert">Create an in-service mobile cart first. A deployment cannot be planned without a cart.</p>
        )}
        <form className="manager-form" onSubmit={save}>
          <div className="manager-form-grid">
            {!form.id && <>
              <label>
                Mobile cart
                <select className="select" onChange={(event) => setForm((current) => ({ ...current, mobile_cart_id: event.target.value }))} required value={form.mobile_cart_id}>
                  <option value="">Select an in-service cart</option>
                  {availableCarts.map((cart) => <option key={cart.id} value={cart.id}>{cart.asset_code}</option>)}
                </select>
              </label>
              <label>
                Active location
                <select className="select" onChange={(event) => setForm((current) => ({ ...current, location_id: event.target.value }))} required value={form.location_id}>
                  <option value="">Select an active location</option>
                  {availableLocations.map((location) => <option key={location.id} value={location.id}>{location.name}</option>)}
                </select>
              </label>
            </>}
            {form.status !== 'active' && (
              <label>
                Scheduled start (Asia/Manila)
                <input className="input" onChange={(event) => setForm((current) => ({ ...current, scheduled_start_at: event.target.value }))} required type="datetime-local" value={form.scheduled_start_at} />
              </label>
            )}
            <label>
              {form.status === 'active' ? 'New scheduled end (Asia/Manila)' : 'Scheduled end (Asia/Manila)'}
              <input className="input" onChange={(event) => setForm((current) => ({ ...current, scheduled_end_at: event.target.value }))} required type="datetime-local" value={form.scheduled_end_at} />
            </label>
          </div>
          {form.status === 'active' && <p className="small-text muted">The deployment start is fixed; the new end must extend the current schedule.</p>}
          <div className="manager-action-buttons">
            <button className="button" disabled={busy || (!form.id && !canPlanDeployment)} type="submit">{busy ? 'Saving…' : form.id ? 'Save schedule' : 'Create deployment'}</button>
            {form.id && <button className="button ghost" onClick={() => setForm({ ...form, id: null, status: 'planned' })} type="button">Cancel edit</button>}
          </div>
        </form>
      </section>
    </div>
  )
}
