import { useCallback, useEffect, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, localDateTime, peso } from '../pos/posHelpers.js'

const initialForm = () => ({
  id: null,
  code: '',
  name: '',
  type: 'product',
  discount_type: 'percentage',
  discount_value: '',
  maximum_discount: '',
  minimum_eligible_subtotal: '0.00',
  total_usage_limit: '',
  per_customer_usage_limit: '',
  customer_scope: 'all',
  eligible_customer_ids: [],
  eligible_product_ids: [],
  starts_at: new Date(Date.now() + 8 * 60 * 60 * 1000).toISOString().slice(0, 16),
  ends_at: '',
  is_active: true,
})

function manilaDateTime(value) {
  if (!value) return ''
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Manila',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(new Date(value))
  const values = Object.fromEntries(parts.map(({ type, value: part }) => [type, part]))
  return `${values.year}-${values.month}-${values.day}T${values.hour}:${values.minute}`
}

export default function ManagerPromotionsPage() {
  const [promotions, setPromotions] = useState([])
  const [products, setProducts] = useState([])
  const [form, setForm] = useState(initialForm)
  const [customerQuery, setCustomerQuery] = useState('')
  const [customerResults, setCustomerResults] = useState([])
  const [usageHistory, setUsageHistory] = useState(null)
  const [usageLoading, setUsageLoading] = useState(false)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')

  const loadData = useCallback(async () => {
    const [promotionResponse, productResponse] = await Promise.all([
      api.get('/manager/promotions'),
      api.get('/products', { params: { per_page: 48 } }),
    ])
    setPromotions(promotionResponse.data.promotions)
    setProducts(productResponse.data.products.data)
  }, [])

  useEffect(() => {
    let active = true
    Promise.all([
      api.get('/manager/promotions'),
      api.get('/products', { params: { per_page: 48 } }),
    ])
      .then(([promotionResponse, productResponse]) => {
        if (!active) return
        setPromotions(promotionResponse.data.promotions)
        setProducts(productResponse.data.products.data)
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Promotions could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => { active = false }
  }, [])

  useEffect(() => {
    let active = true
    if (customerQuery.trim().length < 3) {
      return () => { active = false }
    }
    api.get('/pos/customers', { params: { query: customerQuery.trim() } })
      .then(({ data }) => {
        if (active) setCustomerResults(data.customers)
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Customer search failed.'))
      })
    return () => { active = false }
  }, [customerQuery])

  const update = (name, value) => setForm((current) => ({ ...current, [name]: value }))

  const edit = (promotion) => {
    setError('')
    setSuccess('')
    setCustomerResults([])
    setForm({
      id: promotion.id,
      code: promotion.code,
      name: promotion.name,
      type: promotion.type,
      discount_type: promotion.discount_type,
      discount_value: promotion.discount_value,
      maximum_discount: promotion.maximum_discount ?? '',
      minimum_eligible_subtotal: promotion.minimum_eligible_subtotal,
      total_usage_limit: promotion.total_usage_limit ?? '',
      per_customer_usage_limit: promotion.per_customer_usage_limit ?? '',
      customer_scope: promotion.customer_scope,
      eligible_customer_ids: (promotion.eligible_customers ?? []).map((customer) => ({
        id: customer.id,
        full_name: customer.full_name,
        mobile_number: customer.mobile_number,
      })),
      eligible_product_ids: (promotion.products ?? []).map((product) => product.id),
      starts_at: manilaDateTime(promotion.starts_at),
      ends_at: manilaDateTime(promotion.ends_at),
      is_active: promotion.is_active,
    })
  }

  const toggleProduct = (productId) => {
    setForm((current) => ({
      ...current,
      eligible_product_ids: current.eligible_product_ids.includes(productId)
        ? current.eligible_product_ids.filter((id) => id !== productId)
        : [...current.eligible_product_ids, productId],
    }))
  }

  const selectCustomer = (customer) => {
    setForm((current) => ({
      ...current,
      eligible_customer_ids: current.eligible_customer_ids.some((item) => item.id === customer.customer_profile_id)
        ? current.eligible_customer_ids
        : [...current.eligible_customer_ids, {
          id: customer.customer_profile_id,
          full_name: customer.full_name,
          mobile_number: customer.mobile_number,
        }],
    }))
    setCustomerQuery('')
    setCustomerResults([])
  }

  const updateCustomerQuery = (value) => {
    setCustomerQuery(value)
    if (value.trim().length < 3) setCustomerResults([])
  }

  const removeCustomer = (customerId) => {
    setForm((current) => ({
      ...current,
      eligible_customer_ids: current.eligible_customer_ids.filter((customer) => customer.id !== customerId),
    }))
  }

  const loadUsageHistory = async (promotionId, page = 1) => {
    setUsageLoading(true)
    setError('')
    try {
      const { data } = await api.get(`/manager/promotions/${promotionId}/usages`, {
        params: { page },
      })
      setUsageHistory({ promotionId, ...data.usages })
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'Promotion usage history could not be loaded.'))
    } finally {
      setUsageLoading(false)
    }
  }

  const save = async (event) => {
    event.preventDefault()
    setBusy(true)
    setError('')
    setSuccess('')
    const payload = {
      ...form,
      discount_value: form.type === 'free_delivery' ? '0.00' : form.discount_value,
      maximum_discount: form.type === 'product' && form.discount_type === 'percentage'
        ? form.maximum_discount
        : null,
      total_usage_limit: form.total_usage_limit || null,
      per_customer_usage_limit: form.per_customer_usage_limit || null,
      eligible_customer_ids: form.eligible_customer_ids.map((customer) => customer.id),
      eligible_product_ids: form.type === 'product' ? form.eligible_product_ids : [],
      ends_at: form.ends_at || null,
    }
    try {
      if (form.id) {
        await api.put(`/manager/promotions/${form.id}`, payload)
      } else {
        await api.post('/manager/promotions', payload)
      }
      await loadData()
      setForm(initialForm())
      setSuccess('Promotion saved.')
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'Promotion could not be saved.'))
    } finally {
      setBusy(false)
    }
  }

  if (loading) {
    return <section className="panel panel-pad"><p role="status">Loading promotions…</p></section>
  }

  return (
    <div className="manager-forms">
      <section className="panel panel-pad">
        <div className="row manager-page-head">
          <div>
            <h2>Online promotions</h2>
            <p className="small-text muted">Promotions apply to online orders only. POS orders never use these offers.</p>
          </div>
          <button className="button ghost small" onClick={() => setForm(initialForm())} type="button">New promotion</button>
        </div>
        {error && <p className="form-error" role="alert">{error}</p>}
        {success && <p className="form-success" role="status">{success}</p>}
        <div className="manager-promotion-list">
          {promotions.map((promotion) => (
            <article className="manager-order-card" key={promotion.id}>
              <div className="manager-order-card-head">
                <div>
                  <strong>{promotion.code} · {promotion.name}</strong>
                  <p className="small-text muted">
                    {promotion.type.replaceAll('_', ' ')} · {promotion.usages_count} uses
                  </p>
                </div>
                <span className={`pill ${promotion.is_active ? 'green' : 'yellow'}`}>
                  {promotion.is_active ? 'Active' : 'Inactive'}
                </span>
              </div>
              <p className="small-text">
                Minimum {peso.format(Number(promotion.minimum_eligible_subtotal))}
                {promotion.type === 'product' ? ` · ${promotion.discount_type} ${promotion.discount_value}` : ''}
              </p>
              <div className="manager-order-actions">
                <button className="button ghost small" onClick={() => edit(promotion)} type="button">Edit promotion</button>
                <button
                  className="button ghost small"
                  disabled={usageLoading}
                  onClick={() => {
                    if (usageHistory?.promotionId === promotion.id) {
                      setUsageHistory(null)
                    } else {
                      loadUsageHistory(promotion.id)
                    }
                  }}
                  type="button"
                >
                  {usageHistory?.promotionId === promotion.id ? 'Hide usage history' : 'Usage history'}
                </button>
              </div>
              {usageHistory?.promotionId === promotion.id && (
                <div className="manager-order-history">
                  <strong>Redemptions ({usageHistory.total})</strong>
                  {usageHistory.data.length === 0 && <p className="muted">No redemptions recorded.</p>}
                  <ul>
                    {usageHistory.data.map((usage) => (
                      <li key={usage.id}>
                        {usage.order_number} · {usage.customer_name} · {localDateTime(usage.used_at)}
                        {' · '}{usage.order_status.replaceAll('_', ' ')}
                        {' · Discount '}{peso.format(Number(usage.discount_amount_snapshot))}
                      </li>
                    ))}
                  </ul>
                  <div className="manager-action-buttons">
                    <button
                      className="button ghost small"
                      disabled={usageLoading || usageHistory.current_page <= 1}
                      onClick={() => loadUsageHistory(promotion.id, usageHistory.current_page - 1)}
                      type="button"
                    >
                      Previous
                    </button>
                    <span className="small-text muted">
                      Page {usageHistory.current_page} of {usageHistory.last_page}
                    </span>
                    <button
                      className="button ghost small"
                      disabled={usageLoading || usageHistory.current_page >= usageHistory.last_page}
                      onClick={() => loadUsageHistory(promotion.id, usageHistory.current_page + 1)}
                      type="button"
                    >
                      Next
                    </button>
                  </div>
                </div>
              )}
            </article>
          ))}
          {!promotions.length && <p className="muted">No promotions have been configured.</p>}
        </div>
      </section>

      <section className="panel panel-pad">
        <h2>{form.id ? 'Edit promotion' : 'Create promotion'}</h2>
        <form className="manager-form" onSubmit={save}>
          <div className="manager-form-grid">
            <label>
              Promotion code
              <input className="input" maxLength={64} onChange={(event) => update('code', event.target.value)} required value={form.code} />
            </label>
            <label>
              Name
              <input className="input" maxLength={150} onChange={(event) => update('name', event.target.value)} required value={form.name} />
            </label>
            <label>
              Promotion type
              <select
                className="select"
                onChange={(event) => {
                  const type = event.target.value
                  setForm((current) => ({
                    ...current,
                    type,
                    discount_type: type === 'product' ? 'percentage' : 'free_delivery',
                    discount_value: type === 'product' ? '' : '0.00',
                    eligible_product_ids: type === 'product' ? current.eligible_product_ids : [],
                  }))
                }}
                value={form.type}
              >
                <option value="product">Product discount</option>
                <option value="free_delivery">Free delivery</option>
              </select>
            </label>
            {form.type === 'product' && <>
              <label>
                Discount type
                <select
                  className="select"
                  onChange={(event) => setForm((current) => ({
                    ...current,
                    discount_type: event.target.value,
                    maximum_discount: event.target.value === 'percentage' ? current.maximum_discount : '',
                  }))}
                  value={form.discount_type}
                >
                  <option value="percentage">Percentage</option>
                  <option value="fixed_amount">Fixed amount</option>
                </select>
              </label>
              <label>
                Discount value
                <input
                  className="input"
                  min="0.01"
                  onChange={(event) => update('discount_value', event.target.value)}
                  required
                  step="0.01"
                  type="number"
                  value={form.discount_value}
                />
              </label>
              {form.discount_type === 'percentage' && (
                <label>
                  Maximum discount (PHP)
                  <input
                    className="input"
                    min="0.01"
                    onChange={(event) => update('maximum_discount', event.target.value)}
                    required
                    step="0.01"
                    type="number"
                    value={form.maximum_discount}
                  />
                </label>
              )}
            </>}
            <label>
              Minimum eligible subtotal (PHP)
              <input
                className="input"
                min="0"
                onChange={(event) => update('minimum_eligible_subtotal', event.target.value)}
                required
                step="0.01"
                type="number"
                value={form.minimum_eligible_subtotal}
              />
            </label>
            <label>
              Total usage limit
              <input
                className="input"
                min="1"
                onChange={(event) => update('total_usage_limit', event.target.value)}
                step="1"
                type="number"
                value={form.total_usage_limit}
              />
            </label>
            <label>
              Per-customer usage limit
              <input
                className="input"
                min="1"
                onChange={(event) => update('per_customer_usage_limit', event.target.value)}
                step="1"
                type="number"
                value={form.per_customer_usage_limit}
              />
            </label>
            <label>
              Starts (Asia/Manila)
              <input className="input" onChange={(event) => update('starts_at', event.target.value)} required type="datetime-local" value={form.starts_at} />
            </label>
            <label>
              Ends (optional, Asia/Manila)
              <input className="input" onChange={(event) => update('ends_at', event.target.value)} type="datetime-local" value={form.ends_at} />
            </label>
            <label>
              Customer eligibility
              <select
                className="select"
                onChange={(event) => update('customer_scope', event.target.value)}
                value={form.customer_scope}
              >
                <option value="all">All customers</option>
                <option value="selected">Selected customers</option>
              </select>
            </label>
            {form.id && (
              <label className="address-choice">
                <input checked={form.is_active} onChange={(event) => update('is_active', event.target.checked)} type="checkbox" />
                <span>Promotion is active</span>
              </label>
            )}
          </div>

          {form.type === 'product' && (
            <fieldset className="manager-option-list">
              <legend>Eligible products</legend>
              {products.map((product) => (
                <label className="address-choice" key={product.id}>
                  <input
                    checked={form.eligible_product_ids.includes(product.id)}
                    onChange={() => toggleProduct(product.id)}
                    type="checkbox"
                  />
                  <span>{product.name}</span>
                </label>
              ))}
            </fieldset>
          )}

          {form.customer_scope === 'selected' && (
            <div className="manager-customer-picker">
              <label>
                Find customer by name, email, or mobile
                <input className="input" onChange={(event) => updateCustomerQuery(event.target.value)} value={customerQuery} />
              </label>
              {customerResults.map((customer) => (
                <button
                  className="manager-customer-option"
                  key={customer.customer_profile_id}
                  onClick={() => selectCustomer(customer)}
                  type="button"
                >
                  {customer.full_name} · {customer.mobile_number ?? customer.email}
                </button>
              ))}
              <div className="manager-selected-customers">
                {form.eligible_customer_ids.map((customer) => (
                  <button
                    className="button ghost small"
                    key={customer.id}
                    onClick={() => removeCustomer(customer.id)}
                    type="button"
                  >
                    {customer.full_name} ×
                  </button>
                ))}
              </div>
            </div>
          )}
          <div className="manager-action-buttons">
            <button className="button" disabled={busy} type="submit">{busy ? 'Saving…' : 'Save promotion'}</button>
            {form.id && <button className="button ghost" onClick={() => setForm(initialForm())} type="button">Cancel edit</button>}
          </div>
        </form>
      </section>
    </div>
  )
}
