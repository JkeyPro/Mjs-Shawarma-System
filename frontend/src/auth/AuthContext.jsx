import { useCallback, useEffect, useMemo, useState } from 'react'
import axios from 'axios'
import { api, invalidateInFlightGets, isRequestCancelled } from '../api/client.js'
import { AuthContext } from './context.js'

let authMePromise = null

function loadCurrentUser() {
  if (!authMePromise) {
    // Keep this promise outside the component so React StrictMode's development
    // remount does not cancel and restart the same authentication request.
    authMePromise = api.get('/auth/me')
  }

  return authMePromise
}

async function initializeCsrfCookie() {
  await axios.get('/sanctum/csrf-cookie', {
    withCredentials: true,
    withXSRFToken: true,
  })
}

export function AuthProvider({ children }) {
  const [user, setUser] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  useEffect(() => {
    const interceptorId = api.interceptors.response.use(
      (response) => response,
      (requestError) => {
        const status = requestError.response?.status
        const requestUrl = requestError.config?.url
        const isAuthenticationSubmission = ['/auth/login', '/auth/register']
          .some((path) => requestUrl?.endsWith(path))
        const isCurrentUserCheck = requestUrl?.endsWith('/auth/me')

        if (status === 401 && !isAuthenticationSubmission) {
          if (!isCurrentUserCheck) invalidateInFlightGets()
          setUser(null)
          if (requestError.response?.data?.message !== 'Unauthenticated.') {
            setError(
              requestError.response?.data?.message
              ?? 'Your session has expired. Please sign in again.',
            )
          }
        }

        return Promise.reject(requestError)
      },
    )

    return () => api.interceptors.response.eject(interceptorId)
  }, [])

  useEffect(() => {
    let active = true
    loadCurrentUser()
      .then(({ data }) => {
        if (active) setUser(data.user)
      })
      .catch((requestError) => {
        if (!active || isRequestCancelled(requestError)) return
        if (requestError.response?.status === 401) {
          setUser(null)
        } else {
          setError('Account status could not be loaded. Please try again.')
        }
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => {
      active = false
    }
  }, [])

  const login = useCallback(async (credentials) => {
    invalidateInFlightGets()
    await initializeCsrfCookie()
    const { data } = await api.post('/auth/login', credentials)
    invalidateInFlightGets()
    setUser(data.user)
    setError('')
    return data.user
  }, [])

  const register = useCallback(async (details) => {
    invalidateInFlightGets()
    await initializeCsrfCookie()
    const { data } = await api.post('/auth/register', details)
    invalidateInFlightGets()
    setUser(data.user)
    setError('')
    return data.user
  }, [])

  const logout = useCallback(async () => {
    invalidateInFlightGets()
    await api.post('/auth/logout')
    invalidateInFlightGets()
    setUser(null)
  }, [])

  const clearUser = useCallback(() => {
    invalidateInFlightGets()
    setUser(null)
  }, [])

  const value = useMemo(() => ({
    user,
    loading,
    error,
    login,
    register,
    logout,
    clearUser,
  }), [user, loading, error, login, register, logout, clearUser])

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}
