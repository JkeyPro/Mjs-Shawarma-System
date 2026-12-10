import { useEffect, useState } from 'react'
import {
  ArrowLeftRight,
  ChartNoAxesCombined,
  CircleCheck,
  CreditCard,
  MapPin,
  Package,
  Settings,
  Truck,
  UtensilsCrossed,
  Users,
} from 'lucide-react'
import { api, isRequestCancelled } from '../../../api/client.js'
import { apiErrorMessage } from '../pos/posHelpers.js'

const attentionQueues = [
  { key: 'pending', label: 'Pending GCash review', page: 'orders', icon: CreditCard },
  { key: 'delivery', label: 'Failed deliveries', page: 'orders', icon: Truck },
  { key: 'confirmed', label: 'Confirmed orders', page: 'orders', icon: CircleCheck },
  { key: 'refunds', label: 'Refund requests', page: 'refunds', icon: ArrowLeftRight },
]

const managerTools = [
  ['products', 'Products and recipes', UtensilsCrossed],
  ['inventory', 'Inventory balances', Package],
  ['deployments', 'Cart deployments', Truck],
  ['staff', 'Staff assignments', Users],
  ['zones', 'Delivery coverage', MapPin],
  ['analytics', 'Reports and analytics', ChartNoAxesCombined],
  ['settings', 'Checkout settings', Settings],
]

export default function ManagerOverviewPage({ onNavigate }) {
  const [counts, setCounts] = useState({})
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  useEffect(() => {
    let active = true
    const controller = new AbortController()
    api.get('/manager/overview', { signal: controller.signal })
      .then(({ data }) => {
        if (active) setCounts(data.counts)
      })
      .catch((requestError) => {
        if (active && !isRequestCancelled(requestError)) {
          setError(apiErrorMessage(requestError, 'Manager operations could not be loaded.'))
        }
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => {
      active = false
      controller.abort()
    }
  }, [])

  return (
    <div className="manager-grid">
      <section className="panel panel-pad">
        <h2>Operational attention</h2>
        <p className="small-text muted">Current queue counts, not sales analytics or reports.</p>
        {error && <p className="form-error" role="alert">{error}</p>}
        <div className="manager-attention-list">
          {attentionQueues.map((queue) => {
            const Icon = queue.icon
            return (
              <button
                className="manager-attention-item"
                key={queue.key}
                onClick={() => onNavigate(queue.page)}
                type="button"
              >
                <span className="manager-attention-label"><Icon aria-hidden="true" size={22} strokeWidth={1.9} />{queue.label}</span>
                <strong>
                  {loading ? <span role="status">…</span> : error ? '—' : (counts[queue.key] ?? 0)}
                </strong>
              </button>
            )
          })}
        </div>
      </section>
      <section className="panel panel-pad">
        <h2>Manager tools</h2>
        <p className="small-text muted">Open an operational workspace.</p>
        <div className="manager-order-actions">
          {managerTools.map(([page, label, Icon]) => (
            <button className="button ghost small" key={page} onClick={() => onNavigate(page)} type="button">
              <Icon aria-hidden="true" size={17} strokeWidth={1.9} />{label}
            </button>
          ))}
        </div>
      </section>
    </div>
  )
}
