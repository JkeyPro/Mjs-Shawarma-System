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
    api.get('/manager/reports', { params: appliedRange })
      .then(({ data: response }) => {
        if (active) setData(response.reports)
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Reports could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })

    return () => { active = false }
  }, [appliedRange])

  const applyRange = (event) => {
    event.preventDefault()
    setLoading(true)
    setError('')
    setData(null)
    setAppliedRange({ from, to })
  }

  const sales = data?.sales
  const orderRows = data?.orders.by_status_and_channel.map((row) => ({
    ...row,
    channel: row.channel.toUpperCase(),
  })) ?? []
  const refundRows = data?.refunds.requests_by_current_status.map((row) => ({
    ...row,
    measure: 'Requests',
    date_basis: 'requested_at',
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
              <h3>Refunds actually issued</h3>
              <strong className="manager-report-total">
                {peso.format(Number(sales.refunds_issued_amount_php))}
              </strong>
              <p className="small-text muted">
                {sales.refunds_issued_count} refunds · only funds recorded as sent in the selected date range.
              </p>
              <ExportLinks range={appliedRange} report="sales" />
            </article>
            <article className="panel panel-pad">
              <h3>Orders submitted</h3>
              <strong className="manager-report-total">{data.orders.submitted_count}</strong>
              <p className="small-text muted">All current statuses, by original submission date.</p>
              <ExportLinks range={appliedRange} report="orders" />
            </article>
            <article className="panel panel-pad">
              <h3>Delivery attempts</h3>
              <strong className="manager-report-total">{data.delivery.success_rate_percent}% success</strong>
              <p className="small-text muted">
                {data.delivery.successful_attempt_count} successful of {data.delivery.concluded_attempt_count} concluded attempts.
              </p>
              <ExportLinks range={appliedRange} report="delivery" />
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
                  Top 10 by quantity. Completed, paid orders only; item values are before order-level promotions and refunds.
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
            <div className="row manager-page-head">
              <div>
                <h3>Promotion performance</h3>
                <p className="small-text muted">
                  Top 10 by redemptions at successful checkout. Usage stays counted if an order is later cancelled or expires.
                </p>
              </div>
              <ExportLinks range={appliedRange} report="promotions" />
            </div>
            <ReportTable
              columns={[
                ['code_snapshot', 'Code'],
                ['name_snapshot', 'Promotion'],
                ['redemption_count', 'Redemptions'],
                ['cancelled_or_expired_order_count', 'Later cancelled/expired'],
                ['discount_amount_php', 'Discounts', (value) => peso.format(Number(value))],
              ]}
              emptyMessage="No promotion redemptions were recorded during this range."
              rows={data.promotions}
            />
          </section>

          <section className="panel panel-pad">
            <div className="row manager-page-head">
              <div>
                <h3>Branch and mobile-cart performance</h3>
                <p className="small-text muted">Top 10 by completed paid order value, attributed to the order's assigned location/cart.</p>
              </div>
              <ExportLinks range={appliedRange} report="locations" />
            </div>
            <ReportTable
              columns={[
                ['location_name', 'Branch / deployment location'],
                ['mobile_cart_code', 'Mobile cart'],
                ['completed_order_count', 'Orders'],
                ['gross_completed_sales_php', 'Gross completed sales', (value) => peso.format(Number(value))],
              ]}
              emptyMessage="No completed paid orders were recorded during this range."
              rows={data.locations}
            />
          </section>

          <section className="manager-grid">
            <article className="panel panel-pad">
              <div className="row manager-page-head">
                <h3>Payment status</h3>
                <ExportLinks range={appliedRange} report="payments" />
              </div>
              <p className="small-text muted">Current payment state for orders submitted in range; amounts are original order payment values, not cash-flow totals.</p>
              <ReportTable
                columns={[
                  ['payment_method', 'Method'],
                  ['current_payment_status', 'Current status', (value) => value.replaceAll('_', ' ')],
                  ['order_count', 'Orders'],
                  ['original_payment_amount_php', 'Original amount', (value) => peso.format(Number(value))],
                ]}
                emptyMessage="No payment records found."
                rows={data.payments}
              />
            </article>
            <article className="panel panel-pad">
              <div className="row manager-page-head">
                <h3>Refunds</h3>
                <ExportLinks range={appliedRange} report="refunds" />
              </div>
              <p className="small-text muted">Requests by requested date and current status; sent refunds are separately dated by completion.</p>
              <ReportTable
                columns={[
                  ['current_status', 'Current status'],
                  ['refund_count', 'Requests'],
                  ['amount_php', 'Requested amount', (value) => peso.format(Number(value))],
                ]}
                emptyMessage="No refund requests were opened during this range."
                rows={refundRows}
              />
              <p className="small-text">
                Actual refunds sent in range: {peso.format(Number(data.refunds.issued_amount_php))}
                {' '}({data.refunds.issued_count})
              </p>
            </article>
          </section>

          <section className="manager-grid">
            <article className="panel panel-pad">
              <div className="row manager-page-head">
                <h3>Inventory movements</h3>
                <ExportLinks range={appliedRange} report="inventory" />
              </div>
              <p className="small-text muted">Top 10 groups by ledger entry count. On-hand delta excludes reservation-only changes.</p>
              <ReportTable
                columns={[
                  ['inventory_owner', 'Location / cart'],
                  ['ingredient_name', 'Ingredient'],
                  ['transaction_type', 'Movement'],
                  ['ledger_entry_count', 'Entries'],
                  ['on_hand_quantity_delta', 'On-hand change', (value, row) => `${value} ${row.unit}`],
                ]}
                emptyMessage="No inventory ledger entries were recorded during this range."
                rows={data.inventory}
              />
            </article>
            <article className="panel panel-pad">
              <div className="row manager-page-head">
                <h3>Delivery outcomes</h3>
                <ExportLinks range={appliedRange} report="delivery" />
              </div>
              <p className="small-text muted">Only concluded attempts, grouped by the server-recorded outcome timestamp.</p>
              <ReportTable
                columns={[
                  ['outcome', 'Outcome'],
                  ['attempt_count', 'Attempts'],
                ]}
                emptyMessage="No delivery attempts were concluded during this range."
                rows={data.delivery.attempts_by_outcome}
              />
            </article>
          </section>
        </>
      )}
    </div>
  )
}
