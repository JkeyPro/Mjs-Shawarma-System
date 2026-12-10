import { useCallback, useEffect, useRef, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, localDateTime, peso } from './posHelpers.js'

export default function PosPaymentsPage() {
  const [orders, setOrders] = useState([])
  const [rejectingAttemptId, setRejectingAttemptId] = useState(null)
  const [rejectionReason, setRejectionReason] = useState('')
  const [busyAttemptId, setBusyAttemptId] = useState(null)
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(true)
  const [page, setPage] = useState(1)
  const [pagination, setPagination] = useState({ current_page: 1, last_page: 1, total: 0 })
  const requestId = useRef(0)

  const loadOrders = useCallback(async () => {
    const currentRequestId = ++requestId.current
    const { data } = await api.get('/pos/orders', { params: { page } })
    if (currentRequestId !== requestId.current) return
    setOrders(data.orders.data)
    setPagination({
      current_page: data.orders.current_page,
      last_page: data.orders.last_page,
      total: data.orders.total,
    })
  }, [page])

  useEffect(() => {
    let active = true
    loadOrders()
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'POS payment attempts could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => {
      active = false
      requestId.current += 1
    }
  }, [loadOrders])

  const reviewAttempt = async (attempt, action, reason = '') => {
    setBusyAttemptId(attempt.id)
    setError('')
    try {
      if (action === 'approve') {
        await api.post(`/payment-attempts/${attempt.id}/approve`)
      } else {
        await api.post(`/payment-attempts/${attempt.id}/reject`, { rejection_reason: reason })
      }
      setRejectingAttemptId(null)
      setRejectionReason('')
      await loadOrders()
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The GCash attempt could not be reviewed.'))
    } finally {
      setBusyAttemptId(null)
    }
  }

  if (loading) {
    return <section className="panel panel-pad"><p role="status">Loading payments…</p></section>
  }

  const attempts = orders.flatMap((order) => (order.payment?.attempts ?? [])
    .filter((attempt) => attempt.status === 'pending_verification')
    .map((attempt) => ({ order, attempt })))

  return (
    <section className="panel panel-pad">
      <div className="row pos-panel-heading">
        <div>
          <h2>Manual GCash review</h2>
          <p className="small-text muted">Verify the submitted reference and private payment evidence before approving.</p>
        </div>
        <button className="button ghost small" onClick={() => loadOrders().catch((requestError) => setError(apiErrorMessage(requestError, 'Payments could not be refreshed.')))} type="button">Refresh</button>
      </div>
      {error && <p className="form-error" role="alert">{error}</p>}
      {!attempts.length && <p className="muted">No pending GCash attempts are on this page. Check other pages for older POS orders.</p>}
      <div className="pos-payment-list">
        {attempts.map(({ order, attempt }) => (
          <article className="pos-order-card" key={attempt.id}>
            <div className="row pos-order-card-heading">
              <div>
                <strong>{order.order_number}</strong>
                <p className="small-text muted">Submitted {localDateTime(attempt.submitted_at)}</p>
              </div>
              <span className="pill yellow">Pending verification</span>
            </div>
            <div className="pos-order-meta">
              <span>{order.customer_profile?.full_name ?? 'Walk-in customer'}</span>
              <span>Ref. {attempt.gcash_reference}</span>
              <strong>{peso.format(Number(attempt.submitted_amount))}</strong>
            </div>
            <div className="pos-order-actions">
              <a
                className="button ghost small"
                href={`/api/payment-attempts/${attempt.id}/evidence`}
                rel="noreferrer"
                target="_blank"
              >
                View private evidence
              </a>
              <button
                className="button small"
                disabled={busyAttemptId === attempt.id}
                onClick={() => reviewAttempt(attempt, 'approve')}
                type="button"
              >
                Approve payment
              </button>
              <button
                className="button ghost small"
                onClick={() => {
                  setRejectingAttemptId(rejectingAttemptId === attempt.id ? null : attempt.id)
                  setRejectionReason('')
                }}
                type="button"
              >
                Reject
              </button>
            </div>
            {rejectingAttemptId === attempt.id && (
              <form
                className="pos-cancel-form"
                onSubmit={(event) => {
                  event.preventDefault()
                  reviewAttempt(attempt, 'reject', rejectionReason.trim())
                }}
              >
                <label className="small-text" htmlFor={`pos-rejection-${attempt.id}`}>Reason for rejection</label>
                <textarea
                  className="textarea"
                  id={`pos-rejection-${attempt.id}`}
                  maxLength={2000}
                  onChange={(event) => setRejectionReason(event.target.value)}
                  required
                  value={rejectionReason}
                />
                <button className="button ghost small" disabled={busyAttemptId === attempt.id} type="submit">Confirm rejection</button>
              </form>
            )}
          </article>
        ))}
      </div>
      {pagination.total > 0 && (
        <div className="row" aria-label="POS payment review pages">
          <span className="small-text muted">Page {pagination.current_page} of {pagination.last_page} · {pagination.total} orders</span>
          <button className="button ghost small" disabled={loading || page <= 1} onClick={() => { setError(''); setLoading(true); setPage((current) => current - 1) }} type="button">Previous</button>
          <button className="button ghost small" disabled={loading || page >= pagination.last_page} onClick={() => { setError(''); setLoading(true); setPage((current) => current + 1) }} type="button">Next</button>
        </div>
      )}
    </section>
  )
}
