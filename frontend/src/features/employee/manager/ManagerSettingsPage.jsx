import { useCallback, useEffect, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage } from '../pos/posHelpers.js'

const initialSettings = {
  minimum_order_enabled: false,
  minimum_order_amount: '0.00',
  gcash_payment_deadline_minutes: '',
  gcash_display_name: '',
  gcash_mobile_number: '',
}

export default function ManagerSettingsPage() {
  const [settings, setSettings] = useState(initialSettings)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')

  const loadSettings = useCallback(async () => {
    const { data } = await api.get('/manager/settings')
    setSettings({ ...initialSettings, ...data })
  }, [])

  useEffect(() => {
    let active = true
    const controller = new AbortController()
    api.get('/manager/settings', { signal: controller.signal })
      .then(({ data }) => {
        if (active) setSettings({ ...initialSettings, ...data })
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Settings could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => {
      active = false
      controller.abort()
    }
  }, [])

  const save = async (event, endpoint, payload, confirmation) => {
    event.preventDefault()
    setBusy(true)
    setError('')
    setSuccess('')
    try {
      await api.put(endpoint, payload)
      await loadSettings()
      setSuccess(confirmation)
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The settings could not be saved.'))
    } finally {
      setBusy(false)
    }
  }

  if (loading) {
    return <section className="panel panel-pad"><p role="status">Loading settings…</p></section>
  }

  return (
    <div className="manager-forms">
      <section className="panel panel-pad">
        <h2>Checkout minimum order</h2>
        <p className="small-text muted">
          Applies to the food subtotal before delivery fees.
        </p>
        <form
          className="manager-form"
          onSubmit={(event) => save(
            event,
            '/manager/settings/minimum-order',
            {
              enabled: settings.minimum_order_enabled,
              amount: settings.minimum_order_amount,
            },
            'Minimum order settings saved.',
          )}
        >
          <label className="address-choice">
            <input
              checked={settings.minimum_order_enabled}
              onChange={(event) => setSettings((current) => ({
                ...current,
                minimum_order_enabled: event.target.checked,
              }))}
              type="checkbox"
            />
            <span>Require customers to meet a minimum food subtotal</span>
          </label>
          <label>
            Minimum amount (PHP)
            <input
              className="input"
              min="0"
              onChange={(event) => setSettings((current) => ({
                ...current,
                minimum_order_amount: event.target.value,
              }))}
              required
              step="0.01"
              type="number"
              value={settings.minimum_order_amount}
            />
          </label>
          <button className="button" disabled={busy} type="submit">Save minimum order</button>
        </form>
      </section>

      <section className="panel panel-pad">
        <h2>Manual GCash instructions</h2>
        <p className="small-text muted">These details are shown to customers for manual payment.</p>
        <form
          className="manager-form"
          onSubmit={(event) => save(
            event,
            '/manager/settings/gcash-instructions',
            {
              display_name: settings.gcash_display_name,
              mobile_number: settings.gcash_mobile_number,
            },
            'GCash instructions saved.',
          )}
        >
          <label>
            Account display name
            <input
              className="input"
              maxLength={150}
              onChange={(event) => setSettings((current) => ({
                ...current,
                gcash_display_name: event.target.value,
              }))}
              required
              value={settings.gcash_display_name}
            />
          </label>
          <label>
            GCash mobile number
            <input
              className="input"
              maxLength={32}
              onChange={(event) => setSettings((current) => ({
                ...current,
                gcash_mobile_number: event.target.value,
              }))}
              required
              value={settings.gcash_mobile_number}
            />
          </label>
          <button className="button" disabled={busy} type="submit">Save GCash instructions</button>
        </form>
      </section>

      <section className="panel panel-pad">
        <h2>GCash payment deadline</h2>
        <p className="small-text muted">The deadline is snapshotted when an order is submitted.</p>
        <form
          className="manager-form"
          onSubmit={(event) => save(
            event,
            '/manager/settings/gcash-deadline',
            { minutes: Number(settings.gcash_payment_deadline_minutes) },
            'GCash payment deadline saved.',
          )}
        >
          <label>
            Minutes to submit payment
            <input
              className="input"
              min="1"
              onChange={(event) => setSettings((current) => ({
                ...current,
                gcash_payment_deadline_minutes: event.target.value,
              }))}
              required
              step="1"
              type="number"
              value={settings.gcash_payment_deadline_minutes}
            />
          </label>
          <button className="button" disabled={busy} type="submit">Save payment deadline</button>
        </form>
      </section>

      {error && <p className="form-error" role="alert">{error}</p>}
      {success && <p className="form-success" role="status">{success}</p>}
    </div>
  )
}
