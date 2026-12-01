import { useEffect, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage } from '../pos/posHelpers.js'

const attentionQueues = [
  { key: 'pending', label: 'Pending GCash review', endpoint: '/manager/orders?payment_status=pending_verification', page: 'orders' },
  { key: 'delivery', label: 'Failed deliveries', endpoint: '/manager/orders?status=delivery_failed', page: 'orders' },
  { key: 'confirmed', label: 'Confirmed orders', endpoint: '/manager/orders?status=confirmed', page: 'orders' },
  { key: 'refunds', label: 'Refund requests', endpoint: '/manager/refunds?status=requested', page: 'refunds' },
]

export default function ManagerOverviewPage({ onNavigate }) {
  const [counts, setCounts] = useState({})
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  useEffect(() => {
    let active = true
    Promise.all(attentionQueues.map(({ endpoint }) => api.get(endpoint)))
      .then((responses) => {
        if (!active) return
        setCounts(Object.fromEntries(responses.map((response, index) => [
          attentionQueues[index].key,
          response.data.orders?.total ?? response.data.refunds?.total ?? 0,
        ])))
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Manager operations could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => { active = false }
  }, [])

  return (
    <div className="manager-grid">
      <section className="panel panel-pad">
        <h2>Operational attention</h2>
        <p className="small-text muted">Current queue counts, not sales analytics or reports.</p>
        {error && <p className="form-error" role="alert">{error}</p>}
        {loading ? <p role="status">Loading operational queues…</p> : (
          <div className="manager-attention-list">
            {attentionQueues.map((queue) => (
              <button
                className="manager-attention-item"
                key={queue.key}
                onClick={() => onNavigate(queue.page)}
                type="button"
              >
                <span>{queue.label}</span>
                <strong>{counts[queue.key] ?? 0}</strong>
              </button>
            ))}
          </div>
        )}
      </section>
      <section className="panel panel-pad">
        <h2>Manager tools</h2>
        <p className="small-text muted">Open an operational workspace.</p>
        <div className="manager-order-actions">
          {[
            ['locations', 'Locations and carts'],
            ['deployments', 'Cart deployments'],
            ['inventory', 'Inventory balances'],
            ['staff', 'Staff assignments'],
            ['zones', 'Delivery coverage'],
            ['promotions', 'Promotions'],
            ['analytics', 'Reports and analytics'],
            ['settings', 'Checkout settings'],
          ].map(([page, label]) => (
            <button className="button ghost small" key={page} onClick={() => onNavigate(page)} type="button">
              {label}
            </button>
          ))}
        </div>
      </section>
    </div>
  )
}
