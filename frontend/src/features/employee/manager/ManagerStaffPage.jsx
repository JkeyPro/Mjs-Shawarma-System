import { useCallback, useEffect, useState } from 'react'
import { api } from '../../../api/client.js'
import { apiErrorMessage, localDateTime } from '../pos/posHelpers.js'
import './ManagerStaffPage.css'

export default function ManagerStaffPage() {
  const [employees, setEmployees] = useState([])
  const [locations, setLocations] = useState([])
  const [selections, setSelections] = useState({})
  const [roleSelections, setRoleSelections] = useState({})
  const [newStaff, setNewStaff] = useState({
    full_name: '',
    employee_number: '',
    mobile_number: '',
    email: '',
    role: 'cashier',
    password: '',
    password_confirmation: '',
  })
  const [loading, setLoading] = useState(true)
  const [staffLoaded, setStaffLoaded] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')

  const loadStaff = useCallback(async () => {
    const [staffResponse, locationsResponse] = await Promise.all([
      api.get('/manager/staff'),
      api.get('/manager/locations', {
        params: {
          include_mobile_carts: false,
          include_deployments: false,
        },
      }),
    ])
    setEmployees(staffResponse.data.employees)
    setLocations(locationsResponse.data.locations.filter((location) => location.status === 'active'))
    setStaffLoaded(true)
  }, [])

  useEffect(() => {
    let active = true
    const controller = new AbortController()
    Promise.all([
      api.get('/manager/staff', { signal: controller.signal }),
      api.get('/manager/locations', {
        params: {
          include_mobile_carts: false,
          include_deployments: false,
        },
        signal: controller.signal,
      }),
    ])
      .then(([staffResponse, locationsResponse]) => {
        if (!active) return
        setEmployees(staffResponse.data.employees)
        setLocations(locationsResponse.data.locations.filter((location) => location.status === 'active'))
        setStaffLoaded(true)
      })
      .catch((requestError) => {
        if (active) setError(apiErrorMessage(requestError, 'Staff records could not be loaded.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => {
      active = false
      controller.abort()
    }
  }, [])

  const refresh = async () => {
    setError('')
    try {
      await loadStaff()
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'Staff records could not be refreshed.'))
    }
  }

  const run = async (employeeId, locationId, assign) => {
    setBusy(true)
    setError('')
    setSuccess('')
    try {
      if (assign) {
        await api.post(`/manager/staff/${employeeId}/locations`, { location_id: Number(locationId) })
      } else {
        await api.delete(`/manager/staff/${employeeId}/locations/${locationId}`)
      }
      await loadStaff()
      setSuccess(assign ? 'Location assignment created.' : 'Location assignment revoked.')
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The employee assignment could not be updated.'))
    } finally {
      setBusy(false)
    }
  }

  const createStaff = async (event) => {
    event.preventDefault()
    setBusy(true)
    setError('')
    setSuccess('')
    try {
      await api.post('/manager/staff', newStaff)
      setNewStaff({
        full_name: '',
        employee_number: '',
        mobile_number: '',
        email: '',
        role: 'cashier',
        password: '',
        password_confirmation: '',
      })
      await loadStaff()
      setSuccess('Staff account created. The employee must change the temporary password at first sign-in.')
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The staff account could not be created.'))
    } finally {
      setBusy(false)
    }
  }

  const saveRole = async (employeeId) => {
    setBusy(true)
    setError('')
    setSuccess('')
    try {
      await api.put(`/manager/staff/${employeeId}/role`, {
        role: roleSelections[employeeId],
      })
      await loadStaff()
      setSuccess('Employee role updated. Their active sessions have been invalidated.')
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The employee role could not be changed.'))
    } finally {
      setBusy(false)
    }
  }

  const deactivate = async (employee) => {
    if (!window.confirm(`Deactivate ${employee.full_name}? They will be signed out and cannot sign in again.`)) {
      return
    }
    setBusy(true)
    setError('')
    setSuccess('')
    try {
      await api.post(`/manager/staff/${employee.id}/deactivate`)
      await loadStaff()
      setSuccess('Employee account deactivated and active sessions invalidated.')
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The employee account could not be deactivated.'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <section className="panel panel-pad manager-staff-page">
      <div className="row manager-page-head">
        <div>
          <h2>Staff and location assignments</h2>
          <p className="small-text muted">Review existing staff roles and maintain location access.</p>
        </div>
        <button className="button ghost small" onClick={refresh} type="button">Refresh</button>
      </div>
      <p className="manager-note manager-staff-note">
        Only Managers can create accounts, assign system roles, and manage location access. Permission bundles are fixed by the system; Managers cannot add custom permissions. Give temporary passwords to employees through a secure channel.
      </p>
      {error && <p className="form-error" role="alert">{error}</p>}
      {success && <p className="form-success" role="status">{success}</p>}
      <section className="manager-subrecord manager-staff-create">
        <h3>Create staff account</h3>
        <form className="manager-order-filters manager-staff-create-form" onSubmit={createStaff}>
          <label>
            Full name
            <input className="input" autoComplete="name" maxLength={150} onChange={(event) => setNewStaff({ ...newStaff, full_name: event.target.value })} required value={newStaff.full_name} />
          </label>
          <label>
            Employee number
            <input className="input" maxLength={64} onChange={(event) => setNewStaff({ ...newStaff, employee_number: event.target.value })} required value={newStaff.employee_number} />
          </label>
          <label>
            Email
            <input className="input" autoComplete="email" onChange={(event) => setNewStaff({ ...newStaff, email: event.target.value })} required type="email" value={newStaff.email} />
          </label>
          <label>
            Mobile number (optional)
            <input className="input" autoComplete="tel" maxLength={32} onChange={(event) => setNewStaff({ ...newStaff, mobile_number: event.target.value })} value={newStaff.mobile_number} />
          </label>
          <label>
            System role
            <select className="select" onChange={(event) => setNewStaff({ ...newStaff, role: event.target.value })} value={newStaff.role}>
              <option value="manager">Manager</option>
              <option value="cashier">Cashier</option>
            </select>
          </label>
          <label>
            Temporary password
            <input className="input" autoComplete="new-password" minLength={10} onChange={(event) => setNewStaff({ ...newStaff, password: event.target.value })} required type="password" value={newStaff.password} />
          </label>
          <label>
            Confirm temporary password
            <input className="input" autoComplete="new-password" minLength={10} onChange={(event) => setNewStaff({ ...newStaff, password_confirmation: event.target.value })} required type="password" value={newStaff.password_confirmation} />
          </label>
          <button className="button manager-staff-submit" disabled={busy} type="submit">{busy ? 'Saving…' : 'Create staff account'}</button>
        </form>
        <p className="small-text muted">Staff must replace the temporary password at first sign-in. It is never returned by the API.</p>
      </section>
      {loading && <p className="small-text muted" role="status">Loading staff…</p>}
      {staffLoaded && !error && !employees.length && <p className="muted">No staff accounts are configured.</p>}
      <div className="manager-order-list manager-staff-list">
        {employees.map((employee) => {
          const currentLocationIds = new Set(
            (employee.location_assignments ?? [])
              .filter((assignment) => assignment.revoked_at === null)
              .map((assignment) => assignment.location_id),
          )
          return (
            <article className="manager-order-card manager-staff-card" key={employee.id}>
              <div className="manager-order-card-head manager-staff-card-head">
                <div className="manager-staff-identity">
                  <strong>{employee.full_name} · {employee.employee_number}</strong>
                  <p className="small-text muted">{employee.user?.email} · {employee.mobile_number ?? 'No mobile number'}</p>
                </div>
                <span className={`pill ${employee.terminated_at ? 'yellow' : 'green'}`}>
                  {employee.terminated_at ? 'Terminated' : 'Active'}
                </span>
              </div>
              <p className="small-text manager-staff-meta">
                Roles: {(employee.roles ?? []).map((role) => role.name).join(', ') || 'None'}
                {' · '}Hired {localDateTime(employee.hired_at)}
                {employee.must_change_password && ' · Temporary password must be changed'}
              </p>
              <div className="manager-order-actions manager-staff-actions">
                {!employee.terminated_at && (
                  <>
                    <select
                      className="select"
                      onChange={(event) => setRoleSelections((current) => ({ ...current, [employee.id]: event.target.value }))}
                      value={roleSelections[employee.id] ?? employee.roles?.[0]?.name ?? ''}
                    >
                      <option value="manager">Manager</option>
                      <option value="cashier">Cashier</option>
                    </select>
                    <button
                      className="button ghost small"
                      disabled={busy || !(roleSelections[employee.id] ?? employee.roles?.[0]?.name)}
                      onClick={() => saveRole(employee.id)}
                      type="button"
                    >
                      Save role
                    </button>
                    <button
                      className="button ghost small"
                      disabled={busy}
                      onClick={() => deactivate(employee)}
                      type="button"
                    >
                      Deactivate account
                    </button>
                  </>
                )}
              </div>
              {employee.role_history?.length > 0 && (
                <details>
                  <summary>Role change history</summary>
                  {employee.role_history.map((event) => (
                    <p className="small-text muted" key={event.id}>
                      {event.previous_role?.name ?? 'No previous role'} → {event.new_role?.name}
                      {' · '}{event.actor?.full_name ?? 'Manager'} · {localDateTime(event.occurred_at)}
                    </p>
                  ))}
                </details>
              )}
              <div className="manager-order-list manager-staff-assignments">
                {(employee.location_assignments ?? []).map((assignment) => (
                  <div className="manager-subrecord manager-staff-assignment" key={assignment.id}>
                    <span>
                      {assignment.location?.name ?? 'Unknown location'} · assigned {localDateTime(assignment.assigned_at)}
                      {assignment.revoked_at ? ` · revoked ${localDateTime(assignment.revoked_at)}` : ''}
                    </span>
                    {!assignment.revoked_at && (
                      <button
                        className="button ghost small"
                        disabled={busy}
                        onClick={() => run(employee.id, assignment.location_id, false)}
                        type="button"
                      >
                        Revoke assignment
                      </button>
                    )}
                  </div>
                ))}
              </div>
              {!employee.terminated_at && (
                <div className="manager-order-actions manager-staff-assignment-controls">
                  <select
                    className="select"
                    onChange={(event) => setSelections((current) => ({ ...current, [employee.id]: event.target.value }))}
                    value={selections[employee.id] ?? ''}
                  >
                    <option value="">Choose active location</option>
                    {locations.filter((location) => !currentLocationIds.has(location.id)).map((location) => (
                      <option key={location.id} value={location.id}>{location.name}</option>
                    ))}
                  </select>
                  <button
                    className="button small"
                    disabled={busy || !selections[employee.id]}
                    onClick={() => run(employee.id, selections[employee.id], true)}
                    type="button"
                  >
                    Assign location
                  </button>
                </div>
              )}
            </article>
          )
        })}
      </div>
    </section>
  )
}
