import { useCallback, useEffect, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, localDateTime, statusLabels } from '../pos/posHelpers.js'

const nextStatus = {
  confirmed: 'preparing',
  preparing: 'ready',
}

export default function KitchenOrdersPage() {
  const [orders, setOrders] = useState([])
  const [loading, setLoading] = useState(true)
  const [busyOrderId, setBusyOrderId] = useState(null)
  const [error, setError] = useState('')

  const loadOrders = useCallback(async () => {
    const { data } = await api.get('/kitchen/orders')
    setOrders(data.orders)
  }, [])

  useEffect(() => {
    let active = true
    api.get('/kitchen/orders')
      .then(({ data }) => {
        if (active) setOrders(data.orders)
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Kitchen orders could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => { active = false }
  }, [])

  const updateStatus = async (order) => {
    const status = nextStatus[order.status]
    if (!status) return
    setBusyOrderId(order.id)
    setError('')
    try {
      await api.patch(`/orders/${order.id}/status`, { status })
      await loadOrders()
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The preparation status could not be updated.'))
    } finally {
      setBusyOrderId(null)
    }
  }

  if (loading) {
    return <section className="panel panel-pad"><p role="status">Loading kitchen queue…</p></section>
  }

  return (
    <section className="panel panel-pad">
      <div className="row pos-panel-heading">
        <div>
          <h2>Preparation queue</h2>
          <p className="small-text muted">Orders for locations assigned to your Kitchen Staff account.</p>
        </div>
        <button
          className="button ghost small"
          onClick={() => loadOrders().catch((requestError) => setError(apiErrorMessage(requestError, 'Orders could not be refreshed.')))}
          type="button"
        >
          Refresh
        </button>
      </div>
      {error && <p className="form-error" role="alert">{error}</p>}
      {!orders.length && <p className="muted">No orders are waiting for preparation.</p>}
      <div className="pos-order-list">
        {orders.map((order) => (
          <article className="pos-order-card" key={order.id}>
            <div className="row pos-order-card-heading">
              <div>
                <strong>{order.order_number}</strong>
                <p className="small-text muted">{localDateTime(order.submitted_at)}</p>
              </div>
              <span className="pill yellow">{statusLabels[order.status] ?? order.status}</span>
            </div>
            <p className="small-text muted">
              {order.location_name}
              {order.mobile_cart_code ? ` · Mobile cart ${order.mobile_cart_code}` : ''}
            </p>
            <ul className="pos-order-items">
              {order.items.map((item, index) => (
                <li key={`${order.id}-${index}`}>
                  <span>{item.quantity} × {item.product_name}</span>
                </li>
              ))}
            </ul>
            <button
              className="button small"
              disabled={busyOrderId === order.id}
              onClick={() => updateStatus(order)}
              type="button"
            >
              {busyOrderId === order.id ? 'Saving…' : `Mark ${statusLabels[nextStatus[order.status]]?.toLowerCase()}`}
            </button>
          </article>
        ))}
      </div>
    </section>
  )
}
