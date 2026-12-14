import { useCallback, useEffect, useRef, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, localDateTime, peso, statusLabels } from '../pos/posHelpers.js'
import useDebouncedValue from '../../../hooks/useDebouncedValue.js'

const orderStatuses = [
  'pending_payment',
  'confirmed',
  'preparing',
  'ready',
  'out_for_delivery',
  'delivery_failed',
  'completed',
  'cancelled',
  'expired',
]

const emptyAction = { orderId: null, type: '', values: {} }

export default function ManagerOrdersPage() {
  const [orders, setOrders] = useState([])
  const [assignmentOptions, setAssignmentOptions] = useState([])
  const [filters, setFilters] = useState({ status: '', channel: '', payment_status: '', search: '' })
  const debouncedSearch = useDebouncedValue(filters.search, 300)
  const [page, setPage] = useState(1)
  const [pagination, setPagination] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [action, setAction] = useState(emptyAction)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')
  const ordersController = useRef(null)

  const loadOrders = useCallback(async () => {
    const params = {}
    if (filters.status) params.status = filters.status
    if (filters.channel) params.channel = filters.channel
    if (filters.payment_status) params.payment_status = filters.payment_status
    if (debouncedSearch.trim()) params.search = debouncedSearch.trim()
    params.page = page
    params.per_page = 25
    const controller = new AbortController()
    ordersController.current?.abort()
    ordersController.current = controller
    try {
      const { data } = await api.get('/manager/orders', { params, signal: controller.signal })
      if (controller.signal.aborted || ordersController.current !== controller) return
      setOrders(data.orders.data)
      setPagination({
        current_page: data.orders.current_page,
        last_page: data.orders.last_page,
        total: data.orders.total,
      })
    } finally {
      if (ordersController.current === controller) {
        ordersController.current = null
        if (!controller.signal.aborted) setLoading(false)
      }
    }
  }, [debouncedSearch, filters.channel, filters.payment_status, filters.status, page])

  const updateFilter = (name, value) => {
    ordersController.current?.abort()
    setError('')
    setLoading(true)
    setPage(1)
    setFilters((current) => ({ ...current, [name]: value }))
  }

  useEffect(() => {
    let active = true
    const params = {}
    if (filters.status) params.status = filters.status
    if (filters.channel) params.channel = filters.channel
    if (filters.payment_status) params.payment_status = filters.payment_status
    if (debouncedSearch.trim()) params.search = debouncedSearch.trim()
    params.page = page
    params.per_page = 25
    const controller = new AbortController()
    ordersController.current?.abort()
    ordersController.current = controller
    api.get('/manager/orders', { params, signal: controller.signal })
      .then(({ data }) => {
        if (!active || controller.signal.aborted || ordersController.current !== controller) return
        setOrders(data.orders.data)
        setPagination({
          current_page: data.orders.current_page,
          last_page: data.orders.last_page,
          total: data.orders.total,
        })
      })
      .catch((requestError) => {
        if (active && !controller.signal.aborted) {
          setError(apiErrorMessage(requestError, 'Orders could not be loaded.'))
        }
      })
      .finally(() => {
        if (ordersController.current === controller) {
          ordersController.current = null
          if (!controller.signal.aborted) setLoading(false)
        }
    })
    return () => {
      active = false
      ordersController.current?.abort()
    }
  }, [debouncedSearch, filters.channel, filters.payment_status, filters.status, page])

  useEffect(() => {
    let active = true
    const controller = new AbortController()
    api.get('/manager/locations', {
      params: { active_deployments_only: true },
      signal: controller.signal,
    })
      .then(({ data }) => {
        if (!active) return
        const activeLocationIds = new Set(
          data.locations
            .filter((location) => location.status === 'active')
            .map((location) => Number(location.id)),
        )
        const branches = data.locations
          .filter((location) => location.status === 'active'
            && location.inventory_account_id
            && location.inventory_account_active)
          .map((location) => ({
            id: location.inventory_account_id,
            label: `Branch · ${location.name}`,
          }))
        const carts = data.mobile_carts
          .filter((cart) => cart.status === 'in_service'
            && cart.inventory_account_id
            && cart.inventory_account_active)
          .flatMap((cart) => data.deployments
            .filter((deployment) => Number(deployment.mobile_cart_id) === Number(cart.id)
              && deployment.status === 'active'
              && activeLocationIds.has(Number(deployment.location_id))
              && new Date(deployment.scheduled_start_at) <= new Date()
              && new Date(deployment.scheduled_end_at) > new Date())
            .map((deployment) => ({
              id: cart.inventory_account_id,
              label: `Cart ${cart.asset_code} · ${deployment.location_name}`,
            })))
        setAssignmentOptions([...branches, ...carts])
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Eligible location options could not be loaded.'))
      })
    return () => {
      active = false
      controller.abort()
    }
  }, [])

  const refresh = async () => {
    setError('')
    setLoading(true)
    try {
      await loadOrders()
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'Orders could not be refreshed.'))
    }
  }

  const startAction = (orderId, type, values = {}) => {
    setError('')
    setSuccess('')
    setAction({ orderId, type, values })
  }

  const changeActionValue = (name, value) => {
    setAction((current) => ({
      ...current,
      values: { ...current.values, [name]: value },
    }))
  }

  const run = async (request, message) => {
    setBusy(true)
    setError('')
    setSuccess('')
    try {
      await request()
      setAction(emptyAction)
      setLoading(true)
      await loadOrders()
      setSuccess(message)
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The operation could not be completed.'))
    } finally {
      setBusy(false)
    }
  }

  const submitAction = async (event, order) => {
    event.preventDefault()
    const { type, values } = action
    const orderId = order.id
    const reason = values.reason?.trim()

    if (['cancel', 'cash-void', 'cash-return', 'refund', 'gcash-reject', 'reassign'].includes(type)
      && !reason) {
      setError('Enter a reason for this operation.')
      return
    }

    if (type === 'cancel') {
      await run(() => api.post(`/manager/orders/${orderId}/cancel`, { reason }), 'Order cancellation recorded.')
    } else if (type === 'reassign') {
      await run(() => api.put(`/manager/orders/${orderId}/assignment`, {
        inventory_account_id: values.inventory_account_id,
        reason,
      }), 'Order location reassigned.')
    } else if (type === 'cash-void') {
      await run(() => api.post(`/manager/pos/orders/${orderId}/void`, {
        cash_return_amount: values.amount,
        reason,
      }), 'POS cash order void recorded.')
    } else if (type === 'cash-return') {
      await run(() => api.post(`/manager/pos/orders/${orderId}/cash-returns`, {
        cash_return_amount: values.amount,
        reason,
      }), 'POS cash return recorded.')
    } else if (type === 'refund') {
      await run(() => api.post(`/manager/orders/${orderId}/refunds`, {
        amount: values.amount,
        reason,
      }), 'GCash refund request recorded.')
    } else if (type === 'gcash-reject') {
      await run(() => api.post(`/payment-attempts/${values.attemptId}/reject`, {
        rejection_reason: reason,
      }), 'GCash attempt rejected.')
    } else if (type === 'assign-delivery') {
      await run(() => api.post(`/orders/${orderId}/delivery-attempts`, {
        contractor_full_name: values.contractor_full_name,
        contractor_mobile_number: values.contractor_mobile_number,
        vehicle_type: values.vehicle_type || null,
        vehicle_plate_number: values.vehicle_plate_number || null,
      }), 'Contractor assignment recorded.')
    } else if (type === 'delivery-outcome') {
      await run(() => api.post(`/delivery-attempts/${values.attemptId}/outcome`, {
        outcome: values.outcome,
        failure_reason: values.outcome === 'failed' ? reason : null,
      }), 'Delivery outcome recorded.')
    } else if (type === 'receipt-confirmation') {
      await run(() => api.post(`/orders/${orderId}/delivery-verifications`, {
        verification_type: 'customer_confirmed',
        contact_method: values.contact_method,
      }), 'Customer receipt confirmation recorded.')
    } else if (type === 'proof-review') {
      await run(() => api.post(`/delivery-verifications/${values.verificationId}/review`, {
        decision: values.decision,
        reason: values.decision === 'rejected' ? reason : null,
      }), 'Delivery proof review recorded.')
    }
  }

  const actionForm = (order) => {
    if (action.orderId !== order.id || !action.type) return null
    const { type, values } = action
    const field = (name, label, options = {}) => (
      <label key={name}>
        {label}
        <input
          className="input"
          maxLength={options.maxLength}
          min={options.min}
          onChange={(event) => changeActionValue(name, event.target.value)}
          required={options.required !== false}
          step={options.step}
          type={options.type || 'text'}
          value={values[name] ?? ''}
        />
      </label>
    )
    const reasonField = () => (
      <label>
        Reason
        <textarea
          className="textarea"
          maxLength={2000}
          onChange={(event) => changeActionValue('reason', event.target.value)}
          required
          value={values.reason ?? ''}
        />
      </label>
    )
    let fields = null
    if (['cancel', 'gcash-reject'].includes(type)) {
      fields = reasonField()
    } else if (type === 'reassign') {
      fields = <>
        <label>
          Eligible location or mobile cart
          <select
            className="select"
            onChange={(event) => changeActionValue('inventory_account_id', event.target.value)}
            required
            value={values.inventory_account_id ?? ''}
          >
            <option value="">Choose destination</option>
            {assignmentOptions.map((option) => (
              <option key={option.id} value={option.id}>{option.label}</option>
            ))}
          </select>
        </label>
        {reasonField()}
      </>
    } else if (['cash-void', 'cash-return', 'refund'].includes(type)) {
      fields = <>
        {field('amount', type === 'refund' ? 'Refund amount (PHP)' : 'Cash returned (PHP)', {
          min: '0.01',
          step: '0.01',
          type: 'number',
        })}
        {reasonField()}
      </>
    } else if (type === 'assign-delivery') {
      fields = <>
        {field('contractor_full_name', 'Contractor full name', { maxLength: 150 })}
        {field('contractor_mobile_number', 'Contractor mobile number', { maxLength: 32 })}
        {field('vehicle_type', 'Vehicle type', { maxLength: 64, required: false })}
        {field('vehicle_plate_number', 'Vehicle plate number', { maxLength: 32, required: false })}
      </>
    } else if (type === 'delivery-outcome') {
      fields = <>
        <label>
          Outcome
          <select
            className="select"
            onChange={(event) => changeActionValue('outcome', event.target.value)}
            required
            value={values.outcome ?? ''}
          >
            <option value="">Choose outcome</option>
            <option value="successful">Successful</option>
            <option value="failed">Failed</option>
          </select>
        </label>
        {values.outcome === 'failed' && reasonField()}
      </>
    } else if (type === 'receipt-confirmation') {
      fields = field('contact_method', 'Customer contact method', { maxLength: 64 })
    } else if (type === 'proof-review') {
      fields = <>
        <label>
          Decision
          <select
            className="select"
            onChange={(event) => changeActionValue('decision', event.target.value)}
            required
            value={values.decision ?? ''}
          >
            <option value="">Choose decision</option>
            <option value="approved">Approve</option>
            <option value="rejected">Reject</option>
          </select>
        </label>
        {values.decision === 'rejected' && reasonField()}
      </>
    }
    return (
      <form className="manager-action-form" onSubmit={(event) => submitAction(event, order)}>
        {fields}
        <div className="manager-action-buttons">
          <button className="button small" disabled={busy} type="submit">Confirm</button>
          <button className="button ghost small" onClick={() => setAction(emptyAction)} type="button">Close</button>
        </div>
      </form>
    )
  }

  const listLoading = loading || filters.search !== debouncedSearch

  return (
    <section className="panel panel-pad">
      <div className="row manager-page-head">
        <div>
          <h2>Order operations</h2>
          <p className="small-text muted">Orders, payment review, delivery attempts, cancellations, and receipts.</p>
        </div>
        <button className="button ghost small" onClick={refresh} type="button">Refresh</button>
      </div>
      <div className="manager-order-filters">
        <label>
          Search
          <input
            className="input"
            onChange={(event) => updateFilter('search', event.target.value)}
            placeholder="Order number or customer"
            value={filters.search}
          />
        </label>
        <label>
          Status
          <select
            className="select"
            onChange={(event) => updateFilter('status', event.target.value)}
            value={filters.status}
          >
            <option value="">All statuses</option>
            {orderStatuses.map((status) => <option key={status} value={status}>{statusLabels[status]}</option>)}
          </select>
        </label>
        <label>
          Channel
          <select
            className="select"
            onChange={(event) => updateFilter('channel', event.target.value)}
            value={filters.channel}
          >
            <option value="">Online and POS</option>
            <option value="online">Online</option>
            <option value="pos">POS</option>
          </select>
        </label>
        <label>
          Payment status
          <select
            className="select"
            onChange={(event) => updateFilter('payment_status', event.target.value)}
            value={filters.payment_status}
          >
            <option value="">All payment states</option>
            {['unpaid', 'pending_verification', 'paid', 'rejected', 'cancelled', 'refunded', 'partially_refunded']
              .map((status) => (
                <option key={status} value={status}>{statusLabels[status] ?? status.replaceAll('_', ' ')}</option>
              ))}
          </select>
        </label>
      </div>
      {listLoading && (
        <p className="small-text muted" role="status">
          {orders.length ? 'Updating orders…' : 'Loading Manager orders…'}
        </p>
      )}
      {error && <p className="form-error" role="alert">{error}</p>}
      {success && <p className="form-success" role="status">{success}</p>}
      {!listLoading && orders.length === 0 && <p className="muted">No matching orders.</p>}
      <div className="manager-order-list">
        {orders.map((order) => {
          const payment = order.payment
          const attempts = order.delivery_attempts ?? []
          const currentDelivery = attempts[attempts.length - 1]
          const cashPaidPos = order.order_channel === 'pos' && payment?.method === 'cash'
            && payment.status === 'paid' && order.status === 'confirmed'
          const completedCashReturn = order.order_channel === 'pos' && payment?.method === 'cash'
            && order.status === 'cancelled'
            && Number(payment.remaining_refundable_amount) > 0
          const proofVerification = (order.delivery_verifications ?? [])
            .find((verification) => verification.verification_type === 'proof_provided'
              && !verification.review)
          const proofProvidedByCashier = Boolean(proofVerification)
          return (
            <article className="manager-order-card" key={order.id}>
              <div className="manager-order-card-head">
                <div>
                  <strong>{order.order_number}</strong>
                  <p className="small-text muted">
                    {order.order_channel.toUpperCase()} · {localDateTime(order.submitted_at)}
                  </p>
                </div>
                <span className="pill yellow">{statusLabels[order.status] ?? order.status}</span>
              </div>
              <div className="manager-order-meta">
                <span>{order.customer_profile?.full_name ?? 'Walk-in customer'}</span>
                <span>{order.assigned_location?.name ?? 'Location unavailable'}</span>
                {order.assigned_mobile_cart && <span>Cart {order.assigned_mobile_cart.asset_code}</span>}
                <strong>{peso.format(Number(order.final_total_snapshot))}</strong>
              </div>
              {order.order_channel === 'online' && order.customer_address && (
                <p className="small-text">
                  Delivery address: {order.customer_address.full_address}
                  {order.customer_address.barangay?.name ? ` · ${order.customer_address.barangay.name}` : ''}
                  {order.customer_address.landmark ? ` · Near ${order.customer_address.landmark}` : ''}
                </p>
              )}
              <p className="small-text muted">
                Payment: {payment?.method?.toUpperCase() ?? '—'} · {String(order.payment_status).replaceAll('_', ' ')}
              </p>
              <ul className="manager-order-items">
                {order.items.map((item) => (
                  <li key={item.id}>
                    <span>{item.quantity} × {item.product_name_snapshot}</span>
                    <span>{peso.format(Number(item.line_total_snapshot))}</span>
                  </li>
                ))}
              </ul>

              {payment?.attempts?.map((attempt) => (
                <div className="manager-subrecord" key={attempt.id}>
                  <span>GCash {attempt.gcash_reference || 'attempt'} · {attempt.status.replaceAll('_', ' ')}</span>
                  {attempt.method === 'gcash' && (
                    <a
                      className="text-button"
                      href={`/api/payment-attempts/${attempt.id}/evidence`}
                      rel="noreferrer"
                      target="_blank"
                    >
                      View private evidence
                    </a>
                  )}
                  {attempt.status === 'pending_verification' && (
                    <>
                      <button
                        className="button small"
                        disabled={busy}
                        onClick={() => run(
                          () => api.post(`/payment-attempts/${attempt.id}/approve`),
                          'GCash payment approved.',
                        )}
                        type="button"
                      >
                        Approve payment
                      </button>
                      <button
                        className="button ghost small"
                        onClick={() => startAction(order.id, 'gcash-reject', { attemptId: attempt.id })}
                        type="button"
                      >
                        Reject payment
                      </button>
                    </>
                  )}
                </div>
              ))}

              {attempts.map((delivery) => (
                <div className="manager-subrecord" key={delivery.id}>
                  <span>
                    Delivery attempt {delivery.attempt_number}: {delivery.outcome ?? 'in progress'}
                    {delivery.contractor_assignment
                      ? ` · ${delivery.contractor_assignment.contractor_full_name}`
                      : ''}
                  </span>
                  {!delivery.contractor_assignment?.pickup_recorded_at
                    && order.status === 'ready'
                    && delivery.outcome === null && (
                      <button
                        className="button ghost small"
                        disabled={busy}
                        onClick={() => run(
                          () => api.post(`/delivery-attempts/${delivery.id}/pickup`),
                          'Contractor pickup recorded.',
                        )}
                        type="button"
                      >
                        Record pickup
                      </button>
                  )}
                  {delivery.contractor_assignment?.pickup_recorded_at
                    && order.status === 'out_for_delivery'
                    && delivery.outcome === null && (
                      <button
                        className="button ghost small"
                        onClick={() => startAction(order.id, 'delivery-outcome', { attemptId: delivery.id })}
                        type="button"
                      >
                        Record outcome
                      </button>
                  )}
                </div>
              ))}

              <div className="manager-order-actions">
                {order.status === 'confirmed' && (
                  <button
                    className="button small"
                    disabled={busy}
                    onClick={() => run(
                      () => api.patch(`/orders/${order.id}/status`, { status: 'preparing' }),
                      'Order preparation started.',
                    )}
                    type="button"
                  >
                    Start preparation
                  </button>
                )}
                {order.order_channel === 'online'
                  && ['pending_payment', 'confirmed'].includes(order.status) && (
                    <button
                      className="button ghost small"
                      onClick={() => startAction(order.id, 'reassign')}
                      type="button"
                    >
                      Reassign location
                    </button>
                )}
                {order.status === 'preparing' && (
                  <button
                    className="button small"
                    disabled={busy}
                    onClick={() => run(
                      () => api.patch(`/orders/${order.id}/status`, { status: 'ready' }),
                      'Order marked ready.',
                    )}
                    type="button"
                  >
                    Mark ready
                  </button>
                )}
                {order.order_channel === 'online'
                  && ((order.status === 'ready'
                    && (!currentDelivery || currentDelivery.outcome !== null))
                    || (order.status === 'delivery_failed'
                      && attempts.length === 1
                      && currentDelivery?.outcome === 'failed')) && (
                    <button
                      className="button ghost small"
                      onClick={() => startAction(order.id, 'assign-delivery')}
                      type="button"
                    >
                      {order.status === 'delivery_failed' ? 'Authorize redelivery & assign contractor' : 'Assign contractor'}
                    </button>
                )}
                {order.status === 'out_for_delivery' && payment?.status === 'paid'
                  && !(order.delivery_verifications ?? []).some((verification) => verification.verification_type === 'customer_confirmed') && (
                    <button
                      className="button ghost small"
                      onClick={() => startAction(order.id, 'receipt-confirmation')}
                      type="button"
                    >
                      Record customer confirmation
                    </button>
                )}
                {order.status === 'out_for_delivery'
                  && payment?.method === 'cod'
                  && payment.status === 'unpaid'
                  && attempts.some((delivery) => delivery.outcome === 'successful') && (
                    <button
                      className="button small"
                      disabled={busy}
                      onClick={() => run(
                        () => api.post(`/orders/${order.id}/cod-confirm`),
                        'COD collection confirmed.',
                      )}
                      type="button"
                    >
                      Confirm COD cash collected
                    </button>
                )}
                {proofProvidedByCashier && (
                  <button
                    className="button ghost small"
                    onClick={() => startAction(order.id, 'proof-review', { verificationId: proofVerification.id })}
                    type="button"
                  >
                    Review delivery proof
                  </button>
                )}
                {payment?.method === 'gcash'
                  && ['paid', 'partially_refunded'].includes(payment.status)
                  && !['cancelled', 'expired'].includes(order.status) && (
                    <button
                      className="button ghost small"
                      onClick={() => startAction(order.id, 'refund')}
                      type="button"
                    >
                      Request GCash refund
                    </button>
                )}
                {cashPaidPos && (
                  <button
                    className="button ghost small"
                    onClick={() => startAction(order.id, 'cash-void')}
                    type="button"
                  >
                    Void and record cash return
                  </button>
                )}
                {completedCashReturn && (
                  <button
                    className="button ghost small"
                    onClick={() => startAction(order.id, 'cash-return')}
                    type="button"
                  >
                    Record cash return
                  </button>
                )}
                {(order.status === 'confirmed' || order.status === 'delivery_failed')
                  && !(order.order_channel === 'pos' && payment?.method === 'cash') && (
                    <button
                      className="button ghost small"
                      onClick={() => startAction(order.id, 'cancel')}
                      type="button"
                    >
                      Cancel order
                    </button>
                )}
                {order.status === 'completed' && order.payment_status === 'paid' && (
                  <a
                    className="button ghost small"
                    href={`/api/orders/${order.id}/receipt`}
                    rel="noreferrer"
                    target="_blank"
                  >
                    Download receipt
                  </a>
                )}
              </div>
              {actionForm(order)}
              {order.status_history?.length > 0 && (
                <details className="manager-order-history">
                  <summary>Status history</summary>
                  <ul>
                    {order.status_history.map((entry) => (
                      <li key={entry.id}>
                        {entry.from_status ?? 'Created'} → {entry.to_status} · {localDateTime(entry.occurred_at)}
                        {entry.reason ? ` · ${entry.reason}` : ''}
                      </li>
                    ))}
                  </ul>
                </details>
              )}
              {order.assignment_history?.length > 0 && (
                <details className="manager-order-history">
                  <summary>Location assignment history</summary>
                  <ul>
                    {order.assignment_history.map((entry) => (
                      <li key={entry.id}>
                        Location {entry.previous_location_id ?? '—'} → {entry.new_location_id}
                        {entry.new_mobile_cart_id ? ` · Cart ${entry.new_mobile_cart_id}` : ''}
                        {' · '}{entry.assignment_method.replaceAll('_', ' ')}
                        {' · '}{localDateTime(entry.occurred_at)}
                        {entry.reason ? ` · ${entry.reason}` : ''}
                      </li>
                    ))}
                  </ul>
                </details>
              )}
            </article>
          )
        })}
      </div>
      {pagination.total > 0 && (
        <div className="manager-action-buttons">
          <span className="small-text muted">
            Page {pagination.current_page} of {pagination.last_page} · {pagination.total} orders
          </span>
          <button
            className="button ghost small"
            disabled={loading || pagination.current_page <= 1}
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
            disabled={loading || pagination.current_page >= pagination.last_page}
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
