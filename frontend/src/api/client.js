import axios from 'axios'

export const api = axios.create({
  baseURL: '/api',
  timeout: 15_000,
  withCredentials: true,
  withXSRFToken: true,
  headers: {
    Accept: 'application/json',
  },
})

const requestGet = api.get.bind(api)
const inFlightGets = new Map()
const cachedGets = new Map()
const GET_CACHE_TTL_MS = 15_000
let authenticationGeneration = 0

function getIdentity(url, config) {
  const headers = config.headers?.toJSON?.() ?? config.headers ?? {}
  const normalizedHeaders = Object.entries({
    ...api.defaults.headers.common,
    ...headers,
  })
    .map(([name, value]) => [name.toLowerCase(), String(value)])
    .sort(([first], [second]) => first.localeCompare(second))

  return JSON.stringify({
    url: api.getUri({ url, ...config }),
    headers: normalizedHeaders,
    responseType: config.responseType ?? '',
    timeout: config.timeout ?? api.defaults.timeout,
    withCredentials: config.withCredentials ?? api.defaults.withCredentials,
  })
}

function releaseGet(key, entry) {
  let released = false

  return () => {
    if (released) return
    released = true
    entry.subscribers -= 1

    if (entry.subscribers === 0 && inFlightGets.get(key) === entry) {
      entry.cancelTimer = setTimeout(() => {
        if (entry.subscribers !== 0 || inFlightGets.get(key) !== entry) return
        inFlightGets.delete(key)
        entry.controller.abort()
      }, 0)
    }
  }
}

function subscribeToGet(key, entry, signal) {
  if (entry.cancelTimer) {
    clearTimeout(entry.cancelTimer)
    entry.cancelTimer = null
  }
  entry.subscribers += 1
  const release = releaseGet(key, entry)

  if (!signal) return entry.promise.finally(release)

  let abort
  const subscriberPromise = new Promise((resolve, reject) => {
    abort = () => {
      release()
      reject(new axios.CanceledError('Request canceled'))
    }
    signal.addEventListener('abort', abort, { once: true })
    if (signal.aborted) {
      abort()
      return
    }
    entry.promise.then(
      (response) => {
        signal.removeEventListener('abort', abort)
        resolve(response)
      },
      (error) => {
        signal.removeEventListener('abort', abort)
        reject(error)
      },
    )
  })

  return subscriberPromise.finally(() => {
    signal.removeEventListener('abort', abort)
    release()
  })
}

export function invalidateInFlightGets() {
  authenticationGeneration += 1
  cachedGets.clear()
  for (const entry of inFlightGets.values()) {
    if (entry.cancelTimer) clearTimeout(entry.cancelTimer)
    entry.controller.abort()
  }
  inFlightGets.clear()
}

export function clearGetCache() {
  cachedGets.clear()
}

export function isRequestCancelled(error) {
  return axios.isCancel(error)
}

const deduplicableGetOptions = new Set([
  'params',
  'headers',
  'withCredentials',
  'responseType',
  'timeout',
  'signal',
])

const volatileGetPaths = new Set([
  '/auth/me',
  '/cart',
  '/notifications',
  '/pos/orders',
  '/cashier/preparation-orders',
])

function isCacheableGet(url) {
  return !volatileGetPaths.has(new URL(url, window.location.origin).pathname)
}

api.interceptors.request.use((config) => {
  if ((config.method ?? 'get').toLowerCase() !== 'get') {
    clearGetCache()
  }
  return config
})

api.get = (url, config = {}) => {
  const requestConfig = config ?? {}
  const unsupportedOption = Object.keys(requestConfig)
    .some((key) => !deduplicableGetOptions.has(key))
  if (unsupportedOption) return requestGet(url, requestConfig)

  const { signal, ...sharedConfig } = requestConfig
  if (signal?.aborted) return Promise.reject(new axios.CanceledError('Request canceled'))

  const key = `${authenticationGeneration}:${getIdentity(url, sharedConfig)}`
  const cacheable = isCacheableGet(url)
  if (cacheable) {
    const cached = cachedGets.get(key)
    if (cached && cached.expiresAt > Date.now()) {
      return Promise.resolve(cached.response)
    }
    if (cached) cachedGets.delete(key)
  }

  let entry = inFlightGets.get(key)

  if (!entry) {
    const controller = new AbortController()
    const promise = requestGet(url, { ...sharedConfig, signal: controller.signal })
    entry = { controller, promise, subscribers: 0, cancelTimer: null }
    inFlightGets.set(key, entry)
    promise.then(
      (response) => {
        if (cacheable) {
          cachedGets.set(key, {
            response,
            expiresAt: Date.now() + GET_CACHE_TTL_MS,
          })
        }
        if (inFlightGets.get(key) === entry) inFlightGets.delete(key)
      },
      () => {
        if (inFlightGets.get(key) === entry) inFlightGets.delete(key)
      },
    )
  }

  return subscribeToGet(key, entry, signal)
}
