export const CART_UPDATED_EVENT = 'mjs:cart-updated'

export function announceCartUpdated(detail = {}) {
  window.dispatchEvent(new CustomEvent(CART_UPDATED_EVENT, { detail }))
}
