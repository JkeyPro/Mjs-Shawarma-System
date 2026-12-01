import { useCallback, useEffect, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, localDateTime } from '../pos/posHelpers.js'

export default function ManagerInventoryPage() {
  const [inventory, setInventory] = useState({
    accounts: [],
    balances: [],
    transactions: [],
    ingredients: [],
  })
  const [search, setSearch] = useState('')
  const [accountId, setAccountId] = useState('')
  const [operation, setOperation] = useState('receipt')
  const [movement, setMovement] = useState({
    inventory_account_id: '',
    source_inventory_account_id: '',
    target_inventory_account_id: '',
    ingredient_id: '',
    quantity: '',
    counted_quantity: '',
    reason: '',
  })
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')

  const loadInventory = useCallback(async () => {
    const params = {}
    if (search.trim()) params.search = search.trim()
    if (accountId) params.inventory_account_id = accountId
    const { data } = await api.get('/manager/inventory', { params })
    setInventory(data)
  }, [accountId, search])

  useEffect(() => {
    let active = true
    const params = {}
    if (search.trim()) params.search = search.trim()
    if (accountId) params.inventory_account_id = accountId
    api.get('/manager/inventory', { params })
      .then(({ data }) => {
        if (active) setInventory(data)
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Inventory could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => { active = false }
  }, [accountId, search])

  const refresh = async () => {
    setError('')
    try {
      await loadInventory()
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'Inventory could not be refreshed.'))
    }
  }

  const submitMovement = async (event) => {
    event.preventDefault()
    setError('')
    setNotice('')
    setSaving(true)

    const endpoints = {
      receipt: '/manager/inventory/receipts',
      transfer: '/manager/inventory/transfers',
      adjustment: '/manager/inventory/adjustments',
    }
    const payload = {
      ingredient_id: movement.ingredient_id,
      reason: movement.reason,
    }
    if (operation === 'receipt') {
      payload.inventory_account_id = movement.inventory_account_id
      payload.quantity = movement.quantity
    } else if (operation === 'transfer') {
      payload.source_inventory_account_id = movement.source_inventory_account_id
      payload.target_inventory_account_id = movement.target_inventory_account_id
      payload.quantity = movement.quantity
    } else {
      payload.inventory_account_id = movement.inventory_account_id
      payload.counted_quantity = movement.counted_quantity
    }

    try {
      const { data } = await api.post(endpoints[operation], payload)
      setNotice(data.message ?? 'Inventory movement recorded.')
      setMovement((previous) => ({
        ...previous,
        quantity: '',
        counted_quantity: '',
        reason: '',
      }))
      try {
        await loadInventory()
      } catch (requestError) {
        setError(`Movement recorded, but balances could not be refreshed: ${apiErrorMessage(requestError, 'Refresh failed.')}`)
      }
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'Inventory movement could not be recorded.'))
    } finally {
      setSaving(false)
    }
  }

  if (loading) {
    return <section className="panel panel-pad"><p role="status">Loading inventory…</p></section>
  }

  const accountLabel = (account) => account.location_name
    ?? `Mobile cart ${account.mobile_cart_code}`
  const activeAccounts = inventory.accounts.filter((account) => account.is_active)

  return (
    <div className="manager-forms">
      <section className="panel panel-pad">
        <h2>Record stock movement</h2>
        <p className="small-text muted">
          Manager-only actions are recorded in the append-only inventory ledger. Transfers use available stock and cannot consume order reservations.
        </p>
        <form className="manager-order-filters" onSubmit={submitMovement}>
          <label>
            Movement
            <select
              className="select"
              onChange={(event) => setOperation(event.target.value)}
              value={operation}
            >
              <option value="receipt">Receive stock</option>
              <option value="transfer">Transfer stock</option>
              <option value="adjustment">Adjust physical count</option>
            </select>
          </label>
          {operation === 'transfer' ? (
            <>
              <label>
                From account
                <select
                  className="select"
                  onChange={(event) => setMovement({ ...movement, source_inventory_account_id: event.target.value })}
                  required
                  value={movement.source_inventory_account_id}
                >
                  <option value="">Select source</option>
                  {activeAccounts.map((account) => (
                    <option key={account.id} value={account.id}>
                      #{account.id} · {accountLabel(account)}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                To account
                <select
                  className="select"
                  onChange={(event) => setMovement({ ...movement, target_inventory_account_id: event.target.value })}
                  required
                  value={movement.target_inventory_account_id}
                >
                  <option value="">Select destination</option>
                  {activeAccounts.map((account) => (
                    <option key={account.id} value={account.id}>
                      #{account.id} · {accountLabel(account)}
                    </option>
                  ))}
                </select>
              </label>
            </>
          ) : (
            <label>
              Inventory account
              <select
                className="select"
                onChange={(event) => setMovement({ ...movement, inventory_account_id: event.target.value })}
                required
                value={movement.inventory_account_id}
              >
                <option value="">Select account</option>
                {activeAccounts.map((account) => (
                  <option key={account.id} value={account.id}>
                    #{account.id} · {accountLabel(account)}
                  </option>
                ))}
              </select>
            </label>
          )}
          <label>
            Ingredient
            <select
              className="select"
              onChange={(event) => setMovement({ ...movement, ingredient_id: event.target.value })}
              required
              value={movement.ingredient_id}
            >
              <option value="">Select ingredient</option>
              {inventory.ingredients.map((ingredient) => (
                <option key={ingredient.id} value={ingredient.id}>
                  {ingredient.name} ({ingredient.unit})
                </option>
              ))}
            </select>
          </label>
          {operation === 'adjustment' ? (
            <label>
              Counted on-hand quantity
              <input
                className="input"
                inputMode="decimal"
                onChange={(event) => setMovement({ ...movement, counted_quantity: event.target.value })}
                pattern="[0-9]+([.][0-9]{1,6})?"
                placeholder="0.000000"
                required
                value={movement.counted_quantity}
              />
            </label>
          ) : (
            <label>
              Quantity to {operation === 'receipt' ? 'receive' : 'transfer'}
              <input
                className="input"
                inputMode="decimal"
                onChange={(event) => setMovement({ ...movement, quantity: event.target.value })}
                pattern="[0-9]+([.][0-9]{1,6})?"
                placeholder="0.000000"
                required
                value={movement.quantity}
              />
            </label>
          )}
          <label>
            Reason
            <textarea
              className="input"
              onChange={(event) => setMovement({ ...movement, reason: event.target.value })}
              required
              rows="2"
              value={movement.reason}
            />
          </label>
          <button
            className="button primary"
            disabled={saving
              || !inventory.ingredients.length
              || (operation === 'transfer' ? activeAccounts.length < 2 : !activeAccounts.length)}
            type="submit"
          >
            {saving ? 'Saving…' : 'Record movement'}
          </button>
        </form>
        {error && <p className="form-error" role="alert">{error}</p>}
        {notice && <p className="manager-note" role="status">{notice}</p>}
        {!activeAccounts.length && <p className="muted">No active inventory accounts are available.</p>}
        {!inventory.ingredients.length && <p className="muted">No active ingredients are available.</p>}
      </section>
      <section className="panel panel-pad">
        <div className="row manager-page-head">
          <div>
            <h2>Inventory balances</h2>
            <p className="small-text muted">Current on-hand, reserved, and available ingredient quantities across inventory accounts.</p>
          </div>
          <button className="button ghost small" onClick={refresh} type="button">Refresh</button>
        </div>
        <div className="manager-order-filters">
          <label>
            Search location or ingredient
            <input className="input" onChange={(event) => setSearch(event.target.value)} value={search} />
          </label>
          <label>
            Inventory account
            <select className="select" onChange={(event) => setAccountId(event.target.value)} value={accountId}>
              <option value="">All accounts</option>
              {inventory.accounts.map((account) => (
                <option key={account.id} value={account.id}>
                  #{account.id} · {accountLabel(account)}
                </option>
              ))}
            </select>
          </label>
        </div>
        {!inventory.balances.length && <p className="muted">No inventory balances match this filter.</p>}
        <div className="table-wrap manager-table-wrap">
          <table>
            <thead>
              <tr>
                <th>Inventory account</th>
                <th>Ingredient</th>
                <th>On hand</th>
                <th>Reserved</th>
                <th>Available</th>
                <th>Updated</th>
              </tr>
            </thead>
            <tbody>
              {inventory.balances.map((balance) => (
                <tr key={`${balance.inventory_account_id}-${balance.ingredient_id}`}>
                  <td>#{balance.inventory_account_id} · {balance.location_name ?? `Cart ${balance.mobile_cart_code}`}</td>
                  <td>{balance.ingredient_name} <span className="small-text muted">({balance.ingredient_code})</span></td>
                  <td>{balance.on_hand_quantity} {balance.unit}</td>
                  <td>{balance.reserved_quantity} {balance.unit}</td>
                  <td><strong>{balance.available_quantity} {balance.unit}</strong></td>
                  <td>{localDateTime(balance.updated_at)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>
      <section className="panel panel-pad">
        <h2>Recent inventory ledger</h2>
        <p className="small-text muted">Latest 100 recorded inventory transactions; ledger entries are not editable here.</p>
        {!inventory.transactions.length && <p className="muted">No inventory transactions recorded.</p>}
        <div className="manager-order-list">
          {inventory.transactions.map((transaction) => (
            <article className="manager-order-card" key={transaction.id}>
              <div className="manager-order-card-head">
                <strong>{transaction.transaction_type.replaceAll('_', ' ')} · {transaction.ingredient_name}</strong>
                <span>{transaction.quantity_change} {transaction.unit}</span>
              </div>
              <p className="small-text muted">
                Account #{transaction.inventory_account_id} · {transaction.location_name ?? `Cart ${transaction.mobile_cart_code}`}
                {' · '}{localDateTime(transaction.occurred_at)}
                {transaction.movement_reference ? ` · Movement ${transaction.movement_reference}` : ''}
              </p>
              <p className="small-text">
                On hand {transaction.on_hand_before} → {transaction.on_hand_after}
                {' · '}Reserved {transaction.reserved_before} → {transaction.reserved_after}
                {transaction.reason ? ` · ${transaction.reason}` : ''}
              </p>
            </article>
          ))}
        </div>
      </section>
    </div>
  )
}
