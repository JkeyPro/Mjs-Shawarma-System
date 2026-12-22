export const peso = new Intl.NumberFormat('en-PH', {
  style: 'currency',
  currency: 'PHP',
})

export const statusLabels = {
  pending_payment: 'Awaiting payment',
  confirmed: 'Confirmed',
  preparing: 'Preparing',
  ready: 'Ready for handoff',
  out_for_delivery: 'Out for delivery',
  completed: 'Completed',
  delivery_failed: 'Delivery issue',
  cancelled: 'Cancelled',
  expired: 'Expired',
}

import axios from 'axios'

export function apiErrorMessage(error, fallback) {
  if (axios.isCancel(error)) return ''
  return error.response?.data?.message
    ?? Object.values(error.response?.data?.errors ?? {})[0]?.[0]
    ?? fallback
}

export function localDateTime(value) {
  if (!value) return '—'
  return new Date(value).toLocaleString('en-PH', { timeZone: 'Asia/Manila' })
}
