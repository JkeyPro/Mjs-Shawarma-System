import { useEffect, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, peso } from '../pos/posHelpers.js'

function manilaToday() {
  return new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Manila',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).format(new Date())
}

function ReportTable({ rows, columns, emptyMessage }) {
  if (!rows?.length) return <p className="muted">{emptyMessage}</p>

  return (
    <div className="manager-report-table-wrap">
      <table className="manager-report-table">
        <thead>
          <tr>{columns.map(([key, label]) => <th key={key} scope="col">{label}</th>)}</tr>
        </thead>
        <tbody>
          {rows.map((row, index) => (
            <tr key={`${row.id ?? row.code_snapshot ?? row.transaction_type ?? row.current_status ?? row.outcome ?? index}-${index}`}>
              {columns.map(([key, , format]) => (
                <td key={key}>{format ? format(row[key], row) : (row[key] ?? '—')}</td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}

function ExportLinks({ report, range }) {
  const query = new URLSearchParams({
    report,
    from: range.from,
    to: range.to,
  })

  return (
    <div className="manager-order-actions">
      <a className="button ghost small" href={`/api/manager/reports/export?${query}&format=csv`}>CSV</a>
      <a className="button ghost small" href={`/api/manager/reports/export?${query}&format=pdf`}>PDF</a>
    </div>
  )
}

export default function ManagerAnalyticsPage() {
  const today = manilaToday()
  const [from, setFrom] = useState(`${today.slice(0, 7)}-01`)
  const [to, setTo] = useState(today)
  const [appliedRange, setAppliedRange] = useState({ from: `${today.slice(0, 7)}-01`, to: today })
  const [data, setData] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  useEffect(() => {
    let active = true
    const controller = new AbortController()
    api.get('/manager/reports', { params: appliedRange, signal: controller.signal })
      .then(({ data: response }) => {
        if (active) setData(response.reports)
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Reports could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })

    return () => {
      active = false
      controller.abort()
    }
  }, [appliedRange])

  const applyRange = (event) => {
    event.preventDefault()
    setLoading(true)
    setError('')
    setAppliedRange({ from, to })
  }

  const sales = data?.sales
  const orderRows = data?.orders.by_status_and_channel.map((row) => ({
    ...row,
    channel: row.channel.toUpperCase(),
  })) ?? []
  if (loading && !data) {
    return <section className="panel panel-pad"><p role="status">Loading Manager reports…</p></section>
  }

  return (
    <div className="manager-forms">
      <section className="panel panel-pad">
        <div className="row manager-page-head">
          <div>
            <h2>Manager reports</h2>
            <p className="small-text muted">
              Aggregated operational data for {appliedRange.from} to {appliedRange.to} (Asia/Manila).
              Values are based on saved server-side records.
            </p>
          </div>
          <span className="small-text muted" role="status">{loading ? 'Updating…' : 'Current data'}</span>
        </div>
        <form className="manager-order-filters" onSubmit={applyRange}>
          <label>
            From (Manila date)
            <input className="input" onChange={(event) => setFrom(event.target.value)} required type="date" value={from} />
          </label>
          <label>
            To (Manila date)
            <input className="input" onChange={(event) => setTo(event.target.value)} required type="date" value={to} />
          </label>
          <button className="button small" disabled={loading || from > to} type="submit">Apply date range</button>
        </form>
        {error && <p className="form-error" role="alert">{error}</p>}
        {from > to && <p className="form-error" role="alert">The end date must be on or after the start date.</p>}
      </section>

      {data && (
        <>
          <section className="manager-grid">
            <article className="panel panel-pad">
              <h3>Net completed paid sales</h3>
              <strong className="manager-report-total">
                {peso.format(Number(sales.net_completed_paid_amount_php))}
              </strong>
              <p className="small-text muted">
                {sales.gross_completed_paid_order_count} completed orders · gross
                {' '}{peso.format(Number(sales.gross_completed_paid_amount_php))}
                {' '}less actual refunds for those orders to date.
              </p>
              <ExportLinks range={appliedRange} report="sales" />
            </article>
            <article className="panel panel-pad">
              <h3>Orders submitted</h3>
              <strong className="manager-report-total">{data.orders.submitted_count}</strong>
              <p className="small-text muted">All current statuses, by original submission date.</p>
              <ExportLinks range={appliedRange} report="orders" />
            </article>
          </section>

          <section className="panel panel-pad">
            <div className="row manager-page-head">
              <div>
                <h3>Orders by status and channel</h3>
                <p className="small-text muted">Submitted during the selected range; status is current.</p>
              </div>
              <ExportLinks range={appliedRange} report="orders" />
            </div>
            <ReportTable
              columns={[
                ['order_status', 'Current status', (value) => value.replaceAll('_', ' ')],
                ['channel', 'Channel'],
                ['order_count', 'Orders'],
              ]}
              emptyMessage="No orders were submitted during this range."
              rows={orderRows}
            />
          </section>

          <section className="panel panel-pad">
            <div className="row manager-page-head">
              <div>
                <h3>Product performance</h3>
                <p className="small-text muted">
                  Top 10 by quantity. Completed, paid orders only; item values are before refunds.
                </p>
              </div>
              <ExportLinks range={appliedRange} report="products" />
            </div>
            <ReportTable
              columns={[
                ['product_name_snapshot', 'Product'],
                ['completed_order_count', 'Orders'],
                ['quantity_sold', 'Quantity'],
                ['gross_item_amount_php', 'Gross item value', (value) => peso.format(Number(value))],
              ]}
              emptyMessage="No completed paid product sales were recorded during this range."
              rows={data.products}
            />
          </section>

          <section className="panel panel-pad">
            <div className="manager-page-head">
              <div>
                <h3>Stock status by branch and cart</h3>
                <p className="small-text muted">Current available stock after reservations. Low means 5 or fewer units; out of stock means none available.</p>
              </div>
            </div>
            <ReportTable
              columns={[
                ['inventory_owner', 'Branch / mobile cart'],
                ['ingredient_code', 'Ingredient code'],
                ['ingredient_name', 'Ingredient'],
                ['available_quantity', 'Available', (value, row) => `${Number(value).toLocaleString()} ${row.unit}`],
                ['stock_status', 'Status', (value) => <span className={`pill ${value === 'normal' ? 'green' : value === 'low' ? 'yellow' : 'red'}`}>{value === 'out_of_stock' ? 'Out of stock' : value === 'low' ? 'Low' : 'Normal'}</span>],
              ]}
              emptyMessage="No active ingredients or inventory accounts are available."
              rows={data.stock_status}
            />
          </section>

        </>
      )}
    </div>
  )
}
