import { useEffect, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { useAuth } from '../../../auth/useAuth.js'

export default function AuthPage({ mode }) {
  const { login, register, user } = useAuth()
  const navigate = useNavigate()
  const [searchParams] = useSearchParams()
  const passwordChanged = searchParams.get('passwordChanged') === '1'
  const [values, setValues] = useState({
    full_name: '',
    mobile_number: '',
    email: '',
    password: '',
    password_confirmation: '',
  })
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const isRegister = mode === 'register'
  const returnTo = searchParams.get('returnTo')
  const safeReturnTo = returnTo?.startsWith('/') && !returnTo.startsWith('//')
    ? returnTo
    : null

  useEffect(() => {
    if (!user) return
    const employeeRoute = user.employee?.roles?.includes('manager')
      ? '/manager/overview'
      : user.employee?.roles?.includes('cashier')
        ? '/cashier/dashboard'
        : user.employee?.roles?.includes('kitchen_staff')
          ? '/kitchen/orders'
        : '/account'
    navigate(safeReturnTo ?? employeeRoute, { replace: true })
  }, [user, safeReturnTo, navigate])

  const update = (event) => {
    setValues((current) => ({ ...current, [event.target.name]: event.target.value }))
  }

  const submit = async (event) => {
    event.preventDefault()
    setError('')
    setBusy(true)
    try {
      const nextUser = isRegister
        ? await register(values)
        : await login({ email: values.email, password: values.password })
      const employeeRoute = nextUser.employee?.roles?.includes('manager')
        ? '/manager/overview'
        : nextUser.employee?.roles?.includes('cashier')
          ? '/cashier/dashboard'
          : nextUser.employee?.roles?.includes('kitchen_staff')
            ? '/kitchen/orders'
          : '/account'
      navigate(safeReturnTo ?? employeeRoute, { replace: true })
    } catch (requestError) {
      const validationErrors = requestError.response?.data?.errors
      const firstValidationError = validationErrors
        ? Object.values(validationErrors).flat()[0]
        : null
      setError(
        requestError.response?.data?.message
        ?? firstValidationError
        ?? 'We could not complete your request. Please check your details and try again.',
      )
    } finally {
      setBusy(false)
    }
  }

  return (
    <main className="auth-page">
      <section className="auth-brand-panel">
        <span className="eyebrow">MJ's Shawarma</span>
        <h1>{isRegister ? 'Good food starts with a good account.' : 'Welcome back.'}</h1>
        <p>Order freshly prepared favorites and keep your delivery details in one place.</p>
        <div className="auth-brand-mark" aria-hidden="true">MJ</div>
      </section>
      <section className="auth-form-wrap">
        <div className="page-heading">
          <div>
            <h1>{isRegister ? 'Create your account' : 'Sign in'}</h1>
            <p className="subtitle">Your details stay with your account.</p>
          </div>
        </div>
        {error && <p className="form-error" role="alert">{error}</p>}
        {passwordChanged && <p className="form-success" role="status">Password changed. Sign in with your new password.</p>}
        <form onSubmit={submit}>
          {isRegister && (
            <>
              <div className="form-field">
                <label htmlFor="full_name">Full name</label>
                <input className="input" autoComplete="name" id="full_name" name="full_name" onChange={update} required value={values.full_name} />
              </div>
              <div className="form-field">
                <label htmlFor="mobile_number">Mobile number</label>
                <input className="input" autoComplete="tel" id="mobile_number" name="mobile_number" onChange={update} required value={values.mobile_number} />
              </div>
            </>
          )}
          <div className="form-field">
            <label htmlFor="email">Email</label>
            <input className="input" autoComplete="email" id="email" name="email" onChange={update} required type="email" value={values.email} />
          </div>
          <div className="form-field">
            <label htmlFor="password">Password</label>
            <input className="input" autoComplete={isRegister ? 'new-password' : 'current-password'} id="password" minLength={10} name="password" onChange={update} required type="password" value={values.password} />
          </div>
          {isRegister && (
            <div className="form-field">
              <label htmlFor="password_confirmation">Confirm password</label>
              <input className="input" autoComplete="new-password" id="password_confirmation" minLength={10} name="password_confirmation" onChange={update} required type="password" value={values.password_confirmation} />
            </div>
          )}
          <button className="button block" disabled={busy} type="submit">
            {busy ? 'Please wait...' : isRegister ? 'Create account' : 'Sign in'}
          </button>
        </form>
        <p className="auth-switch">
          {isRegister ? 'Already have an account?' : 'New to MJ’s Shawarma?'}{' '}
          <Link to={isRegister ? '/login' : '/register'}>
            {isRegister ? 'Sign in' : 'Create an account'}
          </Link>
        </p>
      </section>
    </main>
  )
}
