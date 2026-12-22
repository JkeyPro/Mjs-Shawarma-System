import { useEffect, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage } from './posHelpers.js'

export default function CashierDashboardPage() {
  const [dashboard, setDashboard] = useState(null)
  const [error, setError] = useState('')

  useEffect(() => {
    let active = true
    const loadDashboard = () => api.get('/pos/dashboard')
      .then(({ data }) => { if (active) setDashboard(data.dashboard) })
      .catch((requestError) => { if (active) setError(apiErrorMessage(requestError, 'Cashier dashboard could not be loaded.')) })

    loadDashboard()
    const timer = window.setInterval(loadDashboard, 15_000)
    return () => { active = false; window.clearInterval(timer) }
  }, [])

  const series = dashboard?.series ?? []
  const maxValue = Math.max(1, ...series.map((hour) => Number(hour.sales_php) || 0))
  const points = series.map((day, index) => ({
    x: series.length === 1 ? 50 : 8 + (index * 84) / (series.length - 1),
    y: 92 - ((Number(day.sales_php) || 0) / maxValue) * 76,
    hour: day.hour,
    day,
  }))
  const line = points.map(({ x, y }) => `${x},${y}`).join(' ')
  const area = points.length ? `8,92 ${line} ${points.at(-1).x},92` : ''
  const peak = Math.max(...series.map((hour) => Number(hour.sales_php) || 0), 0)
  const currentHour = series.length ? series.at(-1).hour : -1
  const formatPeso = (value) => `₱${Number(value || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`

  if (!dashboard && !error) return <section className="panel panel-pad"><p role="status">Loading cashier dashboard...</p></section>

  return (
    <div className="cashier-dashboard">
      {error && <p className="form-error" role="alert">{error}</p>}
      <div className="dashboard-stats">
        <StatCard label="Today&apos;s sales" value={formatPeso(dashboard?.total_sales_php)} suffix="Sales revenue today" />
        <StatCard label="Orders" value={dashboard?.completed_orders ?? 0} suffix="Completed paid orders" />
        <StatCard label="Average order" value={formatPeso(dashboard?.average_order_php)} suffix="Today&apos;s average" />
      </div>
      <section className="panel panel-pad cashier-chart-card">
        <div className="row pos-panel-heading">
          <div><h2>Today&apos;s Sales Trend</h2><p className="small-text muted">12:00 AM to now · resets at midnight (Asia/Manila)</p></div>
          <span className="cashier-live-badge">Live data</span>
        </div>
        <div className="cashier-line-chart">
          <svg aria-label="Today’s hourly sales trend" role="img" viewBox="0 0 100 100" preserveAspectRatio="none">
            <defs><linearGradient id="cashier-sales-fill" x1="0" x2="0" y1="0" y2="1"><stop offset="0%" stopColor="#ed0808" stopOpacity=".22" /><stop offset="100%" stopColor="#ed0808" stopOpacity=".02" /></linearGradient></defs>
            <line className="chart-grid-line" x1="8" y1="92" x2="92" y2="92" />
            <line className="chart-grid-line" x1="8" y1="54" x2="92" y2="54" />
            <line className="chart-grid-line" x1="8" y1="16" x2="92" y2="16" />
            {area && <polygon className="cashier-sales-area" fill="url(#cashier-sales-fill)" points={area} />}
            <polyline className="chart-line cashier-sales-line" points={line} />
            {points.map(({ x, y, hour, day }) => <g key={day.hour}><title>{`${day.label}: ${formatPeso(day.sales_php)} · ${day.orders} order${day.orders === 1 ? '' : 's'}`}</title><circle className={`cashier-sales-point${Number(day.sales_php) === peak && peak > 0 ? ' peak' : ''}${Number(hour) === Number(currentHour) ? ' current' : ''}`} cx={x} cy={y} r="2.2" /></g>)}
          </svg>
          <div className="chart-labels">{series.map((hour) => <span key={hour.hour}>{hour.label}</span>)}</div>
        </div>
        {!series.length && <p className="muted">No completed sales yet today.</p>}
      </section>
      <p className="small-text muted">Sales show completed paid orders created by your cashier account.</p>
    </div>
  )
}

function StatCard({ label, value, suffix }) {
  return <section className="panel panel-pad cashier-stat-card"><span className="small-text muted">{label}</span><strong>{value}</strong><small>{suffix}</small></section>
}
