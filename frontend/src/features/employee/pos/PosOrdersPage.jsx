import { useCallback, useEffect, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, localDateTime, peso, statusLabels } from './posHelpers.js'

const nextStatus = {
  confirmed: 'preparing',
  preparing: 'ready',
  ready: 'completed',
}

export default function PosOrdersPage() {
  const [orders, setOrders] = useState([])
  const [cancelOrderId, setCancelOrderId] = useState(null)
  const [cancelReason, setCancelReason] = useState('')
  const [busyOrderId, setBusyOrderId] = useState(null)
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(true)

  const loadOrders = useCallback(async () => {
    const { data } = await api.get('/pos/orders')
    setOrders(data.orders.data)
  }, [])

  useEffect(() => {
    let active = true
    api.get('/pos/orders')
      .then(({ data }) => {
        if (active) setOrders(data.orders.data)
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'POS orders could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => { active = false }
  }, [])

  const updateStatus = async (order, status) => {
    setBusyOrderId(order.id)
    setError('')
    try {
      await api.patch(`/orders/${order.id}/status`, { status })
      await loadOrders()
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The order status could not be updated.'))
    } finally {
      setBusyOrderId(null)
    }
  }

  const cancelPendingGcash = async (event, order) => {
    event.preventDefault()
    if (!cancelReason.trim()) {
      setError('Enter a cancellation reason.')
      return
    }
    setBusyOrderId(order.id)
    setError('')
    try {
      await api.post(`/pos/orders/${order.id}/cancel-payment`, { reason: cancelReason.trim() })
      setCancelOrderId(null)
      setCancelReason('')
      await loadOrders()
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The pending GCash order could not be cancelled.'))
    } finally {
      setBusyOrderId(null)
    }
  }

  if (loading) {
    return <section className="panel panel-pad"><p role="status">Loading POS orders…</p></section>
  }

  const visibleOrders = orders.filter((order) => !['cancelled', 'expired'].includes(order.status))

  return (
    <section className="panel panel-pad">
      <div className="row pos-panel-heading">
        <div>
          <h2>POS order queue</h2>
          <p className="small-text muted">Preparation, handoff, and pending GCash orders for your authorized locations.</p>
        </div>
        <button className="button ghost small" onClick={() => loadOrders().catch((requestError) => setError(apiErrorMessage(requestError, 'Orders could not be refreshed.')))} type="button">Refresh</button>
      </div>
      {error && <p className="form-error" role="alert">{error}</p>}
      {!visibleOrders.length && <p className="muted">There are no active POS orders.</p>}
      <div className="pos-order-list">
        {visibleOrders.map((order) => {
          const followingStatus = nextStatus[order.status]
          const isPendingGcash = order.status === 'pending_payment'
            && order.payment?.method === 'gcash'
            && ['pending_verification', 'rejected'].includes(order.payment_status)
          return (
            <article className="pos-order-card" key={order.id}>
              <div className="row pos-order-card-heading">
                <div>
                  <strong>{order.order_number}</strong>
                  <p className="small-text muted">{localDateTime(order.submitted_at)}</p>
                </div>
                <span className={`pill ${order.status === 'completed' ? 'green' : order.status === 'pending_payment' ? 'yellow' : 'red'}`}>
                  {statusLabels[order.status] ?? order.status}
                </span>
              </div>
              <div className="pos-order-meta">
                <span>{order.customer_profile?.full_name ?? 'Walk-in customer'}</span>
                <span>{order.assigned_location?.name ?? order.assigned_mobile_cart?.asset_code}</span>
                <strong>{peso.format(Number(order.final_total_snapshot))}</strong>
              </div>
              <ul className="pos-order-items">
                {order.items.map((item) => (
                  <li key={item.id}>
                    <span>{item.quantity} × {item.product_name_snapshot}</span>
                    <span>{peso.format(Number(item.line_total_snapshot))}</span>
                  </li>
                ))}
              </ul>
              <p className="small-text muted">
                Payment: {order.payment?.method?.toUpperCase() ?? '—'} · {String(order.payment_status).replaceAll('_', ' ')}
              </p>
              {order.payment?.attempts?.map((attempt) => (
                <p className="small-text muted" key={attempt.id}>
                  GCash {attempt.gcash_reference}: {String(attempt.status).replaceAll('_', ' ')}
                </p>
              ))}
              <div className="pos-order-actions">
                {followingStatus && (
                  <button
                    className="button small"
                    disabled={busyOrderId === order.id}
                    onClick={() => updateStatus(order, followingStatus)}
                    type="button"
                  >
                    {busyOrderId === order.id ? 'Saving…' : `Mark ${statusLabels[followingStatus].toLowerCase()}`}
                  </button>
                )}
                {isPendingGcash && (
                  <button
                    className="button ghost small"
                    onClick={() => {
                      setCancelOrderId(cancelOrderId === order.id ? null : order.id)
                      setCancelReason('')
                    }}
                    type="button"
                  >
                    Cancel unapproved GCash
                  </button>
                )}
                {order.status === 'completed' && order.payment_status === 'paid' && (
                  <a className="button ghost small" href={`/api/orders/${order.id}/receipt`} rel="noreferrer" target="_blank">
                    Download receipt
                  </a>
                )}
              </div>
              {cancelOrderId === order.id && (
                <form className="pos-cancel-form" onSubmit={(event) => cancelPendingGcash(event, order)}>
                  <label className="small-text" htmlFor={`pos-cancel-reason-${order.id}`}>Cancellation reason</label>
                  <textarea
                    className="textarea"
                    id={`pos-cancel-reason-${order.id}`}
                    maxLength={2000}
                    onChange={(event) => setCancelReason(event.target.value)}
                    required
                    value={cancelReason}
                  />
                  <button className="button ghost small" disabled={busyOrderId === order.id} type="submit">Confirm cancellation</button>
                </form>
              )}
            </article>
          )
        })}
      </div>
    </section>
  )
}
