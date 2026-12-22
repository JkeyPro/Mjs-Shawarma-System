import { useEffect, useState } from 'react'
import {
  ChartNoAxesCombined,
  CircleCheck,
  UtensilsCrossed,
} from 'lucide-react'
import { api, isRequestCancelled } from '../../../api/client.js'
import { apiErrorMessage, peso } from '../pos/posHelpers.js'

const attentionQueues = [
  { key: 'reports', label: 'Reports', page: 'analytics', icon: ChartNoAxesCombined },
  { key: 'products', label: 'Products & recipe', page: 'products', icon: UtensilsCrossed },
  { key: 'confirmed', label: 'Confirmed orders', page: 'orders', icon: CircleCheck },
]

function manilaToday() {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date())
}

export default function ManagerOverviewPage({ onNavigate }) {
  const today = manilaToday()
  const [counts, setCounts] = useState({})
  const [summary, setSummary] = useState(null)
  const [carts, setCarts] = useState([])
  const [selectedCartId, setSelectedCartId] = useState('')
  const [period, setPeriod] = useState('today')
  const [month, setMonth] = useState(today.slice(0, 7))
  const [year, setYear] = useState(today.slice(0, 4))
  const [from, setFrom] = useState(today)
  const [to, setTo] = useState(today)
  const [appliedFilters, setAppliedFilters] = useState({ period: 'today' })
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  useEffect(() => {
    let active = true
    const controller = new AbortController()
    const loadOverview = () => Promise.all([
      api.get('/manager/overview', { params: { ...appliedFilters, ...(selectedCartId ? { mobile_cart_id: selectedCartId } : {}) }, signal: controller.signal }),
      api.get('/manager/locations', { params: { include_deployments: false }, signal: controller.signal }),
    ])
      .then(([overviewResponse, locationsResponse]) => {
        if (!active) return
        setCounts(overviewResponse.data.counts)
        setSummary(overviewResponse.data.summary)
        setCarts(locationsResponse.data.mobile_carts ?? [])
        setError('')
      })
      .catch((requestError) => {
        if (active && !isRequestCancelled(requestError)) setError(apiErrorMessage(requestError, 'Manager operations could not be loaded.'))
      })
      .finally(() => { if (active) setLoading(false) })
    loadOverview()
    const refreshTimer = window.setInterval(loadOverview, 15_000)
    return () => { active = false; controller.abort(); window.clearInterval(refreshTimer) }
  }, [appliedFilters, selectedCartId])

  const selectedCart = carts.find((cart) => String(cart.id) === selectedCartId)
  const applyFilters = (event) => {
    event.preventDefault()
    if (period === 'custom' && from > to) return
    setLoading(true)
    setError('')
    setAppliedFilters({ period, ...(period === 'monthly' ? { month } : {}), ...(period === 'yearly' ? { year } : {}), ...(period === 'custom' ? { from, to } : {}) })
  }

  return (
    <div className="manager-grid">
      <section className="panel panel-pad">
        <h2>Manager tools</h2>
        <p className="small-text muted">Open an operational workspace.</p>
        {error && <p className="form-error" role="alert">{error}</p>}
        <div className="manager-attention-list">
          {attentionQueues.map((queue) => {
            const Icon = queue.icon
            return <button className="manager-attention-item" key={queue.key} onClick={() => onNavigate(queue.page)} type="button"><span className="manager-attention-label"><Icon aria-hidden="true" size={22} strokeWidth={1.9} />{queue.label}</span><strong>{loading ? <span role="status">...</span> : error ? '-' : (counts[queue.key] ?? 0)}</strong></button>
          })}
        </div>
      </section>

      <section className="panel panel-pad manager-overview-sales">
        <div className="row manager-page-head"><div><h2>Sales Analytics &amp; Revenue Trends</h2><p className="small-text muted">Completed and paid orders for all carts or one selected cart.</p></div><label className="manager-overview-cart-filter">Cart<select className="select" onChange={(event) => setSelectedCartId(event.target.value)} value={selectedCartId}><option value="">All carts</option>{carts.map((cart) => <option key={cart.id} value={cart.id}>{cart.asset_code} - {cart.name ?? 'Unnamed cart'}</option>)}</select></label></div>

        <form className="manager-order-filters manager-overview-date-filter" onSubmit={applyFilters}>
          <label>Period<select className="select" onChange={(event) => setPeriod(event.target.value)} value={period}><option value="today">Today</option><option value="week">This Week</option><option value="month">This Month</option><option value="monthly">Monthly</option><option value="yearly">Yearly</option><option value="custom">Custom Date Range</option></select></label>
          {period === 'monthly' && <label>Month<input className="input" onChange={(event) => setMonth(event.target.value)} type="month" value={month} /></label>}
          {period === 'yearly' && <label>Year<input className="input" max="2100" min="2000" onChange={(event) => setYear(event.target.value)} type="number" value={year} /></label>}
          {period === 'custom' && <><label>From<input className="input" onChange={(event) => setFrom(event.target.value)} required type="date" value={from} /></label><label>To<input className="input" onChange={(event) => setTo(event.target.value)} required type="date" value={to} /></label></>}
          <button className="button small" disabled={loading || (period === 'custom' && from > to)} type="submit">Apply filters</button>
        </form>
        {period === 'custom' && from > to && <p className="form-error" role="alert">The end date must be on or after the start date.</p>}

        <div className="manager-grid manager-overview-summary-cards manager-analytics-summary-cards">
          <SummaryCard label="Total revenue" value={summary ? peso.format(Number(summary.total_sales_php)) : '...'} detail={summary?.period_label ?? 'Selected period'} loading={loading} />
          <SummaryCard label="Total orders" value={summary?.total_orders ?? '...'} detail="Completed paid orders" loading={loading} />
          <SummaryCard label="Average order value" value={summary ? peso.format(Number(summary.average_order_php)) : '...'} detail="Revenue / orders" loading={loading} />
          <SummaryCard label="Highest sales period" value={summary ? peso.format(Number(summary.highest_sales_php)) : '...'} detail={summary?.highest_sales_bucket ?? 'No sales yet'} loading={loading} />
          <SummaryCard label="Revenue growth" value={summary?.revenue_growth_percent === null || !summary ? '...' : `${Number(summary.revenue_growth_percent) >= 0 ? '+' : ''}${summary.revenue_growth_percent}%`} detail="Compared with previous period" loading={loading} />
        </div>

        <div className="manager-overview-sales-chart"><div className="row"><div><h3>Revenue trend</h3><p className="manager-sales-subtitle">PHILIPPINE PESO (PHP)</p></div><span className="small-text muted">{selectedCart ? selectedCart.asset_code : 'All carts'} · {summary?.grouping ?? 'period'} view</span></div>{summary && <SalesLineGraph rows={summary.sales_by_period ?? []} grouping={summary.grouping} />}</div>
      </section>

    </div>
  )
}

