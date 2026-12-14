import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { Search } from 'lucide-react'
import { useLocation } from 'react-router-dom'
import { api } from '../../../api/client.js'
import { apiErrorMessage, localDateTime, peso, statusLabels } from './posHelpers.js'

const nextStatus = { confirmed: 'preparing', preparing: 'ready', ready: 'completed' }
const columns = [
  { id: 'pending', label: 'Pending', statuses: ['pending_payment', 'confirmed'], tone: 'yellow' },
  { id: 'preparing', label: 'Preparing', statuses: ['preparing'], tone: 'orange' },
  { id: 'ready', label: 'Ready', statuses: ['ready'], tone: 'green' },
  { id: 'completed', label: 'Completed', statuses: ['completed'], tone: 'gray' },
]

function orderMatches(order, search) {
  const query = search.trim().toLocaleLowerCase()
  if (!query) return true
  return [order.order_number, order.customer_profile?.full_name, order.customer_profile?.mobile_number]
    .filter(Boolean).join(' ').toLocaleLowerCase().includes(query)
}

export default function PosOrdersPage() {
  const location = useLocation()
  const [orders, setOrders] = useState([])
  const [cancelOrderId, setCancelOrderId] = useState(null)
  const [cancelReason, setCancelReason] = useState('')
  const [busyOrderId, setBusyOrderId] = useState(null)
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(true)
  const [channel, setChannel] = useState('pos')
  const [search, setSearch] = useState('')
  const [onlineNotification, setOnlineNotification] = useState(null)
  const [receiptOrder, setReceiptOrder] = useState(null)
  const requestId = useRef(0)
  const focusOrderId = location.state?.focusOrderId ?? null

  const loadOrders = useCallback(async () => {
    const currentRequestId = ++requestId.current
    const { data } = await api.get('/pos/orders', { params: { channel: 'all' } })
    if (currentRequestId === requestId.current) setOrders(data.orders.data)
  }, [])

  useEffect(() => {
    let active = true
    loadOrders().catch((requestError) => {
      if (active) setError(apiErrorMessage(requestError, 'Orders could not be loaded.'))
    }).finally(() => { if (active) setLoading(false) })
    return () => { active = false; requestId.current += 1 }
  }, [loadOrders])

  useEffect(() => {
    if (!focusOrderId || !orders.some((order) => String(order.id) === String(focusOrderId))) return

    window.requestAnimationFrame(() => {
      document.getElementById(`pos-order-${focusOrderId}`)?.scrollIntoView({
        behavior: 'smooth',
        block: 'center',
      })
    })
  }, [focusOrderId, orders])

  useEffect(() => {
    let active = true
    const loadNotifications = async () => {
      try {
        const { data } = await api.get('/notifications', { params: { page: 1 } })
        const notification = data.notifications.data.find((item) => item.type === 'order_submitted' && !item.read_at)
        if (active) setOnlineNotification(notification ?? null)
      } catch {
        // The order board remains usable if notifications are temporarily unavailable.
      }
    }
    loadNotifications()
    const timer = window.setInterval(loadNotifications, 15_000)
    return () => { active = false; window.clearInterval(timer) }
  }, [])

  const visibleOrders = useMemo(() => orders
    .filter((order) => !['cancelled', 'expired'].includes(order.status))
    .filter((order) => channel === 'all' || order.order_channel === channel)
    .filter((order) => orderMatches(order, search)), [channel, orders, search])
  const counts = useMemo(() => ({
    pos: orders.filter((order) => order.order_channel === 'pos' && !['cancelled', 'expired'].includes(order.status)).length,
    online: orders.filter((order) => order.order_channel === 'online' && !['cancelled', 'expired'].includes(order.status)).length,
  }), [orders])

  const updateStatus = async (order, status) => {
    setBusyOrderId(order.id); setError('')
    try { await api.patch(`/orders/${order.id}/status`, { status }); await loadOrders() }
    catch (requestError) { setError(apiErrorMessage(requestError, 'The order status could not be updated.')) }
    finally { setBusyOrderId(null) }
  }

  const cancelPendingGcash = async (event, order) => {
    event.preventDefault()
    if (!cancelReason.trim()) return setError('Enter a cancellation reason.')
    setBusyOrderId(order.id)
    try {
      await api.post(`/pos/orders/${order.id}/cancel-payment`, { reason: cancelReason.trim() })
      setCancelOrderId(null); setCancelReason(''); await loadOrders()
    } catch (requestError) { setError(apiErrorMessage(requestError, 'The pending GCash order could not be cancelled.')) }
    finally { setBusyOrderId(null) }
  }

  const openOnlineOrders = async () => {
    setChannel('online')
    if (!onlineNotification) return
    try { await api.patch(`/notifications/${onlineNotification.id}/read`) } catch { /* Keep the banner non-blocking. */ }
    setOnlineNotification(null)
  }

  if (loading) return <section className="panel panel-pad"><p role="status">Loading order management…</p></section>
  return (
    <section className="order-management">
      {/* The order board starts directly with the order filters. */}

      <div className="order-management-toolbar">
        <div className="order-management-tabs" role="tablist" aria-label="Order type">
          {[['pos', 'Walk-in'], ['online', 'Online']].map(([value, label]) => <button aria-selected={channel === value} className={channel === value ? 'active' : ''} key={value} onClick={() => setChannel(value)} role="tab" type="button">{label} <strong>{counts[value]}</strong></button>)}
        </div>
        <label className="order-management-search"><Search size={16} /><input aria-label="Search orders" onChange={(event) => setSearch(event.target.value)} placeholder="Search order # or customer..." value={search} /></label>
      </div>
      {onlineNotification && <div className="order-notification-banner" role="status"><div><strong>{onlineNotification.title}</strong><p>{onlineNotification.body}</p></div><button className="button small" onClick={openOnlineOrders} type="button">View online orders</button></div>}
      {error && <p className="form-error" role="alert">{error}</p>}
      <div className="order-board">
        {columns.map((column) => {
          const columnOrders = visibleOrders.filter((order) => column.statuses.includes(order.status))
          return <section className={`order-board-column ${column.id}`} key={column.id}>
            <header><h2>{column.label}</h2><span className={`order-board-count ${column.tone}`}>{columnOrders.length}</span></header>
            <div className="order-board-cards">
              {columnOrders.map((order) => {
                const followingStatus = nextStatus[order.status]
                const isOnline = order.order_channel === 'online'
                const isPendingGcash = order.status === 'pending_payment' && order.payment?.method === 'gcash' && ['pending_verification', 'rejected'].includes(order.payment_status)
                return <article className={`order-board-card${String(order.id) === String(focusOrderId) ? ' is-focused' : ''}`} id={`pos-order-${order.id}`} key={order.id}>
                  <div className="order-card-top"><strong>#{String(order.order_number).replace(/^#/, '')}</strong><span className={`order-channel ${isOnline ? 'online' : 'walkin'}`}>{isOnline ? 'Online' : 'Walk-in'}</span></div>
                  <p className="small-text muted">{localDateTime(order.submitted_at)} · {isOnline ? 'Pickup / delivery' : 'Takeout / dine-in'}</p>
                  <strong>{order.customer_profile?.full_name ?? 'Walk-in customer'}</strong>
                  <ul className="order-card-items">{order.items.map((item) => <li key={item.id}>{item.quantity} × {item.product_name_snapshot}</li>)}</ul>
                  <div className="order-card-total"><strong>{peso.format(Number(order.final_total_snapshot))}</strong><span>{order.payment?.method ? `${order.payment.method === 'gcash' ? 'Digital' : 'Cash'} · ${String(order.payment_status).replaceAll('_', ' ')}` : 'Payment pending'}</span></div>
                  {isOnline && order.customer_address && <p className="small-text muted order-card-address">{order.customer_address.full_address}{order.customer_address.barangay?.name ? `, ${order.customer_address.barangay.name}` : ''}</p>}
                  <div className="order-card-actions">
                    {followingStatus && <button className="button small" disabled={busyOrderId === order.id} onClick={() => updateStatus(order, followingStatus)} type="button">{busyOrderId === order.id ? 'Saving…' : column.id === 'pending' ? 'Accept order' : `Mark ${statusLabels[followingStatus].toLowerCase()}`}</button>}
                    {isPendingGcash && <button className="button ghost small" onClick={() => { setCancelOrderId(cancelOrderId === order.id ? null : order.id); setCancelReason('') }} type="button">Cancel payment</button>}
                    {order.status === 'completed' && order.payment_status === 'paid' && <button className="button ghost small" onClick={() => setReceiptOrder(order)} type="button">View receipt</button>}
                  </div>
                  {cancelOrderId === order.id && <form className="pos-cancel-form" onSubmit={(event) => cancelPendingGcash(event, order)}><textarea className="textarea" maxLength={2000} onChange={(event) => setCancelReason(event.target.value)} placeholder="Cancellation reason" required value={cancelReason} /><button className="button ghost small" disabled={busyOrderId === order.id} type="submit">Confirm cancellation</button></form>}
                </article>
              })}
              {!columnOrders.length && <p className="order-board-empty">No orders</p>}
            </div>
          </section>
        })}
      </div>
      <p className="small-text muted order-board-footer">Showing {visibleOrders.length} active orders · Last synced just now</p>
      {receiptOrder && <ReceiptModal order={receiptOrder} onClose={() => setReceiptOrder(null)} />}
    </section>
  )
}

