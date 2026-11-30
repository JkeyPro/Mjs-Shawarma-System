import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { api } from '../../api/client.js'
import { useAuth } from '../../auth/useAuth.js'
import { apiErrorMessage } from '../employee/pos/posHelpers.js'

export default function PasswordChangePage() {
  const { logout, clearUser } = useAuth()
  const navigate = useNavigate()
  const [values, setValues] = useState({
    current_password: '',
    password: '',
    password_confirmation: '',
  })
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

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

  const signOut = async () => {
    setError('')
    try {
      await logout()
      navigate('/login', { replace: true })
    } catch (requestError) {
      setError(apiErrorMessage(requestError, 'You could not be signed out. Please try again.'))
    }
  }

  const update = (event) => {
    setValues((current) => ({ ...current, [event.target.name]: event.target.value }))
  }

  return (
    <main className="auth-page">
      <section className="auth-form-wrap panel panel-pad">
        <div className="page-heading">
          <div>
            <p className="eyebrow">Account security</p>
            <h1>Change your temporary password</h1>
            <p className="subtitle">Choose a new password before accessing your employee workspace.</p>
          </div>
        </div>
        {error && <p className="form-error" role="alert">{error}</p>}
        <form onSubmit={submit}>
          <div className="form-field">
            <label htmlFor="current_password">Temporary password</label>
            <input
              autoComplete="current-password"
              className="input"
              id="current_password"
              name="current_password"
              onChange={update}
              required
              type="password"
              value={values.current_password}
            />
          </div>
          <div className="form-field">
            <label htmlFor="password">New password</label>
            <input
              autoComplete="new-password"
              className="input"
              id="password"
              minLength={10}
              name="password"
              onChange={update}
              required
              type="password"
              value={values.password}
            />
          </div>
          <div className="form-field">
            <label htmlFor="password_confirmation">Confirm new password</label>
            <input
              autoComplete="new-password"
              className="input"
              id="password_confirmation"
              minLength={10}
              name="password_confirmation"
              onChange={update}
              required
              type="password"
              value={values.password_confirmation}
            />
          </div>
          <button className="button block" disabled={busy} type="submit">
            {busy ? 'Updating…' : 'Change password and sign out'}
          </button>
        </form>
        <button className="text-button" onClick={signOut} type="button">Sign out</button>
      </section>
    </main>
  )
}
