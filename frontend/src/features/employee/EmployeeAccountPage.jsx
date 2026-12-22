import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { api } from '../../api/client.js'
import { useAuth } from '../../auth/useAuth.js'
import { apiErrorMessage } from './pos/posHelpers.js'

export default function EmployeeAccountPage() {
  const { clearUser } = useAuth()
  const navigate = useNavigate()
  const [values, setValues] = useState({ current_password: '', password: '', password_confirmation: '' })
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  const update = (event) => {
    setValues((current) => ({ ...current, [event.target.name]: event.target.value }))
  }

  const submit = async (event) => {
    event.preventDefault()
    setError('')
    setBusy(true)
    try {
      await api.put('/account/password', values)
      clearUser()
      navigate('/login?passwordChanged=1', { replace: true })
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'The password could not be changed.'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <section className="panel panel-pad employee-account-page">
      <div className="page-heading">
        <div>
          <p className="eyebrow">Account security</p>
          <h2>Change password</h2>
          <p className="subtitle">Update your cashier account password. You will be signed out after it changes.</p>
        </div>
      </div>
      {error && <p className="form-error" role="alert">{error}</p>}
      <form className="employee-password-form" onSubmit={submit}>
        <div className="form-field"><label htmlFor="cashier-current-password">Current password</label><input autoComplete="current-password" className="input" id="cashier-current-password" name="current_password" onChange={update} required type="password" value={values.current_password} /></div>
        <div className="form-field"><label htmlFor="cashier-new-password">New password</label><input autoComplete="new-password" className="input" id="cashier-new-password" minLength={10} name="password" onChange={update} required type="password" value={values.password} /></div>
        <div className="form-field"><label htmlFor="cashier-confirm-password">Confirm new password</label><input autoComplete="new-password" className="input" id="cashier-confirm-password" minLength={10} name="password_confirmation" onChange={update} required type="password" value={values.password_confirmation} /></div>
        <button className="button" disabled={busy} type="submit">{busy ? 'Updating...' : 'Change password'}</button>
      </form>
    </section>
  )
}
