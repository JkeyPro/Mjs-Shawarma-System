import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { Bell } from 'lucide-react'
import { api } from '../../../api/client.js'
import { downloadReceipt } from '../../../api/downloadReceipt.js'
import { useAuth } from '../../../auth/useAuth.js'

const peso = new Intl.NumberFormat('en-PH', {
  style: 'currency',
  currency: 'PHP',
})

const statusLabels = {
  pending_payment: 'Awaiting payment',
  confirmed: 'Confirmed',
  preparing: 'Preparing',
  ready: 'Ready for delivery',
  out_for_delivery: 'Out for delivery',
  completed: 'Completed',
  delivery_failed: 'Delivery issue',
  cancelled: 'Cancelled',
  expired: 'Expired',
}

const trackingSteps = ['Confirmed', 'Preparing', 'On the way', 'Delivered']

function trackingStepIndex(status) {
  if (status === 'completed') return 3
  if (status === 'ready' || status === 'out_for_delivery') return 2
  if (status === 'preparing') return 1
  return 0
}

function trackingMessage(status) {
  if (status === 'completed') return 'Your order has been delivered. Enjoy your meal!'
  if (status === 'out_for_delivery') return 'Your order is on the way to you.'
  if (status === 'ready') return 'Your order is ready for delivery.'
  if (status === 'preparing') return 'The kitchen is wrapping up something delicious.'
  if (status === 'cancelled') return 'This order has been cancelled.'
  if (status === 'expired') return 'This order has expired.'
  if (status === 'pending_payment') return 'Complete payment so the kitchen can start preparing your order.'
  return 'Your order has been confirmed and will be prepared soon.'
}

