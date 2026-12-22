import { useCallback, useEffect, useState } from 'react'
import { X } from 'lucide-react'
import { api } from '../../../api/client.js'
import { downloadReceipt } from '../../../api/downloadReceipt.js'
import { apiErrorMessage, localDateTime, peso } from './posHelpers.js'

export default function PosReceiptsPage() {
  const [orders, setOrders] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [receiptOrder, setReceiptOrder] = useState(null)

  const loadReceipts = useCallback(async () => {
    const { data } = await api.get('/pos/orders', { params: { channel: 'all' } })
    setOrders(data.orders.data)
  }, [])

  useEffect(() => {
    let active = true
    loadReceipts()
      .catch((requestError) => { if (active) setError(apiErrorMessage(requestError, 'Receipts could not be loaded.')) })
      .finally(() => { if (active) setLoading(false) })
    return () => { active = false }
  }, [loadReceipts])

  if (loading) return <section className="panel panel-pad"><p role="status">Loading receipts…</p></section>

  return (
    <section className="panel panel-pad cashier-receipts-page">
      <div className="row pos-panel-heading">
        <div><h2>Payment and receipt records</h2><p className="small-text muted">Completed paid orders and their receipt records.</p></div>
        <button className="button ghost small" onClick={() => loadReceipts().catch((requestError) => setError(apiErrorMessage(requestError, 'Receipts could not be refreshed.')))} type="button">Refresh</button>
      </div>
      {error && <p className="form-error" role="alert">{error}</p>}
      {!orders.length && <p className="muted">No payment records yet.</p>}
      <div className="cashier-receipt-list">
        {orders.map((order) => (
          <article className="cashier-receipt-record" key={order.id}>
            <div><strong>{order.order_number}</strong><p className="small-text muted">Completed {localDateTime(order.completed_at ?? order.submitted_at)}</p></div>
            <div><span className={`pill ${order.payment_status === 'paid' ? 'green' : 'yellow'}`}>{String(order.payment_status).replaceAll('_', ' ')}</span><strong>{peso.format(Number(order.final_total_snapshot))}</strong></div>
            <p className="small-text muted">{order.payment?.method === 'cash' ? 'Cash' : 'Manual GCash'} · {order.items.map((item) => `${item.quantity} × ${item.product_name_snapshot}`).join(', ')}</p>
            {order.status === 'completed' && order.payment_status === 'paid' && <button className="button ghost small" onClick={() => setReceiptOrder(order)} type="button">Open receipt</button>}
          </article>
        ))}
      </div>
      {receiptOrder && <ReceiptModal order={receiptOrder} onClose={() => setReceiptOrder(null)} />}
    </section>
  )
}

function ReceiptModal({ order, onClose }) {
  const [downloading, setDownloading] = useState(false)
  const [downloadError, setDownloadError] = useState('')
  const subtotal = Number(order.subtotal_snapshot ?? order.final_total_snapshot ?? 0)
  const total = Number(order.final_total_snapshot ?? 0)
  const paymentMethod = order.payment?.method === 'cod'
    ? 'Cash on delivery'
    : order.payment?.method === 'gcash'
      ? 'GCash'
      : order.payment?.method ?? 'Payment unavailable'

  const downloadOrderReceipt = async () => {
    setDownloading(true)
    setDownloadError('')
    try {
      await downloadReceipt(order.id)
    } catch (requestError) {
      setDownloadError(requestError.response?.data?.message ?? 'The receipt could not be downloaded.')
    } finally {
      setDownloading(false)
    }
  }

  return (
    <div className="receipt-modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose() }}>
      <section aria-labelledby="cashier-receipt-title" aria-modal="true" className="receipt-modal" role="dialog">
        <div className="receipt-modal-header">
          <h2 id="cashier-receipt-title">Receipt preview</h2>
          <button aria-label="Close receipt" className="icon-button" onClick={onClose} type="button"><X size={20} /></button>
        </div>
        <div className="receipt-paper cashier-receipt">
          <img alt="MJ's Shawarma" className="receipt-logo" src="/images/mj-logo.png" />
          <h3>MJ'S SHAWARMA</h3>
          <p className="receipt-muted">Order #{String(order.order_number).replace(/^#/, '')}</p>
          <div className="receipt-divider" />
          <div className="receipt-meta"><span>{localDateTime(order.completed_at ?? order.submitted_at)}</span><span>{paymentMethod}</span></div>
          <div className="receipt-divider" />
          {order.items.map((item) => (
            <div className="receipt-item" key={item.id}>
              <span>{item.product_name_snapshot}</span>
              <span>{item.quantity}</span>
              <span>{peso.format(Number(item.line_total_snapshot))}</span>
            </div>
          ))}
          <div className="receipt-divider" />
          {order.order_channel === 'online' ? (
            <>
              <div className="receipt-total-row"><span>Item subtotal</span><span>{peso.format(subtotal)}</span></div>
              <div className="receipt-total-row"><span>Delivery fee</span><span>{peso.format(Number(order.delivery_fee_snapshot ?? 0))}</span></div>
              <div className="receipt-total-row receipt-grand-total"><strong>TOTAL</strong><strong>{peso.format(total)}</strong></div>
            </>
          ) : (
            <>
              <div className="receipt-total-row receipt-grand-total"><strong>ITEM TOTAL</strong><strong>{peso.format(subtotal)}</strong></div>
              {order.payment?.method === 'cash' && order.payment.cash_received != null && (
                <>
                  <div className="receipt-total-row"><span>Cash received</span><span>{peso.format(Number(order.payment.cash_received))}</span></div>
                  <div className="receipt-total-row receipt-change-row"><span>Change</span><span>{peso.format(Number(order.payment.change_amount ?? 0))}</span></div>
                </>
              )}
            </>
          )}
          <p className="receipt-thanks"><strong>Thank you for choosing MJ's!</strong><br /><span>Always Best. See you again soon.</span></p>
        </div>
        {downloadError && <p className="form-error" role="alert">{downloadError}</p>}
        <button className="button block" disabled={downloading} onClick={downloadOrderReceipt} type="button">
          {downloading ? 'Downloading…' : 'Download PDF receipt'}
        </button>
      </section>
    </div>
  )
}
