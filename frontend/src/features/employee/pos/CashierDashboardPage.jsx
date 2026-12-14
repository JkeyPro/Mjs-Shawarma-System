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
  const maxValue = Math.max(1, ...series.flatMap((day) => [day.total, day.completed]))
  const points = series.map((day, index) => ({
    x: series.length === 1 ? 50 : 8 + (index * 84) / (series.length - 1),
    totalY: 92 - (day.total / maxValue) * 76,
    completedY: 92 - (day.completed / maxValue) * 76,
  }))
  const totalLine = points.map(({ x, totalY }) => `${x},${totalY}`).join(' ')
  const completedLine = points.map(({ x, completedY }) => `${x},${completedY}`).join(' ')

  if (!dashboard && !error) return <section className="panel panel-pad"><p role="status">Loading cashier dashboard...</p></section>

  return (
    <div className="cashier-dashboard">
      {error && <p className="form-error" role="alert">{error}</p>}
      <div className="dashboard-stats">
        <StatCard label="Total orders" value={dashboard?.total_orders ?? 0} />
        <StatCard label="Completed orders" value={dashboard?.completed_orders ?? 0} />
        <StatCard label="Active orders" value={dashboard?.active_orders ?? 0} />
      </div>
      <section className="panel panel-pad cashier-chart-card">
        <div className="row pos-panel-heading">
          <div><h2>Order activity</h2><p className="small-text muted">Last 7 days</p></div>
          <div className="chart-legend"><span><i className="chart-dot total" />Total</span><span><i className="chart-dot completed" />Completed</span></div>
        </div>
        <div className="cashier-line-chart">
          <svg aria-label="Order activity line graph for the last seven days" role="img" viewBox="0 0 100 100" preserveAspectRatio="none">
            <line className="chart-grid-line" x1="8" y1="92" x2="92" y2="92" />
            <line className="chart-grid-line" x1="8" y1="54" x2="92" y2="54" />
            <line className="chart-grid-line" x1="8" y1="16" x2="92" y2="16" />
            <polyline className="chart-line total" points={totalLine} />
            <polyline className="chart-line completed" points={completedLine} />
          </svg>
          <div className="chart-labels">{series.map((day) => <span key={day.date}>{day.label}</span>)}</div>
        </div>
        {!series.length && <p className="muted">No order activity yet.</p>}
      </section>
      <p className="small-text muted">Totals show orders created by your cashier account.</p>
    </div>
  )
}

function StatCard({ label, value }) {
  return <section className="panel panel-pad cashier-stat-card"><span className="small-text muted">{label}</span><strong>{Number(value).toLocaleString('en-PH')}</strong><small>Orders</small></section>
}