function SummaryCard({ label, value, detail, loading }) {
  return <article className="panel panel-pad"><p className="small-text muted">{label}</p><strong className="manager-report-total">{loading ? '...' : value}</strong><p className="small-text muted">{detail}</p></article>
}

function SalesLineGraph({ rows, grouping }) {
  if (!rows.length) return <p className="muted">No completed paid sales are available for this selection.</p>
  const width = 720
  const height = 300
  const padding = { top: 20, right: 24, bottom: 48, left: 74 }
  const values = rows.map((row) => Number(row.total_sales_php) || 0)
  const maximum = Math.max(...values, 1)
  const chartMaximum = Math.max(5, Math.ceil(maximum / 5) * 5)
  const tickCount = 5
  const plotWidth = width - padding.left - padding.right
  const plotHeight = height - padding.top - padding.bottom
  const points = rows.map((row, index) => ({ x: padding.left + (rows.length === 1 ? plotWidth / 2 : (index / (rows.length - 1)) * plotWidth), y: padding.top + plotHeight - (values[index] / chartMaximum) * plotHeight, row }))
  const labelStep = rows.length > 12 ? Math.ceil(rows.length / 12) : 1
  const highest = Math.max(...values, 0)
  const currentIndex = grouping === 'hour' ? rows.length - 1 : -1
  const linePoints = points.map((point) => `${point.x},${point.y}`).join(' ')
  const areaPoints = `${padding.left},${height - padding.bottom} ${linePoints} ${points.at(-1).x},${height - padding.bottom}`

  return <div className="manager-sales-chart-wrap"><svg aria-label="Sales analytics and revenue trends" className="manager-sales-chart" role="img" viewBox={`0 0 ${width} ${height}`}>
    <defs><linearGradient id="manager-sales-fill" x1="0" x2="0" y1="0" y2="1"><stop offset="0%" stopColor="#ed0808" stopOpacity=".2" /><stop offset="100%" stopColor="#ed0808" stopOpacity=".02" /></linearGradient></defs>
    {Array.from({ length: tickCount + 1 }, (_, index) => { const value = (chartMaximum / tickCount) * index; const y = height - padding.bottom - (value / chartMaximum) * plotHeight; return <g key={value}><line className="manager-sales-grid-line" x1={padding.left} x2={width - padding.right} y1={y} y2={y} /><text className="manager-sales-label manager-sales-y-label" textAnchor="end" x={padding.left - 12} y={y + 4}>{peso.format(value)}</text></g> })}
    <line className="manager-sales-axis" x1={padding.left} x2={padding.left} y1={padding.top} y2={height - padding.bottom} /><line className="manager-sales-axis" x1={padding.left} x2={width - padding.right} y1={height - padding.bottom} y2={height - padding.bottom} />
    <polygon className="manager-sales-area" fill="url(#manager-sales-fill)" points={areaPoints} /><polyline className="manager-sales-line" fill="none" points={linePoints} />
    {points.map(({ x, y, row }, index) => <g key={row.bucket}><title>{`${row.label}: ${peso.format(Number(row.total_sales_php))} · ${row.order_count} orders`}</title><circle className={`manager-sales-point${values[index] === highest && highest > 0 ? ' is-highest' : ''}${index === currentIndex ? ' is-current' : ''}`} cx={x} cy={y} r="5" /></g>)}
    {rows.map((row, index) => index % labelStep === 0 && <text className="manager-sales-label manager-sales-x-label" key={`label-${row.bucket}`} textAnchor="middle" x={points[index].x} y={height - 14}>{row.label}</text>)}
  </svg></div>
}