function ReceiptModal({ order, onClose }) {
  const subtotal = Number(order.subtotal_snapshot ?? order.final_total_snapshot ?? 0)
  const total = Number(order.final_total_snapshot ?? 0)

  return (
    <div className="receipt-modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose() }}>
      <section aria-labelledby="receipt-modal-title" aria-modal="true" className="receipt-modal" role="dialog">
        <div className="receipt-modal-header">
          <h2 id="receipt-modal-title">Payment complete</h2>
          <button aria-label="Close receipt" className="icon-button" onClick={onClose} type="button">×</button>
        </div>
        <div className="receipt-paper cashier-receipt">
          <img alt="MJ's Shawarma" className="receipt-logo" src="/images/mj-logo.png" />
          <h3>MJ'S SHAWARMA</h3>
          <p className="receipt-muted">Main Branch · Always Best</p>
          <div className="receipt-divider" />
          <div className="receipt-meta"><strong>RECEIPT #{String(order.order_number).replace(/^#/, '')}</strong><span>{localDateTime(order.completed_at ?? order.submitted_at)}</span></div>
          <div className="receipt-meta"><span>Cashier: Cashier</span><span>{order.order_channel === 'pos' ? 'Walk-in customer' : 'Online customer'}</span></div>
          <div className="receipt-divider" />
          <div className="receipt-table-head"><span>ITEM</span><span>QTY</span><span>AMOUNT</span></div>
          {order.items.map((item) => <div className="receipt-item" key={item.id}><span>{item.product_name_snapshot}</span><span>{item.quantity}</span><span>{peso.format(Number(item.line_total_snapshot))}</span></div>)}
          <div className="receipt-divider" />
          <div className="receipt-total-row"><span>Subtotal</span><span>{peso.format(subtotal)}</span></div>
          <div className="receipt-total-row receipt-grand-total"><strong>TOTAL</strong><strong>{peso.format(total)}</strong></div>
          {order.payment?.method === 'cash' && order.payment.cash_received != null && (
            <>
              <div className="receipt-total-row"><span>Cash received</span><span>{peso.format(Number(order.payment.cash_received))}</span></div>
              <div className="receipt-total-row receipt-change-row"><strong>Change</strong><strong>{peso.format(Number(order.payment.change_amount ?? 0))}</strong></div>
            </>
          )}
          <p className="receipt-thanks"><strong>Thank you for choosing MJ's!</strong><br /><span>Always Best. See you again soon.</span></p>
        </div>
      </section>
    </div>
  )
}
