import { useCallback, useEffect, useRef, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, localDateTime, peso } from '../pos/posHelpers.js'
import useDebouncedValue from '../../../hooks/useDebouncedValue.js'

const statuses = ['requested', 'approved', 'rejected', 'processing', 'refunded', 'failed']

export default function ManagerRefundsPage() {
  const [refunds, setRefunds] = useState([])
  const [status, setStatus] = useState('')
  const [search, setSearch] = useState('')
  const debouncedSearch = useDebouncedValue(search, 300)
  const [page, setPage] = useState(1)
  const [pagination, setPagination] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [action, setAction] = useState(null)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')
  const refundsController = useRef(null)

  const loadRefunds = useCallback(async () => {
    const params = {}
    if (status) params.status = status
    if (debouncedSearch.trim()) params.search = debouncedSearch.trim()
    params.page = page
    params.per_page = 25
    const controller = new AbortController()
    refundsController.current?.abort()
    refundsController.current = controller
    try {
      const { data } = await api.get('/manager/refunds', { params, signal: controller.signal })
      if (controller.signal.aborted || refundsController.current !== controller) return
      setRefunds(data.refunds.data)
      setPagination({
        current_page: data.refunds.current_page,
        last_page: data.refunds.last_page,
        total: data.refunds.total,
      })
    } finally {
      if (refundsController.current === controller) {
        refundsController.current = null
        if (!controller.signal.aborted) setLoading(false)
      }
    }
  }, [debouncedSearch, page, status])

  useEffect(() => {
    let active = true
    const params = {}
    if (status) params.status = status
    if (debouncedSearch.trim()) params.search = debouncedSearch.trim()
    params.page = page
    params.per_page = 25
    const controller = new AbortController()
    refundsController.current?.abort()
    refundsController.current = controller
    api.get('/manager/refunds', { params, signal: controller.signal })
      .then(({ data }) => {
        if (!active || controller.signal.aborted || refundsController.current !== controller) return
        setRefunds(data.refunds.data)
        setPagination({
          current_page: data.refunds.current_page,
          last_page: data.refunds.last_page,
          total: data.refunds.total,
        })
      })
      .catch((requestError) => {
        if (active && !controller.signal.aborted) {
          setError(apiErrorMessage(requestError, 'Refunds could not be loaded.'))
        }
      })
      .finally(() => {
        if (refundsController.current === controller) {
          refundsController.current = null
          if (!controller.signal.aborted) setLoading(false)
        }
    })
    return () => {
      active = false
      refundsController.current?.abort()
    }
  }, [debouncedSearch, page, status])

  const refresh = async () => {
    setError('')
    setLoading(true)
    try {
      await loadRefunds()
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'Refunds could not be refreshed.'))
    }
  }

  const updateFilter = (setter, value) => {
    refundsController.current?.abort()
    setError('')
    setLoading(true)
    setPage(1)
    setter(value)
    if (setter === setSearch && value === debouncedSearch && page === 1) {
      loadRefunds().catch((requestError) => {
        setError(apiErrorMessage(requestError, 'Refunds could not be loaded.'))
      })
    }
  }

  const updateValue = (name, value) => {
    setAction((current) => ({ ...current, values: { ...current.values, [name]: value } }))
  }

  const run = async (refund, type, values = {}) => {
    setBusy(true)
    setError('')
    setSuccess('')
    try {
      if (type === 'approve') {
        await api.post(`/manager/refunds/${refund.id}/approve`)
      } else if (type === 'processing') {
        await api.post(`/manager/refunds/${refund.id}/processing`)
      } else if (type === 'reject') {
        await api.post(`/manager/refunds/${refund.id}/reject`, { reason: values.reason })
      } else if (type === 'complete') {
        await api.post(`/manager/refunds/${refund.id}/complete`, {
          actual_gcash_refund_reference: values.reference,
          completion_evidence_metadata: values.evidence,
        })
      } else if (type === 'fail') {
        await api.post(`/manager/refunds/${refund.id}/fail`, { failure_reason: values.reason })
      }
      setAction(null)
      setLoading(true)
      await loadRefunds()
      setSuccess('Refund status updated.')
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The refund could not be updated.'))
    } finally {
      setBusy(false)
    }
  }

  const actionForm = (refund) => {
    if (action?.refundId !== refund.id) return null
    const { type, values } = action
    const textArea = (name, label) => (
      <label>
        {label}
        <textarea
          className="textarea"
          maxLength={10000}
          onChange={(event) => updateValue(name, event.target.value)}
          required
          value={values[name] ?? ''}
        />
      </label>
    )
    const input = (name, label) => (
      <label>
        {label}
        <input
          className="input"
          maxLength={128}
          onChange={(event) => updateValue(name, event.target.value)}
          required
          value={values[name] ?? ''}
        />
      </label>
    )
    return (
      <form className="manager-action-form" onSubmit={(event) => {
        event.preventDefault()
        run(refund, type, values)
      }}>
        {type === 'complete' ? <>
          {input('reference', 'Actual GCash refund reference')}
          {textArea('evidence', 'Refund evidence description')}
        </> : textArea('reason', type === 'fail' ? 'Failure reason' : 'Decision reason')}
        <div className="manager-action-buttons">
          <button className="button small" disabled={busy} type="submit">Confirm</button>
          <button className="button ghost small" onClick={() => setAction(null)} type="button">Close</button>
        </div>
      </form>
    )
  }

  const listLoading = loading || search !== debouncedSearch
  return (
    <section className="panel panel-pad">
      <div className="row manager-page-head">
        <div>
          <h2>GCash refunds</h2>
          <p className="small-text muted">Approval does not mark a refund complete. Record completion only after funds are sent.</p>
        </div>
        <button className="button ghost small" onClick={refresh} type="button">Refresh</button>
      </div>
      <div className="manager-order-filters">
        <label>
          Search
          <input
            className="input"
            onChange={(event) => updateFilter(setSearch, event.target.value)}
            placeholder="Order number or customer"
            value={search}
          />
        </label>
        <label>
          Status
          <select className="select" onChange={(event) => updateFilter(setStatus, event.target.value)} value={status}>
            <option value="">All statuses</option>
            {statuses.map((item) => <option key={item} value={item}>{item}</option>)}
          </select>
        </label>
      </div>
      {listLoading && (
        <p className="small-text muted" role="status">
          {refunds.length ? 'Updating refunds…' : 'Loading refunds…'}
        </p>
      )}
      {error && <p className="form-error" role="alert">{error}</p>}
      {success && <p className="form-success" role="status">{success}</p>}
      {!listLoading && !refunds.length && <p className="muted">No matching refunds.</p>}
      <div className="manager-order-list">
        {refunds.map((refund) => (
          <article className="manager-order-card" key={refund.id}>
            <div className="manager-order-card-head">
              <div>
                <strong>{refund.order?.order_number}</strong>
                <p className="small-text muted">
                  {refund.order?.customer_profile?.full_name ?? 'Customer'} · {localDateTime(refund.requested_at)}
                </p>
              </div>
              <span className="pill yellow">{refund.status}</span>
            </div>
            <div className="manager-order-meta">
              <span>{refund.reason}</span>
              <strong>{peso.format(Number(refund.amount))}</strong>
            </div>
            {refund.actual_gcash_refund_reference && (
              <p className="small-text">
                Actual reference: {refund.actual_gcash_refund_reference} · Evidence recorded
              </p>
            )}
            {refund.failure_reason && <p className="small-text">Failure: {refund.failure_reason}</p>}
            <div className="manager-order-actions">
              {refund.status === 'requested' && <>
                <button className="button small" disabled={busy} onClick={() => run(refund, 'approve')} type="button">Approve</button>
                <button className="button ghost small" onClick={() => setAction({ refundId: refund.id, type: 'reject', values: {} })} type="button">Reject</button>
              </>}
              {refund.status === 'approved' && (
                <button className="button small" disabled={busy} onClick={() => run(refund, 'processing')} type="button">Start processing</button>
              )}
              {refund.status === 'processing' && <>
                <button className="button small" onClick={() => setAction({ refundId: refund.id, type: 'complete', values: {} })} type="button">Record sent refund</button>
                <button className="button ghost small" onClick={() => setAction({ refundId: refund.id, type: 'fail', values: {} })} type="button">Record failure</button>
              </>}
            </div>
            {actionForm(refund)}
            {refund.events?.length > 0 && (
              <details className="manager-order-history">
                <summary>Refund history</summary>
                <ul>
                  {refund.events.map((event) => (
                    <li key={event.id}>
                      {event.from_status ?? 'Created'} → {event.to_status} · {localDateTime(event.occurred_at)}
                      {event.reason ? ` · ${event.reason}` : ''}
                    </li>
                  ))}
                </ul>
              </details>
            )}
          </article>
        ))}
      </div>
      {pagination.total > 0 && (
        <div className="manager-action-buttons">
          <span className="small-text muted">
            Page {pagination.current_page} of {pagination.last_page} · {pagination.total} refunds
          </span>
          <button
            className="button ghost small"
            disabled={listLoading || pagination.current_page <= 1}
            onClick={() => {
              setLoading(true)
              setPage((current) => current - 1)
            }}
            type="button"
          >
            Previous
          </button>
          <button
            className="button ghost small"
            disabled={listLoading || pagination.current_page >= pagination.last_page}
            onClick={() => {
              setLoading(true)
              setPage((current) => current + 1)
            }}
            type="button"
          >
            Next
          </button>
        </div>
      )}
    </section>
  )
}
