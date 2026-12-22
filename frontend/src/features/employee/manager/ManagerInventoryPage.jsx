import { useCallback, useEffect, useRef, useState } from 'react'
import { api, isRequestCancelled } from '../../../api/client.js'
import { apiErrorMessage, localDateTime } from '../pos/posHelpers.js'
import useDebouncedValue from '../../../hooks/useDebouncedValue.js'

const isMainBranch = (account) => account.location_type === 'permanent_branch'
  && !account.mobile_cart_id
  && account.location_status !== 'closed'
  && account.location_name?.trim().toLowerCase() === 'visayan village'

export default function ManagerInventoryPage() {
  const [inventory, setInventory] = useState({
    accounts: [],
    balances: [],
    transactions: [],
    ingredients: [],
  })
  const [search, setSearch] = useState('')
  const debouncedSearch = useDebouncedValue(search, 300)
  const [accountId, setAccountId] = useState('')
  const [filterAccountId, setFilterAccountId] = useState('')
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
  const inventoryController = useRef(null)
  const defaultLocationApplied = useRef(false)

  const loadInventory = useCallback(async () => {
    const params = {}
    if (debouncedSearch.trim()) params.search = debouncedSearch.trim()
    if (filterAccountId) params.inventory_account_id = filterAccountId
    const controller = new AbortController()
    inventoryController.current?.abort()
    inventoryController.current = controller
    try {
      const { data } = await api.get('/manager/inventory', { params, signal: controller.signal })
      if (controller.signal.aborted || inventoryController.current !== controller) return
      setInventory(data)
    } finally {
      if (inventoryController.current === controller) {
        inventoryController.current = null
        if (!controller.signal.aborted) setLoading(false)
      }
    }
  }, [filterAccountId, debouncedSearch])

  useEffect(() => {
    let active = true
    const params = {}
    if (debouncedSearch.trim()) params.search = debouncedSearch.trim()
    if (filterAccountId) params.inventory_account_id = filterAccountId
    const controller = new AbortController()
    inventoryController.current?.abort()
    inventoryController.current = controller
    api.get('/manager/inventory', { params, signal: controller.signal })
      .then(({ data }) => {
        if (!active || controller.signal.aborted || inventoryController.current !== controller) return
        setInventory(data)
        if (!defaultLocationApplied.current) {
          defaultLocationApplied.current = true
          const visayanVillageMainBranch = data.accounts.find((account) =>
            account.is_active && isMainBranch(account))
          if (visayanVillageMainBranch) {
            const mainBranchId = String(visayanVillageMainBranch.id)
            setAccountId(mainBranchId)
            setMovement((current) => ({
              ...current,
              inventory_account_id: mainBranchId,
            }))
          }
        }
      })
      .catch((requestError) => {
        if (active && !controller.signal.aborted) {
          setError(apiErrorMessage(requestError, 'Inventory could not be loaded.'))
        }
      })
      .finally(() => {
        if (inventoryController.current === controller) {
          inventoryController.current = null
          if (!controller.signal.aborted) setLoading(false)
        }
    })
    return () => {
      active = false
      inventoryController.current?.abort()
    }
  }, [filterAccountId, debouncedSearch])

  const refresh = async () => {
    setError('')
    setLoading(true)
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
      payload.source_inventory_account_id = sourceAccountId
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
      setLoading(true)
      try {
        await loadInventory()
      } catch (requestError) {
        if (!isRequestCancelled(requestError)) {
          setError(`Movement recorded, but balances could not be refreshed: ${apiErrorMessage(requestError, 'Refresh failed.')}`)
        }
      }
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'Inventory movement could not be recorded.'))
    } finally {
      setSaving(false)
    }
  }

  const listLoading = loading || search !== debouncedSearch
  const accountLabel = (account) => account.mobile_cart_id
    ? `${account.mobile_cart_name ?? `Mobile cart ${account.mobile_cart_code}`} · ${account.mobile_cart_code}`
    : isMainBranch(account)
      ? `${account.location_name} · Main branch`
      : account.location_type === 'permanent_branch'
        ? `${account.location_name} · Branch`
      : account.location_name
  const mobileCartAccounts = inventory.accounts.filter((account) => account.mobile_cart_id && account.is_active)
  const mainBranchAccounts = inventory.accounts.filter((account) => account.location_type === 'permanent_branch'
    && account.location_status !== 'closed'
    && !account.mobile_cart_id
    && account.is_active)
  const defaultMainBranch = mainBranchAccounts.find(isMainBranch) ?? mainBranchAccounts[0]
  const sourceAccountId = movement.source_inventory_account_id || String(defaultMainBranch?.id ?? '')
  const selectedCartAccount = mobileCartAccounts.find((account) => Number(account.id) === Number(accountId))
  const mobileCartBalance = (accountId) => inventory.balances
    .filter((balance) => Number(balance.inventory_account_id) === Number(accountId))
    .reduce((total, balance) => total + Number(balance.available_quantity ?? 0), 0)
  const activeAccounts = inventory.accounts.filter((account) => account.is_active)

  return (
    <div className="manager-forms">
      <section className="panel panel-pad">
        <div className="row manager-page-head">
          <div>
            <h2>Mobile cart stock</h2>
            <p className="small-text muted">Select a cart to move stock from the permanent main branch. Branch stock decreases as cart stock increases.</p>
          </div>
          <span className="pill green">{mobileCartAccounts.length} cart{mobileCartAccounts.length === 1 ? '' : 's'}</span>
        </div>
        {!mobileCartAccounts.length && <p className="muted">Create a mobile cart in Cart Deployments first. Its inventory account will appear here automatically.</p>}
        {!!mobileCartAccounts.length && !mainBranchAccounts.length && <p className="form-error">Add or activate a permanent branch before restocking carts.</p>}
        <div className="manager-order-list">
          {mobileCartAccounts.map((account) => {
            const selected = Number(accountId) === Number(account.id)
            return (
              <button
                className={`manager-order-card inventory-cart-card${selected ? ' selected' : ''}`}
                key={account.id}
                onClick={() => {
                  setAccountId(String(account.id))
                  setOperation('transfer')
                  setMovement((current) => ({
                    ...current,
                    inventory_account_id: String(account.id),
                    source_inventory_account_id: String(defaultMainBranch?.id ?? ''),
                    target_inventory_account_id: String(account.id),
                    reason: `Replenishment to ${account.mobile_cart_name ?? account.mobile_cart_code} from ${defaultMainBranch?.location_name ?? 'main branch'}`,
                  }))
                }}
                type="button"
              >
                <span className="manager-order-card-head">
                  <span>
                    <strong>{account.mobile_cart_name ?? account.mobile_cart_code}</strong>
                    <span className="small-text muted">{account.mobile_cart_code} · Inventory account #{account.id}</span>
                  </span>
                  <span className={`pill ${account.mobile_cart_status === 'in_service' ? 'green' : 'yellow'}`}>{account.mobile_cart_status?.replaceAll('_', ' ')}</span>
                </span>
                <span className="inventory-cart-card-total">Available stock: <strong>{mobileCartBalance(account.id).toFixed(2)}</strong></span>
                <span className="button ghost small">{selected ? 'Selected for transfer' : 'Transfer stock from main branch'}</span>
              </button>
            )
          })}
        </div>
      </section>
      <section className="panel panel-pad">
        <h2>{selectedCartAccount ? `Restock ${selectedCartAccount.mobile_cart_name ?? selectedCartAccount.mobile_cart_code}` : 'Record stock movement'}</h2>
        <p className="small-text muted">
          {selectedCartAccount
            ? 'Cart restocking transfers stock from the permanent main branch, reducing branch stock and adding the same quantity to the cart. Reserved stock cannot be transferred.'
            : 'Manager-only actions are recorded in the append-only inventory ledger. Transfers use available stock and cannot consume order reservations.'}
        </p>
        <form className="manager-order-filters" onSubmit={submitMovement}>
          <label>
            Movement
            <select
              className="select"
              disabled={Boolean(selectedCartAccount)}
              onChange={(event) => setOperation(selectedCartAccount ? 'transfer' : event.target.value)}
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
                {selectedCartAccount ? 'From permanent main branch' : 'From account'}
                <select
                  className="select"
                  onChange={(event) => setMovement({ ...movement, source_inventory_account_id: event.target.value })}
                  required
                  value={sourceAccountId}
                >
                  <option value="">Select source</option>
                  {(selectedCartAccount ? mainBranchAccounts : activeAccounts).map((account) => (
                    <option key={account.id} value={account.id}>
                      #{account.id} · {accountLabel(account)}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                {selectedCartAccount ? 'To mobile cart' : 'To account'}
                <select
                  className="select"
                  onChange={(event) => setMovement({ ...movement, target_inventory_account_id: event.target.value })}
                  required
                  value={movement.target_inventory_account_id}
                >
                  <option value="">Select destination</option>
                  {(selectedCartAccount ? mobileCartAccounts : activeAccounts).map((account) => (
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
              || (operation === 'transfer' && selectedCartAccount
                ? !mainBranchAccounts.length || !movement.target_inventory_account_id
                : operation === 'transfer' ? activeAccounts.length < 2 : !activeAccounts.length)}
            type="submit"
          >
            {saving ? 'Saving…' : selectedCartAccount ? 'Transfer stock to cart' : 'Record movement'}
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
            <input
              className="input"
              onChange={(event) => {
                inventoryController.current?.abort()
                setLoading(true)
                const value = event.target.value
                setSearch(value)
              }}
              value={search}
            />
          </label>
          <label>
            Inventory account
            <select
              className="select"
              onChange={(event) => {
                inventoryController.current?.abort()
                setLoading(true)
                const nextAccountId = event.target.value
                const cartAccount = mobileCartAccounts.find((account) => String(account.id) === nextAccountId)
                const branchAccount = mainBranchAccounts.find((account) => String(account.id) === nextAccountId)
                setAccountId(nextAccountId)
                if (cartAccount) {
                  setFilterAccountId('')
                  setOperation('transfer')
                  setMovement((current) => ({
                    ...current,
                    inventory_account_id: nextAccountId,
                    source_inventory_account_id: String(defaultMainBranch?.id ?? ''),
                    target_inventory_account_id: nextAccountId,
                    reason: `Replenishment to ${cartAccount.mobile_cart_name ?? cartAccount.mobile_cart_code} from ${defaultMainBranch?.location_name ?? 'main branch'}`,
                  }))
                } else {
                  setFilterAccountId(nextAccountId)
                  const targetAccountId = branchAccount?.id
                    ? String(branchAccount.id)
                    : String(defaultMainBranch?.id ?? '')
                  setOperation('receipt')
                  setMovement((current) => ({
                    ...current,
                    inventory_account_id: targetAccountId,
                    source_inventory_account_id: '',
                    target_inventory_account_id: '',
                    reason: '',
                  }))
                }
              }}
              value={filterAccountId}
            >
              <option value="">All accounts</option>
              {inventory.accounts.map((account) => (
                <option key={account.id} value={account.id}>
                  #{account.id} · {accountLabel(account)}
                </option>
              ))}
            </select>
          </label>
        </div>
        {listLoading && (
          <p className="small-text muted" role="status">
            {inventory.balances.length ? 'Updating inventory…' : 'Loading inventory…'}
          </p>
        )}
        {!listLoading && !inventory.balances.length && <p className="muted">No inventory balances match this filter.</p>}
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
                  <td>#{balance.inventory_account_id} · {balance.location_name ?? balance.mobile_cart_name ?? `Cart ${balance.mobile_cart_code}`}</td>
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
                Account #{transaction.inventory_account_id} · {transaction.location_name ?? transaction.mobile_cart_name ?? `Cart ${transaction.mobile_cart_code}`}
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
