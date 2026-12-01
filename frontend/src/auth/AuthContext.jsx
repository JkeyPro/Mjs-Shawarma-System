import { useCallback, useEffect, useMemo, useState } from 'react'
import axios from 'axios'
import { api } from '../api/client.js'
import { AuthContext } from './context.js'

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
    let active = true
    api.get('/auth/me')
      .then(({ data }) => {
        if (active) setUser(data.user)
      })
      .catch((requestError) => {
        if (!active) return
        if (requestError.response?.status === 401) {
          setUser(null)
        } else {
          setError('Account status could not be loaded. Please try again.')
        }
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => { active = false }
  }, [])

  const login = useCallback(async (credentials) => {
    await initializeCsrfCookie()
    const { data } = await api.post('/auth/login', credentials)
    setUser(data.user)
    setError('')
    return data.user
  }, [])

  const register = useCallback(async (details) => {
    await initializeCsrfCookie()
    const { data } = await api.post('/auth/register', details)
    setUser(data.user)
    setError('')
    return data.user
  }, [])

  const logout = useCallback(async () => {
    await api.post('/auth/logout')
    setUser(null)
  }, [])

  const clearUser = useCallback(() => setUser(null), [])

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