export default function TrackingPage({ onNavigate }) {
  const { user, loading } = useAuth()
  const [orders, setOrders] = useState([])
  const [notifications, setNotifications] = useState([])
  const [orderPage, setOrderPage] = useState(1)
  const [notificationPage, setNotificationPage] = useState(1)
  const [orderPagination, setOrderPagination] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [notificationPagination, setNotificationPagination] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [gcashDrafts, setGcashDrafts] = useState({})
  const [submittingGcashFor, setSubmittingGcashFor] = useState(null)
  const [downloadingReceiptId, setDownloadingReceiptId] = useState(null)
  const [error, setError] = useState('')

  const downloadOrderReceipt = async (orderId) => {
    setDownloadingReceiptId(orderId)
    setError('')
    try {
      await downloadReceipt(orderId)
    } catch (requestError) {
      setError(requestError.response?.data?.message ?? 'The receipt could not be downloaded.')
    } finally {
      setDownloadingReceiptId(null)
    }
  }

  const loadData = useCallback(async () => {
    const [orderResponse, notificationResponse] = await Promise.all([
      api.get('/orders', { params: { page: orderPage } }),
      api.get('/notifications', { params: { page: notificationPage } }),
    ])
    setOrders(orderResponse.data.orders.data)
    setNotifications(notificationResponse.data.notifications.data)
    setOrderPagination({
      current_page: orderResponse.data.orders.current_page,
      last_page: orderResponse.data.orders.last_page,
      total: orderResponse.data.orders.total,
    })
    setNotificationPagination({
      current_page: notificationResponse.data.notifications.current_page,
      last_page: notificationResponse.data.notifications.last_page,
      total: notificationResponse.data.notifications.total,
    })
  }, [orderPage, notificationPage])

  useEffect(() => {
    if (!user?.customer_profile) return
    let active = true
    const refresh = async () => {
      try {
        await loadData()
      } catch (requestError) {
        if (active) setError(requestError.response?.data?.message ?? 'Your order information could not be loaded.')
      }
    }
    refresh()
    const timer = window.setInterval(refresh, 5_000)
    return () => {
      active = false
      window.clearInterval(timer)
    }
  }, [user, loadData])

  const cancelOrder = async (orderId) => {
    setError('')
    try {
      await api.post(`/orders/${orderId}/cancel`)
      await loadData()
    } catch (requestError) {
      setError(requestError.response?.data?.message ?? 'This order cannot be cancelled online.')
    }
  }

  const reorder = async (orderId) => {
    setError('')
    try {
      await api.post(`/orders/${orderId}/reorder`)
      onNavigate('cart')
    } catch (requestError) {
      setError(requestError.response?.data?.message ?? 'This order could not be added to your cart.')
    }
  }

  const markRead = async (notificationId) => {
    setError('')
    try {
      await api.patch(`/notifications/${notificationId}/read`)
      await loadData()
    } catch (requestError) {
      setError(requestError.response?.data?.message ?? 'This notification could not be marked as read.')
    }
  }

  const markAllRead = async () => {
    setError('')
    try {
      await api.post('/notifications/read-all')
      await loadData()
    } catch (requestError) {
      setError(requestError.response?.data?.message ?? 'Notifications could not be marked as read.')
    }
  }

  const updateGcashDraft = (orderId, field, value) => {
    setGcashDrafts((drafts) => ({
      ...drafts,
      [orderId]: { ...drafts[orderId], [field]: value },
    }))
  }

  const submitGcashEvidence = async (event, orderId) => {
    event.preventDefault()
    const draft = gcashDrafts[orderId] ?? {}
    if (!draft.reference?.trim() || !draft.evidence) {
      setError('Enter the GCash reference number and select payment proof.')
      return
    }

    const formData = new FormData()
    formData.append('gcash_reference', draft.reference.trim())
    formData.append('evidence', draft.evidence)
    setSubmittingGcashFor(orderId)
    setError('')
    try {
      await api.post(`/orders/${orderId}/gcash-attempt`, formData)
      setGcashDrafts((drafts) => ({ ...drafts, [orderId]: {} }))
      await loadData()
    } catch (requestError) {
      setError(
        requestError.response?.data?.message
        ?? Object.values(requestError.response?.data?.errors ?? {})[0]?.[0]
        ?? 'GCash payment proof could not be submitted.',
      )
    } finally {
      setSubmittingGcashFor(null)
    }
  }

  if (loading) return <main className="page"><p role="status">Checking your account...</p></main>
  if (!user?.customer_profile) {
    return <main className="page"><section className="panel panel-pad"><h1>Your orders</h1><p className="subtitle">Sign in to see order status and updates.</p><Link className="button" to="/login?returnTo=%2Ftracking">Sign in</Link></section></main>
  }

  return (
    <main className="page">
      <div className="page-heading"><div><h1>Your orders</h1><p className="subtitle">Status and payment updates refresh automatically every 5 seconds.</p></div></div>
      {error && <p className="form-error" role="alert">{error}</p>}
      <section className="grid">
        <div className="panel panel-pad">
          <div className="row"><h2>Order history</h2><span className="small-text muted">Live updates</span></div>
          {!orders.length && <p className="muted">No orders yet. Browse the menu to get started.</p>}
          <div className="order-list">
            {orders.map((order) => (
              <article className="tracking-order" key={order.id}>
                <div className={`tracking-status-card ${['cancelled', 'expired'].includes(order.status) ? 'is-ended' : ''}`}>
                  <div className="tracking-status-card-heading">
                    <div>
                      <span className="tracking-eyebrow">We’re making it fresh</span>
                      <h3>Your order is {order.status === 'completed' ? 'delivered' : order.status === 'pending_payment' ? 'awaiting payment' : String(statusLabels[order.status] ?? order.status).toLowerCase()}</h3>
                      <p>{trackingMessage(order.status)}</p>
                    </div>
                    <img alt="MJ's Shawarma" src="/images/mj-logo.png" />
                  </div>
                  <div className="tracking-steps" aria-label={`Order status: ${statusLabels[order.status] ?? order.status}`}>
                    {trackingSteps.map((step, index) => {
                      const activeIndex = trackingStepIndex(order.status)
                      const isComplete = !['cancelled', 'expired'].includes(order.status) && index < activeIndex
                      const isCurrent = !['cancelled', 'expired'].includes(order.status) && index === activeIndex
                      return (
                        <div className={`tracking-step ${isComplete ? 'is-complete' : ''} ${isCurrent ? 'is-current' : ''}`} key={step}>
                          <span className="tracking-step-marker">{isComplete ? '✓' : index + 1}</span>
                          <span className="tracking-step-copy"><strong>{step}</strong><small>{isCurrent ? 'In progress' : isComplete ? 'Complete' : 'Coming up'}</small></span>
                        </div>
                      )
                    })}
                  </div>
                </div>
                <div className="tracking-order-details">
                  <div className="row">
                    <div><strong>Order {order.order_number}</strong><p className="small-text muted">{new Date(order.submitted_at).toLocaleString('en-PH', { timeZone: 'Asia/Manila' })}</p></div>
                    <span className={`pill ${order.status === 'completed' ? 'green' : order.status === 'cancelled' || order.status === 'expired' ? 'red' : 'yellow'}`}>{statusLabels[order.status] ?? order.status}</span>
                  </div>
                  <p>{order.items.map((item) => `${item.quantity} x ${item.product_name_snapshot}`).join(', ')}</p>
                  <div className="summary-row"><span>Payment</span><strong>{String(order.payment_status).replaceAll('_', ' ')}</strong></div>
                  <div className="row"><strong className="price">{peso.format(Number(order.final_total_snapshot))}</strong><span>{paymentMethodLabel(order.payment?.method)}</span></div>
                </div>
                <div className="order-actions">
                  {order.status === 'pending_payment' && order.payment_status === 'pending_verification' && (
                    <p className="small-text muted">GCash payment is pending verification. Your reservation remains subject to the deadline shown in your order.</p>
                  )}
                  {order.payment?.method === 'gcash' && order.payment?.attempts?.map((attempt) => (
                    <div className="small-text muted" key={attempt.id}>
                      GCash reference {attempt.gcash_reference}: {String(attempt.status).replaceAll('_', ' ')}
                      {' · '}
                      <a href={`/api/payment-attempts/${attempt.id}/evidence`}>View submitted proof</a>
                      {attempt.rejection_reason && <p>Review note: {attempt.rejection_reason}</p>}
                    </div>
                  ))}
                  {order.status === 'pending_payment'
                    && order.payment?.method === 'gcash'
                    && order.payment_status === 'pending_verification'
                    && !order.payment?.attempts?.some((attempt) => attempt.status === 'pending_verification')
                    && !order.payment?.attempts?.some((attempt) => attempt.status === 'rejected')
                    && (
                      <form className="gcash-proof-form" onSubmit={(event) => submitGcashEvidence(event, order.id)}>
                        <label className="small-text" htmlFor={`gcash-reference-${order.id}`}>GCash reference number</label>
                        <input
                          className="input"
                          id={`gcash-reference-${order.id}`}
                          maxLength={128}
                          onChange={(event) => updateGcashDraft(order.id, 'reference', event.target.value)}
                          required
                          value={gcashDrafts[order.id]?.reference ?? ''}
                        />
                        <label className="small-text" htmlFor={`gcash-evidence-${order.id}`}>Payment screenshot (JPG, PNG, or WebP; up to 5 MB)</label>
                        <input
                          accept="image/jpeg,image/png,image/webp"
                          id={`gcash-evidence-${order.id}`}
                          onChange={(event) => updateGcashDraft(order.id, 'evidence', event.target.files?.[0] ?? null)}
                          required
                          type="file"
                        />
                        <button className="button ghost small" disabled={submittingGcashFor === order.id} type="submit">
                          {submittingGcashFor === order.id ? 'Submitting…' : 'Submit payment proof'}
                        </button>
                      </form>
                    )}
                  {order.status === 'pending_payment' && <button className="button ghost small" onClick={() => cancelOrder(order.id)} type="button">Cancel order</button>}
                  <button className="button ghost small" onClick={() => reorder(order.id)} type="button">Order again</button>
                  {order.status === 'completed' && order.payment_status === 'paid' && (
                    <button className="button small" disabled={downloadingReceiptId === order.id} onClick={() => downloadOrderReceipt(order.id)} type="button">
                      {downloadingReceiptId === order.id ? 'Downloading…' : 'Download / print receipt'}
                    </button>
                  )}
                </div>
              </article>
            ))}
          </div>
          {orderPagination.total > 0 && (
            <div className="row" aria-label="Order history pages">
              <span className="small-text muted">Page {orderPagination.current_page} of {orderPagination.last_page} · {orderPagination.total} orders</span>
              <button className="button ghost small" disabled={orderPage <= 1} onClick={() => { setError(''); setOrderPage((current) => current - 1) }} type="button">Previous</button>
              <button className="button ghost small" disabled={orderPage >= orderPagination.last_page} onClick={() => { setError(''); setOrderPage((current) => current + 1) }} type="button">Next</button>
            </div>
          )}
        </div>
        <aside className="panel panel-pad">
          <div className="row"><h2 className="icon-heading"><Bell aria-hidden="true" size={22} strokeWidth={1.9} />Notifications</h2><button className="text-button" disabled={!notifications.some((item) => !item.read_at)} onClick={markAllRead} type="button">Mark all read</button></div>
          {!notifications.length && <p className="muted">Order and payment updates will appear here.</p>}
          <div className="notification-list">
            {notifications.map((notification) => (
              <article className={`customer-notification ${notification.read_at ? '' : 'unread'}`} key={notification.id}>
                <strong>{notification.title}</strong>
                <p>{notification.body}</p>
                <small>{new Date(notification.created_at).toLocaleString('en-PH', { timeZone: 'Asia/Manila' })}</small>
                {!notification.read_at && <button className="text-button" onClick={() => markRead(notification.id)} type="button">Mark read</button>}
              </article>
            ))}
          </div>
          {notificationPagination.total > 0 && (
            <div className="row" aria-label="Notification pages">
              <span className="small-text muted">Page {notificationPagination.current_page} of {notificationPagination.last_page} · {notificationPagination.total} notifications</span>
              <button className="button ghost small" disabled={notificationPage <= 1} onClick={() => { setError(''); setNotificationPage((current) => current - 1) }} type="button">Previous</button>
              <button className="button ghost small" disabled={notificationPage >= notificationPagination.last_page} onClick={() => { setError(''); setNotificationPage((current) => current + 1) }} type="button">Next</button>
            </div>
          )}
        </aside>
      </section>
    </main>
  )
}

function paymentMethodLabel(method) {
  if (method === 'cod') return 'Cash on delivery'
  if (method === 'gcash') return 'GCash'
  return method ? String(method).toUpperCase() : 'Payment method unavailable'
}
